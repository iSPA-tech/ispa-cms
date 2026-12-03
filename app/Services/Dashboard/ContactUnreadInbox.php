<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Constants\UserType;
use App\Models\User;
use App\Support\ContactIntakeBridge;
use Cms\Core\Models\Email;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Unread contact-form messages kept in the legacy `emails` inbox, shown on the dashboard so none is forgotten.
 *
 * Two site states:
 *  - Webmail does not receive contact-form mail: operators read these messages on the legacy Contact -> Email screens, so every unread
 *    inbox row counts.
 *  - Webmail receives contact-form mail (the legacy screens redirect to Webmail): only rows that have no Webmail copy count. Those are the
 *    messages that no screen shows any more (received before the switch, or the copy failed); the operator moves them into Webmail with
 *    `webmail:import-legacy-emails`, which keeps them unread there.
 */
class ContactUnreadInbox
{
    /** Attention key while the legacy screens are in use. */
    public const KEY_UNREAD = 'contacts_unread';

    /** Attention key while Webmail receives contact-form mail and some legacy messages have no Webmail copy. */
    public const KEY_NOT_IN_WEBMAIL = 'contacts_unread_not_in_webmail';

    /** Webmail messages table (Cms\Webmail\Constants\WebmailTable::MESSAGES), read by name so Core works without the module. */
    private const WEBMAIL_MESSAGES = 'wm_messages';

    /** Artisan command that copies the legacy inbox into Webmail (idempotent, keeps the unread state). */
    private const IMPORT_COMMAND = 'webmail:import-legacy-emails';

    /** Rows listed on the dashboard card and in the task inbox. */
    public const LIST_LIMIT = 5;

    private ?bool $handedOver = null;

    /**
     * Register both attention entries; each counts only in its own site state, so at most one shows.
     *
     * @param AttentionRegistry $registry Shared registry.
     * @return void
     */
    public static function register(AttentionRegistry $registry): void
    {
        $canRead = static fn (Authenticatable $user): bool => $user instanceof User && $user->can('viewAny', Email::class);
        $inbox = static fn (): self => app(self::class);

        $registry->register(
            self::KEY_UNREAD,
            $canRead,
            static fn (): int => $inbox()->handedOver() ? 0 : $inbox()->count(),
            static fn (): array => $inbox()->taskItems(),
            ['route' => 'email-unread']
        );
        $registry->register(
            self::KEY_NOT_IN_WEBMAIL,
            $canRead,
            static fn (): int => $inbox()->handedOver() ? $inbox()->count() : 0,
            static fn (): array => $inbox()->taskItems(false),
            // The dashboard card holds the list and the "move into Webmail" button.
            ['route' => 'dashboard']
        );
    }

    /**
     * True when Webmail receives contact-form mail on this site (the legacy email screens redirect to Webmail). Read once per request.
     *
     * @return bool
     */
    public function handedOver(): bool
    {
        return $this->handedOver ??= ContactIntakeBridge::readableInWebmail();
    }

    /**
     * Unread legacy inbox messages that need the operator in the current site state.
     *
     * @return Builder<Email>
     */
    public function query(): Builder
    {
        $query = Email::query()->where('type', 'inbox')->whereNull('last_read');

        if ($this->handedOver() && Schema::hasTable(self::WEBMAIL_MESSAGES)) {
            $table = (new Email())->getTable();
            $query->whereNotExists(static fn ($sub) => $sub->selectRaw('1')
                ->from(self::WEBMAIL_MESSAGES)
                ->whereColumn(self::WEBMAIL_MESSAGES.'.legacy_email_id', $table.'.id'));
        }

        return $query;
    }

    /**
     * @return int
     */
    public function count(): int
    {
        return $this->query()->count();
    }

    /**
     * Newest messages first, for the dashboard card.
     *
     * @return array<int, array{uuid: string, name: string, email: string, subject: string, excerpt: string, at: ?string}>
     */
    public function latest(int $limit = self::LIST_LIMIT): array
    {
        return $this->query()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'uuid', 'from_name', 'from_email', 'subject', 'content', 'created_at'])
            ->map(static fn (Email $email): array => [
                'uuid' => (string) $email->uuid,
                'name' => (string) ($email->from_name ?? ''),
                'email' => (string) ($email->from_email ?? ''),
                'subject' => (string) ($email->subject ?? ''),
                'excerpt' => Str::limit(trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $email->content))), 140),
                'at' => $email->created_at?->toIso8601String(),
            ])
            ->all();
    }

    /**
     * Rows for the task inbox (my-tasks): sender and subject; each opens the message while the legacy screens are in use.
     *
     * @param bool $linked Link each row to its legacy message screen.
     * @return array<int, array<string, mixed>>
     */
    public function taskItems(bool $linked = true): array
    {
        return array_map(static fn (array $row): array => array_filter([
            'title' => $row['subject'] !== '' ? $row['subject'] : $row['name'],
            'subtitle' => trim($row['name'].($row['email'] !== '' ? ' <'.$row['email'].'>' : '')),
            'at' => $row['at'],
            'route' => $linked && $row['uuid'] !== '' ? 'email-view' : null,
            'params' => $linked && $row['uuid'] !== '' ? ['uuid' => $row['uuid']] : null,
        ], static fn ($value) => $value !== null && $value !== ''), $this->latest());
    }

    /**
     * True when the user may move the legacy messages into Webmail: Webmail receives contact-form mail, its import command is
     * registered, and the user is an admin with the Webmail "manage" right (what the Webmail admin API asks for imports).
     *
     * @param Authenticatable|null $user Current user.
     * @return bool
     */
    public function canImport(?Authenticatable $user): bool
    {
        return $user instanceof User
            && $this->handedOver()
            && in_array((int) $user->type, [UserType::ADMIN, UserType::WEBMASTER], true)
            && $user->hasPermissionResolved('webmail.manage')
            && array_key_exists(self::IMPORT_COMMAND, Artisan::all());
    }

    /**
     * Copy the legacy inbox into the Webmail mailbox that receives contact-form mail (the default one when none is set).
     *
     * @return bool True when the command succeeded.
     */
    public function importIntoWebmail(): bool
    {
        $options = [];
        if (class_exists(\Cms\Webmail\Support\WebmailSettings::class)) {
            $mailbox = \Cms\Webmail\Support\WebmailSettings::contactMailboxUuid();
            if ($mailbox !== '') {
                $options['--mailbox'] = $mailbox;
            }
        }

        if (Artisan::call(self::IMPORT_COMMAND, $options) === 0) {
            return true;
        }

        // A configured contact mailbox that is turned off: Webmail itself then falls back to the default mailbox.
        return $options !== [] && Artisan::call(self::IMPORT_COMMAND) === 0;
    }
}
