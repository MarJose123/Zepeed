<?php

declare(strict_types=1);

namespace Tests\Feature\Actions\App;

use App\Actions\App\ExecuteDangerAction;
use App\Models\Apprise;
use App\Models\MaintenanceWindow;
use App\Models\PingResult;
use App\Models\PingTarget;
use App\Models\Prometheus;
use App\Models\Provider;
use App\Models\ProviderSchedule;
use App\Models\SpeedResult;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Models\WorkflowRule;
use App\Models\WorkflowRuleAction;
use App\Models\WorkflowRuleCondition;
use Illuminate\Console\OutputStyle;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class ExecuteDangerActionTest extends TestCase
{
    use DatabaseMigrations;

    public function testResetConfigClearsCurrentConfigurationAndPreservesUsersAndSpeedResults(): void
    {
        $user = User::factory()->create();
        $provider = Provider::factory()->create();
        ProviderSchedule::factory()->create(['provider_slug' => $provider->slug]);
        $speedResult = SpeedResult::factory()->create();
        $webhook = Webhook::factory()->create();
        WebhookDelivery::query()->create([
            'webhook_id'   => $webhook->id,
            'event'        => 'test',
            'status_code'  => 200,
            'status_text'  => 'OK',
            'duration_ms'  => 10,
            'attempt'      => 1,
            'max_attempts' => 1,
            'success'      => true,
        ]);
        $apprise = Apprise::factory()->create();
        $pingTarget = PingTarget::factory()->create();
        PingResult::factory()->create(['ping_target_id' => $pingTarget->id]);
        $rule = WorkflowRule::factory()->create();
        WorkflowRuleCondition::factory()->create(['workflow_rule_id' => $rule->id]);
        $mailProviderId = (string) Str::uuid();
        $emailTemplateId = (string) Str::uuid();
        DB::table('mail_providers')->insert([
            'id'           => $mailProviderId,
            'driver'       => 'smtp',
            'label'        => 'Test SMTP',
            'priority'     => 1,
            'is_active'    => true,
            'config'       => '{}',
            'from_address' => 'alerts@example.test',
            'from_name'    => 'Zepeed',
            'created_at'   => now(),
            'updated_at'   => now(),
        ]);
        DB::table('email_templates')->insert([
            'id'            => $emailTemplateId,
            'name'          => 'Test template',
            'slug'          => 'test-template',
            'subject'       => 'Subject',
            'body'          => 'Body',
            'is_system'     => false,
            'template_type' => 'speedtest',
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);
        WorkflowRuleAction::factory()->create([
            'workflow_rule_id'  => $rule->id,
            'mail_provider_id'  => $mailProviderId,
            'email_template_id' => $emailTemplateId,
            'webhook_id'        => $webhook->id,
            'apprise_id'        => $apprise->id,
        ]);
        MaintenanceWindow::factory()->create();
        Prometheus::query()->create(['is_enabled' => true]);
        DB::table('settings')->insert([
            'id'         => (string) Str::uuid(),
            'key'        => 'site_name',
            'value'      => json_encode('Zepeed', JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        resolve(ExecuteDangerAction::class)->handle('reset_config');

        foreach ([
            'providers',
            'provider_schedules',
            'workflow_rules',
            'workflow_rule_conditions',
            'workflow_rule_actions',
            'mail_providers',
            'webhooks',
            'webhook_deliveries',
            'email_templates',
            'maintenance_windows',
            'settings',
            'apprises',
            'ping_targets',
            'prometheus',
        ] as $table) {
            $this->assertDatabaseCount($table, 0);
        }

        $this->assertModelExists($user);
        $this->assertModelExists($speedResult);
        $this->assertDatabaseCount('ping_results', 0);
    }

    public function testResetConfigRollsBackEarlierDeletesWhenALaterDeleteFails(): void
    {
        $provider = Provider::factory()->create();
        DB::table('settings')->insert([
            'id'         => (string) Str::uuid(),
            'key'        => 'site_name',
            'value'      => json_encode('Zepeed', JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::unprepared("CREATE TRIGGER reject_settings_delete BEFORE DELETE ON settings BEGIN SELECT RAISE(FAIL, 'blocked by regression test'); END");

        try {
            resolve(ExecuteDangerAction::class)->handle('reset_config');
            $this->fail('The reset should fail when deleting settings.');
        } catch (QueryException) {
        }

        $this->assertModelExists($provider);
        $this->assertDatabaseCount('settings', 1);
    }

    public function testFactoryResetPreservesMigrationHistory(): void
    {
        $migrationNames = DB::table('migrations')->orderBy('migration')->pluck('migration')->all();
        Schema::create('factory_reset_a_parent', static function (Blueprint $table): void {
            $table->id();
        });
        Schema::create('factory_reset_z_child', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('parent_id')->constrained('factory_reset_a_parent');
        });
        $parentId = DB::table('factory_reset_a_parent')->insertGetId([]);
        DB::table('factory_reset_z_child')->insert(['parent_id' => $parentId]);
        $webhook = Webhook::factory()->create();
        $rule = WorkflowRule::factory()->create();
        WorkflowRuleCondition::factory()->create(['workflow_rule_id' => $rule->id]);
        WorkflowRuleAction::factory()->create([
            'workflow_rule_id'  => $rule->id,
            'type'              => 'webhook',
            'webhook_id'        => $webhook->id,
        ]);
        $consoleKernel = resolve(Kernel::class);
        Artisan::shouldReceive('call')
            ->once()
            ->with('db:seed', ['--force' => true])
            ->andReturn(0);
        Artisan::shouldReceive('call')
            ->once()
            ->with('migrate:rollback', [], Mockery::any())
            ->andReturnUsing(fn (string $command, array $parameters, ?OutputStyle $outputBuffer): int => $consoleKernel->call($command, $parameters, $outputBuffer));

        resolve(ExecuteDangerAction::class)->handle('factory_reset');

        $this->assertSame($migrationNames, DB::table('migrations')->orderBy('migration')->pluck('migration')->all());
        $this->assertDatabaseCount('webhooks', 0);
        $this->assertDatabaseCount('workflow_rules', 0);
        $this->assertDatabaseCount('workflow_rule_conditions', 0);
        $this->assertDatabaseCount('workflow_rule_actions', 0);
        $this->assertDatabaseCount('factory_reset_a_parent', 0);
        $this->assertDatabaseCount('factory_reset_z_child', 0);
    }

    public function testFactoryResetRestoresForeignKeysWhenSeedingFails(): void
    {
        $webhook = Webhook::factory()->create();
        $rule = WorkflowRule::factory()->create();
        $action = WorkflowRuleAction::factory()->create([
            'workflow_rule_id'  => $rule->id,
            'type'              => 'webhook',
            'webhook_id'        => $webhook->id,
        ]);
        $consoleKernel = resolve(Kernel::class);
        Artisan::shouldReceive('call')
            ->once()
            ->with('db:seed', ['--force' => true])
            ->andThrow(new RuntimeException('Seeding failed.'));
        Artisan::shouldReceive('call')
            ->once()
            ->with('migrate:rollback', [], Mockery::any())
            ->andReturnUsing(fn (string $command, array $parameters, ?OutputStyle $outputBuffer): int => $consoleKernel->call($command, $parameters, $outputBuffer));

        try {
            resolve(ExecuteDangerAction::class)->handle('factory_reset');
            $this->fail('The factory reset should fail when seeding fails.');
        } catch (RuntimeException) {
        }

        $this->assertModelExists($webhook);
        $this->assertModelExists($rule);
        $this->assertModelExists($action);
        $this->assertSame(1, (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys);
    }
}
