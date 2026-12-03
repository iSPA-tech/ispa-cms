<?php

use App\Http\Middleware\ApiAdminVerify;
use App\Http\Middleware\ApiLocalization;
use App\Http\Middleware\HttpsProtocol;
use App\Http\Middleware\Localization;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Session;
use Laravel\Sanctum\Sanctum;

uses(\Cms\Core\Tests\TestCase::class);

class ProvinceAdminFormTestUser extends User
{
    public array $allowedAbilities = [];

    public function hasRole(string $key = null): bool
    {
        return in_array($key, $this->allowedAbilities, true);
    }
}

beforeEach(function (): void {
    $this->withoutVite();
    $this->withoutMiddleware([ApiAdminVerify::class, ApiLocalization::class, HttpsProtocol::class, Localization::class, ThrottleRequests::class]);
    Session::put('language-locale-' . config('app.locale'), 'en');
    Session::put('language-locales', []);
    Event::fake();

    Schema::dropIfExists('provinces');
    Schema::create('provinces', static function (Blueprint $table): void {
        $table->id();
        $table->uuid('uuid')->nullable();
        $table->string('uid')->nullable();
        $table->string('name');
        $table->string('global_name')->nullable();
        $table->string('slug')->nullable();
        $table->tinyInteger('type')->default(0);
        $table->unsignedBigInteger('parent_id')->nullable();
        $table->unsignedBigInteger('language_id')->nullable();
        $table->string('maps_id')->nullable();
        $table->string('longitude')->nullable();
        $table->string('latitude')->nullable();
        $table->integer('priority')->nullable();
        $table->json('config')->nullable();
        $table->string('status')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });
    // The edit endpoint eager-loads Content rows when the Content module is on.
    Schema::dropIfExists('contents');
    Schema::create('contents', static function (Blueprint $table): void {
        $table->id();
        $table->uuid('uuid')->nullable();
        $table->string('name')->nullable();
        $table->string('target_type')->nullable();
        $table->unsignedBigInteger('target_id')->nullable();
        $table->text('description')->nullable();
        $table->string('video_url')->nullable();
        $table->unsignedBigInteger('language_id')->nullable();
        $table->text('content')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });
    Schema::dropIfExists('enumerates');
    Schema::create('enumerates', static function (Blueprint $table): void {
        $table->id();
        $table->string('enum_key');
        $table->string('type')->nullable();
    });
    DB::table('enumerates')->insert(['enum_key' => 'published', 'type' => 'status']);
    DB::table('provinces')->insert([
        'id' => 1, 'uuid' => 'a1b2c3d4-0000-4000-8000-000000000001', 'uid' => 'vn', 'name' => 'Việt Nam', 'global_name' => 'Vietnam', 'type' => 0, 'status' => 'published',
        'config' => json_encode(['webShow' => true]),
    ]);
});

afterEach(function (): void {
    Schema::dropIfExists('provinces');
    Schema::dropIfExists('contents');
    Schema::dropIfExists('enumerates');
});

function provinceUser(array $abilities): void
{
    $user = new ProvinceAdminFormTestUser();
    $user->allowedAbilities = array_map(static fn (string $ability): string => 'province.' . $ability, $abilities);
    $user->forceFill(['id' => 1, 'name' => 'Admin', 'email' => 'admin@example.test', 'type' => 0, 'level' => 0]);
    $user->exists = true;
    Sanctum::actingAs($user, ['*']);
}

function provincePayload(array $overrides = []): array
{
    return array_replace_recursive([
        'name' => 'Việt Nam',
        'global_name' => 'Vietnam',
        'type' => 0,
        'status' => 'published',
        'latitude' => '14.0583',
        'longitude' => '108.2772',
        'config' => [
            'webShow' => true,
            'zipCode' => '700000',
            'timeZone' => 'Asia/Ho_Chi_Minh',
            'phoneCode' => '+84',
            'areaCode' => '28',
            'administrative' => 'Quốc gia',
            'url' => 'https://example.test',
        ],
    ], $overrides);
}

it('saves every config field of the province form', function (): void {
    provinceUser(['update']);

    $this->putJson('/api/v2/admin/province/a1b2c3d4-0000-4000-8000-000000000001', provincePayload())->assertOk()->assertJsonPath('status', 'success');

    $config = json_decode(DB::table('provinces')->where('id', 1)->value('config'), true);
    expect($config)->toMatchArray([
        'zipCode' => '700000',
        'timeZone' => 'Asia/Ho_Chi_Minh',
        'phoneCode' => '+84',
        'areaCode' => '28',
        'administrative' => 'Quốc gia',
    ]);
});

it('rejects an unknown time zone and out-of-range coordinates', function (): void {
    provinceUser(['update']);

    $this->putJson('/api/v2/admin/province/a1b2c3d4-0000-4000-8000-000000000001', provincePayload(['config' => ['timeZone' => 'Mars/Base']]))->assertStatus(406);
    $this->putJson('/api/v2/admin/province/a1b2c3d4-0000-4000-8000-000000000001', provincePayload(['latitude' => '120']))->assertStatus(406);

    expect(json_decode(DB::table('provinces')->where('id', 1)->value('config'), true))->toBe(['webShow' => true]);
});

it('creates a province (the store request class resolves)', function (): void {
    provinceUser(['create']);

    $this->postJson('/api/v2/admin/province', provincePayload([
        'name' => 'Tỉnh Thử',
        'global_name' => 'Test Province',
        'type' => 1,
        'parent_id' => 1,
    ]))->assertOk()->assertJsonPath('status', 'success');

    $created = DB::table('provinces')->where('name', 'Tỉnh Thử')->first();
    expect($created->parent_id)->toBe(1)
        ->and($created->uuid)->toMatch('/^[0-9a-f-]{36}$/');
});

it('finds places by uuid only and never lets the request change the uuid', function (): void {
    provinceUser(['update']);

    $this->getJson('/api/v2/admin/province/1/edit')->assertJsonPath('status', 'error');
    $this->getJson('/api/v2/admin/province/a1b2c3d4-0000-4000-8000-000000000001/edit')
        ->assertOk()->assertJsonPath('data.name', 'Việt Nam');

    $this->putJson('/api/v2/admin/province/a1b2c3d4-0000-4000-8000-000000000001', provincePayload(['uuid' => 'changed']))
        ->assertOk();
    expect(DB::table('provinces')->where('id', 1)->value('uuid'))->toBe('a1b2c3d4-0000-4000-8000-000000000001');
});

it('lists a tree level by parent uuid and searches every level by name', function (): void {
    provinceUser(['viewAny']);
    DB::table('provinces')->insert([
        ['id' => 2, 'uuid' => 'a1b2c3d4-0000-4000-8000-000000000002', 'name' => 'Thành phố Hà Nội', 'type' => 2, 'parent_id' => 1],
        ['id' => 3, 'uuid' => 'a1b2c3d4-0000-4000-8000-000000000003', 'name' => 'Phường Ba Đình', 'type' => 4, 'parent_id' => 2],
    ]);

    $top = $this->getJson('/api/v2/admin/province/getFolderTree/0')->assertOk()->json('data');
    expect(collect($top)->pluck('uuid')->all())->toBe(['a1b2c3d4-0000-4000-8000-000000000001']);

    $children = $this->getJson('/api/v2/admin/province/getFolderTree/a1b2c3d4-0000-4000-8000-000000000002')->assertOk()->json('data');
    expect(collect($children)->pluck('name')->all())->toBe(['Phường Ba Đình']);

    $found = $this->getJson('/api/v2/admin/province/getFolderTree/0?keywords=Ba%20%C4%90%C3%ACnh')->assertOk()->json('data');
    expect($found[0]['name'])->toBe('Phường Ba Đình')
        ->and($found[0]['parent']['name'])->toBe('Thành phố Hà Nội');
});
