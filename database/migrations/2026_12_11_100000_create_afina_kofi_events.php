<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accepted Ko-fi events with the verification token removed, kept until an event handler has
 * processed them: the kernel stores no bodies by default, so this is the only copy of the data.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('afina_kofi_events')) {
            return;
        }

        Schema::create('afina_kofi_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->char('connection_id', 36);
            $table->string('dedup_key', 128);
            $table->string('environment', 32);
            $table->string('type', 64);
            $table->string('message_id', 100);
            $table->string('kofi_transaction_id', 100);
            $table->longText('payload');
            $table->string('status', 16); // pending|processed|quarantined
            $table->timestamp('received_at', 3);
            $table->timestamp('processed_at', 3)->nullable();
            $table->timestamp('erased_at', 3)->nullable(); // data subject erasure scrubbed the payload
            $table->string('erasure_id', 64)->nullable();
            $table->timestamps(3);

            $table->unique(['connection_id', 'dedup_key'], 'afina_kofi_events_dedup');
            $table->index(['status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('afina_kofi_events');
    }
};
