<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Foundation\Testing\RefreshDatabaseState;

/**
 * Boots the test application with chosen modules switched off, the way a site has them switched off: through the
 * status file, before any provider runs. Call bootWithModulesOff() before parent::setUp() and restoreModuleStates()
 * after parent::tearDown().
 *
 * RefreshDatabase migrates once per process, and a module that is off brings no tables. So the class starts with a new
 * database and leaves none behind: the next test class must not inherit one without the tables of the module.
 */
trait BootsWithModuleStates
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::forgetTheMigratedDatabase();
    }

    public static function tearDownAfterClass(): void
    {
        self::forgetTheMigratedDatabase();
        parent::tearDownAfterClass();
    }

    private static function forgetTheMigratedDatabase(): void
    {
        RefreshDatabaseState::$migrated = false;
        RefreshDatabaseState::$inMemoryConnections = [];
    }

    private string|false $statusesFileBefore = false;

    private ?string $statusesFileForTest = null;

    /**
     * @param list<string> $modules
     */
    private function bootWithModulesOff(array $modules): void
    {
        $this->statusesFileBefore = getenv('MODULES_STATUSES_FILE');
        $statuses = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/modules_statuses.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach ($modules as $module) {
            $statuses[$module] = false;
        }
        $this->bootWithStatuses($statuses);
    }

    /**
     * Only these modules are on, whatever the local modules_statuses.json says.
     *
     * @param list<string> $modules
     */
    private function bootWithOnlyModules(array $modules): void
    {
        $this->statusesFileBefore = getenv('MODULES_STATUSES_FILE');
        $this->bootWithStatuses(array_fill_keys($modules, true));
    }

    /**
     * @param array<string, bool> $statuses
     */
    private function bootWithStatuses(array $statuses): void
    {
        $this->statusesFileForTest = sys_get_temp_dir() . '/ispa-module-states-' . uniqid('', true) . '.json';
        file_put_contents($this->statusesFileForTest, json_encode($statuses, JSON_THROW_ON_ERROR));
        $this->useStatusesFile($this->statusesFileForTest);
    }

    private function restoreModuleStates(): void
    {
        $this->useStatusesFile($this->statusesFileBefore);
        if ($this->statusesFileForTest !== null) {
            @unlink($this->statusesFileForTest);
        }
    }

    private function useStatusesFile(string|false $path): void
    {
        if ($path === false) {
            putenv('MODULES_STATUSES_FILE');
            unset($_ENV['MODULES_STATUSES_FILE'], $_SERVER['MODULES_STATUSES_FILE']);

            return;
        }

        putenv('MODULES_STATUSES_FILE=' . $path);
        $_ENV['MODULES_STATUSES_FILE'] = $_SERVER['MODULES_STATUSES_FILE'] = $path;
    }
}
