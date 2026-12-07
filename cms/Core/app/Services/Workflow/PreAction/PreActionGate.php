<?php

declare(strict_types=1);

namespace Cms\Core\Services\Workflow\PreAction;

use App\Models\User;
use Cms\Core\Services\Security\TokenAudience;
use Cms\Core\Services\Workflow\Triggers\TriggerIndex;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Entry point of the checks that run before a record is created, changed or deleted (`trigger_pre_action`).
 *
 * Hook point: the model's own `creating` / `updating` / `deleting` event, listened to per model class. The listeners
 * are wired only inside an admin API request of a signed-in staff account that may write ({@see self::enter()}, called
 * by ApiAdminVerifyMiddleware) and only for the model classes that have a published rule (the `pre_action` part of
 * {@see TriggerIndex}, one cache read per such request). A model without a rule has no listener: its writes cost
 * nothing, in any process. There is no wildcard listener and no query on a write of an unguarded model.
 *
 * Not checked, by design: reads (GET / HEAD / OPTIONS), service-token and other non-staff audiences, public-site
 * requests, console commands, seeders and queue workers (none of them passes the admin middleware), and a queued job or
 * console command that happens to run inside an admin request ({@see self::suspend()}). A mass query
 * (`Model::query()->update()` / `->delete()`) fires no model event, so it is not checked anywhere.
 *
 * A refusal is a {@see \Cms\Core\Services\Workflow\Exceptions\WorkflowActionRefused} thrown from the event, before
 * the write. The refusal is written to the audit log when the request leaves the admin middleware, after any
 * transaction of the action was rolled back, so the record of the refusal is not rolled back with it.
 *
 * @package Cms\Core\Services\Workflow\PreAction
 * @since   2026.12 (2026-12-07)
 */
final class PreActionGate
{
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    private const EVENTS = ['creating' => 'create', 'updating' => 'update', 'deleting' => 'delete'];

    /** Staff account whose writes are checked in this request; null outside an armed request. */
    private static ?User $actor = null;

    /** Nesting of enter() calls (the middleware can wrap a route more than once). */
    private static int $depth = 0;

    /** Above zero while a queued job or a console command runs inside the request. */
    private static int $suspended = 0;

    /** True while a check runs: a model event raised by the check itself is never checked (re-entrancy guard). */
    private static bool $running = false;

    /** @var list<callable(): void> Work kept until the request leaves the middleware (audit rows, notices). */
    private static array $deferred = [];

    /** @var \WeakMap<Dispatcher, array<class-string, true>>|null Model classes already wired, per dispatcher. */
    private static ?\WeakMap $wired = null;

    /**
     * Start of an admin API request that passed the admin gate. Arms the checks when the request may write, the
     * caller is a staff sign-in (browser session or `admin` token) and at least one rule is published.
     */
    public static function enter(Request $request, User $user, ?string $tokenAudience = null): void
    {
        if (++self::$depth > 1) {
            return;
        }
        self::$suspended = 0;
        self::$actor = null;
        PreActionChecker::forgetMemo();

        try {
            if (in_array(strtoupper($request->getMethod()), self::SAFE_METHODS, true)) {
                return;
            }
            if (is_string($tokenAudience) && $tokenAudience !== '' && $tokenAudience !== TokenAudience::ADMIN) {
                return;
            }
            if (app(PreActionSwitch::class)->forcedOff()) {
                return;
            }
            $classes = TriggerIndex::preActionModels();
            if ($classes === []) {
                return;
            }
            self::wire($classes);
            self::$actor = $user;
        } catch (Throwable $e) {
            // Arming must never break the request: the action then goes through unchecked.
            self::$actor = null;
            Log::warning('Workflow pre-action checks not armed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * End of the request (also when it threw). Disarms the checks and writes what was kept for after the action.
     */
    public static function leave(): void
    {
        if (self::$depth > 0 && --self::$depth > 0) {
            return;
        }
        self::$actor = null;
        self::$suspended = 0;
        PreActionChecker::forgetMemo();

        $deferred = self::$deferred;
        self::$deferred = [];
        foreach ($deferred as $work) {
            try {
                $work();
            } catch (Throwable $e) {
                Log::warning('Workflow pre-action follow-up failed', ['error' => $e->getMessage()]);
            }
        }
    }

    /** A queued job or a console command starts inside the request: its writes are not operator actions. */
    public static function suspend(): void
    {
        self::$suspended++;
    }

    public static function resume(): void
    {
        self::$suspended = max(0, self::$suspended - 1);
    }

    /** Whether writes are being checked right now. */
    public static function armed(): bool
    {
        return self::$actor !== null && self::$suspended === 0 && !self::$running;
    }

    /**
     * Model classes that have a listener on the dispatcher models use now.
     *
     * @return list<class-string>
     */
    public static function listening(): array
    {
        $events = Model::getEventDispatcher();

        return $events !== null && self::$wired !== null && isset(self::$wired[$events]) ? array_keys(self::$wired[$events]) : [];
    }

    /** Keep work until the request leaves the middleware; outside a request it runs at once. */
    public static function defer(callable $work): void
    {
        if (self::$depth === 0) {
            $work();

            return;
        }
        self::$deferred[] = $work;
    }

    /**
     * Listener body: run the rules of the model's class for one operation.
     *
     * @throws \Cms\Core\Services\Workflow\Exceptions\WorkflowActionRefused When a rule refuses the action.
     */
    public static function handle(string $operation, Model $model): void
    {
        if (!self::armed()) {
            return;
        }
        $entries = TriggerIndex::forPreAction($model::class);
        if ($entries === []) {
            return;
        }

        self::$running = true;
        try {
            app(PreActionChecker::class)->check($operation, $model, self::$actor, $entries);
        } finally {
            self::$running = false;
        }
    }

    /** Forget every per-process state (a new application instance, e.g. between tests). */
    public static function reset(): void
    {
        self::$actor = null;
        self::$depth = 0;
        self::$suspended = 0;
        self::$running = false;
        self::$deferred = [];
        PreActionChecker::forgetMemo();
    }

    /**
     * Listen to the three "before" events of each class, once per dispatcher. A class whose rule was removed keeps
     * its listener for the life of the process; the listener then finds no rule and returns.
     *
     * @param list<class-string> $classes
     */
    private static function wire(array $classes): void
    {
        $events = Model::getEventDispatcher();
        if ($events === null) {
            return;
        }
        self::$wired ??= new \WeakMap();
        $wired = self::$wired[$events] ?? [];

        foreach ($classes as $class) {
            if (isset($wired[$class])) {
                continue;
            }
            foreach (self::EVENTS as $event => $operation) {
                $events->listen("eloquent.{$event}: {$class}", static function (mixed $model) use ($operation): void {
                    if ($model instanceof Model) {
                        self::handle($operation, $model);
                    }
                });
            }
            $wired[$class] = true;
        }

        self::$wired[$events] = $wired;
    }
}
