<?php

namespace App\Rules;

use App\Services\WebhookUrlGuard;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class NotInternalIp implements ValidationRule
{
    public function __construct(private readonly WebhookUrlGuard $guard = new WebhookUrlGuard) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail('The :attribute must not target an internal or reserved IP address.');

            return;
        }

        $isUrl = preg_match('/^[a-z][a-z0-9+.-]*:\/\//i', $value) === 1;
        $host = filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            ? "[{$value}]"
            : $value;
        $destination = $isUrl ? $value : "http://{$host}";

        if (! $this->guard->isSafe($destination)) {
            $fail('The :attribute must not target an internal or reserved IP address.');
        }
    }
}
