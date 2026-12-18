<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use App\Actions\App\ClearCacheAction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class GeneralSettingsControllerTest extends TestCase
{
    use RefreshDatabase;

    public function testProductionSettingsFailureShowsGenericNotificationAndLogsNoExceptionMessage(): void
    {
        config()->set('app.env', 'production');
        Artisan::shouldReceive('call')
            ->once()
            ->with('down', Mockery::type('array'))
            ->andThrow(new RuntimeException('Sensitive settings failure detail'));
        Log::spy();

        $response = $this->actingAs(User::factory()->create())
            ->patch(route('speedtest.general-settings.update'), $this->validSettingsPayload());

        $response->assertRedirect();
        $this->assertSame('Failed to save settings.', session('inertia.flash_data.notification.message'));
        $this->assertStringNotContainsString('Sensitive settings failure detail', serialize(session('inertia.flash_data')));
        Log::shouldHaveReceived('error')
            ->once()
            ->withArgs(static fn (string $message, array $context): bool => $message === 'Failed to update general settings.'
                && ($context['exception_class'] ?? null) === RuntimeException::class
                && ! array_key_exists('exception_message', $context));
    }

    public function testLocalSettingsFailureRetainsDiagnosticMessage(): void
    {
        config()->set('app.env', 'local');
        Artisan::shouldReceive('call')
            ->once()
            ->with('down', Mockery::type('array'))
            ->andThrow(new RuntimeException('Useful local diagnostic'));
        Log::spy();

        $this->actingAs(User::factory()->create())
            ->patch(route('speedtest.general-settings.update'), $this->validSettingsPayload())
            ->assertRedirect();

        $this->assertSame(
            'Failed to save settings: Useful local diagnostic',
            session('inertia.flash_data.notification.message'),
        );
        Log::shouldHaveReceived('error')->once();
    }

    public function testProductionCacheFailureShowsGenericNotification(): void
    {
        config()->set('app.env', 'production');
        $this->mock(ClearCacheAction::class)
            ->shouldReceive('handle')
            ->once()
            ->with('optimize:clear')
            ->andThrow(new RuntimeException('Sensitive cache failure detail'));
        Log::spy();

        $this->actingAs(User::factory()->create())
            ->post(route('speedtest.general-settings.cache.clear'), ['type' => 'optimize:clear'])
            ->assertRedirect();

        $this->assertSame('Failed to clear cache.', session('inertia.flash_data.notification.message'));
        $this->assertStringNotContainsString('Sensitive cache failure detail', serialize(session('inertia.flash_data')));
        Log::shouldHaveReceived('error')->once();
    }

    public function testProductionDangerActionFailureShowsGenericNotification(): void
    {
        config()->set('app.env', 'production');
        Artisan::shouldReceive('call')
            ->once()
            ->with('db:seed', ['--force' => true])
            ->andThrow(new RuntimeException('Sensitive danger failure detail'));
        Log::spy();

        $this->actingAs(User::factory()->create())
            ->post(route('speedtest.general-settings.danger'), ['action' => 'factory_reset'])
            ->assertRedirect();

        $this->assertSame('Operation failed.', session('inertia.flash_data.notification.message'));
        $this->assertStringNotContainsString('Sensitive danger failure detail', serialize(session('inertia.flash_data')));
        Log::shouldHaveReceived('error')->once();
    }

    public function testProductionRuntimeRejectsLocalApplicationEnvironmentSetting(): void
    {
        config()->set('app.env', 'production');

        $this->actingAs(User::factory()->create())
            ->patch(route('speedtest.general-settings.update'), [
                ...$this->validSettingsPayload(),
                'app_env' => 'local',
            ])
            ->assertSessionHasErrors('app_env');
    }

    /**
     * @return array<string, bool|int|string|null>
     */
    private function validSettingsPayload(): array
    {
        return [
            'app_url'                    => 'https://zepeed.example.test',
            'app_env'                    => 'production',
            'timezone'                   => 'UTC',
            'maintenance_enabled'        => true,
            'bypass_secret'              => null,
            'retry_after_value'          => 60,
            'retry_after_unit'           => 'seconds',
            'maintenance_redirect'       => null,
            'result_auto_purge'          => false,
            'result_retention_days'      => 90,
            'exempt_failed'              => false,
            'webhook_retention_days'     => 30,
            'webhook_extended_retention' => true,
        ];
    }
}
