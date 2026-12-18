<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\Catalog\SearchTextBuilder;
use Illuminate\Console\Command;

class RebuildSearchText extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'baiku:rebuild-search {--check : Only report products whose stored search text is stale (read-only)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Rebuild products.search_text and products.search_compact, or check them with --check';

    public function handle(SearchTextBuilder $builder): int
    {
        if ($this->option('check')) {
            $stale = [];

            Product::query()->chunkById(200, function ($products) use ($builder, &$stale) {
                foreach ($products as $product) {
                    if ($builder->isStale($product)) {
                        $stale[] = $product->slug;
                    }
                }
            });

            if ($stale === []) {
                $this->info('All product search texts are up to date.');

                return self::SUCCESS;
            }

            $this->error(count($stale).' product(s) have a stale search text:');

            foreach ($stale as $slug) {
                $this->line(' - '.$slug);
            }

            return self::FAILURE;
        }

        $count = $builder->rebuildAll();

        $this->info("Rebuilt the search text of {$count} product(s).");

        return self::SUCCESS;
    }
}
