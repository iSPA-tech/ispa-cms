<?php

declare(strict_types=1);

use Cms\Core\Console\Commands\RecoverCommand;
use Cms\Core\Contracts\Recovery\RecoveryAction;
use Cms\Core\Contracts\Recovery\RecoveryEntry;
use Cms\Core\Contracts\Recovery\RecoveryOutcome;
use Cms\Core\Services\Recovery\RecoveryRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Artisan;

uses(Tests\TestCase::class);

/** An entry over a list of ids; a listed id can fail, and so can the search itself. */
final class FakeRecoveryEntry implements RecoveryEntry
{
    /** @var list<int> */
    public array $recovered = [];
    public int $adopted = 0;
    public int $retried = 0;

    /** @param list<int> $rows @param list<int> $failing */
    public function __construct(private readonly string $name, public array $rows = [], private readonly array $failing = [], private readonly bool $broken = false)
    {
    }

    public function key(): string { return $this->name; }
    public function states(): array { return ['waiting' => RecoveryAction::DispatchAgain]; }
    public function report(): array { return ['overdue' => count($this->rows), 'old_waiting' => 3]; }

    public function hasWork(): bool
    {
        return $this->broken ? throw new RuntimeException('no table') : $this->rows !== [];
    }

    public function overdue(int $limit): iterable
    {
        return $this->broken ? throw new RuntimeException('no table') : array_slice($this->rows, 0, $limit);
    }

    public function recover(int|string $id): RecoveryOutcome
    {
        if (in_array($id, $this->failing, true)) {
            throw new RuntimeException("row {$id}");
        }
        $this->recovered[] = (int) $id;

        return RecoveryOutcome::Recovered;
    }

    public function adoptOld(int $limit): int
    {
        return $this->adopted = min($limit, 3);
    }

    public function retryGivenUp(int $limit): int
    {
        return $this->retried = min($limit, 2);
    }
}

function useRecoveryEntries(FakeRecoveryEntry ...$entries): void
{
    $container = new Container();
    foreach ($entries as $entry) {
        $container->instance($entry->key(), $entry);
        $container->tag([$entry->key()], RecoveryRegistry::TAG);
    }
    app()->instance(RecoveryRegistry::class, new RecoveryRegistry($container));
}

it('goes on after a failing entry and a failing row, and reports them', function (): void {
    $broken = new FakeRecoveryEntry('a.broken', broken: true);
    $partly = new FakeRecoveryEntry('b.partly', [1, 2, 3], failing: [2]);
    $fine = new FakeRecoveryEntry('c.fine', [7]);
    useRecoveryEntries($broken, $partly, $fine);

    expect(Artisan::call(RecoverCommand::NAME))->toBe(1)
        ->and(Artisan::output())->toContain('a.broken: no table', 'b.partly: recovered=2', 'failed=1', 'c.fine: recovered=1')
        ->and($partly->recovered)->toBe([1, 3])
        ->and($fine->recovered)->toBe([7]);
});

it('only counts in a dry run', function (): void {
    useRecoveryEntries($entry = new FakeRecoveryEntry('a.entry', [1]));

    expect(Artisan::call(RecoverCommand::NAME, ['--dry-run' => true, '--include-old' => true, '--entry' => 'a.entry']))->toBe(0)
        ->and(Artisan::output())->toContain('a.entry: overdue=1, old_waiting=3')
        ->and($entry->recovered)->toBe([])
        ->and($entry->adopted)->toBe(0);
});

it('takes up old rows only when asked for one entry', function (): void {
    useRecoveryEntries($one = new FakeRecoveryEntry('a.one', [1, 2]), $two = new FakeRecoveryEntry('b.two', [5]));

    expect(Artisan::call(RecoverCommand::NAME, ['--include-old' => true]))->toBe(1)->and($one->adopted + $two->adopted)->toBe(0);
    expect(Artisan::call(RecoverCommand::NAME, ['--include-old' => true, '--entry' => 'a.one', '--limit' => 1]))->toBe(0)
        ->and($one->adopted)->toBe(1)->and($one->recovered)->toBe([1])
        ->and($two->adopted)->toBe(0)->and($two->recovered)->toBe([]);
    expect(Artisan::call(RecoverCommand::NAME, ['--entry' => 'nobody']))->toBe(1);
});

it('gives given-up rows a new round only when asked for one entry', function (): void {
    useRecoveryEntries($one = new FakeRecoveryEntry('a.one', [1]), $two = new FakeRecoveryEntry('b.two', [5]));

    expect(Artisan::call(RecoverCommand::NAME, ['--retry-given-up' => true]))->toBe(1)->and($one->retried + $two->retried)->toBe(0);
    expect(Artisan::call(RecoverCommand::NAME, ['--retry-given-up' => true, '--entry' => 'a.one']))->toBe(0)
        ->and([$one->retried, $one->adopted, $two->retried])->toBe([2, 0, 0]);
});

it('is scheduled every minute and starts no process without work', function (): void {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, RecoverCommand::NAME));
    expect($event)->not->toBeNull()->and($event->expression)->toBe('* * * * *')->and($event->withoutOverlapping)->toBeTrue();

    useRecoveryEntries($entry = new FakeRecoveryEntry('a.entry'));
    expect($event->filtersPass(app()))->toBeFalse();
    $entry->rows = [1];
    expect($event->filtersPass(app()))->toBeTrue();
    useRecoveryEntries(new FakeRecoveryEntry('a.broken', broken: true));
    expect($event->filtersPass(app()))->toBeTrue();
});
