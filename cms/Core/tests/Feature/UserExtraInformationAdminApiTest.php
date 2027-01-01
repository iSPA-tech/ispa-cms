<?php

use App\Http\Middleware\ApiLocalization;
use App\Http\Middleware\HttpsProtocol;
use App\Http\Middleware\Localization;
use App\Models\User;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Services\MetaAssignmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/*
 * Extra information of a user (birthday, website, gender...) survives a save from the admin form.
 */
uses(Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->withoutMiddleware([
        HttpsProtocol::class,
        Localization::class,
        ApiLocalization::class,
        ThrottleRequests::class,
    ]);

    DB::table('enumerates')->updateOrInsert(
        ['enum_key' => 'user_active'],
        ['name' => 'Active', 'type' => 'user_status', 'status' => true, 'created_at' => now(), 'updated_at' => now()],
    );

    $this->classId = DB::table('meta_classes')->insertGetId([
        'name' => 'Thông tin tài khoản', 'target' => 'User', 'type' => 'class', 'created_at' => now(),
    ]);
    foreach ([
        ['birthday', 'date', 'date'],
        ['website', 'string', 'url'],
        ['gender', 'tinyInt', 'number'],
        ['organization', 'string', 'text'],
    ] as [$name, $type, $input]) {
        DB::table('meta_class_attribute_pivot')->insert([
            'meta_class_id' => $this->classId,
            'meta_attribute_id' => DB::table('meta_attributes')->insertGetId([
                'name' => $name, 'label' => $name, 'type' => $type, 'input_type' => $input,
                'is_filter' => true, 'created_at' => now(),
            ]),
        ]);
    }

    $this->admin = userWithExtraInformation(['type' => 0, 'level' => 0]);
    $role = Role::query()->create(['name' => 'User editor']);
    // `role`: the create form sends the roles of the new user, which only an account with user.role may give.
    foreach (['create', 'update', 'role'] as $name) {
        $role->permissions()->attach(Permission::query()->create(['group' => 'user', 'name' => $name, 'title' => $name]));
    }
    $this->admin->roles()->attach($role);
    $this->role = $role;
    $this->actingAs($this->admin->refresh(), 'sanctum');
});

function userWithExtraInformation(array $overrides = []): User
{
    return User::query()->forceCreate([
        'uuid' => (string) Str::uuid(),
        'name' => 'Nguyễn Văn An',
        'username' => 'user-' . Str::lower(Str::random(8)),
        'email' => Str::lower(Str::random(8)) . '@example.com',
        'password' => Hash::make('secret123'),
        'type' => 3,
        'level' => 99,
        'status' => 'user_active',
        ...$overrides,
    ]);
}

/**
 * Extra information the user already has, stored without the form.
 *
 * @param array<string, mixed> $values
 */
function storeExtraInformation(User $user, array $values): void
{
    app(MetaAssignmentService::class)->assignMany($user, test()->classId, $values);
}

/** What the edit screen receives, by attribute name. */
function readExtraInformation(User $user): array
{
    return test()->getJson("/api/v2/admin/user/{$user->uuid}/edit")
        ->assertJsonPath('status', 'success')
        ->json('data.meta');
}

/** Save the user as the form does; without `$meta` the request does not name the extra information at all. */
function saveUserForm(User $user, ?array $meta = null): void
{
    test()->putJson("/api/v2/admin/user/{$user->uuid}", [
        'name' => $user->name,
        'status' => 'user_active',
        ...($meta === null ? [] : ['meta' => $meta]),
    ])->assertJsonPath('status', 'success');
}

/** @param array<string, mixed> $values */
function extraInformation(array $values): array
{
    return array_map(static fn (mixed $value): array => ['class_id' => test()->classId, 'value' => $value], $values);
}

/** The values on the edit screen, sorted by attribute name. */
function extraInformationValues(User $user): array
{
    return collect(readExtraInformation($user))->map(static fn (array $row): mixed => $row['value'])->sortKeys()->all();
}

test('saving what the edit screen received keeps all extra information', function () {
    $user = userWithExtraInformation();
    storeExtraInformation($user, [
        'birthday' => '1990-05-20', 'website' => 'https://example.com', 'gender' => 0, 'organization' => 'Giáo xứ Tân Định',
    ]);
    $before = extraInformationValues($user);
    expect($before)->toMatchArray(['website' => 'https://example.com', 'gender' => 0, 'organization' => 'Giáo xứ Tân Định']);

    saveUserForm($user, readExtraInformation($user));

    expect(extraInformationValues($user))->toBe($before)
        ->and($user->meta()->count())->toBe(4);
});

test('a save that does not name the extra information keeps it', function () {
    $user = userWithExtraInformation();
    storeExtraInformation($user, ['website' => 'https://example.com', 'gender' => 1]);

    saveUserForm($user);

    expect(extraInformationValues($user))->toMatchArray(['website' => 'https://example.com', 'gender' => 1]);
});

test('information that is not sent stays and a cleared one goes', function () {
    $user = userWithExtraInformation();
    storeExtraInformation($user, ['website' => 'https://example.com', 'gender' => 1, 'organization' => 'Ban truyền thông']);

    saveUserForm($user, extraInformation(['website' => null, 'organization' => 'Ban giáo lý']));

    expect(extraInformationValues($user))->toMatchArray(['website' => '', 'gender' => 1, 'organization' => 'Ban giáo lý'])
        ->and($user->meta()->count())->toBe(2);
});

test('a date stays on its day for an account in another timezone', function () {
    DB::table('user_settings')->insert([
        'user_id' => $this->admin->id, 'setting_group' => 'localization', 'setting_key' => 'timezone',
        'setting_value' => json_encode(['value' => 'Europe/Paris', 'type' => 'select']), 'created_at' => now(),
    ]);
    $this->actingAs(User::query()->findOrFail($this->admin->id), 'sanctum');
    expect(get_timezone())->toBe('Europe/Paris');
    $user = userWithExtraInformation();
    storeExtraInformation($user, ['birthday' => '1990-05-20']);

    // The edit screen receives the day as a moment in UTC and sends it back like that.
    saveUserForm($user, readExtraInformation($user));
    saveUserForm($user, readExtraInformation($user));

    expect(DB::table('meta_values_date')->where('id', $user->meta()->sole()->value_id)->value('value'))
        ->toBe('1990-05-20 00:00:00');
});

test('a new user keeps the extra information of the create form', function () {
    $this->postJson('/api/v2/admin/user', [
        'name' => 'Trần Thị Bình',
        'username' => 'tran-thi-binh',
        'email' => 'binh@example.com',
        'password' => 'Str0ng-Passw0rd!',
        'roles' => [$this->role->id],
        'status' => 'user_active',
        // The create form adds these to every entry.
        'meta' => collect(extraInformation(['birthday' => '1990-05-20', 'gender' => 1, 'website' => null]))
            ->map(static function (array $entry, string $name): array {
                $attribute = DB::table('meta_attributes')->where('name', $name)->first();

                return $entry + ['meta_id' => 0, 'type' => $attribute->type, 'attr_id' => $attribute->id];
            })->all(),
    ])->assertJsonPath('status', 'success');

    $user = User::query()->where('username', 'tran-thi-binh')->sole();
    expect(extraInformationValues($user))->toMatchArray(['gender' => 1, 'website' => ''])
        ->and($user->meta()->count())->toBe(2);
});
