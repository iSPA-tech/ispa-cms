<?php

declare(strict_types=1);

use App\Models\Province;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(\Tests\TestCase::class, RefreshDatabase::class);

/** The seeded provinces hold their settings as JSON text inside JSON: a new shop had no phone code and refused every order. */
it('reads the settings of a province in both stored forms', function (mixed $stored): void {
    $province = Province::query()->forceCreate(['uuid' => 'vn', 'name' => 'Vietnam', 'config' => $stored]);

    expect(Province::query()->findOrFail($province->id)->config)->toBe(['phoneCode' => '+84']);
})->with([
    'as seeded' => ['{"phoneCode":"+84"}'],
    'as the admin saves it' => [['phoneCode' => '+84']],
]);
