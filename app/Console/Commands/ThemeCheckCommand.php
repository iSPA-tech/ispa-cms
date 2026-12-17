<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Themes\ThemeCheck;
use Illuminate\Console\Command;

/** Read-only report of the active host's theme declaration, views and widget zones. Writes nothing. */
class ThemeCheckCommand extends Command
{
    protected $signature = 'cms:theme-check {--json : Print the report as JSON}
        {--explain= : Print the files a view name (for example default::layout.index) may resolve to and the one that wins}';

    protected $description = 'Check the theme the active host declares in site.json: views, widget zones and caches';

    public function handle(ThemeCheck $check): int
    {
        $view = $this->option('explain');
        if (is_string($view) && $view !== '') {
            return $this->explain($check, $view);
        }

        $report = $check->report();

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $report['failures'] === [] ? self::SUCCESS : self::FAILURE;
        }

        $this->line("Host: {$report['host']}");
        $this->line('Declared theme: ' . ($report['declared'] ?? 'none'));
        $this->line('Effective theme: ' . ($report['theme'] ?? "none ({$report['reason']})"));
        if ($report['source'] === 'runtime') {
            $this->line("Website template: {$report['theme']} {$report['version']}");
        }
        $this->line(sprintf(
            'Views: %d override, %d host-only, %d served by the theme',
            $report['views']['override'],
            $report['views']['host_only'],
            $report['views']['theme_served'],
        ));
        $this->table(
            ['Zone', 'Registered', 'Available', 'Rendered'],
            array_map(
                fn (string $zone, array $state) => [$zone, $state['registered'] ? 'yes' : 'no', $state['available'] ? 'yes' : 'no', $state['rendered'] ? 'yes' : 'no'],
                array_keys($report['zones']),
                $report['zones'],
            ),
        );
        if ($report['stale']['config_cache'] || $report['stale']['compiled_views']) {
            $this->warn('Caches older than site.json or theme.json: run config:clear and view:clear, then reload workers.');
        }
        if ($report['unavailable_placements'] === null) {
            $this->warn('Widget placements could not be counted.');
        }
        foreach ($report['unavailable_placements'] ?? [] as $slot => $count) {
            $this->warn("{$count} placement(s) remain in {$slot}, which this host does not offer.");
        }
        foreach ($report['notices'] as $notice) {
            $this->warn("Notice: {$notice}");
        }
        foreach ($report['failures'] as $failure) {
            $this->error($failure);
        }

        return $report['failures'] === [] ? self::SUCCESS : self::FAILURE;
    }

    private function explain(ThemeCheck $check, string $view): int
    {
        $result = $check->explain($view);
        if ($this->option('json')) {
            $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $result['winner'] === null ? self::FAILURE : self::SUCCESS;
        }

        $this->line("View: {$view}");
        foreach ($result['chain'] as $i => $candidate) {
            $this->line(sprintf('%d. %s %s', $i + 1, $this->relative($candidate['file']), $candidate['exists'] ? '(exists)' : '(missing)'));
        }
        if ($result['winner'] === null) {
            $this->error('No file serves this view.');

            return self::FAILURE;
        }
        $this->info('Wins: ' . $this->relative($result['winner']));

        return self::SUCCESS;
    }

    private function relative(string $file): string
    {
        $base = base_path() . '/';

        return str_starts_with($file, $base) ? substr($file, strlen($base)) : $file;
    }
}
