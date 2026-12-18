<?php

declare(strict_types=1);

namespace App\Rules;

use App\Services\WebhookUrlGuard;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use InvalidArgumentException;

final readonly class ValidWebhookUrl implements ValidationRule
{
    public function __construct(private WebhookUrlGuard $guard) {}

    /** @param Closure(string, ?string=): mixed $fail */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail('The :attribute must be a valid HTTP or HTTPS URL.');

            return;
        }

        try {
            $this->guard->requestOptions($value);
        } catch (InvalidArgumentException) {
            $fail('The :attribute must be a valid HTTP or HTTPS URL.');
        }
    }
}
