<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs;

use App\Jobs\CallSafeWebhookJob;
use App\Models\Webhook;
use App\Services\WebhookService;
use App\Services\WebhookUrlGuard;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CallSafeWebhookJobTest extends TestCase
{
    use RefreshDatabase;

    public function testQueuedDeliveryDoesNotFollowRedirectsOrUseProxies(): void
    {
        $history = [];
        $handler = new MockHandler([
            new GuzzleResponse(302, ['Location' => 'http://127.0.0.1/admin']),
            new GuzzleResponse(200),
        ]);
        $stack = HandlerStack::create($handler);
        $stack->push(Middleware::history($history));
        $this->app->instance(Client::class, new Client(['handler' => $stack]));
        $this->app->instance(
            WebhookUrlGuard::class,
            new WebhookUrlGuard(static fn (string $host): array => ['93.184.216.34']),
        );

        $this->makeWebhookJob()->handle();

        $this->assertCount(1, $history);
        $this->assertSame('https://hooks.example.test/receive', (string) $history[0]['request']->getUri());
        $this->assertFalse($history[0]['options']['allow_redirects']);
        $this->assertSame(['no' => ['*']], $history[0]['options']['proxy']);
        $this->assertArrayNotHasKey('curl', $history[0]['options']);
    }

    public function testQueuedDeliveryAllowsAPrivateDnsAnswer(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new GuzzleResponse(200)]));
        $stack->push(Middleware::history($history));
        $this->app->instance(Client::class, new Client(['handler' => $stack]));
        $this->app->instance(
            WebhookUrlGuard::class,
            new WebhookUrlGuard(static fn (string $host): array => ['127.0.0.1']),
        );

        $this->makeWebhookJob()->handle();

        $this->assertCount(1, $history);
        $this->assertFalse($history[0]['options']['allow_redirects']);
        $this->assertSame(['no' => ['*']], $history[0]['options']['proxy']);
    }

    public function testQueuedPayloadEncryptsCustomWebhookHeaders(): void
    {
        $this->app->instance(
            WebhookUrlGuard::class,
            new WebhookUrlGuard(static fn (string $host): array => ['93.184.216.34']),
        );
        config()->set('queue.default', 'database');
        $webhook = Webhook::factory()->create([
            'url'     => 'https://hooks.example.test/receive',
            'headers' => [['key' => 'Authorization', 'value' => 'queue-persisted-secret']],
        ]);

        resolve(WebhookService::class)->dispatch($webhook, 'test.event', []);

        $payload = (string) DB::table('jobs')->value('payload');

        $this->assertNotSame('', $payload);
        $this->assertStringNotContainsString('queue-persisted-secret', $payload);
    }

    private function makeWebhookJob(): CallSafeWebhookJob
    {
        $job = new CallSafeWebhookJob;
        $job->webhookUrl = 'https://hooks.example.test/receive';
        $job->httpVerb = 'POST';
        $job->requestTimeout = 5;
        $job->verifySsl = true;
        $job->tries = 1;
        $job->throwExceptionOnFailure = false;
        $job->payload = ['event' => 'test'];

        return $job;
    }
}
