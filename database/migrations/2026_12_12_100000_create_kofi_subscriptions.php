<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Subscription state derived from payments (Ko-fi reports no cancellation). A subscriber is an
 * HMAC of the email under a per-connection secret, so no email is stored.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('kofi_subscriptions')) {
            Schema::create('kofi_subscriptions', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->char('connection_id', 36);
                $table->string('environment', 32);
                $table->char('subscriber_key', 64);
                $table->char('subscription_id', 36); // opaque id used in announced events
                $table->string('tier_name', 191)->nullable();
                $table->unsignedBigInteger('first_payment_at');
                $table->unsignedBigInteger('last_payment_at');
                $table->unsignedBigInteger('period_end'); // last payment + 1 month, before grace
                $table->string('status', 16); // active|lapsed
                $table->unsignedInteger('revision')->default(1);
                $table->timestamps(3);

                $table->unique(['connection_id', 'environment', 'subscriber_key'], 'kofi_subscriptions_subscriber');
                $table->index(['status', 'period_end']);
            });
        }

        if (!Schema::hasTable('kofi_activity')) {
            Schema::create('kofi_activity', function (Blueprint $table) {
                $table->char('connection_id', 36);
                $table->string('environment', 32);
                $table->unsignedBigInteger('last_event_at');

                $table->primary(['connection_id', 'environment']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('kofi_subscriptions');
        Schema::dropIfExists('kofi_activity');
    }
};
