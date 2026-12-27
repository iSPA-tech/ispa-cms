<?php

declare(strict_types=1);

namespace Cms\Core\Notifications;

use Illuminate\Notifications\Notification;
use Illuminate\Notifications\SendQueuedNotifications;

/**
 * Mail channel for a notification that is not queued itself: its other channels run at once, its mail goes to the queue.
 */
final class QueuedMailChannel
{
    /**
     * Queue the mail version of the notification, in the current language.
     *
     * @param mixed $notifiable Notification recipient.
     * @param Notification $notification Notification with a `toMail()` method.
     */
    public function send(mixed $notifiable, Notification $notification): void
    {
        $mail = clone $notification;
        $mail->locale ??= app()->getLocale();

        $job = new SendQueuedNotifications($notifiable, $mail, ['mail']);
        $job->tries = 3;
        dispatch($job)->afterCommit();
    }
}
