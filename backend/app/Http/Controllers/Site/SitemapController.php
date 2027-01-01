<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Services\Site\ProductSeo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;

/**
 * GET /sitemap.xml: the public pages (config site.sitemap) and every real product customers can
 * see now, read from the database on each request, so a new or archived product needs no build.
 */
class SitemapController extends Controller
{
    /** The limit of the sitemap format. */
    private const MAX_PRODUCTS = 49_000;

    public function __invoke(): Response
    {
        $urls = array_map(fn (string $path) => self::entry(ProductSeo::url($path)), config('site.sitemap'));

        $kinds = Category::query()
            ->whereHas('products', fn (Builder $product) => $product->visible()->where('is_demo', false))
            ->toBase()->distinct()->pluck('kind')->all();

        foreach (array_keys(array_intersect(config('site.sitemap_categories'), $kinds)) as $path) {
            $urls[] = self::entry(ProductSeo::url($path));
        }

        $products = Product::query()->visible()
            ->where('is_demo', false)
            ->select(['id', 'slug', 'updated_at'])
            ->withMax('variants', 'updated_at') // a new price changes the variant, not the product
            ->orderByDesc('id')
            ->limit(self::MAX_PRODUCTS)
            ->toBase()->get();

        foreach ($products as $product) {
            $urls[] = self::entry(
                ProductSeo::productUrl($product->slug),
                max((string) $product->updated_at, (string) $product->variants_max_updated_at),
            );
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n".implode('', $urls)."</urlset>\n";

        return response($xml, 200, ['Content-Type' => 'application/xml; charset=UTF-8', 'Cache-Control' => 'public, max-age=3600']);
    }

    private static function entry(string $url, string $changedAt = ''): string
    {
        $lastmod = $changedAt === '' ? '' : '<lastmod>'.Carbon::parse($changedAt)->toAtomString().'</lastmod>';

        return '  <url><loc>'.e($url).'</loc>'.$lastmod."</url>\n";
    }
}
