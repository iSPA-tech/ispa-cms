<?php

namespace Cms\Core\Tests\Feature\Workflow;

use App\Models\User;
use Cms\Core\Tests\TestCase;
use Cms\Core\Workflows\Schema\ModelSchemaRegistry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Nwidart\Modules\Facades\Module;

/**
 * The model list of the workflow editor (`GET workflow/models`).
 *
 * The scan loads every class it finds. Core keeps a few aliases of classes that an optional module owns (GeoPlaces),
 * so on a site without that module some classes cannot be loaded. They must not take the whole list down.
 */
class ModelListTest extends TestCase
{
    private string $folder;

    /** @var callable(string): void */
    private $autoload;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::forget('workflow:model-schema:list');

        $this->folder = storage_path('framework/testing/model-list-' . getmypid());
        File::ensureDirectoryExists($this->folder);

        // One namespace per test: a class that was loaded once stays loaded for the whole run.
        $space = $this->space();
        $this->autoload = function (string $class) use ($space): void {
            $file = $this->folder . '/' . substr($class, strlen($space) + 1) . '.php';
            if (str_starts_with($class, $space . '\\') && is_file($file)) {
                require $file;
            }
        };
        spl_autoload_register($this->autoload);
    }

    protected function tearDown(): void
    {
        spl_autoload_unregister($this->autoload);
        File::deleteDirectory($this->folder);
        Cache::forget('workflow:model-schema:list');
        parent::tearDown();
    }

    public function test_a_class_of_a_module_that_is_not_installed_is_left_out(): void
    {
        $this->classFile('AliasOfMissingModule', 'class AliasOfMissingModule extends \Cms\NotInstalledHere\Http\Requests\PlaceRequest');
        $this->classFile('Order', 'class Order extends \Illuminate\Database\Eloquent\Model');
        $this->classFile('Helper', 'class Helper');

        $this->assertSame(
            [$this->space() . '\\Order'],
            array_column($this->registryOver([$this->folder])->listModels(), 'class')
        );
    }

    public function test_a_final_model_is_listed_and_an_abstract_one_is_not(): void
    {
        $this->classFile('Article', 'final class Article extends \Illuminate\Database\Eloquent\Model');
        $this->classFile('BaseArticle', 'abstract class BaseArticle extends \Illuminate\Database\Eloquent\Model');

        $this->assertSame(
            [$this->space() . '\\Article'],
            array_column($this->registryOver([$this->folder])->listModels(), 'class')
        );
    }

    public function test_a_module_installed_from_the_hub_is_searched_too(): void
    {
        Module::shouldReceive('allEnabled')->andReturn([
            $this->module(base_path('cms/Content')),
            $this->module(base_path('runtime-modules/Journal')),
        ]);

        $roots = (new class extends ModelSchemaRegistry {
            public function roots(): array
            {
                return $this->modelRoots();
            }
        })->roots();

        $this->assertSame(
            [app_path(), base_path('cms'), base_path('projects'), base_path('runtime-modules/Journal')],
            $roots
        );
    }

    public function test_the_editor_gets_the_models_of_this_installation(): void
    {
        $this->withoutMiddleware();
        // The list asks the right of the page the editor opens from.
        $editor = new class extends User {
            public function permissionKeys(): array
            {
                return ['workflow_project.viewAny'];
            }
        };
        $editor->forceFill(['id' => 2]);
        $editor->exists = true;
        $this->actingAs($editor, 'sanctum');

        $response = $this->getJson('/api/v2/admin/workflow/models')->assertOk();

        $this->assertContains(User::class, array_column($response->json('data.data') ?? $response->json('data'), 'class'));
    }

    private function space(): string
    {
        return 'ModelListFixture' . md5($this->name() . getmypid());
    }

    private function classFile(string $name, string $declaration): void
    {
        File::put("{$this->folder}/{$name}.php", "<?php\n\nnamespace {$this->space()};\n\n{$declaration}\n{\n}\n");
    }

    private function registryOver(array $roots): ModelSchemaRegistry
    {
        return new class($roots) extends ModelSchemaRegistry {
            public function __construct(private readonly array $only)
            {
                parent::__construct();
            }

            protected function modelRoots(): array
            {
                return $this->only;
            }
        };
    }

    private function module(string $path): object
    {
        return new class($path) {
            public function __construct(private readonly string $path)
            {
            }

            public function getPath(): string
            {
                return $this->path;
            }
        };
    }
}
