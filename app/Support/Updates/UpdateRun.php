<?php

declare(strict_types=1);

namespace App\Support\Updates;

use Throwable;

/**
 * One update at work: holds the run lock, keeps the record ({@see UpdateRecord}) and moves the gate.
 *
 * Module installs and upgrades and the Core update all go through here, so one site never has two of them. The order of
 * an update is: begin → {@see self::phase()} for each step that must not be lost → {@see self::close()} when the
 * database change cannot run beside the old code → {@see self::activating()} around the switch of the live code →
 * {@see self::finish()}. After a crash {@see self::resume()} hands the record to the next process.
 */
final class UpdateRun
{
    /** Seconds the update waits for running jobs and commands to end; visitors are still served meanwhile. */
    public const BACKGROUND_WAIT_SECONDS = 600;

    /** Seconds the update waits for running requests to end; new ones are already refused. */
    public const WEB_WAIT_SECONDS = 60;

    /** Automatic attempts to carry a dead update on before it is held for a person. */
    public const MAX_ATTEMPTS = 3;

    /** Nothing of the site was touched yet. */
    public const STARTED = 'started';

    /** Files are being put beside the live ones. */
    public const PLACING = 'placing';

    /** The files are in place, not live; the database was not touched. */
    public const PLACED = 'placed';

    /** Migrations may have run, in part or in full. */
    public const MIGRATING = 'migrating';

    /** The database is verified to be what the new code needs. */
    public const MIGRATED = 'migrated';

    /** Permissions, settings and texts of the new version are in the database; the switch may be under way. */
    public const SYNCED = 'synced';

    /** The new code is live. There is no way back from here, only cleaning up. */
    public const LIVE = 'live';

    /** Decision about a held update: go on from the step it stopped at. */
    public const RETRY = 'retry';

    /** Decision about a held update: open the site with the version before. */
    public const REOPEN = 'reopen';

    private static ?self $current = null;

    /**
     * @param array<string, mixed> $record
     */
    private function __construct(private array $record, private readonly ?string $basePath)
    {
    }

    /**
     * @param array<string, mixed> $data what another process needs to carry this update on
     *
     * @throws UpdateBusyException
     */
    public static function begin(string $kind, string $name, ?string $from, string $to, array $data = [], ?string $basePath = null): self
    {
        if (! UpdateLocks::usable($basePath)) {
            throw new UpdateBusyException(UpdateBusyException::NOT_POSSIBLE, 'The update locks cannot be made in storage/framework.');
        }
        if (! UpdateLocks::acquireRun(0.5, $basePath)) {
            throw new UpdateBusyException(UpdateBusyException::ANOTHER_UPDATE, 'Another update of this site is at work.');
        }
        if (UpdateRecord::read($basePath) !== null) {
            UpdateLocks::releaseRun();
            throw new UpdateBusyException(UpdateBusyException::ANOTHER_UPDATE, 'An earlier update stopped halfway and has to be finished first.');
        }

        $run = new self([
            'id' => bin2hex(random_bytes(8)),
            'token' => bin2hex(random_bytes(16)),
            'kind' => $kind,
            'name' => $name,
            'from' => $from,
            'to' => $to,
            'phase' => self::STARTED,
            'gate' => UpdateRecord::GATE_OPEN,
            'started_at' => time(),
            'updated_at' => time(),
            'attempts' => 0,
            'php' => PHP_SAPI === 'cli' ? PHP_BINARY : null,
            'data' => $data,
        ], $basePath);

        return $run->adopt();
    }

    /**
     * Take over the record of an update whose process died. Null when there is no record or its updater is alive.
     *
     * A held update is taken only once a person decided about it ({@see self::decision()}); the attempts start again.
     */
    public static function resume(?string $basePath = null): ?self
    {
        if (UpdateRecord::read($basePath) === null || ! UpdateLocks::acquireRun(0.5, $basePath)) {
            return null;
        }
        $record = UpdateRecord::read($basePath);
        if ($record === null) {
            UpdateLocks::releaseRun();

            return null;
        }
        $decision = $record['decision'] ?? null;
        if ($record['gate'] === UpdateRecord::GATE_HELD && $decision === null) {
            UpdateLocks::releaseRun();

            return null;
        }
        $run = new self($record + ['attempts' => 0, 'data' => []], $basePath);
        $run->record['attempts'] = $record['gate'] === UpdateRecord::GATE_HELD ? 1 : (int) $run->record['attempts'] + 1;

        return $run->adopt();
    }

    /** The update this process is running, if any. */
    public static function current(): ?self
    {
        return self::$current;
    }

    /**
     * @return array<string, mixed>
     */
    public function record(): array
    {
        return $this->record;
    }

    /** What a person chose for this update after it was held: {@see self::RETRY}, {@see self::REOPEN} or null. */
    public function decision(): ?string
    {
        return $this->record['decision'] ?? null;
    }

    public function data(string $key, mixed $default = null): mixed
    {
        return $this->record['data'][$key] ?? $default;
    }

    public function isPhase(string ...$phases): bool
    {
        return in_array($this->record['phase'] ?? '', $phases, true);
    }

    public function gate(): string
    {
        return (string) $this->record['gate'];
    }

    /**
     * Record that the update reached $phase, before the work that phase names starts.
     *
     * @param array<string, mixed> $data merged into what is kept
     */
    public function phase(string $phase, array $data = []): void
    {
        $this->save(['phase' => $phase, 'data' => $data + (array) $this->record['data']]);
    }

    /**
     * Keep facts without changing the phase.
     *
     * @param array<string, mixed> $data
     */
    public function remember(array $data): void
    {
        $this->save(['data' => $data + (array) $this->record['data']]);
    }

    /**
     * The version before is being put back because of $code. Kept before the first file moves: when this process dies in
     * the middle, the files are of two versions, and the only way on is back ({@see self::goingBack()}).
     */
    public function goBack(string $code): void
    {
        try {
            $this->remember(['going_back' => $code]);
        } catch (Throwable) {
            // A full disk, for instance, must not keep the old files away.
        }
    }

    /** Why the version before is being put back ({@see self::goBack()}), or null. */
    public function goingBack(): ?string
    {
        $code = $this->data('going_back');

        return is_string($code) ? $code : null;
    }

    /**
     * Stop everything that runs code of this site and keep it stopped: first workers, the scheduler and commands while
     * visitors are still served, then requests. When something does not end in time the site opens again unchanged.
     *
     * @param bool $anyway close even when something does not end in time: the code has to be put back now
     *
     * @throws UpdateBusyException
     */
    public function close(?float $backgroundSeconds = null, ?float $webSeconds = null, bool $anyway = false): void
    {
        if ($this->gate() === UpdateRecord::GATE_CLOSED) {
            return;
        }
        // The job or request this update runs in is work of the site too; it does nothing but update from here on.
        UpdateLocks::releaseShares();
        foreach ([
            [UpdateRecord::GATE_BACKGROUND, UpdateLocks::BACKGROUND, $backgroundSeconds ?? self::BACKGROUND_WAIT_SECONDS],
            [UpdateRecord::GATE_CLOSED, UpdateLocks::WEB, $webSeconds ?? self::WEB_WAIT_SECONDS],
            // A request served until now may have started a command of its own.
            [UpdateRecord::GATE_CLOSED, UpdateLocks::BACKGROUND, $webSeconds ?? self::WEB_WAIT_SECONDS],
        ] as [$gate, $kind, $seconds]) {
            $this->save(['gate' => $gate]);
            if (! UpdateLocks::drain($kind, $seconds, $this->basePath) && ! $anyway) {
                $this->save(['gate' => UpdateRecord::GATE_OPEN]);
                throw new UpdateBusyException(UpdateBusyException::STILL_WORKING, $kind === UpdateLocks::BACKGROUND
                    ? 'A background job or command of this site is still running; the update did not start.'
                    : 'A request to this site is still running; the update did not start.');
            }
        }
    }

    /** Let requests wait a moment while the live code is switched. A closed site stays closed. */
    public function activating(): void
    {
        if ($this->gate() !== UpdateRecord::GATE_CLOSED) {
            $this->save(['gate' => UpdateRecord::GATE_ACTIVATING]);
        }
    }

    /** The live code changed: processes that run the old one have to stop. */
    public function switched(): void
    {
        UpdateRecord::newGeneration($this->basePath);
    }

    public function open(): void
    {
        if ($this->gate() !== UpdateRecord::GATE_OPEN) {
            $this->save(['gate' => UpdateRecord::GATE_OPEN]);
        }
    }

    /**
     * A process this update started found the site ready before its parent goes on: open it now. Does nothing in a
     * process that is not part of the update at work.
     */
    public static function openFromChild(?string $basePath = null): void
    {
        $record = UpdateRecord::read($basePath);
        $token = getenv(UpdateGate::RUN_ENV);
        if ($record === null || $token === false || $token === '' || ! hash_equals((string) ($record['token'] ?? ''), $token)) {
            return;
        }
        UpdateRecord::write(['gate' => UpdateRecord::GATE_OPEN, 'updated_at' => time()] + $record, $basePath);
        UpdateRecord::newGeneration($basePath);
    }

    /** Take over what a process of this update wrote into the record ({@see self::openFromChild()}). */
    public function reload(): void
    {
        $record = UpdateRecord::read($this->basePath);
        if (($record['id'] ?? null) === $this->record['id']) {
            $this->record = $record;
        }
    }

    /** A person decided about a held update; whoever may carry it on does so ({@see self::resume()}). */
    public static function decide(string $decision, ?string $basePath = null): bool
    {
        if ((UpdateRecord::read($basePath)['gate'] ?? null) !== UpdateRecord::GATE_HELD || ! UpdateLocks::acquireRun(0.5, $basePath)) {
            return false;
        }
        try {
            $record = UpdateRecord::read($basePath);
            if (($record['gate'] ?? null) !== UpdateRecord::GATE_HELD) {
                return false;
            }
            UpdateRecord::write(['decision' => $decision, 'updated_at' => time()] + $record, $basePath);

            return true;
        } finally {
            UpdateLocks::releaseRun();
        }
    }

    /**
     * Neither version is known to fit the database as it is now: keep the site closed until a person decides.
     */
    public function hold(string $code): void
    {
        $this->save(['gate' => UpdateRecord::GATE_HELD, 'held_code' => $code, 'held_at' => time(), 'decision' => null]);
        $this->leave();
    }

    /** Somebody carries a held update on: nobody else gets in any more, not even to look at it. */
    public function shut(): void
    {
        if ($this->gate() === UpdateRecord::GATE_HELD) {
            $this->save(['gate' => UpdateRecord::GATE_CLOSED]);
        }
    }

    /** File the migrating process of this update keeps its progress in; it outlives a crash and goes with the record. */
    public function resultFile(): string
    {
        return UpdateRecord::dir($this->basePath) . '/ispa-update-' . $this->record['id'] . '.json';
    }

    /** Try again later without counting this attempt: something this update has to wait for is still at work. */
    public function postpone(): void
    {
        $this->save(['attempts' => max(0, (int) $this->record['attempts'] - 1)]);
        $this->leave();
    }

    /** The update is over, either way: open the site and forget the record. */
    public function finish(): void
    {
        UpdateRecord::clear($this->basePath);
        if (is_file($this->resultFile())) {
            @unlink($this->resultFile());
        }
        $this->leave();
    }

    /** Let go of the run lock without touching the record (a held update, or a process that gives up its turn). */
    public function leave(): void
    {
        self::$current = null;
        foreach ([UpdateGate::RUN_ENV] as $name) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        }
        UpdateLocks::releaseRun();
    }

    /**
     * Become the current update; processes started from here on carry its token and pass the gate.
     */
    private function adopt(): self
    {
        try {
            $this->save([]);
        } catch (Throwable $e) {
            UpdateLocks::releaseRun();
            throw $e;
        }
        $token = (string) $this->record['token'];
        putenv(UpdateGate::RUN_ENV . '=' . $token);
        $_ENV[UpdateGate::RUN_ENV] = $_SERVER[UpdateGate::RUN_ENV] = $token;

        return self::$current = $this;
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function save(array $changes): void
    {
        $record = $changes + $this->record;
        $record['updated_at'] = time();
        UpdateRecord::write($record, $this->basePath);
        $this->record = $record;
    }
}
