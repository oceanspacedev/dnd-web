<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kpi_reminder_settings', function (Blueprint $table) {
            $table->enum('type', ['pembuatan_kpi', 'pengisian_kpi', 'penilaian'])
                ->default('pengisian_kpi')
                ->change();
        });
    }

    public function down(): void
    {
        // Aturan penilaian tidak punya padanan di enum lama; hapus (soft delete tidak cukup karena nilai enum).
        DB::table('kpi_reminder_settings')->where('type', 'penilaian')->delete();

        Schema::table('kpi_reminder_settings', function (Blueprint $table) {
            $table->enum('type', ['pembuatan_kpi', 'pengisian_kpi'])
                ->default('pengisian_kpi')
                ->change();
        });
    }
};
