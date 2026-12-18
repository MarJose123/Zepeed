<?php

namespace App\Models;

use App\Observers\WebhooksObserver;
use Carbon\CarbonImmutable;
use Database\Factories\WebhookFactory;
use Illuminate\Database\Eloquent\Attributes\Appends;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Override;

/**
 * @property string                                       $id
 * @property string                                       $name
 * @property string                                       $url
 * @property string                                       $method
 * @property string|null                                  $secret
 * @property list<array{key: string, value: string}>|null $headers
 * @property int                                          $timeout
 * @property int                                          $retry_attempts
 * @property bool                                         $verify_ssl
 * @property bool                                         $is_active
 * @property CarbonImmutable|null                         $last_fired_at
 * @property CarbonImmutable                              $created_at
 * @property CarbonImmutable                              $updated_at
 * @property-read HasMany<WebhookDelivery, self> $deliveries
 * @property-read bool $has_headers
 */
#[ObservedBy([WebhooksObserver::class])]
#[UseFactory(WebhookFactory::class)]
#[Appends([
    'has_secret',
    'has_headers',
])]
#[Fillable([
    'name',
    'url',
    'method',
    'secret',
    'headers',
    'timeout',
    'retry_attempts',
    'verify_ssl',
    'is_active',
    'last_fired_at',
])]
#[Hidden([
    'secret',
    'headers',
])]
class Webhook extends Model
{
    use HasFactory, HasUuids;

    public const string HEADER_VALUE_MASK = '********';

    public const string URL_QUERY_VALUE_MASK = '********';

    /**
     * Whether a signing secret is configured (the secret itself is never
     * exposed — see $hidden).
     */
    protected function hasSecret(): Attribute
    {
        return Attribute::make(
            get: fn (): bool => filled($this->secret),
        );
    }

    protected function hasHeaders(): Attribute
    {
        return Attribute::make(
            get: fn (): bool => filled($this->headers),
        );
    }

    /**
     * @return list<array{key: string, value: string}>
     */
    public function redactedHeaders(): array
    {
        return array_map(static fn (array $header): array => [
            'key'   => $header['key'],
            'value' => self::HEADER_VALUE_MASK,
        ], $this->headers ?? []);
    }

    public function redactedUrl(): string
    {
        $query = self::urlQuery($this->url);

        if ($query === null || $query === '') {
            return $this->url;
        }

        $redactedPairs = array_map(static function (string $pair): string {
            if ($pair === '') {
                return '';
            }

            $separator = strpos($pair, '=');

            return ($separator === false ? $pair : substr($pair, 0, $separator)) . '=' . self::URL_QUERY_VALUE_MASK;
        }, explode('&', $query));

        return self::replaceUrlQuery($this->url, implode('&', $redactedPairs));
    }

    /**
     * Restore masked query values when a client submits an unchanged redacted URL.
     */
    public function preserveMaskedUrlQueryValues(string $url): string
    {
        if (self::urlWithoutQuery($this->url) !== self::urlWithoutQuery($url)) {
            return $url;
        }

        $storedQuery = self::urlQuery($this->url);
        $submittedQuery = self::urlQuery($url);

        if ($storedQuery === null || $submittedQuery === null) {
            return $url;
        }

        $storedPairs = explode('&', $storedQuery);
        $submittedPairs = explode('&', $submittedQuery);
        $storedPairsByKey = [];
        $storedOccurrences = [];

        foreach ($storedPairs as $storedPair) {
            $key = self::decodedUrlQueryPairKey($storedPair);
            $occurrence = $storedOccurrences[$key] ?? 0;

            $storedPairsByKey[$key][$occurrence] = $storedPair;
            $storedOccurrences[$key] = $occurrence + 1;
        }

        $submittedOccurrences = [];

        foreach ($submittedPairs as $index => $pair) {
            [, $value] = array_pad(explode('=', $pair, 2), 2, null);
            $decodedKey = self::decodedUrlQueryPairKey($pair);
            $occurrence = $submittedOccurrences[$decodedKey] ?? 0;
            $storedPair = $storedPairsByKey[$decodedKey][$occurrence] ?? null;
            $submittedOccurrences[$decodedKey] = $occurrence + 1;

            if ($value === self::URL_QUERY_VALUE_MASK && $storedPair !== null) {
                $submittedPairs[$index] = $storedPair;
            }
        }

        return self::replaceUrlQuery($url, implode('&', $submittedPairs));
    }

    /**
     * @return array<string, mixed>
     */
    public function toSafeArray(): array
    {
        return array_merge($this->toArray(), ['url' => $this->redactedUrl()]);
    }

    /**
     * @param list<array{key: string, value: string}> $headers
     *
     * @return list<array{key: string, value: string}>
     */
    public function preserveMaskedHeaderValues(array $headers): array
    {
        $storedHeaders = [];

        foreach ($this->headers ?? [] as $header) {
            $storedHeaders[$header['key']] = $header['value'];
        }

        foreach ($headers as $index => $header) {
            if ($header['value'] === self::HEADER_VALUE_MASK && isset($storedHeaders[$header['key']])) {
                $headers[$index]['value'] = $storedHeaders[$header['key']];
            }
        }

        return $headers;
    }

    private static function urlQuery(string $url): ?string
    {
        $queryPosition = strpos($url, '?');

        if ($queryPosition === false) {
            return null;
        }

        $fragmentPosition = strpos($url, '#', $queryPosition);

        return substr(
            $url,
            $queryPosition + 1,
            $fragmentPosition === false ? null : $fragmentPosition - $queryPosition - 1,
        );
    }

    private static function urlWithoutQuery(string $url): string
    {
        $queryPosition = strpos($url, '?');

        if ($queryPosition === false) {
            return $url;
        }

        $fragmentPosition = strpos($url, '#', $queryPosition);

        return substr($url, 0, $queryPosition)
            . ($fragmentPosition === false ? '' : substr($url, $fragmentPosition));
    }

    private static function urlQueryPairKey(string $pair): string
    {
        $separator = strpos($pair, '=');

        return $separator === false ? $pair : substr($pair, 0, $separator);
    }

    private static function decodedUrlQueryPairKey(string $pair): string
    {
        return urldecode(self::urlQueryPairKey($pair));
    }

    private static function replaceUrlQuery(string $url, string $query): string
    {
        $queryPosition = strpos($url, '?');
        $fragmentPosition = $queryPosition === false ? false : strpos($url, '#', $queryPosition);
        $prefix = $queryPosition === false ? $url : substr($url, 0, $queryPosition);
        $fragment = $fragmentPosition === false ? '' : substr($url, $fragmentPosition);

        return $prefix . '?' . $query . $fragment;
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'headers'        => 'encrypted:array',
            'secret'         => 'encrypted',
            'verify_ssl'     => 'boolean',
            'is_active'      => 'boolean',
            'last_fired_at'  => 'immutable_datetime',
            'retry_attempts' => 'integer',
            'timeout'        => 'integer',
        ];
    }

    /** @return HasMany<WebhookDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class)->latest();
    }

    /**
     * Check if this webhook is referenced by any workflow rules.
     */
    public function isUsedInRules(): bool
    {
        return WorkflowRuleAction::query()
            ->where('webhook_id', $this->id)
            ->exists();
    }

    /**
     * Names of workflow rules using this webhook.
     *
     * @return array<string>
     */
    public function usedInRuleNames(): array
    {
        return WorkflowRuleAction::query()
            ->where('webhook_id', $this->id)
            ->with('rule')
            ->get()
            ->pluck('rule.name')
            ->filter()
            ->unique()
            ->values()
            ->all();
    }
}
