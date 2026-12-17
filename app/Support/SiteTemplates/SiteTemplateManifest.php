<?php

declare(strict_types=1);

namespace App\Support\SiteTemplates;

use App\Support\Themes\SiteTheme;

/** The validated `template.json` of a website template package (contract 1). */
final class SiteTemplateManifest
{
    public const CATEGORIES = ['business', 'events', 'education', 'shop', 'church', 'services', 'personal'];

    public const CONTRACT = 1;

    /** The hub catalog sends at most this many screenshots per template. */
    public const MAX_SCREENSHOTS = 8;

    public const VERSION_PATTERN = '/^\d{4}\.(0[1-9]|1[0-2])\.\d{2}$/';

    private const KEYS = [
        'name', 'version', 'contract', 'title', 'description', 'category', 'screenshots', 'requires', 'widgets',
        'languages', 'theme', 'content',
    ];

    private const KEY_PATTERN = '/^[a-z0-9][a-z0-9_.\-]{0,80}$/';

    private const LOCALE_PATTERN = '/^[a-z]{2,3}(?:[_-][A-Za-z]{2,4})?$/';

    /**
     * @param  array<string, string>  $title
     * @param  array<string, string>  $description
     * @param  list<string>  $screenshots
     * @param  array{core: string, modules: array<string, string>}  $requires
     * @param  array<string, list<string>>  $widgets  Widget key to the theme keys (designs) the template uses.
     * @param  array{default: string, available: list<string>}  $languages
     * @param  array{zones: list<string>, tokens: array<string, string>, options: array<string, list<string>>, page_layouts: list<array{key: string, title: array<string, string>}>}  $theme
     * @param  array{home: string}  $content
     */
    private function __construct(
        public readonly string $name,
        public readonly string $version,
        public readonly int $contract,
        public readonly array $title,
        public readonly array $description,
        public readonly string $category,
        public readonly array $screenshots,
        public readonly array $requires,
        public readonly array $widgets,
        public readonly array $languages,
        public readonly array $theme,
        public readonly array $content,
    ) {
    }

    /** @throws SiteTemplateException */
    public static function fromFile(string $path): self
    {
        $json = is_file($path) ? file_get_contents($path) : false;
        if ($json === false) {
            throw self::invalid('template.json is missing');
        }
        $data = json_decode($json, true);
        if (! is_array($data) || array_is_list($data)) {
            throw self::invalid('template.json is not a JSON object');
        }

        try {
            return self::fromArray($data);
        } catch (\TypeError|\ValueError $e) {
            throw self::invalid('template.json has a malformed field');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws SiteTemplateException
     */
    public static function fromArray(array $data): self
    {
        $unknown = array_diff(array_keys($data), self::KEYS);
        if ($unknown !== []) {
            throw self::invalid('Unknown field: ' . implode(', ', $unknown));
        }

        $name = $data['name'] ?? null;
        if (! is_string($name) || preg_match(SiteTheme::NAME_PATTERN, $name) !== 1) {
            throw self::invalid('name is not a valid template name');
        }
        if (in_array($name, ['Default', 'Core'], true) || str_starts_with($name, 'Game')) {
            throw new SiteTemplateException('TEMPLATE_NAME_TAKEN', "The name {$name} is reserved");
        }

        $version = $data['version'] ?? null;
        if (! is_string($version) || preg_match(self::VERSION_PATTERN, $version) !== 1) {
            throw new SiteTemplateException('TEMPLATE_VERSION_FORMAT', 'version must look like 2026.12.01');
        }

        $contract = $data['contract'] ?? null;
        if (! is_int($contract)) {
            throw self::invalid('contract must be an integer');
        }
        if ($contract !== self::CONTRACT) {
            throw new SiteTemplateException('TEMPLATE_CONTRACT_UNSUPPORTED', "Contract {$contract} is not supported");
        }

        $category = $data['category'] ?? null;
        if (! is_string($category) || ! in_array($category, self::CATEGORIES, true)) {
            throw self::invalid('category is not one of the known categories');
        }

        $languages = self::languages($data['languages'] ?? null);

        $screenshots = $data['screenshots'] ?? null;
        if (! is_array($screenshots) || ! array_is_list($screenshots) || $screenshots === []) {
            throw self::invalid('screenshots must be a non-empty list');
        }
        if (count($screenshots) > self::MAX_SCREENSHOTS) {
            throw self::invalid('screenshots: at most ' . self::MAX_SCREENSHOTS . ' screenshots (the hub catalog shows no more)');
        }
        foreach ($screenshots as $shot) {
            if (! is_string($shot) || preg_match('#^screenshots/[A-Za-z0-9_\-]+\.webp$#', $shot) !== 1) {
                throw self::invalid('screenshots must be screenshots/<name>.webp');
            }
        }

        $home = $data['content']['home'] ?? null;
        if (! is_array($data['content'] ?? null) || ! is_string($home) || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $home) !== 1) {
            throw self::invalid('content.home must be a page slug');
        }

        return new self(
            $name,
            $version,
            $contract,
            self::localized($data['title'] ?? null, 'title'),
            self::localized($data['description'] ?? null, 'description'),
            $category,
            array_values($screenshots),
            self::requires($data['requires'] ?? null),
            self::widgets($data['widgets'] ?? null),
            $languages,
            self::theme($data['theme'] ?? []),
            ['home' => $home],
        );
    }

    /** @return array<string, string> */
    private static function localized(mixed $value, string $field): array
    {
        if (! is_array($value) || $value === [] || array_is_list($value)) {
            throw self::invalid("{$field} must map a language to text");
        }
        foreach ($value as $locale => $text) {
            if (! is_string($locale) || preg_match(self::LOCALE_PATTERN, $locale) !== 1 || ! is_string($text) || trim($text) === '') {
                throw self::invalid("{$field} must map a language to text");
            }
        }

        return $value;
    }

    /** @return array{core: string, modules: array<string, string>} */
    private static function requires(mixed $value): array
    {
        if (! is_array($value) || ! is_string($value['core'] ?? null) || ! is_array($value['modules'] ?? null)
            || array_diff(array_keys($value), ['core', 'modules']) !== []) {
            throw self::invalid('requires must hold core and modules');
        }
        foreach ($value['modules'] as $module => $constraint) {
            if (! is_string($module) || preg_match('/^[A-Z][A-Za-z0-9]{1,63}$/', $module) !== 1 || ! is_string($constraint) || $constraint === '') {
                throw self::invalid('requires.modules must map a module name to a constraint');
            }
        }

        return ['core' => $value['core'], 'modules' => $value['modules']];
    }

    /** @return array<string, list<string>> */
    private static function widgets(mixed $value): array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            throw self::invalid('widgets must map a widget key to its designs');
        }
        foreach ($value as $key => $designs) {
            if (! is_string($key) || preg_match(self::KEY_PATTERN, $key) !== 1 || ! is_array($designs) || ! array_is_list($designs) || $designs === []) {
                throw self::invalid('widgets must map a widget key to its designs');
            }
            foreach ($designs as $design) {
                if (! is_string($design) || preg_match(self::KEY_PATTERN, $design) !== 1) {
                    throw self::invalid('A design key is not valid');
                }
            }
        }

        return $value;
    }

    /** @return array{default: string, available: list<string>} */
    private static function languages(mixed $value): array
    {
        if (! is_array($value) || ! is_string($value['default'] ?? null) || ! is_array($value['available'] ?? null)
            || ! array_is_list($value['available'])) {
            throw self::invalid('languages must hold default and available');
        }
        foreach ($value['available'] as $locale) {
            if (! is_string($locale) || preg_match(self::LOCALE_PATTERN, $locale) !== 1) {
                throw self::invalid('A language code is not valid');
            }
        }
        if (! in_array($value['default'], $value['available'], true)) {
            throw self::invalid('The default language must be available');
        }

        return ['default' => $value['default'], 'available' => $value['available']];
    }

    /** @return array{zones: list<string>, tokens: array<string, string>, options: array<string, list<string>>, page_layouts: list<array{key: string, title: array<string, string>}>} */
    private static function theme(mixed $value): array
    {
        if (! is_array($value) || array_diff(array_keys($value), ['zones', 'tokens', 'options', 'page_layouts']) !== []) {
            throw self::invalid('theme is not valid');
        }
        $zones = $value['zones'] ?? [];
        $tokens = $value['tokens'] ?? [];
        $options = $value['options'] ?? [];
        $layouts = $value['page_layouts'] ?? [];
        if (! is_array($zones) || ! array_is_list($zones) || ! is_array($tokens) || ! is_array($options) || ! is_array($layouts) || ! array_is_list($layouts)) {
            throw self::invalid('theme is not valid');
        }
        foreach ($zones as $zone) {
            if (! is_string($zone) || preg_match(self::KEY_PATTERN, $zone) !== 1) {
                throw self::invalid('A theme zone is not valid');
            }
        }
        foreach ($tokens as $key => $token) {
            if (! is_string($key) || ! is_string($token)) {
                throw self::invalid('A theme token is not valid');
            }
        }
        foreach ($options as $key => $choices) {
            if (! is_string($key) || ! is_array($choices) || ! array_is_list($choices) || array_filter($choices, 'is_string') !== $choices) {
                throw self::invalid('A theme option is not valid');
            }
        }
        foreach ($layouts as $i => $layout) {
            if (! is_array($layout) || ! is_string($layout['key'] ?? null) || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $layout['key']) !== 1) {
                throw self::invalid('A page layout key is not valid');
            }
            $layouts[$i] = ['key' => $layout['key'], 'title' => self::localized($layout['title'] ?? null, 'page layout title')];
        }

        return ['zones' => $zones, 'tokens' => $tokens, 'options' => $options, 'page_layouts' => $layouts];
    }

    private static function invalid(string $message): SiteTemplateException
    {
        return new SiteTemplateException('TEMPLATE_MANIFEST_INVALID', $message);
    }
}
