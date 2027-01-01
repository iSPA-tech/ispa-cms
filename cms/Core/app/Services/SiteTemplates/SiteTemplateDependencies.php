<?php

declare(strict_types=1);

namespace Cms\Core\Services\SiteTemplates;

use App\Models\User;
use App\Support\SiteTemplates\SiteTemplateException;
use Cms\Core\Models\ModuleInstall;
use Cms\Core\Models\SiteTemplateRun;
use Cms\Core\Models\Widget;
use Cms\Core\Services\Modules\Install\InstallPreflight;
use Cms\Core\Services\Modules\Install\InstallRecorder;
use Cms\Core\Services\Modules\Install\InstallRunDispatcher;
use Cms\Core\Services\Modules\Install\ModuleCatalog;
use Cms\Core\Services\Modules\Install\ModuleVersionConstraint;
use Cms\Core\Services\Modules\Install\PreflightResult;
use Cms\Core\Services\Modules\Packages\ReleaseManifest;
use Cms\Core\Services\Platform\PlatformHubException;
use Cms\Core\Services\Widget\Hub\WidgetBundleUntrusted;
use Cms\Core\Services\Widget\Hub\WidgetHubException;
use Cms\Core\Services\Widget\Hub\WidgetHubInstaller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The modules and widgets a website template needs, read from its signed release manifest.
 *
 * Modules: each required module the site lacks, or has below the template's constraint, is installed as an ordinary
 * `core_module_installs` row (same preflight, recorder and dispatcher as the admin Modules page), one at a time. The
 * run is not an install row, so it never blocks its own installs. {@see self::modules()} never waits in-process: it
 * answers {@see self::WAIT} while a row runs, and the job asks again later. Progress lives in the run's `items`.
 *
 * Widgets: a missing widget is downloaded from the hub; a hub widget without some required designs is updated; a hub
 * widget with all of them is left alone; a site-made copy without them stops the run with TEMPLATE_WIDGET_FAILED.
 */
class SiteTemplateDependencies
{
    public const MODULE_FAILED = 'TEMPLATE_MODULE_FAILED';
    public const WIDGET_FAILED = 'TEMPLATE_WIDGET_FAILED';

    /** Every required module is there and was there before this hop: go on with the widgets. */
    public const DONE = 'done';
    /** An install row is running (or another install holds the site): ask again later. */
    public const WAIT = 'wait';
    /** The last install finished: continue in a fresh process so the new module's providers and importers load. */
    public const RELOAD = 'reload';

    /** Seconds the run waits for install rows at most: an unclaimed row expires, a claimed one goes stale. */
    public static function maxWaitSeconds(): int
    {
        return InstallRunDispatcher::staleClaimSeconds() + InstallRunDispatcher::UNCLAIMED_EXPIRE_SECONDS;
    }

    public function __construct(
        private readonly ModuleCatalog $catalog,
        private readonly InstallRunDispatcher $dispatcher,
        private readonly InstallRecorder $recorder,
        private readonly WidgetHubInstaller $widgets,
    ) {
    }

    /**
     * Where a module is installed on this site (the module catalog's answer).
     *
     * @return array{installed: string, enabled: bool, installed_version: ?string}
     */
    protected function installedState(string $name): array
    {
        return $this->catalog->installedState($name);
    }

    /**
     * Hub catalog entries.
     *
     * @return list<array{name: string, versions: list<array<string, mixed>>}>
     *
     * @throws PlatformHubException
     */
    protected function hubEntries(): array
    {
        return $this->catalog->hubEntries();
    }

    /** The admin install preflight for one module version. */
    protected function preflight(string $name, string $version): PreflightResult
    {
        return app(InstallPreflight::class)->check($name, $version);
    }

    /**
     * One pass over the required modules.
     *
     * @return self::DONE|self::WAIT|self::RELOAD
     *
     * @throws SiteTemplateException TEMPLATE_MODULE_FAILED
     */
    public function modules(SiteTemplateRun $run, ReleaseManifest $manifest): string
    {
        $items = (array) ($run->items ?? []);
        $state = (array) ($items['modules'] ?? []);

        foreach ($manifest->requires as $name => $constraint) {
            if ($name === 'core') {
                continue;
            }
            $name = (string) $name;
            $constraint = (string) $constraint;
            $entry = (array) ($state[$name] ?? []);

            if (isset($entry['install'])) {
                $install = ModuleInstall::query()->where('uuid', $entry['install'])->first();
                if ($install === null || $install->status === ModuleInstall::STATUS_FAILED) {
                    $this->failModule($run, $name, 'install_failed', "Module {$name} could not be installed; the module install list shows why.", ['install_error' => $install?->error_code]);
                }
                if ($install->status !== ModuleInstall::STATUS_SUCCEEDED) {
                    return $this->wait($run, $items);
                }
                if (($entry['state'] ?? null) !== 'installed') {
                    $state[$name] = ['state' => 'installed', 'install' => $entry['install'], 'version' => $entry['version'] ?? null];
                    $items['modules'] = $state;
                    $items['modules_changed'] = true;
                    $this->save($run, $items);
                }

                continue;
            }

            $present = $this->installedState($name);
            if ($present['installed'] !== 'none' && $present['installed_version'] !== null
                && ModuleVersionConstraint::satisfies((string) $present['installed_version'], $constraint, $present['installed_api'] ?? 1)) {
                if (! $present['enabled']) {
                    $this->failModule($run, $name, 'disabled', "Module {$name} is on this site but turned off. Turn it on in Modules, then try again.");
                }
                continue;
            }

            return $this->startInstall($run, $items, $name, $constraint);
        }

        if (($items['modules_changed'] ?? false) === true) {
            unset($items['modules_changed'], $items['waiting_since']);
            $this->save($run, $items);

            return self::RELOAD;
        }

        return self::DONE;
    }

    /**
     * Make every required widget design available on this site.
     *
     * @throws SiteTemplateException TEMPLATE_WIDGET_FAILED
     */
    public function widgets(SiteTemplateRun $run, ReleaseManifest $manifest): void
    {
        $actor = (int) ($run->requested_by ?? 0);
        $items = (array) ($run->items ?? []);

        foreach ((array) ($manifest->widgets ?? []) as $key => $themeKeys) {
            $key = (string) $key;
            $themeKeys = array_values(array_map('strval', (array) $themeKeys));
            $widget = Widget::query()->where('widget_key', $key)->first();

            try {
                if ($widget === null) {
                    $widget = $this->widgets->download($key, $actor);
                    $action = 'downloaded';
                } elseif ($this->missingDesigns($widget, $themeKeys) === []) {
                    $action = 'present';
                } elseif (! $widget->isHub()) {
                    $this->failWidget($run, $key, 'site_copy', "Widget {$key} on this site is a copy made here and does not have the designs this template needs. Rename or remove that copy, then try again.");
                } else {
                    $widget = $this->widgets->update((int) $widget->id, $actor);
                    $action = 'updated';
                }
            } catch (WidgetHubException $e) {
                $this->failWidget($run, $key, $e->errorCode, "Widget {$key} could not be downloaded from the iSPA hub.");
            } catch (WidgetBundleUntrusted) {
                $this->failWidget($run, $key, 'untrusted', "Widget {$key} from the hub did not pass the signature check.");
            }

            $missing = $this->missingDesigns($widget->refresh(), $themeKeys);
            if ($missing !== []) {
                $this->failWidget($run, $key, 'designs_missing', "Widget {$key} does not have every design this template needs, even after the update.", ['designs' => $missing]);
            }
            $items['widgets'][$key] = $action;
        }

        $this->save($run, $items);
    }

    /** @return list<string> */
    private function missingDesigns(Widget $widget, array $themeKeys): array
    {
        $have = $widget->template()->pluck('theme_key')->map(static fn ($k): string => (string) $k)->all();

        return array_values(array_diff($themeKeys, $have));
    }

    /**
     * Record and queue the install of one module, the way the admin Modules page does.
     *
     * @return self::WAIT
     */
    private function startInstall(SiteTemplateRun $run, array $items, string $name, string $constraint): string
    {
        $lock = Cache::lock(InstallRunDispatcher::startLockKey(), 60);
        if (! $lock->get()) {
            return $this->wait($run, $items);
        }

        try {
            // Another install (a person's, or a previous module of this run being closed) holds the site: wait.
            if ($this->dispatcher->hasUnfinished()) {
                return $this->wait($run, $items);
            }
            $user = $run->requested_by !== null ? User::query()->find($run->requested_by) : null;
            if ($user === null) {
                $this->failModule($run, $name, 'no_user', "Module {$name} needs to be installed, but the person who started this template is no longer on this site.");
            }

            try {
                $version = $this->pickVersion($name, $constraint);
                $check = $version === null ? null : $this->preflight($name, $version);
            } catch (PlatformHubException $e) {
                $this->failModule($run, $name, 'hub_unavailable', "The module list could not be read from the iSPA hub, so module {$name} was not installed. Try again in a few minutes.", ['hub' => $e->reason()]);
            }
            if ($version === null) {
                $this->failModule($run, $name, 'not_available', "Module {$name} ({$constraint}) is not available to this site from the iSPA hub. It may need to be bought first.");
            }
            if (! $check->canInstall()) {
                $this->failModule($run, $name, 'blocked', "Module {$name} {$version} cannot be installed: " . (string) ($check->blocking[0]['message'] ?? 'the install checks failed.'), ['blocking' => $check->blockingCodes()]);
            }
            $needsConfirmation = array_intersect($check->warningCodes(), [InstallPreflight::WARN_IRREVERSIBLE, InstallPreflight::WARN_THIRD_PARTY_FIRST_INSTALL]);
            if ($needsConfirmation !== []) {
                $this->failModule($run, $name, 'confirmation_required', "Module {$name} {$version} needs a confirmation. Install it from the Modules page first, then try again.", ['warnings' => array_values($needsConfirmation)]);
            }

            $install = $this->recorder->record($user, $name, $version, ModuleInstall::SOURCE_HUB, $check);
            $install->forceFill(['step_message' => "Started by website template {$run->template}."])->save();
        } finally {
            $lock->release();
        }

        $this->dispatcher->dispatch($install);
        $items['modules'][$name] = ['state' => 'installing', 'install' => (string) $install->uuid, 'version' => $version];
        $items['waiting_since'] = Carbon::now()->getTimestamp();
        $this->save($run, $items);
        Log::info('Website template run queued a module install.', ['run' => $run->uuid, 'module' => $name, 'version' => $version]);

        return self::WAIT;
    }

    /** Newest version on the hub that is not revoked and satisfies the constraint; null when there is none. */
    private function pickVersion(string $name, string $constraint): ?string
    {
        $best = null;
        foreach ($this->hubEntries() as $entry) {
            if ($entry['name'] !== $name) {
                continue;
            }
            foreach ($entry['versions'] as $candidate) {
                $number = (string) $candidate['version'];
                if (! ($candidate['revoked'] ?? false) && ModuleVersionConstraint::satisfies($number, $constraint, $candidate['api'] ?? 1)
                    && ($best === null || ModuleVersionConstraint::compare($number, $best) > 0)) {
                    $best = $number;
                }
            }
        }

        return $best;
    }

    /** @return self::WAIT */
    private function wait(SiteTemplateRun $run, array $items): string
    {
        $since = (int) ($items['waiting_since'] ?? 0);
        if ($since === 0) {
            $items['waiting_since'] = Carbon::now()->getTimestamp();
            $this->save($run, $items);
        } elseif (Carbon::now()->getTimestamp() - $since > self::maxWaitSeconds()) {
            $this->failModule($run, null, 'timeout', 'A module install did not finish in time. Check the module install list, then try again.');
        }

        return self::WAIT;
    }

    private function save(SiteTemplateRun $run, array $items): void
    {
        $run->forceFill(['items' => $items])->save();
    }

    private function failModule(SiteTemplateRun $run, ?string $module, string $reason, string $message, array $extra = []): never
    {
        $run->forceFill(['error_code' => self::MODULE_FAILED, 'error_detail' => ['module' => $module, 'reason' => $reason, 'message' => $message] + $extra])->save();

        throw new SiteTemplateException(self::MODULE_FAILED, $message);
    }

    private function failWidget(SiteTemplateRun $run, string $widget, string $reason, string $message, array $extra = []): never
    {
        $run->forceFill(['error_code' => self::WIDGET_FAILED, 'error_detail' => ['widget' => $widget, 'reason' => $reason, 'message' => $message] + $extra])->save();

        throw new SiteTemplateException(self::WIDGET_FAILED, $message);
    }
}
