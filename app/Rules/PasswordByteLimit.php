<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class PasswordByteLimit implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (
            config('hashing.driver', 'bcrypt') === 'bcrypt'
            && is_string($value)
            && strlen($value) > 72
        ) {
            $fail('The password may not exceed 72 bytes with the configured password hashing driver.');
        }
    }
}
