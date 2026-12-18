<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\StrictQueryRequest;

/**
 * GET /api/v1/categories/{slug}/filters takes no query parameters.
 */
class CategoryFiltersRequest extends StrictQueryRequest
{
    protected function allowedQueryKeys(): array
    {
        return [];
    }
}
