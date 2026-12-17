<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Enums\TokenAbility;
use App\Mcp\Servers\ZepeedServer;
use App\Mcp\Tools\CreateWebhook;
use App\Mcp\Tools\DeleteWebhook;
use App\Mcp\Tools\ListWebhooks;
use App\Mcp\Tools\TestWebhook;
use App\Mcp\Tools\UpdateWebhook;
use App\Models\Webhook;
use App\Services\WebhookUrlGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WebhookToolsTest extends TestCase
{
    use ActsAsMcpUser, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(
            WebhookUrlGuard::class,
            new WebhookUrlGuard(static fn (string $host): array => ['93.184.216.34']),
        );
    }

    public function testCreateWebhook(): void
    {
        $user = $this->mcpUser([TokenAbility::WebhooksCreate->value]);

        $response = ZepeedServer::actingAs($user)
            ->tool(CreateWebhook::class, [
                'name'    => 'Status page',
                'url'     => 'https://example.com/hooks/zepeed?token=create-query-secret',
                'method'  => 'POST',
                'timeout' => 15,
                'headers' => [['key' => 'X-Api-Key', 'value' => 'create-header-secret']],
            ]);

        $response
            ->assertOk()
            ->assertHasNoErrors()
            ->assertStructuredContent(function ($json) {
                $json->where('success', true)
                    ->where('webhook.name', 'Status page')
                    ->where('webhook.url', 'https://example.com/hooks/zepeed?token=********')
                    ->where('webhook.has_headers', true)
                    ->etc();
            })
            ->assertDontSee('create-header-secret');
        $response->assertDontSee('create-query-secret');

        $this->assertDatabaseHas('webhooks', ['name' => 'Status page']);
    }

    public function testListWebhooks(): void
    {
        $user = $this->mcpUser([TokenAbility::WebhooksView->value]);
        Webhook::factory()->count(3)->create();

        $response = ZepeedServer::actingAs($user)
            ->tool(ListWebhooks::class, ['per_page' => 10, 'page' => 1]);

        $response
            ->assertOk()
            ->assertHasNoErrors()
            ->assertStructuredContent(function ($json) {
                $json->has('data', 3)
                    ->where('pagination.total', 3)
                    ->etc();
            });
    }

    public function testWebhookSecretIsNeverExposed(): void
    {
        $user = $this->mcpUser([TokenAbility::WebhooksView->value]);
        $webhook = Webhook::factory()->withSecret()->create([
            'name'    => 'Secret webhook',
            'url'     => 'https://example.com/hooks?token=mcp-query-secret',
            'headers' => [['key' => 'Authorization', 'value' => 'mcp-header-secret']],
        ]);

        $response = ZepeedServer::actingAs($user)
            ->tool(ListWebhooks::class, ['per_page' => 10, 'page' => 1]);

        $response
            ->assertOk()
            ->assertHasNoErrors();

        // The tool's text content is the JSON-encoded structured payload (the
        // wire form) — only credential-presence indicators are exposed.
        $response
            ->assertSee('"has_secret":true')
            ->assertSee('"has_headers":true')
            ->assertSee('"url":"https://example.com/hooks?token=********"')
            ->assertDontSee($webhook->secret)
            ->assertDontSee('mcp-query-secret')
            ->assertDontSee('mcp-header-secret');
    }

    public function testUpdatingAMaskedWebhookUrlPreservesTheQueryValuesForDelivery(): void
    {
        $user = $this->mcpUser([
            TokenAbility::WebhooksView->value,
            TokenAbility::WebhooksUpdate->value,
        ]);
        $originalUrl = 'https://example.com/hooks?token=mcp-update-secret&region=west';
        $redactedUrl = 'https://example.com/hooks?token=********&region=********';
        $webhook = Webhook::factory()->create(['url' => $originalUrl]);

        $listResponse = ZepeedServer::actingAs($user)
            ->tool(ListWebhooks::class, ['per_page' => 10, 'page' => 1]);

        $listResponse
            ->assertOk()
            ->assertHasNoErrors()
            ->assertStructuredContent(fn ($json) => $json
                ->where('data.0.url', $redactedUrl)
                ->etc()
            )
            ->assertDontSee('mcp-update-secret');

        $updateResponse = ZepeedServer::actingAs($user)
            ->tool(UpdateWebhook::class, ['id' => $webhook->id, 'url' => $redactedUrl]);

        $updateResponse
            ->assertOk()
            ->assertHasNoErrors()
            ->assertStructuredContent(fn ($json) => $json
                ->where('webhook.url', $redactedUrl)
                ->etc()
            )
            ->assertDontSee('mcp-update-secret');

        $this->assertSame($originalUrl, $webhook->fresh()->url);
    }

    public function testUpdateWebhook(): void
    {
        $user = $this->mcpUser([TokenAbility::WebhooksUpdate->value]);
        $webhook = Webhook::factory()->create(['name' => 'Original']);

        $response = ZepeedServer::actingAs($user)
            ->tool(UpdateWebhook::class, [
                'id'   => $webhook->id,
                'name' => 'Renamed',
            ]);

        $response
            ->assertOk()
            ->assertHasNoErrors()
            ->assertStructuredContent(function ($json) {
                $json->where('webhook.name', 'Renamed')
                    ->etc();
            });

        $this->assertSame('Renamed', $webhook->refresh()->name);
    }

    public function testUpdatingWebhookWithBlankSecretPreservesExistingSecret(): void
    {
        $user = $this->mcpUser([TokenAbility::WebhooksUpdate->value]);
        $webhook = Webhook::factory()->create(['secret' => 'existing-mcp-signing-secret']);

        $response = ZepeedServer::actingAs($user)
            ->tool(UpdateWebhook::class, [
                'id'     => $webhook->id,
                'secret' => '',
            ]);

        $response->assertOk()
            ->assertHasNoErrors()
            ->assertStructuredContent(fn ($json) => $json
                ->where('webhook.has_secret', true)
                ->etc()
            );
        $this->assertSame('existing-mcp-signing-secret', $webhook->fresh()->secret);
    }

    public function testCreateWebhookAllowsAnInternalIpAddress(): void
    {
        $user = $this->mcpUser([TokenAbility::WebhooksCreate->value]);

        $response = ZepeedServer::actingAs($user)
            ->tool(CreateWebhook::class, [
                'name'   => 'Internal target',
                'url'    => 'http://127.0.0.1/admin',
                'method' => 'POST',
            ]);

        $response->assertOk()
            ->assertHasNoErrors()
            ->assertStructuredContent(function ($json) {
                $json->where('webhook.url', 'http://127.0.0.1/admin')
                    ->etc();
            });
        $this->assertDatabaseHas('webhooks', ['name' => 'Internal target']);
    }

    public function testUpdateWebhookAllowsAnOfflineHostnameWithPrivateDnsAnswers(): void
    {
        $this->app->instance(
            WebhookUrlGuard::class,
            new WebhookUrlGuard(static fn (string $host): array => ['93.184.216.34', '10.0.0.8']),
        );
        $user = $this->mcpUser([TokenAbility::WebhooksUpdate->value]);
        $webhook = Webhook::factory()->create();

        $response = ZepeedServer::actingAs($user)
            ->tool(UpdateWebhook::class, [
                'id'  => $webhook->id,
                'url' => 'https://mixed.example.test/hook',
            ]);

        $response->assertOk()->assertHasNoErrors();
        $this->assertSame('https://mixed.example.test/hook', $webhook->refresh()->url);
    }

    public function testUpdatingMaskedHeadersPreservesTheExistingCredential(): void
    {
        $user = $this->mcpUser([TokenAbility::WebhooksUpdate->value]);
        $headers = [['key' => 'Authorization', 'value' => 'original-mcp-secret']];
        $webhook = Webhook::factory()->create(['headers' => $headers]);

        $response = ZepeedServer::actingAs($user)
            ->tool(UpdateWebhook::class, [
                'id'      => $webhook->id,
                'headers' => [['key' => 'Authorization', 'value' => '********']],
            ]);

        $response->assertOk()->assertHasNoErrors();
        $this->assertSame($headers, $webhook->refresh()->headers);
    }

    public function testDeleteWebhook(): void
    {
        $user = $this->mcpUser([TokenAbility::WebhooksDelete->value]);
        $webhook = Webhook::factory()->create();

        $response = ZepeedServer::actingAs($user)
            ->tool(DeleteWebhook::class, ['id' => $webhook->id]);

        $response
            ->assertOk()
            ->assertHasNoErrors();

        $this->assertDatabaseMissing('webhooks', ['id' => $webhook->id]);
    }

    public function testTestWebhookRecordsSuccessfulDelivery(): void
    {
        Http::fake(['*' => Http::response(['ok' => true], 200)]);

        $user = $this->mcpUser([TokenAbility::WebhooksTest->value]);
        $webhook = Webhook::factory()->create();

        $response = ZepeedServer::actingAs($user)
            ->tool(TestWebhook::class, ['id' => $webhook->id]);

        $response
            ->assertOk()
            ->assertHasNoErrors()
            ->assertStructuredContent(function ($json) {
                $json->where('success', true)
                    ->where('delivery.success', true)
                    ->etc();
            });

        $this->assertDatabaseHas('webhook_deliveries', [
            'webhook_id' => $webhook->id,
            'event'      => 'webhook.test',
            'success'    => true,
        ]);
    }

    public function testCreateWebhookRejectsInvalidUrl(): void
    {
        $user = $this->mcpUser([TokenAbility::WebhooksCreate->value]);

        $response = ZepeedServer::actingAs($user)
            ->tool(CreateWebhook::class, [
                'name'   => 'Broken',
                'url'    => 'not-a-url',
                'method' => 'POST',
            ]);

        $response->assertHasErrors();
        $this->assertDatabaseMissing('webhooks', ['name' => 'Broken']);
    }

    public function testTestWebhookReportsConnectionFailure(): void
    {
        Http::fake(['*' => Http::response('private-response-secret', 500)]);

        $user = $this->mcpUser([TokenAbility::WebhooksTest->value]);
        $webhook = Webhook::factory()->create(['timeout' => 1]);

        $response = ZepeedServer::actingAs($user)
            ->tool(TestWebhook::class, ['id' => $webhook->id]);

        $response
            ->assertOk()
            ->assertHasNoErrors()
            ->assertStructuredContent(function ($json) {
                $json->where('success', false)
                    ->where('delivery.success', false)
                    ->where('delivery.status_text', 'Request failed')
                    ->etc();
            })
            ->assertDontSee('private-response-secret');
    }

    public function testTestWebhookHidesTransportExceptionDetailsAndReturnsSafeDeliveryMetadata(): void
    {
        Http::fake(static fn () => throw new ConnectionException('transport-secret: host unavailable'));

        $user = $this->mcpUser([TokenAbility::WebhooksTest->value]);
        $webhook = Webhook::factory()->create(['timeout' => 1]);

        $response = ZepeedServer::actingAs($user)
            ->tool(TestWebhook::class, ['id' => $webhook->id]);

        $response
            ->assertOk()
            ->assertHasNoErrors()
            ->assertStructuredContent(function ($json) {
                $json->where('success', false)
                    ->where('message', 'Test delivery failed.')
                    ->where('delivery.success', false)
                    ->where('delivery.status_text', 'Connection failed')
                    ->where('delivery.status_code', null)
                    ->where('delivery.duration_ms', static fn ($duration): bool => is_int($duration) && $duration >= 0)
                    ->etc();
            })
            ->assertDontSee('transport-secret');
    }
}
