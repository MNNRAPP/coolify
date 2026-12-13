<?php

namespace App\Rules;

use App\Exceptions\S3EndpointNotAllowedException;
use App\Support\S3EndpointGuard;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class AllowedS3Endpoint implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        try {
            S3EndpointGuard::prepare(is_string($value) ? $value : null);
        } catch (S3EndpointNotAllowedException $e) {
            $fail($e->getMessage());
        }
    }
}
