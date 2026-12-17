<?php

declare(strict_types=1);

namespace Cms\Core\Http\Controllers\V2\Admin;

use App\Models\User;
use App\Support\SiteTemplates\DesignUsageCache;
use App\Support\SiteTemplates\RuntimeTemplates;
use App\Support\SiteTemplates\SiteTemplateException;
use App\Support\SiteTemplates\SiteTemplateManifest;
use App\Support\SiteTemplates\SiteKey;
use App\Support\Themes\SiteTheme;
use Cms\Core\Http\Controllers\AdminController;
use Cms\Core\Jobs\SiteTemplates\RunSiteTemplateJob;
use Cms\Core\Models\Language;
use Cms\Core\Models\MenuItem;
use Cms\Core\Models\SiteTemplateRecord;
use Cms\Core\Models\SiteTemplateRun;
use Cms\Core\Services\Modules\Install\InstallRunDispatcher;
use Cms\Core\Services\Modules\Install\ModuleCatalog;
use Cms\Core\Services\Modules\Packages\RuntimeAssets;
use Cms\Core\Services\Platform\PlatformHubException;
use Cms\Core\Services\SiteTemplates\SiteTemplateFiles;
use Cms\Core\Services\SiteTemplates\SiteTemplatePreviewer;
use Cms\Core\Services\SiteTemplates\SiteTemplateSwitcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The website template library API (Webmaster only, enforced by the route middleware).
 *
 * Downloading only queues a run and answers its uuid; the job never runs inside the web request. A site without a
 * queue worker is served by the scheduled `cms:site-template-resume` command. Switcher and files failures are
 * {@see SiteTemplateException}s; they are answered as a client error that carries the exception's code.
 */
final class SiteTemplateController extends AdminController
{
    /** Codes the admin treats as "not possible right now" (409); every other template code is a 422. */
    private const CONFLICT_CODES = [
        SiteTemplateSwitcher::NOT_READY,
        SiteTemplateSwitcher::LAYOUT_DRAFT_BUSY,
        SiteTemplateSwitcher::IN_USE_CANNOT_REMOVE,
        SiteTemplateSwitcher::NO_PREVIOUS,
        SiteTemplateFiles::BUSY,
        SiteTemplatePreviewer::UNAVAILABLE,
    ];

    private const CALVER = '/^\d{4}\.(?:0[1-9]|1[0-2])\.\d{2}$/';

    /**
     * Library state: the active template, whether this site supports templates, downloaded templates and the hub list.
     *
     * @return mixed
     */
    public function index(SiteTemplateSwitcher $switcher, ModuleCatalog $catalog)
    {
        try {
            $active = RuntimeTemplates::active();
        } catch (SiteTemplateException) {
            $active = null;
        }

        $hub = [];
        $hubError = null;
        try {
            $hub = $catalog->siteTemplates();
        } catch (PlatformHubException $e) {
            Log::warning('Website templates could not be listed from the platform hub.', ['reason' => $e->reason(), 'status' => $e->status()]);
            $hubError = $e->siteNotRecognised() ? PlatformHubException::SITE_NOT_RECOGNISED_CODE : 'TEMPLATE_HUB_UNAVAILABLE';
        } catch (Throwable $e) {
            // An unconnected site has no hub credentials; the library still shows what is downloaded.
            $hubError = 'TEMPLATE_HUB_UNAVAILABLE';
        }

        $supported = $this->supported();

        return ires()->data([
            'active' => $active === null ? null : ['template' => $active['template'], 'version' => $active['version'], 'previous' => $active['previous']],
            'supported' => $supported,
            'fresh_site' => $supported && $switcher->freshSite(),
            'mismatch' => $supported ? $switcher->reconcile(false) : null,
            'downloaded' => $this->downloaded($supported ? $switcher : null),
            'hub' => $hub,
            'hub_error' => $hubError,
        ]);
    }

    /**
     * Queue the download of one template version and answer the run uuid.
     *
     * @return mixed
     */
    public function download(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'regex:' . SiteTheme::NAME_PATTERN],
            'version' => ['required', 'string', 'regex:' . self::CALVER],
        ]);
        if (! $this->supported()) {
            return $this->fail(SiteTemplateSwitcher::HOST_NOT_SUPPORTED, 'Website templates can be used only on sites made with the Default project.');
        }

        // The open-run check and the create happen under one short lock, so two requests cannot both create a run.
        $lock = Cache::lock(SiteKey::of('site-template-download:' . $data['name']), 10);
        if (! $lock->get()) {
            return $this->fail(SiteTemplateFiles::BUSY, 'This template download is being started; try again in a moment.');
        }
        try {
            $open = SiteTemplateRun::query()->where('template', $data['name'])
                ->whereIn('status', [SiteTemplateRun::STATUS_QUEUED, SiteTemplateRun::STATUS_RUNNING])->orderBy('id')->first();
            if ($open !== null) {
                if ($open->version === $data['version']) {
                    return ires()->data(['uuid' => $open->uuid]);
                }

                return $this->fail(SiteTemplateFiles::BUSY, 'This template is already being downloaded in another version.');
            }

            $user = $request->user();
            $run = SiteTemplateRun::query()->create([
                'template' => $data['name'],
                'version' => $data['version'],
                'status' => SiteTemplateRun::STATUS_QUEUED,
                'requested_by' => $user instanceof User ? (int) $user->id : null,
            ]);
        } finally {
            $lock->release();
        }
        // Where installs run through the scheduler (no worker, or the `sync` queue) the job must not run in this
        // request: the scheduled resume command picks the queued run up.
        if (! InstallRunDispatcher::schedulerRunsInstalls()) {
            RunSiteTemplateJob::dispatch((int) $run->id);
        }

        return ires()->accepted(['uuid' => $run->uuid]);
    }

    /**
     * Progress of one download run.
     *
     * @return mixed
     */
    public function run(string $uuid)
    {
        $run = SiteTemplateRun::query()->where('uuid', $uuid)->first();
        if ($run === null) {
            return ires()->error()->code(404)->errorCode('TEMPLATE_RUN_NOT_FOUND')->message('Website template download not found.');
        }

        return ires()->data($this->runPayload($run, true));
    }

    /**
     * Use a downloaded template.
     *
     * @return mixed
     */
    public function use(Request $request, SiteTemplateSwitcher $switcher, string $name)
    {
        $data = $request->validate([
            'pages' => ['sometimes', 'array', 'max:500'],
            'pages.*' => ['string', 'max:64'],
            'replace_home' => ['sometimes', 'boolean'],
            'replace_menus' => ['sometimes', 'boolean'],
        ]);

        return $this->attempt(function () use ($switcher, $name, $data) {
            $result = $switcher->use($name, [
                'pages' => array_values($data['pages'] ?? []),
                'replace_home' => (bool) ($data['replace_home'] ?? false),
                'replace_menus' => (bool) ($data['replace_menus'] ?? false),
            ]);

            DesignUsageCache::forget();

            return ires()->data(['active' => RuntimeTemplates::active(), 'skipped_menus' => $result['skipped_menus']]);
        });
    }

    /**
     * A new signed, one-time preview URL of one draft page of a downloaded template, shown in that template's look in
     * the admin frame. Nothing on the live site changes.
     *
     * @return mixed
     */
    public function preview(Request $request, SiteTemplatePreviewer $previewer, string $name)
    {
        $data = $request->validate([
            'page' => ['required', 'string', 'max:64'],
        ]);
        if (! $this->supported()) {
            return $this->fail(SiteTemplateSwitcher::HOST_NOT_SUPPORTED, 'Website templates can be used only on sites made with the Default project.');
        }

        return $this->attempt(function () use ($request, $previewer, $name, $data) {
            $user = $request->user();

            return ires()->data($previewer->issue($name, $data['page'], $user instanceof User ? (int) $user->id : null));
        });
    }

    /**
     * Go back to the previous template. The answer lists what was left alone.
     *
     * @return mixed
     */
    public function back(SiteTemplateSwitcher $switcher)
    {
        return $this->attempt(function () use ($switcher) {
            $kept = $switcher->back();
            DesignUsageCache::forget();

            return ires()->data(['active' => RuntimeTemplates::active(), 'kept' => $kept]);
        });
    }

    /**
     * Finish a stopped switch ("Hoàn tất"): active.json is rewritten from the database.
     *
     * @return mixed
     */
    public function reconcile(SiteTemplateSwitcher $switcher)
    {
        return $this->attempt(function () use ($switcher) {
            $repaired = $switcher->reconcile(true);
            DesignUsageCache::forget();

            return ires()->data(['repaired' => $repaired !== null, 'mismatch' => $switcher->reconcile(false)]);
        });
    }

    /**
     * Delete the files of a downloaded template that is not in use.
     *
     * @return mixed
     */
    public function destroy(SiteTemplateSwitcher $switcher, string $name)
    {
        return $this->attempt(function () use ($switcher, $name) {
            $switcher->remove($name);
            DesignUsageCache::forget();

            return ires()->data(['removed' => $name]);
        });
    }

    private function attempt(callable $action): mixed
    {
        try {
            return $action();
        } catch (SiteTemplateException $e) {
            DesignUsageCache::forget();

            return $this->fail($e->code(), $e->getMessage());
        }
    }

    private function fail(string $code, string $message): mixed
    {
        $status = in_array($code, self::CONFLICT_CODES, true) ? 409 : 422;

        return ires()->error()->code($status)->errorCode($code)->message($message);
    }

    private function supported(): bool
    {
        $host = (string) config('ispa-cms.folder_name', 'Default');

        return $host === SiteTheme::RUNTIME_HOST && ! is_file(SiteTheme::projectsPath() . '/' . $host . '/site.json');
    }

    /**
     * @return array<string, mixed>
     */
    private function runPayload(SiteTemplateRun $run, bool $detail): array
    {
        $payload = [
            'uuid' => $run->uuid,
            'template' => $run->template,
            'version' => $run->version,
            'status' => $run->status,
            'step' => $run->step,
            'error_code' => $run->error_code,
        ];
        if ($detail) {
            $payload += ['error_detail' => $run->error_detail, 'items' => $run->items, 'resume_at' => $run->next_attempt_at?->toIso8601String()];
        }

        return $payload;
    }

    /**
     * Downloaded templates. `fresh_site` is the switcher's own answer for that template's content (the same call a use
     * makes), so the dialog the admin shows matches what the server will do.
     *
     * @return list<array<string, mixed>>
     */
    private function downloaded(?SiteTemplateSwitcher $switcher = null): array
    {
        try {
            $active = RuntimeTemplates::active();
        } catch (SiteTemplateException) {
            $active = null;
        }

        $out = [];
        foreach (RuntimeTemplates::installed() as $name => $versions) {
            $version = ($active['template'] ?? null) === $name && in_array($active['version'], $versions, true) ? $active['version'] : $versions[array_key_last($versions)];
            try {
                $manifest = SiteTemplateManifest::fromFile(RuntimeTemplates::versionDir($name, $version) . '/template.json');
            } catch (Throwable) {
                continue;
            }
            $run = SiteTemplateRun::query()->where('template', $name)->orderByDesc('id')->first();
            $ready = SiteTemplateRun::query()->where('template', $name)->where('version', $version)
                ->where('status', SiteTemplateRun::STATUS_READY)->orderByDesc('id')->first();
            $base = RuntimeAssets::url(RuntimeAssets::TEMPLATES_FOLDER . '/' . $name, $version);
            $contentRun = $ready === null ? null : (SiteTemplateRun::contentRun($name) ?? $ready);
            $out[] = [
                'name' => $name,
                'title' => $manifest->title,
                'version' => $version,
                'category' => $manifest->category,
                'screenshots' => array_map(static fn (string $path): string => $base . '/' . $path, $manifest->screenshots),
                // Content is imported once per template, so the pages are the first ready run's records.
                'pages' => $contentRun === null ? [] : $this->pages($contentRun, $manifest->content['home'] ?? null),
                'fresh_site' => $switcher !== null && $contentRun !== null && $switcher->freshSite($contentRun),
                'run' => $run === null ? null : $this->runPayload($run, false),
            ];
        }

        return $out;
    }

    /**
     * The pages a download imported, to tick when using the template, in every language. `in_menu`: a template menu
     * links to the page, so "Thay menu chính và menu chân trang" publishes it too.
     *
     * @return list<array{uuid: string, name: string, language_id: int|null, language: string|null, status: string|null, home: bool, in_menu: bool}>
     */
    private function pages(SiteTemplateRun $run, ?string $homeSlug): array
    {
        if (! Schema::hasTable('posts')) {
            return [];
        }
        $records = SiteTemplateRecord::query()->where('run_id', $run->id)->where('record_type', 'page')->orderBy('id')->get(['record_id', 'record_uuid']);
        $rows = DB::table('posts')->whereIn('id', $records->pluck('record_id')->all())->get(['id', 'name', 'language_id', 'status'])->keyBy('id');
        $slugs = Schema::hasTable('slugs')
            ? DB::table('slugs')->where('target_type', 'Cms\\Content\\Models\\Post')->whereIn('target_id', $records->pluck('record_id')->all())->pluck('slug', 'target_id')
            : collect();
        $languages = Language::query()->pluck('path', 'id');
        $menuIds = SiteTemplateRecord::query()->where('run_id', $run->id)->where('record_type', 'menu')->pluck('record_id')->all();
        $inMenu = array_flip(array_map('intval', MenuItem::query()->whereIn('menu_id', $menuIds)->where('target_type', 'Cms\\Content\\Models\\Post')
            ->whereIn('target_id', $records->pluck('record_id')->all())->pluck('target_id')->all()));

        // The home page of each language sits at the same position in its file as the default language's home page.
        $positions = [];
        $counts = [];
        $homeIndex = null;
        foreach ($records as $record) {
            $row = $rows->get($record->record_id);
            if ($row !== null) {
                $position = $counts[(int) $row->language_id] = ($counts[(int) $row->language_id] ?? -1) + 1;
                $positions[(int) $record->record_id] = $position;
                if ($homeIndex === null && $homeSlug !== null && $slugs->get($record->record_id) === $homeSlug) {
                    $homeIndex = $position;
                }
            }
        }

        $pages = [];
        foreach ($records as $record) {
            $row = $rows->get($record->record_id);
            if ($row === null) {
                continue;
            }
            $pages[] = [
                'uuid' => (string) $record->record_uuid,
                'name' => (string) $row->name,
                'language_id' => $row->language_id === null ? null : (int) $row->language_id,
                'language' => $row->language_id === null ? null : ($languages[$row->language_id] ?? null),
                'status' => $row->status,
                'home' => $homeIndex !== null && $positions[(int) $record->record_id] === $homeIndex,
                'in_menu' => isset($inMenu[(int) $record->record_id]),
            ];
        }

        return $pages;
    }
}
