<?php

declare(strict_types=1);

namespace Cms\Core\Tests\Support;

use App\Support\Updates\UpdateRecord;
use Cms\Core\Services\Modules\Install\InterruptedMigration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Mockery;
use Nwidart\Modules\Facades\Module as ModuleFacade;
use Nwidart\Modules\Laravel\Module;

/** Runs `cms:update-migrate` on a module that exists only for one test, on whatever database the test uses. */
trait MigratesProbeModule
{
    protected string $probeDir;

    protected function setUpProbe(): void
    {
        $this->probeDir = (string) realpath(sys_get_temp_dir()) . '/update-migrate-' . bin2hex(random_bytes(6));
        File::makeDirectory($this->probeDir . '/state', 0755, true);
        UpdateRecord::useDir($this->probeDir . '/state');
        $this->probeModule('1.1.0');
    }

    protected function tearDownProbe(): void
    {
        UpdateRecord::useDir(null);
        // A test that is skipped before setUpProbe() has nothing to remove.
        isset($this->probeDir) && File::deleteDirectory($this->probeDir);
    }

    protected function probeModule(string $version): void
    {
        File::ensureDirectoryExists($this->probeDir . '/Probe/database/migrations');
        file_put_contents($this->probeDir . '/Probe/module.json', json_encode(['name' => 'Probe', 'version' => $version]));
        $module = new Module($this->app, 'Probe', $this->probeDir . '/Probe');
        $modules = Mockery::mock($this->app['modules']); // Everything else goes to the real repository.
        $modules->shouldReceive('find')->with('Probe')->andReturn($module);
        $modules->shouldReceive('findOrFail')->with('Probe')->andReturn($module);
        ModuleFacade::swap($modules);
    }

    protected function probeMigration(string $name, string $up): void
    {
        file_put_contents($this->probeDir . "/Probe/database/migrations/{$name}.php", "<?php\nuse Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Database\\Schema\\Blueprint;\nuse Illuminate\\Support\\Facades\\DB;\nuse Illuminate\\Support\\Facades\\Schema;\n\nreturn new class extends Migration {\n    public function up(): void\n    {\n        {$up}\n    }\n};\n");
    }

    /** Leave what a process leaves that died while this migration ran. */
    protected function probeDiedIn(string $name): void
    {
        InterruptedMigration::remember($name);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{0: int, 1: array<string, mixed>} exit code and the kept progress
     */
    protected function migrateProbe(array $options = []): array
    {
        $file = $this->probeDir . '/state/result.json';
        $exit = Artisan::call('cms:update-migrate', $options + ['module' => 'Probe', '--expect' => '1.1.0', '--result' => $file, '--wait' => 0]);

        return [$exit, (array) json_decode((string) @file_get_contents($file), true)];
    }
}
