<?php

declare(strict_types=1);

use App\Support\SiteTemplates\BladeTokenLint;
use App\Support\SiteTemplates\LangFileLint;
use App\Support\SiteTemplates\SiteTemplateAudit;
use App\Support\SiteTemplates\SiteTemplateException;
use App\Support\SiteTemplates\SiteTemplateManifest;
use Illuminate\Filesystem\Filesystem;
use Tests\TestCase;

uses(TestCase::class);

/** @var list<string> */
$GLOBALS['siteTemplateTestDirs'] = [];

function validTemplateCopy(): string
{
    $dir = sys_get_temp_dir() . '/site-template-' . bin2hex(random_bytes(6));
    $GLOBALS['siteTemplateTestDirs'][] = $dir;
    (new Filesystem())->copyDirectory(dirname(__DIR__, 2) . '/Fixtures/site-templates/Valid', $dir);

    return $dir;
}

function auditCodes(string $dir): array
{
    return array_values(array_unique(array_column(SiteTemplateAudit::check($dir), 'code')));
}

function editManifest(string $dir, callable $change): void
{
    $data = json_decode((string) file_get_contents($dir . '/template.json'), true);
    $data = $change($data);
    file_put_contents($dir . '/template.json', json_encode($data, JSON_UNESCAPED_UNICODE));
}

afterEach(function (): void {
    foreach ($GLOBALS['siteTemplateTestDirs'] as $dir) {
        (new Filesystem())->deleteDirectory($dir);
    }
    $GLOBALS['siteTemplateTestDirs'] = [];
});

it('accepts the valid fixture', function (): void {
    expect(SiteTemplateAudit::check(validTemplateCopy()))->toBe([]);
});

it('reads the manifest', function (): void {
    $manifest = SiteTemplateManifest::fromFile(validTemplateCopy() . '/template.json');

    expect($manifest->name)->toBe('SampleTemplate')
        ->and($manifest->languages['default'])->toBe('vi')
        ->and($manifest->content['home'])->toBe('trang-chu')
        ->and(SiteTemplateManifest::CATEGORIES)->toContain('events');
});

it('refuses Blade code in a view', function (string $source, string $code): void {
    $dir = validTemplateCopy();
    file_put_contents($dir . '/theme/views/components/header.blade.php', $source);

    expect(SiteTemplateAudit::check($dir))->toBe([['code' => $code, 'path' => 'theme/views/components/header.blade.php']]);
})->with([
    'php directive' => ["@php \$x = 1; @endphp", 'TEMPLATE_BLADE_CODE'],
    'function call' => ["{{ file_get_contents(base_path('.env')) }}", 'TEMPLATE_BLADE_CODE'],
    'inject' => ["@inject('x', 'App\\\\X')", 'TEMPLATE_BLADE_CODE'],
    'dynamic component' => ['<x-dynamic-component :component="$c" />', 'TEMPLATE_BLADE_CODE'],
    'unknown component' => ['<x-other-thing />', 'TEMPLATE_BLADE_CODE'],
    'static call' => ['{{ \App\X::y() }}', 'TEMPLATE_BLADE_CODE'],
    'new' => ['{{ new Foo() }}', 'TEMPLATE_BLADE_CODE'],
    'bound attribute call' => ['<x-main-menu :a="system(\'x\')" />', 'TEMPLATE_BLADE_CODE'],
    'callable parenthesised string' => ["{{ ('system')('id') }}", 'TEMPLATE_BLADE_CODE'],
    'callable string' => ["{{ 'system'('id') }}", 'TEMPLATE_BLADE_CODE'],
    'callable array item' => ["{{ \$a['f']('id') }}", 'TEMPLATE_BLADE_CODE'],
    'dynamic method name' => ["{{ \$x->{'m'}() }}", 'TEMPLATE_BLADE_CODE'],
    'method call' => ['{{ $page->delete() }}', 'TEMPLATE_BLADE_CODE'],
    'wrong owner for routeIs' => ["{{ \$x->routeIs('a') }}", 'TEMPLATE_BLADE_CODE'],
    'view factory by hand' => ["{{ \$__env->make('x') }}", 'TEMPLATE_BLADE_CODE'],
    'unknown directive' => ['@livewire("x")', 'TEMPLATE_BLADE_CODE'],
    'lang directive' => ["@lang('x')", 'TEMPLATE_BLADE_CODE'],
    'upper case path view' => ["@INCLUDE('../x')", 'TEMPLATE_BLADE_PATH'],
    'mixed case dynamic view' => ['@Include($n)', 'TEMPLATE_BLADE_PATH'],
    'upper case vite' => ["@VITE(['x.css'])", 'TEMPLATE_BLADE_VITE'],
    'dynamic view' => ['@include($name)', 'TEMPLATE_BLADE_PATH'],
    'path view' => ["@include('../x')", 'TEMPLATE_BLADE_PATH'],
    'slash view' => ["@include('a/b')", 'TEMPLATE_BLADE_PATH'],
    'vite elsewhere' => ["@vite(['x.css'])", 'TEMPLATE_BLADE_VITE'],
    'call on now' => ['{{ now()->addDay() }}', 'TEMPLATE_BLADE_CODE'],
    'other property of now' => ['{{ now()->timezone }}', 'TEMPLATE_BLADE_CODE'],
    'bare now' => ['{{ now() }}', 'TEMPLATE_BLADE_CODE'],
    'call on the year' => ['{{ now()->year() }}', 'TEMPLATE_BLADE_CODE'],
    'config secret key' => ["{{ config('app.key') }}", 'TEMPLATE_BLADE_CODE'],
    'config database password' => ["{{ config('database.connections.mysql.password') }}", 'TEMPLATE_BLADE_CODE'],
    'config key from a variable' => ['{{ config($key) }}', 'TEMPLATE_BLADE_CODE'],
    'config with a default' => ["{{ config('app.name', 'x') }}", 'TEMPLATE_BLADE_CODE'],
    'config without a key' => ['{{ config()->get(\'app.key\') }}', 'TEMPLATE_BLADE_CODE'],
    'form with a bound attribute' => ['<x-form-generate :form="$name" />', 'TEMPLATE_BLADE_CODE'],
    'form with an echo' => ['<x-form-generate form="{{ $name }}" />', 'TEMPLATE_BLADE_CODE'],
]);

it('accepts the allowed Blade calls', function (string $source): void {
    expect(BladeTokenLint::check($source))->toBe([]);
})->with([
    ["{{ __('theme::x') }}"],
    ["{{ theme_option('container') }}"],
    ["@include(config('ispa-cms.folder') . 'components.header')"],
    ["@extends(config('ispa-cms.folder') . 'layout.index')"],
    ["@foreach (\$items as \$i) {{ \$i['a'] }} @if (\$loop->first) x @endif @endforeach"],
    ["@if (request()->routeIs('home')) a @endif"],
    ['<x-widget-slot slot-key="a"></x-widget-slot><x-lazy-image :src="asset(\'a.png\')" />'],
    ["@vite(['resources/css/app.css', 'resources/js/app.js'])"],
    ['<x-widget-view><x-slot:name>a</x-slot:name></x-widget-view>'],
    ['@if ($items->isNotEmpty()) {{ $item->name }} @endif'],
    ['<style>@media (min-width: 1px) { a { color: red } }</style>'],
    ["{{-- @php --}} {{ route('home') }} {{ url('/') }} {{ trans('a') }} {{ iSeo('brand') }}"],
    ["{{ __('theme::theme.footer.copyright', ['year' => now()->year, 'name' => iSeo('brand')]) }}"],
    ["{{ config('app.name') }} {{ config('app.url') }} {{ config('app.locale') }} {{ config('ispa-cms.folder_name') }}"],
    ['<x-form-generate /><x-form-generate form="contact" class="mt-6"></x-form-generate>'],
]);

it('refuses PHP in design markup and keeps Blade echoes allowed', function (string $markup, array $codes): void {
    $dir = validTemplateCopy();
    file_put_contents($dir . '/widgets/designs/x.html', $markup);

    expect(SiteTemplateAudit::check($dir))->toBe(array_map(static fn (string $c): array => ['code' => $c, 'path' => 'widgets/designs/x.html'], $codes))
        ->and(SiteTemplateAudit::CODES)->toContain('TEMPLATE_DESIGN_MARKUP_CODE');
})->with([
    'php tag' => ['<section><?php echo 1; ?></section>', ['TEMPLATE_DESIGN_MARKUP_CODE']],
    'short echo' => ['<p><?= $x ?></p>', ['TEMPLATE_DESIGN_MARKUP_CODE']],
    'php directive' => ['<p>@PHP $x = 1; @ENDPHP</p>', ['TEMPLATE_DESIGN_MARKUP_CODE']],
    'endphp alone' => ['<p>@endphp</p>', ['TEMPLATE_DESIGN_MARKUP_CODE']],
    'blade echo' => ['<h2 class="text-3xl">{{ $title }}</h2>{title}', []],
]);

it('lints language files', function (): void {
    expect(LangFileLint::isPlainArray("<?php\nreturn ['a' => 'b', 'c' => ['d' => 1]];"))->toBeTrue()
        ->and(LangFileLint::isPlainArray('<?php return ["a" => "a{$b}"];'))->toBeFalse()
        ->and(LangFileLint::isPlainArray("<?php return ['a' => strtoupper('b')];"))->toBeFalse()
        ->and(LangFileLint::isPlainArray("<?php system('x'); return [];"))->toBeFalse();
});

it('reports a language file with interpolation', function (): void {
    $dir = validTemplateCopy();
    file_put_contents($dir . '/theme/lang/vi/theme.php', '<?php return ["a" => "a{$b}"];');

    expect(SiteTemplateAudit::check($dir))->toBe([['code' => 'TEMPLATE_LANG_CODE', 'path' => 'theme/lang/vi/theme.php']]);
});

it('enforces the layout contract', function (): void {
    $dir = validTemplateCopy();
    file_put_contents($dir . '/theme/views/layout/index.blade.php', '<main></main>');
    expect(auditCodes($dir))->toBe(['TEMPLATE_LAYOUT_CONTRACT']);

    $dir = validTemplateCopy();
    unlink($dir . '/theme/views/pages/page/show.blade.php');
    expect(auditCodes($dir))->toBe(['TEMPLATE_LAYOUT_CONTRACT']);
});

it('refuses files outside the allowlist', function (): void {
    $dir = validTemplateCopy();
    mkdir($dir . '/public');
    file_put_contents($dir . '/public/icon.svg', '<svg/>');

    expect(SiteTemplateAudit::check($dir))->toBe([['code' => 'TEMPLATE_FILE_NOT_ALLOWED', 'path' => 'public/icon.svg']]);

    $dir = validTemplateCopy();
    file_put_contents($dir . '/theme/helper.php', '<?php');
    expect(auditCodes($dir))->toBe(['TEMPLATE_FILE_NOT_ALLOWED']);
});

it('refuses a symlink', function (): void {
    $dir = validTemplateCopy();
    symlink('/etc/hosts', $dir . '/media/link.jpg');

    expect(SiteTemplateAudit::check($dir))->toBe([['code' => 'TEMPLATE_FILE_NOT_ALLOWED', 'path' => 'media/link.jpg']]);
});

it('checks page layouts, module overrides and media', function (): void {
    $dir = validTemplateCopy();
    unlink($dir . '/theme/views/page-layouts/full-width.blade.php');
    expect(auditCodes($dir))->toBe(['TEMPLATE_PAGE_LAYOUT_MISSING']);

    $dir = validTemplateCopy();
    mkdir($dir . '/theme/views/modules/product', 0777, true);
    file_put_contents($dir . '/theme/views/modules/product/list.blade.php', '<p></p>');
    expect(auditCodes($dir))->toBe(['TEMPLATE_MODULE_OVERRIDE_UNDECLARED']);

    $dir = validTemplateCopy();
    mkdir($dir . '/theme/views/modules/content', 0777, true);
    file_put_contents($dir . '/theme/views/modules/content/list.blade.php', '<p></p>');
    expect(SiteTemplateAudit::check($dir))->toBe([]);

    $dir = validTemplateCopy();
    unlink($dir . '/media/photo.jpg');
    expect(auditCodes($dir))->toBe(['TEMPLATE_MEDIA_MISSING']);
});

it('checks content against the manifest', function (): void {
    $dir = validTemplateCopy();
    editManifest($dir, function (array $m): array {
        $m['widgets'] = ['sample.hero' => ['other']];

        return $m;
    });
    file_put_contents($dir . '/widgets/designs/other.html', '<p></p>');
    expect(auditCodes($dir))->toBe(['TEMPLATE_WIDGET_UNDECLARED']);

    $dir = validTemplateCopy();
    unlink($dir . '/widgets/designs/x.html');
    expect(auditCodes($dir))->toBe(['TEMPLATE_DESIGN_MARKUP_MISSING']);

    $dir = validTemplateCopy();
    (new Filesystem())->deleteDirectory($dir . '/content/vi');
    expect(auditCodes($dir))->toBe(['TEMPLATE_LANGUAGE_INVALID']);

    $dir = validTemplateCopy();
    mkdir($dir . '/content/fr');
    file_put_contents($dir . '/content/fr/pages.json', '[]');
    expect(auditCodes($dir))->toBe(['TEMPLATE_LANGUAGE_INVALID']);

    $dir = validTemplateCopy();
    editManifest($dir, function (array $m): array {
        $m['content']['home'] = 'nope';

        return $m;
    });
    expect(auditCodes($dir))->toBe(['TEMPLATE_HOME_MISSING']);
});

it('reports manifest errors with their code', function (callable $change, string $code): void {
    $dir = validTemplateCopy();
    editManifest($dir, $change);

    expect(SiteTemplateAudit::check($dir))->toBe([['code' => $code, 'path' => 'template.json']]);
    expect(fn () => SiteTemplateManifest::fromFile($dir . '/template.json'))
        ->toThrow(SiteTemplateException::class);
    try {
        SiteTemplateManifest::fromFile($dir . '/template.json');
    } catch (SiteTemplateException $e) {
        expect($e->code())->toBe($code);
    }
})->with([
    'version' => [fn (array $m) => array_replace($m, ['version' => '1.0.0']), 'TEMPLATE_VERSION_FORMAT'],
    'contract' => [fn (array $m) => array_replace($m, ['contract' => 2]), 'TEMPLATE_CONTRACT_UNSUPPORTED'],
    'reserved name' => [fn (array $m) => array_replace($m, ['name' => 'Default']), 'TEMPLATE_NAME_TAKEN'],
    'game name' => [fn (array $m) => array_replace($m, ['name' => 'GameKit']), 'TEMPLATE_NAME_TAKEN'],
    'bad name' => [fn (array $m) => array_replace($m, ['name' => 'bad name']), 'TEMPLATE_MANIFEST_INVALID'],
    'category' => [fn (array $m) => array_replace($m, ['category' => 'zoo']), 'TEMPLATE_MANIFEST_INVALID'],
    'unknown field' => [fn (array $m) => array_replace($m, ['php' => true]), 'TEMPLATE_MANIFEST_INVALID'],
]);

it('allows css and a build manifest in the package', function (): void {
    $dir = validTemplateCopy();
    mkdir($dir . '/public');
    mkdir($dir . '/frontend-build');
    file_put_contents($dir . '/public/x.css', 'a{}');
    file_put_contents($dir . '/frontend-build/manifest.json', '{}');

    expect(SiteTemplateAudit::check($dir))->toBe([]);
});

it('never throws on hostile content shapes', function (string $json): void {
    $dir = validTemplateCopy();
    file_put_contents($dir . '/content/vi/pages.json', $json);

    expect(fn () => SiteTemplateAudit::check($dir))->not->toThrow(Throwable::class);
    expect(array_column(SiteTemplateAudit::check($dir), 'code'))->not->toBe([]);
})->with([
    'array keys' => ['[{"slug":"trang-chu","blocks":[{"type":"widget","widget_key":["a"],"theme_key":["b"]}]}]'],
    'string page' => ['["x"]'],
    'object root' => ['{"a":1}'],
    'scalar' => ['5'],
    'array slug and string blocks' => ['[{"slug":["trang-chu"],"blocks":"x"}]'],
]);

it('reports an array widget key as undeclared', function (): void {
    $dir = validTemplateCopy();
    file_put_contents($dir . '/content/vi/pages.json', '[{"slug":"trang-chu","blocks":[{"type":"widget","widget_key":["a"],"theme_key":"x"}]}]');

    expect(auditCodes($dir))->toBe(['TEMPLATE_WIDGET_UNDECLARED']);
});

it('passes the audit for the WeddingEvent template source, and allows at most 8 screenshots', function (): void {
    $source = base_path('site-templates/WeddingEvent');
    if (! is_dir($source)) {
        $this->markTestSkipped('The WeddingEvent source is not in this tree.');
    }
    expect(SiteTemplateAudit::check($source, true))->toBe([])
        ->and(count(SiteTemplateManifest::fromFile($source . '/template.json')->screenshots))->toBeLessThanOrEqual(SiteTemplateManifest::MAX_SCREENSHOTS);
    // Its widget catalog is an authoring file: a placed package is checked in full and may not carry it.
    $dir = validTemplateCopy();
    @mkdir($dir . '/widgets/catalog', 0775, true);
    file_put_contents($dir . '/widgets/catalog/widgets.php', '<?php return [];');
    expect(SiteTemplateAudit::check($dir))->toContain(['code' => 'TEMPLATE_FILE_NOT_ALLOWED', 'path' => 'widgets/catalog/widgets.php'])
        ->and(SiteTemplateAudit::check($dir, true))->toBe([]);
});

it('refuses more than 8 screenshots in template.json', function (): void {
    $dir = validTemplateCopy();
    $manifest = json_decode((string) file_get_contents($dir . '/template.json'), true);
    $manifest['screenshots'] = array_map(static fn (int $i): string => "screenshots/s{$i}.webp", range(1, 9));
    file_put_contents($dir . '/template.json', json_encode($manifest));

    expect(fn () => SiteTemplateManifest::fromFile($dir . '/template.json'))->toThrow(SiteTemplateException::class, 'at most 8 screenshots');
});
