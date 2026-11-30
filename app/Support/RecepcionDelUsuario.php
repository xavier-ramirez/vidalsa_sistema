<?php

namespace App\Support;

use App\Models\Almacen;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * A qué pantalla de Recepción entra cada usuario. Fuente ÚNICA de la regla, para que la
 * bandeja (TraspasoController::index) y el enlace del menú (estructura_base) no la escriban
 * dos veces:
 *   · almacén propio GENERAL  → "Entrada por ODC" (recepcion/nueva): compra por orden de compra.
 *   · almacén propio PROYECTO → la bandeja "Reposición del general".
 *   · GLOBAL sin almacén propio → la bandeja en «Todos».
 *
 * El menú enlaza directo a la pantalla que toca (antes iba a /recepcion y el servidor
 * redirigía: dos viajes en cada apertura, y la ODC no podía abrir desde la pantalla
 * guardada ni sin internet).
 */
class RecepcionDelUsuario
{
    /** Sube al guardar o borrar un almacén y al cambiar sus frentes: la regla depende de eso. */
    public const VERSION = 'almacenes_ver';

    /**
     * Se tocó un almacén o sus frentes: el enlace del menú se recalcula. Después del COMMIT:
     * con la versión subida antes, otra petición podía leer el estado viejo (aún sin
     * confirmar) y guardarlo con la versión nueva. CacheVersion::bump sube una vez por
     * petición, así que el primero que corre ya ve todo confirmado.
     */
    public static function cambiaronAlmacenes(): void
    {
        \Illuminate\Support\Facades\DB::afterCommit(fn () => CacheVersion::bump(self::VERSION));
    }

    /**
     * El almacén PROPIO del usuario (el ligado a su frente, Usuario::almacenPorDefecto)
     * entre los que ve, o null. También lo usa nuevaEntrada() para elegir su almacén.
     *
     * @param Collection $almacenes  los visibles (Almacen::visiblesPara)
     */
    public static function almacenPropio($user, Collection $almacenes): ?Almacen
    {
        $id = $user?->almacenPorDefecto();
        return $id ? $almacenes->firstWhere('ID_ALMACEN', (int) $id) : null;
    }

    /**
     * El almacén con que se decide la pantalla: el propio; un LOCAL sin él usa el primero
     * que ve (la lista va por TIPO y NOMBRE); un GLOBAL sin él no tiene → null.
     */
    public static function almacenDeEntrada($user, Collection $almacenes): ?Almacen
    {
        $propio = self::almacenPropio($user, $almacenes);
        if (!$propio && !Almacen::usuarioEsGlobal($user)) {
            $propio = $almacenes->first();
        }
        return $propio;
    }

    /** ¿Su Recepción es la Entrada por ODC? (y no la bandeja). */
    public static function entraAOdc($user, ?Collection $almacenes = null): bool
    {
        $almacenes ??= Almacen::visiblesPara($user)->orderBy('TIPO')->orderBy('NOMBRE')->get(['ID_ALMACEN', 'NOMBRE', 'TIPO']);
        return self::almacenDeEntrada($user, $almacenes)?->TIPO === Almacen::TIPO_GENERAL;
    }

    /**
     * La URL de "Recepción" del menú, cacheada por usuario: se pinta en TODAS las páginas y
     * entraAOdc() cuesta 3 consultas. La clave lleva la huella de acceso (frentes, niveles)
     * y la versión de los almacenes, así un cambio de cualquiera de los dos se ve al instante.
     */
    public static function urlMenu($user): string
    {
        if (!$user) return route('almacen.recepcion.index');
        try {
            $ver  = CacheVersion::current(self::VERSION);
            $odc  = Cache::remember(
                "recepcion_odc_u{$user->ID_USUARIO}_{$user->huellaAcceso()}_v{$ver}",
                120,
                fn () => self::entraAOdc($user) ? 1 : 0
            );
        } catch (\Throwable $e) {
            // Sin caché o sin tablas: el enlace de siempre; la bandeja redirige si toca.
            \Illuminate\Support\Facades\Log::warning('RecepcionDelUsuario::urlMenu: ' . $e->getMessage());
            $odc = 0;
        }
        return route($odc ? 'almacen.recepcion.nueva' : 'almacen.recepcion.index');
    }
}
