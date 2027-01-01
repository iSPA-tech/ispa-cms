<?php

declare(strict_types=1);

namespace Cms\Core\Tests\Feature\Workflow;

use Cms\Core\Tests\TestCase;
use Cms\Core\Workflows\Security\WorkflowCallableGuard;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\File;
use Nwidart\Modules\Facades\Module;
use Nwidart\Modules\Laravel\Module as InstalledModule;

/**
 * A module installed or updated from the hub runs from storage/app/runtime-modules/<Name>, a link to a folder of that version.
 * Workflows have to treat its models like those of a module that came with the release.
 */
class WorkflowHubModuleModelTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();
        config(['core.workflow_security.models' => 'registry', 'core.workflow_security.deny_models' => []]);
        $this->folder = storage_path('framework/testing/hub-module-' . getmypid() . '-' . $this->name());
        File::ensureDirectoryExists("{$this->folder}/.versions/AcmeHub-2027.01.01/app/Models");
        File::link("{$this->folder}/.versions/AcmeHub-2027.01.01", "{$this->folder}/AcmeHub");
    }

    protected function tearDown(): void
    {
        @unlink("{$this->folder}/AcmeHub");
        File::deleteDirectory($this->folder);
        parent::tearDown();
    }

    public function test_a_model_of_an_enabled_module_from_the_hub_is_allowed(): void
    {
        $this->module(true);

        $this->assertTrue(app(WorkflowCallableGuard::class)->allowsModel($this->model("{$this->folder}/AcmeHub/app/Models", 'Note')));
    }

    public function test_a_model_of_a_module_that_is_switched_off_is_refused(): void
    {
        $this->module(false);

        $this->assertFalse(app(WorkflowCallableGuard::class)->allowsModel($this->model("{$this->folder}/AcmeHub/app/Models", 'OffNote')));
    }

    public function test_a_class_outside_the_folder_of_the_module_is_refused(): void
    {
        $this->module(true);

        $this->assertFalse(app(WorkflowCallableGuard::class)->allowsModel($this->model($this->folder, 'StrayNote')));
    }

    public function test_a_denied_model_of_a_module_from_the_hub_stays_denied(): void
    {
        $this->module(true);
        $class = $this->model("{$this->folder}/AcmeHub/app/Models", 'SecretNote');
        config(['core.workflow_security.deny_models' => [$class]]);

        $this->assertFalse(app(WorkflowCallableGuard::class)->allowsModel($class));
    }

    /** Each test has a class name of its own: a class that was loaded once stays loaded for the whole run. */
    private function model(string $folder, string $name): string
    {
        File::put("{$folder}/{$name}.php", "<?php\n\nnamespace Cms\\AcmeHub\\Models;\n\nfinal class {$name} extends \\Illuminate\\Database\\Eloquent\\Model\n{\n}\n");
        require "{$folder}/{$name}.php";

        return "Cms\\AcmeHub\\Models\\{$name}";
    }

    private function module(bool $enabled): void
    {
        $module = new class($this->app, 'AcmeHub', "{$this->folder}/AcmeHub", $enabled) extends InstalledModule {
            public function __construct(Container $app, string $name, string $path, private readonly bool $enabled)
            {
                parent::__construct($app, $name, $path);
            }

            public function isEnabled(): bool
            {
                return $this->enabled;
            }
        };
        Module::partialMock()->shouldReceive('find')->andReturnUsing(static fn (string $name): ?object => $name === 'AcmeHub' ? $module : null);
    }
}
