<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Http\Resources\WebhookResource;
use App\Jobs\CallSafeWebhookJob;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\WebhookService;
use App\Services\WebhookUrlGuard;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(
            WebhookUrlGuard::class,
            new WebhookUrlGuard(static fn (string $host): array => ['93.184.216.34']),
        );
    }

    /**
     * Test that authenticated user can list webhooks.
     */
    public function testAuthenticatedUserCanListWebhooks(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-token');

        Webhook::factory()->count(3)->create();

        $response = $this->withHeader('Authorization', "Bearer {$token->plainTextToken}")
            ->getJson('/api/v1/webhooks');

        $response->assertOk()
            ->assertJsonStructure([
                'success',
                'code',
                'data' => [
                    '*' => [
                        'id',
                        'name',
                        'url',
                        'method',
                        'has_secret',
                        'headers',
                        'timeout',
                        'retry_attempts',
                        'verify_ssl',
                        'is_active',
                        'last_fired_at',
                        'created_at',
                    ],
                ],
                'meta' => [
                    'current_page',
                    'total',
                ],
                'links',
            ]);

        $this->assertEquals(3, $response['meta']['total']);
        $this->assertTrue($response['success']);
    }

    /**
     * Test that the secret is never exposed by the API.
     */
    public function testSecretIsNeverExposed(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-token');

        Webhook::factory()->withSecret()->create([
            'headers' => [['key' => 'Authorization', 'value' => 'header-secret-value']],
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$token->plainTextToken}")
            ->getJson('/api/v1/webhooks');

        $response->assertOk();
        $this->assertTrue($response['data'][0]['has_secret']);
        $this->assertTrue($response['data'][0]['has_headers']);
        $this->assertSame('********', $response['data'][0]['headers'][0]['value']);
        $this->assertArrayNotHasKey('secret', $response['data'][0]);
        $response->assertDontSee('header-secret-value');
    }

    public function testWebhookHeadersAreEncryptedAtRestAndRemainReadable(): void
    {
        $headers = [['key' => 'Authorization', 'value' => 'stored-header-secret']];
        $webhook = Webhook::factory()->create(['headers' => $headers]);

        $storedHeaders = (string) DB::table('webhooks')->where('id', $webhook->id)->value('headers');

        $this->assertStringNotContainsString('stored-header-secret', $storedHeaders);
        $this->assertSame($headers, $webhook->fresh()->headers);
    }

    /**
     * Test that an authenticated user can create a webhook.
     */
    public function testAuthenticatedUserCanCreateWebhook(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-token');

        $response = $this->withHeader('Authorization', "Bearer {$token->plainTextToken}")
            ->postJson('/api/v1/webhooks', [
                'name'           => 'CI Pipeline',
                'url'            => 'https://example.com/hooks/zepeed',
                'method'         => 'POST',
                'timeout'        => 30,
                'retry_attempts' => 3,
                'verify_ssl'     => true,
                'is_active'      => true,
            ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'CI Pipeline');

        $this->assertDatabaseHas('webhooks', ['name' => 'CI Pipeline']);
    }

    public function testAuthenticatedUserCanCreateWebhookWithPrivateDestination(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-token');

        $response = $this->withHeader('Authorization', "Bearer {$token->plainTextToken}")
            ->postJson('/api/v1/webhooks', [
                'name'   => 'Local monitor',
                'url'    => 'http://127.0.0.1:8080/hooks/zepeed',
                'method' => 'POST',
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.url', 'http://127.0.0.1:8080/hooks/zepeed');
    }

    /**
     * Test that webhook creation validates required fields.
     */
    public function testWebhookCreationValidatesRequiredFields(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-token');

        $response = $this->withHeader('Authorization', "Bearer {$token->plainTextToken}")
            ->postJson('/api/v1/webhooks', [
                'name' => '',
                'url'  => 'not-a-url',
            ]);

        $response->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonStructure(['errors' => ['name', 'url']]);
    }

    /**
     * Test that an authenticated user can view a single webhook.
     */
    public function testAuthenticatedUserCanViewWebhook(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-token');

        $webhook = Webhook::factory()->create(['name' => 'Deploy Hook']);

        $response = $this->withHeader('Authorization', "Bearer {$token->plainTextToken}")
            ->getJson("/api/v1/webhooks/{$webhook->id}");

        $response->assertOk()
            ->assertJsonPath('data.id', $webhook->id)
            ->assertJsonPath('data.name', 'Deploy Hook');
    }

    public function testWebhookReadResponsesRedactQueryValuesAndMaskedUpdatesPreserveDeliveryTarget(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-token');
        $originalUrl = 'https://example.com/hooks?token=read-secret&region=west';
        $redactedUrl = 'https://example.com/hooks?token=********&region=********';
        $webhook = Webhook::factory()->create(['url' => $originalUrl]);

        $showResponse = $this->withHeader('Authorization', "Bearer {$token->plainTextToken}")
            ->getJson("/api/v1/webhooks/{$webhook->id}");

        $showResponse->assertOk()
            ->assertJsonPath('data.url', $redactedUrl)
            ->assertDontSee('read-secret');

        $listResponse = $this->withHeader('Authorization', "Bearer {$token->plainTextToken}")
            ->getJson('/api/v1/webhooks');

        $listResponse->assertOk()
            ->assertJsonPath('data.0.url', $redactedUrl)
            ->assertDontSee('read-secret');

        $this->withHeader('Authorization', "Bearer {$token->plainTextToken}")
            ->patchJson("/api/v1/webhooks/{$webhook->id}", ['url' => $redactedUrl])
            ->assertOk()
            ->assertJsonPath('data.url', $redactedUrl)
            ->assertDontSee('read-secret');

        $this->assertSame($originalUrl, $webhook->fresh()->url);

        Bus::fake([CallSafeWebhookJob::class]);
        resolve(WebhookService::class)->dispatch($webhook->fresh(), 'test.event', []);

        Bus::assertDispatched(static fn (CallSafeWebhookJob $job): bool => $job->webhookUrl === $originalUrl);
    }

    public function testWebhookUpdateRestoresMaskedValuesByDecodedKeyWhenQueryParametersAreReordered(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-token');
        $originalUrl = 'https://example.com/hooks?token=stored%2Dtoken&region=west&client%5Fid=stored%20client';
        $webhook = Webhook::factory()->create(['url' => $originalUrl]);

        $response = $this->withHeader('Authorization', "Bearer {$token->plainTextToken}")
            ->patchJson("/api/v1/webhooks/{$webhook->id}", [
                'url' => 'https://example.com/hooks?client_id=********&region=********&token=********&changed=********',
            ]);

        $response->assertOk()
            ->assertJsonPath('data.url', 'https://example.com/hooks?client%5Fid=********&region=********&token=********&changed=********');
        $this->assertSame(
            'https://example.com/hooks?client%5Fid=stored%20client&region=west&token=stored%2Dtoken&changed=********',
            $webhook->fresh()->url,
        );
    }

    public function testWebhookUpdateRestoresDuplicateQueryValuesByOccurrence(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-token');
        $webhook = Webhook::factory()->create([
            'url' => 'https://example.com/hooks?tag=first%20tag&tag=second%2Ftag&region=west',
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$token->plainTextToken}")
            ->patchJson("/api/v1/webhooks/{$webhook->id}", [
                'url' => 'https://example.com/hooks?tag=********&region=********&tag=********',
            ]);

        $response->assertOk();
        $this->assertSame(
            'https://example.com/hooks?tag=first%20tag&region=west&tag=second%2Ftag',
            $webhook->fresh()->url,
        );
    }

    #[DataProvider('blankWebhookSecretPayloads')]
    public function testApiUpdatePreservesExistingSecretWhenSecretIsAbsentOrBlank(array $secretPayload): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-token');
        $webhook = Webhook::factory()->create(['secret' => 'existing-api-signing-secret']);

        $response = $this->withHeader('Authorization', "Bearer {$token->plainTextToken}")
            ->patchJson("/api/v1/webhooks/{$webhook->id}", [
                ...$secretPayload,
                'name' => 'Updated webhook',
            ]);

        $response->assertOk()
            ->assertJsonPath('data.name', 'Updated webhook')
            ->assertJsonPath('data.has_secret', true);
        $this->assertSame('existing-api-signing-secret', $webhook->fresh()->secret);
    }

    /**
     * @return array<string, array{array<string, string|null>}>
     */
    public static function blankWebhookSecretPayloads(): array
    {
        return [
            'omitted'    => [[]],
            'null'       => [['secret' => null]],
            'empty'      => [['secret' => '']],
            'whitespace' => [['secret' => '   ']],
        ];
    }

    public function testInertiaWebhookResourceRedactsQueryValues(): void
    {
        $webhook = Webhook::factory()->create([
            'url' => 'https://example.com/hooks?api_key=ui-query-secret',
        ]);

        $resource = (new WebhookResource($webhook))->resolve();

        $this->assertSame('https://example.com/hooks?api_key=********', $resource['url']);
        $this->assertStringNotContainsString('ui-query-secret', json_encode($resource, JSON_THROW_ON_ERROR));
    }

    /**
     * Test that an authenticated user can update a webhook.
     */
    public function testAuthenticatedUserCanUpdateWebhook(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-token');

        $webhook = Webhook::factory()->create(['name' => 'Old Name']);

        $response = $this->withHeader('Authorization', "Bearer {$token->plainTextToken}")
            ->patchJson("/api/v1/webhooks/{$webhook->id}", [
                'name'   => 'New Name',
                'method' => 'PUT',
            ]);

        $response->assertOk()
            ->assertJsonPath('data.name', 'New Name');

        $this->assertDatabaseHas('webhooks', ['id' => $webhook->id, 'name' => 'New Name']);
    }

    public function testUpdatingMaskedHeadersPreservesTheExistingCredential(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-token');
        $headers = [['key' => 'Authorization', 'value' => 'original-header-secret']];
        $webhook = Webhook::factory()->create(['headers' => $headers]);

        $this->withHeader('Authorization', "Bearer {$token->plainTextToken}")
            ->patchJson("/api/v1/webhooks/{$webhook->id}", [
                'headers' => [['key' => 'Authorization', 'value' => '********']],
            ])
            ->assertOk();

        $this->assertSame($headers, $webhook->fresh()->headers);
    }

    /**
     * Test that an authenticated user can delete a webhook.
     */
    public function testAuthenticatedUserCanDeleteWebhook(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-token');

        $webhook = Webhook::factory()->create();

        $response = $this->withHeader('Authorization', "Bearer {$token->plainTextToken}")
            ->deleteJson("/api/v1/webhooks/{$webhook->id}");

        $response->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('webhooks', ['id' => $webhook->id]);
    }

    /**
     * Test that a test delivery can be sent and is recorded.
     */
    public function testTestDeliveryIsSentAndRecorded(): void
    {
        Http::fake(['*' => Http::response('ok', 200)]);

        $user = User::factory()->create();
        $token = $user->createToken('test-token');

        $webhook = Webhook::factory()->create(['url' => 'https://example.com/hook']);

        $response = $this->withHeader('Authorization', "Bearer {$token->plainTextToken}")
            ->postJson("/api/v1/webhooks/{$webhook->id}/test");

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.success', true)
            ->assertJsonPath('data.status_code', 200);

        $this->assertDatabaseHas('webhook_deliveries', [
            'webhook_id' => $webhook->id,
            'event'      => 'webhook.test',
            'success'    => true,
        ]);
    }

    public function testPrivateWebhookTestDeliveryIsSentByTheApplication(): void
    {
        $sentRequests = [];
        Http::fake(static function (ClientRequest $request, array $options) use (&$sentRequests): PromiseInterface {
            $sentRequests[] = $request->url();

            return Http::response('ok', 200);
        });
        $user = User::factory()->create();
        $token = $user->createToken('test-token');
        $webhook = Webhook::factory()->create(['url' => 'http://127.0.0.1/hook']);

        $response = $this->withHeader('Authorization', "Bearer {$token->plainTextToken}")
            ->postJson("/api/v1/webhooks/{$webhook->id}/test");

        $response->assertOk()
            ->assertJsonPath('data.success', true)
            ->assertJsonPath('data.status_code', 200);
        $this->assertSame(['http://127.0.0.1/hook'], $sentRequests);
    }

    public function testSynchronousTestDeliveryAllowsPrivateAddressesAndDisablesRedirectsAndProxies(): void
    {
        $requestOptions = [];
        Http::fake(static function (ClientRequest $request, array $options) use (&$requestOptions): PromiseInterface {
            $requestOptions = $options;

            return Http::response('redirect', 302, ['Location' => 'http://127.0.0.1/admin']);
        });
        $webhook = Webhook::factory()->create(['url' => 'http://127.0.0.1/receive']);

        resolve(WebhookService::class)->sendTest($webhook);

        $this->assertFalse($requestOptions['allow_redirects']);
        $this->assertSame(['no' => ['*']], $requestOptions['proxy']);
        $this->assertArrayNotHasKey('curl', $requestOptions);
    }

    public function testWebhookDispatchQueuesTheGuardedDeliveryJob(): void
    {
        Bus::fake([CallSafeWebhookJob::class]);
        $webhook = Webhook::factory()->create(['url' => 'https://hooks.example.test/receive']);

        resolve(WebhookService::class)->dispatch($webhook, 'speedtest.failed', ['status' => 'failed']);

        Bus::assertDispatched(static fn (CallSafeWebhookJob $job): bool => $job->webhookUrl === 'https://hooks.example.test/receive');
    }

    /**
     * Test that a failed test delivery is recorded with success false.
     */
    public function testFailedTestDeliveryIsRecorded(): void
    {
        Http::fake(['*' => Http::response('private-remote-response', 500)]);

        $user = User::factory()->create();
        $token = $user->createToken('test-token');

        $webhook = Webhook::factory()->create(['url' => 'https://example.com/hook']);

        $response = $this->withHeader('Authorization', "Bearer {$token->plainTextToken}")
            ->postJson("/api/v1/webhooks/{$webhook->id}/test");

        $response->assertUnprocessable()
            ->assertJsonPath('data.success', false)
            ->assertJsonPath('data.status_code', 500)
            ->assertJsonPath('data.status_text', 'Request failed')
            ->assertJsonMissingPath('data.response_body')
            ->assertDontSee('private-remote-response');

        $this->assertDatabaseHas('webhook_deliveries', [
            'webhook_id'    => $webhook->id,
            'event'         => 'webhook.test',
            'response_body' => null,
        ]);
    }

    /**
     * Test that a connection failure during a test delivery is recorded
     * and returned with 422 instead of surfacing as a 500.
     */
    public function testConnectionFailureIsRecordedAndReturns422(): void
    {
        Http::fake(static fn () => throw new ConnectionException('Connection refused: transport-secret'));

        $user = User::factory()->create();
        $token = $user->createToken('test-token');

        $webhook = Webhook::factory()->create(['url' => 'https://example.com/hook']);

        $response = $this->withHeader('Authorization', "Bearer {$token->plainTextToken}")
            ->postJson("/api/v1/webhooks/{$webhook->id}/test");

        $response->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonPath('data.success', false)
            ->assertJsonPath('data.status_text', 'Connection failed')
            ->assertJsonPath('data.status_code', null)
            ->assertJsonMissingPath('data.response_body')
            ->assertDontSee('transport-secret');

        $this->assertIsInt($response->json('data.duration_ms'));

        $this->assertDatabaseHas('webhook_deliveries', [
            'webhook_id'    => $webhook->id,
            'event'         => 'webhook.test',
            'success'       => false,
            'status_code'   => null,
            'response_body' => null,
        ]);
    }

    /**
     * Test that delivery history is listed for a webhook.
     */
    public function testDeliveryHistoryIsListed(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-token');

        $webhook = Webhook::factory()->create();
        WebhookDelivery::query()->create([
            'webhook_id'    => $webhook->id,
            'event'         => 'speedtest.completed',
            'status_code'   => 200,
            'status_text'   => 'OK',
            'duration_ms'   => 120,
            'attempt'       => 1,
            'max_attempts'  => 1,
            'success'       => true,
            'response_body' => 'ok',
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$token->plainTextToken}")
            ->getJson("/api/v1/webhooks/{$webhook->id}/deliveries");

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id',
                        'webhook_id',
                        'event',
                        'status_code',
                        'success',
                        'created_at',
                    ],
                ],
            ]);

        $this->assertEquals(1, $response['meta']['total']);
        $this->assertSame('speedtest.completed', $response['data'][0]['event']);
    }

    /**
     * Test that a missing webhook returns 404.
     */
    public function testMissingWebhookReturns404(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-token');

        $response = $this->withHeader('Authorization', "Bearer {$token->plainTextToken}")
            ->getJson('/api/v1/webhooks/nonexistent-uuid');

        $response->assertNotFound()
            ->assertJsonPath('success', false);
    }

    /**
     * Test that unauthenticated request returns 401.
     */
    public function testUnauthenticatedRequestReturns401(): void
    {
        $response = $this->getJson('/api/v1/webhooks');

        $response->assertUnauthorized();
    }
}
