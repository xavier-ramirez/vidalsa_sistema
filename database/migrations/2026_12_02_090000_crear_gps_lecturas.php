<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lecturas del GPS que el servidor toma solo, 4 veces al día (gps:lecturas, ver
 * App\Services\GpsLecturas::HORAS): el kilometraje de cada equipo y cuándo se leyó. Con ellas
 * sale la VELOCIDAD PROMEDIO de la ficha del GPS (pedido del cliente, 02-12-2026), que GPS51
 * no da por el enlace compartido. Se guardan 30 días.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('gps_lecturas')) {
            return;
        }
        Schema::create('gps_lecturas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('ID_EQUIPO');
            $table->decimal('KM', 12, 1);                 // kilometraje total del GPS
            $table->dateTime('SENAL')->nullable();        // última señal del GPS en ese momento
            $table->dateTime('LEIDO_EN');                 // cuándo lo leyó el servidor
            $table->index(['ID_EQUIPO', 'LEIDO_EN']);
            $table->index('LEIDO_EN');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gps_lecturas');
    }
};
