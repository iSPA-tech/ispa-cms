<?php

declare(strict_types=1);

namespace Cms\Core\Models\Workflows;

use Cms\Core\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * A named credential a workflow node uses through `$bind:<name>` (Telegram bot, SMTP server, Facebook page, Meta
 * app, HTTP auth, text-to-speech key). The payload is encrypted at rest and never leaves the server through the admin API.
 *
 * @property int         $id
 * @property string      $uuid
 * @property string      $name
 * @property string      $type
 * @property string|null $description
 * @property array       $payload
 *
 * @package Cms\Core\Models\Workflows
 * @since   2026-11-24
 */
class WorkflowCredential extends Model
{
    use HasUuid;

    public const TABLE = 'workflow_credentials';

    /**
     * Payload fields per type: field => required. Every field counts as secret for redaction except the ones in
     * PLAIN_FIELDS (short or public values that would redact ordinary text).
     */
    public const FIELDS = [
        'telegram_bot' => ['token' => true],
        'smtp' => [
            'host' => true, 'port' => true, 'username' => false, 'password' => false, 'encryption' => false,
            'from_address' => true, 'from_name' => false,
        ],
        'facebook_page' => ['page_id' => true, 'access_token' => true],
        // A Meta app: the app access token is "app_id|app_secret"; the module that connects the page generates the webhook verify token.
        'facebook_app' => ['app_id' => true, 'app_secret' => true, 'webhook_verify_token' => false],
        // An OAuth client of a Google Cloud project, and one YouTube channel that allowed it. Access tokens are short-lived
        // and never stored here.
        'google_app' => ['client_id' => true, 'client_secret' => true],
        'youtube_channel' => ['channel_id' => true, 'refresh_token' => true],
        // The same for a TikTok developer app (its "client key" is the client_id) and one TikTok account.
        'tiktok_app' => ['client_id' => true, 'client_secret' => true],
        'tiktok_account' => ['open_id' => true, 'refresh_token' => true],
        // The same again for the other social networks, app and account. LinkedIn and Threads have no refresh token: their
        // access token is the one that lasts.
        'linkedin_app' => ['client_id' => true, 'client_secret' => true],
        'linkedin_account' => ['person_id' => true, 'access_token' => true],
        'threads_app' => ['client_id' => true, 'client_secret' => true],
        'threads_account' => ['user_id' => true, 'access_token' => true],
        'zalo_app' => ['client_id' => true, 'client_secret' => true],
        'zalo_oa' => ['oa_id' => true, 'refresh_token' => true],
        'x_app' => ['client_id' => true, 'client_secret' => true],
        'x_account' => ['user_id' => true, 'refresh_token' => true],
        'pinterest_app' => ['client_id' => true, 'client_secret' => true],
        'pinterest_account' => ['account_id' => true, 'refresh_token' => true],
        // A place in a Google Business Profile, on the same `google_app` as a YouTube channel.
        'google_business_location' => ['location' => true, 'refresh_token' => true],
        // Networks where a person copies a key instead of signing in.
        'bluesky_account' => ['did' => true, 'handle' => true, 'app_password' => true],
        'mastodon_account' => ['url' => true, 'account_id' => true, 'token' => true],
        'discord_webhook' => ['webhook_id' => true, 'token' => true],
        // The connection of two iSPA websites, on either side: the other one's address, the id both know it by and the key
        // their requests are signed with.
        'website_feed' => ['url' => true, 'feed_id' => true, 'secret' => true],
        // allowed_hosts: where http_request may send the credential (comma-separated host entries, same forms as the
        // site's allowed hosts list). Optional so an http_header credential can serve as an HMAC key only; http_request
        // refuses a credential without it.
        'http_header' => ['header' => true, 'value' => true, 'allowed_hosts' => false],
        'http_basic' => ['username' => true, 'password' => true, 'allowed_hosts' => false],
        'tts' => ['api_key' => true],
    ];

    /** Fields whose values are not secret (never used as redaction needles). */
    public const PLAIN_FIELDS = ['host', 'port', 'encryption', 'from_address', 'from_name', 'header', 'page_id', 'app_id', 'client_id', 'channel_id', 'open_id', 'username', 'allowed_hosts', 'url', 'feed_id',
        'person_id', 'user_id', 'oa_id', 'account_id', 'did', 'handle', 'webhook_id', 'location'];

    /** @var string */
    protected $table = self::TABLE;

    /** @var array<int, string> */
    protected $fillable = ['name', 'type', 'description', 'payload', 'created_by', 'updated_by', 'last_used_at', 'last_tested_at', 'last_test_ok'];

    /** @var array<int, string> */
    protected $hidden = ['payload'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array',
            'created_by' => 'integer',
            'updated_by' => 'integer',
            'last_used_at' => 'datetime',
            'last_tested_at' => 'datetime',
            'last_test_ok' => 'boolean',
        ];
    }

    /**
     * @return list<string>
     */
    public static function types(): array
    {
        return array_keys(self::FIELDS);
    }

    /**
     * Which payload fields hold a value (booleans only, never the values).
     *
     * @return array<string, bool>
     */
    public function fieldsSet(): array
    {
        $payload = is_array($this->payload) ? $this->payload : [];
        $set = [];
        foreach (array_keys(self::FIELDS[$this->type] ?? []) as $field) {
            $value = $payload[$field] ?? null;
            $set[$field] = $value !== null && $value !== '';
        }

        return $set;
    }
}
