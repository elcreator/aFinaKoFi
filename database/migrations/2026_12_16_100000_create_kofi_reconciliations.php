<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The last export reconciliation per connection: counts and transaction ids, no personal data. */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('kofi_reconciliations')) {
            Schema::create('kofi_reconciliations', function (Blueprint $table) {
                $table->char('connection_id', 36);
                $table->string('environment', 32);
                $table->unsignedBigInteger('ran_at');
                $table->unsignedInteger('created')->default(0);
                $table->unsignedInteger('existing')->default(0);
                $table->unsignedInteger('skipped')->default(0);
                $table->unsignedInteger('mismatched')->default(0);
                $table->unsignedInteger('missing')->default(0);
                $table->mediumText('details')->nullable();

                $table->primary(['connection_id', 'environment'], 'kofi_reconciliations_pk');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('kofi_reconciliations');
    }
};
