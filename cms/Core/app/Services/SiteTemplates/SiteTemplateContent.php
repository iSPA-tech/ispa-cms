<?php

declare(strict_types=1);

namespace Cms\Core\Services\SiteTemplates;

use App\Contracts\SiteTemplates\RemovesImportedRecords;
use App\Support\SiteTemplates\RuntimeTemplates;
use App\Support\SiteTemplates\SiteTemplateException;
use App\Support\SiteTemplates\SiteTemplateManifest;
use App\Support\SiteTemplates\TemplateImportContext;
use Cms\Core\Models\Language;
use Cms\Core\Models\SiteTemplateRecord;
use Cms\Core\Models\SiteTemplateRun;
use Cms\Core\Models\Upload;
use Cms\Core\Services\OrphanUploadPurgeService;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Imports the content of a placed website template as drafts: for each language enabled on the site (`for_web`) and
 * present in the template, the template's default language first, pages, then menus, then posts, then products
 * (only when the template requires Product and an importer for products is registered).
 *
 * One import context per language is shared by its importers, because a menu links to the pages the same context
 * imported. Every record an importer reports is stored in `core_site_template_records` inside the importer's own
 * transaction, and its `imported_hash` ({@see SiteTemplateRecord::contentHash()}) is written once the file is in.
 *
 * A failure removes every record of this run (importers that implement {@see RemovesImportedRecords} delete their
 * rows, then Core purges the uploads the run created) and stores TEMPLATE_CONTENT_FAILED on the run. Nothing is
 * published: the live home page, menus and layout stay as they are.
 */
class SiteTemplateContent
{
    public const CONTENT_FAILED = 'TEMPLATE_CONTENT_FAILED';
    /** A content file of the template needs an importer that no module on this site provides. */
    public const IMPORTER_MISSING = 'TEMPLATE_IMPORTER_MISSING';

    /** Content files in import order, with the importer id each one needs. */
    public const FILES = [
        'pages' => 'content.pages',
        'menus' => 'core.menus',
        'posts' => 'content.posts',
        'products' => 'product.products',
    ];

    /** Importers a template with pages and menus cannot do without. */
    public const REQUIRED_IMPORTERS = ['content.pages', 'core.menus'];

    public function __construct(
        private readonly TemplateImporterRegistry $importers,
        private readonly TemplateMedia $media,
        private readonly OrphanUploadPurgeService $uploads,
    ) {
    }

    /**
     * Importer ids the template's content files need that no enabled module registered yet (a module the run just
     * installed is loaded only by a fresh process).
     *
     * @return list<string>
     */
    public function missingImporters(SiteTemplateRun $run): array
    {
        $manifest = $this->manifest($run);
        $dir = RuntimeTemplates::versionDir($run->template, $run->version);
        $missing = [];
        foreach ($this->locales($run, $manifest) as $locale) {
            foreach ($this->files($manifest) as $file => $id) {
                if (is_file("{$dir}/content/{$locale}/{$file}.json") && ! $this->importers->has($id)) {
                    $missing[] = $id;
                }
            }
        }

        return array_values(array_unique($missing));
    }

    /**
     * Check, before anything is imported, that every importer the content files need is loaded.
     *
     * Returns true when the only missing importers belong to modules this run installed (their providers load in a
     * fresh process) and `$mayWait` allows one more continuation; false when nothing is missing.
     *
     * @throws SiteTemplateException TEMPLATE_IMPORTER_MISSING when no module on this site provides an importer
     */
    public function awaitImporters(SiteTemplateRun $run, bool $mayWait): bool
    {
        $missing = $this->missingImporters($run);
        if ($missing === []) {
            return false;
        }

        $installed = array_keys(array_filter((array) (($run->items ?? [])['modules'] ?? []), static fn ($m): bool => is_array($m) && ($m['state'] ?? null) === 'installed'));
        $pending = array_filter($missing, static fn (string $id): bool => in_array(self::moduleOf($id), $installed, true));
        if ($mayWait && count($pending) === count($missing)) {
            return true;
        }

        $files = array_values(array_map(static fn (string $id): string => (string) array_search($id, self::FILES, true), $missing));
        $message = 'This template comes with sample ' . implode(' and ', $files) . ', but no module on this website can add them. '
            . (count($pending) > 0 ? 'The module was installed but did not start; try again in a few minutes.' : 'Install the module that provides them, then try again.');
        $run->forceFill(['error_code' => self::IMPORTER_MISSING, 'error_detail' => ['importers' => $missing, 'files' => $files, 'message' => $message]])->save();

        throw new SiteTemplateException(self::IMPORTER_MISSING, $message);
    }

    /** The module that registers an importer id (`product.products` → Product). */
    private static function moduleOf(string $importerId): string
    {
        return ucfirst(strstr($importerId, '.', true) ?: $importerId);
    }

    /**
     * @throws SiteTemplateException TEMPLATE_CONTENT_FAILED (the run's records are already removed)
     */
    public function import(SiteTemplateRun $run): void
    {
        $manifest = $this->manifest($run);
        $dir = RuntimeTemplates::versionDir($run->template, $run->version);
        $locale = null;
        $file = null;

        try {
            foreach ($this->locales($run, $manifest) as $locale) {
                $context = $this->context($run, $dir, $locale);
                foreach ($this->files($manifest) as $file => $id) {
                    $path = "{$dir}/content/{$locale}/{$file}.json";
                    if (! is_file($path)) {
                        continue;
                    }
                    $importer = $this->importers->get($id);
                    if ($importer === null) {
                        throw new SiteTemplateException('importer_missing', "No module on this site imports template {$file}.");
                    }
                    $records = json_decode((string) file_get_contents($path), true);
                    if (! is_array($records)) {
                        throw new SiteTemplateException('content_invalid', "content/{$locale}/{$file}.json is not valid JSON.");
                    }
                    $importer->import($records, $context);
                    $this->writeHashes($run);
                }
            }
        } catch (Throwable $e) {
            $this->removeRecords($run);
            $reason = $e instanceof SiteTemplateException ? $e->code() : 'unexpected';
            Log::warning('Website template content import failed; the imported records were removed.', ['run' => $run->uuid, 'locale' => $locale, 'file' => $file, 'reason' => $reason, 'exception' => $e::class]);
            $detail = ['locale' => $locale, 'file' => $file, 'reason' => $reason];
            if ($e instanceof SiteTemplateException) {
                // Importer messages are written for people and never carry paths or secrets.
                $detail['message'] = $e->getMessage();
            }
            $run->forceFill(['error_code' => self::CONTENT_FAILED, 'error_detail' => $detail])->save();

            throw new SiteTemplateException(self::CONTENT_FAILED, 'The template content could not be imported.');
        }
    }

    /**
     * Delete every record this run created: each importer that can delete its rows gets the whole list, then the
     * uploads the run created are purged when nothing links to them any more. The record rows go last.
     */
    public function removeRecords(SiteTemplateRun $run): void
    {
        $records = SiteTemplateRecord::query()->where('run_id', $run->id)->orderByDesc('id')->get(['id', 'record_type', 'record_id']);
        if ($records->isEmpty()) {
            return;
        }
        $list = $records->map(static fn (SiteTemplateRecord $r): array => ['type' => (string) $r->record_type, 'id' => (int) $r->record_id])->all();

        // Reverse import order: products and posts, then menus (they point at pages), then pages.
        foreach (array_reverse(array_values(self::FILES)) as $id) {
            $importer = $this->importers->has($id) ? $this->importers->get($id) : null;
            if ($importer instanceof RemovesImportedRecords) {
                $importer->removeImported($list);
            }
        }

        foreach (array_filter($list, static fn (array $r): bool => $r['type'] === 'upload') as $record) {
            $upload = Upload::withTrashed()->find($record['id']);
            if ($upload !== null && ! $this->uploads->purgeIfOrphan($upload)) {
                Log::warning('Website template run: an upload it created is still linked and was kept.', ['run' => $run->uuid, 'upload' => $record['id']]);
            }
        }

        SiteTemplateRecord::query()->where('run_id', $run->id)->delete();
    }

    private function manifest(SiteTemplateRun $run): SiteTemplateManifest
    {
        return SiteTemplateManifest::fromFile(RuntimeTemplates::versionDir($run->template, $run->version) . '/template.json');
    }

    /**
     * Languages enabled on the site and present in the template, the default first.
     *
     * @return list<string>
     *
     * @throws SiteTemplateException when the template's default language is not enabled on the site
     */
    private function locales(SiteTemplateRun $run, SiteTemplateManifest $manifest): array
    {
        $default = (string) $manifest->languages['default'];
        $site = Language::query()->where('for_web', true)->pluck('path')->map(static fn ($p): string => (string) $p)->all();
        if (! in_array($default, $site, true)) {
            $run->forceFill(['error_code' => self::CONTENT_FAILED, 'error_detail' => ['reason' => 'default_language_missing', 'locale' => $default, 'message' => "The template is written in language {$default}, which is not turned on for this website."]])->save();

            throw new SiteTemplateException(self::CONTENT_FAILED, "Language {$default} is not enabled on this site.");
        }
        $available = array_values(array_intersect((array) $manifest->languages['available'], $site));

        return array_values(array_unique([$default, ...$available]));
    }

    /**
     * Content files with their importer ids; products only when the template requires Product.
     *
     * @return array<string, string>
     */
    private function files(SiteTemplateManifest $manifest): array
    {
        $files = self::FILES;
        if (! array_key_exists('Product', (array) ($manifest->requires['modules'] ?? []))) {
            unset($files['products']);
        }

        return $files;
    }

    private function context(SiteTemplateRun $run, string $dir, string $locale): TemplateImportContext
    {
        $media = $this->media;

        return new TemplateImportContext(
            $dir,
            $locale,
            static function (string $type, int $id, ?string $uuid) use ($run): void {
                // Inside the importer's transaction: a file that fails leaves no record row either.
                SiteTemplateRecord::query()->create([
                    'run_id' => $run->id,
                    'template' => $run->template,
                    'version' => $run->version,
                    'record_type' => $type,
                    'record_id' => $id,
                    'record_uuid' => $uuid,
                    'imported_hash' => '',
                ]);
            },
            static fn (string $packDir, string $relative, ?string $ownerType, ?int $ownerId): array => $media->importDetailed($packDir, $relative, $ownerType, $ownerId),
        );
    }

    /** Hash every record of the run imported so far that has no hash yet (its file is complete). */
    private function writeHashes(SiteTemplateRun $run): void
    {
        $pending = SiteTemplateRecord::query()->where('run_id', $run->id)->where('imported_hash', '')->get();
        foreach ($pending as $record) {
            $record->forceFill(['imported_hash' => SiteTemplateRecord::contentHash((string) $record->record_type, (int) $record->record_id)])->save();
        }
    }
}
