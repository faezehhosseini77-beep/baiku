<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\StrictQueryRequest;

/**
 * GET /api/v1/orders/{order_number} takes no query parameters.
 */
class OrderShowRequest extends StrictQueryRequest
{
    protected function allowedQueryKeys(): array
    {
        return [];
    }
}
