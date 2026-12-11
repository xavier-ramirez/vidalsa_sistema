<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo anclado a un equipo (las máquinas de soldar con su camión) viaja con él y deja su propio
 * registro; ID_MOV_HOST lo ata al registro del camión. Así el historial lo muestra dentro de
 * la tarjeta del camión y «Deshacer» el camión devuelve también sus máquinas.
 *
 * Sin clave foránea a propósito: un ON DELETE CASCADE no dispara los triggers de la tabla y
 * las copias locales no se enterarían del borrado. Los registros atados se borran en código.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('movilizacion_historial', 'ID_MOV_HOST')) return;
        Schema::table('movilizacion_historial', function (Blueprint $table) {
            $table->unsignedBigInteger('ID_MOV_HOST')->nullable()->after('ID_AUXILIAR')->index();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('movilizacion_historial', 'ID_MOV_HOST')) return;
        Schema::table('movilizacion_historial', function (Blueprint $table) {
            $table->dropIndex(['ID_MOV_HOST']);
            $table->dropColumn('ID_MOV_HOST');
        });
    }
};
