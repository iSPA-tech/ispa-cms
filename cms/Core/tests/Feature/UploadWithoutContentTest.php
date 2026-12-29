<?php

declare(strict_types=1);

namespace Cms\Core\Tests\Feature;

use App\Constants\UserType;
use App\Models\User;
use App\Support\Modules\ModuleStatus;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Models\Upload;
use Cms\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Tests\Support\BootsWithModuleStates;

/**
 * The upload table, model and controller belong to Core, and Core pages use them (a profile picture, a logo). They
 * work on a site where the Content module is off. The keys that guard them stay the same.
 */
final class UploadWithoutContentTest extends TestCase
{
    use BootsWithModuleStates;
    use RefreshDatabase;

    private const BASE = 'https://localhost/api/v2/admin/upload';

    protected function setUp(): void
    {
        $this->bootWithModulesOff(['Content']);
        parent::setUp();

        URL::forceScheme('https');
        config(['filesystems.default' => 'public']);
        Storage::fake('public');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->restoreModuleStates();
    }

    public function test_an_image_is_uploaded_listed_opened_and_deleted(): void
    {
        $this->assertFalse(ModuleStatus::isEnabled('Content'));
        $this->assertFalse(Schema::hasTable('contents'));
        Sanctum::actingAs($this->staff(['viewAny', 'view', 'create', 'update', 'delete']));

        $this->post(self::BASE . '/image', ['file' => UploadedFile::fake()->image('photo.jpg', 20, 20)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('status', 'success');
        $id = Upload::query()->sole()->id;

        $this->getJson(self::BASE . '/dashboard')->assertOk();
        $this->getJson(self::BASE . '/folder')->assertOk();
        $this->getJson(self::BASE)->assertOk()->assertJsonPath('status', 'success');
        $this->getJson(self::BASE . "/{$id}")->assertOk()->assertJsonPath('data.id', $id);
        $this->getJson(self::BASE . "/{$id}/edit")->assertOk()->assertJsonPath('data.id', $id);
        $this->deleteJson(self::BASE . "/{$id}")->assertOk()->assertJsonPath('status', 'success');
        $this->assertSame(0, Upload::query()->count());
    }

    public function test_the_same_permission_is_asked_as_with_content(): void
    {
        Sanctum::actingAs($this->staff(['viewAny']));

        $this->post(self::BASE . '/image', ['file' => UploadedFile::fake()->image('photo.jpg', 20, 20)], ['Accept' => 'application/json'])
            ->assertJsonPath('status', 'error');
        $this->assertSame(0, Upload::query()->count());
    }

    public function test_a_visitor_is_refused(): void
    {
        $this->getJson(self::BASE)->assertUnauthorized();
        $this->postJson(self::BASE . '/image')->assertUnauthorized();
    }

    public function test_a_word_in_place_of_the_number_is_not_found(): void
    {
        Sanctum::actingAs($this->staff(['viewAny', 'view']));

        // `media` had a route without a method, and `create` belongs to HTML forms: both answered 500.
        $this->getJson(self::BASE . '/media')->assertNotFound();
        $this->getJson(self::BASE . '/create')->assertNotFound();
    }

    public function test_every_upload_route_leads_to_a_method_that_exists(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(static fn ($route): bool => str_starts_with($route->uri(), 'api/v2/admin/upload'));

        $this->assertNotEmpty($routes);
        $missing = $routes->reject(static fn ($route): bool => method_exists(...explode('@', $route->getActionName())))
            ->map(static fn ($route): string => implode('|', $route->methods()) . ' ' . $route->uri())->values()->all();

        $this->assertSame([], $missing);
    }

    /**
     * @param list<string> $actions
     */
    private function staff(array $actions): User
    {
        $user = User::query()->create(['name' => 'Staff', 'email' => uniqid('staff', true) . '@test.local', 'password' => Hash::make('password')]);
        $user->forceFill(['type' => UserType::WEBMASTER])->save();
        $role = Role::query()->create(['name' => uniqid('role', true), 'user_id' => $user->id]);
        $role->permissions()->attach(array_map(
            static fn (string $action): int => Permission::query()->firstOrCreate(['group' => 'upload', 'name' => $action], ['title' => "upload $action"])->id,
            $actions,
        ));
        $user->roles()->attach($role->id);

        return $user;
    }
}
