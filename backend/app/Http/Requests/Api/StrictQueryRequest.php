<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Base for public read-only endpoints (section B-7-1): every query-string key
 * must be declared, otherwise the request fails with 422 in Laravel's default
 * {message, errors} format.
 *
 * allowedQueryKeys() lists plain keys as strings and nested groups as
 * 'group' => [subkeys], e.g. ['q', 'sort', 'filter' => ['width', 'rim']].
 * A nested group only accepts an array (filter[width]=90), never a plain value.
 */
abstract class StrictQueryRequest extends FormRequest
{
    /**
     * @return array<int|string, string|array<int, string>>
     */
    abstract protected function allowedQueryKeys(): array;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                foreach ($this->unknownQueryKeys() as $key) {
                    $validator->errors()->add($key, "The {$key} parameter is not supported.");
                }
            },
        ];
    }

    /**
     * Unknown keys in dot notation (e.g. "color", "filter.color"), in query order.
     *
     * @return array<int, string>
     */
    public function unknownQueryKeys(): array
    {
        $plain = [];
        $groups = [];

        foreach ($this->allowedQueryKeys() as $key => $value) {
            if (is_array($value)) {
                $groups[$key] = $value;
            } else {
                $plain[] = $value;
            }
        }

        $unknown = [];

        foreach ($this->query() as $key => $value) {
            $key = (string) $key;

            if (array_key_exists($key, $groups)) {
                if (! is_array($value)) {
                    $unknown[] = $key;

                    continue;
                }

                foreach (array_keys($value) as $subkey) {
                    if (! in_array((string) $subkey, $groups[$key], true)) {
                        $unknown[] = "{$key}.{$subkey}";
                    }
                }

                continue;
            }

            if (! in_array($key, $plain, true)) {
                $unknown[] = $key;
            }
        }

        return $unknown;
    }

    /**
     * Rules for page / per_page (default 24, max 48), for list endpoints.
     *
     * @return array<string, array<int, string>>
     */
    protected function paginationRules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.config('catalog.max_per_page')],
        ];
    }

    public function perPage(): int
    {
        return (int) $this->validated('per_page', config('catalog.per_page'));
    }
}
