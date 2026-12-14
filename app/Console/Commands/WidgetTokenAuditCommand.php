<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Cms\Core\Models\WidgetTheme;
use Illuminate\Console\Command;

/**
 * Read-only report of widget designs whose markup or CSS hard-codes colors, so they can later move to theme
 * tokens (`bg-primary`, `text-primary`, backed by CSS variables). Writes nothing and always exits 0.
 */
class WidgetTokenAuditCommand extends Command
{
    protected $signature = 'cms:widget-token-audit {--json : Print the report as JSON}';

    protected $description = 'Report widget designs that hard-code colors instead of theme tokens (read-only)';

    private const PALETTE = 'slate|gray|zinc|neutral|stone|red|orange|amber|yellow|lime|green|emerald|teal|cyan|sky|blue|indigo|violet|purple|fuchsia|pink|rose';

    private const UTILITIES = 'bg|text|border|border-[trblxyse]|ring|ring-offset|outline|divide|from|via|to|fill|stroke|shadow|accent|caret|decoration|placeholder';

    public function handle(): int
    {
        $scanned = 0;
        $findings = [];
        $rowsWithFindings = 0;

        WidgetTheme::query()
            ->with('widget:id,name')
            ->orderBy('id')
            ->chunkById(200, function ($themes) use (&$scanned, &$findings, &$rowsWithFindings): void {
                foreach ($themes as $theme) {
                    $scanned++;
                    $counts = $this->scan((string) $theme->content, (string) $theme->css);
                    if ($counts === []) {
                        continue;
                    }
                    $rowsWithFindings++;
                    foreach ($counts as $finding => $count) {
                        $findings[] = [
                            'id' => $theme->id,
                            'theme_key' => $theme->theme_key,
                            'widget' => $theme->widget?->name,
                            'finding' => (string) $finding,
                            'count' => $count,
                        ];
                    }
                }
            });

        $total = array_sum(array_column($findings, 'count'));

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'rows_scanned' => $scanned,
                'rows_with_findings' => $rowsWithFindings,
                'total' => $total,
                'findings' => $findings,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->table(['id', 'theme_key', 'widget', 'finding', 'count'], $findings);
        $this->info("Rows scanned: {$scanned}; rows with findings: {$rowsWithFindings}; total findings: {$total}");

        return self::SUCCESS;
    }

    /** @return array<string, int> finding => occurrences */
    private function scan(string $content, string $css): array
    {
        $counts = [];
        $add = static function (string $finding) use (&$counts): void {
            $counts[$finding] = ($counts[$finding] ?? 0) + 1;
        };

        $literal = '(?:#[0-9a-fA-F]{3,8}|(?:rgba?|hsla?)\([^)\]]*\))';
        $variants = '(?:[a-z0-9\-\[\]=&>_*]+:)*';
        $boundary = '(?<![\w\-:\[])';

        foreach ([$content, $css] as $source) {
            // Arbitrary values: any utility with a bracketed color.
            preg_match_all('/' . $boundary . '(' . $variants . '-?[a-z][a-z\-]*-\[[^\]\s]*?' . $literal . '[^\]\s]*\])/', $source, $m);
            foreach ($m[1] as $hit) {
                $add($hit);
            }

            // Named palette utilities, with variants and an optional opacity.
            preg_match_all('/' . $boundary . '(' . $variants . '(?:' . self::UTILITIES . ')-(?:' . self::PALETTE . ')-\d{2,3}(?:\/\d{1,3})?)(?![\w\-])/', $source, $m);
            foreach ($m[1] as $hit) {
                $add($hit);
            }
        }

        // CSS literals: the css column, <style> blocks and inline style attributes of the markup.
        $cssRegions = [$css];
        if (preg_match_all('/<style\b[^>]*>(.*?)<\/style>/is', $content, $m)) {
            array_push($cssRegions, ...$m[1]);
        }
        if (preg_match_all('/\bstyle\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $content, $m)) {
            array_push($cssRegions, ...array_filter(array_merge($m[1], $m[2]), static fn ($v) => $v !== ''));
        }
        foreach ($cssRegions as $region) {
            preg_match_all('/(?<![\w#&\-])(#[0-9a-fA-F]{8}|#[0-9a-fA-F]{6}|#[0-9a-fA-F]{3,4}|(?:rgba?|hsla?)\([^)]*\))(?![\w])/', $region, $m);
            foreach ($m[1] as $hit) {
                $add(str_starts_with($hit, '#') ? strtolower($hit) : $hit);
            }
        }

        ksort($counts);

        return $counts;
    }
}
