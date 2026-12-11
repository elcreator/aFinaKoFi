<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Subscribers erased by a data subject request, as a SHA-256 digest of their subscriber key (itself an HMAC,
 * never the email) and no transaction id, so the retention scrub never ties their older transactions to them again.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('kofi_erased_subscribers')) {
            Schema::create('kofi_erased_subscribers', function (Blueprint $table) {
                $table->char('connection_id', 36);
                $table->string('environment', 32);
                $table->char('key_digest', 64);

                $table->primary(['connection_id', 'environment', 'key_digest']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('kofi_erased_subscribers');
    }
};
