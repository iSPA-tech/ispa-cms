<?php

/**
 * Shared lookups (admin permission pass, Milestone 5.6): every signed-in staff account may call them because forms
 * need them, but an account without the list key of the resource gets only the fields the forms read.
 *  - `enumerate`                full rows with `enumerate.viewAny`
 *  - `meta-attribute/search`    full rows with `meta_attribute.viewAny`
 *  - `utilities/modules`        full rows with `setting.viewAny` (the key of the Modules screen) or for a Webmaster
 */

use App\Constants\UserType;
use App\Models\User;
use Cms\Core\Models\Enumerate;
use Cms\Core\Models\EnumerateType;
use Cms\Core\Models\MetaAttribute;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;

uses(TestCase::class, RefreshDatabase::class);

const LOOKUP_ENUMERATE_FIELDS = ['id', 'name', 'name_alias', 'enum_key', 'type'];
const LOOKUP_ATTRIBUTE_FIELDS = ['id', 'name', 'type', 'translated_label'];
const LOOKUP_MODULE_FIELDS = ['name', 'alias', 'enabled'];

/** Sign in as a new staff account (never user 1) whose single role holds exactly the given keys. */
function lookupActingAs(array $keys, ?array $roleCustom = null): User
{
    if (! User::query()->exists()) {
        User::query()->create(['name' => 'First', 'email' => uniqid('first', true) . '@test.local', 'password' => Hash::make('password')]);
    }
    $user = User::query()->create(['name' => 'Staff', 'email' => uniqid('staff', true) . '@test.local', 'password' => Hash::make('password')]);
    $user->forceFill(['type' => UserType::ADMIN])->save();
    $role = Role::query()->create(['name' => uniqid('role', true), 'user_id' => $user->id, ...($roleCustom ? ['custom' => $roleCustom] : [])]);
    foreach ($keys as $key) {
        [$group, $name] = explode('.', $key, 2);
        $role->permissions()->attach(Permission::query()->firstOrCreate(['group' => $group, 'name' => $name], ['title' => $key])->id);
    }
    $user->roles()->attach($role->id);
    Sanctum::actingAs($user);

    return $user;
}

/** Every row has exactly these fields, whatever their order. */
function expectOnlyFields(array $rows, array $fields): void
{
    expect($rows)->not->toBeEmpty();
    foreach ($rows as $row) {
        expect(array_keys($row))->toEqualCanonicalizing($fields);
    }
}

beforeEach(function () {
    URL::forceScheme('https');
    $type = EnumerateType::query()->create(['name' => 'Lookup', 'key_name' => 'lookup_type']);
    $this->enumerate = Enumerate::query()->create([
        'name' => 'Đang bán', 'name_alias' => 'On sale', 'enum_key' => 'lookup_selling', 'type' => 'lookup_type',
        'type_id' => $type->id, 'input_type' => 'text', 'is_filter' => true, 'status' => true,
    ]);
    $this->attribute = MetaAttribute::query()->create([
        'name' => 'lookup_color', 'label' => 'Lookup colour', 'type' => 'string', 'input_type' => 'text', 'description' => 'Internal note',
    ]);
    $this->api = 'https://localhost/api/v2/admin/';
});

test('the lookup test never runs in the local environment, where every policy passes', function () {
    expect(app()->environment('local'))->toBeFalse();
});

test('enumerates without enumerate.viewAny carry only the fields a form reads', function (string $query, string $rowsAt) {
    lookupActingAs(['post.create', 'enumerate.view', 'enumerate.update']);

    $rows = $this->getJson($this->api . 'enumerate?' . $query)->assertOk()->json($rowsAt);

    expectOnlyFields($rows, LOOKUP_ENUMERATE_FIELDS);
    expect(collect($rows)->firstWhere('enum_key', 'lookup_selling'))->toEqual([
        'id' => $this->enumerate->id, 'name' => 'Đang bán', 'name_alias' => 'On sale', 'enum_key' => 'lookup_selling', 'type' => 'lookup_type',
    ]);
})->with([
    'filtered by type' => ['type=lookup_type', 'data'],
    'whole list' => ['', 'data'],
    'paginated' => ['type=lookup_type&per_page=10', 'data.data'],
]);

test('enumerates with enumerate.viewAny keep the full rows', function () {
    lookupActingAs(['enumerate.viewAny']);

    $row = $this->getJson($this->api . 'enumerate?type=lookup_type')->assertOk()->json('data.0');

    expect($row)->toHaveKeys([...LOOKUP_ENUMERATE_FIELDS, 'type_id', 'is_filter', 'status', 'input_type', 'created_at', 'updated_at']);
});

test('the enumerate search answers id and name to everyone', function (array $keys) {
    lookupActingAs($keys);

    expectOnlyFields($this->getJson($this->api . 'enumerate/search?type=lookup_type')->assertOk()->json('data'), ['id', 'name']);
})->with(['without the key' => [['post.create']], 'with the key' => [['enumerate.viewAny']]]);

test('the attribute search without meta_attribute.viewAny carries only the fields the picker reads', function () {
    lookupActingAs(['meta_class.viewAny', 'meta_class.update', 'meta_attribute.view']);

    $rows = $this->getJson($this->api . 'meta-attribute/search?keywords=lookup_color')->assertOk()->json('data');

    expectOnlyFields($rows, LOOKUP_ATTRIBUTE_FIELDS);
    expect($rows[0])->toEqual(['id' => $this->attribute->id, 'name' => 'lookup_color', 'type' => 'string', 'translated_label' => 'Lookup colour']);
});

test('the attribute search with meta_attribute.viewAny keeps the full rows', function () {
    lookupActingAs(['meta_attribute.viewAny']);

    $row = $this->getJson($this->api . 'meta-attribute/search?keywords=lookup_color')->assertOk()->json('data.0');

    expect($row)->toHaveKeys([...LOOKUP_ATTRIBUTE_FIELDS, 'label', 'description', 'input_type', 'total_values', 'created_at']);
});

test('the module list without setting.viewAny says only which modules are on', function () {
    lookupActingAs(['post.viewAny', 'setting.update']);

    $rows = $this->getJson($this->api . 'utilities/modules')->assertOk()->json('data');

    expectOnlyFields($rows, LOOKUP_MODULE_FIELDS);
    expect(collect($rows)->firstWhere('name', 'Core'))->toEqual(['name' => 'Core', 'alias' => 'core', 'enabled' => true]);
});

test('the module list keeps the full rows for setting.viewAny and for a Webmaster', function (array $keys, ?array $roleCustom) {
    lookupActingAs($keys, $roleCustom);

    $core = collect($this->getJson($this->api . 'utilities/modules')->assertOk()->json('data'))->firstWhere('name', 'Core');

    expect($core)->toHaveKeys([...LOOKUP_MODULE_FIELDS, 'path', 'version', 'requires', 'providers', 'switchable', 'quarantineReason', 'entitlement']);
})->with([
    'setting.viewAny' => [['setting.viewAny'], null],
    'Webmaster without the key' => [['post.viewAny'], ['level' => 0]],
]);
