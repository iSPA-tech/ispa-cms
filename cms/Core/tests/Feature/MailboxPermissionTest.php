<?php

declare(strict_types=1);

use App\Constants\UserType;
use App\Events\SendEmail;
use App\Models\Comment;
use App\Models\Contact;
use App\Models\User;
use Cms\Core\Models\Email;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/**
 * Who opens a message of the mailbox and answers it. Both had no check of their own: every account that may enter the admin
 * could read a message whose uuid it knew, and send a mail to any address by answering one.
 */
uses(TestCase::class, RefreshDatabase::class);

/** Sign in as a new staff account (never user 1) whose single role holds exactly the given keys. */
function mailboxStaff(string ...$keys): User
{
    $user = User::query()->create(['name' => 'Staff', 'email' => uniqid('u', true) . '@test.local', 'password' => Hash::make('password')]);
    $user->forceFill(['type' => UserType::ADMIN])->save();
    $role = Role::query()->create(['name' => uniqid('role', true), 'user_id' => $user->id]);
    foreach ($keys as $key) {
        [$group, $name] = explode('.', $key, 2);
        $role->permissions()->attach(Permission::query()->firstOrCreate(['group' => $group, 'name' => $name], ['title' => $key])->id);
    }
    $user->roles()->attach($role->id);
    Sanctum::actingAs($user);

    return $user;
}

beforeEach(function (): void {
    URL::forceScheme('https');
    Event::fake([SendEmail::class]);
    User::query()->create(['name' => 'First', 'email' => 'first@test.local', 'password' => Hash::make('password')]);
    $contact = Contact::query()->forceCreate(['name' => 'Lan', 'email' => 'lan@example.test']);
    $this->mail = Email::query()->forceCreate([
        'uuid' => (string) Str::uuid(), 'type' => 'inbox', 'from_name' => 'Lan', 'from_email' => 'lan@example.test', 'subject' => 'Hoi', 'content' => 'Noi dung rieng', 'contact_id' => $contact->id,
    ]);
    $this->answer = [
        'reply_id' => $this->mail->id, 'subject' => 'Re: Hoi', 'content' => 'Tra loi', 'name' => 'Someone', 'email' => 'someone.else@example.test', 'type' => 'sent',
    ];
});

test('an account without the mailbox permission neither reads a message nor marks it as read', function (string ...$keys): void {
    mailboxStaff(...$keys);

    $this->getJson("/api/v2/admin/email/{$this->mail->uuid}")
        ->assertJsonPath('status', 'error')->assertJsonPath('message', __('mgs.no.permission'))->assertDontSee('Noi dung rieng');
    expect($this->mail->refresh()->last_read)->toBeNull();
})->with(['no permission' => [], 'contacts only' => ['contact.viewAny', 'contact.view'], 'writes mail only' => ['email.create']]);

test('an account that sees the list, or may open a message, reads it', function (string $key): void {
    mailboxStaff($key);

    $this->getJson("/api/v2/admin/email/{$this->mail->uuid}")->assertOk()->assertJsonPath('data.content', 'Noi dung rieng');
    expect($this->mail->refresh()->last_read)->not->toBeNull();
})->with(['email.viewAny', 'email.view']);

test('only an account that may write mail and read the message answers it', function (bool $sent, string ...$keys): void {
    mailboxStaff(...$keys);

    $answer = $this->putJson("/api/v2/admin/email/{$this->mail->id}/reply", $this->answer);

    if ($sent) {
        $answer->assertOk()->assertJsonPath('status', 'success');
        Event::assertDispatchedTimes(SendEmail::class, 1);
    } else {
        $answer->assertJsonPath('status', 'error')->assertJsonPath('message', __('mgs.no.permission'));
        Event::assertNotDispatched(SendEmail::class);
    }
    expect(Email::query()->where('type', 'sent')->count())->toBe($sent ? 1 : 0);
})->with([
    'no permission' => [false],
    'reads only' => [false, 'email.viewAny', 'email.view'],
    'writes mail, does not read the mailbox' => [false, 'email.create'],
    'reads and writes' => [true, 'email.viewAny', 'email.create'],
]);

test('the counters say nothing to an account that sees neither mailbox nor contacts', function (): void {
    mailboxStaff();
    $this->getJson('/api/v2/admin/email/counter')->assertOk()->assertJsonPath('data', ['unread' => 0, 'all' => 0, 'sent' => 0, 'totalContact' => 0]);

    mailboxStaff('email.viewAny', 'contact.viewAny');
    $this->getJson('/api/v2/admin/email/counter')->assertOk()->assertJsonPath('data', ['unread' => 1, 'all' => 1, 'sent' => 0, 'totalContact' => 1]);
});

test('a comment with the address of its writer opens only for an account that may see comments', function (bool $opens, string ...$keys): void {
    $comment = Comment::query()->forceCreate(['name' => 'Lan', 'contact_id' => $this->mail->contact_id, 'content' => 'Binh luan rieng', 'status' => 'pending']);
    mailboxStaff(...$keys);
    config()->set('ispa-cms.admin_auth_key', 'admin-test-key');
    $this->withHeader('ISPA-ADMIN-AUTH-KEY', 'admin-test-key');

    $answer = $this->getJson("/api/v2/admin/comment/{$comment->id}");
    $opens
        ? $answer->assertOk()->assertJsonPath('status', 'success')->assertSee('Binh luan rieng')
        : $answer->assertJsonPath('status', 'error')->assertJsonPath('message', __('mgs.no.permission'))->assertDontSee('lan@example.test');

    $this->getJson('/api/v2/admin/comment/999999')->assertJsonPath('status', 'error');
})->with(['no permission' => [false], 'mailbox only' => [false, 'email.viewAny'], 'sees the list' => [true, 'comment.viewAny'], 'opens one' => [true, 'comment.view']]);
