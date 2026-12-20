<?php

return [

    /*
    | Proxies whose X-Forwarded-* headers are trusted (stage 8-1).
    |
    | Empty (the default): no proxy is trusted, so request->secure() is only true for a
    | direct HTTPS connection. Behind a load balancer or a TLS-terminating proxy set
    | TRUSTED_PROXIES to its addresses (comma separated) or to "*", otherwise ForceHttps
    | sees every request as plain HTTP and redirects forever. Read through config so it
    | still works after `php artisan config:cache`.
    */

    'proxies' => match ($proxies = trim((string) env('TRUSTED_PROXIES', ''))) {
        '' => null,
        '*', '**' => $proxies,
        default => array_values(array_filter(array_map('trim', explode(',', $proxies)))),
    },

];
