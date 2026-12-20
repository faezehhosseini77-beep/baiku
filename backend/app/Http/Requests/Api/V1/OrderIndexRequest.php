<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\StrictQueryRequest;

/**
 * GET /api/v1/orders takes only ?page=.
 */
class OrderIndexRequest extends StrictQueryRequest
{
    protected function allowedQueryKeys(): array
    {
        return ['page'];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['page' => ['sometimes', 'integer', 'min:1', 'max:10000']];
    }
}
