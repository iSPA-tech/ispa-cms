<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The CMS runs on MySQL, SQLite and PostgreSQL sites. PostgreSQL has no `boolean = integer` operator, so SQL written
 * by hand must test a boolean column by truthiness (`case when is_read then 0 else 1 end`, `where is_read`), never
 * against 0 or 1. MySQL and SQLite accept the comparison and the test suites run on SQLite, so nothing else catches it:
 * Webmail broke a live PostgreSQL site that way on 2026-10-13 and the Product dashboard a second one on 2026-12-07.
 *
 * The check reads every string literal in the PHP code of the application, every module and every project, so a
 * statement written over several lines is covered. A boolean column is a name that a migration declares with
 * `->boolean()`. A name that another migration declares with another type (today `status` and `value`) is left out:
 * the comparison is right for one table and wrong for the other, and a name alone cannot tell them apart.
 */
class PortableSqlTest extends TestCase
{
    /** Column types that make a name ambiguous when another table declares the same name as a boolean. */
    private const OTHER_TYPES = 'tinyInteger|smallInteger|mediumInteger|integer|bigInteger|unsignedTinyInteger|unsignedSmallInteger'
        .'|unsignedMediumInteger|unsignedInteger|unsignedBigInteger|decimal|float|double|string|char|text|enum|json';

    public function test_sql_written_by_hand_never_compares_a_boolean_column_with_a_number(): void
    {
        $pattern = $this->comparisonPattern($this->booleanColumns());
        $folders = [
            base_path('app'),
            base_path('database'),
            base_path('routes'),
            base_path('projects'),
            ...File::glob(base_path('cms/*/app')),
            ...File::glob(base_path('cms/*/database')),
            ...File::glob(base_path('cms/*/routes')),
        ];

        $offenders = [];
        foreach ($folders as $folder) {
            if (! is_dir($folder)) {
                continue;
            }
            foreach (File::allFiles($folder) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                foreach ($this->comparisons($file->getContents(), $pattern) as [$line, $text]) {
                    $offenders[] = str_replace(base_path().'/', '', $file->getPathname()).':'.$line.'  '.$text;
                }
            }
        }
        sort($offenders);

        $this->assertSame(
            [],
            $offenders,
            'PostgreSQL has no boolean = integer operator. Test the column by truthiness, for example '
            .'"case when is_read then 0 else 1 end" or "where not is_read".',
        );
    }

    public function test_the_check_finds_a_comparison_on_any_line_of_a_statement(): void
    {
        $pattern = $this->comparisonPattern(['is_out_of_stock', 'enabled']);
        $code = <<<'PHP'
        <?php
        $query->selectRaw('
            COUNT(*) as variant_count,
            SUM(CASE WHEN product_variants.is_out_of_stock = 1 OR inventory <= 0 THEN 1 ELSE 0 END) as out_of_stock_count
        ')->whereRaw("enabled <> 0")->orderByRaw('CASE WHEN is_out_of_stock THEN 0 ELSE 1 END')
            ->where('is_out_of_stock', 1)->whereRaw('enabled_at = 1 or stock = 10 or has_stock = 1');
        PHP;

        $this->assertSame(
            [[4, 'product_variants.is_out_of_stock = 1'], [5, 'enabled <> 0']],
            $this->comparisons($code, $pattern),
        );
    }

    /**
     * Names that migrations declare as boolean columns and never as another type.
     *
     * @return list<string>
     */
    private function booleanColumns(): array
    {
        $boolean = [];
        $other = [];
        $folders = [base_path('database/migrations'), ...File::glob(base_path('cms/*/database/migrations')), ...File::glob(base_path('projects/*/database/migrations'))];
        foreach ($folders as $folder) {
            if (! is_dir($folder)) {
                continue;
            }
            foreach (File::allFiles($folder) as $file) {
                $source = $file->getContents();
                preg_match_all('/->boolean\(\s*[\'"]([a-z0-9_]+)[\'"]/i', $source, $found);
                $boolean = [...$boolean, ...$found[1]];
                preg_match_all('/->(?:'.self::OTHER_TYPES.')\(\s*[\'"]([a-z0-9_]+)[\'"]/i', $source, $found);
                $other = [...$other, ...$found[1]];
            }
        }

        $names = array_values(array_diff(array_unique($boolean), $other));
        $this->assertNotEmpty($names, 'No boolean column was found in the migrations: the check would pass without checking anything.');

        return $names;
    }

    /**
     * Pattern of a boolean column (with or without its table) compared with 0 or 1.
     *
     * @param  list<string>  $columns
     */
    private function comparisonPattern(array $columns): string
    {
        $names = implode('|', array_map(static fn (string $name): string => preg_quote($name, '/'), $columns));

        return '/(?<![a-z0-9_])(?:[a-z0-9_]+\.)?(?:'.$names.')\s*(?:=|<>|!=)\s*[01]\b(?!\s*\.?\d)/i';
    }

    /**
     * Comparisons found in the string literals of one PHP file.
     *
     * @return list<array{0: int, 1: string}> Line and matched text of each comparison.
     */
    private function comparisons(string $source, string $pattern): array
    {
        // Cheap pre-check: most files hold no "= 0" or "= 1" at all, and tokenizing every file is slow.
        if (preg_match('/(?:=|<>)\s*[01]\b/', $source) !== 1) {
            return [];
        }

        $found = [];
        foreach (token_get_all($source) as $token) {
            if (! is_array($token) || ! in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                continue;
            }
            if (preg_match_all($pattern, $token[1], $matches, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($matches[0] as [$text, $offset]) {
                    $found[] = [$token[2] + substr_count($token[1], "\n", 0, $offset), $text];
                }
            }
        }

        return $found;
    }
}
