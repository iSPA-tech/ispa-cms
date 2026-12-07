<?php

use Cms\Core\Admin\Resources\Field;
use Cms\Core\Support\ApiSchema\JsonSchemaMapper;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

uses(\Cms\Core\Tests\TestCase::class);

enum JsonSchemaMapperTestStatus: string
{
    case Draft = 'draft';
    case Live = 'live';
}

function mapRules(array $rules): array
{
    return json_decode(json_encode((new JsonSchemaMapper)->fromRules($rules)), true);
}

it('maps the common rules to JSON Schema keywords', function (string $rule, array $expected) {
    $schema = mapRules(['value' => $rule]);

    expect($schema['properties']['value'])->toMatchArray($expected);
})->with([
    'string max' => ['string|max:20', ['type' => 'string', 'maxLength' => 20]],
    'string min' => ['string|min:3', ['type' => 'string', 'minLength' => 3]],
    'string size' => ['string|size:4', ['type' => 'string', 'minLength' => 4, 'maxLength' => 4]],
    'integer between' => ['integer|between:1,10', ['type' => 'integer', 'minimum' => 1, 'maximum' => 10]],
    'numeric min' => ['numeric|min:0.5', ['type' => 'number', 'minimum' => 0.5]],
    'boolean' => ['boolean', ['type' => 'boolean']],
    'array max' => ['array|max:5', ['type' => 'array', 'maxItems' => 5]],
    'nullable string' => ['nullable|string', ['type' => ['string', 'null']]],
    'email' => ['email', ['type' => 'string', 'format' => 'email']],
    'url' => ['url', ['type' => 'string', 'format' => 'uri']],
    'uuid' => ['uuid', ['type' => 'string', 'format' => 'uuid']],
    'date_format Y-m-d' => ['date_format:Y-m-d', ['type' => 'string', 'format' => 'date']],
    'in strings' => ['string|in:a,b', ['enum' => ['a', 'b']]],
    'in integers' => ['integer|in:1,2', ['enum' => [1, 2]]],
    'file' => ['file|max:2048', ['type' => 'string', 'format' => 'binary']],
    'image' => ['image', ['type' => 'string', 'format' => 'binary']],
    'regex' => ['regex:/^[a-z]+$/', ['type' => 'string', 'pattern' => '^[a-z]+$']],
    'digits' => ['digits:6', ['pattern' => '^[0-9]{6}$']],
    'multiple_of' => ['integer|multiple_of:5', ['type' => 'integer', 'multipleOf' => 5]],
]);

it('lists required attributes and keeps sometimes and conditional ones optional', function () {
    $schema = mapRules([
        'name' => 'required|string',
        'nick' => 'sometimes|required|string',
        'email' => ['required_if:type,person', 'email'],
        'note' => 'nullable|string',
    ]);

    expect($schema['required'])->toBe(['name', 'nick'])
        ->and($schema['properties']['email']['description'])->toContain('Conditional: required_if:type,person')
        ->and($schema['properties']['nick']['description'])->toContain('Validated only when sent');
});

it('describes exists and unique as the plain type with a note', function () {
    $schema = mapRules([
        'owner_uuid' => 'required|uuid|exists:users,uuid',
        'slug' => ['string', Rule::unique('posts', 'slug')],
        'tag_id' => ['integer', Rule::exists('tags', 'id')],
    ]);

    expect($schema['properties']['owner_uuid'])->toMatchArray(['type' => 'string', 'format' => 'uuid'])
        ->and($schema['properties']['owner_uuid']['description'])->toContain('Must exist in users.uuid')
        ->and($schema['properties']['slug']['description'])->toContain('Must be unique in posts')
        ->and($schema['properties']['tag_id']['type'])->toBe('integer');
});

it('nests dot and star keys into objects and arrays', function () {
    $schema = mapRules([
        'items' => 'required|array|min:1',
        'items.*.sku' => 'required|string',
        'items.*.qty' => 'integer|min:1',
        'meta.title' => 'string',
        'tags.*' => 'string|max:30',
    ]);

    $items = $schema['properties']['items'];
    expect($items['type'])->toBe('array')
        ->and($items['minItems'])->toBe(1)
        ->and($items['items']['type'])->toBe('object')
        ->and($items['items']['required'])->toBe(['sku'])
        ->and($items['items']['properties']['qty'])->toMatchArray(['type' => 'integer', 'minimum' => 1])
        ->and($schema['properties']['meta']['properties']['title']['type'])->toBe('string')
        ->and($schema['properties']['tags']['items'])->toMatchArray(['type' => 'string', 'maxLength' => 30])
        ->and($schema['required'])->toBe(['items']);
});

it('adds the confirmation property of a confirmed attribute', function () {
    $schema = mapRules(['password' => 'required|string|min:8|confirmed']);

    expect($schema['required'])->toBe(['password', 'password_confirmation'])
        ->and($schema['properties']['password_confirmation'])->toMatchArray(['type' => 'string', 'minLength' => 8]);
});

it('reads recognisable rule objects', function () {
    $schema = mapRules([
        'kind' => ['required', Rule::in(['x', 'y'])],
        'status' => [Rule::enum(JsonSchemaMapperTestStatus::class)],
        'not' => [Rule::notIn(['z'])],
        'secret' => ['required', Password::min(8)],
        'doc' => [\Illuminate\Validation\Rules\File::types(['pdf'])],
    ]);

    expect($schema['properties']['kind']['enum'])->toBe(['x', 'y'])
        ->and($schema['properties']['status']['enum'])->toBe(['draft', 'live'])
        ->and($schema['properties']['not']['description'])->toContain('Must not be one of: z')
        ->and($schema['properties']['secret']['type'])->toBe('string')
        ->and($schema['properties']['doc']['format'])->toBe('binary')
        ->and(JsonSchemaMapper::hasBinary((new JsonSchemaMapper)->fromRules(['doc' => 'file'])))->toBeTrue();
});

it('describes unknown and conditional rules without running them', function () {
    $ran = false;
    $schema = mapRules([
        'a' => ['string', function () use (&$ran) { $ran = true; }],
        'b' => [Rule::requiredIf(function () use (&$ran) { $ran = true; return true; })],
        'c' => [Rule::when(function () use (&$ran) { $ran = true; return true; }, ['required'])],
        'd' => 'string|weird_rule:1,2',
    ]);

    expect($ran)->toBeFalse()
        ->and($schema)->not->toHaveKey('required')
        ->and($schema['properties']['a']['description'])->toContain('closure')
        ->and($schema['properties']['b']['description'])->toContain('Conditional rule')
        ->and($schema['properties']['c']['description'])->toContain('Conditional rule')
        ->and($schema['properties']['d']['description'])->toContain('Rule: weird_rule:1,2');
});

it('maps resource fields for a context from their definitions only', function () {
    $ran = false;
    $fields = [
        Field::text('name')->required()->max(120),
        Field::email('email'),
        Field::number('price')->min(0),
        Field::boolean('active'),
        Field::date('starts_on')->required(),
        Field::enum('kind', ['a', 'b'])->required(),
        Field::relation('owner_uuid', 'core/users')->relationExists(function () use (&$ran) { $ran = true; return true; }),
        Field::relation('tag_uuids', 'core/tags')->multiple(),
        Field::text('code')->onlyOn('create'),
        Field::count('children_count'),
        Field::text('note')->requiredWhen(['field' => 'kind', 'op' => 'eq', 'value' => 'b']),
    ];

    $schema = json_decode(json_encode((new JsonSchemaMapper)->fromFields($fields, 'update')), true);

    expect($ran)->toBeFalse()
        ->and($schema['required'])->toBe(['name', 'starts_on', 'kind'])
        ->and($schema['properties'])->not->toHaveKeys(['code', 'children_count'])
        ->and($schema['properties']['name'])->toMatchArray(['type' => 'string', 'maxLength' => 120])
        ->and($schema['properties']['email'])->toMatchArray(['type' => ['string', 'null'], 'format' => 'email'])
        ->and($schema['properties']['price'])->toMatchArray(['type' => ['number', 'null'], 'minimum' => 0])
        ->and($schema['properties']['starts_on'])->toMatchArray(['type' => 'string', 'format' => 'date'])
        ->and($schema['properties']['kind']['enum'])->toBe(['a', 'b'])
        ->and($schema['properties']['owner_uuid'])->toMatchArray(['type' => ['string', 'null'], 'format' => 'uuid'])
        ->and($schema['properties']['tag_uuids']['type'])->toBe(['array', 'null'])
        ->and($schema['properties']['tag_uuids']['items']['format'])->toBe('uuid')
        ->and($schema['properties']['note']['description'])->toContain('Conditional: required when');
});
