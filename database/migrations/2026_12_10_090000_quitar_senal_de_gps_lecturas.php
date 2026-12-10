<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * gps_lecturas.SENAL solo servía para el aviso "GPS sin señal desde…" del recuadro de Velocidad
 * promedio, que se quitó (10-12-2026): repetía la fecha que la ficha ya da en "Última señal".
 * Nadie más la leía, así que deja de guardarse.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('gps_lecturas') && Schema::hasColumn('gps_lecturas', 'SENAL')) {
            Schema::table('gps_lecturas', function (Blueprint $table) {
                $table->dropColumn('SENAL');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('gps_lecturas') && !Schema::hasColumn('gps_lecturas', 'SENAL')) {
            Schema::table('gps_lecturas', function (Blueprint $table) {
                $table->dateTime('SENAL')->nullable()->after('KM');
            });
        }
    }
};
