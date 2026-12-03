<?php

declare(strict_types=1);

namespace App\Http\Controllers\V2\Admin;

use App\Services\Dashboard\ContactUnreadInbox;
use Cms\Core\Http\Controllers\AdminController;
use Cms\Core\Models\Email;

/**
 * Dashboard card "Unread contact messages": the newest unread contact-form messages, and moving the ones no screen shows any more
 * into Webmail.
 */
class DashboardContactInboxController extends AdminController
{
    /**
     * @param ContactUnreadInbox $inbox Unread legacy inbox.
     */
    public function __construct(protected ContactUnreadInbox $inbox)
    {
    }

    /**
     * Count, newest rows and site state for the card.
     *
     * @return mixed Admin API response.
     */
    public function index(): mixed
    {
        abort_unless((bool) request()->user()?->can('viewAny', Email::class), 403);

        return ires()->data($this->payload());
    }

    /**
     * Move the legacy messages without a Webmail copy into Webmail (unread ones stay unread), then return the refreshed card.
     *
     * @return mixed Admin API response.
     */
    public function import(): mixed
    {
        $user = request()->user();
        abort_unless((bool) $user?->can('viewAny', Email::class) && $this->inbox->canImport($user), 403);

        if (! $this->inbox->importIntoWebmail()) {
            // The card shows its own translated message; the command output stays in the log.
            return ires()->failed();
        }

        return ires()->data($this->payload());
    }

    /**
     * @return array{handed_over: bool, count: int, items: array<int, array<string, mixed>>, can_import: bool}
     */
    private function payload(): array
    {
        return [
            'handed_over' => $this->inbox->handedOver(),
            'count' => $this->inbox->count(),
            'items' => $this->inbox->latest(),
            'can_import' => $this->inbox->canImport(request()->user()),
        ];
    }
}
