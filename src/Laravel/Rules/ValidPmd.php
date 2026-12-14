<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Laravel\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Jhuebel\Pmd\Pmd;

/** Validates that a string (or the contents of an uploaded .pmd file) is valid PMD. */
final class ValidPmd implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value instanceof \Illuminate\Http\UploadedFile) {
            $value = (string) file_get_contents($value->getRealPath());
        }
        if (!is_string($value)) {
            $fail('The :attribute must be a PMD document.');
            return;
        }
        $errors = app(Pmd::class)->check($value);
        if ($errors !== []) {
            $fail('The :attribute is not valid PMD: ' . $errors[0]);
        }
    }
}
