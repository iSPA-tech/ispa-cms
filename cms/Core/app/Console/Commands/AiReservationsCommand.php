<?php

declare(strict_types=1);

namespace Cms\Core\Console\Commands;

use App\Models\User;
use Cms\Core\Services\Ai\Usage\AiBudgetReservations;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * AI calls whose cost is not known: list them, and settle or release one after looking at the provider's usage page or invoice.
 * `release-many` does it for all calls of one provider and reason in a time range, after a dry run.
 */
class AiReservationsCommand extends Command
{
    protected $signature = 'cms:ai-reservations
        {action=list : list, settle, release or release-many}
        {id? : Call to settle or release}
        {--cost= : Real cost in USD (settle)}
        {--source= : Where the answer comes from, e.g. "invoice 2026-12" (at most 60 characters)}
        {--user= : Id of the person who decides}
        {--provider= : Provider of the calls (release-many)}
        {--reason= : Exact reason as the list shows it, e.g. http_401 (release-many)}
        {--from= : First call time, UTC (release-many)}
        {--to= : Last call time, UTC; now when left out (release-many)}
        {--apply : Really release; without it release-many only shows what it would do}
        {--limit=50 : Most calls in the list}';

    protected $description = 'List AI calls with an unknown cost, or settle / release one of them.';

    public function handle(AiBudgetReservations $reservations): int
    {
        $action = (string) $this->argument('action');
        if ($action === 'list') {
            $list = $reservations->overview((int) $this->option('limit'));
            $this->line(sprintf('Month %s: spent %.6f, reserved %.6f, uncertain %.6f USD.', $list['month'], $list['spent_usd'], $list['reserved_usd'], $list['uncertain_usd']));
            $this->table(
                ['id', 'called at (UTC)', 'age (h)', 'provider', 'model', 'task', 'USD', 'reason', 'request'],
                array_map(static fn (array $c): array => [$c['id'], $c['called_at'], $c['age_hours'], $c['provider'], $c['model'], $c['task'], sprintf('%.6f', $c['reserved_usd']), $c['reason'], $c['request_id']], $list['calls']),
            );

            return self::SUCCESS;
        }

        if ($action === 'release-many') {
            return $this->releaseMany($reservations);
        }

        $id = (string) $this->argument('id');
        $source = trim((string) $this->option('source'));
        $user = (string) $this->option('user');
        $cost = $action === 'settle' ? $this->option('cost') : null;
        if (! in_array($action, ['settle', 'release'], true) || ! ctype_digit($id) || ! $this->decidedBy($source, $user)
            || ($action === 'settle' && (! is_numeric($cost) || (float) $cost < 0))) {
            $this->error('Usage: cms:ai-reservations settle <id> --cost=<USD> --source=<text> --user=<id>, or release <id> --source=<text> --user=<id>.');

            return self::INVALID;
        }
        if (! $reservations->reconcile((int) $id, $cost === null ? null : (float) $cost, $source, (int) $user)) {
            $this->error("Call {$id} is not uncertain (any more); nothing was changed.");

            return self::FAILURE;
        }
        $this->info($action === 'settle' ? "Call {$id} settled." : "Call {$id} released.");

        return self::SUCCESS;
    }

    private function releaseMany(AiBudgetReservations $reservations): int
    {
        $source = trim((string) $this->option('source'));
        $user = (string) $this->option('user');
        [$provider, $reason, $since] = [(string) $this->option('provider'), (string) $this->option('reason'), (string) $this->option('from')];
        try {
            $from = Carbon::parse($since, 'UTC');
            $to = Carbon::parse((string) ($this->option('to') ?? 'now'), 'UTC');
        } catch (InvalidFormatException) {
            $since = '';
        }
        if ($provider === '' || $reason === '' || $since === '' || ! $this->decidedBy($source, $user)) {
            $this->error('Usage: cms:ai-reservations release-many --provider=<name> --reason=<reason> --from=<UTC time> [--to=<UTC time>] --source=<text> --user=<id> [--apply].');

            return self::INVALID;
        }

        $calls = $reservations->matching($provider, $reason, $from, $to);
        $this->line(sprintf('%d calls, %.6f USD: %s, %s, %s to %s UTC.', count($calls), array_sum($calls), $provider, $reason, $from->toDateTimeString(), $to->toDateTimeString()));
        if (! $this->option('apply')) {
            $this->line('Dry run: nothing was changed. Add --apply to release them.');

            return self::SUCCESS;
        }
        $released = count(array_filter(array_keys($calls), static fn (int $id): bool => $reservations->reconcile($id, null, $source, (int) $user)));
        $this->info("{$released} calls released.");

        return self::SUCCESS;
    }

    /** Every decision needs its evidence and a person who exists. */
    private function decidedBy(string $source, string $user): bool
    {
        return $source !== '' && mb_strlen($source) <= 60 && ctype_digit($user) && User::query()->whereKey((int) $user)->exists();
    }
}
