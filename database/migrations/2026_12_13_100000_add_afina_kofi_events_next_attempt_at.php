<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** When a failed pending event may be retried; null = now. */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasColumn('afina_kofi_events', 'next_attempt_at')) {
            return;
        }

        Schema::table('afina_kofi_events', function (Blueprint $table) {
            $table->timestamp('next_attempt_at', 3)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('afina_kofi_events', function (Blueprint $table) {
            $table->dropIndex(['next_attempt_at']);
            $table->dropColumn('next_attempt_at');
        });
    }
};
