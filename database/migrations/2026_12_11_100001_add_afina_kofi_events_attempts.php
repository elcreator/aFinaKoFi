<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Failed handler attempts per stored event, the last failure as a short code, and the retention scrub. */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasColumn('afina_kofi_events', 'attempts')) {
            return;
        }

        Schema::table('afina_kofi_events', function (Blueprint $table) {
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('error', 64)->nullable(); // a code, never payload text
            $table->timestamp('scrubbed_at', 3)->nullable(); // retention removed the personal fields
        });
    }

    public function down(): void
    {
        Schema::table('afina_kofi_events', function (Blueprint $table) {
            $table->dropColumn(['attempts', 'error', 'scrubbed_at']);
        });
    }
};
