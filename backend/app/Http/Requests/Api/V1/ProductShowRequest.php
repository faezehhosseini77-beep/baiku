<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\StrictQueryRequest;

/**
 * GET /api/v1/products/{slug} takes no query parameters.
 */
class ProductShowRequest extends StrictQueryRequest
{
    protected function allowedQueryKeys(): array
    {
        return [];
    }
}
