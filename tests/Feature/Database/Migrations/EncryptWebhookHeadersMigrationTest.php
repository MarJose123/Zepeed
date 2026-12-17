<?php

declare(strict_types=1);

namespace Tests\Feature\Database\Migrations;

use App\Models\Webhook;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EncryptWebhookHeadersMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function testMigrationEncryptsExistingHeadersAndCanRestoreThemOnRollback(): void
    {
        $webhook = Webhook::factory()->create();
        $legacyHeaders = [['key' => 'Authorization', 'value' => 'legacy-header-secret']];
        Schema::table('webhooks', static function (Blueprint $table): void {
            $table->json('headers')->nullable()->change();
        });
        DB::table('webhooks')->where('id', $webhook->id)->update([
            'headers' => json_encode($legacyHeaders, JSON_THROW_ON_ERROR),
        ]);
        $migrationPath = database_path('migrations/2026_12_17_102305_encrypt_webhook_headers.php');
        $migration = require $migrationPath;

        $migration->up();

        $storedHeaders = (string) DB::table('webhooks')->where('id', $webhook->id)->value('headers');
        $this->assertStringNotContainsString('legacy-header-secret', $storedHeaders);
        $this->assertSame($legacyHeaders, $webhook->fresh()->headers);

        $migration->down();

        $restoredHeaders = json_decode(
            (string) DB::table('webhooks')->where('id', $webhook->id)->value('headers'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $this->assertSame($legacyHeaders, $restoredHeaders);

        $migration->up();
    }
}
