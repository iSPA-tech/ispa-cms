<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\ContactMessageReceived;
use App\Events\PusherContactCreate;
use App\Events\SendConfirmToContactor;
use App\Repositories\Interfaces\ContactInterface;
use App\Services\ContactSubmissionService;
use Cms\Core\Interfaces\EmailInterface;
use Cms\Core\Models\Email;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * A contact form sent twice (double click, browser retry) is one message; a different message always goes through.
 */
final class ContactRepeatedSubmissionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([PusherContactCreate::class, SendConfirmToContactor::class, ContactMessageReceived::class]);
    }

    public function test_the_same_message_sent_twice_is_stored_and_answered_once(): void
    {
        $first = $this->submit();
        $second = $this->submit(['page_url' => 'https://example.test/another-page']);

        $this->assertSame(1, Email::query()->count());
        $this->assertSame([$first['contact']->id, $first['email']->id], [$second['contact']->id, $second['email']->id]);
        $this->assertTrue($second['duplicate']);
        Event::assertDispatchedTimes(SendConfirmToContactor::class, 1);
        Event::assertDispatchedTimes(PusherContactCreate::class, 1);
        Event::assertDispatchedTimes(ContactMessageReceived::class, 1);
    }

    public function test_another_message_sender_or_form_goes_through(): void
    {
        $this->submit();
        $this->submit(['message' => 'One more question']);
        $this->submit(['email' => 'binh@example.test']);
        $this->submit(['source' => 'feedback']);

        $this->assertSame(4, Email::query()->count());
        Event::assertDispatchedTimes(SendConfirmToContactor::class, 4);
    }

    public function test_the_same_message_goes_through_again_after_ten_minutes(): void
    {
        $this->submit();
        $this->travel(11)->minutes();
        $this->submit();

        Event::assertDispatchedTimes(SendConfirmToContactor::class, 2);
    }

    /** A message that is no longer stored cannot stand in for the new one. */
    public function test_the_same_message_goes_through_when_the_first_one_is_gone(): void
    {
        $this->submit()['email']->forceDelete();
        $this->submit();

        Event::assertDispatchedTimes(SendConfirmToContactor::class, 2);
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function submit(array $extra = []): array
    {
        // The contact and email repositories share one model instance per process; a web request has its own.
        foreach ([ContactInterface::class, EmailInterface::class] as $repository) {
            app()->forgetInstance($repository);
        }

        return app(ContactSubmissionService::class)->submit($extra + [
            'name' => 'Lan Nguyen',
            'email' => 'lan@example.test',
            'message' => 'Hello',
            'source' => 'contact',
        ]);
    }
}
