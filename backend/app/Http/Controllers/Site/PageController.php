<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\Site\ProductSeo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves the storefront pages from the Vite build (stage 8-3, B-8-2, phase 1).
 *
 * Only the pages in config('site.pages') exist; the route only matches those names and
 * the file name comes from the same fixed list, never from the URL. HTML is sent with
 * Cache-Control: no-cache (always revalidated, so a new build shows at once); the hashed
 * files in /site/assets are static and served by the web server itself.
 */
class PageController extends Controller
{
    /** Slugs as ProductWriter accepts them (alpha_dash:ascii, at most 255 characters). */
    public const SLUG_PATTERN = '[A-Za-z0-9_-]{1,255}';

    private const HEADERS = ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-cache'];

    public function __invoke(Request $request, ?string $page = null): Response
    {
        $file = config('site.pages')[$page ?? '/'] ?? null;
        abort_if($file === null, 404);

        // BinaryFileResponse keeps ETag / Last-Modified for revalidation.
        return response()->file($this->path($file), self::HEADERS);
    }

    /**
     * /product/{slug} (stage 8-4, D6): the product page for a product customers can see,
     * otherwise a real 404. The 404 still carries the product page, so the customer gets
     * the storefront's own "product not found" message instead of a bare error page. The head
     * (title, link preview, product data) is written here for each product (ProductSeo).
     */
    public function product(string $slug): Response
    {
        $product = Product::query()->visible()
            ->with(['brand', 'activeVariants', ...Product::photosRelation()])
            ->where('slug', $slug)
            ->first();
        $html = (string) file_get_contents($this->path('product.html'));

        return $product === null
            ? response(ProductSeo::renderMissing($html), 404, self::HEADERS)
            : response(ProductSeo::render($html, $product), 200, self::HEADERS);
    }

    /**
     * Old links, product.html?id={slug} (or ?slug=): a permanent redirect to /product/{slug},
     * keeping the other query parameters (variant). No usable slug is a 404.
     */
    public function legacyProduct(Request $request): RedirectResponse
    {
        $slug = $request->query('id', $request->query('slug'));
        abort_unless(is_string($slug) && preg_match('/^'.self::SLUG_PATTERN.'$/', $slug), 404);

        $rest = collect($request->query())->except(['id', 'slug'])->filter(fn ($value) => is_scalar($value))->all();
        $query = $rest === [] ? '' : '?'.http_build_query($rest);

        return redirect()->to('/product/'.rawurlencode($slug).$query, 301);
    }

    private function path(string $file): string
    {
        $path = rtrim((string) config('site.path'), '/').'/'.$file;

        if (! is_file($path)) {
            // The site was not built on this server (npm run build:site): fail loudly.
            Log::error('Storefront page missing; run npm run build:site.', ['file' => $file]);
            abort(503, 'سایت در حال به‌روزرسانی است. چند دقیقهٔ دیگر دوباره سر بزنید.');
        }

        return $path;
    }

    /**
     * @return list<string> the page names the "{page}" route accepts ("/" and product.html
     *                      have routes of their own)
     */
    public static function pageNames(): array
    {
        return array_values(array_filter(
            array_keys(config('site.pages')),
            fn (string $name) => ! in_array($name, ['/', 'product.html'], true),
        ));
    }
}
