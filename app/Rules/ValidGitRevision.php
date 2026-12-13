<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class ValidGitRevision implements ValidationRule
{
    /**
     * Commit SHAs, HEAD and tag-like names only. The value is placed inside
     * remote shell commands, so shell metacharacters, whitespace and a
     * leading dash (option injection) are never allowed.
     */
    public const PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._\/-]{0,254}$/D';

    public static function isValid(?string $revision): bool
    {
        return is_string($revision) && preg_match(self::PATTERN, $revision) === 1;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if (! is_string($value) || ! self::isValid(trim($value))) {
            $fail('The :attribute must be a commit SHA, HEAD, or a tag containing only letters, numbers, dots, underscores, hyphens, and forward slashes.');
        }
    }
}
