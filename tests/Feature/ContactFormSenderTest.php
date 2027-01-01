<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\ContactMessageReceived;
use App\Events\PusherContactCreate;
use App\Events\SendConfirmToContactor;
use App\Http\Controllers\Website\AjaxController;
use App\Models\Contact;
use App\Repositories\Interfaces\CommentInterface;
use App\Repositories\Interfaces\ContactInterface;
use App\Repositories\Interfaces\ProvinceInterface;
use App\Services\ContactSubmissionService;
use App\Services\SpamEmailBlocklistService;
use Cms\Core\Events\AuditLogEvent;
use Cms\Core\Interfaces\EmailInterface;
use Cms\Core\Interfaces\FieldInterface;
use Cms\Core\Interfaces\UploadInterface;
use Cms\Core\Models\Email;
use Cms\Core\Models\Field;
use Cms\Core\Models\FieldItem;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Who the sender of a public form (`ajax/contact-request`) is: never somebody else, and never nobody when the form asked. */
class ContactFormSenderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Event::fake([AuditLogEvent::class, PusherContactCreate::class, SendConfirmToContactor::class, ContactMessageReceived::class]);
        Schema::create('contacts', function (Blueprint $t) {
            $t->id();
            foreach (['name', 'email', 'mobile', 'organization', 'url', 'source', 'type', 'birthday', 'gender', 'status'] as $column) {
                $t->string($column)->nullable();
            }
            $t->unsignedBigInteger('user_id')->nullable();
            $t->boolean('is_subscribe')->default(false);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('emails', function (Blueprint $t) {
            $t->id();
            foreach (['uuid', 'subject', 'name', 'email', 'from_name', 'from_email', 'reply_to', 'type'] as $column) {
                $t->string($column)->nullable();
            }
            $t->longText('content')->nullable();
            $t->json('raw_data')->nullable();
            $t->unsignedBigInteger('contact_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
    }

    public function test_a_visitor_without_a_phone_number_does_not_become_another_contact_without_one(): void
    {
        $this->send(['fullname' => 'Lan', 'email' => 'lan@example.test', 'message' => 'First']);
        $this->send(['fullname' => 'Minh', 'email' => 'minh@example.test', 'message' => 'Second']);

        $this->assertSame([['Lan', 'lan@example.test'], ['Minh', 'minh@example.test']], $this->contacts());
        $this->assertSame([1, 2], Email::query()->orderBy('id')->pluck('contact_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_two_people_with_the_same_phone_number_stay_two_contacts(): void
    {
        $this->send(['fullname' => 'Lan', 'email' => 'lan@example.test', 'mobile' => '0901', 'message' => 'First']);
        $this->send(['fullname' => 'Minh', 'email' => 'minh@example.test', 'mobile' => '0901', 'message' => 'Second']);
        $this->send(['fullname' => 'Hoa', 'mobile' => '0901', 'message' => 'Third']);

        $this->assertSame([['Lan', 'lan@example.test'], ['Minh', 'minh@example.test'], ['Hoa', null]], $this->contacts());
    }

    public function test_the_service_of_the_project_forms_keeps_them_apart_too(): void
    {
        foreach ([['Lan', 'lan@example.test'], ['Minh', 'minh@example.test'], ['Hoa', null]] as [$name, $email]) {
            $this->submit(['name' => $name, 'email' => $email, 'phone_number' => '0901', 'message' => 'Hello']);
        }

        $this->assertSame([['Lan', 'lan@example.test'], ['Minh', 'minh@example.test'], ['Hoa', null]], $this->contacts());
        $this->assertSame([1, 2, 3], Email::query()->orderBy('id')->pluck('contact_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_a_returning_sender_is_the_same_contact_and_an_empty_answer_erases_nothing(): void
    {
        $this->send(['fullname' => 'Lan', 'email' => 'lan@example.test', 'mobile' => '0901', 'message' => 'First']);
        $this->send(['fullname' => 'Lan', 'email' => 'lan@example.test', 'mobile' => '', 'message' => 'Second']);
        $this->submit(['name' => 'Lan', 'email' => 'lan@example.test', 'message' => 'Third']);
        $this->send(['fullname' => 'Lan', 'mobile' => '0901', 'message' => 'Fourth']);

        $contact = Contact::query()->sole();
        $this->assertSame(['Lan', 'lan@example.test', '0901'], [$contact->name, $contact->email, $contact->mobile]);
        $this->assertSame([1, 1, 1, 1], Email::query()->pluck('contact_id')->map(fn ($id) => (int) $id)->all());
        $this->assertNull(Email::query()->latest('id')->value('from_email'), 'the last message named no email address');
    }

    public function test_a_form_made_in_the_admin_says_who_wrote_and_what(): void
    {
        $form = $this->builtForm(['Họ và tên' => 'text', 'Email' => 'email', 'Điện thoại' => 'tel', 'Trường' => 'text', 'Lời nhắn' => 'textarea', 'Môn' => 'checkbox']);
        $answer = $this->send(['field_a0' => 'Lan', 'field_a1' => 'lan@example.test', 'field_a2' => '0901', 'field_a3' => 'THPT 1', 'field_a4' => 'Xin tư vấn', 'field_a5' => ['Toán', 'Văn']], $form);

        $this->assertSame('success', $answer['status']);
        $contact = Contact::query()->sole();
        $this->assertSame(['Lan', 'lan@example.test', '0901'], [$contact->name, $contact->email, $contact->mobile]);
        $message = Email::query()->sole();
        $this->assertSame("Xin tư vấn\nHọ và tên: Lan\nTrường: THPT 1\nMôn: Toán, Văn", $message->content);
        $this->assertSame(['Lan', 'lan@example.test'], [$message->from_name, $message->from_email]);
        Event::assertDispatched(SendConfirmToContactor::class, 1);
    }

    /** The first text field of a form made in the admin may ask for a subject: that must not become the name of a saved person. */
    public function test_a_form_made_in_the_admin_never_renames_a_saved_contact(): void
    {
        $this->send(['fullname' => 'Lan', 'email' => 'lan@example.test', 'message' => 'First']);
        $this->send(['field_a0' => 'Báo giá 20 máy', 'field_a1' => 'lan@example.test', 'field_a2' => 'Xin giá'], $this->builtForm(['Tiêu đề' => 'text', 'Email' => 'email', 'Lời nhắn' => 'textarea']));

        $this->assertSame('Lan', Contact::query()->sole()->name);
        $this->assertSame("Xin giá\nTiêu đề: Báo giá 20 máy", Email::query()->latest('id')->value('content'));
    }

    public function test_an_address_typed_in_other_letter_case_is_the_same_person(): void
    {
        $this->send(['fullname' => 'Lan', 'email' => 'Lan@example.test', 'message' => 'First']);
        $this->send(['fullname' => 'Lan', 'email' => 'lan@Example.test', 'message' => 'Second']);

        $this->assertSame(1, Contact::query()->count());
    }

    public function test_a_form_sent_empty_is_not_thanked_for(): void
    {
        $answer = $this->send(['field_a0' => ' ', 'captcha-response' => 'token'], $this->builtForm(['Họ và tên' => 'text']));

        $this->assertSame('error', $answer['status']);
        $this->assertSame([0, 0], [Contact::query()->count(), Email::query()->count()]);
    }

    /** @return list<array{?string, ?string}> */
    private function contacts(): array
    {
        return Contact::query()->orderBy('id')->get()->map(fn ($c) => [$c->name, $c->email])->all();
    }

    /** @param array<string, string> $fields Label to type, named as the form builder of the admin names them. */
    private function builtForm(array $fields): Field
    {
        $form = new Field(['form_id' => 'dang-ky']);
        $items = [];
        foreach ($fields as $label => $type) {
            $items[] = new FieldItem(['name' => $label, 'type' => $type, 'field_name' => 'field_a' . count($items)]);
        }

        return $form->setRelation('items', collect($items));
    }

    /** @param array<string, ?string> $data */
    private function submit(array $data): void
    {
        [$contacts, $emails, $blocklist] = $this->stores();
        (new ContactSubmissionService($contacts, $emails, $blocklist))->submit($data);
    }

    /** @return array{ContactInterface, EmailInterface, SpamEmailBlocklistService} */
    private function stores(): array
    {
        $contacts = $this->createMock(ContactInterface::class);
        $contacts->method('model')->willReturnCallback(fn () => new Contact());
        $contacts->method('reset')->willReturnSelf();
        $emails = $this->createMock(EmailInterface::class);
        $emails->method('model')->willReturnCallback(fn () => new Email());
        $blocklist = $this->createMock(SpamEmailBlocklistService::class);
        $blocklist->method('isBlocked')->willReturn(false);

        return [$contacts, $emails, $blocklist];
    }

    /** @param array<string, mixed> $answers */
    private function send(array $answers, ?Field $form = null): array
    {
        if ($form === null) {
            $form = new Field(['form_id' => 'contact']);
            $form->setRelation('items', collect());
        }
        Cache::flush();
        $fields = $this->createMock(FieldInterface::class);
        $fields->method('findBy')->willReturn($form);
        [$contacts, $emails, $blocklist] = $this->stores();
        $this->app->instance('request', Request::create('/ajax/contact-request', 'POST', ['id' => $form->form_id, ...$answers]));

        return (new AjaxController($fields, $contacts, $emails, $this->createMock(ProvinceInterface::class), $this->createMock(CommentInterface::class), $this->createMock(UploadInterface::class), $blocklist))
            ->storeContact()->toApiResponse()->getData(true);
    }
}
