<?php

return [

    /*
    | The storefront built by `npm run build:site` (stage 8-3, B-8-2).
    |
    | path: the folder Vite writes to (git-ignored, emptied on every build).
    | pages: the only URLs served from it, each mapped to a fixed file name. A URL
    | never becomes a disk path; anything not listed here is a real 404.
    | "/" and "index.html" are the same page (the logo links to ./index.html).
    */

    'path' => public_path('site'),

    // The main domain, for canonical links, link previews and the sitemap. The static pages
    // (*.html at the repo root) and public/robots.txt have it written in them.
    'url' => 'https://baikucyclet.com',

    // Pages of the sitemap besides the products.
    'sitemap' => ['/', '/tires.html', '/oils.html', '/guide.html', '/about.html', '/contact.html', '/terms.html', '/privacy.html'],

    // Category pages that join the sitemap once they have a product; until then they only say
    // "coming soon". Page => category kind.
    'sitemap_categories' => ['/parts.html' => 'part', '/accessories.html' => 'accessory', '/others.html' => 'other'],

    'pages' => [
        '/' => 'index.html',
        'index.html' => 'index.html',
        'tires.html' => 'tires.html',
        'oils.html' => 'oils.html',
        'parts.html' => 'parts.html',
        'accessories.html' => 'accessories.html',
        'others.html' => 'others.html',
        'product.html' => 'product.html',
        'guide.html' => 'guide.html',
        'about.html' => 'about.html',
        'contact.html' => 'contact.html',
        'terms.html' => 'terms.html',
        'privacy.html' => 'privacy.html',
        'checkout.html' => 'checkout.html',
        'account.html' => 'account.html',
        'payment-result.html' => 'payment-result.html',
    ],

];
