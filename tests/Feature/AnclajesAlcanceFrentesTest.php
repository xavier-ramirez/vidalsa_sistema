<?php

namespace Tests\Feature;

use App\Models\Equipo;
use App\Models\EquipoAuxiliar;
use App\Models\FrenteTrabajo;
use App\Models\Usuario;
use App\Support\Sincronizacion\DominioEquipos;
use Illuminate\Support\Facades\DB;
use Tests\MySqlTestCase;

/**
 * La pareja anclada de un equipo que el usuario ve, cuando está en un frente que NO ve: no
 * aparece en el modal de Anclajes, ni en su Excel, ni en la ficha de la copia local (placa,
 * serial, foto). La que no tiene frente (S/A) sí, porque va con el frente de su pareja.
 */
class AnclajesAlcanceFrentesTest extends MySqlTestCase
{
    private string $marca;
    private Usuario $admin;
    private FrenteTrabajo $visible;
    private FrenteTrabajo $ajeno;
    private Equipo $chutoAjeno;   // anclado a una batea de un frente que se va a bloquear
    private Equipo $chutoSa;      // anclado a una batea sin frente

    protected function setUp(): void
    {
        parent::setUp();
        // Con un número siempre: un serial sin números no sirve para buscar en otros frentes.
        $this->marca   = strtoupper(substr(uniqid(), -5)) . random_int(0, 9);
        $this->admin   = $this->superAdminGlobal();
        $this->visible = FrenteTrabajo::create(['NOMBRE_FRENTE' => 'VISIBLE ANC ' . $this->marca, 'ESTATUS_FRENTE' => 'ACTIVO']);
        $this->ajeno   = FrenteTrabajo::create(['NOMBRE_FRENTE' => 'AJENO ANC ' . $this->marca, 'ESTATUS_FRENTE' => 'ACTIVO']);

        $this->chutoAjeno = $this->par('CHA', $this->ajeno->ID_FRENTE);
        $this->chutoSa    = $this->par('CHS', null);
    }

    /** Chuto en el frente visible anclado (en los dos sentidos) a una batea en $frenteBatea. */
    private function par(string $pre, ?int $frenteBatea): Equipo
    {
        $chuto = Equipo::create(['MARCA' => 'PRUEBA', 'MODELO' => 'CHUTO', 'ANIO' => 2026, 'SERIAL_CHASIS' => 'T' . $pre . 'C' . $this->marca]);
        $batea = Equipo::create(['MARCA' => 'PRUEBA', 'MODELO' => 'BATEA', 'ANIO' => 2026, 'SERIAL_CHASIS' => 'T' . $pre . 'B' . $this->marca]);
        DB::table('equipos')->where('ID_EQUIPO', $chuto->ID_EQUIPO)
            ->update(['ID_FRENTE_ACTUAL' => $this->visible->ID_FRENTE, 'ID_ANCLAJE' => $batea->ID_EQUIPO]);
        DB::table('equipos')->where('ID_EQUIPO', $batea->ID_EQUIPO)
            ->update(['ID_FRENTE_ACTUAL' => $frenteBatea, 'ID_ANCLAJE' => $chuto->ID_EQUIPO]);
        return $chuto;
    }

    private function bloquearAjeno(): void
    {
        DB::table('usuarios')->where('ID_USUARIO', $this->admin->ID_USUARIO)
            ->update(['ID_FRENTE_BLOQUEADO' => (string) $this->ajeno->ID_FRENTE]);
    }

    /** LOCAL con solo el frente visible asignado: el ajeno no lo tiene, pero no está bloqueado. */
    private function soloFrenteVisible(): void
    {
        DB::table('usuarios')->where('ID_USUARIO', $this->admin->ID_USUARIO)
            ->update(['NIVEL_ACCESO_EQUIPOS' => 0, 'ID_FRENTE_ASIGNADO' => (string) $this->visible->ID_FRENTE, 'ID_FRENTE_BLOQUEADO' => null]);
    }

    /** IDs de los equipos (A y B) de los pares del modal de Anclajes del frente visible. */
    private function idsModal(): array
    {
        return collect($this->actingAs($this->admin->fresh())
                ->getJson('/admin/equipos/get-anchors?frente_id=' . $this->visible->ID_FRENTE)->assertOk()->json('pairs'))
            ->flatMap(fn ($p) => [$p['ID_A'], $p['ID_B']])->all();
    }

    private function excelAnclajes(array $q): string
    {
        $resp = $this->descargarExcel(fn () => $this->actingAs($this->admin->fresh())->get(route('equipos.exportAnclajes', $q)));
        $resp->assertOk();
        $hoja = \PhpOffice\PhpSpreadsheet\IOFactory::load($resp->baseResponse->getFile()->getPathname())->getActiveSheet();
        return json_encode($hoja->toArray(null, false, false), JSON_UNESCAPED_UNICODE);
    }

    /** Fila del chuto en la copia local del usuario. */
    private function filaCopia(Equipo $chuto): array
    {
        $filas = (new DominioEquipos($this->admin->fresh()))->cambios(['equipos' => [$chuto->ID_EQUIPO]])['datos']['equipos'] ?? [];
        $fila = collect($filas)->firstWhere('id', $chuto->ID_EQUIPO);
        $this->assertNotNull($fila, 'el chuto (frente visible) tiene que estar en la copia');
        return $fila;
    }

    public function test_modal_de_anclajes(): void
    {
        $this->assertContains($this->chutoAjeno->ID_EQUIPO, $this->idsModal());
        $this->bloquearAjeno();
        $ids = $this->idsModal();
        $this->assertContains($this->chutoAjeno->ID_EQUIPO, $ids, 'su chuto sigue saliendo');
        $par = collect($this->actingAs($this->admin->fresh())
            ->getJson('/admin/equipos/get-anchors?frente_id=' . $this->visible->ID_FRENTE)->json('pairs'))
            ->first(fn ($p) => in_array($this->chutoAjeno->ID_EQUIPO, [$p['ID_A'], $p['ID_B']]));
        $this->assertStringNotContainsString('TCHAB' . $this->marca, json_encode($par), 'sin los datos de la batea');
        $this->assertStringContainsString('EQUIPO DE OTRO FRENTE', json_encode($par));
        $this->assertContains($this->chutoSa->ID_EQUIPO, $ids, 'la pareja sin frente sigue saliendo');
    }

    public function test_excel_de_anclajes(): void
    {
        $this->assertStringContainsString('TCHAB' . $this->marca, $this->excelAnclajes(['frente_id' => $this->visible->ID_FRENTE]));
        $this->bloquearAjeno();
        $excel = $this->excelAnclajes(['frente_id' => $this->visible->ID_FRENTE]);
        $this->assertStringNotContainsString('TCHAB' . $this->marca, $excel);
        $this->assertStringContainsString('TCHAC' . $this->marca, $excel, 'el chuto sigue en el Excel');
        $this->assertStringContainsString('EQUIPO DE OTRO FRENTE', $excel);

        // Si el suyo es el REMOLCABLE y el remolcador está oculto, las columnas no se cruzan:
        // el "otro frente" va de remolcador.
        $remolcador = \App\Models\TipoEquipo::where('ROL_ANCLAJE', 'REMOLCADOR')->value('id');
        $remolcable = \App\Models\TipoEquipo::where('ROL_ANCLAJE', 'REMOLCABLE')->value('id');
        $batea = (int) DB::table('equipos')->where('ID_EQUIPO', $this->chutoAjeno->ID_EQUIPO)->value('ID_ANCLAJE');
        DB::table('equipos')->where('ID_EQUIPO', $this->chutoAjeno->ID_EQUIPO)->update(['id_tipo_equipo' => $remolcable]);
        DB::table('equipos')->where('ID_EQUIPO', $batea)->update(['id_tipo_equipo' => $remolcador]);
        $filas = json_decode($this->excelAnclajes(['frente_id' => $this->visible->ID_FRENTE]), true);
        $fila = collect($filas)->first(fn ($f) => str_contains(json_encode($f), 'TCHAC' . $this->marca));
        $celdas = array_values(array_filter($fila, fn ($c) => $c !== null && $c !== ''));
        $posOtro = array_search('EQUIPO DE OTRO FRENTE', array_map(fn ($c) => is_string($c) ? $c : '', $celdas), true);
        $posSuyo = collect($celdas)->search(fn ($c) => is_string($c) && str_contains($c, 'TCHAC' . $this->marca));
        $this->assertNotFalse($posOtro);
        $this->assertLessThan($posSuyo, $posOtro, 'el remolcador (otro frente) va antes que el remolcable (el suyo)');
        $this->assertStringContainsString('TCHSB' . $this->marca, $excel);
        // Pidiendo el frente bloqueado a mano, el título no dice su nombre.
        $this->assertStringNotContainsString('AJENO ANC ' . $this->marca, $this->excelAnclajes(['frente_id' => $this->ajeno->ID_FRENTE]));
    }

    public function test_ficha_de_la_copia_local(): void
    {
        $this->assertSame('TCHAB' . $this->marca, $this->filaCopia($this->chutoAjeno)['anchorSerial']);
        $this->bloquearAjeno();
        $fila = $this->filaCopia($this->chutoAjeno);
        $this->assertSame('', $fila['anchorSerial'], 'sin serial de la pareja bloqueada');
        $this->assertTrue($fila['anchorOtroFrente'], 'la ficha dice que está anclado a un equipo de otro frente');
        $this->assertNotSame('', (string) $fila['anchorId'], 'se sabe que está anclado (y se puede desanclar)');
        $this->assertFalse($this->filaCopia($this->chutoSa)['anchorOtroFrente']);

        // Pareja borrada: no es "de otro frente".
        Equipo::whereKey((int) DB::table('equipos')->where('ID_EQUIPO', $this->chutoAjeno->ID_EQUIPO)->value('ID_ANCLAJE'))->first()->delete();
        $this->assertFalse($this->filaCopia($this->chutoAjeno)['anchorOtroFrente']);
        $this->assertSame('TCHSB' . $this->marca, $this->filaCopia($this->chutoSa)['anchorSerial']);
    }

    public function test_auxiliar_con_anfitrion_en_un_frente_que_no_ve(): void
    {
        // Auxiliar en el frente visible, montado en un equipo del frente que se va a bloquear.
        $host = Equipo::create(['MARCA' => 'PRUEBA', 'MODELO' => 'HOST', 'ANIO' => 2026, 'SERIAL_CHASIS' => 'TAXH' . $this->marca]);
        DB::table('equipos')->where('ID_EQUIPO', $host->ID_EQUIPO)->update(['ID_FRENTE_ACTUAL' => $this->ajeno->ID_FRENTE]);
        $aux = EquipoAuxiliar::create([
            'TIPO' => 'CISTERNA', 'MARCA' => 'PRUEBA', 'MODELO' => 'AUX', 'SERIAL' => 'TAXA' . $this->marca,
            'ESTADO_OPERATIVO' => 'OPERATIVO', 'ID_FRENTE_ACTUAL' => $this->visible->ID_FRENTE, 'ID_EQUIPO_HOST' => $host->ID_EQUIPO,
        ]);
        $hostsModal = fn () => collect($this->actingAs($this->admin->fresh())
                ->getJson('/admin/equipos/get-anchors?frente_id=' . $this->visible->ID_FRENTE)->assertOk()->json('aux'))
            ->pluck('host.id')->all();
        $det = fn () => $this->actingAs($this->admin->fresh())->getJson(route('equipos-auxiliares.details', $aux->ID_AUXILIAR))->assertOk()->json();

        $this->assertContains($host->ID_EQUIPO, $hostsModal());
        $this->assertSame('TAXH' . $this->marca, $det()['host_serial_chasis']);

        $this->bloquearAjeno();
        $this->assertContains($host->ID_EQUIPO, $hostsModal(), 'el grupo sigue, con el anfitrión como "otro frente"');
        $this->assertStringNotContainsString('TAXH' . $this->marca, $this->excelAnclajes(['frente_id' => $this->visible->ID_FRENTE]));
        $d = $det();
        $this->assertNull($d['host_serial_chasis']);
        $this->assertTrue($d['host_otro_frente'], 'el modal dice "equipo de otro frente"');
        $this->assertSame($host->ID_EQUIPO, (int) $d['host_id']);
        $copia = (new DominioEquipos($this->admin->fresh()))->cambios(['auxiliares' => [$aux->ID_AUXILIAR]])['datos']['auxiliares'] ?? [];
        $this->assertStringNotContainsString('TAXH' . $this->marca, json_encode($copia));
        $this->assertNotEmpty($copia, 'el auxiliar (frente visible) sigue en la copia');
    }

    public function test_su_equipo_anclado_a_otro_frente_se_puede_desanclar(): void
    {
        // Con la batea en un frente BLOQUEADO no se toca: ahí no se escribe.
        $batea = (int) DB::table('equipos')->where('ID_EQUIPO', $this->chutoAjeno->ID_EQUIPO)->value('ID_ANCLAJE');
        $desanclar = fn () => $this->actingAs($this->admin->fresh())->postJson(route('equipos.clearAnchor'), ['ids' => [$this->chutoAjeno->ID_EQUIPO]]);
        $this->bloquearAjeno();
        $desanclar()->assertStatus(422);
        $this->assertSame($batea, (int) DB::table('equipos')->where('ID_EQUIPO', $this->chutoAjeno->ID_EQUIPO)->value('ID_ANCLAJE'));

        // Solo no asignado: ve su chuto y la ficha le dice que está anclado a otro frente; lo suelta,
        // aunque otro equipo oculto apunte a la batea de un solo lado (basura vieja).
        $this->soloFrenteVisible();
        $viejo = Equipo::create(['MARCA' => 'PRUEBA', 'MODELO' => 'X', 'ANIO' => 2026, 'SERIAL_CHASIS' => 'TVIE' . $this->marca]);
        DB::table('equipos')->where('ID_EQUIPO', $viejo->ID_EQUIPO)->update(['ID_FRENTE_ACTUAL' => $this->ajeno->ID_FRENTE, 'ID_ANCLAJE' => $batea]);
        $desanclar()->assertOk();
        $this->assertNull(DB::table('equipos')->where('ID_EQUIPO', $this->chutoAjeno->ID_EQUIPO)->value('ID_ANCLAJE'));
        $this->assertNull(DB::table('equipos')->where('ID_EQUIPO', $batea)->value('ID_ANCLAJE'));
    }

    public function test_no_rompe_un_par_del_que_no_ve_ninguno(): void
    {
        $this->bloquearAjeno();
        $nuevo = fn (string $serie, ?int $frente) => tap(Equipo::create(['MARCA' => 'PRUEBA', 'MODELO' => 'X', 'ANIO' => 2026, 'SERIAL_CHASIS' => $serie . $this->marca]),
            fn ($e) => DB::table('equipos')->where('ID_EQUIPO', $e->ID_EQUIPO)->update(['ID_FRENTE_ACTUAL' => $frente]));
        $parear = function ($a, $b) {
            DB::table('equipos')->where('ID_EQUIPO', $a->ID_EQUIPO)->update(['ID_ANCLAJE' => $b->ID_EQUIPO]);
            DB::table('equipos')->where('ID_EQUIPO', $b->ID_EQUIPO)->update(['ID_ANCLAJE' => $a->ID_EQUIPO]);
        };
        $anclar = fn ($a, $b) => $this->actingAs($this->admin->fresh())->postJson(route('equipos.bulkAnchor'), ['ids' => [$a->ID_EQUIPO], 'master_id' => $b->ID_EQUIPO]);
        $ancla = fn ($e) => (int) DB::table('equipos')->where('ID_EQUIPO', $e->ID_EQUIPO)->value('ID_ANCLAJE');
        $libre = $nuevo('TLV', $this->visible->ID_FRENTE);

        // Par de dos equipos del frente que no ve: ni anclando a uno de ellos ni desanclando.
        $h1 = $nuevo('TH1', $this->ajeno->ID_FRENTE);
        $h2 = $nuevo('TH2', $this->ajeno->ID_FRENTE);
        $parear($h1, $h2);
        $anclar($libre, $h1)->assertStatus(422);
        $this->actingAs($this->admin->fresh())->postJson(route('equipos.clearAnchor'), ['ids' => [$h1->ID_EQUIPO, $h2->ID_EQUIPO]])->assertStatus(422);
        $this->assertSame($h2->ID_EQUIPO, $ancla($h1));

        // Uno oculto con su pareja S/A: tampoco ve ninguno de los dos (S/A no es "suyo").
        $t = $nuevo('TTO', $this->ajeno->ID_FRENTE);
        $y = $nuevo('TYS', null);
        $parear($t, $y);
        $anclar($libre, $t)->assertStatus(422);
        $this->assertSame($y->ID_EQUIPO, $ancla($t));

        // Un enlace viejo de un solo lado desde uno oculto (H → A) no traba a A, que sí ve.
        $a = $nuevo('TAV', $this->visible->ID_FRENTE);
        $h = $nuevo('THO', $this->ajeno->ID_FRENTE);
        DB::table('equipos')->where('ID_EQUIPO', $h->ID_EQUIPO)->update(['ID_ANCLAJE' => $a->ID_EQUIPO]);
        $anclar($a, $libre)->assertOk();
        $this->assertSame($libre->ID_EQUIPO, $ancla($a));

        // Una pareja ya borrada tampoco traba.
        $huerfano = $nuevo('THUE', $this->visible->ID_FRENTE);
        $borrada  = $nuevo('TBOR', $this->ajeno->ID_FRENTE);
        DB::table('equipos')->where('ID_EQUIPO', $huerfano->ID_EQUIPO)->update(['ID_ANCLAJE' => $borrada->ID_EQUIPO]);
        $borrada->delete();
        $anclar($huerfano, $nuevo('TSUE', $this->visible->ID_FRENTE))->assertOk();
    }

    public function test_selector_de_anclaje_encuentra_otro_frente_solo_con_placa_o_serial_completos(): void
    {
        $libreAjeno = Equipo::create(['MARCA' => 'MARCALIBRE', 'MODELO' => 'BATEA', 'ANIO' => 2026, 'SERIAL_CHASIS' => 'TLIB' . $this->marca]);
        $tipoRemolcable = \App\Models\TipoEquipo::where('ROL_ANCLAJE', 'REMOLCABLE')->value('id');
        $this->assertNotNull($tipoRemolcable, 'hace falta un tipo de equipo REMOLCABLE');
        DB::table('equipos')->where('ID_EQUIPO', $libreAjeno->ID_EQUIPO)
            ->update(['ID_FRENTE_ACTUAL' => $this->ajeno->ID_FRENTE, 'id_tipo_equipo' => $tipoRemolcable]);
        $chuto = Equipo::create(['MARCA' => 'PRUEBA', 'MODELO' => 'CHUTO', 'ANIO' => 2026, 'SERIAL_CHASIS' => 'TSEL' . $this->marca]);
        DB::table('equipos')->where('ID_EQUIPO', $chuto->ID_EQUIPO)->update(['ID_FRENTE_ACTUAL' => $this->visible->ID_FRENTE]);
        $selector = fn (string $buscar) => json_encode($this->actingAs($this->admin->fresh())->getJson(route('equipos.getByFrente', [
            'id_frente' => $this->visible->ID_FRENTE, 'search' => $buscar, 'source_role' => 'REMOLCADOR',
        ]))->assertOk()->json());
        $anclar = fn () => $this->actingAs($this->admin->fresh())
            ->postJson(route('equipos.bulkAnchor'), ['ids' => [$chuto->ID_EQUIPO], 'master_id' => $libreAjeno->ID_EQUIPO]);

        // Frente bloqueado: no sale nunca, ni con el serial completo, y no se ancla.
        $this->bloquearAjeno();
        $this->assertStringNotContainsString('TLIB' . $this->marca, $selector('TLIB' . $this->marca));
        $anclar()->assertStatus(422);

        // Frente no asignado: con el serial completo sí (puede tenerlo delante) y se ancla.
        $this->soloFrenteVisible();
        $this->assertStringContainsString('TLIB' . $this->marca, $selector('TLIB' . $this->marca), 'serial completo: de cualquier frente');
        $this->assertStringNotContainsString('TLIB' . $this->marca, $selector('TLIB'), 'un pedazo: solo de sus frentes');
        $this->assertStringNotContainsString('TLIB' . $this->marca, $selector('MARCALIBRE'), 'por marca: solo de sus frentes');
        foreach (['S/P', 'NO APLICA'] as $comodin) {
            $this->assertStringNotContainsString($this->ajeno->NOMBRE_FRENTE, $selector($comodin), "«{$comodin}» no trae la flota ajena");
        }
        // Pero no dos equipos que no son suyos (no vería ni podría deshacer el par).
        $otroAjeno = Equipo::create(['MARCA' => 'PRUEBA', 'MODELO' => 'CHUTO', 'ANIO' => 2026, 'SERIAL_CHASIS' => 'TOAJ' . $this->marca]);
        DB::table('equipos')->where('ID_EQUIPO', $otroAjeno->ID_EQUIPO)->update(['ID_FRENTE_ACTUAL' => $this->ajeno->ID_FRENTE]);
        $this->actingAs($this->admin->fresh())
            ->postJson(route('equipos.bulkAnchor'), ['ids' => [$otroAjeno->ID_EQUIPO], 'master_id' => $libreAjeno->ID_EQUIPO])->assertStatus(422);
        // Ni uno sin frente con uno de otro frente (tampoco es suyo).
        $sinFrente = Equipo::create(['MARCA' => 'PRUEBA', 'MODELO' => 'CHUTO', 'ANIO' => 2026, 'SERIAL_CHASIS' => 'TSFR' . $this->marca]);
        $this->actingAs($this->admin->fresh())
            ->postJson(route('equipos.bulkAnchor'), ['ids' => [$sinFrente->ID_EQUIPO], 'master_id' => $libreAjeno->ID_EQUIPO])->assertStatus(422);
        $anclar()->assertOk();
        // …y luego lo puede desanclar (ve su chuto).
        $this->actingAs($this->admin->fresh())->postJson(route('equipos.clearAnchor'), ['ids' => [$chuto->ID_EQUIPO]])->assertOk();

        // Una de otro frente que aún apunta a un equipo ya borrado tampoco traba.
        $borrado = Equipo::create(['MARCA' => 'PRUEBA', 'MODELO' => 'X', 'ANIO' => 2026, 'SERIAL_CHASIS' => 'TDEL' . $this->marca]);
        DB::table('equipos')->where('ID_EQUIPO', $libreAjeno->ID_EQUIPO)->update(['ID_ANCLAJE' => $borrado->ID_EQUIPO]);
        $borrado->delete();
        $anclar()->assertOk();
        $this->actingAs($this->admin->fresh())->postJson(route('equipos.clearAnchor'), ['ids' => [$chuto->ID_EQUIPO]])->assertOk();
    }

    public function test_un_par_de_dos_equipos_sin_frente_se_puede_desanclar_y_anclar(): void
    {
        $x = Equipo::create(['MARCA' => 'PRUEBA', 'MODELO' => 'X', 'ANIO' => 2026, 'SERIAL_CHASIS' => 'TSA1' . $this->marca]);
        $y = Equipo::create(['MARCA' => 'PRUEBA', 'MODELO' => 'Y', 'ANIO' => 2026, 'SERIAL_CHASIS' => 'TSA2' . $this->marca]);
        DB::table('equipos')->where('ID_EQUIPO', $x->ID_EQUIPO)->update(['ID_FRENTE_ACTUAL' => null, 'ID_ANCLAJE' => $y->ID_EQUIPO]);
        DB::table('equipos')->where('ID_EQUIPO', $y->ID_EQUIPO)->update(['ID_FRENTE_ACTUAL' => null, 'ID_ANCLAJE' => $x->ID_EQUIPO]);
        $this->soloFrenteVisible();
        $this->actingAs($this->admin->fresh())->postJson(route('equipos.clearAnchor'), ['ids' => [$x->ID_EQUIPO]])->assertOk();
        $this->assertNull(DB::table('equipos')->where('ID_EQUIPO', $y->ID_EQUIPO)->value('ID_ANCLAJE'));
        // …y se vuelven a anclar.
        $this->actingAs($this->admin->fresh())
            ->postJson(route('equipos.bulkAnchor'), ['ids' => [$x->ID_EQUIPO], 'master_id' => $y->ID_EQUIPO])->assertOk();
    }

    public function test_auxiliar_encuentra_su_anfitrion_por_placa_o_serial_en_cualquier_frente(): void
    {
        $host = Equipo::create(['MARCA' => 'MARCAOTRO' . $this->marca, 'MODELO' => 'HOST', 'ANIO' => 2026, 'SERIAL_CHASIS' => 'TEDH' . $this->marca]);
        DB::table('equipos')->where('ID_EQUIPO', $host->ID_EQUIPO)->update(['ID_FRENTE_ACTUAL' => $this->ajeno->ID_FRENTE]);
        $aux = EquipoAuxiliar::create([
            'TIPO' => 'CISTERNA', 'MARCA' => 'PRUEBA', 'MODELO' => 'AUX', 'SERIAL' => 'TEDA' . $this->marca,
            'ESTADO_OPERATIVO' => 'OPERATIVO', 'ID_FRENTE_ACTUAL' => $this->visible->ID_FRENTE, 'ID_EQUIPO_HOST' => $host->ID_EQUIPO,
        ]);
        $buscar = fn (string $q) => collect($this->actingAs($this->admin->fresh())
            ->getJson(route('equipos-auxiliares.searchHosts', ['q' => $q]))->assertOk()->json())->pluck('id')->all();

        // Bloqueado: ni con el serial completo, y la edición no da sus datos.
        $this->bloquearAjeno();
        $this->assertNotContains($host->ID_EQUIPO, $buscar('TEDH' . $this->marca));
        // Uno sin frente sí sale con su serial completo, aunque el usuario tenga frentes bloqueados
        // (y sea LOCAL).
        $sa = Equipo::create(['MARCA' => 'PRUEBA', 'MODELO' => 'SA', 'ANIO' => 2026, 'SERIAL_CHASIS' => 'TSAH' . $this->marca]);
        DB::table('usuarios')->where('ID_USUARIO', $this->admin->ID_USUARIO)
            ->update(['NIVEL_ACCESO_EQUIPOS' => 0, 'ID_FRENTE_ASIGNADO' => (string) $this->visible->ID_FRENTE]);
        $this->assertContains($sa->ID_EQUIPO, $buscar('TSAH' . $this->marca));
        $this->actingAs($this->admin->fresh())->get(route('equipos-auxiliares.edit', $aux->ID_AUXILIAR))->assertOk()
            ->assertDontSee('MARCAOTRO' . $this->marca)->assertSee('Equipo de otro frente')
            ->assertSee('name="ID_EQUIPO_HOST" id="ID_EQUIPO_HOST" value="' . $host->ID_EQUIPO . '"', false);

        $this->soloFrenteVisible();

        $this->assertContains($host->ID_EQUIPO, $buscar('TEDH' . $this->marca), 'escribiendo su serial completo sale, aunque sea de otro frente');
        $this->assertNotContains($host->ID_EQUIPO, $buscar('TEDH'), 'con un pedazo, solo los de sus frentes');
        $this->assertNotContains($host->ID_EQUIPO, $buscar('MARCAOTRO' . $this->marca), 'por marca, solo los de sus frentes');
        // Y la ficha de edición lo muestra con sus datos.
        $this->actingAs($this->admin->fresh())->get(route('equipos-auxiliares.edit', $aux->ID_AUXILIAR))
            ->assertOk()->assertSee('MARCAOTRO' . $this->marca);
    }

    public function test_no_se_monta_un_auxiliar_en_un_equipo_de_un_frente_bloqueado(): void
    {
        $host = Equipo::create(['MARCA' => 'PRUEBA', 'MODELO' => 'HOST', 'ANIO' => 2026, 'SERIAL_CHASIS' => 'TBLH' . $this->marca]);
        DB::table('equipos')->where('ID_EQUIPO', $host->ID_EQUIPO)->update(['ID_FRENTE_ACTUAL' => $this->ajeno->ID_FRENTE]);
        $aux = EquipoAuxiliar::create([
            'TIPO' => 'CISTERNA', 'MARCA' => 'PRUEBA', 'MODELO' => 'AUX', 'SERIAL' => 'TBLA' . $this->marca,
            'ESTADO_OPERATIVO' => 'OPERATIVO', 'ID_FRENTE_ACTUAL' => $this->visible->ID_FRENTE,
        ]);
        $guardar = fn () => $this->actingAs($this->admin->fresh())->patchJson(route('equipos-auxiliares.update', $aux->ID_AUXILIAR), [
            'TIPO' => $aux->TIPO, 'MARCA' => $aux->MARCA, 'MODELO' => $aux->MODELO, 'SERIAL' => $aux->SERIAL,
            'ESTADO_OPERATIVO' => 'OPERATIVO', 'ID_FRENTE_ACTUAL' => $aux->ID_FRENTE_ACTUAL, 'ID_EQUIPO_HOST' => $host->ID_EQUIPO,
        ]);

        $this->bloquearAjeno();
        $guardar()->assertStatus(422)->assertJsonValidationErrors('ID_EQUIPO_HOST');
        $this->assertNull($aux->fresh()->ID_EQUIPO_HOST);

        // Solo no asignado (no bloqueado): sí (puede tenerlo delante).
        $this->soloFrenteVisible();
        $guardar()->assertSuccessful();
        $this->assertSame($host->ID_EQUIPO, (int) $aux->fresh()->ID_EQUIPO_HOST);

        // Ya montado, aunque luego le bloqueen ese frente, la ficha se sigue guardando.
        $this->bloquearAjeno();
        $guardar()->assertSuccessful();
        $this->assertSame($host->ID_EQUIPO, (int) $aux->fresh()->ID_EQUIPO_HOST);
    }

    public function test_la_limpieza_de_huerfanos_no_toca_un_frente_bloqueado(): void
    {
        // X (frente bloqueado) apunta a T (suyo) de un solo lado; anclar S a T no escribe en X.
        $nuevo = fn (string $serie, ?int $frente) => tap(Equipo::create(['MARCA' => 'PRUEBA', 'MODELO' => 'X', 'ANIO' => 2026, 'SERIAL_CHASIS' => $serie . $this->marca]),
            fn ($e) => DB::table('equipos')->where('ID_EQUIPO', $e->ID_EQUIPO)->update(['ID_FRENTE_ACTUAL' => $frente]));
        $t = $nuevo('THT', $this->visible->ID_FRENTE);
        $sv = $nuevo('THS', $this->visible->ID_FRENTE);
        $x = $nuevo('THX', $this->ajeno->ID_FRENTE);
        DB::table('equipos')->where('ID_EQUIPO', $x->ID_EQUIPO)->update(['ID_ANCLAJE' => $t->ID_EQUIPO]);
        $this->bloquearAjeno();

        $this->actingAs($this->admin->fresh())
            ->postJson(route('equipos.bulkAnchor'), ['ids' => [$sv->ID_EQUIPO], 'master_id' => $t->ID_EQUIPO])->assertOk();
        $this->assertSame($t->ID_EQUIPO, (int) DB::table('equipos')->where('ID_EQUIPO', $x->ID_EQUIPO)->value('ID_ANCLAJE'));
        $this->actingAs($this->admin->fresh())->postJson(route('equipos.clearAnchor'), ['ids' => [$t->ID_EQUIPO]])->assertOk();
        $this->assertSame($t->ID_EQUIPO, (int) DB::table('equipos')->where('ID_EQUIPO', $x->ID_EQUIPO)->value('ID_ANCLAJE'));
    }
}
