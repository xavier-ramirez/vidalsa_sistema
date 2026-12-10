<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Devuelve gps_lecturas.SENAL donde 2026_12_10_090000 la haya borrado. Borrarla en el MISMO
 * despliegue que deja de usarla era un riesgo: volver al código anterior (que la lee y la escribe)
 * daría error en el mapa y en las lecturas. El código ya no la usa; se borra en una migración
 * posterior, con Schema::hasColumn, cuando ese código anterior ya no pueda volver.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('gps_lecturas') && !Schema::hasColumn('gps_lecturas', 'SENAL')) {
            Schema::table('gps_lecturas', function (Blueprint $table) {
                $table->dateTime('SENAL')->nullable()->after('KM');
            });
        }
    }

    public function down(): void
    {
        // Nada: 2026_12_10_090000 la vuelve a quitar en su propio down/up.
    }
};
