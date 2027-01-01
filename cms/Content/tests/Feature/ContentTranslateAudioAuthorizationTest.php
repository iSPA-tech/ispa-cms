<?php

declare(strict_types=1);

use App\Clients\CmsClient;
use App\Constants\UserType;
use App\Events\TextToSpeechContentRequest;
use App\Events\TranslateContentRequest;
use App\Http\Middleware\ApiLocalization;
use App\Http\Middleware\HttpsProtocol;
use App\Http\Middleware\Localization;
use App\Models\User;
use Cms\Content\Models\Content;
use Cms\Content\Tests\Fixtures\ContentTargets\Place;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// Authorization of the translate and audio actions of a content, POST by id and PUT by uuid. Both spend on an outside
// service. Translating needs update on the source and on every translation it overwrites; audio needs content.confirm.

uses(TestCase::class, RefreshDatabase::class)->beforeEach(function (): void {
    $this->withoutMiddleware([ApiLocalization::class, ThrottleRequests::class, HttpsProtocol::class, Localization::class]);
    Http::preventStrayRequests();
    Http::fake();
    Bus::fake();
    Event::fake([TranslateContentRequest::class, TextToSpeechContentRequest::class]);

    $client = Mockery::mock(CmsClient::class);
    $client->shouldNotReceive('translate');
    $client->shouldNotReceive('textToSpeech');
    app()->instance(CmsClient::class, $client);

    foreach ([1 => 'vi', 2 => 'en', 3 => 'ko'] as $id => $path) {
        DB::table('languages')->updateOrInsert(['id' => $id], ['name' => $path, 'path' => $path, 'created_at' => now(), 'updated_at' => now()]);
    }
});

/** Sign in as a new staff account whose role holds exactly the given `group.ability` keys. */
function contentAuthzActingAs(array $keys, bool $webmaster = false): User
{
    // User id 1 is always the Webmaster; keep that id away from the accounts under test.
    if (! User::query()->exists()) {
        User::forceCreate(['name' => 'First', 'email' => 'first-' . uniqid('', true) . '@test.local', 'password' => bcrypt('secret'), 'type' => UserType::WEBMASTER]);
    }
    $user = User::forceCreate([
        'name' => 'Content Admin', 'email' => 'content-authz-' . uniqid('', true) . '@test.local',
        'password' => bcrypt('secret'), 'type' => UserType::WEBMASTER,
    ]);
    $role = Role::query()->create(['name' => 'Content authz ' . uniqid('', true)] + ($webmaster ? ['custom' => ['level' => 0]] : []));
    foreach ($keys as $key) {
        [$group, $name] = explode('.', $key, 2);
        $role->permissions()->attach(Permission::query()->firstOrCreate(['group' => $group, 'name' => $name], ['title' => $key])->id);
    }
    $user->roles()->attach($role->id);
    $user = User::query()->findOrFail($user->id);
    expect($user->id)->not->toBe(1)->and($user->isWebmaster())->toBe($webmaster);
    Sanctum::actingAs($user);

    return $user;
}

function contentAuthzRecord(?int $ownerId = null, int $languageId = 1): Content
{
    return Content::withoutEvents(static fn (): Content => Content::query()->forceCreate([
        'uuid' => (string) str()->uuid(), 'name' => 'Authz content ' . $languageId, 'language_id' => $languageId,
        'content' => [['type' => 'text', 'value' => 'Body']], 'is_confirmed' => false, 'user_id' => $ownerId,
        'target_type' => 'App\\Models\\AuthzTarget', 'target_id' => 7,
    ]));
}

/** Refused with the "no permission" answer, no row written or changed, nothing started. */
function contentAuthzExpectRefused($response, array $before): void
{
    $refused = $response->status() === 403
        || ($response->status() === 400 && $response->json('message') === __('mgs.no.permission'));
    expect($refused)->toBeTrue('answered ' . $response->status() . ' ' . $response->getContent())
        ->and(contentAuthzRows())->toEqual($before);
    Event::assertNotDispatched(TranslateContentRequest::class);
    Event::assertNotDispatched(TextToSpeechContentRequest::class);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
}

function contentAuthzRows(): array
{
    return [DB::table('contents')->orderBy('id')->get()->all(), DB::table('uploads')->count()];
}

it('is not run in the local environment, where every policy passes', function (): void {
    expect(app()->environment('local'))->toBeFalse();
});

it('refuses to translate a record without content.update', function (array $keys, bool $webmaster): void {
    contentAuthzActingAs($keys, $webmaster);
    $record = contentAuthzRecord();
    $before = contentAuthzRows();

    contentAuthzExpectRefused($this->postJson("/api/v2/admin/content/translate/{$record->id}/en"), $before);
})->with([
    'no content key' => [['contact.viewAny'], false],
    'viewAny only' => [['content.viewAny'], false],
    'create only' => [['content.create'], false],
    'every other content key' => [['content.viewAny', 'content.view', 'content.create', 'content.delete', 'content.confirm'], false],
    'Webmaster without the key' => [[], true],
]);

it('refuses to translate the record of another author, also when the translation exists', function (): void {
    $other = contentAuthzActingAs([]);
    contentAuthzActingAs(['content.viewAny']);
    $record = contentAuthzRecord($other->id);
    contentAuthzRecord($other->id, 2);
    $before = contentAuthzRows();

    contentAuthzExpectRefused($this->postJson("/api/v2/admin/content/translate/{$record->id}/en"), $before);
});

it('translates with content.update or as the author of the record', function (bool $author): void {
    $user = contentAuthzActingAs($author ? [] : ['content.update']);
    $record = contentAuthzRecord($author ? $user->id : null);

    $this->postJson("/api/v2/admin/content/translate/{$record->id}/en")->assertOk()->assertJsonPath('status', 'success');

    $translation = Content::query()->where('language_id', 2)->where('target_id', 7)->sole();
    Event::assertDispatchedTimes(TranslateContentRequest::class, 2);
    Event::assertDispatched(
        TranslateContentRequest::class,
        static fn (TranslateContentRequest $event): bool => $event->fromContentId === $record->id && $event->toContentId === $translation->id,
    );
    Http::assertNothingSent();
})->with(['content.update' => [false], 'the author' => [true]]);

it('refuses to make audio without content.confirm', function (array $keys, bool $webmaster): void {
    contentAuthzActingAs($keys, $webmaster);
    $record = contentAuthzRecord();
    $before = contentAuthzRows();

    contentAuthzExpectRefused($this->postJson("/api/v2/admin/content/audio/{$record->id}"), $before);
})->with([
    'no content key' => [['contact.viewAny'], false],
    'viewAny only' => [['content.viewAny'], false],
    'create only' => [['content.create'], false],
    'update only' => [['content.update'], false],
    'every other content key' => [['content.viewAny', 'content.view', 'content.create', 'content.update', 'content.delete'], false],
    'Webmaster without the key' => [[], true],
]);

// The same answer as the sibling PUT content/{uuid}/convert: being the author is not enough.
it('refuses the author without content.confirm on both audio routes', function (): void {
    $record = contentAuthzRecord(contentAuthzActingAs([])->id);
    $before = contentAuthzRows();

    contentAuthzExpectRefused($this->putJson("/api/v2/admin/content/{$record->uuid}/convert"), $before);
    contentAuthzExpectRefused($this->postJson("/api/v2/admin/content/audio/{$record->id}"), $before);
});

it('makes audio with content.confirm', function (): void {
    contentAuthzActingAs(['content.confirm']);
    $record = contentAuthzRecord();

    $this->postJson("/api/v2/admin/content/audio/{$record->id}")->assertOk()->assertJsonPath('status', 'success');

    Event::assertDispatchedTimes(TextToSpeechContentRequest::class, 1);
    Event::assertDispatched(TextToSpeechContentRequest::class, static fn (TextToSpeechContentRequest $event): bool => $event->contentId === $record->id);
    Http::assertNothingSent();
});

// ---- Milestone 5: the translation that is overwritten is judged too ----

/** A real target: the PUT action reads its uid. */
function contentAuthzTarget(): Place
{
    require_once dirname(__DIR__) . '/Fixtures/ContentTargets.php';
    Schema::create('content_test_targets', static function (Blueprint $table): void {
        $table->id();
        $table->string('name')->nullable();
        $table->string('uid')->nullable();
    });

    return Place::query()->create(['name' => 'Authz place', 'uid' => 'p-1']);
}

/** The policy answers no to update on the named rows and yes to everything else, whatever keys the account holds. */
function contentAuthzRefuseUpdateOn(Content ...$rows): void
{
    $policy = new class
    {
        /** @var list<int> */
        public static array $refused = [];

        public function update(User $user, Content $model): bool
        {
            return ! in_array($model->id, self::$refused, true);
        }
    };
    $policy::$refused = array_map(static fn (Content $row): int => $row->id, $rows);
    Gate::policy(Content::class, $policy::class);
}

it('refuses an author who would overwrite the translation of somebody else', function (?bool $owned): void {
    $other = contentAuthzActingAs([]);
    $author = contentAuthzActingAs(['content.viewAny', 'content.create']);
    $record = contentAuthzRecord($author->id);
    contentAuthzRecord($owned ? $other->id : null, 2);
    $before = contentAuthzRows();

    contentAuthzExpectRefused($this->postJson("/api/v2/admin/content/translate/{$record->id}/en"), $before);
})->with(['written by another account' => [true], 'without an author' => [false]]);

it('overwrites an existing translation with content.update or as the author of both', function (bool $author): void {
    $other = contentAuthzActingAs([]);
    $user = contentAuthzActingAs($author ? [] : ['content.update']);
    $record = contentAuthzRecord($author ? $user->id : $other->id);
    $translation = contentAuthzRecord($author ? $user->id : $other->id, 2);

    $this->postJson("/api/v2/admin/content/translate/{$record->id}/en")->assertOk()->assertJsonPath('status', 'success');

    expect(Content::query()->count())->toBe(2);
    Event::assertDispatchedTimes(TranslateContentRequest::class, 2);
    Event::assertDispatched(TranslateContentRequest::class, static fn (TranslateContentRequest $event): bool => $event->toContentId === $translation->id);
})->with(['content.update' => [false], 'the author of both' => [true]]);

// The PUT action reads the source without its author, so ownership never counts there: only content.update opens it.
it('refuses the PUT translate without content.update, also for the author', function (array $keys): void {
    $user = contentAuthzActingAs($keys);
    $target = contentAuthzTarget();
    $record = contentAuthzRecord($user->id);
    $translation = contentAuthzRecord($user->id, 2);
    Content::query()->update(['target_type' => $target::class, 'target_id' => $target->id]);
    $before = contentAuthzRows();

    foreach ([$record, $translation] as $row) {
        contentAuthzExpectRefused($this->putJson("/api/v2/admin/content/{$row->uuid}/translate", ['force' => true]), $before);
    }
})->with([
    'no content key' => [[]],
    'every other content key' => [['content.viewAny', 'content.view', 'content.create', 'content.delete', 'content.confirm']],
]);

it('translates every language through the PUT action with content.update', function (): void {
    contentAuthzActingAs(['content.update']);
    $target = contentAuthzTarget();
    $record = contentAuthzRecord();
    contentAuthzRecord(null, 2);
    contentAuthzRecord(null, 3);
    Content::query()->update(['target_type' => $target::class, 'target_id' => $target->id]);

    $this->putJson("/api/v2/admin/content/{$record->uuid}/translate", ['force' => true])->assertOk()->assertJsonPath('status', 'success');

    Event::assertDispatchedTimes(TranslateContentRequest::class, 4);
    Http::assertNothingSent();
});

it('starts nothing through the PUT action when one of the translations may not be updated', function (): void {
    contentAuthzActingAs(['content.update']);
    $target = contentAuthzTarget();
    $record = contentAuthzRecord();
    contentAuthzRecord(null, 2);
    $locked = contentAuthzRecord(null, 3);
    Content::query()->update(['target_type' => $target::class, 'target_id' => $target->id]);
    contentAuthzRefuseUpdateOn($locked);
    $before = contentAuthzRows();

    contentAuthzExpectRefused($this->putJson("/api/v2/admin/content/{$record->uuid}/translate", ['force' => true]), $before);
});

it('makes audio through the PUT action with content.confirm', function (): void {
    contentAuthzActingAs(['content.confirm']);
    $record = contentAuthzRecord();

    $this->putJson("/api/v2/admin/content/{$record->uuid}/convert")->assertOk()->assertJsonPath('status', 'success');

    Event::assertDispatchedTimes(TextToSpeechContentRequest::class, 1);
    Http::assertNothingSent();
});

// Reading one record (GET content/{uuid}) follows ContentPolicy::view: content.view, or the record's owner.

it('refuses to show a record without content.view', function (array $keys, bool $webmaster): void {
    contentAuthzActingAs($keys, $webmaster);
    $record = contentAuthzRecord();
    $before = contentAuthzRows();

    $response = $this->getJson("/api/v2/admin/content/{$record->uuid}");

    contentAuthzExpectRefused($response, $before);
    expect($response->getContent())->not->toContain('Authz content');
})->with([
    'no content key' => [['contact.viewAny'], false],
    'viewAny only' => [['content.viewAny'], false],
    'every other content key' => [['content.viewAny', 'content.create', 'content.update', 'content.delete', 'content.confirm'], false],
    'Webmaster without the key' => [[], true],
]);

it('shows a record with content.view, and to its owner without a key', function (): void {
    contentAuthzActingAs(['content.view']);
    $record = contentAuthzRecord();
    $this->getJson("/api/v2/admin/content/{$record->uuid}")->assertOk()->assertJsonPath('status', 'success')->assertJsonPath('data.uuid', $record->uuid);

    $owner = contentAuthzActingAs([]);
    $own = contentAuthzRecord($owner->id, 2);
    $this->getJson("/api/v2/admin/content/{$own->uuid}")->assertOk()->assertJsonPath('status', 'success')->assertJsonPath('data.uuid', $own->uuid);
});
