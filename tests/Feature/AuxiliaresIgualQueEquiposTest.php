<?php

namespace Tests\Feature;

use App\Jobs\DeleteGoogleDriveFile;
use App\Models\EquipoAuxiliar;
use App\Models\Falla;
use App\Models\FrenteTrabajo;
use App\Models\Role;
use App\Models\Usuario;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\MySqlTestCase;

/**
 * Auxiliares sigue las MISMAS reglas que Equipos: editar la ficha pide user.edit, restaurar
 * de la papelera super.admin, el estado no se cambia desde Editar con una falla abierta, y
 * borrar para siempre manda sus archivos a la papelera de Drive.
 */
class AuxiliaresIgualQueEquiposTest extends MySqlTestCase
{
    private function usuario(string $permisos): Usuario
    {
        $id = DB::table('usuarios')->insertGetId([
            'NOMBRE_COMPLETO' => 'Prueba Auxiliares', 'CORREO_ELECTRONICO' => 'prueba.aux.' . strtolower(Str::random(8)) . '@cvidalsa27.com',
            'PASSWORD_HASH' => bcrypt('123456'), 'ID_ROL' => Role::value('ID_ROL'), 'NIVEL_ACCESO_EQUIPOS' => 1,
            'NIVEL_ACCESO_ALMACEN' => 1, 'ESTATUS' => 'ACTIVO', 'REQUIERE_CAMBIO_CLAVE' => 0, 'PERMISOS' => $permisos,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        return Usuario::find($id);
    }

    private function auxiliar(array $extra = []): EquipoAuxiliar
    {
        return EquipoAuxiliar::create($extra + [
            'TIPO' => 'COMPRESOR', 'MARCA' => 'PRUEBA', 'MODELO' => 'IGUAL-EQUIPOS',
            'SERIAL' => 'AUXIGUAL' . random_int(100000, 999999), 'ESTADO_OPERATIVO' => 'INOPERATIVO',
            'ID_FRENTE_ACTUAL' => FrenteTrabajo::value('ID_FRENTE'),
        ]);
    }

    private function datosEdicion(EquipoAuxiliar $a, string $estado): array
    {
        return ['TIPO' => $a->TIPO, 'MARCA' => $a->MARCA, 'MODELO' => $a->MODELO, 'SERIAL' => $a->SERIAL,
                'ESTADO_OPERATIVO' => $estado, 'ID_FRENTE_ACTUAL' => $a->ID_FRENTE_ACTUAL];
    }

    public function test_editar_la_ficha_pide_user_edit_como_en_equipos(): void
    {
        $a = $this->auxiliar();
        $this->actingAs($this->usuario('equipos.edit'))->get(route('equipos-auxiliares.edit', $a->ID_AUXILIAR))->assertForbidden();
        $this->actingAs($this->usuario('user.edit'))->get(route('equipos-auxiliares.edit', $a->ID_AUXILIAR))->assertOk();
    }

    public function test_restaurar_de_la_papelera_pide_super_admin_como_en_equipos(): void
    {
        $a = $this->auxiliar();
        $a->delete();
        $this->actingAs($this->usuario('user.delete'))
            ->patchJson(route('equipos-auxiliares.restore', $a->ID_AUXILIAR))->assertForbidden();
        $this->assertSoftDeleted('equipos_auxiliares', ['ID_AUXILIAR' => $a->ID_AUXILIAR]);
    }

    public function test_con_falla_abierta_editar_no_le_cambia_el_estado(): void
    {
        $u = $this->usuario('user.edit,equipos.edit');
        $a = $this->auxiliar();
        Falla::create([
            'CODIGO_REPORTE' => 'TEST-' . uniqid(), 'ID_USUARIO_REPORTA' => $u->ID_USUARIO,
            'ACTIVO_TIPO' => 'equipo_auxiliar', 'ACTIVO_ID' => $a->ID_AUXILIAR,
            'TIPO_REPORTE' => 'corto', 'ESTADO_REPORTE' => 'abierto', 'FECHA_EMISION' => now(),
        ]);

        $this->actingAs($u)
            ->patchJson(route('equipos-auxiliares.update', $a->ID_AUXILIAR), $this->datosEdicion($a, 'OPERATIVO'))
            ->assertStatus(422)->assertJsonValidationErrors('ESTADO_OPERATIVO');
        $this->assertSame('INOPERATIVO', $a->fresh()->ESTADO_OPERATIVO);

        // Sin tocar el estado, el resto de la ficha se guarda.
        $this->actingAs($u)
            ->patchJson(route('equipos-auxiliares.update', $a->ID_AUXILIAR), ['MARCA' => 'OTRA'] + $this->datosEdicion($a, 'INOPERATIVO'))
            ->assertOk();
        $this->assertSame('OTRA', $a->fresh()->MARCA);
    }

    public function test_sin_equipos_edit_editar_no_le_cambia_el_estado(): void
    {
        $a = $this->auxiliar();
        $this->actingAs($this->usuario('user.edit'))
            ->patchJson(route('equipos-auxiliares.update', $a->ID_AUXILIAR), $this->datosEdicion($a, 'OPERATIVO'))
            ->assertStatus(422)->assertJsonValidationErrors('ESTADO_OPERATIVO');
    }

    public function test_el_formulario_bloquea_el_estado_en_los_mismos_casos_que_el_servidor(): void
    {
        $a = $this->auxiliar();
        $ruta = route('equipos-auxiliares.edit', $a->ID_AUXILIAR);

        $this->actingAs($this->usuario('user.edit'))->get($ruta)->assertOk()
            ->assertSee('No tienes permiso para cambiar el estado del equipo.')
            ->assertDontSee("toggleDropdown('auxEstadoSelect'", false);

        $u = $this->usuario('user.edit,equipos.edit');
        $this->actingAs($u)->get($ruta)->assertOk()
            ->assertSee("toggleDropdown('auxEstadoSelect'", false);

        Falla::create([
            'CODIGO_REPORTE' => 'TEST-' . uniqid(), 'ID_USUARIO_REPORTA' => $u->ID_USUARIO,
            'ACTIVO_TIPO' => 'equipo_auxiliar', 'ACTIVO_ID' => $a->ID_AUXILIAR,
            'TIPO_REPORTE' => 'corto', 'ESTADO_REPORTE' => 'abierto', 'FECHA_EMISION' => now(),
        ]);
        $this->actingAs($u)->get($ruta)->assertOk()
            ->assertSee('Tiene un reporte de falla abierto')
            ->assertDontSee("toggleDropdown('auxEstadoSelect'", false);
    }

    public function test_borrar_para_siempre_manda_sus_pdf_a_la_papelera_de_drive_y_la_foto_compartida_se_queda(): void
    {
        Bus::fake([DeleteGoogleDriveFile::class]);
        $foto = '/storage/google/FOTOCOMPARTIDA' . uniqid();
        $a = $this->auxiliar(['FOTO' => $foto,
            'LINK_DOC_PROPIEDAD' => '/storage/google/PROPIEDAD' . uniqid(), 'LINK_CERTIFICADO' => '/storage/google/CERT' . uniqid()]);
        $this->auxiliar(['FOTO' => $foto]); // otro del mismo modelo, con la misma foto del catálogo
        $a->delete();

        $this->actingAs($this->usuario('super.admin'))
            ->deleteJson(route('equipos-auxiliares.forceDelete', $a->ID_AUXILIAR))->assertOk();

        $this->assertDatabaseMissing('equipos_auxiliares', ['ID_AUXILIAR' => $a->ID_AUXILIAR]);
        Bus::assertDispatchedAfterResponse(DeleteGoogleDriveFile::class, 2);
    }

    public function test_borrar_para_siempre_tambien_se_lleva_la_foto_si_solo_era_suya(): void
    {
        Bus::fake([DeleteGoogleDriveFile::class]);
        $a = $this->auxiliar(['FOTO' => '/storage/google/FOTOSOLA' . uniqid(), 'LINK_CERTIFICADO' => '/storage/google/CERT' . uniqid()]);
        $a->delete();

        $this->actingAs($this->usuario('super.admin'))
            ->deleteJson(route('equipos-auxiliares.forceDelete', $a->ID_AUXILIAR))->assertOk();

        Bus::assertDispatchedAfterResponse(DeleteGoogleDriveFile::class, 2);
    }
}
