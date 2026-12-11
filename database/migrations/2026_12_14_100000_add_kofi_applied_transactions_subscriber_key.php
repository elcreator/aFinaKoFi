<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ties a counted transaction to its subscriber key (the HMAC, never the email), so a subject request that
 * names only a transaction id still finds the subscription after the retention scrub removed the email.
 * Rows from before this column are filled when their event is scrubbed; erasure clears the key.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('kofi_applied_transactions') && !Schema::hasColumn('kofi_applied_transactions', 'subscriber_key')) {
            Schema::table('kofi_applied_transactions', function (Blueprint $table) {
                $table->char('subscriber_key', 64)->nullable();
                $table->index(['connection_id', 'subscriber_key'], 'kofi_applied_tx_subscriber');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('kofi_applied_transactions', 'subscriber_key')) {
            Schema::table('kofi_applied_transactions', function (Blueprint $table) {
                $table->dropIndex('kofi_applied_tx_subscriber');
                $table->dropColumn('subscriber_key');
            });
        }
    }
};
