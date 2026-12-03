<?php

use App\Http\Middleware\ApiAdminVerify;
use App\Http\Middleware\ApiLocalization;
use App\Http\Middleware\HttpsProtocol;
use App\Http\Middleware\Localization;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Session;
use Laravel\Sanctum\Sanctum;

uses(\Cms\Core\Tests\TestCase::class);

class TranslatePlatformFilterTestUser extends User
{
    public function hasRole(string $key = null): bool
    {
        return $key === 'translate.viewAny';
    }
}

beforeEach(function (): void {
    $this->withoutVite();
    $this->withoutMiddleware([ApiAdminVerify::class, ApiLocalization::class, HttpsProtocol::class, Localization::class, ThrottleRequests::class]);
    Session::put('language-locale-' . config('app.locale'), 'en');
    Session::put('language-locales', []);

    Schema::dropIfExists('translates');
    Schema::create('translates', static function (Blueprint $table): void {
        $table->id();
        $table->json('modules')->nullable();
        $table->string('group_name', 20)->nullable();
        $table->string('name', 100)->nullable();
        $table->text('text')->nullable();
        $table->boolean('for_web')->default(false);
        $table->boolean('for_adm')->default(false);
        $table->boolean('for_app')->default(false);
        $table->string('status', 50)->nullable();
        $table->boolean('is_used')->default(false);
        $table->timestamp('last_scanned_at')->nullable();
        $table->json('used_in')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });
    $rows = [];
    foreach (range(1, 25) as $i) {
        $rows[] = ['group_name' => 'text', 'name' => "text.adm_$i", 'text' => '{"vi":"a"}', 'for_adm' => true];
    }
    $rows[] = ['group_name' => 'web', 'name' => 'web.only', 'text' => '{"vi":"w"}', 'for_adm' => false];
    $rows[] = ['group_name' => 'text', 'name' => 'text.app_only', 'text' => '{"vi":"p"}', 'for_adm' => false];
    DB::table('translates')->insert($rows);
    DB::table('translates')->where('name', 'web.only')->update(['for_web' => true]);
    DB::table('translates')->where('name', 'text.app_only')->update(['for_app' => true]);

    $user = new TranslatePlatformFilterTestUser();
    $user->forceFill(['id' => 1, 'name' => 'Admin', 'email' => 'admin@example.test', 'type' => 0, 'level' => 0]);
    $user->exists = true;
    Sanctum::actingAs($user, ['*']);
});

afterEach(function (): void {
    Schema::dropIfExists('translates');
});

it('lists only the keys of the requested platform tab', function (): void {
    $web = $this->getJson('/api/v2/admin/translate?type=for_web')->assertOk()->json('data.data');
    $app = $this->getJson('/api/v2/admin/translate?type=for_app')->assertOk()->json('data.data');

    expect(collect($web)->pluck('name')->all())->toBe(['web.only'])
        ->and(collect($app)->pluck('name')->all())->toBe(['text.app_only']);
});

it('ignores an unknown type instead of querying that column', function (): void {
    $this->getJson('/api/v2/admin/translate?type=password')->assertOk();
});

it('honours the page size the admin table sends', function (): void {
    $rows = $this->getJson('/api/v2/admin/translate?type=for_adm&pageSize=10')->assertOk()->json('data.data');

    expect($rows)->toHaveCount(10);
});
