<?php

declare(strict_types=1);

namespace App\Support\SiteTemplates;

use Illuminate\Support\Facades\Blade;
use ParseError;

/**
 * Lint for the Blade views of a website template. It is a portability check, not a sandbox: the iSPA signature is the
 * security boundary. The view is compiled with the Blade compiler and the PHP tokens of the result are scanned.
 */
final class BladeTokenLint
{
    public const CODE = 'TEMPLATE_BLADE_CODE';
    public const PATH = 'TEMPLATE_BLADE_PATH';
    public const VITE = 'TEMPLATE_BLADE_VITE';

    public const FUNCTIONS = [
        'config', '__', 'trans', 'route', 'url', 'asset', 'iSeo', 'lang', 'theme_option', 'theme_asset',
        'menu_navigate', 'request', 'app', 'str_replace', 'e', 'now',
    ];

    public const COMPONENTS = [
        'widget-slot', 'widget-view', 'main-menu', 'footer-menu', 'theme-styles', 'lazy-image', 'slot', 'form-generate',
    ];

    /** Components a template may use with literal attributes only (no bound `:attr`, no echo). */
    private const LITERAL_ONLY_COMPONENTS = ['form-generate'];

    /** The only configuration keys a template view may read, as `config('<key>')` with a literal key. */
    public const CONFIG_KEYS = ['ispa-cms.folder', 'ispa-cms.folder_name', 'app.name', 'app.url', 'app.locale'];

    /** Blade directives a template may use. Any other real directive is refused; the token scan still applies. */
    public const DIRECTIVES = [
        'if', 'elseif', 'else', 'endif', 'unless', 'endunless', 'isset', 'endisset', 'empty', 'endempty',
        'foreach', 'endforeach', 'forelse', 'endforelse', 'for', 'endfor', 'while', 'endwhile', 'section',
        'endsection', 'show', 'yield', 'extends', 'include', 'includeif', 'includewhen', 'stack', 'push', 'endpush',
        'prepend', 'endprepend', 'once', 'endonce', 'csrf', 'method', 'class', 'style', 'selected', 'checked',
        'disabled', 'required', 'readonly', 'continue', 'break', 'vite', 'props', 'aware', 'verbatim',
        'endverbatim', 'production', 'endproduction', 'env', 'endenv', 'auth', 'endauth', 'guest', 'endguest',
        'switch', 'case', 'default', 'endswitch',
    ];

    /** Methods a template may call, as `name => object shape`; any other `->name(` is refused. */
    private const METHODS = ['routeIs' => 'request', 'getLocale' => 'app'];

    /** Pure getters on view data, allowed on any object. */
    private const GETTERS = ['isNotEmpty', 'isEmpty'];

    public const VITE_ENTRIES = ['resources/css/app.css', 'resources/js/app.js'];

    /** Text the Blade compiler itself emits at the end of @include and @extends. */
    private const COMPILER_BOILERPLATE = "array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1])";

    private const VIEW_DIRECTIVES = 'include|includeIf|includeWhen|includeUnless|includeFirst|extends|each|component|componentFirst';

    /** @return list<string> */
    public static function check(string $bladeSource): array
    {
        $codes = [];
        $source = preg_replace('/\{\{--.*?--\}\}/s', '', $bladeSource) ?? '';

        // Raw PHP and directives that run code.
        if (preg_match('/<\?|(?<![\w@])@(?:php|endphp|inject|use|eval)\b|\$__/i', $source)) {
            $codes[self::CODE] = true;
        }

        // Only the listed directives. Unknown names written as plain text (for example CSS @media) are left alone.
        if (preg_match_all('/(?<![\w@])@(\w+)(\()?/', $source, $names)) {
            $compiler = Blade::getFacadeRoot();
            foreach ($names[1] as $n => $name) {
                $lower = strtolower($name);
                if (in_array($lower, self::DIRECTIVES, true)) {
                    continue;
                }
                // A real directive, or an unknown name called like one (@livewire(...)), is refused. Plain
                // text such as a CSS at-rule written with a space (@media (...)) is not a call.
                $real = $names[2][$n] === '('
                    || isset($compiler->getCustomDirectives()[$name])
                    || method_exists($compiler, 'compile' . ucfirst($name));
                if ($real) {
                    $codes[self::CODE] = true;
                }
            }
        }

        // View names: literal, one level of namespace, no path.
        if (preg_match_all('/(?<![\w@])@(?:' . self::VIEW_DIRECTIVES . ')\s*\(/i', $source, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as [$text, $offset]) {
                $rest = substr($source, $offset + strlen($text));
                if (! preg_match(self::viewNamePattern(), $rest)) {
                    $codes[self::PATH] = true;
                }
            }
        }

        // @vite names only the two Core entries.
        if (preg_match_all('/(?<![\w@])@vite\s*\(/i', $source, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as [$text, $offset]) {
                $rest = substr($source, $offset + strlen($text));
                if (! preg_match('/^\s*(\[[^\]]*\]|\'[^\']*\'|"[^"]*")\s*\)/', $rest, $arg)
                    || ! preg_match('/^[\s\[\],\'"\w\/.\-]*$/', $arg[1])) {
                    $codes[self::VITE] = true;
                    continue;
                }
                preg_match_all('/[\'"]([^\'"]*)[\'"]/', $arg[1], $entries);
                foreach ($entries[1] as $entry) {
                    if (! in_array($entry, self::VITE_ENTRIES, true)) {
                        $codes[self::VITE] = true;
                    }
                }
            }
            $source = (string) preg_replace('/(?<![\w@])@vite\s*\((?:\[[^\]]*\]|\'[^\']*\'|"[^"]*")\s*\)/i', '', $source);
        }

        // Components: only the allowed names; their bound attributes are linted as echoes.
        $source = self::stripComponents($source, $codes);

        try {
            $compiled = Blade::compileString($source);
        } catch (\Throwable) {
            $codes[self::CODE] = true;
            $compiled = '';
        }
        $compiled = str_replace(', ' . self::COMPILER_BOILERPLATE . ')->render();', ');', $compiled);

        if ($compiled !== '' && self::scanTokens($compiled)) {
            $codes[self::CODE] = true;
        }

        $order = [self::CODE, self::PATH, self::VITE];

        return array_values(array_filter($order, static fn (string $c): bool => isset($codes[$c])));
    }

    private static function viewNamePattern(): string
    {
        $literal = "'[A-Za-z0-9_\\-:]+(?:\\.[A-Za-z0-9_\\-]+)*'";
        $prefixed = "config\\('ispa-cms\\.folder'\\)\\s*\\.\\s*'[A-Za-z0-9_\\-]+(?:\\.[A-Za-z0-9_\\-]+)*'";

        return '/^\s*(?:' . $literal . '|' . $prefixed . ')\s*[,)]/';
    }

    /** @param array<string, bool> $codes */
    private static function stripComponents(string $source, array &$codes): string
    {
        $tag = '/<(\/?)x-([A-Za-z0-9_.:\-]+)((?:\s+(?:"[^"]*"|\'[^\']*\'|[^>"\'])*)?)\/?>/s';

        return (string) preg_replace_callback($tag, static function (array $m) use (&$codes): string {
            $name = $m[2];
            if ($m[1] === '/') {
                return '';
            }
            if (! in_array($name, self::COMPONENTS, true) && ! str_starts_with($name, 'slot:')) {
                $codes[self::CODE] = true;

                return '';
            }
            if (in_array($name, self::LITERAL_ONLY_COMPONENTS, true)
                && preg_match('/\s:[\w.\-:]+\s*=|\{\{|\{!!|@/', $m[3]) === 1) {
                $codes[self::CODE] = true;

                return '';
            }
            $echoes = '';
            if (preg_match_all('/\s:[\w.\-:]+\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/', $m[3], $bound, PREG_SET_ORDER)) {
                foreach ($bound as $b) {
                    $expr = $b[1] !== '' ? $b[1] : ($b[2] ?? '');
                    $echoes .= '{{ ' . $expr . ' }}';
                }
            }
            if (preg_match_all('/\{\{(.*?)\}\}|\{!!(.*?)!!\}/s', $m[3], $inline, PREG_SET_ORDER)) {
                foreach ($inline as $i) {
                    $echoes .= '{{ ' . ($i[1] !== '' ? $i[1] : ($i[2] ?? '')) . ' }}';
                }
            }

            return $echoes;
        }, $source);
    }

    /** True when the compiled PHP does something a template may not. */
    private static function scanTokens(string $compiled): bool
    {
        try {
            $tokens = token_get_all($compiled, TOKEN_PARSE);
        } catch (ParseError) {
            return true;
        }

        $kept = [];
        foreach ($tokens as $token) {
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML], true)) {
                continue;
            }
            $kept[] = $token;
        }

        $refused = [T_NEW, T_EVAL, T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE, T_DOUBLE_COLON, T_EXIT,
            T_FUNCTION, T_FN, T_CLASS, T_NAMESPACE, T_USE, T_GLOBAL, T_HALT_COMPILER];

        $count = count($kept);
        for ($i = 0; $i < $count; $i++) {
            $token = $kept[$i];
            if ($token === '`') {
                return true;
            }
            if (! is_array($token)) {
                if ($token === '(' && $i > 0) {
                    $prev = $kept[$i - 1];
                    // Calling the result of an expression: ('f')(), 'f'(), $a['f'](), $x->{'m'}(), $f().
                    if (in_array($prev, [')', ']', '}'], true)
                        || (is_array($prev) && in_array($prev[0], [T_CONSTANT_ENCAPSED_STRING, T_VARIABLE], true))) {
                        return true;
                    }
                }
                continue;
            }
            [$id, $text] = $token;
            if (in_array($id, $refused, true)) {
                return true;
            }
            if (in_array($id, [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE], true)) {
                return true;
            }
            if ($id !== T_STRING || ($kept[$i + 1] ?? null) !== '(') {
                continue;
            }
            $prev = $kept[$i - 1] ?? null;
            if (is_array($prev) && in_array($prev[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)) {
                // The view factory's own calls are emitted by the compiler; `$__` is refused in the source.
                $owner = $kept[$i - 2] ?? null;
                if (is_array($owner) && $owner[0] === T_VARIABLE && $owner[1] === '$__env') {
                    continue;
                }
                if (in_array($text, self::GETTERS, true)) {
                    continue;
                }
                $shape = self::METHODS[$text] ?? null;
                if ($shape === null || $kept[$i - 2] !== ')' || $kept[$i - 3] !== '('
                    || ! is_array($kept[$i - 4] ?? null) || $kept[$i - 4][1] !== $shape) {
                    return true;
                }
                continue;
            }
            if (! in_array($text, self::FUNCTIONS, true)) {
                return true;
            }
            if ($text === 'config') {
                // Only config('<key>') with a literal key from the allowlist: no default, no other key (no secrets).
                $key = $kept[$i + 2] ?? null;
                if (! is_array($key) || $key[0] !== T_CONSTANT_ENCAPSED_STRING || ($kept[$i + 3] ?? null) !== ')'
                    || ! in_array(substr($key[1], 1, -1), self::CONFIG_KEYS, true)) {
                    return true;
                }
            }
            if ($text === 'now') {
                // Only now()->year (a footer copyright year): no other property, no call on the date.
                $property = $kept[$i + 4] ?? null;
                if (($kept[$i + 2] ?? null) !== ')' || ! is_array($kept[$i + 3] ?? null) || $kept[$i + 3][0] !== T_OBJECT_OPERATOR
                    || ! is_array($property) || $property[0] !== T_STRING || $property[1] !== 'year' || ($kept[$i + 5] ?? null) === '(') {
                    return true;
                }
            }
            if (in_array($text, ['request', 'app'], true)) {
                // Only request()->routeIs(...) and app()->getLocale().
                $method = $kept[$i + 4] ?? null;
                if (($kept[$i + 2] ?? null) !== ')' || ! is_array($kept[$i + 3] ?? null) || $kept[$i + 3][0] !== T_OBJECT_OPERATOR
                    || ! is_array($method) || ($method[1] !== ($text === 'request' ? 'routeIs' : 'getLocale'))) {
                    return true;
                }
            }
        }

        return false;
    }
}
