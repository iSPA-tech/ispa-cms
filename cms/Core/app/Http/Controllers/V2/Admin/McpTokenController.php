<?php

declare(strict_types=1);

namespace Cms\Core\Http\Controllers\V2\Admin;

use App\Constants\UserType;
use App\Models\User;
use App\Support\TokenGate;
use Cms\Core\Events\AuditLogEvent;
use Cms\Core\Http\Controllers\AdminController;
use Cms\Core\Http\Resources\ApiTokenResource;
use Cms\Core\Mcp\Tools\McpAbility;
use Cms\Core\Models\ApiAccessToken;
use Cms\Core\Services\Security\AdminIpGate;
use Cms\Core\Services\Security\ApiTokenIssuer;
use Cms\Core\Services\Security\TokenAudience;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Tokens of the MCP server (`api/v2/admin/security/mcp-tokens`), Webmaster only.
 *
 * An MCP token lets an external AI agent read the site through the MCP endpoint with the rights of one staff account.
 * The Webmaster picks that account by name, the token is shown once, and it is ended with the ordinary token revoke
 * (`DELETE security/tokens/{uuid}`). Creating one needs a step-up grant (route middleware). A token is only ever
 * issued with the read ability, and only while the MCP server is switched on (`core.mcp.enabled`).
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

    /**
     * State of the MCP server and its live tokens.
     *
     * @param Request $request Signed-in Webmaster.
     * @return mixed Admin API response: `enabled`, `env_flag`, `endpoint`, `limits`, `address_list`, `expiry_options`,
     *               `default_expiry`, `items`.
     */
    public function index(Request $request): mixed
    {
        $tokens = $this->tokens()
            ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', Carbon::now()))
            ->with('tokenable:id,uuid,name,username')
            ->orderByDesc('id')->limit(self::MAX_ROWS)->get();

        $items = [];
        foreach ($tokens as $token) {
            $items[] = $this->row($request, $token);
        }

        return ires()->data([
            'enabled' => (bool) config('core.mcp.enabled'),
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
            'items' => $items,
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
     * @param Request $request Body: user (uuid of the staff account), label, expires (one of EXPIRY_OPTIONS).
     * @return mixed Admin API response: `token` (plain, shown once) and `item`.
     */
    public function store(Request $request): mixed
    {
        if (! config('core.mcp.enabled')) {
            return ires()->error()->code(409)->errorCode('MCP_DISABLED')
                ->message('The MCP server is switched off. Switch it on before creating a token.');
        }

        $data = $request->validate([
            'user' => ['required', 'string', 'uuid'],
            'label' => ['required', 'string', 'min:2', 'max:60'],
            'expires' => ['required', 'string', 'in:'.implode(',', array_keys(self::EXPIRY_OPTIONS))],
        ]);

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
            [McpAbility::READ],
            null,
            $days !== null ? Carbon::now()->addDays($days) : null,
            'admin.mcp-token',
        );
        /** @var ApiAccessToken $token */
        $token = $new->accessToken;
        $token->setRelation('tokenable', $owner);

        event(new AuditLogEvent(
            'security.mcp_token.created',
            ['token' => $token->uuid, 'label' => $token->name, 'for' => $owner->uuid, 'expires_at' => $token->expires_at?->toIso8601String()],
            User::class,
            (int) $owner->getKey(),
            'fa fa-key',
            'warning',
            (int) $request->user()->getKey(),
        ));

        return ires()->data(['token' => $new->plainTextToken, 'item' => $this->row($request, $token)]);
    }

    /**
     * One token as the section shows it: the ordinary token row plus the username of its account.
     *
     * @return array<string, mixed>
     */
    private function row(Request $request, ApiAccessToken $token): array
    {
        $row = (new ApiTokenResource($token))->resolve($request);
        $owner = $token->tokenable;
        $row['user'] = $owner instanceof User ? ['uuid' => $owner->uuid, 'name' => $owner->name, 'username' => $owner->username] : null;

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
