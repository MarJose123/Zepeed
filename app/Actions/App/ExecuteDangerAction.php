<?php

namespace App\Actions\App;

use App\Models\SpeedResult;
use App\Models\WebhookDelivery;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;

final class ExecuteDangerAction
{
    private const array ALLOWED = [
        'clear_results',
        'clear_log',
        'reset_config',
        'factory_reset',
    ];

    /** @var list<string> */
    private const array RESET_CONFIG_TABLES = [
        'workflow_rule_actions',
        'workflow_rule_conditions',
        'webhook_deliveries',
        'workflow_rules',
        'provider_schedules',
        'providers',
        'webhooks',
        'mail_providers',
        'email_templates',
        'maintenance_windows',
        'settings',
        'apprises',
        'ping_results',
        'ping_targets',
        'prometheus',
    ];

    /**
     * Dispatch the requested destructive operation.
     *
     * @throws InvalidArgumentException
     */
    public function handle(string $action): void
    {
        if (! in_array($action, self::ALLOWED, true)) {
            throw new InvalidArgumentException("Unknown danger action: {$action}");
        }

        match ($action) {
            'clear_results'  => self::clearResults(),
            'clear_log'      => self::clearLog(),
            'reset_config'   => $this->resetConfig(),
            'factory_reset'  => $this->factoryReset(),
        };
    }

    /**
     * Truncate all speedtest result rows.
     */
    private static function clearResults(): void
    {
        SpeedResult::query()->truncate();
    }

    /**
     * Truncate all webhook delivery log rows.
     */
    private static function clearLog(): void
    {
        WebhookDelivery::query()->truncate();
    }

    /** Remove configuration data while preserving speed results and users. */
    private function resetConfig(): void
    {
        DB::transaction(static function (): void {
            foreach (self::RESET_CONFIG_TABLES as $table) {
                DB::table($table)->delete();
            }
        });
    }

    /**
     * Factory reset: clear every table except users and migration history, then re-seed.
     *
     * Schema::getTables() replaces the previous `SHOW TABLES` raw query,
     * which only worked on MySQL/MariaDB — getTables() is implemented
     * natively for MySQL, MariaDB, PostgreSQL, and SQLite.
     */
    private function factoryReset(): void
    {
        $protected = ['users', 'password_reset_tokens', 'sessions', 'migrations'];

        Schema::withoutForeignKeyConstraints(static function () use ($protected): void {
            DB::transaction(static function () use ($protected): void {
                foreach (Schema::getTables() as $table) {
                    $name = $table['name'] ?? '';

                    if ($name !== '' && ! in_array($name, $protected, true)) {
                        DB::table($name)->delete();
                    }
                }

                if (Artisan::call('db:seed', ['--force' => true]) !== 0) {
                    throw new RuntimeException('Factory reset seeding failed.');
                }
            });
        });
    }
}
