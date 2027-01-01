<?php

declare(strict_types=1);

namespace App\Support;

use App\Constants\Tables;
use App\Constants\UserType;
use App\Enums\UserStatusEnum;
use App\Models\Contact;
use Cms\Core\Models\AuditLog;
use Cms\Core\Models\Field;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who sent a public form.
 *
 * @package App\Support
 */
final class ContactSender
{
    /** Names that the form builder of the admin gives to a field; they say nothing about what the visitor typed. */
    private const BUILDER_NAME = '/^field_/';

    /** What an employee sets on a contact and a public form does not overwrite. The message keeps what the visitor typed. */
    private const SET_BY_EMPLOYEES = ['name', 'mobile', 'type'];

    /**
     * The saved contact of this sender, or null for a new one: the same email, or without an email the same phone number
     * under the same name. A phone number alone is not a person (a family or an office shares one), and an answer that
     * was left empty never finds anybody.
     *
     * @param Builder<Contact> $contacts
     */
    public static function find(Builder $contacts, mixed $email, mixed $mobile, mixed $name): ?Contact
    {
        [$email, $mobile, $name] = [self::text($email), self::text($mobile), self::text($name)];
        if ($email !== null) {
            // MySQL and MariaDB do not look at the case of letters; the others do.
            return in_array($contacts->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)
                ? $contacts->where('email', $email)->first()
                : $contacts->whereRaw('LOWER(email) = ?', [mb_strtolower($email)])->first();
        }

        return $mobile !== null && $name !== null ? $contacts->where('mobile', $mobile)->where('name', $name)->first() : null;
    }

    /** A submitted answer as text, null when it is empty or not a single value. */
    public static function text(mixed $answer): ?string
    {
        $text = is_scalar($answer) ? trim((string) $answer) : '';

        return $text === '' ? null : $text;
    }

    /**
     * Adds `email`, `mobile`, `name` and `message` to the answers of a form that was made in the admin, by the type of its
     * fields: the first email, phone and text field, and the first text area. The other answers follow the message, each
     * with the label of its field, so that nothing a visitor typed is missing in the inbox. A name that the form itself
     * uses wins. The first text field may hold something else than a name (a subject), so its answer is a line of the
     * message too, and {@see nameFor()} never puts it over a name that is saved.
     *
     * @param Collection<string, mixed> $answers
     *
     * @return Collection<string, mixed>
     */
    public static function answers(Collection $answers, Field $form): Collection
    {
        $lines = [];
        foreach ($form->items as $item) {
            $given = $answers->get((string) $item->field_name);
            $text = is_array($given) ? self::text(implode(', ', array_filter($given, is_scalar(...)))) : self::text($given);
            if ($text === null || preg_match(self::BUILDER_NAME, (string) $item->field_name) !== 1) {
                continue;
            }
            $name = ['email' => 'email', 'tel' => 'mobile', 'text' => 'name', 'textarea' => 'message'][(string) $item->type] ?? null;
            $isTaken = $name === null || $answers->has($name);
            $isTaken || $answers->put($name, $text);
            if ($isTaken || $name === 'name') {
                $lines[] = $item->name . ': ' . $text;
            }
        }
        if ($lines !== []) {
            $answers->put('message', implode("\n", array_filter([self::text($answers->get('message')), ...$lines])));
        }

        return $answers;
    }

    /** The name to save: what the visitor gave as a name, else the saved one, else the guess of {@see answers()}. */
    public static function nameFor(?Contact $saved, ?string $given, ?string $guessed): ?string
    {
        return $given ?? $saved?->name ?? $guessed;
    }

    /**
     * Puts back the values of a saved contact that an employee was the last to set, in the admin or with an import. The audit
     * log says who that was; without an entry (older data, a deleted account) the newest message wins. An empty value is
     * filled in. A contact that is blocked stays blocked and without newsletter: only an employee marks one as spam. Call it
     * after the answers of a public form were put on the contact and before it is saved.
     */
    public static function keepWhatEmployeesSet(Contact $contact): void
    {
        // PostgreSQL pads the column of the status with blanks.
        if ($contact->exists && trim((string) $contact->getOriginal('status')) === UserStatusEnum::USER_BANNED->value) {
            $contact->setAttribute('status', $contact->getOriginal('status'));
            $contact->setAttribute('is_subscribe', $contact->getOriginal('is_subscribe'));
        }
        foreach (self::SET_BY_EMPLOYEES as $field) {
            if ($contact->exists && $contact->isDirty($field) && self::text($contact->getOriginal($field)) !== null && self::wasSetByEmployee($contact, $field)) {
                $contact->setAttribute($field, $contact->getOriginal($field));
            }
        }
    }

    private static function wasSetByEmployee(Contact $contact, string $field): bool
    {
        // An entry holds the changed fields only, a new contact all of them. A quote inside a value is escaped, so this finds names of fields.
        $account = AuditLog::query()->where('target_type', $contact::class)->where('target_id', $contact->getKey())
            ->whereIn('action', ['action.create', 'action.update'])->where('changed', 'like', "%\"{$field}\":%")
            ->orderByDesc('id')->limit(1)->value('user_id');

        return $account !== null && DB::table(Tables::USERS)->where('id', $account)->whereIn('type', [UserType::WEBMASTER, UserType::ADMIN])->exists();
    }
}
