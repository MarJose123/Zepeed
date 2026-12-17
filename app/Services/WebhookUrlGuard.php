<?php

declare(strict_types=1);

namespace App\Services;

use Closure;
use InvalidArgumentException;

final readonly class WebhookUrlGuard
{
    /**
     * @param (Closure(string): list<string>)|null $resolver
     */
    public function __construct(
        private ?Closure $resolver = null,
        private ?bool $supportsCurl = null,
    ) {}

    public function isSafe(string $url): bool
    {
        try {
            $this->requestOptions($url);

            $parts = parse_url($url);

            if (! is_array($parts) || ! is_string($parts['host'] ?? null)) {
                return false;
            }

            $lookupHost = rtrim(strtolower(trim($parts['host'], '[]')), '.');
            $addresses = $this->resolveAddresses($lookupHost);

            if ($addresses === []) {
                return false;
            }

            foreach ($addresses as $address) {
                if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                    return false;
                }
            }

            return filter_var($lookupHost, FILTER_VALIDATE_IP) !== false
                || ($this->supportsCurl ?? extension_loaded('curl'));
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function requestOptions(string $url): array
    {
        $parts = parse_url($url);

        if (! is_array($parts)
            || ! in_array($parts['scheme'] ?? null, ['http', 'https'], true)
            || ! is_string($parts['host'] ?? null)
            || $parts['host'] === ''
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            throw new InvalidArgumentException('Webhook destination must be a valid HTTP or HTTPS URL.');
        }

        $requestHost = trim($parts['host'], '[]');

        if ($requestHost === ''
            || (isset($parts['port']) && (! is_int($parts['port']) || $parts['port'] < 1 || $parts['port'] > 65535))
        ) {
            throw new InvalidArgumentException('Webhook destination must be a valid HTTP or HTTPS URL.');
        }

        return [
            'allow_redirects' => false,
            'proxy'           => ['no' => ['*']],
        ];
    }

    /**
     * @return list<string>
     */
    private function resolveAddresses(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        if ($this->resolver !== null) {
            $addresses = ($this->resolver)($host);
        } else {
            $records = dns_get_record($host, DNS_A | DNS_AAAA);

            if ($records === false) {
                return [];
            }

            $addresses = [];

            foreach ($records as $record) {
                $address = $record['ip'] ?? $record['ipv6'] ?? null;

                if (is_string($address)) {
                    $addresses[] = $address;
                }
            }
        }

        return array_values(array_unique($addresses));
    }
}
