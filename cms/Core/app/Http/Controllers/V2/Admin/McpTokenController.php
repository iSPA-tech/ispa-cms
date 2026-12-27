<?php

declare(strict_types=1);

namespace Cms\Core\Http\Controllers\V2\Admin;

use App\Constants\UserType;
use App\Models\User;
use App\Support\TokenGate;
use Cms\Core\Events\AuditLogEvent;
use Cms\Core\Http\Controllers\AdminController;
use Cms\Core\Http\Resources\ApiTokenResource;
use Cms\Core\Mcp\McpScopeRegistry;
use Cms\Core\Mcp\McpServer;
use Cms\Core\Mcp\McpSwitch;
use Cms\Core\Mcp\McpTokenScope;
use Cms\Core\Models\ApiAccessToken;
use Cms\Core\Models\AuditLog;
use Cms\Core\Models\Setting;
use Cms\Core\Services\Security\AdminIpGate;
use Cms\Core\Services\Security\ApiTokenIssuer;
use Cms\Core\Services\Security\StepUpConfirmation;
use Cms\Core\Services\Security\StepUpException;
use Cms\Core\Services\Security\TokenAudience;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The MCP server and its tokens (`api/v2/admin/security/mcp-tokens`), Webmaster only.
 *
 * The server switch ({@see McpSwitch}): `PUT server` turns it on (step-up grant, checked here) or off (no grant, so an
 * emergency stop is one click); refused with 409 while `CMS_MCP_ENABLED` decides. Audited `mcp.server_enabled` /
 * `mcp.server_disabled`.
 *
 * An MCP token lets an external AI agent use the site through the MCP endpoint, never beyond the rights of one staff
 * account.
 * The Webmaster picks that account by name, the token is shown once, and it is ended with the ordinary token revoke
 * (`DELETE security/tokens/{uuid}`). Creating one needs a step-up grant (route middleware). A token is only
 * issued while the MCP server is on, with the permissions the Webmaster ticked ({@see McpScopeRegistry}). It can get
 * other permissions (grant), be paused (no grant) and resumed (grant), all kept in its abilities ({@see McpTokenScope}) and audited; its activity is read
 * from the audit rows of its tool calls ({@see McpServer::AUDIT_ACTION}).
 *
 * @package Cms\Core\Http\Controllers\V2\Admin
 */
class McpTokenController extends AdminController
{
    /** Name of the environment flag that switches the MCP server on (shown to the operator). */
    public const ENV_FLAG = 'CMS_MCP_ENABLED';

    /** Expiry choices of a new token, in days; null never expires (the site's token lifetime for MCP still applies). */
    public const EXPIRY_OPTIONS = ['30d' => 30, '90d' => 90, '1y' => 365, 'never' => null];

    /** Expiry preselected in the form. */
    public const DEFAULT_EXPIRY = '90d';

    /** Most tokens the section lists. */
    private const MAX_ROWS = 100;

    /** Most accounts one search of the staff picker returns. */
    private const MAX_STAFF = 20;

    /** Shape of the permissions in a request; {@see McpScopeRegistry::normalize()} checks the values. */
    private const SCOPE_RULES = [
        'scopes' => ['required', 'array', 'min:1', 'max:500'],
        'scopes.*' => ['string', 'max:150'],
        'items' => ['sometimes', 'nullable', 'array', 'max:50'],
        'items.*' => ['array', 'max:500'],
        'items.*.*' => ['string', 'max:100'],
    ];

    /** Most recent calls the activity of a token lists, and the days it looks back. */
    private const ACTIVITY_ROWS = 20;

    private const ACTIVITY_DAYS = 7;

    /**
     * State of the MCP server and its live tokens.
     *
     * @param Request $request Signed-in Webmaster.
     * @return mixed Admin API response: `enabled`, `switch`, `env_flag`, `endpoint`, `limits`, `address_list`,
     *               `expiry_options`, `default_expiry`, `permissions`, `items`.
     */
    public function index(Request $request, McpSwitch $switch): mixed
    {
        $tokens = $this->tokens()
            ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', Carbon::now()))
            ->with('tokenable:id,uuid,name,username')
            ->orderByDesc('id')->limit(self::MAX_ROWS)->get();

        $items = [];
        foreach ($tokens as $token) {
            $items[] = $this->row($request, $token);
        }

        $resolution = $switch->resolution();

        return ires()->data([
            'enabled' => $resolution['enabled'],
            'switch' => ['setting' => $resolution['setting'], 'locked' => $resolution['locked'], 'server' => $resolution['server']],
            'env_flag' => self::ENV_FLAG,
            'endpoint' => url('api/v2/mcp'),
            'limits' => [
                'requests_per_minute' => max(1, (int) config('core.mcp.rate_limit_per_minute', 60)),
                'max_page_size' => max(1, (int) config('core.mcp.max_page_size', 50)),
            ],
            // With the admin address list on, a token only works from a listed address.
            'address_list' => app(AdminIpGate::class)->active(),
            'expiry_options' => array_keys(self::EXPIRY_OPTIONS),
            'default_expiry' => self::DEFAULT_EXPIRY,
            'permissions' => app(McpScopeRegistry::class)->catalog(),
            'items' => $items,
        ]);
    }

    /**
     * Switch the MCP server on or off. Switching on needs a step-up grant; switching off never does.
     *
     * @param Request $request Body: enabled (bool).
     * @return mixed Admin API response: `enabled` and `switch`.
     */
    public function server(Request $request, McpSwitch $switch, StepUpConfirmation $confirmation): mixed
    {
        $enabled = (bool) $request->validate(['enabled' => ['required', 'boolean']])['enabled'];

        $server = $switch->serverValue();
        if ($server !== null) {
            return ires()->error()->code(409)
                ->errorCode($server ? 'MCP_MANAGED_BY_SERVER' : 'MCP_FORBIDDEN_BY_SERVER')
                ->message($server
                    ? 'The server keeps the MCP server on; it cannot be changed here.'
                    : 'The server keeps the MCP server off; it cannot be changed here.');
        }

        /** @var User $user */
        $user = $request->user();
        if ($enabled) {
            try {
                $granted = $confirmation->checkGrant($user, $user->currentAccessToken(), $request->header(StepUpConfirmation::HEADER), StepUpConfirmation::PURPOSE_REVOKE_TOKENS, false);
            } catch (StepUpException $e) {
                return $e->render();
            }
            if (! $granted) {
                return StepUpException::required()->render();
            }
        }

        $before = $switch->settingEnabled();
        $switch->store($enabled);
        if ($before !== $enabled) {
            event(new AuditLogEvent(
                $enabled ? McpSwitch::AUDIT_ENABLED : McpSwitch::AUDIT_DISABLED,
                ['from' => $before, 'to' => $enabled],
                Setting::class,
                $switch->settingId(),
                'fa fa-plug',
                'warning',
                (int) $user->getKey(),
            ));
        }

        $resolution = $switch->resolution();

        return ires()->data([
            'enabled' => $resolution['enabled'],
            'switch' => ['setting' => $resolution['setting'], 'locked' => $resolution['locked'], 'server' => $resolution['server']],
        ]);
    }

    /**
     * Staff accounts a token can be made for, searched by name, username or email.
     *
     * @param Request $request Query: q (optional search text).
     * @return mixed Admin API response: `items`, a list of `{uuid, name, username}`.
     */
    public function staff(Request $request): mixed
    {
        $data = $request->validate(['q' => ['sometimes', 'nullable', 'string', 'max:100']]);
        $term = trim((string) ($data['q'] ?? ''));

        $query = $this->staffAccounts();
        if ($term !== '') {
            $like = '%'.addcslashes($term, '%_\\').'%';
            $query->where(fn (Builder $q) => $q->where('name', 'like', $like)->orWhere('username', 'like', $like)->orWhere('email', 'like', $like));
        }

        $rows = [];
        foreach ($query->orderBy('name')->orderBy('id')->limit(self::MAX_STAFF)->get(['id', 'uuid', 'name', 'username', 'status', 'type']) as $user) {
            if (TokenGate::ownerIsActive($user)) {
                $rows[] = ['uuid' => $user->uuid, 'name' => $user->name, 'username' => $user->username];
            }
        }

        return ires()->data(['items' => $rows]);
    }

    /**
     * Create a token for a staff account. The plain token is in this answer only.
     *
     * @param Request $request Body: user (uuid of the staff account), label, expires (one of EXPIRY_OPTIONS), scopes
     *                         (permission names, at least one), items (module key => picked item ids).
     * @return mixed Admin API response: `token` (plain, shown once) and `item`.
     */
    public function store(Request $request, McpSwitch $switch): mixed
    {
        if (! $switch->enabled()) {
            return ires()->error()->code(409)->errorCode('MCP_DISABLED')
                ->message('The MCP server is switched off. Switch it on before creating a token.');
        }

        $data = $request->validate([
            'user' => ['required', 'string', 'uuid'],
            'label' => ['required', 'string', 'min:2', 'max:60'],
            'expires' => ['required', 'string', 'in:'.implode(',', array_keys(self::EXPIRY_OPTIONS))],
        ] + self::SCOPE_RULES);
        $picked = app(McpScopeRegistry::class)->normalize($data['scopes'], $data['items'] ?? []);
        if ($picked === null) {
            return $this->invalidScopes();
        }

        $owner = $this->staffAccounts()->where('uuid', $data['user'])->first();
        if ($owner === null || ! TokenGate::ownerIsActive($owner)) {
            return ires()->error()->code(422)->errorCode('MCP_STAFF_NOT_FOUND')
                ->message('Pick an active staff account.');
        }

        $days = self::EXPIRY_OPTIONS[$data['expires']];
        // No request is handed to the issuer: the token belongs to an agent elsewhere, not to this browser.
        $new = app(ApiTokenIssuer::class)->issue(
            $owner,
            TokenAudience::MCP,
            trim($data['label']),
            McpTokenScope::abilitiesFor($picked['scopes'], $picked['items'], false),
            null,
            $days !== null ? Carbon::now()->addDays($days) : null,
            'admin.mcp-token',
        );
        /** @var ApiAccessToken $token */
        $token = $new->accessToken;
        $token->setRelation('tokenable', $owner);

        event(new AuditLogEvent(
            'security.mcp_token.created',
            ['token' => $token->uuid, 'label' => $token->name, 'for' => $owner->uuid, 'expires_at' => $token->expires_at?->toIso8601String(), ...$picked],
            User::class,
            (int) $owner->getKey(),
            'fa fa-key',
            'warning',
            (int) $request->user()->getKey(),
        ));

        return ires()->data(['token' => $new->plainTextToken, 'item' => $this->row($request, $token)]);
    }

    /**
     * Replace the permissions of a token. Needs a step-up grant (route middleware).
     *
     * @param Request $request Body: scopes (permission names, at least one), items (module key => picked item ids).
     * @return mixed Admin API response: `item`.
     */
    public function scopes(Request $request, string $uuid): mixed
    {
        $data = $request->validate(self::SCOPE_RULES);
        $token = $this->liveToken($uuid);
        if ($token === null) {
            return $this->tokenNotFound();
        }
        $picked = app(McpScopeRegistry::class)->normalize($data['scopes'], $data['items'] ?? []);
        if ($picked === null) {
            return $this->invalidScopes();
        }

        $before = $token->abilities;
        $from = ['scopes' => McpTokenScope::scopes($token), 'items' => McpTokenScope::items($token)];
        $token->forceFill(['abilities' => McpTokenScope::abilitiesFor($picked['scopes'], $picked['items'], McpTokenScope::paused($token))])->save();
        if ($before !== $token->abilities) {
            $this->audit($request, $token, 'security.mcp_token.scopes_changed', ['from' => $from, 'to' => $picked]);
        }

        return ires()->data(['item' => $this->row($request, $token)]);
    }

    /**
     * Pause a token: the agent is refused until the token is resumed. Needs no step-up grant.
     *
     * @return mixed Admin API response: `item`.
     */
    public function pause(Request $request, string $uuid): mixed
    {
        return $this->setPaused($request, $uuid, true);
    }

    /**
     * Resume a paused token. Needs a step-up grant (route middleware).
     *
     * @return mixed Admin API response: `item`.
     */
    public function resume(Request $request, string $uuid): mixed
    {
        return $this->setPaused($request, $uuid, false);
    }

    /**
     * What a token did: its tool calls in the last day and week, the last one and the most recent ones. Read from the
     * audit rows of the calls, which hold the tool, the outcome and the address, never the arguments' values.
     *
     * @return mixed Admin API response: `calls_24h`, `calls_7d`, `last`, `recent` (each `{at, tool, outcome, address}`).
     */
    public function activity(Request $request, string $uuid): mixed
    {
        $token = $this->liveToken($uuid);
        if ($token === null) {
            return $this->tokenNotFound();
        }

        $now = Carbon::now();
        $calls = fn (): Builder => AuditLog::query()
            ->where('action', 'action.'.McpServer::AUDIT_ACTION)
            ->where('target_type', User::class)
            ->where('target_id', (int) $token->tokenable_id)
            // The row's JSON is written by the json cast (no spaces) and a token uuid holds no LIKE wildcard, so this
            // narrows to the token's calls; each row is still checked below.
            ->where('changed', 'like', '%"token":"'.$token->uuid.'"%')
            ->where('created_at', '>=', $now->copy()->subDays(self::ACTIVITY_DAYS));

        $recent = [];
        foreach ($calls()->orderByDesc('id')->limit(self::ACTIVITY_ROWS)->get(['id', 'changed', 'ip_address', 'created_at']) as $row) {
            $changed = is_array($row->changed) ? $row->changed : [];
            if (($changed['token'] ?? null) !== $token->uuid) {
                continue;
            }
            $recent[] = [
                'at' => $row->created_at?->toIso8601String(),
                'tool' => is_string($changed['tool'] ?? null) ? $changed['tool'] : null,
                'outcome' => is_string($changed['outcome'] ?? null) ? $changed['outcome'] : null,
                'address' => $row->ip_address,
            ];
        }

        return ires()->data([
            'calls_24h' => $calls()->where('created_at', '>=', $now->copy()->subDay())->count(),
            'calls_7d' => $calls()->count(),
            'last' => $recent[0] ?? null,
            'recent' => $recent,
        ]);
    }

    /**
     * Pause or resume a live token, audited when it changes.
     */
    private function setPaused(Request $request, string $uuid, bool $paused): mixed
    {
        $token = $this->liveToken($uuid);
        if ($token === null) {
            return $this->tokenNotFound();
        }

        if (McpTokenScope::paused($token) !== $paused) {
            $token->forceFill(['abilities' => McpTokenScope::abilitiesWithPause($token, $paused)])->save();
            $this->audit($request, $token, $paused ? 'security.mcp_token.paused' : 'security.mcp_token.resumed', ['label' => $token->name]);
        }

        return ires()->data(['item' => $this->row($request, $token)]);
    }

    /**
     * One audit row about a token, written as the signed-in Webmaster.
     *
     * @param array<string, mixed> $changed
     */
    private function audit(Request $request, ApiAccessToken $token, string $action, array $changed): void
    {
        event(new AuditLogEvent(
            $action,
            ['token' => $token->uuid] + $changed,
            User::class,
            (int) $token->tokenable_id,
            'fa fa-key',
            'warning',
            (int) $request->user()->getKey(),
        ));
    }

    /**
     * A live (not expired) MCP token of an account, with its account loaded.
     */
    private function liveToken(string $uuid): ?ApiAccessToken
    {
        /** @var ApiAccessToken|null $token */
        $token = $this->tokens()
            ->where('uuid', $uuid)
            ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', Carbon::now()))
            ->with('tokenable:id,uuid,name,username')
            ->first();

        return $token;
    }

    private function invalidScopes(): mixed
    {
        return ires()->error()->code(422)->errorCode('MCP_SCOPE_INVALID')
            ->message('Pick at least one permission from the list, and what it applies to.');
    }

    private function tokenNotFound(): mixed
    {
        return ires()->error()->code(404)->errorCode('MCP_TOKEN_NOT_FOUND')
            ->message('This token does not exist or has ended.');
    }

    /**
     * One token as the section shows it: the ordinary token row plus the username of its account, whether it is
     * paused, its permissions (`scopes`, null for a token made before permissions existed, whose `modules` then say what it
     * reads: null = every module) and the items picked for them.
     *
     * @return array<string, mixed>
     */
    private function row(Request $request, ApiAccessToken $token): array
    {
        $row = (new ApiTokenResource($token))->resolve($request);
        $owner = $token->tokenable;
        $row['user'] = $owner instanceof User ? ['uuid' => $owner->uuid, 'name' => $owner->name, 'username' => $owner->username] : null;
        $row['paused'] = McpTokenScope::paused($token);
        $row['scopes'] = McpTokenScope::scopes($token);
        $row['picked'] = (object) McpTokenScope::items($token);
        $row['modules'] = McpTokenScope::modules($token);

        return $row;
    }

    /**
     * MCP tokens owned by accounts.
     *
     * @return Builder<ApiAccessToken>
     */
    private function tokens(): Builder
    {
        return ApiAccessToken::query()->where('tokenable_type', (new User)->getMorphClass())->where('audience', TokenAudience::MCP);
    }

    /**
     * Accounts that sign in to the admin (the only owners the MCP endpoint accepts).
     *
     * @return Builder<User>
     */
    private function staffAccounts(): Builder
    {
        return User::query()->whereIn('type', [UserType::WEBMASTER, UserType::ADMIN]);
    }
}
