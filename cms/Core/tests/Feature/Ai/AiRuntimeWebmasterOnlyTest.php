<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

/**
 * The AI Runtime admin API is Webmaster only: providers and their keys, task models, budget, spend and the call log.
 *
 * The one exception is the model picker of the workflow editor (`GET ai-runtime/selectable-models`): it stays on
 * `workflow_project.viewAny`, so a workflow author who is not a Webmaster can still pick a model.
 */

use App\Constants\UserType;
use App\Http\Middleware\ApiLocalization;
use App\Http\Middleware\HttpsProtocol;
use App\Http\Middleware\Localization;
use App\Models\User;
use Cms\Core\Http\Middleware\ThrottlePerRoute;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

const ARW_BASE = '/api/v2/admin/ai-runtime';

/**
 * Create an admin account holding one role; a role level of 0 makes a Webmaster.
 *
 * @param list<string> $permissions Permissions of the role, as `group.name`.
 */
function arwUser(string $name, int $roleLevel, array $permissions = []): User
{
    $user = User::query()->forceCreate([
        'uuid' => (string) Str::uuid(),
        'name' => $name,
        'username' => $name . '-' . Str::lower(Str::random(6)),
        'email' => $name . '-' . Str::lower(Str::random(6)) . '@example.com',
        'email_verified_at' => now(),
        'password' => bcrypt(Str::random(20)),
        'type' => UserType::ADMIN,
        'level' => 1,
        'status' => null,
    ]);
    $role = Role::query()->create(['name' => $name . ' ' . Str::random(4), 'custom' => ['level' => $roleLevel]]);
    foreach ($permissions as $permission) {
        [$group, $ability] = explode('.', $permission, 2);
        $role->permissions()->attach(Permission::query()->firstOrCreate(['group' => $group, 'name' => $ability], ['title' => $permission]));
    }
    $user->roles()->attach($role);

    return $user;
}

beforeEach(function (): void {
    $this->withoutMiddleware([HttpsProtocol::class, Localization::class, ApiLocalization::class, ThrottleRequests::class, ThrottlePerRoute::class]);

    arwUser('filler', 50); // user id 1 is always a Webmaster
    $this->webmaster = arwUser('webmaster', 0);
    // Holds the settings and workflow rights a manager can be given: no permission opens these endpoints.
    $this->manager = arwUser('manager', 50, ['setting.viewAny', 'setting.update', 'workflow_project.viewAny']);
});

dataset('AI Runtime endpoints kept for Webmasters', [
    'overview' => ['GET', '', []],
    'spend' => ['GET', '/usage', []],
    'call log' => ['GET', '/calls?task=demo', []],
    'providers' => ['PUT', '/providers', ['providers' => []]],
    'task models' => ['PUT', '/tasks', ['tasks' => []]],
    'budget' => ['PUT', '/budget', ['monthly_usd' => 1, 'kill_switch' => true]],
    'uncertain calls' => ['GET', '/reservations', []],
    'settle a call' => ['POST', '/reservations/1/settle', ['cost_usd' => 1, 'source' => 'invoice']],
    'release a call' => ['POST', '/reservations/1/release', ['source' => 'invoice']],
    'connection test' => ['POST', '/test', ['provider' => 'openai']],
]);

test('a guest gets 401 and staff who are not Webmasters get 403', function (string $method, string $path, array $payload): void {
    $this->json($method, ARW_BASE . $path, $payload)->assertStatus(401);

    Sanctum::actingAs($this->manager->fresh(), ['*']);
    $this->json($method, ARW_BASE . $path, $payload)->assertStatus(403)->assertJsonPath('error_code', 'WEBMASTER_ONLY');
})->with('AI Runtime endpoints kept for Webmasters');

test('a refused budget change leaves the kill switch as it was', function (): void {
    Sanctum::actingAs($this->manager->fresh(), ['*']);
    $this->putJson(ARW_BASE . '/budget', ['monthly_usd' => 999, 'kill_switch' => true])->assertStatus(403);

    Sanctum::actingAs($this->webmaster->fresh(), ['*']);
    $this->getJson(ARW_BASE . '/usage')->assertOk()->assertJsonPath('data.kill_switch', false);
});

test('a Webmaster reads the overview, the spend and the call log and saves the budget', function (): void {
    Sanctum::actingAs($this->webmaster->fresh(), ['*']);

    $this->getJson(ARW_BASE)->assertOk()->assertJsonStructure(['data' => ['tasks', 'budget']]);
    $this->getJson(ARW_BASE . '/usage')->assertOk();
    $this->getJson(ARW_BASE . '/calls?task=demo')->assertOk();
    $this->putJson(ARW_BASE . '/budget', ['monthly_usd' => 12.5, 'kill_switch' => true, 'warning_percent' => 70])
        ->assertOk()->assertJsonPath('data.budget.monthly_usd', 12.5);
});

test('the model picker of the workflow editor stays open to workflow authors who are not Webmasters', function (): void {
    Sanctum::actingAs($this->manager->fresh(), ['*']);
    $this->getJson(ARW_BASE . '/selectable-models')->assertOk();

    // Without the workflow right the controller refuses; that refusal is not the Webmaster one.
    Sanctum::actingAs(arwUser('outsider', 50)->fresh(), ['*']);
    $refused = $this->getJson(ARW_BASE . '/selectable-models')->assertStatus(403);
    expect($refused->json('error_code'))->not->toBe('WEBMASTER_ONLY');
});
