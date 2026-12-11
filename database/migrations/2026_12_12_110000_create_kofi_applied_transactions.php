<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Ko-fi transaction ids already counted into subscription state, so a replay never moves it twice. No personal data. */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('kofi_applied_transactions')) {
            Schema::create('kofi_applied_transactions', function (Blueprint $table) {
                $table->char('connection_id', 36);
                $table->string('environment', 32);
                $table->string('transaction_id', 191);

                $table->primary(['connection_id', 'environment', 'transaction_id'], 'kofi_applied_tx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('kofi_applied_transactions');
    }
};
