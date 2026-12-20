<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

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
    public function __invoke(Request $request, ?string $page = null): BinaryFileResponse
    {
        $file = config('site.pages')[$page ?? '/'] ?? null;
        abort_if($file === null, 404);

        $path = rtrim((string) config('site.path'), '/').'/'.$file;

        if (! is_file($path)) {
            // The site was not built on this server (npm run build:site): fail loudly.
            Log::error('Storefront page missing; run npm run build:site.', ['file' => $file]);
            abort(503, 'سایت در حال به‌روزرسانی است. چند دقیقهٔ دیگر دوباره سر بزنید.');
        }

        return response()->file($path, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-cache',
        ]);
    }

    /**
     * @return list<string> the page names the "{page}" route accepts
     */
    public static function pageNames(): array
    {
        return array_values(array_filter(array_keys(config('site.pages')), fn (string $name) => $name !== '/'));
    }
}
