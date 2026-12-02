<?php

namespace Tests\Feature;

use App\Models\Equipo;
use App\Services\Gps51Service;
use App\Services\GpsLecturas;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\MySqlTestCase;

/**
 * Velocidad promedio de la ficha del GPS (GpsLecturas): el servidor lee el kilometraje 4 veces al
 * día (gps:lecturas) y el promedio es km entre la primera y la última lectura ÷ horas entre ellas.
 * GPS51 se simula con Http::fake.
 */
class GpsLecturasTest extends MySqlTestCase
{
    private const EQ = 990000001;   // id inventado: no choca con equipos reales

    /**
     * Solo las pruebas que USAN la tabla se saltan si falta (la base del PC suele ir atrasada en
     * migraciones y eso no es un fallo del código). La del caso sin tabla y la del horario corren siempre.
     */
    private function necesitaTabla(): void
    {
        if (!Schema::hasTable('gps_lecturas')) {
            $this->markTestSkipped('Falta la tabla gps_lecturas en esta base: corre `php artisan migrate`.');
        }
    }

    private function lectura(string $cuando, float $km, ?string $senal = null, int $id = self::EQ): void
    {
        $this->necesitaTabla();
        DB::table('gps_lecturas')->insert([
            'ID_EQUIPO' => $id, 'KM' => $km,
            'SENAL' => $senal ?? $cuando, 'LEIDO_EN' => $cuando,
        ]);
    }

    public function test_el_promedio_es_km_entre_primera_y_ultima_lectura_del_dia_entre_las_horas(): void
    {
        $ahora = Carbon::parse('2026-12-02 16:05:00');
        $this->lectura('2026-12-02 07:00:00', 1000);
        $this->lectura('2026-12-02 10:00:00', 1030);
        $this->lectura('2026-12-02 13:00:00', 1030);
        $this->lectura('2026-12-02 16:00:00', 1090);

        $p = GpsLecturas::promedios([self::EQ], $ahora)[self::EQ];
        $this->assertSame(['kmh' => 10.0, 'km' => 90.0, 'dia' => 'hoy', 'desde' => '7:00', 'hasta' => '16:00', 'sin_senal_desde' => null], $p);
    }

    public function test_sin_dos_lecturas_de_hoy_usa_el_ultimo_dia_que_las_tenga(): void
    {
        $ahora = Carbon::parse('2026-12-02 07:05:00');
        $this->lectura('2026-12-01 07:00:00', 500);
        $this->lectura('2026-12-01 16:00:00', 680);
        $this->lectura('2026-12-02 07:00:00', 680);   // hoy, una sola: todavía no da promedio

        $p = GpsLecturas::promedios([self::EQ], $ahora)[self::EQ];
        $this->assertSame(['kmh' => 20.0, 'km' => 180.0, 'dia' => 'ayer', 'desde' => '7:00', 'hasta' => '16:00', 'sin_senal_desde' => null], $p);
    }

    public function test_un_equipo_parado_con_el_gps_dormido_da_cero_y_avisa_desde_cuando(): void
    {
        $ahora = Carbon::parse('2026-12-02 16:05:00');
        // Todo el día con la última señal de ayer a las 17:00 (motor apagado, GPS dormido).
        $this->lectura('2026-12-02 07:00:00', 500, '2026-12-01 17:00:00');
        $this->lectura('2026-12-02 16:00:00', 500, '2026-12-01 17:00:00');
        $p = GpsLecturas::promedios([self::EQ], $ahora)[self::EQ];
        $this->assertSame(0.0, $p['kmh']);
        $this->assertSame('hoy', $p['dia']);
        $this->assertSame('01/12 17:00', $p['sin_senal_desde']);
    }

    public function test_no_dan_promedio_un_kilometraje_que_baja_ni_menos_de_dos_horas(): void
    {
        $ahora = Carbon::parse('2026-12-02 16:05:00');

        // Kilometraje que baja (GPS reiniciado): ese día no da promedio.
        $otro = self::EQ + 1;
        $this->lectura('2026-12-02 07:00:00', 5000, null, $otro);
        $this->lectura('2026-12-02 16:00:00', 10, null, $otro);
        $this->assertArrayNotHasKey($otro, GpsLecturas::promedios([$otro], $ahora));

        // Menos de MIN_HORAS entre la primera y la última: tampoco.
        $tercero = self::EQ + 2;
        $this->lectura('2026-12-02 07:00:00', 0.5, null, $tercero);
        $this->lectura('2026-12-02 08:00:00', 40, null, $tercero);
        $this->assertArrayNotHasKey($tercero, GpsLecturas::promedios([$tercero], $ahora));
    }

    public function test_el_comando_guarda_una_lectura_por_gps_y_borra_las_viejas(): void
    {
        $this->necesitaTabla();
        Http::fake(['gps51.com/*' => Http::response([
            'status' => 0, 'isvalid' => 1, 'expire' => 1789827460851,
            'records' => [['callat' => 8.68, 'callon' => -64.86, 'speed' => 0, 'totaldistance' => 55302799,
                'updatetime' => (int) round(microtime(true) * 1000) - 60000, 'strstatusen' => 'ACC Off 1H/Voltage 27.9V']],
        ])]);
        $this->lectura(now()->subDays(GpsLecturas::DIAS + 1)->toDateTimeString(), 1);
        $conGps = Equipo::where('LINK_GPS', 'like', '%gps51%')->get(['LINK_GPS'])
            ->filter(fn ($e) => Gps51Service::authcode($e->LINK_GPS) !== null)->count();
        $this->assertGreaterThan(0, $conGps, 'Hace falta algún equipo con enlace de GPS51.');

        $this->artisan('gps:lecturas')->assertSuccessful();

        $hoy = DB::table('gps_lecturas')->where('LEIDO_EN', '>=', now()->subMinute())->get();
        $this->assertGreaterThan(0, $hoy->count());
        $this->assertLessThanOrEqual($conGps, $hoy->count());
        $this->assertEquals(55302.8, (float) $hoy->first()->KM);
        $this->assertSame(0, DB::table('gps_lecturas')->where('ID_EQUIPO', self::EQ)->count(), 'la vieja se borra');
    }

    public function test_un_gps_que_no_responde_se_reintenta_y_no_frena_a_los_demas(): void
    {
        $this->necesitaTabla();
        $this->assertTrue(Equipo::where('LINK_GPS', 'like', '%gps51%')->exists());
        // GPS51 caído de verdad: ninguna respuesta útil. El comando termina, avisa y no guarda nada.
        Http::fake(['gps51.com/*' => Http::response('', 500)]);
        $antes = DB::table('gps_lecturas')->count();
        $this->artisan('gps:lecturas', ['--espera' => 0])->expectsOutputToContain('no respondieron')->assertSuccessful();
        $this->assertSame($antes, DB::table('gps_lecturas')->count());
    }

    /** Un QueryException como el que arma Laravel: su mensaje lleva la consulta (que nombra gps_lecturas). */
    private function errorDeBase(string $estado, $codigo, string $motor): QueryException
    {
        $pdo = new \PDOException($motor);
        $pdo->errorInfo = [$estado, $codigo, $motor];

        return new QueryException('mysql', 'select * from `gps_lecturas` where `LEIDO_EN` >= ?', [], $pdo);
    }

    public function test_sin_la_tabla_no_hay_promedio_pero_tampoco_error(): void
    {
        // gps_lecturas no existe (código desplegado antes que la migración, o la base cambiada por
        // una copia sin ella): MySQL/MariaDB con el código como número o como texto, u otro motor
        // que solo lo dice en su mensaje.
        $this->assertTrue(GpsLecturas::faltaLaTabla($this->errorDeBase('42S02', 1146, "Table 'cd.gps_lecturas' doesn't exist")));
        $this->assertTrue(GpsLecturas::faltaLaTabla($this->errorDeBase('42S02', '1146', "Table 'cd.gps_lecturas' doesn't exist")));
        $this->assertTrue(GpsLecturas::faltaLaTabla($this->errorDeBase('HY000', 1, 'no such table: gps_lecturas')));

        // Lo demás NO se esconde, aunque la consulta nombre gps_lecturas: otra tabla que falta (la
        // de la caché, por ejemplo), un "no existe" de otra cosa o un error cualquiera.
        $this->assertFalse(GpsLecturas::faltaLaTabla($this->errorDeBase('42S02', 1146, "Table 'cd.cache' doesn't exist")));
        $this->assertFalse(GpsLecturas::faltaLaTabla($this->errorDeBase('42000', 1305, 'SAVEPOINT trans2 does not exist')));
        $this->assertFalse(GpsLecturas::faltaLaTabla($this->errorDeBase('42S22', 1054, "Unknown column 'KM' in 'field list'")));
        $this->assertFalse(GpsLecturas::faltaLaTabla($this->errorDeBase('40001', 1213, 'Deadlock found')));
    }

    public function test_el_promedio_guardado_se_rehace_a_los_5_minutos_con_las_lecturas_nuevas(): void
    {
        // El mapa guardó el promedio con solo la lectura de las 7:00; llega la de las 16:00 y, pasado
        // el tiempo de la caché, el siguiente pedido ya lo calcula con las dos.
        $this->travelTo(Carbon::parse(now()->toDateString() . ' 16:05:00'));
        $this->lectura(now()->setTime(7, 0)->toDateTimeString(), 100);
        Cache::forget('gps_promedios');
        $this->assertArrayNotHasKey(self::EQ, GpsLecturas::promedios([self::EQ]));
        GpsLecturas::guardar([self::EQ => ['ok' => true, 'km_total' => 190.0, 'ultima_senal' => now()->getTimestampMs()]], now()->setTime(16, 0));
        $this->travel(301)->seconds();
        $this->assertSame(10.0, GpsLecturas::promedios([self::EQ])[self::EQ]['kmh']);
    }

    public function test_el_programador_lo_lanza_4_veces_de_7_a_16(): void
    {
        $ev = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command ?? '', 'gps:lecturas'));
        $this->assertNotNull($ev);
        $this->assertSame('0 7,10,13,16 * * *', $ev->expression);
    }
}
