<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('webhooks', static function (Blueprint $table): void {
            $table->longText('headers')->nullable()->change();
        });

        DB::table('webhooks')
            ->whereNotNull('headers')
            ->orderBy('id')
            ->eachById(static function (object $webhook): void {
                $headers = json_decode((string) $webhook->headers, true, flags: JSON_THROW_ON_ERROR);

                if (! is_array($headers)) {
                    throw new RuntimeException('Webhook headers must be a JSON array.');
                }

                DB::table('webhooks')
                    ->where('id', $webhook->id)
                    ->update(['headers' => Crypt::encryptString((string) $webhook->headers)]);
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('webhooks')
            ->whereNotNull('headers')
            ->orderBy('id')
            ->eachById(static function (object $webhook): void {
                DB::table('webhooks')
                    ->where('id', $webhook->id)
                    ->update(['headers' => Crypt::decryptString((string) $webhook->headers)]);
            });

        Schema::table('webhooks', static function (Blueprint $table): void {
            $table->json('headers')->nullable()->change();
        });
    }
};
