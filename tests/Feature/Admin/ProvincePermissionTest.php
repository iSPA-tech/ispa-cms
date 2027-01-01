<?php

/**
 * Permission contract of the admin provinces API (admin permission pass, Milestone 4.5): both tree reads need
 * `province.viewAny`, and saving a province writes only the content blocks of that province.
 */

use App\Constants\UserType;
use App\Models\Province;
use App\Models\User;
use Cms\Content\Models\Content;
use Cms\Content\Models\Post;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Models\Upload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** Sign in as a new staff account (never user 1) whose single role holds exactly the given keys. */
function provincePermissionActingAs(array $keys, ?array $roleCustom = null): User
{
    if (! User::query()->exists()) {
        User::query()->create(['name' => 'First', 'email' => uniqid('first', true) . '@test.local', 'password' => Hash::make('password')]);
    }
    $user = User::query()->create(['name' => 'Staff', 'email' => uniqid('staff', true) . '@test.local', 'password' => Hash::make('password')]);
    $user->forceFill(['type' => UserType::WEBMASTER])->save();
    $role = Role::query()->create(['name' => uniqid('role', true), 'user_id' => $user->id, ...($roleCustom ? ['custom' => $roleCustom] : [])]);
    foreach ($keys as $key) {
        [$group, $name] = explode('.', $key, 2);
        $role->permissions()->attach(Permission::query()->firstOrCreate(['group' => $group, 'name' => $name], ['title' => $key])->id);
    }
    $user->roles()->attach($role->id);
    Sanctum::actingAs($user);

    return $user;
}

function assertProvinceRefused(TestResponse $response): void
{
    expect($response->getStatusCode())->toBeIn([400, 403]);
    $response->assertJsonPath('status', 'error')->assertJsonPath('message', __('mgs.no.permission'));
}

function provincePermissionRow(string $name): Province
{
    $province = new Province();
    $province->forceFill(['uuid' => (string) str()->uuid(), 'uid' => str()->random(10), 'name' => $name, 'global_name' => $name, 'type' => 1, 'status' => 'published'])->save();

    return $province;
}

function provincePermissionContent(string $targetType, int $targetId): int
{
    $content = new Content();
    $content->forceFill([
        'uuid' => (string) str()->uuid(), 'name' => 'Original', 'content' => [['value' => 'original text']],
        'target_type' => $targetType, 'target_id' => $targetId, 'language_id' => test()->languageId,
    ])->save();

    return $content->id;
}

/** Every stored column of a content row. */
function provincePermissionContentRow(int $id): array
{
    return (array) DB::table('contents')->where('id', $id)->first();
}

function provincePermissionPayload(array $contents): array
{
    return ['name' => 'Renamed', 'global_name' => 'Renamed', 'type' => 1, 'status' => 'published', 'contents' => $contents];
}

beforeEach(function () {
    URL::forceScheme('https');
    // The application's admin routes also ask for the key of the admin app; without it no controller is reached.
    config(['ispa-cms.admin_auth_key' => 'admin-test-key']);
    $this->withHeader('ISPA-ADMIN-AUTH-KEY', 'admin-test-key');
    $this->languageId = DB::table('languages')->insertGetId(['name' => 'Vietnamese', 'path' => 'vi', 'path_alias' => 'vi', 'currency' => 'VND', 'created_at' => now(), 'updated_at' => now()]);
    if (! DB::table('enumerates')->where('enum_key', 'published')->exists()) {
        DB::table('enumerates')->insert(['enum_key' => 'published', 'name' => 'Published', 'type' => 'status']);
    }
    $this->province = provincePermissionRow('Probe province');
    $this->base = 'https://localhost/api/v2/admin/province';
});

test('the province test never runs in the local environment, where every policy passes', function () {
    expect(app()->environment('local'))->toBeFalse();
});

test('both province trees are read only with province.viewAny', function (string $path, array $keys, bool $allowed, ?array $roleCustom = null) {
    $user = provincePermissionActingAs($keys, $roleCustom);
    expect($user->fresh()->isWebmaster())->toBe($roleCustom !== null);

    $response = $this->getJson($this->base . $path);

    if ($allowed) {
        $response->assertOk()->assertJsonPath('status', 'success');
        expect($response->getContent())->toContain('Probe province');
    } else {
        assertProvinceRefused($response);
        expect($response->getContent())->not->toContain('Probe province');
    }
})->with([
    'folder tree' => ['/getFolderTree/0'],
    'folder tree search' => ['/getFolderTree/0?keywords=Probe'],
    'three level tree' => ['/tree/0'],
])->with([
    'no province key' => [['language.viewAny'], false],
    'province.update only' => [['province.update', 'province.create'], false],
    'a Webmaster without the key' => [['post.viewAny'], false, ['level' => 0]],
    'province.viewAny' => [['province.viewAny'], true],
]);

test('saving a province never writes a content row of another record', function (string $method, string $owner) {
    provincePermissionActingAs(['province.update', 'province.create']);
    $id = $owner === 'post'
        ? provincePermissionContent(Post::class, $this->province->id) // same number, other type
        : provincePermissionContent(Province::class, provincePermissionRow('Other province')->id);
    $before = provincePermissionContentRow($id);
    $payload = provincePermissionPayload([[
        'id' => $id, 'name' => 'Taken over', 'content' => [['value' => 'changed']],
        'target_type' => Province::class, 'target_id' => $this->province->id,
    ]]);

    $response = $method === 'update'
        ? $this->putJson($this->base . '/' . $this->province->uuid, $payload)
        : $this->postJson($this->base, $payload);

    expect(provincePermissionContentRow($id))->toBe($before)
        ->and(DB::table('provinces')->where('name', 'Renamed')->exists())->toBeFalse();
    $response->assertJsonPath('status', 'error')->assertJsonPath('message', __('mgs.model.404'));
})->with(['update', 'create'])->with(['post', 'other province']);

test('a province saves its own content row and keeps it on the province', function () {
    provincePermissionActingAs(['province.update']);
    $id = provincePermissionContent(Province::class, $this->province->id);

    $this->putJson($this->base . '/' . $this->province->uuid, provincePermissionPayload([[
        'id' => $id, 'name' => 'Edited', 'content' => [['value' => 'edited text']],
        'target_type' => Post::class, 'target_id' => 987,
    ]]))->assertOk()->assertJsonPath('status', 'success');

    $row = provincePermissionContentRow($id);
    expect($row['name'])->toBe('Edited')
        ->and($row['content'])->toContain('edited text')
        ->and($row['target_type'])->toBe(Province::class)
        ->and((int) $row['target_id'])->toBe($this->province->id);
});

test('a province still adds a new content row', function () {
    provincePermissionActingAs(['province.update']);

    $this->putJson($this->base . '/' . $this->province->uuid, provincePermissionPayload([[
        'name' => 'New block', 'content' => [['value' => 'new text']], 'language_id' => $this->languageId,
    ]]))->assertOk()->assertJsonPath('status', 'success');

    expect(Content::query()->where('name', 'New block')->sole()->target_id)->toBe($this->province->id);
});

test('province.viewAny alone does not save a province or its content', function () {
    provincePermissionActingAs(['province.viewAny']);
    $id = provincePermissionContent(Province::class, $this->province->id);
    $before = provincePermissionContentRow($id);
    $payload = provincePermissionPayload([['id' => $id, 'name' => 'Edited', 'content' => [['value' => 'x']]]]);

    assertProvinceRefused($this->putJson($this->base . '/' . $this->province->uuid, $payload));
    assertProvinceRefused($this->postJson($this->base, $payload));
    expect(provincePermissionContentRow($id))->toBe($before);
});

test('a province whose content has an audio saves what the edit form read, and the audio stays', function () {
    provincePermissionActingAs(['province.update']);
    $id = provincePermissionContent(Province::class, $this->province->id);
    $audio = Upload::query()->forceCreate(['name' => 'voice.mp3', 'path' => 'uploads/voice.mp3', 'mime_type' => 'audio/mpeg']);
    Content::query()->findOrFail($id)->syncAudios([['id' => $audio->id]]);
    $links = DB::table('upload_target_pivot')->get()->toArray();

    // The form sends back the whole answer of the edit endpoint, content blocks and their audios included.
    $form = $this->getJson($this->base . '/' . $this->province->uuid . '/edit')->assertOk()->json('data');
    expect($form['contents'][0]['audios'][0]['id'])->toBe($audio->id);
    $form['name'] = 'Renamed';

    $this->putJson($this->base . '/' . $this->province->uuid, $form)->assertJsonPath('message', __('mgs.ok.update', ['name' => __('nav.a.provinces')]))
        ->assertJsonPath('status', 'success');

    expect($this->province->fresh()->name)->toBe('Renamed')
        ->and(DB::table('upload_target_pivot')->get()->toArray())->toEqual($links);
});

test('uploads named in a province save stay with the record they belong to', function () {
    provincePermissionActingAs(['province.update']);
    $id = provincePermissionContent(Province::class, $this->province->id);
    $upload = Upload::query()->forceCreate(['name' => 'post.jpg', 'path' => 'uploads/post.jpg', 'target_type' => Post::class, 'target_id' => 7]);

    $this->putJson($this->base . '/' . $this->province->uuid, provincePermissionPayload([[
        'id' => $id, 'name' => 'Edited', 'content' => [['value' => 'x']], 'audios' => [['id' => $upload->id]],
    ]]) + ['images' => [['id' => $upload->id]]])->assertJsonPath('status', 'success');

    expect($upload->fresh()->only(['target_type', 'target_id']))->toBe(['target_type' => Post::class, 'target_id' => 7])
        ->and(DB::table('upload_target_pivot')->count())->toBe(0);
});
