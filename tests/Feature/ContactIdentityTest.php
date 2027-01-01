<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\UserType;
use App\Enums\StatusEnum;
use App\Enums\UserStatusEnum;
use App\Events\ContactMessageReceived;
use App\Events\PusherContactCreate;
use App\Events\SendConfirmToContactor;
use App\Http\Controllers\Website\AjaxController;
use App\Models\Comment;
use App\Models\Contact;
use App\Models\User;
use App\Repositories\Interfaces\CommentInterface;
use App\Repositories\Interfaces\ContactInterface;
use App\Services\ContactSubmissionService;
use Cms\Content\Models\Post;
use Cms\Core\Http\Requests\Ajax\CommentVoteRequest;
use Cms\Core\Interfaces\EmailInterface;
use Cms\Core\Interfaces\FieldInterface;
use Cms\Core\Models\Email;
use Cms\Core\Models\Field;
use Cms\Core\Models\Permission;
use Cms\Core\Models\Role;
use Cms\Core\Services\Workflow\Mail\TriggerSubjectResolver;
use Cms\Core\Workflows\Runtime\WorkflowContext;
use Cms\Core\Models\Workflows\WorkflowProject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A contact is a person, a message is what somebody wrote. What an employee has set on the person stays, and every message keeps the
 * sender it came with. The tables, the audit log and the observers are the real ones.
 */
final class ContactIdentityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('PRAGMA defer_foreign_keys = ON');
        }
        // MySQL holds a contact, an account and a comment to a known status.
        foreach ([UserStatusEnum::USER_ACTIVE->value => 'user_status', UserStatusEnum::USER_BANNED->value => 'user_status', StatusEnum::PENDING->value => 'status'] as $key => $type) {
            DB::table('enumerates')->insertOrIgnore(['name' => $key, 'enum_key' => $key, 'type' => $type, 'status' => true]);
        }
        Cache::flush();
        Event::fake([PusherContactCreate::class, SendConfirmToContactor::class, ContactMessageReceived::class]);
    }

    /** @return array<string, array{string}> */
    public static function ways(): array
    {
        return ['form of a page' => ['send'], 'form of a project or the public API' => ['submit']];
    }

    #[DataProvider('ways')]
    public function test_a_public_message_does_not_overwrite_what_an_employee_set(string $way): void
    {
        $this->{$way}('Lan', 'lan@example.test', '0901', 'First');
        $this->employeeSaves(Contact::query()->sole(), ['name' => 'Nguyễn Thị Lan', 'mobile' => '0902', 'type' => 'customer']);
        $this->{$way}('Somebody', 'lan@example.test', '0999', 'Second');

        $contact = Contact::query()->sole();
        $this->assertSame(['Nguyễn Thị Lan', '0902', 'customer'], [$contact->name, $contact->mobile, $contact->type]);
        [$first, $second] = Email::query()->orderBy('id')->get()->all();
        $this->assertSame(['Lan', 'Somebody'], [$first->from_name, $second->from_name]);
        $this->assertSame('0999', $second->raw_data['mobile'] ?? $second->raw_data['phone_number']);
        $this->assertSame('New Contact from Somebody', $second->subject);
        Event::assertDispatched(ContactMessageReceived::class, static fn ($event): bool => $event->message_uuid === $second->uuid && $event->display_name === 'Somebody');
    }

    /** Only the values that an employee has set: the rest follows the newest message, as before. */
    #[DataProvider('ways')]
    public function test_what_no_employee_set_follows_the_newest_message(string $way): void
    {
        $this->{$way}('Lan', 'lan@example.test', '0901', 'First');
        $this->employeeSaves(Contact::query()->sole(), ['name' => 'Nguyễn Thị Lan']);
        $this->{$way}('Lan', 'lan@example.test', '0902', 'Second');
        $this->{$way}('Minh', 'minh@example.test', null, 'Third');
        $this->{$way}('Minh Trần', 'minh@example.test', '0903', 'Fourth');

        $this->assertSame([['Nguyễn Thị Lan', '0902'], ['Minh Trần', '0903']], Contact::query()->orderBy('id')->get()->map(static fn ($c): array => [$c->name, $c->mobile])->all());
    }

    #[DataProvider('ways')]
    public function test_a_contact_that_an_employee_made_keeps_its_name(string $way): void
    {
        $this->actingAs($this->account(UserType::ADMIN));
        Contact::query()->create(['name' => 'Cô Lan', 'email' => 'lan@example.test']);
        $this->app['auth']->forgetGuards();
        $this->{$way}('Lan', 'lan@example.test', '0901', 'First');

        $this->assertSame(['Cô Lan', '0901'], [Contact::query()->sole()->name, Contact::query()->sole()->mobile], 'a number that was missing is filled in');
    }

    /** "Mark as spam" blocks the address and the contact; the person writes again without an email. */
    #[DataProvider('ways')]
    public function test_a_blocked_contact_stays_blocked_when_it_writes_again(string $way): void
    {
        $this->{$way}('Lan', '', '0901', 'First');
        Contact::query()->sole()->forceFill(['status' => UserStatusEnum::USER_BANNED->value, 'is_subscribe' => false])->save();
        $this->{$way}('Lan', '', '0901', 'Second');

        $contact = Contact::query()->sole();
        $this->assertSame([UserStatusEnum::USER_BANNED->value, false, 2], [trim($contact->status), (bool) $contact->is_subscribe, Email::query()->count()]);
    }

    /** The last one who set the value counts: here a visitor did, before this rule existed. */
    public function test_a_value_that_a_visitor_set_after_the_employee_is_not_protected(): void
    {
        $this->submit('Lan', 'lan@example.test', null, 'First');
        $contact = Contact::query()->sole();
        $this->employeeSaves($contact, ['name' => 'Cô Lan']);
        Contact::query()->sole()->update(['name' => 'Written over']);
        $this->submit('Lan', 'lan@example.test', null, 'Second');

        $this->assertSame('Lan', Contact::query()->sole()->name);
    }

    /** Whoever owns a contact may read, change and delete it ({@see \App\Policies\ContactPolicy}): typing an address must not make an owner. */
    #[DataProvider('ways')]
    public function test_a_signed_in_visitor_does_not_become_the_owner_of_a_saved_contact(string $way): void
    {
        $this->{$way}('Lan', 'lan@example.test', '0901', 'First');
        $member = $this->account(UserType::USER);
        $this->actingAs($member);
        $this->{$way}('Lan', 'lan@example.test', '0901', 'Second');
        $this->{$way}('Me', 'me@example.test', null, 'Third');

        [$lan, $me] = Contact::query()->orderBy('id')->get()->all();
        $this->assertFalse($member->can('update', $lan));
        $this->assertFalse($member->can('delete', $lan));
        $this->assertSame([null, $member->id], [$lan->user_id, $me->user_id], 'the account that made a contact is noted, as before');
        $this->assertSame([null, $member->id, $member->id], Email::query()->orderBy('id')->pluck('user_id')->all(), 'each message says who was signed in');
    }

    #[DataProvider('ways')]
    public function test_a_new_message_changes_no_old_one_and_a_reply_goes_to_the_address_of_its_message(string $way): void
    {
        $this->{$way}('First Child', 'parent@example.test', '0901', 'First');
        $before = Email::query()->sole()->getAttributes();
        $this->{$way}('Second Child', 'parent@example.test', '0902', 'Second');
        $this->employeeSaves(Contact::query()->sole(), ['name' => 'Parent', 'email' => 'new@example.test']);

        $first = Email::query()->orderBy('id')->first();
        $this->assertSame($before, $first->getAttributes());
        $this->assertSame(['email' => 'parent@example.test', 'name' => 'First Child', 'kind' => 'contact_message'], $this->mailOfAWorkflow($first));
        $this->assertSame('Second Child', $this->mailOfAWorkflow(Email::query()->latest('id')->first())['name']);
    }

    public function test_a_comment_keeps_the_name_that_was_typed_and_the_contact_the_one_of_the_employee(): void
    {
        $this->submit('Lan', 'lan@example.test', '0901', 'First');
        $this->employeeSaves(Contact::query()->sole(), ['name' => 'Nguyễn Thị Lan']);
        $request = CommentVoteRequest::create('/ajax/comment', 'POST', ['id' => 'comment', 'type' => 'post', 'targetId' => 1, 'fullname' => 'Lan N.', 'email' => 'lan@example.test', 'content' => 'Good']);
        $this->app->instance('request', $request);
        $answer = $this->controller('comment')->storeComment($request, app(\App\Services\Comments\RatingService::class))->toApiResponse()->getData(true);

        $this->assertSame('success', $answer['status']);
        $this->assertSame('Nguyễn Thị Lan', Contact::query()->sole()->name);
        $this->assertSame('Lan N.', Comment::query()->sole()->name);
    }

    /** @return array<string, string> */
    private function mailOfAWorkflow(Email $message): array
    {
        $project = new WorkflowProject();
        $project->id = 1;

        return app(TriggerSubjectResolver::class)->resolve(new WorkflowContext($project, ['event' => 'workflow.project.run', 'meta' => [
            'source' => 'event', 'event' => ['name' => ContactMessageReceived::class, 'payload' => ['message_uuid' => $message->uuid]],
        ]], []));
    }

    /** Through the admin API, as the contact page does. */
    private function employeeSaves(Contact $contact, array $values): void
    {
        $employee = $this->account(UserType::ADMIN);
        $role = Role::query()->create(['name' => 'Contacts ' . $employee->id, 'custom' => ['level' => 50]]);
        $role->permissions()->attach(Permission::query()->firstOrCreate(['group' => 'contact', 'name' => 'update'], ['title' => 'contact.update']));
        $employee->roles()->attach($role);
        Sanctum::actingAs($employee->fresh(), ['*']);
        config(['ispa-cms.admin_auth_key' => 'test-key']);
        $this->putJson("/api/v2/admin/contact/{$contact->id}", $values + ['organization' => 'x'] + $contact->only(['name', 'email']) + ['mobile' => $contact->mobile ?? '0900'], ['ISPA-ADMIN-AUTH-KEY' => 'test-key'])
            ->assertOk()->assertJsonPath('status', 'success');
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
    }

    private function account(int $type): User
    {
        $name = 'user' . (User::query()->count() + 1);

        return User::query()->forceCreate(['uuid' => fake()->uuid(), 'name' => $name, 'username' => $name, 'email' => $name . '@example.test', 'password' => 'x', 'type' => $type, 'level' => 0, 'status' => 'user_active']);
    }

    private function submit(string $name, string $email, ?string $mobile, string $message): void
    {
        $this->freshStores();
        app(ContactSubmissionService::class)->submit(['name' => $name, 'email' => $email, 'phone_number' => $mobile, 'message' => $message]);
    }

    private function send(string $name, string $email, ?string $mobile, string $message): void
    {
        $this->app->instance('request', Request::create('/ajax/contact-request', 'POST', ['id' => 'contact', 'fullname' => $name, 'email' => $email, 'mobile' => $mobile, 'message' => $message]));
        $this->assertSame('success', $this->controller('contact')->storeContact()->toApiResponse()->getData(true)['status']);
    }

    private function controller(string $form): AjaxController
    {
        $this->freshStores();
        $fields = $this->createMock(FieldInterface::class);
        $fields->method('findBy')->willReturn((new Field(['form_id' => $form]))->setRelation('items', collect()));

        return $this->app->make(AjaxController::class, ['field' => $fields]);
    }

    /** The repositories share one model instance per process; a web request has its own. */
    private function freshStores(): void
    {
        foreach ([ContactInterface::class, EmailInterface::class, CommentInterface::class] as $repository) {
            $this->app->forgetInstance($repository);
        }
    }
}
