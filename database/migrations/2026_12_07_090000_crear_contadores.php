<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Contadores atómicos por clave (App\Support\Contador): el número de envío (TR-…) y el código
 * de producto. Antes los dos salían de "el mayor que hay + 1", y dos altas a la vez leían el
 * mismo mayor y chocaban en el índice único. Las filas se crean aquí, en 0: el contador toma
 * el mayor real la primera vez que se usa. Crearlas al vuelo con varias peticiones a la vez
 * trababa a MySQL (deadlock al insertar la fila que todavía no existía).
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('contadores')) {
            return;
        }
        Schema::create('contadores', function (Blueprint $t) {
            $t->string('CLAVE', 40)->primary();
            $t->unsignedBigInteger('VALOR')->default(0);
            $t->timestamps();
        });
        foreach (['TRASPASO', 'PRODUCTO'] as $clave) {
            DB::table('contadores')->insert(['CLAVE' => $clave, 'VALOR' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('contadores');
    }
};
