<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Seguro contra la configuracion CACHEADA.
     *
     * phpunit.xml fuerza DB_CONNECTION=sqlite y DB_DATABASE=:memory:, pero esas variables
     * se leen al construir la configuracion. Si existe bootstrap/cache/config.php (lo deja
     * un `php artisan config:cache`), la configuracion ya viene resuelta desde el .env y
     * phpunit.xml NO la puede cambiar: las pruebas apuntarian a la base MySQL de trabajo.
     *
     * Eso no es un detalle: hay casos con RefreshDatabase, que hace `migrate:fresh`. Con la
     * config cacheada, correr las pruebas BORRARIA la base real. Por eso esto para la
     * ejecucion entera en vez de dejarla seguir.
     *
     * Tests\MySqlTestCase es la excepcion legitima —usa la base real a proposito, dentro de
     * una transaccion que revierte— y por eso redefine este control.
     */
    /**
     * El control va AQUI y no en setUp() a proposito: createApplication() corre ANTES de
     * setUpTraits(), que es donde RefreshDatabase lanza su migrate:fresh. Comprobarlo en
     * setUp() llegaba tarde — la base ya estaria borrada.
     */
    public function createApplication()
    {
        $app = parent::createApplication();

        $this->prohibirBaseReal();

        return $app;
    }

    /**
     * Varios controladores ponen set_time_limit(120/150/...) para una exportación pesada. En el
     * servidor vale para esa petición; aquí todos los casos comparten un proceso y el límite
     * seguía corriendo (en Windows cuenta tiempo real): 120 s después cortaba la batería en
     * cualquier caso que estuviera a mitad.
     */
    protected function tearDown(): void
    {
        parent::tearDown();
        set_time_limit(0);
    }

    protected function prohibirBaseReal(): void
    {
        $conexion = config('database.default');
        if ($conexion === 'sqlite') return;

        $this->fail(
            "Las pruebas estan apuntando a la conexion '{$conexion}', no a sqlite en memoria. "
            . "Casi seguro hay una configuracion cacheada: ejecuta `php artisan config:clear` y repite. "
            . "Seguir seria arriesgar la base de trabajo (hay casos con RefreshDatabase)."
        );
    }

    /**
     * Quien recibe (el Solicitante) y el transporte de una salida. Del almacen GENERAL son obligatorios
     * Solicitante y Cargo; el transporte, por ahora opcional, va igual para que la nota salga
     * completa (AlmacenController::errorMovilizacionIncompleta). Lo suman las pruebas que despachan
     * desde un almacen general y no prueban eso.
     */
    protected const MOVILIZACION = [
        'solicitante'         => 'PERSONA DE PRUEBA',
        'cargo_recibe'        => 'SUPERVISOR',
        'transporte_chofer'   => 'CHOFER DE PRUEBA',
        'transporte_cedula'   => '12345678',
        'transporte_vehiculo' => 'CAMIONETA DE PRUEBA',
        'transporte_placa'    => 'A00AA0A',
    ];
}
