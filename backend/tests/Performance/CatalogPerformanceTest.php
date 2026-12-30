<?php

namespace Tests\Performance;

use App\Models\Product;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Architecture B-5-4: filtering or searching 10,000 test products on baiku_test
 * must stay under 300 ms on the development Mac.
 *
 * Manual only (decision: not in CI, timings on shared runners are not reliable).
 * Not part of the default test suites; run it with:
 *
 *     php artisan test --testsuite=Performance
 *
 * Each scenario is a real HTTP request through the app (routing, validation,
 * queries, resources, JSON). It runs once to warm up, then RUNS times; the
 * median must be under the limit. A report with timings and EXPLAIN of the
 * heaviest queries is written to storage/logs/catalog-performance.md.
 */
#[Group('performance')]
class CatalogPerformanceTest extends TestCase
{
    // Not RefreshDatabase: its open transaction keeps 10,000 uncommitted rows that
    // InnoDB statistics never see, so MySQL plans as if the tables were empty.
    // DatabaseMigrations commits real data (migrate:fresh before, rollback after,
    // both allowed only on baiku_test) and the tables are analyzed like a live database.
    use DatabaseMigrations;

    private const PRODUCTS = 10_000;

    private const LIMIT_MS = 300.0;

    private const RUNS = 7;

    public function test_catalog_endpoints_stay_under_300_ms_with_10000_products(): void
    {
        $this->seed(CatalogSeeder::class);
        $build = LargeCatalog::build(self::PRODUCTS);
        $this->progress(sprintf('built %d products / %d variants (%.1f s inserts, %.1f s search text)', $build['products'], $build['variants'], $build['seconds_insert'], $build['seconds_search_text']));

        foreach (['categories', 'brands', 'products', 'product_variants', 'tire_specs', 'oil_specs', 'oil_variant_specs'] as $table) {
            DB::statement("ANALYZE TABLE `{$table}`");
        }

        $slug = Product::query()->where('slug', 'like', 'perf-tire-%')->where('is_active', true)->orderBy('id')->value('slug');
        $brand = 'perf-brand-03';

        $scenarios = [
            'S1 all products, popular, page 1' => '/api/v1/products',
            'S2 tires (with subcategories), popular' => '/api/v1/products?category=tires',
            'S3 tires width=90 + rim=17' => '/api/v1/products?category=tires&filter[width]=90&filter[rim]=17',
            'S4 tires size + tube type + in stock + price range (one variant)' => '/api/v1/products?category=tires&filter[size]=90/90-17&filter[tube_type]=tube&in_stock=1&price_min=500000&price_max=6000000',
            'S5 tires price_asc, deep page 100' => '/api/v1/products?category=tires&sort=price_asc&page=100',
            'S6 oils viscosity + volume + brand' => "/api/v1/products?category=oils&filter[viscosity]=10W-40&filter[volume]=1L&filter[brand]={$brand}",
            'S7 search q=10w40 (compact match)' => '/api/v1/products?q=10w40',
            'S8 search two words' => '/api/v1/products?q='.urlencode('لاستیک 90/90-17'),
            'S9 search, no match (full scan)' => '/api/v1/products?q=zzqqxxnotfound',
            'S10 all products in stock, price_desc' => '/api/v1/products?in_stock=1&sort=price_desc',
            'S11 search + category + filter + sort' => '/api/v1/products?category=oils&q='.urlencode('روغن 4t').'&filter[base]=synthetic&sort=price_asc',
            'S12 filter options: tires' => '/api/v1/categories/tires/filters',
            'S13 filter options: oils' => '/api/v1/categories/oils/filters',
            'S14 product page' => "/api/v1/products/{$slug}",
            'S15 categories' => '/api/v1/categories',
        ];

        $results = [];

        foreach ($scenarios as $name => $uri) {
            $results[$name] = $this->measure($uri);
            $this->progress(sprintf('%s: median %.1f ms', $name, $results[$name]['median_ms']));
        }

        $this->writeReport($build, $results);

        $slow = array_filter($results, fn (array $r) => $r['median_ms'] >= self::LIMIT_MS);
        $this->assertSame([], array_keys($slow), 'Scenarios at or over '.self::LIMIT_MS.' ms (median); see storage/logs/catalog-performance.md');
    }

    private function progress(string $line): void
    {
        fwrite(STDERR, '[perf] '.$line.PHP_EOL);
    }

    /**
     * @return array{uri: string, median_ms: float, max_ms: float, sql_ms: float, queries: int, total: int|null, explain: array<int, array<string, mixed>>}
     */
    private function measure(string $uri): array
    {
        $this->getJson($uri)->assertOk();
        $this->app['cache']->store()->flush();

        $times = [];
        $sqlTimes = [];
        $log = [];
        $response = null;

        for ($i = 0; $i < self::RUNS; $i++) {
            DB::flushQueryLog();
            DB::enableQueryLog();

            $start = hrtime(true);
            $response = $this->getJson($uri);
            $times[] = (hrtime(true) - $start) / 1e6;

            $log = DB::getQueryLog();
            DB::disableQueryLog();
            $sqlTimes[] = array_sum(array_column($log, 'time'));

            $response->assertOk();
            $this->app['cache']->store()->flush();
        }

        sort($times);
        sort($sqlTimes);

        $total = $response->json('meta.total') ?? $response->json('data.total') ?? (is_array($response->json('data')) ? count($response->json('data')) : null);

        return [
            'uri' => $uri,
            'median_ms' => round($times[intdiv(self::RUNS, 2)], 1),
            'max_ms' => round(max($times), 1),
            'sql_ms' => round($sqlTimes[intdiv(self::RUNS, 2)], 1),
            'queries' => count($log),
            'total' => $total,
            'explain' => $this->explainHeaviest($log),
        ];
    }

    /**
     * EXPLAIN for the two slowest SELECTs of the last run.
     *
     * @param  array<int, array{query: string, bindings: array<int, mixed>, time: float}>  $log
     * @return array<int, array<string, mixed>>
     */
    private function explainHeaviest(array $log): array
    {
        usort($log, fn (array $a, array $b) => $b['time'] <=> $a['time']);

        $out = [];

        foreach (array_slice($log, 0, 2) as $entry) {
            if (! str_starts_with(strtolower(ltrim($entry['query'])), 'select')) {
                continue;
            }

            $out[] = [
                'sql' => $entry['query'],
                'time' => $entry['time'],
                'rows' => array_map(fn ($row) => (array) $row, DB::select('EXPLAIN '.$entry['query'], $entry['bindings'])),
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $build
     * @param  array<string, array<string, mixed>>  $results
     */
    private function writeReport(array $build, array $results): void
    {
        $version = DB::selectOne('SELECT VERSION() AS v')->v;
        $lines = [
            '# Catalog performance ('.now()->toDateTimeString().')',
            '',
            sprintf('- %d products, %d variants on baiku_test (MySQL %s, PHP %s)', $build['products'], $build['variants'], $version, PHP_VERSION),
            sprintf('- build: %.2f s inserts, %.2f s search text', $build['seconds_insert'], $build['seconds_search_text']),
            sprintf('- limit: median under %d ms over %d runs (after 1 warm-up)', self::LIMIT_MS, self::RUNS),
            '',
            '| scenario | median ms | max ms | SQL ms | queries | results |',
            '|---|---:|---:|---:|---:|---:|',
        ];

        foreach ($results as $name => $r) {
            $lines[] = sprintf('| %s | %.1f | %.1f | %.1f | %d | %s |', $name, $r['median_ms'], $r['max_ms'], $r['sql_ms'], $r['queries'], $r['total'] ?? '-');
        }

        $lines[] = '';
        $lines[] = '## EXPLAIN of the two slowest queries per scenario';

        foreach ($results as $name => $r) {
            $lines[] = '';
            $lines[] = "### {$name}";
            $lines[] = '`'.$r['uri'].'`';

            foreach ($r['explain'] as $e) {
                $lines[] = '';
                $lines[] = sprintf('%.2f ms: `%s`', $e['time'], mb_strimwidth(preg_replace('/\s+/', ' ', $e['sql']), 0, 300, '…'));
                $lines[] = '';
                $lines[] = '| id | select_type | table | type | key | rows | filtered | Extra |';
                $lines[] = '|---|---|---|---|---|---:|---:|---|';

                foreach ($e['rows'] as $row) {
                    $lines[] = sprintf(
                        '| %s | %s | %s | %s | %s | %s | %s | %s |',
                        $row['id'] ?? '', $row['select_type'] ?? '', $row['table'] ?? '', $row['type'] ?? '',
                        $row['key'] ?? '', $row['rows'] ?? '', $row['filtered'] ?? '', $row['Extra'] ?? '',
                    );
                }
            }
        }

        file_put_contents(storage_path('logs/catalog-performance.md'), implode("\n", $lines)."\n");
    }
}
