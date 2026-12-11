<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The last event time an operator dismissed the silence warning for; any later event clears it. */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('kofi_activity') && !Schema::hasColumn('kofi_activity', 'silence_dismissed_for')) {
            Schema::table('kofi_activity', function (Blueprint $table) {
                $table->unsignedBigInteger('silence_dismissed_for')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('kofi_activity', 'silence_dismissed_for')) {
            Schema::table('kofi_activity', function (Blueprint $table) {
                $table->dropColumn('silence_dismissed_for');
            });
        }
    }
};
