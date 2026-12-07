<?php

declare(strict_types=1);

namespace Cms\Content\Rules;

use App\Enums\ContentStatusEnum;
use Closure;
use Cms\Content\Models\Content;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A person never moves a content record into a status the translation pipeline sets.
 *
 * Waiting for translation, queued and translated are written by the server while it translates a record
 * (`App\Services\AdminUpdateContentService`, `Cms\Content\Listeners\TranslateContentRequestHandler`). Every admin
 * route that takes a status from a person uses this rule (quick update, update, create), so the board, an edit form
 * and a direct API call follow the same rule. An edit form sends the status it loaded: a record that already is in a
 * translation status may be saved as it is, and may be moved out of it.
 *
 * The rule only judges those three values; whether a value is a status at all is left to the other rules.
 */
final class StatusSetByPerson implements ValidationRule
{
    /** Statuses the translation pipeline writes. */
    public const SYSTEM = [
        ContentStatusEnum::CONTENT_PENDING_TRANSLATION->value,
        ContentStatusEnum::CONTENT_ON_QUEUE_TRANSLATION->value,
        ContentStatusEnum::CONTENT_TRANSLATED->value,
    ];

    /**
     * @param string|null $current Status the record has now; null for a new record or one without a status.
     */
    public function __construct(private readonly ?string $current)
    {
    }

    /**
     * The rule for the record a request addresses by uuid (null or unknown uuid: no current status).
     */
    public static function forRecord(mixed $uuid): self
    {
        $current = is_string($uuid) && $uuid !== '' ? Content::query()->where('uuid', $uuid)->value('status') : null;

        return new self(is_string($current) ? $current : null);
    }

    /**
     * Content statuses a person may set, in the order of the status list.
     *
     * @return list<string>
     */
    public static function personStatuses(): array
    {
        return array_values(array_diff(array_column(ContentStatusEnum::cases(), 'value'), self::SYSTEM));
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && in_array($value, self::SYSTEM, true) && $value !== $this->current) {
            $fail(__('mgs.content_status.system_set'));
        }
    }
}
