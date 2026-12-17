<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\WebhookUrlGuard;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\TransferStats;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use InvalidArgumentException;
use Spatie\WebhookServer\CallWebhookJob as BaseCallWebhookJob;

final class CallSafeWebhookJob extends BaseCallWebhookJob implements ShouldBeEncrypted
{
    protected function createRequest(array $body): Response
    {
        if ($this->webhookUrl === null) {
            throw new InvalidArgumentException('Webhook destination URL is missing.');
        }

        if ($this->proxy !== null) {
            throw new InvalidArgumentException('Webhook proxies are disabled.');
        }

        $client = $this->getClient();

        $response = $client->request(strtoupper($this->httpVerb), $this->webhookUrl, array_merge(
            [
                'timeout'  => $this->requestTimeout,
                'verify'   => $this->verifySsl,
                'headers'  => $this->headers,
                'on_stats' => function (TransferStats $stats): void {
                    $this->transferStats = $stats;
                },
            ],
            $body,
            is_null($this->cert) ? [] : ['cert' => [$this->cert, $this->certPassphrase]],
            is_null($this->sslKey) ? [] : ['ssl_key' => [$this->sslKey, $this->sslKeyPassphrase]],
            resolve(WebhookUrlGuard::class)->requestOptions($this->webhookUrl),
        ));

        return $response instanceof Response
            ? $response
            : new Response(
                $response->getStatusCode(),
                $response->getHeaders(),
                $response->getBody(),
                $response->getProtocolVersion(),
                $response->getReasonPhrase(),
            );
    }
}
