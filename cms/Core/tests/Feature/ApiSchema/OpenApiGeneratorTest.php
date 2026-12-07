<?php

use Cms\Core\Admin\Resources\Action;
use Cms\Core\Admin\Resources\Field;
use Cms\Core\Admin\Resources\FormView;
use Cms\Core\Admin\Resources\ListView;
use Cms\Core\Admin\Resources\Resource;
use Cms\Core\Admin\Resources\ResourceRegistry;
use Cms\Core\Support\ApiSchema\OpenApiGenerator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rule;

uses(\Cms\Core\Tests\TestCase::class);

final class OpenApiFixtureState
{
    public static bool $ran = false;
}

final class OpenApiFixtureStoreRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'title' => 'required|string|max:80',
            'kind' => ['required', Rule::in(['note', 'task'])],
            'attachment' => 'nullable|file|max:1024',
            'when_task' => [Rule::when(static function () {
                OpenApiFixtureState::$ran = true;

                return true;
            }, ['required'])],
            'checked' => ['string', static function () {
                OpenApiFixtureState::$ran = true;
            }],
        ];
    }
}

final class OpenApiFixtureSearchRequest extends FormRequest
{
    public function rules(): array
    {
        return ['q' => 'required|string', 'filter' => 'array', 'filter.status' => 'in:open,closed'];
    }
}

final class OpenApiFixtureRecordRequest extends FormRequest
{
    public function rules(): array
    {
        // Needs a real record: under the generator it reads nothing (pretend mode) and fails.
        $row = DB::table('openapi_fixture_missing_table')->first();

        return ['name' => $row === null ? throw new RuntimeException('no record') : 'string'];
    }
}

final class OpenApiFixtureController
{
    public function store(OpenApiFixtureStoreRequest $request): void {}

    public function search(OpenApiFixtureSearchRequest $request): void {}

    public function update(OpenApiFixtureRecordRequest $request, string $uuid): void {}

    public function plain(string $uuid): void {}
}

final class OpenApiFixtureResource extends Resource
{
    public function key(): string
    {
        return 'openapi-fixture/widgets';
    }

    public function ability(): string
    {
        return 'openapi_fixture.viewAny';
    }

    public function fields(): array
    {
        return [
            Field::text('name')->required()->max(60),
            Field::enum('size', ['s', 'm'])->filterable(),
            Field::relation('owner_uuid', 'core/users')->relationExists(static function (): bool {
                OpenApiFixtureState::$ran = true;

                return true;
            }),
            Field::text('reason')->required(),
        ];
    }

    public function list(): ?ListView
    {
        return ListView::make()->columns(['name'])->filters(['size'])->search('search', 'x')
            ->endpoint('openapi-fixture.widgets.index');
    }

    public function form(): ?FormView
    {
        return FormView::create(['name', 'size', 'owner_uuid'])->update(['name'])
            ->endpoint('openapi-fixture.widgets.store')->updateEndpoint('openapi-fixture.widgets.update', 'PUT');
    }

    public function actions(): array
    {
        return [Action::make('archive')->endpoint('openapi-fixture.widgets.archive', [], 'POST')->fields([Field::text('reason')->required()])];
    }
}

beforeEach(function () {
    OpenApiFixtureState::$ran = false;
    $p = 'api/v9/admin/openapi-fixture/';
    Route::middleware(['auth:sanctum', 'api.admin'])->group(function () use ($p) {
        Route::post($p.'notes', [OpenApiFixtureController::class, 'store'])->name('openapi-fixture.notes.store');
        Route::get($p.'notes', [OpenApiFixtureController::class, 'search'])->name('openapi-fixture.notes.search');
        Route::put($p.'notes/{uuid}', [OpenApiFixtureController::class, 'update'])->where('uuid', '[0-9a-f-]{36}')->name('openapi-fixture.notes.update');
        Route::get($p.'widgets', [OpenApiFixtureController::class, 'plain'])->name('openapi-fixture.widgets.index');
        Route::post($p.'widgets', [OpenApiFixtureController::class, 'plain'])->name('openapi-fixture.widgets.store');
        Route::put($p.'widgets/{uuid}', [OpenApiFixtureController::class, 'plain'])->name('openapi-fixture.widgets.update');
        Route::post($p.'widgets/{uuid}/archive', [OpenApiFixtureController::class, 'plain'])->name('openapi-fixture.widgets.archive');
    });
    Route::get('api/v9/public/openapi-fixture/ping', [OpenApiFixtureController::class, 'plain'])->name('openapi-fixture.ping');
    Route::get('api/v9/admin/openapi-fixture/game', ['uses' => 'Cms\GameFixture\Http\PingController@show']);
    app('router')->getRoutes()->refreshNameLookups();

    $registry = app(ResourceRegistry::class);
    if (! $registry->has('openapi-fixture/widgets')) {
        $registry->register('openapi-fixture/widgets', OpenApiFixtureResource::class);
    }
});

function fixtureDocument(): array
{
    $document = app(OpenApiGenerator::class)->generate(['uri_pattern' => '#^api/v9/(admin|public)/openapi-fixture/#']);

    return json_decode(json_encode($document), true);
}

it('documents the routes in scope with methods, path parameters and security', function () {
    $doc = fixtureDocument();

    expect($doc['openapi'])->toBe('3.1.0')
        ->and($doc['info'])->toHaveKeys(['title', 'version'])
        ->and($doc['components']['securitySchemes']['sanctum'])->toBe(['type' => 'http', 'scheme' => 'bearer', 'description' => 'Laravel Sanctum personal access token.'])
        ->and(array_keys($doc['paths']))->toBe([
            '/api/v9/admin/openapi-fixture/notes',
            '/api/v9/admin/openapi-fixture/notes/{uuid}',
            '/api/v9/admin/openapi-fixture/widgets',
            '/api/v9/admin/openapi-fixture/widgets/{uuid}',
            '/api/v9/admin/openapi-fixture/widgets/{uuid}/archive',
            '/api/v9/public/openapi-fixture/ping',
        ])
        ->and(array_keys($doc['paths']['/api/v9/admin/openapi-fixture/notes']))->toBe(['post', 'get']);

    $put = $doc['paths']['/api/v9/admin/openapi-fixture/notes/{uuid}']['put'];
    expect($put['security'])->toBe([['sanctum' => []]])
        ->and($put['parameters'][0])->toMatchArray(['name' => 'uuid', 'in' => 'path', 'required' => true])
        ->and($put['parameters'][0]['schema']['pattern'])->toBe('^(?:[0-9a-f-]{36})$')
        ->and($put['x-ispa-middleware'])->toContain('api.admin')
        ->and($doc['paths']['/api/v9/public/openapi-fixture/ping']['get']['security'])->toBe([]);
});

it('turns the FormRequest rules into the request body or query parameters', function () {
    $doc = fixtureDocument();

    $post = $doc['paths']['/api/v9/admin/openapi-fixture/notes']['post'];
    $schema = $post['requestBody']['content']['multipart/form-data']['schema'];
    expect($post['x-ispa-request-source'])->toBe(OpenApiFixtureStoreRequest::class)
        ->and($schema['required'])->toBe(['title', 'kind'])
        ->and($schema['properties']['title'])->toMatchArray(['type' => 'string', 'maxLength' => 80])
        ->and($schema['properties']['kind']['enum'])->toBe(['note', 'task'])
        ->and($schema['properties']['attachment']['format'])->toBe('binary')
        ->and($post['responses'])->toHaveKeys(['200', '401', '403', '422']);

    $query = collect($doc['paths']['/api/v9/admin/openapi-fixture/notes']['get']['parameters'])->keyBy('name');
    expect($query['q'])->toMatchArray(['in' => 'query', 'required' => true])
        ->and($query['filter']['style'])->toBe('deepObject');
});

it('reports rules that need request state as unresolved without touching the database', function () {
    $doc = fixtureDocument();

    $put = $doc['paths']['/api/v9/admin/openapi-fixture/notes/{uuid}']['put'];
    expect($put)->not->toHaveKey('requestBody')
        ->and($put['description'])->toContain('not resolved');
});

it('uses the resource definitions for the routes a resource names', function () {
    $doc = fixtureDocument();

    $store = $doc['paths']['/api/v9/admin/openapi-fixture/widgets']['post'];
    expect($store['x-ispa-resource'])->toBe('openapi-fixture/widgets')
        ->and($store['requestBody']['content']['application/json']['schema'])->toBe(['$ref' => '#/components/schemas/resource.openapi-fixture.widgets.create'])
        ->and($doc['components']['schemas']['resource.openapi-fixture.widgets.create']['required'])->toBe(['name'])
        ->and(array_keys($doc['components']['schemas']['resource.openapi-fixture.widgets.update']['properties']))->toBe(['name'])
        ->and($doc['components']['schemas']['resource.openapi-fixture.widgets.action.archive']['required'])->toBe(['reason']);

    $list = collect($doc['paths']['/api/v9/admin/openapi-fixture/widgets']['get']['parameters'])->keyBy('name');
    expect($list->keys()->all())->toBe(['search', 'size'])
        ->and($list['size']['schema']['enum'])->toBe(['s', 'm', null]);
});

it('never runs closures, conditional rules or relation checks', function () {
    fixtureDocument();

    expect(OpenApiFixtureState::$ran)->toBeFalse();
});

it('leaves Game module routes out', function () {
    expect(fixtureDocument()['paths'])->not->toHaveKey('/api/v9/admin/openapi-fixture/game');
});

it('writes the document from the artisan command', function () {
    $path = storage_path('framework/testing/openapi-fixture.json');
    Artisan::call('cms:openapi', ['--output' => $path, '--pattern' => '#^api/v9/admin/openapi-fixture/#']);

    $doc = json_decode((string) file_get_contents($path), true);
    @unlink($path);
    expect($doc['openapi'])->toBe('3.1.0')
        ->and($doc['paths'])->toHaveKey('/api/v9/admin/openapi-fixture/notes');
});

it('does not register the spec endpoint unless it is turned on', function () {
    expect(config('core.openapi.endpoint_enabled'))->toBeFalse()
        ->and(Route::has('v2.admin.openapi'))->toBeFalse();
});
