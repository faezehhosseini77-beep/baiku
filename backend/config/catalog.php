<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Public catalog API
    |--------------------------------------------------------------------------
    |
    | rate_limit_per_minute: requests per minute per client IP on /api/v1 (decision: 60).
    | health_rate_limit_per_minute: GET /api/v1/health per client IP, apart from the
    | catalog limit so uptime monitors never get a 429 (stage 8-2 decision: 300).
    | per_page / max_per_page: pagination contract from section B-7-1.
    | max_order_quantity: the cap shown to customers as max_orderable; the exact
    | stock_quantity is never exposed by the API.
    | cart_*: POST /cart/quote (stage 7-2): requests per minute per user or IP (B-7-3),
    | at most this many lines, and at most this quantity asked for one line (anything
    | above max_orderable comes back as quantity_reduced; above this it is a 422).
    | order_rate_limit_per_minute: POST /orders per signed-in user (B-7-3, stage 7-3).
    | low_stock_threshold: the panel's stock page marks and filters variants at or
    | below this count (stage 7-6).
    |
    */

    'rate_limit_per_minute' => (int) env('CATALOG_RATE_LIMIT_PER_MINUTE', 60),

    'health_rate_limit_per_minute' => (int) env('HEALTH_RATE_LIMIT_PER_MINUTE', 300),

    'per_page' => 24,

    'max_per_page' => 48,

    'max_order_quantity' => 10,

    'cart_rate_limit_per_minute' => (int) env('CART_RATE_LIMIT_PER_MINUTE', 60),

    'cart_max_lines' => 50,

    'cart_max_line_quantity' => 999,

    'order_rate_limit_per_minute' => (int) env('ORDER_RATE_LIMIT_PER_MINUTE', 10),

    'low_stock_threshold' => 3,

];
