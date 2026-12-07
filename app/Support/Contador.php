<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Números consecutivos que no se repiten aunque dos peticiones los pidan a la vez.
 *
 * "Leer el mayor + 1" no basta: dos altas simultáneas leen el MISMO mayor, salen con el
 * mismo número y la segunda revienta en el índice único. Aquí el número lo asigna un único
 * UPDATE sobre la fila de la clave, que MySQL serializa: la segunda petición espera a la
 * primera y recibe el siguiente. Es el mismo modismo que MovimientoInventario::apartarNumerosNota
 * (un UPDATE, sin SELECT … FOR UPDATE previo, para no caer en deadlock).
 *
 * $minimo es el mayor número YA usado de verdad: si el contador quedó atrás (filas importadas
 * o creadas a mano), GREATEST lo pone al día y nunca entrega uno ocupado.
 *
 * Dentro de una transacción la fila queda bloqueada hasta el commit, y si la transacción se
 * revierte el número vuelve: no quedan huecos por altas fallidas.
 */
class Contador
{
    public static function siguiente(string $clave, int $minimo = 0): int
    {
        $sql = 'UPDATE contadores SET VALOR = LAST_INSERT_ID(GREATEST(VALOR, ?) + 1), updated_at = ? WHERE CLAVE = ?';

        if (DB::update($sql, [$minimo, now(), $clave]) === 0) {
            // Clave sin fila. Las de uso real (TRASPASO, PRODUCTO) las crea la migración:
            // crearla aquí con varias peticiones a la vez puede trabar a MySQL. insertOrIgnore
            // por si dos la crean; el número lo da siempre el UPDATE.
            DB::table('contadores')->insertOrIgnore(['CLAVE' => $clave, 'VALOR' => 0, 'created_at' => now(), 'updated_at' => now()]);
            DB::update($sql, [$minimo, now(), $clave]);
        }

        return (int) DB::selectOne('SELECT LAST_INSERT_ID() AS n')->n;
    }
}
