<?php

namespace App\Services\Site;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Str;

/**
 * The head of a product page: title, description, canonical, Open Graph and the Product data
 * for Google. Made on the server, because Telegram, WhatsApp and Instagram do not run the
 * page's script. Everything comes from the product itself; there are no separate SEO fields.
 *
 * Needs brand, activeVariants and the photos (Product::photosRelation) loaded.
 */
final class ProductSeo
{
    private const SITE = 'بایکو BAIKU';

    private const DESCRIPTION_LENGTH = 160;

    /** Puts the tags of the product in the built page, in place of its general title and description. */
    public static function render(string $html, Product $product): string
    {
        $title = 'خرید '.self::line($product->name).' | '.self::SITE;
        $description = self::description($product);
        $url = self::productUrl($product->slug);
        $photo = $product->photoUrls()->first();

        $tags = [
            '<title>'.e($title).'</title>',
            self::meta('name', 'description', $description),
            // A demo product has a made-up name and price: customers may see it, Google should not.
            $product->is_demo ? self::meta('name', 'robots', 'noindex') : null,
            '<link rel="canonical" href="'.e($url).'" />',
            self::meta('property', 'og:type', 'product'),
            self::meta('property', 'og:site_name', self::SITE),
            self::meta('property', 'og:locale', 'fa_IR'),
            self::meta('property', 'og:title', $title),
            self::meta('property', 'og:description', $description),
            self::meta('property', 'og:url', $url),
            self::meta('property', 'og:image', self::url($photo['large'] ?? '/og-image.jpg')),
            self::meta('property', 'og:image:alt', $photo === null ? self::SITE : self::line($product->name)),
            self::meta('name', 'twitter:card', 'summary_large_image'),
            $product->is_demo ? null : self::jsonLd(self::schema($product)),
        ];

        return self::replaceHead($html, $tags);
    }

    /** The page of a missing product (404). */
    public static function renderMissing(string $html): string
    {
        return self::replaceHead($html, [
            '<title>محصول پیدا نشد | '.self::SITE.'</title>',
            self::meta('name', 'robots', 'noindex'),
        ]);
    }

    public static function productUrl(string $slug): string
    {
        return self::url('/product/'.rawurlencode($slug));
    }

    /** An address on the main domain, whatever host the page was asked on. */
    public static function url(string $path): string
    {
        return Str::startsWith($path, ['http://', 'https://']) ? $path : rtrim((string) config('site.url'), '/').$path;
    }

    /** The start of the product's own description, or a sentence made from its name and specs. */
    private static function description(Product $product): string
    {
        $own = self::line((string) $product->description);

        return $own !== ''
            ? Str::limit($own, self::DESCRIPTION_LENGTH, '…', preserveWords: true)
            : self::summary($product);
    }

    private static function summary(Product $product): string
    {
        $labels = $product->activeVariants->pluck('label')->filter()->unique()->take(4)->implode('، ');

        return implode('، ', array_filter([
            self::line($product->name),
            $product->brand === null ? null : 'برند '.self::line($product->brand->name),
            $labels === '' ? null : self::line($labels),
        ])).'. قیمت، موجودی و مشخصات فنی را ببینید و آنلاین از فروشگاه بایکو بخرید.';
    }

    /** @return array<string, mixed> */
    private static function schema(Product $product): array
    {
        $offers = $product->activeVariants->map(fn (ProductVariant $variant) => self::offer($product, $variant))->values();
        $prices = $offers->pluck('price');

        return array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => self::line($product->name),
            'description' => self::line((string) $product->description) ?: self::summary($product),
            'url' => self::productUrl($product->slug),
            'image' => $product->photoUrls()->map(fn (array $photo) => self::url($photo['large']))->all(),
            'sku' => $product->activeVariants->first()?->sku,
            'brand' => $product->brand === null ? null : ['@type' => 'Brand', 'name' => $product->brand->name],
            'offers' => $offers->count() === 1 ? $offers->first() : [
                '@type' => 'AggregateOffer',
                'priceCurrency' => 'IRR',
                'lowPrice' => $prices->min(),
                'highPrice' => $prices->max(),
                'offerCount' => $offers->count(),
                'offers' => $offers->all(),
            ],
        ], fn ($value) => $value !== null && $value !== []);
    }

    /** @return array<string, mixed> */
    private static function offer(Product $product, ProductVariant $variant): array
    {
        return [
            '@type' => 'Offer',
            'sku' => $variant->sku,
            'url' => self::productUrl($product->slug),
            // The site shows toman, but the only official currency code is the rial: ten times that.
            'price' => $variant->price * 10,
            'priceCurrency' => 'IRR',
            'availability' => 'https://schema.org/'.($variant->isInStock() ? 'InStock' : 'OutOfStock'),
            'itemCondition' => 'https://schema.org/NewCondition',
            'seller' => ['@id' => self::url('/#store')],
        ];
    }

    /** @param  array<string, mixed>  $data */
    private static function jsonLd(array $data): string
    {
        // "<" is escaped, so no text of a product can close the script tag.
        return '<script type="application/ld+json">'
            .json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR)
            .'</script>';
    }

    /** @param  list<?string>  $tags */
    private static function replaceHead(string $html, array $tags): string
    {
        $html = (string) preg_replace('/\s*<meta name="description"[^>]*>/', '', $html, 1);

        // A callback, so "$1" or "\1" in a product name is not read as a reference.
        return (string) preg_replace_callback('/<title>.*?<\/title>/s', fn () => implode("\n    ", array_filter($tags)), $html, 1);
    }

    private static function meta(string $attribute, string $name, string $content): string
    {
        return '<meta '.$attribute.'="'.$name.'" content="'.e($content).'" />';
    }

    private static function line(string $text): string
    {
        return Str::squish(strip_tags($text));
    }
}
