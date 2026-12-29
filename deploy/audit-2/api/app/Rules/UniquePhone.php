<?php

namespace App\Rules;

use App\Models\User;
use App\Support\Phone;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * "This mobile number is already on an account" for one tenant, whichever
 * way the old row spelt it (9876543210, +91 98765 43210, +919876543210).
 * Forms now send E.164, old rows keep what people typed, so a plain
 * Rule::unique would let the same number in twice.
 */
final class UniquePhone implements ValidationRule
{
    public function __construct(private readonly int $tenantId, private readonly ?int $ignoreUserId = null)
    {
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || trim($value) === '') {
            return;
        }
        if (self::taken($this->tenantId, $value, $this->ignoreUserId)) {
            $fail('This mobile number is already on another account.');
        }
    }

    public static function taken(int $tenantId, string $phone, ?int $ignoreUserId = null): bool
    {
        return User::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('phone', Phone::variants($phone))
            ->when($ignoreUserId, fn ($q) => $q->whereKeyNot($ignoreUserId))
            ->exists();
    }
}
