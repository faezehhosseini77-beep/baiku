<?php

namespace App\Support\Media;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * ImageInspector as a validation rule for upload fields. Files already stored pass (an edit
 * form sends back the stored files' ids, not files).
 */
final class ValidImage implements ValidationRule
{
    public function __construct(
        private readonly int $maxBytes,
        private readonly int $maxSide,
        private readonly int $minSide = 1,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile) {
            return;
        }

        $problem = ImageInspector::problem((string) $value->getRealPath(), $this->maxBytes, $this->maxSide, $this->minSide);

        if ($problem !== null) {
            $fail($problem);
        }
    }
}
