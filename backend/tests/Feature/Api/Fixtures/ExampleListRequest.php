<?php

namespace Tests\Feature\Api\Fixtures;

use App\Http\Requests\Api\StrictQueryRequest;

/**
 * Concrete StrictQueryRequest used only by StrictQueryRequestTest.
 */
class ExampleListRequest extends StrictQueryRequest
{
    protected function allowedQueryKeys(): array
    {
        return ['q', 'page', 'per_page', 'filter' => ['width', 'rim']];
    }

    public function rules(): array
    {
        return [
            ...$this->paginationRules(),
            'q' => ['sometimes', 'string'],
            'filter' => ['sometimes', 'array'],
        ];
    }
}
