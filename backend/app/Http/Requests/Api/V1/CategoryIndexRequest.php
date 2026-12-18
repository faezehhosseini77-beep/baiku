<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\StrictQueryRequest;

/**
 * GET /api/v1/categories takes no query parameters.
 */
class CategoryIndexRequest extends StrictQueryRequest
{
    protected function allowedQueryKeys(): array
    {
        return [];
    }
}
