<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Constants\UserType;
use App\Http\Middleware\ApiLocalization;
use App\Http\Middleware\HttpsProtocol;
use App\Http\Middleware\Localization;
use App\Models\User;
use App\Services\Dashboard\AttentionRegistry;
use App\Services\Dashboard\ContactUnreadInbox;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Dashboard "unread contact messages": which legacy inbox rows count in each site state, the attention entries and the card endpoint.
 */
final class DashboardContactUnreadTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('emails', static function (Blueprint $t): void {
            $t->id();
            $t->uuid('uuid')->nullable();
            $t->string('subject')->nullable();
            $t->string('from_name')->nullable();
            $t->string('from_email')->nullable();
            $t->text('content')->nullable();
            $t->string('type')->nullable();
            $t->timestamp('last_read')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $this->withoutMiddleware([HttpsProtocol::class, Localization::class, ApiLocalization::class, ThrottleRequests::class]);
        config()->set('ispa-cms.admin_auth_key', 'admin-test-key');
    }

    /** Bind the inbox in a fixed site state. */
    private function state(bool $handedOver): void
    {
        app()->instance(ContactUnreadInbox::class, new class ($handedOver) extends ContactUnreadInbox {
            public function __construct(private readonly bool $fixed)
            {
            }

            public function handedOver(): bool
            {
                return $this->fixed;
            }
        });
    }

    /** @param array<string, mixed> $row */
    private function email(array $row): int
    {
        return (int) DB::table('emails')->insertGetId($row + [
            'uuid' => (string) str()->uuid(),
            'type' => 'inbox',
            'from_name' => 'An',
            'from_email' => 'an@example.test',
            'subject' => 'Hello',
            'content' => '<p>Hi</p>',
            'created_at' => now(),
        ]);
    }

    public function test_legacy_screens_count_every_unread_inbox_message(): void
    {
        $this->state(false);
        $this->email(['subject' => 'Old', 'created_at' => now()->subDay()]);
        $this->email(['subject' => 'New', 'content' => "<p>Line one</p>\n<p>line   two</p>"]);
        $this->email(['last_read' => now()]);
        $this->email(['type' => 'sent']);
        $this->email(['deleted_at' => now()]);

        $inbox = app(ContactUnreadInbox::class);

        $this->assertSame(2, $inbox->count());
        $latest = $inbox->latest();
        $this->assertSame(['New', 'Old'], array_column($latest, 'subject'));
        $this->assertSame('Line one line two', $latest[0]['excerpt']);
        $this->assertSame('email-view', $inbox->taskItems()[0]['route']);
    }

    public function test_after_the_webmail_switch_only_messages_without_a_webmail_copy_count(): void
    {
        Schema::create('wm_messages', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('legacy_email_id')->nullable();
            $t->softDeletes();
        });
        $copied = $this->email(['subject' => 'Copied']);
        $this->email(['subject' => 'Forgotten']);
        DB::table('wm_messages')->insert(['legacy_email_id' => $copied]);

        $this->state(true);
        $this->assertSame(['Forgotten'], array_column(app(ContactUnreadInbox::class)->latest(), 'subject'));

        // Without the hand-over the legacy screens still show the copied one, so it counts.
        $this->state(false);
        $this->assertSame(2, app(ContactUnreadInbox::class)->count());
    }

    public function test_one_attention_entry_per_site_state(): void
    {
        Gate::before(static fn () => true);
        $this->email([]);
        $registry = new AttentionRegistry();
        ContactUnreadInbox::register($registry);
        $user = (new User())->forceFill(['id' => 7, 'type' => UserType::ADMIN]);

        $this->state(false);
        $entries = $registry->forUser($user, true);
        $this->assertSame(['contacts_unread'], array_column($entries, 'key'));
        $this->assertSame('email-unread', $entries[0]['route']);

        $this->state(true);
        $entries = $registry->forUser($user, true);
        $this->assertSame(['contacts_unread_not_in_webmail'], array_column($entries, 'key'));
        $this->assertSame('dashboard', $entries[0]['route']);
        $this->assertArrayNotHasKey('route', $entries[0]['items'][0]);
    }

    public function test_card_endpoint_needs_the_email_read_right(): void
    {
        $this->state(false);
        $this->email(['subject' => 'Ping']);
        Sanctum::actingAs((new User())->forceFill(['id' => 7, 'type' => UserType::ADMIN]));
        $get = fn () => $this->withHeader('ISPA-ADMIN-AUTH-KEY', 'admin-test-key')->getJson('/api/v2/admin/dashboard/contacts-unread');

        Gate::before(static fn () => false);
        $get()->assertForbidden();
    }

    public function test_card_endpoint_lists_the_newest_unread_messages(): void
    {
        Gate::before(static fn () => true);
        $this->state(false);
        $this->email(['subject' => 'Ping']);
        Sanctum::actingAs((new User())->forceFill(['id' => 7, 'type' => UserType::ADMIN]));

        $this->withHeader('ISPA-ADMIN-AUTH-KEY', 'admin-test-key')
            ->getJson('/api/v2/admin/dashboard/contacts-unread')
            ->assertOk()
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.handed_over', false)
            ->assertJsonPath('data.can_import', false)
            ->assertJsonPath('data.items.0.subject', 'Ping');
    }
}
