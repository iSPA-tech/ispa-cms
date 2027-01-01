<?php

declare(strict_types=1);

namespace Cms\Core\Services\Updates;

use App\Support\Updates\CoreMarker;
use App\Support\Updates\UpdateGate;
use App\Support\Updates\UpdateLocks;
use App\Support\Updates\UpdateRecord;
use App\Support\Updates\UpdateRun;
use Cms\Core\Console\Commands\UpdateMigrateCommand;
use Cms\Core\Jobs\UpdateBatch\AdvanceUpdateBatchJob;
use Cms\Core\Services\CoreUpgrade\CoreRunnerLauncher;
use Cms\Core\Services\CoreUpgrade\CoreRunnerTick;
use Cms\Core\Services\CoreUpgrade\CoreUpgrader;
use Cms\Core\Services\Modules\Install\ModuleInstaller;
use Cms\Core\Services\Modules\Install\ModuleUninstaller;
use Illuminate\Support\Facades\Log;

/**
 * Where the update of this site stands, and how one whose process died, or that waits for a decision, goes on.
 *
 * The update itself knows how to continue ({@see ModuleInstaller::resume()}); this class only decides whether somebody
 * has to, and takes the turn. A living updater holds the run lock, so its turn can never be taken.
 */
class SiteUpdateRecovery
{
    /** No update. */
    public const NONE = 'none';

    /** An updater is at work. */
    public const RUNNING = 'running';

    /** The updater died; the next minute of the scheduler carries the update on. */
    public const INTERRUPTED = 'interrupted';

    /** A person has to choose between trying again and the version before. */
    public const HELD = 'held';

    public function __construct(private readonly ?CoreUpgrader $core = null, private readonly ?CoreRunnerLauncher $launcher = null)
    {
    }

    /**
     * @return array{state: string, kind?: string, name?: string, from?: ?string, to?: ?string, phase?: string, closed?: bool, started_at?: ?int, updated_at?: ?int, attempts?: int, code?: ?string, migration?: ?string, error?: ?string, can_reopen?: bool, decision?: ?string, install?: ?string}
     */
    public function state(): array
    {
        $record = UpdateGate::record();
        if ($record === null) {
            return ['state' => self::NONE];
        }
        $data = (array) ($record['data'] ?? []);
        $phase = (string) ($record['phase'] ?? '');

        return [
            'state' => match (true) {
                $record['gate'] === UpdateRecord::GATE_HELD => self::HELD,
                // An older updater left this marker; it holds the runner's lock for as long as it lives.
                ($record['kind'] ?? '') === CoreMarker::KIND => CoreRunnerTick::lockHeld(base_path()) ? self::RUNNING : self::INTERRUPTED,
                UpdateLocks::runTaken() => self::RUNNING,
                default => self::INTERRUPTED,
            },
            'kind' => (string) ($record['kind'] ?? ''),
            'name' => (string) ($record['name'] ?? ''),
            'from' => $record['from'] ?? ($data['candidate']['old_version'] ?? null),
            'to' => $record['to'] ?? null,
            'phase' => $phase,
            'closed' => in_array($record['gate'], [UpdateRecord::GATE_CLOSED, UpdateRecord::GATE_HELD], true),
            'started_at' => $record['started_at'] ?? null,
            'updated_at' => $record['updated_at'] ?? null,
            'attempts' => (int) ($record['attempts'] ?? 0),
            'code' => $record['held_code'] ?? null,
            'migration' => $data['failed_migration'] ?? null,
            'error' => $data['failure'] ?? null,
            'can_reopen' => $record['gate'] === UpdateRecord::GATE_HELD && $phase !== UpdateRun::LIVE,
            // Decided, and not picked up yet by the process that may write the files.
            'decision' => $record['decision'] ?? null,
            'install' => $data['install'] ?? null,
        ];
    }

    /**
     * The scheduler's turn: carry on a dead update, or a held one a person decided about. A decision made in the admin
     * is carried out here too, by the user who may write the files.
     *
     * @return string the state it is in now
     */
    public function auto(): string
    {
        $record = UpdateRecord::read();
        // A held one is taken only after a person decided about it.
        $run = $record === null ? null : UpdateRun::resume();
        if ($run === null) {
            $state = $this->state();
            if ($state['state'] === self::INTERRUPTED && $state['kind'] === CoreMarker::KIND) {
                // Only the runner may put the files of an older updater back, and only the code owner may be the runner.
                ($this->launcher ?? new CoreRunnerLauncher())->startRunner();
            }

            return $state['state'];
        }
        if ($run->decision() !== UpdateRun::REOPEN && (int) $run->record()['attempts'] > UpdateRun::MAX_ATTEMPTS && $run->isPhase(UpdateRun::MIGRATING, UpdateRun::MIGRATED, UpdateRun::SYNCED)) {
            // Every attempt died. Going on in circles with the site closed helps nobody.
            $run->remember(['failure' => 'The update process stopped ' . UpdateRun::MAX_ATTEMPTS . ' times without an answer.',
                'failed_migration' => UpdateMigrateCommand::readResult($run->resultFile())['running']]);
            $run->hold(ModuleInstaller::ERROR_INTERRUPTED);

            return self::HELD;
        }

        return $this->go($run, $run->decision() === UpdateRun::REOPEN);
    }

    /** A person chose to try the held update again, from the step it stopped at. */
    public function retry(): string
    {
        return $this->decided(UpdateRun::RETRY);
    }

    /** A person chose to open the site with the version before, knowing that migrations of the new one ran. */
    public function reopen(): string
    {
        return $this->decided(UpdateRun::REOPEN);
    }

    private function decided(string $decision): string
    {
        return UpdateRun::decide($decision) ? $this->auto() : $this->state()['state'];
    }

    private function go(UpdateRun $run, bool $reopen): string
    {
        Log::warning('An unfinished site update is carried on.', ['kind' => $run->record()['kind'], 'name' => $run->record()['name'], 'phase' => $run->record()['phase'], 'reopen' => $reopen]);
        switch ($run->record()['kind']) {
            case ModuleInstaller::RUN_KIND:
                $run->shut();
                app(ModuleInstaller::class)->resume($run, $reopen);
                AdvanceUpdateBatchJob::kick();
                break;
            case ModuleUninstaller::RUN_KIND:
                $run->shut();
                app(ModuleInstaller::class)->uninstaller()->resume($run);
                AdvanceUpdateBatchJob::kick();
                break;
            case CoreUpgrader::RUN_KIND:
                ($this->core ?? app(CoreUpgrader::class))->resume($run, $reopen);
                break;
            default:
                // Nobody can tell what this was; a person who looked at the site may still open it.
                $reopen ? $run->finish() : $run->hold('SITE_UPDATE_UNKNOWN');
        }

        return $this->state()['state'];
    }
}
