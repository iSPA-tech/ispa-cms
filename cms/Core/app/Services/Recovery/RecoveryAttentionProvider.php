<?php

declare(strict_types=1);

namespace Cms\Core\Services\Recovery;

use App\Models\User;
use App\Services\Dashboard\AttentionRegistry;
use Cms\Core\Models\Agents\AgentSchedule;
use Cms\Core\Models\OutboxMessage;
use Cms\Core\Services\Agentic\AgentScheduleRecovery;
use Cms\Core\Services\Execution\OutboxRecovery;
use Illuminate\Contracts\Auth\Authenticatable;

/** Shows Webmasters the work of Core that automatic recovery gave up on. */
final class RecoveryAttentionProvider
{
    public const SCHEDULES = 'core_agent_schedules_stuck';
    public const MESSAGES = 'core_outbox_failed';

    public static function register(AttentionRegistry $registry): void
    {
        $webmaster = static fn (Authenticatable $user): bool => $user instanceof User && $user->isWebmaster();
        AgentScheduleRecovery::showGivenUp($registry, self::SCHEDULES, $webmaster, 'setting-agentic', static fn (AgentSchedule $schedule): array => ['title' => (string) $schedule->name]);
        $registry->register(
            self::MESSAGES,
            $webmaster,
            static fn (): int => app(OutboxRecovery::class)->report()['given_up'],
            static fn (): array => OutboxMessage::query()->where('state', OutboxMessage::FAILED)->orderBy('id')->limit(10)->get()->map(static fn (OutboxMessage $message): array => [
                'title' => $message->topic, 'subtitle' => $message->message_id, 'route' => 'setting-system-logs', 'params' => [],
                'at' => $message->created_at?->toIso8601String(), 'at_label' => 'text.my_tasks.at.created',
            ])->all(),
            ['route' => 'setting-system-logs', 'tone' => 'danger'],
        );
    }
}
