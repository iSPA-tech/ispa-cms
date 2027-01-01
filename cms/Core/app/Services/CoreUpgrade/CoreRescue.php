<?php

declare(strict_types=1);

namespace Cms\Core\Services\CoreUpgrade;

/**
 * A way back for the seconds in which an in-place Core update replaces files.
 *
 * When the updater is killed there, the code is half old and half new, possibly without a `vendor/`, and nothing that
 * boots the application can be relied on to repair it. So the updater leaves a script that needs nothing but PHP:
 * `ispa` and `artisan` run it before they load anything ({@see self::FILE}). It puts the old files back and removes
 * itself; the update record then lets the old code close the rest ({@see CoreUpgrader::resume()}). While the updater is
 * alive it holds the runner lock, and the script does nothing.
 */
final class CoreRescue
{
    /** In the folder only the code owner can enter, so nobody else can change or read it. */
    public const FILE = CoreUpgrader::RUNNER_DIR . '/rescue.php';

    /**
     * @param list<array{path: string, old: string}> $aside folders that are renamed aside
     * @param list<string> $added files the update adds
     */
    public static function write(string $base, string $tar, array $aside, array $added): void
    {
        $facts = var_export(['tar' => $tar, 'aside' => $aside, 'added' => $added], true);
        $path = $base . '/' . self::FILE;
        $temp = $path . '.tmp-' . bin2hex(random_bytes(6));
        $code = str_replace('__FACTS__', $facts, self::CODE);
        if (@file_put_contents($temp, $code) !== strlen($code) || ! @chmod($temp, 0600) || ! @rename($temp, $path)) {
            @unlink($temp);
            throw new CoreUpgradeException('CORE_STAGING', 'Cannot write the rescue script of the update.');
        }
    }

    public static function drop(string $base): void
    {
        if (is_file($base . '/' . self::FILE)) {
            unlink($base . '/' . self::FILE);
        }
    }

    private const CODE = <<<'PHP'
<?php

// Written by the Core updater just before it replaced files, removed right after. Still here: it was killed in between.
(static function (): void {
    $facts = __FACTS__;
    $base = dirname(__DIR__);
    $lock = @fopen($base.'/storage/app/ispa/core-runner.lock', 'c');
    if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
        return; // The updater is alive.
    }
    $remove = static function (string $path) use (&$remove): void {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        foreach (@scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $remove($path.'/'.$entry);
            }
        }
        @rmdir($path);
    };
    foreach ($facts['aside'] as $item) {
        if (is_dir($base.'/'.$item['old']) || is_link($base.'/'.$item['old'])) {
            $remove($base.'/'.$item['path']);
            rename($base.'/'.$item['old'], $base.'/'.$item['path']);
        }
    }
    foreach ($facts['added'] as $path) {
        @unlink($base.'/'.$path);
    }
    try {
        (new PharData($facts['tar']))->extractTo($base, null, true);
    } catch (Throwable $e) {
        fwrite(STDERR, 'The files of the interrupted Core update could not be put back: '.$e->getMessage()."\n");
        exit(1);
    }
    @unlink($base.'/.core-upgrade-backup');
    foreach (['packages.php', 'services.php'] as $cached) {
        @unlink($base.'/bootstrap/cache/'.$cached);
    }
    unlink(__FILE__);
    fclose($lock);
})();
PHP;
}
