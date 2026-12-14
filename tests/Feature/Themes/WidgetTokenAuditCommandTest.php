<?php

declare(strict_types=1);

use Cms\Core\Models\Widget;
use Cms\Core\Models\WidgetTheme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function tokenAuditTheme(string $name, string $content, ?string $css = null): WidgetTheme
{
    $widget = Widget::query()->create(['name' => 'Audit widget ' . $name]);

    return WidgetTheme::query()->create([
        'widget_id' => $widget->id,
        'name' => $name,
        'content' => $content,
        'css' => $css,
    ]);
}

/** @return array<string, mixed> */
function tokenAuditJson(): array
{
    Artisan::call('cms:widget-token-audit', ['--json' => true]);

    return json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
}

it('reports arbitrary, palette and css literal colors of a row', function () {
    $theme = tokenAuditTheme(
        'hardcoded',
        '<div class="bg-[#ff0000] text-red-600 p-4">x</div>',
        '.a { color: #123456; }',
    );

    $report = tokenAuditJson();

    $findings = collect($report['findings'])->where('id', $theme->id);
    expect($findings->pluck('finding')->sort()->values()->all())->toBe(['#123456', 'bg-[#ff0000]', 'text-red-600'])
        ->and($report['rows_with_findings'])->toBe(1)
        ->and($report['total'])->toBe(3);
});

it('reports variants, opacity, rgb literals and inline styles but not tokens, black or white', function () {
    $theme = tokenAuditTheme(
        'variants',
        '<p class="hover:bg-slate-50 dark:border-emerald-500/50 text-[rgb(1,2,3)] bg-primary text-surface text-white bg-black" style="color: rgba(0,0,0,.5)">x</p>',
    );

    $found = collect(tokenAuditJson()['findings'])->where('id', $theme->id)->pluck('finding')->sort()->values()->all();

    expect($found)->toBe(['dark:border-emerald-500/50', 'hover:bg-slate-50', 'rgba(0,0,0,.5)', 'text-[rgb(1,2,3)]']);
});

it('does not report a row that only uses token utilities', function () {
    tokenAuditTheme('clean', '<div class="bg-primary text-surface">x</div>', '.a { color: var(--color-primary); }');

    $report = tokenAuditJson();

    expect($report['findings'])->toBe([])
        ->and($report['rows_with_findings'])->toBe(0)
        ->and($report['rows_scanned'])->toBe(1);
});

it('does not report the site palettes of shared widgets', function () {
    tokenAuditTheme('palettes', '<section class="bg-site-ink-50 from-site-ink-900/80"><a class="text-site-primary-700 hover:text-site-primary-900 focus-visible:outline-site-primary-700 border-site-ink-200">x</a></section>');

    expect(tokenAuditJson()['findings'])->toBe([]);
});

it('writes nothing', function () {
    $theme = tokenAuditTheme('readonly', '<div class="bg-[#ff0000]">x</div>');
    $before = WidgetTheme::query()->count();
    $updatedAt = WidgetTheme::query()->whereKey($theme->id)->value('updated_at');

    Artisan::call('cms:widget-token-audit');

    expect(WidgetTheme::query()->count())->toBe($before)
        ->and(WidgetTheme::query()->whereKey($theme->id)->value('updated_at'))->toEqual($updatedAt);
});
