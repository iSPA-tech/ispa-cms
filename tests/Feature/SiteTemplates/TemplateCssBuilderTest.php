<?php

declare(strict_types=1);

use App\Support\SiteTemplates\SiteTemplateException;
use App\Support\SiteTemplates\TemplateCssBuilder;
use Cms\Core\Services\Modules\Packages\FrontendBuilder;
use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

uses(TestCase::class);

const TCB_THEME_KEY = 'site-templates/Sample/theme/dev/theme.css';
const TCB_DESIGNS_KEY = 'site-templates/Sample/theme/dev/designs.css';

/** A temp root holding `site-templates/Sample` with one view and one design. */
function tcbRoot(): string
{
    $root = sys_get_temp_dir() . '/tcb-' . bin2hex(random_bytes(6));
    $dir = $root . '/site-templates/Sample';
    mkdir($dir . '/theme/views', 0775, true);
    mkdir($dir . '/widgets/designs', 0775, true);
    file_put_contents($dir . '/theme/views/page.blade.php', '<div class="p-3 text-center">{{ __("x") }}</div>');
    file_put_contents($dir . '/widgets/designs/x.html', '<section class="bg-rose-600 p-3">Sample</section>');

    return $root;
}

/** A working folder with the files FrontendBuilder checks, and a fake pnpm that runs the given shell body. */
function tcbFake(string $root, string $body): FrontendBuilder
{
    mkdir($root . '/work/node_modules/vite', 0775, true);
    file_put_contents($root . '/work/vite.theme.config.mjs', '');
    file_put_contents($root . '/pnpm', "#!/bin/sh\nO=\"\$ISPA_MODULE_OUT_DIR\"\nmkdir -p \"\$O/assets\"\n" . $body);
    chmod($root . '/pnpm', 0755);

    return new FrontendBuilder($root . '/pnpm', $root . '/work');
}

function tcbManifest(array $keys = [TCB_THEME_KEY => 'assets/theme-a1.css', TCB_DESIGNS_KEY => 'assets/designs-b2.css']): string
{
    $manifest = [];
    foreach ($keys as $key => $file) {
        $manifest[$key] = ['file' => $file, 'src' => $key, 'isEntry' => true];
    }

    return json_encode($manifest, JSON_UNESCAPED_SLASHES);
}

/** Shell body that writes a well-formed build, plus extra lines. */
function tcbGoodBody(string $extra = ''): string
{
    return "echo '.a{color:red}' > \"\$O/assets/theme-a1.css\"\necho '.b{color:blue}' > \"\$O/assets/designs-b2.css\"\n"
        . $extra . "cat > \"\$O/manifest.json\" <<'JSON'\n" . tcbManifest() . "\nJSON\n";
}

function tcbRun(string $root, string $body): array
{
    return (new TemplateCssBuilder(tcbFake($root, $body)))->build($root . '/site-templates/Sample');
}

function tcbRefusal(string $root, string $body): ?string
{
    try {
        tcbRun($root, $body);
    } catch (SiteTemplateException $e) {
        return $e->code() . ' ' . $e->getMessage();
    }

    return null;
}

afterEach(function () {
    foreach (glob(sys_get_temp_dir() . '/tcb-*') ?: [] as $dir) {
        (new Filesystem())->deleteDirectory($dir);
    }
});

it('returns the manifest and one theme and one designs stylesheet under the expected keys', function () {
    $root = tcbRoot();
    $out = tcbRun($root, tcbGoodBody());

    expect(array_keys($out))->toBe(['assets/designs-b2.css', 'assets/theme-a1.css', 'manifest.json']);
    $manifest = json_decode($out['manifest.json'], true);
    expect(array_keys($manifest))->toContain(TCB_THEME_KEY)->toContain(TCB_DESIGNS_KEY);
});

it('removes the generated entry files after the build', function () {
    $root = tcbRoot();
    tcbRun($root, tcbGoodBody());

    expect(is_dir($root . '/site-templates/Sample/theme/dev'))->toBeFalse();
});

it('builds theme.css as the full Default site stylesheet plus the template sources, and designs.css from the designs only', function () {
    $root = tcbRoot();
    // The fake build copies the generated entries into the output, so the test can read them.
    $body = "cp \"\$ISPA_TEMPLATE_DIR/theme/dev/theme.css\" \"\$O/assets/theme-a1.css\"\n"
        . "cp \"\$ISPA_TEMPLATE_DIR/theme/dev/designs.css\" \"\$O/assets/designs-b2.css\"\n"
        . "echo \"\$VITE_TEMPLATE_FOLDER\" > \"\$O/assets/folder.css\"\n"
        . "cat > \"\$O/manifest.json\" <<'JSON'\n" . tcbManifest() . "\nJSON\n";
    $out = tcbRun($root, $body);

    $dev = $root . '/site-templates/Sample/theme/dev';
    mkdir($dev, 0775, true);
    $imports = static function (string $css): array {
        preg_match_all('/@import "([^"]+)";/', $css, $m);

        return $m[1];
    };
    $theme = $out['assets/theme-a1.css'];
    $designs = $out['assets/designs-b2.css'];

    [$siteCss, $tokens] = $imports($theme);
    expect(realpath($dev . '/' . $siteCss))->toBe(realpath(base_path('projects/Default/dev/theme.css')))
        ->and(realpath($dev . '/' . $tokens))->toBe(realpath(base_path('resources/css/site-tokens.css')))
        ->and($theme)->toContain('@source "../views/**/*.blade.php";')->toContain('@source "../../widgets/designs/*.html";')
        ->not->toContain('source(none)');

    expect(realpath($dev . '/' . $imports($designs)[0]))->toBe(realpath(base_path('resources/css/site-tokens.css')))
        ->and($designs)->toContain('source(none)')->toContain('@source "../../widgets/designs/*.html";')->not->toContain('../views/');
    expect(trim($out['assets/folder.css']))->toBe('Default');
});

it('refuses a source map', function () {
    $root = tcbRoot();

    expect(tcbRefusal($root, tcbGoodBody("echo '{}' > \"\$O/assets/theme-a1.css.map\"\n")))
        ->toStartWith('TEMPLATE_CSS_BUILD')->toContain('.map');
    expect(is_dir($root . '/site-templates/Sample/theme/dev'))->toBeFalse();
});

it('refuses an absolute path of the builder in the output', function () {
    $root = tcbRoot();

    expect(tcbRefusal($root, tcbGoodBody("echo '/* {$root}/work/secret */' >> \"\$O/assets/theme-a1.css\"\n")))
        ->toStartWith('TEMPLATE_CSS_BUILD')->toContain('absolute path');
});

it('refuses a javascript file and a manifest without both entries', function () {
    expect(tcbRefusal(tcbRoot(), tcbGoodBody("echo 'x' > \"\$O/assets/a.js\"\n")))->toStartWith('TEMPLATE_CSS_BUILD');

    $body = "echo '.a{}' > \"\$O/assets/theme-a1.css\"\ncat > \"\$O/manifest.json\" <<'JSON'\n"
        . tcbManifest([TCB_THEME_KEY => 'assets/theme-a1.css']) . "\nJSON\n";
    expect(tcbRefusal(tcbRoot(), $body))->toStartWith('TEMPLATE_CSS_BUILD')->toContain('designs.css');
});

it('refuses a missing template folder and missing tools', function () {
    $root = tcbRoot();
    expect(fn () => (new TemplateCssBuilder(tcbFake($root, '')))->build($root . '/nothing'))
        ->toThrow(SiteTemplateException::class);

    $missing = new TemplateCssBuilder(new FrontendBuilder('/nonexistent/pnpm', $root . '/work'));
    expect(fn () => $missing->build($root . '/site-templates/Sample'))->toThrow(SiteTemplateException::class, 'pnpm');
});

/** Why the real build cannot run here, or null when it can. */
function tcbSkipReason(): ?string
{
    if ((new ExecutableFinder())->find('pnpm') === null) {
        return 'pnpm is not on PATH.';
    }

    return is_dir(dirname(__DIR__, 3) . '/node_modules/vite') && is_dir(dirname(__DIR__, 3) . '/node_modules/tailwindcss') ? null : 'node_modules is missing; run pnpm install.';
}

/** Byte offset of the last rule for $selector across sheets loaded in order, as [sheet index, offset]; null when absent. */
function tcbLastRule(array $sheets, string $selector): ?array
{
    $found = null;
    foreach ($sheets as $index => $css) {
        $at = strrpos($css, $selector . '{');
        if ($at !== false) {
            $found = [$index, $at];
        }
    }

    return $found;
}

/**
 * Which of two !important utilities in the same cascade layer wins where both apply (desktop): the later rule in the
 * order the sheets load.
 */
function tcbWinner(array $sheets, string $base, string $variant): ?string
{
    $a = tcbLastRule($sheets, $base);
    $b = tcbLastRule($sheets, $variant);
    if ($a === null || $b === null) {
        return $a === null ? ($b === null ? null : $variant) : $base;
    }

    return $b > $a ? $variant : $base;
}

it('keeps responsive variants of Core views and template views when the template stylesheets load after Core', function () {
    $root = tcbRoot();
    $dir = $root . '/site-templates/Sample';
    // A Core or module view the template does not override (found by automatic detection from the folder that holds
    // site-templates, as in Core's own build), a template header and a design that uses the base classes alone.
    mkdir($root . '/cms/Content/resources/views/pages', 0775, true);
    file_put_contents($root . '/cms/Content/resources/views/pages/news.blade.php', '<nav class="hidden lg:flex"></nav><div class="grid grid-cols-1 lg:grid-cols-3"></div>');
    file_put_contents($dir . '/theme/views/header.blade.php', '<ul class="flex lg:hidden"></ul>');
    file_put_contents($dir . '/widgets/designs/x.html', '<section class="flex hidden grid grid-cols-1 bg-site-primary-900 text-site-ink-700 p-3">Sample</section>');
    symlink(dirname(__DIR__, 3) . '/node_modules', $root . '/node_modules');

    $out = (new TemplateCssBuilder())->build($dir);
    $manifest = json_decode($out['manifest.json'], true);
    $theme = $out[$manifest[TCB_THEME_KEY]['file']];
    $designs = $out[$manifest[TCB_DESIGNS_KEY]['file']];

    // A Core site CSS built in one pass: base rules first, then the variants.
    $core = '.hidden{display:none!important}.grid-cols-1{grid-template-columns:repeat(1,minmax(0,1fr))!important}'
        . '.flex{display:flex!important}@media (width>=64rem){.lg\\:flex{display:flex!important}.lg\\:grid-cols-3{grid-template-columns:repeat(3,minmax(0,1fr))!important}.lg\\:hidden{display:none!important}}';

    // Without the full theme.css, a design stylesheet after Core turns Core's desktop layout off.
    expect(tcbWinner([$core, $designs], '.grid-cols-1', '.lg\\:grid-cols-3'))->toBe('.grid-cols-1');

    // As the site loads them: Core, the designs.css of another template in use, then the active theme.css last.
    $page = [$core, $designs, $theme];
    expect(tcbWinner($page, '.hidden', '.lg\\:flex'))->toBe('.lg\\:flex')
        ->and(tcbWinner($page, '.grid-cols-1', '.lg\\:grid-cols-3'))->toBe('.lg\\:grid-cols-3')
        ->and(tcbWinner($page, '.flex', '.lg\\:hidden'))->toBe('.lg\\:hidden');

    // theme.css is the full site stylesheet: preflight, the design and palette classes, important utilities.
    expect($theme)->toContain('box-sizing:border-box')->toContain('.bg-site-primary-900{')->toContain('.p-3{')->toContain('!important');
    // designs.css carries the designs only, without preflight.
    expect($designs)->toContain('.bg-site-primary-900{')->toContain('var(--site-color-primary-900')->toContain('.text-site-ink-700{')
        ->not->toContain('box-sizing:border-box')->not->toContain('.lg\\:grid-cols-3');
    expect(array_filter(array_keys($out), static fn (string $f): bool => str_ends_with($f, '.map')))->toBe([]);
})->skip(fn () => tcbSkipReason() !== null, (string) tcbSkipReason());
