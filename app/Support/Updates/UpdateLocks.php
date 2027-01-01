<?php

declare(strict_types=1);

namespace App\Support\Updates;

/**
 * File locks that tell an update which processes still run code of this site, and which process is the update.
 *
 * Every request holds a shared lock on the web file and every command or queue job one on the background file. The
 * update takes the exclusive lock of a file to learn that nobody is left ({@see self::drain()}); it does so after the
 * gate closed, so nobody new comes in. The updater itself holds the run lock from start to end.
 *
 * The operating system drops a lock with the process that held it, also after `kill -9`. So "the run lock is free"
 * means the updater is dead, without a timeout to guess. The files live on the site's own disk: a site served by
 * several machines cannot be drained this way (such a site is updated by its deploy).
 */
final class UpdateLocks
{
    public const WEB = 'web';

    public const BACKGROUND = 'background';

    private const FILES = [
        self::WEB => 'ispa-activity-web.lock',
        self::BACKGROUND => 'ispa-activity-background.lock',
    ];

    private const RUN_FILE = 'ispa-update.lock';

    private const POLL_MICROSECONDS = 50_000;

    /** @var array<string, resource> kind => open handle holding the shared lock */
    private static array $shares = [];

    /** @var resource|null */
    private static $run = null;

    /**
     * Count this process as running code of the site. False only while an update holds the file exclusively, which
     * means the gate is closing: the caller reads the gate again.
     */
    public static function share(string $kind, ?string $basePath = null): bool
    {
        if (isset(self::$shares[$kind])) {
            return true;
        }
        $handle = self::open(self::FILES[$kind], $basePath);
        if ($handle === null) {
            return true; // No lock file can be made here: the update refuses to start on such a site ({@see self::usable()}).
        }
        for ($try = 0; $try < 10; $try++) {
            if (flock($handle, LOCK_SH | LOCK_NB)) {
                self::$shares[$kind] = $handle;
                putenv(UpdateGate::WORK_ENV . '=1');
                $_SERVER[UpdateGate::WORK_ENV] = '1'; // Symfony's Process passes on only what is here too.

                return true;
            }
            usleep(5_000);
        }
        fclose($handle);

        return false;
    }

    public static function releaseShares(): void
    {
        foreach (self::$shares as $handle) {
            fclose($handle);
        }
        self::$shares = [];
        putenv(UpdateGate::WORK_ENV);
        unset($_SERVER[UpdateGate::WORK_ENV]);
    }

    /** Whether this process counts as running code of the site. */
    public static function sharing(string $kind): bool
    {
        return isset(self::$shares[$kind]);
    }

    /**
     * Wait until no process holds a share of $kind. The gate must already refuse new ones. False when some process was
     * still at work after $seconds.
     */
    public static function drain(string $kind, float $seconds, ?string $basePath = null): bool
    {
        $handle = self::open(self::FILES[$kind], $basePath);
        if ($handle === null) {
            return false;
        }
        $until = microtime(true) + $seconds;
        do {
            if (flock($handle, LOCK_EX | LOCK_NB)) {
                fclose($handle);

                return true;
            }
            usleep(self::POLL_MICROSECONDS);
        } while (microtime(true) < $until);
        fclose($handle);

        return false;
    }

    /** Become the one updater of this site; false when another process is. Held until {@see self::releaseRun()} or exit. */
    public static function acquireRun(float $seconds = 0.5, ?string $basePath = null): bool
    {
        if (self::$run !== null) {
            return false;
        }
        $handle = self::open(self::RUN_FILE, $basePath);
        if ($handle === null) {
            return false;
        }
        $until = microtime(true) + $seconds;
        do {
            if (flock($handle, LOCK_EX | LOCK_NB)) {
                self::$run = $handle;

                return true;
            }
            usleep(self::POLL_MICROSECONDS);
        } while (microtime(true) < $until);
        fclose($handle);

        return false;
    }

    public static function releaseRun(): void
    {
        if (self::$run !== null) {
            fclose(self::$run);
            self::$run = null;
        }
    }

    /** Whether some process (this one included) is the updater now. */
    public static function runTaken(?string $basePath = null): bool
    {
        if (self::$run !== null) {
            return true;
        }
        $handle = self::open(self::RUN_FILE, $basePath);
        if ($handle === null) {
            return false;
        }
        $free = flock($handle, LOCK_EX | LOCK_NB);
        fclose($handle);

        return ! $free;
    }

    /** Whether every lock file exists or can be made, so an update can trust what they say. */
    public static function usable(?string $basePath = null): bool
    {
        foreach ([...array_values(self::FILES), self::RUN_FILE] as $file) {
            $handle = self::open($file, $basePath);
            if ($handle === null) {
                return false;
            }
            fclose($handle);
        }

        return true;
    }

    /**
     * Open for reading when the file exists: the web user and the command-line user can differ and a lock needs no
     * write access. `e` closes the handle in child processes, so a child never keeps its parent's lock alive.
     *
     * @return resource|null
     */
    private static function open(string $file, ?string $basePath)
    {
        $path = UpdateRecord::dir($basePath) . '/' . $file;
        if (! is_file($path) && is_writable(dirname($path))) {
            $made = @fopen($path, 'ce');
            if ($made !== false) {
                @chmod($path, 0644);
                fclose($made);
            }
        }
        $handle = is_file($path) ? @fopen($path, 're') : false;

        return $handle === false ? null : $handle;
    }
}
