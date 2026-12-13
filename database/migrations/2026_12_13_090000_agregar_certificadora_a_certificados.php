<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quien certifico cada CERTIFICADO cargado (empresa certificadora).
 *
 * El sistema guardaba el PDF y su vencimiento, pero no la empresa que lo emitio; para saberlo
 * habia que abrir el documento. La llena de noche docs:leer-certificadoras, leyendo el PDF con
 * el OCR de Drive (App\Support\Certificadoras).
 *
 *   CERTIFICADORA     la empresa ("QA/QC INTERNATIONAL SERVICES, C.A.", ...)
 *   CERTIFICADORA_DE  el id de Drive del PDF del que se saco: si se carga otro certificado,
 *                     deja de coincidir con el enlace y esa noche se vuelve a leer.
 *
 * Equipos: en `documentacion`, junto al certificado (LINK_DOC_ADICIONAL).
 * Auxiliares: en `equipos_auxiliares`, junto a LINK_CERTIFICADO.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('documentacion', 'CERTIFICADORA')) {
            Schema::table('documentacion', function (Blueprint $table) {
                $table->string('CERTIFICADORA', 120)->nullable()->after('LINK_DOC_ADICIONAL');
                $table->string('CERTIFICADORA_DE', 100)->nullable()->after('CERTIFICADORA');
            });
        }
        if (!Schema::hasColumn('equipos_auxiliares', 'CERTIFICADORA')) {
            Schema::table('equipos_auxiliares', function (Blueprint $table) {
                $table->string('CERTIFICADORA', 120)->nullable()->after('LINK_CERTIFICADO');
                $table->string('CERTIFICADORA_DE', 100)->nullable()->after('CERTIFICADORA');
            });
        }
    }

    public function down(): void
    {
        foreach (['documentacion', 'equipos_auxiliares'] as $tabla) {
            if (Schema::hasColumn($tabla, 'CERTIFICADORA')) {
                Schema::table($tabla, fn (Blueprint $t) => $t->dropColumn(['CERTIFICADORA', 'CERTIFICADORA_DE']));
            }
        }
    }
};
