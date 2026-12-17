<?php

declare(strict_types=1);

namespace App\Support\SiteTemplates;

use App\Support\Themes\SiteTheme;
use InvalidArgumentException;

/**
 * Downloaded website templates and the active one, kept in `storage/app/runtime-templates/`:
 *
 * - `active.json`: `{"template", "version", "previous": {"template", "version"}|null, "state_hash"}`; `previous` may be
 *   {@see self::NONE} (the site's look before its first template)
 * - `<Name>/<version>/`: the unpacked package without `frontend-build/` (its CSS is published under
 *   `public/runtime-assets/templates/<Name>/<version>/`).
 *
 * Only {@see SiteTheme::current()} reads the active state for rendering; everything else asks SiteTheme. Plain file
 * functions only, so the state is readable before the database or the cache.
 */
final class RuntimeTemplates
{
    public const ACTIVE_FILE = 'active.json';

    /**
     * The `previous` of a site's first template: no template, the site's original look. `Default` is a reserved name
     * (no template can take it) and `none` is not a version, so this pair never names a downloaded template. It is
     * valid only as `previous`, never as the active template.
     */
    public const NONE = ['template' => 'Default', 'version' => 'none'];

    /** A template version folder: CalVer, or `dev` for a local build of a template under development. */
    public const VERSION_PATTERN = '/^(?:\d{4}\.(?:0[1-9]|1[0-2])\.\d{2}|dev)$/';

    private static ?string $rootOverride = null;

    /** @var array<string, mixed>|null the state active() answers while {@see self::pretending()} runs */
    private static ?array $pretend = null;

    /** True while {@see self::pretending()} runs (its state may be null: no template). */
    private static bool $pretending = false;

    public static function root(): string
    {
        return self::$rootOverride ?? storage_path('app/runtime-templates');
    }

    /** Points the state at another folder (tests); null restores storage/app/runtime-templates. */
    public static function useRoot(?string $path): void
    {
        self::$rootOverride = $path;
        SiteTheme::forgetActiveStat();
    }

    public static function activeFile(): string
    {
        return self::root() . '/' . self::ACTIVE_FILE;
    }

    /**
     * The active state, or null when no template is active.
     *
     * @return array{template: string, version: string, previous: array{template: string, version: string}|null, state_hash: ?string}|null
     *
     * @throws SiteTemplateException TEMPLATE_STATE_INVALID when active.json exists but cannot be used
     */
    public static function active(): ?array
    {
        if (self::$pretending) {
            return self::$pretend === null ? null : self::validate(self::$pretend);
        }
        $file = self::activeFile();
        if (! is_file($file)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($file), true);
        if (! is_array($data)) {
            throw new SiteTemplateException('TEMPLATE_STATE_INVALID', 'active.json is not a JSON object');
        }

        return self::validate($data);
    }

    /**
     * Write the active state atomically (temp file and rename), or remove it when $state is null.
     *
     * @param  array<string, mixed>|null  $state
     *
     * @throws SiteTemplateException TEMPLATE_STATE_INVALID
     */
    public static function writeActive(?array $state): void
    {
        SiteTheme::forgetActiveStat();
        try {
            self::write($state);
        } finally {
            SiteTheme::forgetActiveStat();
        }
    }

    /** @param  array<string, mixed>|null  $state */
    private static function write(?array $state): void
    {
        $file = self::activeFile();
        if ($state === null) {
            if (is_file($file)) {
                @unlink($file);
            }

            return;
        }

        $json = json_encode(self::validate($state), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        $root = self::root();
        if (! is_dir($root) && ! @mkdir($root, 0755, true) && ! is_dir($root)) {
            throw new SiteTemplateException('TEMPLATE_STATE_INVALID', 'cannot create the runtime templates folder');
        }
        $temp = $root . '/.' . self::ACTIVE_FILE . '.' . bin2hex(random_bytes(6));
        if (@file_put_contents($temp, $json) === false || ! @rename($temp, $file)) {
            @unlink($temp);
            throw new SiteTemplateException('TEMPLATE_STATE_INVALID', 'cannot write active.json');
        }
    }

    /**
     * Run $callback as if active.json held $state, without writing it. The template switcher uses it inside its
     * transaction, so the services it calls (theme zones, layout option labels) already see the template being used
     * while active.json still names the old one.
     *
     * @template T
     *
     * @param  array<string, mixed>|null  $state  null: as if no template were active
     * @param  callable(): T  $callback
     * @return T
     */
    public static function pretending(?array $state, callable $callback): mixed
    {
        $saved = [self::$pretend, self::$pretending];
        self::$pretend = $state === null ? null : self::validate($state);
        self::$pretending = true;
        try {
            return $callback();
        } finally {
            [self::$pretend, self::$pretending] = $saved;
        }
    }

    /** A key part that changes while {@see self::pretending()} runs (empty otherwise), for caches of the active state. */
    public static function pretendKey(): string
    {
        if (! self::$pretending) {
            return '';
        }

        return self::$pretend === null ? 'pretend:none' : 'pretend:' . self::$pretend['template'] . '@' . self::$pretend['version'];
    }

    /** True for the reserved "no template" pair ({@see self::NONE}). */
    public static function isNone(?array $pair): bool
    {
        return is_array($pair) && ($pair['template'] ?? null) === self::NONE['template'] && ($pair['version'] ?? null) === self::NONE['version'];
    }

    public static function versionDir(string $name, string $version): string
    {
        if (preg_match(SiteTheme::NAME_PATTERN, $name) !== 1 || preg_match(self::VERSION_PATTERN, $version) !== 1) {
            throw new InvalidArgumentException('Template name or version is not valid.');
        }

        return self::root() . '/' . $name . '/' . $version;
    }

    /**
     * Downloaded templates and their versions, both sorted.
     *
     * @return array<string, list<string>>
     */
    public static function installed(): array
    {
        $root = self::root();
        $installed = [];
        foreach (is_dir($root) ? (@scandir($root) ?: []) : [] as $name) {
            if (preg_match(SiteTheme::NAME_PATTERN, $name) !== 1 || is_link("{$root}/{$name}") || ! is_dir("{$root}/{$name}")) {
                continue;
            }
            $versions = [];
            foreach (@scandir("{$root}/{$name}") ?: [] as $version) {
                if (preg_match(self::VERSION_PATTERN, $version) === 1 && ! is_link("{$root}/{$name}/{$version}") && is_dir("{$root}/{$name}/{$version}")) {
                    $versions[] = $version;
                }
            }
            if ($versions !== []) {
                sort($versions, SORT_STRING);
                $installed[$name] = $versions;
            }
        }
        ksort($installed, SORT_STRING);

        return $installed;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{template: string, version: string, previous: array{template: string, version: string}|null, state_hash: ?string}
     */
    private static function validate(array $data): array
    {
        $previous = $data['previous'] ?? null;
        $hash = $data['state_hash'] ?? null;
        if (! self::validPair($data)
            || ($previous !== null && (! is_array($previous) || (! self::validPair($previous) && ! self::isNone($previous))))
            || ($hash !== null && ! is_string($hash))) {
            throw new SiteTemplateException('TEMPLATE_STATE_INVALID', 'active.json does not name a valid template and version');
        }

        return [
            'template' => $data['template'],
            'version' => $data['version'],
            'previous' => $previous === null ? null : ['template' => $previous['template'], 'version' => $previous['version']],
            'state_hash' => $hash,
        ];
    }

    /** @param array<string, mixed> $pair */
    private static function validPair(array $pair): bool
    {
        return is_string($pair['template'] ?? null) && preg_match(SiteTheme::NAME_PATTERN, $pair['template']) === 1
            && is_string($pair['version'] ?? null) && preg_match(self::VERSION_PATTERN, $pair['version']) === 1;
    }
}
