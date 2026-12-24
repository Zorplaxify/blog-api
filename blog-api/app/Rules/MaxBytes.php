<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class MaxBytes implements ValidationRule
{
    /** Capacity of a MySQL TEXT column */
    public const TEXT_COLUMN = 65535;

    public function __construct(private int $max)
    {
    }

    /**
     * Laravel's "max" rule counts characters, but the column limit is in bytes.
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && strlen($value) > $this->max) {
            $fail("The :attribute field must not be greater than {$this->max} bytes.");
        }
    }
}
