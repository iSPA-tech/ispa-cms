<?php

declare(strict_types=1);

namespace Cms\Core\Tests\Feature\Admin;

use App\Http\Middleware\ApiAdminVerify;
use App\Http\Middleware\ApiAdminVerifyMiddleware;
use App\Http\Middleware\ApiLocalization;
use App\Http\Middleware\Authenticate;
use App\Http\Middleware\HttpsProtocol;
use App\Http\Middleware\Localization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The `search` route behind the admin pickers: it answers what was typed, and never the whole table.
 */
final class SearchTraitTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v2/admin/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([
            Authenticate::class,
            ApiAdminVerify::class,
            ApiAdminVerifyMiddleware::class,
            ApiLocalization::class,
            ThrottleRequests::class,
            HttpsProtocol::class,
            Localization::class,
        ]);
        DB::table('users')->insert([
            'id' => 1, 'uuid' => (string) Str::uuid(), 'name' => 'Webmaster', 'username' => 'webmaster',
            'email' => 'webmaster@example.test', 'password' => 'secret-hash', 'created_at' => now(),
        ]);
        $this->actingAs(User::query()->findOrFail(1));
    }

    #[DataProvider('pickers')]
    public function test_a_keyword_narrows_the_list(string $route, string $table): void
    {
        $this->addRow($table, 'Nguyễn An');
        $this->addRow($table, 'Trần Bình');

        $this->getJson(self::API . $route . '?keywords=' . urlencode('Trần'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Trần Bình');
    }

    #[DataProvider('pickers')]
    public function test_a_chosen_row_is_found_by_its_id(string $route, string $table): void
    {
        $this->addRow($table, 'Nguyễn An');
        $id = $this->addRow($table, 'Trần Bình');

        $this->getJson(self::API . "$route?id=$id")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $id);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function pickers(): array
    {
        $pickers = [
            'users' => ['user/search', 'users'],
            'roles' => ['role/search', 'roles'],
            'contacts' => ['contact/search', 'contacts'],
        ];
        // Pickers of modules that a release may not carry: their tables come with the module.
        $modules = dirname(__DIR__, 4);
        if (is_dir("$modules/Product")) {
            $pickers['brands'] = ['brand/search', 'brands'];
        }
        if (is_dir("$modules/RealEstate")) {
            $pickers['investors'] = ['real-estate/investor/search', 'real_estate_investors'];
        }

        return $pickers;
    }

    public function test_the_list_is_never_longer_than_the_limit(): void
    {
        for ($i = 0; $i < 105; $i++) {
            $this->addRow('roles', "Role $i");
        }

        $this->getJson(self::API . 'role/search')->assertJsonCount(20, 'data');
        $this->getJson(self::API . 'role/search?pageSize=1')->assertJsonCount(1, 'data');
        $this->getJson(self::API . 'role/search?pageSize=10')->assertJsonCount(10, 'data');
        $this->getJson(self::API . 'role/search?pageSize=5000')->assertJsonCount(100, 'data');
        $this->getJson(self::API . 'role/search?pageSize=-1')->assertJsonCount(1, 'data');
    }

    public function test_several_chosen_rows_are_found_by_their_ids(): void
    {
        $first = $this->addRow('roles', 'Editor');
        $this->addRow('roles', 'Author');
        $last = $this->addRow('roles', 'Reviewer');

        $rows = $this->getJson(self::API . "role/search?id[]=$first&id[]=$last")->assertOk()->json('data');

        $this->assertSame([$first, $last], array_column($rows, 'id'));
    }

    public function test_like_signs_are_normal_characters(): void
    {
        $this->addRow('roles', 'Giảm 50% phí');
        $this->addRow('roles', 'Giảm 500 phí');
        $this->addRow('roles', 'team_lead');
        $this->addRow('roles', 'team lead!');

        foreach (['50%' => 'Giảm 50% phí', 'm_l' => 'team_lead', 'lead!' => 'team lead!'] as $typed => $found) {
            $rows = $this->getJson(self::API . 'role/search?keywords=' . urlencode($typed))->assertOk()->json('data');
            $this->assertSame([$found], array_column($rows, 'name'), "Searching for $typed");
        }
    }

    public function test_a_contact_is_also_found_by_its_email(): void
    {
        $this->addRow('contacts', 'Trần Bình', ['email' => 'binh@example.test', 'type' => 1]);
        $this->addRow('contacts', 'Nguyễn An', ['email' => 'an@example.test', 'type' => 1]);
        $this->addRow('contacts', 'Lê Binh', ['email' => 'le@example.test', 'type' => 2]);

        $rows = $this->getJson(self::API . 'contact/search?keywords=binh@')->assertOk()->json('data');
        $this->assertSame(['Trần Bình'], array_column($rows, 'name'));

        //  The name and the email are alternatives; every other filter still has to match.
        $rows = $this->getJson(self::API . 'contact/search?keywords=inh&type=1')->assertOk()->json('data');
        $this->assertSame(['Trần Bình'], array_column($rows, 'name'));
    }

    public function test_unknown_hidden_and_empty_filters_are_ignored(): void
    {
        $this->addRow('users', 'Nguyễn An');

        //  `password` is a column of the table, but no one may look rows up by it.
        foreach (['password=secret-hash', 'no_such_column=1', 'status=', 'keywords=', 'keywords[]=a'] as $query) {
            $this->getJson(self::API . "user/search?$query")->assertOk()->assertJsonCount(2, 'data');
        }
    }

    public function test_a_picker_can_ask_for_more_columns_but_not_for_hidden_ones(): void
    {
        $id = $this->addRow('contacts', 'Trần Bình', ['email' => 'binh@example.test']);
        $row = $this->getJson(self::API . 'contact/search?select=id,name,email,no_such_column')->assertOk()->json('data.0');
        $this->assertSame($id, $row['id']);
        $this->assertSame('Trần Bình', $row['name']);
        $this->assertSame('binh@example.test', $row['email']);

        $user = $this->getJson(self::API . 'user/search?select=name,password')->assertOk();
        $this->assertStringNotContainsString('secret-hash', $user->getContent());
    }

    /**
     * @param array<string, mixed> $values
     */
    private function addRow(string $table, string $name, array $values = []): int
    {
        $values += match ($table) {
            'users' => [
                'uuid' => (string) Str::uuid(), 'username' => Str::random(12),
                'email' => Str::random(12) . '@example.test', 'password' => 'other-hash',
            ],
            'brands' => ['uid' => Str::random(10)],
            'real_estate_investors' => ['uuid' => (string) Str::uuid(), 'company_name' => 'Công ty'],
            default => [],
        };

        return DB::table($table)->insertGetId(['name' => $name, 'created_at' => now(), ...$values]);
    }
}
