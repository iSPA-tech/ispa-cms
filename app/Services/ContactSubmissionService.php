<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

namespace App\Services;

use Throwable;
use App\Models\Contact;
use App\Enums\UserStatusEnum;
use App\Events\PusherContactCreate;
use App\Events\SendConfirmToContactor;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Cms\Core\Constants\CoreTableConstant;
use Cms\Core\Interfaces\EmailInterface;
use App\Repositories\Interfaces\ContactInterface;

class ContactSubmissionService
{
    /** How long the same message from the same sender counts as one submission. */
    private const REPEAT_WINDOW_SECONDS = 600;

    public function __construct(
        protected ContactInterface $contacts,
        protected EmailInterface $emails,
        protected SpamEmailBlocklistService $spamEmailBlocks,
    )
    {
    }

    /**
     * Persist a public contact submission into contacts + inbox emails.
     *
     * Optional `$data['is_subscribe']` (bool): newsletter opt-in for a newly created contact only. Without it every
     * saved contact is marked subscribed, as before.
     *
     * The same form, sender and content within ten minutes is one submission: the second call gets the stored contact
     * and message with `duplicate => true`, and nothing is stored or sent again.
     *
     * @throws Throwable
     */
    public function submit(array $data, string $context = 'contact'): array
    {
        if ($this->spamEmailBlocks->isBlocked($data['email'] ?? null)) {
            return ['blocked' => true];
        }

        $key = $this->submissionKey($data, $context);
        $lock = Cache::lock($key . ':lock', 30);
        try {
            $lock->block(10);
        } catch (LockTimeoutException) {
            // Store it without the lock: a repeated message is better than a lost one.
        }

        try {
            return $this->repeatedSubmission($key) ?? $this->store($data, $context, $key);
        } finally {
            $lock->release();
        }
    }

    /**
     * Cache key of a submission. It is a keyed hash, so the cache holds no personal data. The page address is left out:
     * the same message sent from two pages of the site is still the same message.
     */
    private function submissionKey(array $data, string $context): string
    {
        unset($data['page_url']);
        ksort($data);

        return 'contact-submission:' . hash_hmac('sha256', serialize([$context, $data]), (string) config('app.key'));
    }

    /**
     * The contact and message stored for this submission, or null when there is none (any more).
     */
    private function repeatedSubmission(string $key): ?array
    {
        $stored = Cache::get($key);
        if (! is_array($stored)) {
            return null;
        }

        $contact = $this->contacts->model()->newQuery()->find($stored['contact_id']);
        $email = $this->emails->model()->newQuery()->find($stored['email_id']);

        return $contact && $email ? ['contact' => $contact, 'email' => $email, 'duplicate' => true] : null;
    }

    /**
     * @throws Throwable
     */
    private function store(array $data, string $context, string $key): array
    {
        DB::beginTransaction();

        try {
            $email = $data['email'] ?? null;
            $mobile = $data['phone_number'] ?? null;

            $contact = null;
            if (!empty($email) || !empty($mobile)) {
                $query = $this->contacts->model()->newQuery();

                if (!empty($email)) {
                    $query->where('email', $email);
                }

                if (!empty($mobile)) {
                    if (!empty($email)) {
                        $query->orWhere('mobile', $mobile);
                    } else {
                        $query->where('mobile', $mobile);
                    }
                }

                $contact = $query->first();
            }

            if (!$contact) {
                $contact = $this->contacts->model();
            }

            $contact->organization = $data['company'] ?? null;
            $contact->email = $email;
            $contact->mobile = $mobile;
            $contact->name = $data['name'];
            // `is_subscribe`, when given, decides only for a new contact; an existing contact keeps its choice.
            // Callers that do not pass it keep the old behaviour (always subscribed).
            if (! array_key_exists('is_subscribe', $data)) {
                $contact->is_subscribe = true;
            } elseif (! $contact->exists) {
                $contact->is_subscribe = (bool) $data['is_subscribe'];
            }
            $contact->source = $data['source'] ?? 'contact';
            $contact->type = $data['type'] ?? 'visitor';
            $contact->url = $data['page_url'] ?? request()->header('Referer');
            $contact->status = $this->resolveContactStatus();

            if (auth()->check()) {
                $contact->user_id = user('id');
            }

            $contact->save();

            $inbox = $this->emails->model();
            $inbox->raw_data = $data;
            $inbox->content = $data['message'];
            $inbox->from_name = $contact->name;
            $inbox->from_email = $contact->email;
            $inbox->reply_to = $contact->email;
            $inbox->subject = $data['subject'] ?? ('New Contact from ' . $contact->name);
            $inbox->contact_id = $contact->id;
            $inbox->type = 'inbox';
            $inbox->uuid = (string) str()->uuid();

            if (auth()->check()) {
                $inbox->user_id = user('id');
            }

            $inbox->save();

            // One workflow trigger per stored message, returning senders included (dispatched after commit); none for a newsletter sign-up.
            \App\Events\ContactMessageReceived::dispatchFor($contact, $inbox);

            DB::commit();
        } catch (Throwable $exception) {
            DB::rollBack();

            throw $exception;
        }

        Cache::put($key, ['contact_id' => $contact->id, 'email_id' => $inbox->id], self::REPEAT_WINDOW_SECONDS);

        // Mirror into the Webmail inbox (no-op when the module is absent/disabled; never throws).
        \App\Support\ContactIntakeBridge::record([
            'name' => (string) $contact->name,
            'email' => (string) $contact->email,
            'phone' => $contact->mobile,
            'subject' => $data['subject'] ?? null,
            'message' => (string) ($data['message'] ?? ''),
            'page_url' => $contact->url,
            'meta' => ['source' => $data['source'] ?? 'contact', 'context' => $context, 'legacy_email_id' => $inbox->id, 'submission_key' => $inbox->uuid],
        ], $contact);

        event(new PusherContactCreate());

        if (
            !empty($contact->email) &&
            is_string($contact->email) &&
            filter_var($contact->email, FILTER_VALIDATE_EMAIL)
        ) {
            event(new SendConfirmToContactor($contact->email, Contact::class, $contact->id, $context));
        }

        return [
            'contact' => $contact,
            'email' => $inbox,
        ];
    }

    protected function resolveContactStatus(): ?string
    {
        if (!Schema::hasTable(CoreTableConstant::ENUMERATES)) {
            return null;
        }

        $exists = DB::table(CoreTableConstant::ENUMERATES)
            ->where('enum_key', UserStatusEnum::USER_ACTIVE->value)
            ->exists();

        return $exists ? UserStatusEnum::USER_ACTIVE->value : null;
    }
}
