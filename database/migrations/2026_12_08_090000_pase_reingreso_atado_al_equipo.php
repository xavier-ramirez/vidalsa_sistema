<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * El pase de reingreso queda atado al equipo que lo pidió (App\Support\PaseReingreso): EQUIPO es
 * el hash de la cookie httpOnly del navegador (BloqueoIp::COOKIE_EQUIPO), que ningún script de
 * la página puede leer. Copiado a otro equipo, el pase no abre nada.
 *
 * Los pases de antes no tienen equipo: se borran. Quien tenía uno, si al volver la conexión
 * estaba trabajando sin servidor, pone su clave una vez (la barra «Volvió la conexión… Entrar»);
 * desde ahí su equipo recibe uno atado.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('pases_reingreso', 'EQUIPO')) {
            Schema::table('pases_reingreso', function (Blueprint $table) {
                $table->char('EQUIPO', 64)->nullable()->after('ID_USUARIO')->index();
            });
        }
        DB::table('pases_reingreso')->whereNull('EQUIPO')->delete();
    }

    public function down(): void
    {
        if (Schema::hasColumn('pases_reingreso', 'EQUIPO')) {
            Schema::table('pases_reingreso', function (Blueprint $table) {
                $table->dropIndex(['EQUIPO']);
                $table->dropColumn('EQUIPO');
            });
        }
    }
};
