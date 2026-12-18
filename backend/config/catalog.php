<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Public catalog API
    |--------------------------------------------------------------------------
    |
    | rate_limit_per_minute: requests per minute per client IP on /api/v1 (decision: 60).
    | per_page / max_per_page: pagination contract from section B-7-1.
    | max_order_quantity: the cap shown to customers as max_orderable; the exact
    | stock_quantity is never exposed by the API.
    |
    */

    'rate_limit_per_minute' => (int) env('CATALOG_RATE_LIMIT_PER_MINUTE', 60),

    'per_page' => 24,

    'max_per_page' => 48,

    'max_order_quantity' => 10,

];
