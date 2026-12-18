<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use App\Models\User;
use App\Models\Webhook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WebhookControllerTest extends TestCase
{
    use RefreshDatabase;

    public function testUpdatingWebhookWithBlankSecretPreservesExistingSecret(): void
    {
        $user = User::factory()->create();
        $webhook = Webhook::factory()->create([
            'secret' => 'existing-web-signing-secret',
        ]);

        $response = $this->actingAs($user)->patch(
            route('speedtest.integration.webhooks.update', $webhook),
            [
                'name'   => 'Updated webhook',
                'secret' => '',
            ],
        );

        $response->assertRedirect();
        $this->assertSame('Updated webhook', $webhook->fresh()->name);
        $this->assertSame('existing-web-signing-secret', $webhook->fresh()->secret);
    }
}
