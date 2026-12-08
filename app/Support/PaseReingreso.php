<?php

namespace App\Support;

use App\Models\Usuario;
use Illuminate\Support\Facades\DB;

/**
 * Pase de reingreso: lo que deja volver a tener sesión a quien entró SIN conexión.
 *
 * Al entrar sin internet la clave se comprueba en el equipo (offline-auth.js) y el servidor
 * no se entera: no hay sesión allá. Para que al volver la conexión los cambios suban sin
 * pedir la clave otra vez, el equipo guarda un pase que le dio el servidor cuando sí había
 * sesión, CIFRADO con la llave local (reingreso.js): sin la clave, en el equipo no se puede
 * leer. Al volver el servidor se canjea por una sesión (ReingresoController::reanudar).
 *
 * Un solo uso (cada canje entrega uno nuevo), vence a los DIAS días y deja de servir si la
 * clave cambia, el usuario se desactiva o tiene que cambiar la clave. Aquí solo se guarda
 * el hash.
 *
 * Atado al EQUIPO que lo pidió: se guarda el hash de su cookie httpOnly (BloqueoIp::COOKIE_EQUIPO),
 * que ningún script de la página puede leer. Un pase copiado a otro equipo no abre nada y, como
 * todo canje, se gasta: el equipo dueño pone su clave una vez y recibe otro. Tampoco se puede
 * renovar a sí mismo: el canje no adopta como siguiente el mismo pase (ReingresoController).
 *
 * El pase SIGUIENTE lo propone el equipo (`$propuesto`, 32 bytes al azar del navegador) y lo
 * guarda ANTES de pedirlo: si la señal se corta cuando el servidor ya gastó el anterior y la
 * respuesta no llega, el equipo ya tiene el que quedó vivo (reingreso.js prueba los dos). Antes
 * el pase nuevo solo viajaba en la respuesta: perderla dejaba al equipo sin pase y, al volver la
 * red, la barra «Vuelve a entrar» en vez de subir solo lo pendiente.
 */
final class PaseReingreso
{
    public const TABLA = 'pases_reingreso';

    public const DIAS = 30;

    /** Equipos con pase por usuario: al emitir uno más se borran los más viejos. */
    public const MAX_POR_USUARIO = 10;

    /**
     * Emite un pase nuevo. `$anterior` (el que el equipo tenía) se borra. `$propuesto`: el que
     * el equipo ya guardó; si ya está emitido a este usuario (el reintento de una respuesta que
     * no llegó) se devuelve tal cual.
     */
    public static function emitir(Usuario $usuario, string $equipo, ?string $anterior = null, ?string $propuesto = null): string
    {
        $pase = $propuesto !== null && self::formatoValido($propuesto) ? $propuesto : bin2hex(random_bytes(32));
        $yaEsta = self::reintento($usuario, $equipo, $anterior, $pase);
        if ($yaEsta === true) return $pase;
        if ($yaEsta === false) $pase = bin2hex(random_bytes(32));

        try {
            self::insertar($usuario, $equipo, $anterior, $pase);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            // Dos pedidos con el mismo propuesto a la vez (el primero seguía en curso cuando se
            // reintentó): el otro ya lo dejó puesto.
            if (self::reintento($usuario, $equipo, $anterior, $pase) !== true) throw $e;
        }

        return $pase;
    }

    /**
     * ¿El propuesto ya está emitido? null: no está. true: es de este usuario y SIGUE SIRVIENDO
     * (el reintento de una respuesta que no llegó; el anterior se borra). false: no se puede
     * usar (de otro usuario, de otro equipo, vencido o de antes de un cambio de clave): se borra
     * si es suyo y se emite uno al azar.
     */
    private static function reintento(Usuario $usuario, string $equipo, ?string $anterior, string $pase): ?bool
    {
        $fila = DB::table(self::TABLA)->where('HASH', self::hash($pase))->first(['ID_PASE', 'ID_USUARIO', 'EQUIPO', 'VENCE', 'CLAVE_V']);
        if (!$fila) return null;
        if ((int) $fila->ID_USUARIO !== (int) $usuario->ID_USUARIO) return false;
        if (now()->gte($fila->VENCE) || !hash_equals((string) $fila->CLAVE_V, $usuario->claveVersion())
            || !hash_equals((string) $fila->EQUIPO, self::hash($equipo))) {
            DB::table(self::TABLA)->where('ID_PASE', $fila->ID_PASE)->delete();
            return false;
        }
        if ($anterior !== null && $anterior !== '' && $anterior !== $pase) {
            DB::table(self::TABLA)->where('ID_USUARIO', $usuario->ID_USUARIO)->where('HASH', self::hash($anterior))->delete();
        }
        return true;
    }

    private static function insertar(Usuario $usuario, string $equipo, ?string $anterior, string $pase): void
    {
        DB::transaction(static function () use ($usuario, $equipo, $anterior, $pase) {
            $suyos = static fn () => DB::table(self::TABLA)->where('ID_USUARIO', $usuario->ID_USUARIO);

            $suyos()->where(static function ($q) use ($anterior) {
                $q->where('VENCE', '<', now());
                if ($anterior !== null && $anterior !== '') {
                    $q->orWhere('HASH', self::hash($anterior));
                }
            })->delete();

            DB::table(self::TABLA)->insert([
                'ID_USUARIO' => $usuario->ID_USUARIO,
                'EQUIPO'     => self::hash($equipo),
                'HASH'       => self::hash($pase),
                'CLAVE_V'    => $usuario->claveVersion(),
                'VENCE'      => now()->addDays(self::DIAS),
                'CREADO'     => now(),
            ]);

            $sobran = $suyos()->orderByDesc('ID_PASE')->skip(self::MAX_POR_USUARIO)->take(PHP_INT_MAX)->pluck('ID_PASE');
            if ($sobran->isNotEmpty()) {
                DB::table(self::TABLA)->whereIn('ID_PASE', $sobran)->delete();
            }
        });
    }

    /**
     * El usuario del pase, o null si no sirve. Solo sirve en el equipo que lo pidió ($equipo:
     * su cookie; null si el navegador no la trae). Se gasta igual sirva o no: uno robado y
     * probado no queda para después.
     */
    public static function canjear(string $pase, ?string $equipo): ?Usuario
    {
        if (!self::formatoValido($pase)) {
            return null;
        }

        return DB::transaction(static function () use ($pase, $equipo) {
            $fila = DB::table(self::TABLA)->where('HASH', self::hash($pase))->lockForUpdate()->first();
            if (!$fila) {
                return null;
            }
            DB::table(self::TABLA)->where('ID_PASE', $fila->ID_PASE)->delete();

            $usuario = Usuario::find($fila->ID_USUARIO);
            $sirve = $usuario
                && $equipo !== null
                && hash_equals((string) $fila->EQUIPO, self::hash($equipo))
                && now()->lt($fila->VENCE)
                && $usuario->ESTATUS !== 'INACTIVO'
                && !$usuario->REQUIERE_CAMBIO_CLAVE
                && hash_equals($fila->CLAVE_V, $usuario->claveVersion());

            return $sirve ? $usuario : null;
        });
    }

    public static function formatoValido(string $pase): bool
    {
        return (bool) preg_match('/^[a-f0-9]{64}$/', $pase);
    }

    private static function hash(string $pase): string
    {
        return hash('sha256', $pase);
    }
}
