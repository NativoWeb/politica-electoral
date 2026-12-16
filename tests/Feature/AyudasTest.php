<?php

namespace Tests\Feature;

use App\Actions\Votantes\UnifyRecords;
use App\Http\Controllers\AyudaController;
use App\Models\Campaign;
use App\Models\User;
use App\Services\Configuracion\Catalogo;
use App\Services\Configuracion\CatalogoStore;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Concerns\BuildsEventosScenario;
use Tests\TestCase;

// Módulo Ayudas (docs/ayudas.md): CRUD, estados con bitácora, resumen, duplicados, doble envío, permisos, grupo político,
// territorio, auditoría sin texto libre, exportación y catálogos. SQLite; la parte de PostgreSQL está en AyudasPostgresTest.
// Datos inventados: nada real.
class AyudasTest extends TestCase
{
    use BuildsEventosScenario;

    private User $manager;

    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpEventos();
        $this->addMapaVotantesTables();
        (require database_path('migrations/2026_12_16_000001_create_ayudas_tables.php'))->up();
        $this->manager = $this->eventUser(Campaign::DEFAULT_ID, ['view.ayudas', 'manage.ayudas']);
        $this->viewer = $this->eventUser(Campaign::DEFAULT_ID, ['view.ayudas']);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'tipo' => 'salud',
            'fecha_solicitud' => '2026-12-01',
            'solicitante_nombre' => 'Zzay Solicitante Uno',
            'solicitante_telefono' => '300 111 2233',
            'municipio_id' => $this->giron,
            'descripcion' => 'Traslado a clínica en Bucaramanga',
            'beneficiario_nombre' => 'Zzay Beneficiario Uno',
            'beneficiario_cedula' => '1000000001',
            'beneficiario_telefono' => '3109998877',
            'detalle' => 'EPS Zzay, clínica Zzay, acompañante Zzay.',
            'entidad' => 'hospital',
            'entidad_detalle' => 'Zzay Hospital Local',
        ], $overrides);
    }

    private function create(array $overrides = [], ?User $user = null): string
    {
        return $this->actingAs($user ?? $this->manager)->postJson('/ayudas', $this->payload($overrides))->assertCreated()->json('data.id');
    }

    // A row inserted directly (other campaigns, territories, volume).
    private function ayuda(string $campaignId, array $extra = []): string
    {
        $id = (string) Str::uuid();
        DB::table('ayudas')->insert(array_merge([
            'id' => $id, 'campaign_id' => $campaignId, 'tipo' => 'salud', 'solicitante_nombre' => 'Zzay Directa', 'estado' => 'solicitada',
            'geographic_unit_id' => $this->giron, 'prioritaria' => false, 'created_at' => now(), 'updated_at' => now(),
        ], $extra));

        return $id;
    }

    private function ids(string $url, ?User $user = null): array
    {
        return collect($this->actingAs($user ?? $this->manager)->getJson($url)->assertOk()->json('data'))->pluck('id')->all();
    }

    public function test_happy_path_create_list_reload_estado_and_summary(): void
    {
        $id = $this->create();
        $this->create(['beneficiario_cedula' => '1000000002', 'municipio_id' => $this->lebrija, 'tipo' => 'traslado_policial', 'entidad' => 'policia']);
        $this->create(['beneficiario_cedula' => null, 'municipio_id' => $this->giron, 'fecha_solicitud' => '']);

        $created = $this->actingAs($this->manager)->getJson("/ayudas/{$id}")->assertOk()->json('data');
        $this->assertSame('Zzay Solicitante Uno', $created['solicitante']['nombre']);
        $this->assertSame('3001112233', $created['solicitante']['telefono']);
        $this->assertSame(['codigo' => 'salud', 'etiqueta' => 'Salud: traslado o atención'], $created['tipo']);
        $this->assertSame('solicitada', $created['estado']['codigo']);
        $this->assertSame(['id' => $this->giron, 'nombre' => 'Girón', 'provincia' => 'Soto'], $created['municipio']);
        $this->assertSame('hospital', $created['entidad']['codigo']);
        $this->assertTrue($created['puede_editar']);
        $this->assertSame([], $created['seguimientos']);
        $this->assertNull($created['fecha_cierre']);

        $lista = $this->actingAs($this->manager)->getJson('/ayudas/lista')->assertOk()->json();
        $this->assertSame(3, $lista['meta']['total']);
        $this->assertSame(['page' => 1, 'per_page' => 25, 'total' => 3, 'last_page' => 1], $lista['meta']);
        $this->assertSame(3, $lista['resumen']['total']);
        $this->assertSame(['solicitada' => 3, 'en_tramite' => 0, 'realizada' => 0, 'no_concedida' => 0], $lista['resumen']['por_estado']);

        $estado = $this->actingAs($this->manager)->putJson("/ayudas/{$id}/estado", ['estado' => 'en_tramite', 'nota' => 'Llamé al hospital Zzay'])->assertOk();
        $this->assertSame('en_tramite', $estado->json('data.estado.codigo'));
        $this->assertNull($estado->json('data.fecha_cierre'));

        $done = $this->actingAs($this->manager)->putJson("/ayudas/{$id}/estado", ['estado' => 'realizada'])->assertOk();
        $this->assertSame(Carbon::now('America/Bogota')->toDateString(), $done->json('data.fecha_cierre'));
        $seg = $done->json('data.seguimientos');
        $this->assertCount(2, $seg);
        $this->assertSame(['solicitada', 'en_tramite'], [$seg[0]['estado_anterior'], $seg[0]['estado_nuevo']]);
        $this->assertSame('Llamé al hospital Zzay', $seg[0]['nota']);
        $this->assertSame(['en_tramite', 'realizada'], [$seg[1]['estado_anterior'], $seg[1]['estado_nuevo']]);
        $this->assertSame($this->manager->name, $seg[1]['usuario']);

        $nota = $this->actingAs($this->manager)->postJson("/ayudas/{$id}/seguimientos", ['nota' => 'Se entregó la orden'])->assertCreated();
        $this->assertCount(3, $nota->json('data.seguimientos'));
        $this->assertNull($nota->json('data.seguimientos.2.estado_nuevo'));

        // The summary equals the SQL of the same set.
        $lista = $this->actingAs($this->manager)->getJson('/ayudas/lista')->json();
        $sql = DB::table('ayudas')->whereNull('deleted_at')->selectRaw('estado, count(*) as n')->groupBy('estado')->pluck('n', 'estado')->all();
        $this->assertSame(1, $sql['realizada']);
        $this->assertSame((int) $sql['realizada'], $lista['resumen']['por_estado']['realizada']);
        $this->assertSame((int) $sql['solicitada'], $lista['resumen']['por_estado']['solicitada']);
        $porMunicipio = collect($lista['resumen']['por_municipio'])->keyBy('nombre');
        $this->assertSame(2, $porMunicipio['Girón']['total']);
        $this->assertSame(1, $porMunicipio['Girón']['por_estado']['realizada']);
        $this->assertSame(1, $porMunicipio['Lebrija']['total']);
        $this->assertSame($this->giron, $porMunicipio['Girón']['municipio_id']);

        // Reload: what was saved is what is read, including the empty date as null.
        $sinFecha = collect($lista['data'])->firstWhere('beneficiario.cedula', null);
        $this->assertNull($sinFecha['fecha_solicitud']);
        $this->assertDatabaseHas('ayudas', ['id' => $id, 'estado' => 'realizada', 'created_by' => $this->manager->id, 'updated_by' => $this->manager->id, 'campaign_id' => Campaign::DEFAULT_ID]);
    }

    public function test_update_edits_only_what_is_sent_and_ignores_the_estado(): void
    {
        $id = $this->create();
        $res = $this->actingAs($this->manager)->putJson("/ayudas/{$id}", [
            'estado' => 'realizada', 'descripcion' => 'Cita con especialista', 'prioritaria' => true, 'municipio_id' => $this->lebrija,
        ])->assertOk();
        $this->assertSame('Cita con especialista', $res->json('data.descripcion'));
        $this->assertTrue($res->json('data.prioritaria'));
        $this->assertSame('Lebrija', $res->json('data.municipio.nombre'));
        $this->assertSame('Zzay Solicitante Uno', $res->json('data.solicitante.nombre'));
        $this->assertSame('solicitada', $res->json('data.estado.codigo'));
        $this->assertNull($res->json('data.fecha_cierre'));

        $this->actingAs($this->manager)->putJson("/ayudas/{$id}", ['solicitante_nombre' => ''])->assertUnprocessable()->assertJsonValidationErrors('solicitante_nombre');
        $this->actingAs($this->manager)->putJson("/ayudas/{$id}", ['detalle' => null, 'beneficiario_cedula' => null])->assertOk()->assertJsonPath('data.detalle', null);
    }

    public function test_permissions_view_manage_and_write_roles(): void
    {
        $id = $this->create();
        $nobody = $this->eventUser(Campaign::DEFAULT_ID, ['view.votantes']);

        $this->actingAs($nobody)->getJson('/ayudas/lista')->assertForbidden();
        $this->actingAs($nobody)->getJson("/ayudas/{$id}")->assertForbidden();
        $this->actingAs($nobody)->get('/ayudas')->assertRedirect('/');
        $this->actingAs($nobody)->get('/ayudas/exportar')->assertRedirect('/');
        $this->actingAs($nobody)->getJson('/ayudas/persona/'.$this->lider(Campaign::DEFAULT_ID, 'Zzay Ficha', null))->assertForbidden();

        // view.ayudas without manage.ayudas: reads, never writes.
        $this->actingAs($this->viewer)->getJson('/ayudas/lista')->assertOk();
        $this->actingAs($this->viewer)->postJson('/ayudas', $this->payload())->assertForbidden();
        $this->actingAs($this->viewer)->putJson("/ayudas/{$id}", ['descripcion' => 'x'])->assertForbidden();
        $this->actingAs($this->viewer)->putJson("/ayudas/{$id}/estado", ['estado' => 'en_tramite'])->assertForbidden();
        $this->actingAs($this->viewer)->postJson("/ayudas/{$id}/seguimientos", ['nota' => 'x'])->assertForbidden();
        $this->actingAs($this->viewer)->deleteJson("/ayudas/{$id}")->assertForbidden();
        $this->assertSame('solicitada', DB::table('ayudas')->where('id', $id)->value('estado'));
        $this->assertFalse($this->actingAs($this->viewer)->getJson("/ayudas/{$id}")->json('data.puede_editar'));

        // manage.ayudas with a role that cannot write data (consulta ejecutiva).
        $consulta = $this->eventUser(Campaign::DEFAULT_ID, ['view.ayudas', 'manage.ayudas'], 'R10_CONSULTA_EJECUTIVA');
        $this->actingAs($consulta)->postJson('/ayudas', $this->payload())->assertForbidden();
        $this->actingAs($consulta)->getJson('/ayudas/lista')->assertOk();
        $this->assertFalse($this->actingAs($consulta)->get('/ayudas')->assertOk()->viewData('page')['props']['permisos']['gestionar'] ?? true);

        auth()->logout();
        $this->getJson('/ayudas/lista')->assertUnauthorized();
        $this->post('/ayudas', $this->payload())->assertRedirect('/login');
        $this->assertSame(1, DB::table('ayudas')->count());
    }

    public function test_the_page_gets_catalogs_municipios_and_permissions(): void
    {
        $res = $this->actingAs($this->manager)->get('/ayudas?estado=en_tramite&tipo=salud&municipio=no-es-uuid&q=%20%20')->assertOk();
        $props = $res->viewData('page')['props'];
        $this->assertSame('Ayudas/Index', $res->viewData('page')['component']);
        $this->assertSame(['salud', 'educacion', 'traslado_policial', 'otro'], array_column($props['catalogos']['tipos'], 'codigo'));
        $this->assertSame(['gobernacion', 'hospital', 'gestor', 'policia', 'otra'], array_column($props['catalogos']['entidades'], 'codigo'));
        $this->assertSame(['solicitada', 'en_tramite', 'realizada', 'no_concedida'], array_column($props['catalogos']['estados'], 'codigo'));
        $this->assertContains($this->giron, array_column($props['municipios'], 'id'));
        $this->assertTrue($props['permisos']['gestionar']);
        $this->assertSame('en_tramite', $props['filtros']['estado']);
        $this->assertNull($props['filtros']['municipio']);
        $this->assertNull($props['filtros']['q']);

        $limited = $this->eventUser(Campaign::DEFAULT_ID, ['view.ayudas'], 'R02_ADMIN_FUNCIONAL', [$this->giron]);
        $props = $this->actingAs($limited)->get('/ayudas')->assertOk()->viewData('page')['props'];
        $this->assertSame([$this->giron], array_column($props['municipios'], 'id'));
        $this->assertFalse($props['permisos']['gestionar']);
    }

    public function test_limited_territory_never_sees_other_municipios_or_ayudas_without_municipio(): void
    {
        $girón = $this->ayuda(Campaign::DEFAULT_ID, ['solicitante_nombre' => 'Zzay En Giron']);
        $lebrija = $this->ayuda(Campaign::DEFAULT_ID, ['solicitante_nombre' => 'Zzay En Lebrija', 'geographic_unit_id' => $this->lebrija]);
        $sin = $this->ayuda(Campaign::DEFAULT_ID, ['solicitante_nombre' => 'Zzay Sin Municipio', 'geographic_unit_id' => null]);
        $limited = $this->eventUser(Campaign::DEFAULT_ID, ['view.ayudas', 'manage.ayudas'], 'R02_ADMIN_FUNCIONAL', [$this->giron]);
        $free = $this->manager;

        $this->assertEqualsCanonicalizing([$girón], $this->ids('/ayudas/lista', $limited));
        $this->assertEqualsCanonicalizing([$girón, $lebrija, $sin], $this->ids('/ayudas/lista', $free));
        $lista = $this->actingAs($limited)->getJson('/ayudas/lista')->json();
        $this->assertSame(1, $lista['resumen']['total']);
        $this->assertSame(['Girón'], array_column($lista['resumen']['por_municipio'], 'nombre'));
        $this->assertSame([$sin], $this->ids('/ayudas/lista?municipio=sin', $free));
        $this->assertSame([], $this->ids('/ayudas/lista?municipio=sin', $limited));
        $this->assertSame([], $this->ids("/ayudas/lista?municipio={$this->lebrija}", $limited));

        foreach ([$lebrija, $sin] as $hidden) {
            $this->actingAs($limited)->getJson("/ayudas/{$hidden}")->assertNotFound();
            $this->actingAs($limited)->putJson("/ayudas/{$hidden}", ['descripcion' => 'x'])->assertNotFound();
            $this->actingAs($limited)->putJson("/ayudas/{$hidden}/estado", ['estado' => 'en_tramite'])->assertNotFound();
            $this->actingAs($limited)->postJson("/ayudas/{$hidden}/seguimientos", ['nota' => 'x'])->assertNotFound();
            $this->actingAs($limited)->deleteJson("/ayudas/{$hidden}")->assertNotFound();
        }
        $this->actingAs($limited)->getJson("/ayudas/{$girón}")->assertOk();

        // Creating: only inside the territory, and a municipio is required (otherwise nobody in the territory would see it).
        $this->actingAs($limited)->postJson('/ayudas', $this->payload(['municipio_id' => $this->lebrija]))->assertForbidden();
        $this->actingAs($limited)->postJson('/ayudas', $this->payload(['municipio_id' => null]))->assertUnprocessable()->assertJsonValidationErrors('municipio_id')->assertJsonPath('errors.municipio_id.0', 'Elige el municipio de la ayuda.');
        $this->actingAs($limited)->postJson('/ayudas', $this->payload())->assertCreated();
        $this->actingAs($limited)->putJson("/ayudas/{$girón}", ['municipio_id' => $this->lebrija])->assertForbidden();
        $this->assertSame($this->giron, DB::table('ayudas')->where('id', $girón)->value('geographic_unit_id'));
    }

    public function test_persona_lists_ayudas_where_the_ficha_is_solicitante_or_beneficiario_within_scope(): void
    {
        $ficha = $this->lider(Campaign::DEFAULT_ID, 'Zzay Ficha Referente', '1000000099');
        $otra = $this->lider(Campaign::DEFAULT_ID, 'Zzay Otra Ficha', '1000000098');
        $comoSolicitante = $this->create(['solicitante_lider_id' => $ficha]);
        $comoBeneficiario = $this->create(['beneficiario_cedula' => '1000000003', 'beneficiario_lider_id' => $ficha]);
        $this->create(['beneficiario_cedula' => '1000000004', 'solicitante_lider_id' => $otra]);

        $res = $this->actingAs($this->viewer)->getJson("/ayudas/persona/{$ficha}")->assertOk();
        $this->assertEqualsCanonicalizing([$comoSolicitante, $comoBeneficiario], array_column($res->json('data'), 'id'));
        $this->assertSame('Zzay Ficha Referente', collect($res->json('data'))->firstWhere('id', $comoSolicitante)['solicitante']['lider_nombre']);
        $this->actingAs($this->viewer)->getJson('/ayudas/persona/'.Str::uuid())->assertNotFound();

        // Another grupo's ficha does not exist for us; a subgrupo's ficha opens (read only).
        $ajena = $this->lider($this->campY, 'Zzay Ficha Ajena', '1000000097');
        $this->actingAs($this->viewer)->getJson("/ayudas/persona/{$ajena}")->assertNotFound();
        $sub = $this->lider($this->campX, 'Zzay Ficha Sub', '1000000096');
        $this->ayuda($this->campX, ['solicitante_lider_id' => $sub]);
        $this->assertCount(1, $this->actingAs($this->viewer)->getJson("/ayudas/persona/{$sub}")->assertOk()->json('data'));

        // Territory: a ficha outside it is denied; a ficha of Lebrija with alcance político in Girón opens, but the
        // ayudas of Lebrija stay hidden and only the ones in Girón are listed.
        $limited = $this->eventUser(Campaign::DEFAULT_ID, ['view.ayudas'], 'R02_ADMIN_FUNCIONAL', [$this->giron]);
        $fuera = $this->lider(Campaign::DEFAULT_ID, 'Zzay Ficha Lebrija', '1000000095', ['geographic_unit_id' => $this->lebrija]);
        $this->actingAs($limited)->getJson("/ayudas/persona/{$fuera}")->assertForbidden();
        DB::table('lider_municipios_influencia')->insert(['id' => (string) Str::uuid(), 'lider_id' => $fuera, 'geographic_unit_id' => $this->giron,
            'alcance_politico' => true, 'created_at' => now(), 'updated_at' => now()]);
        $enLebrija = $this->ayuda(Campaign::DEFAULT_ID, ['solicitante_lider_id' => $fuera, 'geographic_unit_id' => $this->lebrija]);
        $enGiron = $this->ayuda(Campaign::DEFAULT_ID, ['beneficiario_lider_id' => $fuera, 'geographic_unit_id' => $this->giron]);
        $res = $this->actingAs($limited)->getJson("/ayudas/persona/{$fuera}")->assertOk();
        $this->assertSame([$enGiron], array_column($res->json('data'), 'id'));
        $this->actingAs($limited)->getJson("/ayudas/{$enLebrija}")->assertNotFound();
        $this->assertNotContains($enLebrija, $this->ids('/ayudas/lista', $limited));
    }

    public function test_another_grupo_is_a_404_and_a_subgrupo_is_read_only(): void
    {
        $ajena = $this->ayuda($this->campY, ['solicitante_nombre' => 'Zzay Ajena']);
        $sub = $this->ayuda($this->campX, ['solicitante_nombre' => 'Zzay Del Subgrupo']);
        $propia = $this->ayuda(Campaign::DEFAULT_ID);

        $this->assertEqualsCanonicalizing([$sub, $propia], $this->ids('/ayudas/lista'));
        $this->actingAs($this->manager)->getJson("/ayudas/{$ajena}")->assertNotFound();
        $this->actingAs($this->manager)->putJson("/ayudas/{$ajena}/estado", ['estado' => 'en_tramite'])->assertNotFound();
        $this->actingAs($this->manager)->deleteJson("/ayudas/{$ajena}")->assertNotFound();

        // The CD reads its subgrupo's ayuda, but cannot write on it.
        $this->actingAs($this->manager)->getJson("/ayudas/{$sub}")->assertOk()->assertJsonPath('data.puede_editar', false);
        $this->actingAs($this->manager)->putJson("/ayudas/{$sub}", ['descripcion' => 'x'])->assertForbidden();
        $this->actingAs($this->manager)->putJson("/ayudas/{$sub}/estado", ['estado' => 'en_tramite'])->assertForbidden();
        $this->actingAs($this->manager)->postJson("/ayudas/{$sub}/seguimientos", ['nota' => 'x'])->assertForbidden();
        $this->actingAs($this->manager)->deleteJson("/ayudas/{$sub}")->assertForbidden();
        $this->assertSame('solicitada', DB::table('ayudas')->where('id', $sub)->value('estado'));
        $this->assertNull(DB::table('ayudas')->where('id', $sub)->value('deleted_at'));

        // The subgrupo does not see the CD's, and writes its own.
        $userX = $this->eventUser($this->campX, ['view.ayudas', 'manage.ayudas']);
        $this->assertSame([$sub], $this->ids('/ayudas/lista', $userX));
        $this->actingAs($userX)->getJson("/ayudas/{$propia}")->assertNotFound();
        $this->actingAs($userX)->putJson("/ayudas/{$sub}/estado", ['estado' => 'en_tramite'])->assertOk();
        $created = $this->actingAs($userX)->postJson('/ayudas', $this->payload())->assertCreated();
        $this->assertSame($this->campX, DB::table('ayudas')->where('id', $created->json('data.id'))->value('campaign_id'));
    }

    public function test_the_campaign_comes_from_the_server_never_from_the_request(): void
    {
        $res = $this->actingAs($this->manager)->postJson('/ayudas', $this->payload(['campaign_id' => $this->campY, 'created_by' => (string) Str::uuid(), 'estado_forzado' => 'x']))->assertCreated();
        $this->assertSame(Campaign::DEFAULT_ID, DB::table('ayudas')->where('id', $res->json('data.id'))->value('campaign_id'));
        $this->assertSame($this->manager->id, DB::table('ayudas')->where('id', $res->json('data.id'))->value('created_by'));
    }

    public function test_validation_rules(): void
    {
        $post = fn (array $o) => $this->actingAs($this->manager)->postJson('/ayudas', $this->payload($o));
        $post(['solicitante_nombre' => ''])->assertUnprocessable()->assertJsonValidationErrors('solicitante_nombre');
        $post(['solicitante_nombre' => '   '])->assertUnprocessable()->assertJsonValidationErrors('solicitante_nombre');
        $post(['solicitante_nombre' => str_repeat('a', 201)])->assertUnprocessable()->assertJsonValidationErrors('solicitante_nombre');
        $post(['tipo' => null])->assertUnprocessable()->assertJsonValidationErrors('tipo');
        $post(['tipo' => 'inventado'])->assertUnprocessable()->assertJsonValidationErrors('tipo');
        $post(['entidad' => 'inventada'])->assertUnprocessable()->assertJsonValidationErrors('entidad');
        $post(['estado' => 'archivada'])->assertUnprocessable()->assertJsonValidationErrors('estado');
        $post(['fecha_solicitud' => '2026-02-31'])->assertUnprocessable()->assertJsonValidationErrors('fecha_solicitud');
        $post(['fecha_solicitud' => '01/12/2026'])->assertUnprocessable()->assertJsonValidationErrors('fecha_solicitud');
        $post(['beneficiario_cedula' => 'ABC123'])->assertUnprocessable()->assertJsonValidationErrors('beneficiario_cedula');
        $post(['beneficiario_cedula' => '1234'])->assertUnprocessable()->assertJsonValidationErrors('beneficiario_cedula');
        $post(['beneficiario_cedula' => '123456789012'])->assertUnprocessable()->assertJsonValidationErrors('beneficiario_cedula');
        $post(['solicitante_telefono' => '12'])->assertUnprocessable()->assertJsonValidationErrors('solicitante_telefono');
        $post(['descripcion' => str_repeat('a', 301)])->assertUnprocessable()->assertJsonValidationErrors('descripcion');
        $post(['detalle' => str_repeat('a', 4001)])->assertUnprocessable()->assertJsonValidationErrors('detalle');
        $post(['prioritaria' => 'tal vez'])->assertUnprocessable()->assertJsonValidationErrors('prioritaria');
        $post(['solicitante_nombre' => ['x']])->assertUnprocessable()->assertJsonValidationErrors('solicitante_nombre');
        $post(['municipio_id' => $this->soto])->assertUnprocessable()->assertJsonValidationErrors('municipio_id');
        $post(['municipio_id' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('municipio_id');
        $post(['municipio_id' => 'no-uuid'])->assertUnprocessable();
        $post(['request_token' => 'no-uuid'])->assertUnprocessable()->assertJsonValidationErrors('request_token');
        $this->assertSame(0, DB::table('ayudas')->count());

        // Fichas to link: of the own campaign only, never created.
        $ajena = $this->lider($this->campY, 'Zzay Ficha Ajena', '1000000090');
        $subficha = $this->lider($this->campX, 'Zzay Ficha Sub', '1000000091');
        $post(['solicitante_lider_id' => $ajena])->assertUnprocessable()->assertJsonValidationErrors('solicitante_lider_id');
        $post(['beneficiario_lider_id' => $subficha])->assertUnprocessable()->assertJsonValidationErrors('beneficiario_lider_id');
        $post(['beneficiario_lider_id' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('beneficiario_lider_id');
        $this->assertSame(0, DB::table('ayudas')->count());
        $lideres = DB::table('lideres')->count();

        // Normalization: the cédula keeps digits, the phone loses its separators, spaces collapse.
        $ok = $post(['beneficiario_cedula' => '90.000.099', 'solicitante_telefono' => '(300) 111-2233', 'beneficiario_telefono' => '+57 310 999 8877',
            'solicitante_nombre' => '  Zzay   Nombre   Largo ', 'tipo' => 'otro', 'entidad' => null, 'municipio_id' => null, 'estado' => 'en_tramite'])->assertCreated();
        $this->assertSame('90000099', $ok->json('data.beneficiario.cedula'));
        $this->assertSame('3001112233', $ok->json('data.solicitante.telefono'));
        $this->assertSame('+573109998877', $ok->json('data.beneficiario.telefono'));
        $this->assertSame('Zzay Nombre Largo', $ok->json('data.solicitante.nombre'));
        $this->assertSame('en_tramite', $ok->json('data.estado.codigo'));
        $this->assertNull($ok->json('data.entidad'));
        $this->assertNull($ok->json('data.municipio'));
        $this->assertSame($lideres, DB::table('lideres')->count());

        // Only the three required fields are required: the rest of the Excel's gaps are fine.
        $this->actingAs($this->manager)->postJson('/ayudas', ['tipo' => 'otro', 'solicitante_nombre' => 'Zzay Minimo'])->assertCreated()
            ->assertJsonPath('data.fecha_solicitud', null)->assertJsonPath('data.estado.codigo', 'solicitada');

        // Closed on creation: fecha_cierre is set.
        $this->assertSame(Carbon::now('America/Bogota')->toDateString(),
            $post(['beneficiario_cedula' => '1000000055', 'estado' => 'realizada'])->assertCreated()->json('data.fecha_cierre'));
    }

    public function test_a_catalog_option_switched_off_is_refused_for_new_ayudas_but_kept_on_the_old_ones(): void
    {
        (require database_path('migrations/2026_11_19_000001_create_centro_configuracion_tables.php'))->up();
        $id = $this->create();
        DB::table('catalogo_opciones')->where('catalogo', 'ayuda_tipos')->where('valor', 'salud')->update(['activo' => false]);
        app(CatalogoStore::class)->olvidar();

        $this->actingAs($this->manager)->postJson('/ayudas', $this->payload(['beneficiario_cedula' => '1000000070']))->assertUnprocessable()->assertJsonValidationErrors('tipo');
        $this->actingAs($this->manager)->putJson("/ayudas/{$id}", ['descripcion' => 'Se conserva el tipo'])->assertOk()->assertJsonPath('data.tipo.codigo', 'salud');
        $this->assertNotContains('salud', array_column($this->actingAs($this->manager)->get('/ayudas')->viewData('page')['props']['catalogos']['tipos'], 'codigo'));
    }

    public function test_the_same_request_token_creates_a_single_ayuda(): void
    {
        $token = (string) Str::uuid();
        $first = $this->actingAs($this->manager)->postJson('/ayudas', $this->payload(['request_token' => $token]))->assertCreated();
        $second = $this->actingAs($this->manager)->postJson('/ayudas', $this->payload(['request_token' => $token]))->assertOk();
        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(1, DB::table('ayudas')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'AYUDA_CREADA')->count());

        // Another token is another ayuda (and the same cédula then is a duplicate: 409, not a second record).
        $this->actingAs($this->manager)->postJson('/ayudas', $this->payload(['request_token' => (string) Str::uuid()]))->assertStatus(409);
        $this->assertSame(1, DB::table('ayudas')->count());

        // The same token of another grupo político is not a replay.
        $other = $this->eventUser($this->campY, ['view.ayudas', 'manage.ayudas']);
        $res = $this->actingAs($other)->postJson('/ayudas', $this->payload(['request_token' => $token]))->assertCreated();
        $this->assertNotSame($first->json('data.id'), $res->json('data.id'));

        // A replay after the ayuda was deleted does not bring it back.
        $this->actingAs($this->manager)->deleteJson('/ayudas/'.$first->json('data.id'))->assertOk();
        $this->actingAs($this->manager)->postJson('/ayudas', $this->payload(['request_token' => $token]))->assertUnprocessable();
    }

    public function test_an_open_ayuda_of_the_same_cedula_and_tipo_is_a_conflict_unless_confirmed(): void
    {
        $first = $this->create();
        $res = $this->actingAs($this->manager)->postJson('/ayudas', $this->payload())->assertStatus(409);
        $this->assertSame('Ya hay una ayuda abierta para esta persona.', $res->json('message'));
        $this->assertSame($first, $res->json('duplicado.id'));
        $this->assertSame(1, DB::table('ayudas')->count());

        // Another tipo, another cédula or no cédula: not a duplicate.
        $this->create(['tipo' => 'otro']);
        $this->create(['beneficiario_cedula' => '1000000011']);
        $this->create(['beneficiario_cedula' => null]);
        $this->create(['beneficiario_cedula' => null]);

        // Confirmed on purpose.
        $this->actingAs($this->manager)->postJson('/ayudas', $this->payload(['confirmar_duplicado' => true]))->assertCreated();
        $this->assertSame(6, DB::table('ayudas')->count());

        // Closed ones do not count (and neither do deleted ones).
        $cedula = '1000000012';
        $closed = $this->create(['beneficiario_cedula' => $cedula]);
        $this->actingAs($this->manager)->putJson("/ayudas/{$closed}/estado", ['estado' => 'realizada'])->assertOk();
        $again = $this->create(['beneficiario_cedula' => $cedula]);
        $this->actingAs($this->manager)->deleteJson("/ayudas/{$again}")->assertOk();
        $this->create(['beneficiario_cedula' => $cedula]);

        // Editing a cédula into an open duplicate is also a conflict.
        $mine = $this->create(['beneficiario_cedula' => '1000000013']);
        $this->actingAs($this->manager)->putJson("/ayudas/{$mine}", ['beneficiario_cedula' => '1000000001'])->assertStatus(409)->assertJsonPath('duplicado.id', $first);
        $this->actingAs($this->manager)->putJson("/ayudas/{$mine}", ['beneficiario_cedula' => '1000000001', 'confirmar_duplicado' => true])->assertOk();
        // Saving it again unchanged is never a conflict with the other one.
        $this->actingAs($this->manager)->putJson("/ayudas/{$mine}", ['descripcion' => 'Otra descripción', 'beneficiario_cedula' => '1000000001'])->assertOk();

        // A duplicate in a subgrupo or another grupo is not ours: it does not block and its id is never given away.
        $this->ayuda($this->campY, ['beneficiario_cedula' => '1000000020']);
        $this->ayuda($this->campX, ['beneficiario_cedula' => '1000000021']);
        $this->create(['beneficiario_cedula' => '1000000020']);
        $this->create(['beneficiario_cedula' => '1000000021']);
    }

    public function test_estado_rules_and_fecha_cierre(): void
    {
        $id = $this->create();
        $put = fn (array $b) => $this->actingAs($this->manager)->putJson("/ayudas/{$id}/estado", $b);

        $put(['estado' => 'solicitada'])->assertUnprocessable()->assertJsonValidationErrors('estado');
        $put(['estado' => 'archivada'])->assertUnprocessable()->assertJsonValidationErrors('estado');
        $put([])->assertUnprocessable()->assertJsonValidationErrors('estado');
        $put(['estado' => 'en_tramite', 'nota' => str_repeat('a', 4001)])->assertUnprocessable()->assertJsonValidationErrors('nota');
        $this->assertSame(0, DB::table('ayuda_seguimientos')->count());

        $put(['estado' => 'no_concedida', 'nota' => 'No hay cupo'])->assertOk()->assertJsonPath('data.fecha_cierre', Carbon::now('America/Bogota')->toDateString());
        $put(['estado' => 'no_concedida'])->assertUnprocessable();
        // Closed to closed keeps it closed.
        $put(['estado' => 'realizada'])->assertOk()->assertJsonPath('data.estado.codigo', 'realizada');
        // Reopening a closed one needs a note.
        $put(['estado' => 'en_tramite'])->assertUnprocessable()->assertJsonValidationErrors('nota');
        $put(['estado' => 'solicitada', 'nota' => '   '])->assertUnprocessable()->assertJsonValidationErrors('nota');
        $this->assertSame('realizada', DB::table('ayudas')->where('id', $id)->value('estado'));
        $reopened = $put(['estado' => 'en_tramite', 'nota' => 'Faltaba un documento'])->assertOk();
        $this->assertNull($reopened->json('data.fecha_cierre'));
        $this->assertSame(['solicitada', 'no_concedida', 'realizada', 'en_tramite'], array_merge(
            [$reopened->json('data.seguimientos.0.estado_anterior')], array_column($reopened->json('data.seguimientos'), 'estado_nuevo')));
        $this->assertSame(3, DB::table('ayuda_seguimientos')->where('ayuda_id', $id)->whereNotNull('estado_nuevo')->count());

        // A note alone needs text.
        $this->actingAs($this->manager)->postJson("/ayudas/{$id}/seguimientos", ['nota' => '  '])->assertUnprocessable()->assertJsonValidationErrors('nota');
        $this->actingAs($this->manager)->postJson("/ayudas/{$id}/seguimientos", [])->assertUnprocessable();
    }

    public function test_delete_is_logical_and_the_ayuda_disappears_everywhere(): void
    {
        $ficha = $this->lider(Campaign::DEFAULT_ID, 'Zzay Ficha', null);
        $id = $this->create(['solicitante_lider_id' => $ficha]);
        $keep = $this->create(['beneficiario_cedula' => '1000000031']);

        $this->actingAs($this->manager)->deleteJson("/ayudas/{$id}")->assertOk()->assertJsonPath('success', true);
        $this->assertNotNull(DB::table('ayudas')->where('id', $id)->value('deleted_at'));
        $this->assertSame([$keep], $this->ids('/ayudas/lista'));
        $this->assertSame(1, $this->actingAs($this->manager)->getJson('/ayudas/lista')->json('resumen.total'));
        $this->assertSame([], $this->ids("/ayudas/persona/{$ficha}"));
        $this->actingAs($this->manager)->getJson("/ayudas/{$id}")->assertNotFound();
        $this->actingAs($this->manager)->putJson("/ayudas/{$id}", ['descripcion' => 'x'])->assertNotFound();
        $this->actingAs($this->manager)->putJson("/ayudas/{$id}/estado", ['estado' => 'en_tramite'])->assertNotFound();
        $this->actingAs($this->manager)->deleteJson("/ayudas/{$id}")->assertNotFound();
    }

    public function test_list_filters_search_and_pagination(): void
    {
        $this->ayuda(Campaign::DEFAULT_ID, ['solicitante_nombre' => 'Zzay José Pérez', 'beneficiario_cedula' => '1000000041', 'tipo' => 'educacion',
            'fecha_solicitud' => '2026-11-10', 'estado' => 'realizada', 'prioritaria' => true, 'entidad' => 'gobernacion', 'descripcion' => 'Ubicación 100% docente']);
        $this->ayuda(Campaign::DEFAULT_ID, ['solicitante_nombre' => 'Zzay Ana', 'beneficiario_nombre' => 'Zzay Beto_X', 'fecha_solicitud' => '2026-12-05', 'geographic_unit_id' => $this->lebrija]);
        $this->ayuda(Campaign::DEFAULT_ID, ['solicitante_nombre' => 'Zzay Sin Fecha', 'fecha_solicitud' => null, 'estado' => 'en_tramite']);

        $names = fn (string $q) => collect($this->actingAs($this->manager)->getJson("/ayudas/lista{$q}")->assertOk()->json('data'))->pluck('solicitante.nombre')->sort()->values()->all();
        $this->assertSame(['Zzay Ana'], $names('?q=beto_x'));
        $this->assertSame(['Zzay Ana', 'Zzay José Pérez', 'Zzay Sin Fecha'], $names('?q=zzay'));
        // Wildcards of the user are literal text: "%" only matches the one description that has a "%" (not everything).
        $this->assertSame(['Zzay José Pérez'], $names('?q=%25'));
        $this->assertSame(['Zzay José Pérez'], $names('?q=100%25'));
        $this->assertSame(['Zzay Ana'], $names('?q=Beto_'));
        $this->assertSame([], $names('?q=Beto%25X'));
        $this->assertSame(['Zzay José Pérez'], $names('?q=1000000041'));
        $this->assertSame(['Zzay José Pérez'], $names('?tipo=educacion'));
        $this->assertSame(['Zzay José Pérez'], $names('?entidad=gobernacion'));
        $this->assertSame(['Zzay José Pérez'], $names('?estado=realizada'));
        $this->assertSame(['Zzay José Pérez'], $names('?prioritaria=1'));
        $this->assertSame(['Zzay Ana'], $names('?desde=2026-12-01&hasta=2026-12-31'));
        $this->assertSame(['Zzay Ana'], $names("?municipio={$this->lebrija}"));
        // Invalid filters are ignored, never an error.
        $this->assertCount(3, $names('?estado=nada&tipo=%27%3B&desde=ayer&municipio=x&page=abc'));
        $this->assertSame(1, $this->actingAs($this->manager)->getJson('/ayudas/lista?estado=en_tramite')->json('resumen.total'));

        // Open and prioritarias first, closed last; the one without date after the dated ones.
        $order = collect($this->actingAs($this->manager)->getJson('/ayudas/lista')->json('data'))->pluck('solicitante.nombre')->all();
        $this->assertSame(['Zzay Ana', 'Zzay Sin Fecha', 'Zzay José Pérez'], $order);

        // 25 per page; the summary covers the whole filtered set, not the page.
        for ($i = 0; $i < 24; $i++) {
            $this->ayuda(Campaign::DEFAULT_ID, ['solicitante_nombre' => 'Zzay Volumen '.$i, 'estado' => 'en_tramite']);
        }
        $p1 = $this->actingAs($this->manager)->getJson('/ayudas/lista')->json();
        $p2 = $this->actingAs($this->manager)->getJson('/ayudas/lista?page=2')->json();
        $this->assertSame(['page' => 1, 'per_page' => 25, 'total' => 27, 'last_page' => 2], $p1['meta']);
        $this->assertCount(25, $p1['data']);
        $this->assertCount(2, $p2['data']);
        $this->assertSame(2, $p2['meta']['page']);
        $this->assertSame(27, $p2['resumen']['total']);
        $this->assertSame(array_sum($p1['resumen']['por_estado']), 27);
        $this->assertEmpty(array_intersect(array_column($p1['data'], 'id'), array_column($p2['data'], 'id')));
        $this->assertSame([], $this->actingAs($this->manager)->getJson('/ayudas/lista?page=9')->json('data'));
    }

    public function test_audit_log_never_gets_free_text_names_cedulas_or_phones(): void
    {
        $id = $this->create(['detalle' => 'DETALLE-SECRETO-ZZAY', 'descripcion' => 'DESCRIPCION-SECRETA-ZZAY']);
        $this->actingAs($this->manager)->putJson("/ayudas/{$id}", ['detalle' => 'OTRO-DETALLE-ZZAY', 'beneficiario_cedula' => '1000000077', 'solicitante_telefono' => '3201234567'])->assertOk();
        $this->actingAs($this->manager)->putJson("/ayudas/{$id}/estado", ['estado' => 'en_tramite', 'nota' => 'NOTA-SECRETA-ZZAY'])->assertOk();
        $this->actingAs($this->manager)->postJson("/ayudas/{$id}/seguimientos", ['nota' => 'SEGUIMIENTO-SECRETO-ZZAY'])->assertCreated();
        $this->actingAs($this->manager)->deleteJson("/ayudas/{$id}")->assertOk();

        $logs = DB::table('audit_logs')->get();
        $this->assertGreaterThanOrEqual(6, $logs->count());
        $dump = json_encode($logs, JSON_UNESCAPED_UNICODE);
        foreach (['SECRET', 'Zzay', 'OTRO-DETALLE', '1000000001', '1000000077', '3109998877', '3201234567', '3001112233', 'clínica'] as $leak) {
            $this->assertStringNotContainsString($leak, $dump, "audit_logs contiene «{$leak}»");
        }

        $estado = $logs->firstWhere('action', 'AYUDA_ESTADO');
        $this->assertSame($id, $estado->entity_id);
        $this->assertSame(['ayuda_id' => $id, 'de' => 'solicitada', 'a' => 'en_tramite'], json_decode($estado->metadata, true));
        $this->assertNotNull($logs->firstWhere('action', 'AYUDA_CREADA'));
        $this->assertNotNull($logs->firstWhere('action', 'AYUDA_ELIMINADA'));
        // The generic row of the request keeps only the names of the fields and the id of the ayuda.
        $put = $logs->first(fn ($l) => str_starts_with($l->action, 'PUT ayudas.update'));
        $this->assertSame($id, $put->entity_id);
        $this->assertSame(['campos' => ['detalle', 'beneficiario_cedula', 'solicitante_telefono']], json_decode($put->metadata, true));
        $this->assertSame('ayuda', $put->entity_type);
        $nota = $logs->first(fn ($l) => str_starts_with($l->action, 'POST ayudas.nota'));
        $this->assertSame('ayuda', $nota->entity_type);
        $this->assertSame($id, $nota->entity_id);
    }

    public function test_every_response_is_no_store_including_errors(): void
    {
        $id = $this->create();
        foreach (['/ayudas', '/ayudas/lista', "/ayudas/{$id}", '/ayudas/persona/'.$this->lider(Campaign::DEFAULT_ID, 'Zzay F', null)] as $url) {
            $this->assertStringContainsString('no-store', $this->actingAs($this->manager)->get($url)->assertOk()->headers->get('Cache-Control'), $url);
        }
        $this->assertStringContainsString('no-store', $this->actingAs($this->manager)->postJson('/ayudas', $this->payload(['solicitante_nombre' => '']))->assertUnprocessable()->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $this->actingAs($this->manager)->getJson('/ayudas/'.Str::uuid())->assertNotFound()->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $this->actingAs($this->viewer)->postJson('/ayudas', $this->payload())->assertForbidden()->headers->get('Cache-Control'));
        $nobody = $this->eventUser(Campaign::DEFAULT_ID, []);
        $this->assertStringContainsString('no-store', $this->actingAs($nobody)->getJson('/ayudas/lista')->assertForbidden()->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $this->actingAs($this->manager)->get('/ayudas/exportar')->assertOk()->headers->get('Cache-Control'));
    }

    public function test_export_hides_personal_columns_without_the_permission(): void
    {
        $this->create();
        $this->create(['beneficiario_cedula' => '1000000051', 'municipio_id' => $this->lebrija, 'solicitante_nombre' => 'Zzay Dos']);

        $headers = function (User $user, string $query = ''): array {
            $res = $this->actingAs($user)->get('/ayudas/exportar'.$query)->assertOk()->assertDownload('ayudas.xlsx');
            $path = tempnam(sys_get_temp_dir(), 'ayu').'.xlsx';
            file_put_contents($path, $res->streamedContent());
            $sheet = IOFactory::load($path)->getActiveSheet();
            unlink($path);

            return [$sheet->toArray(), $res];
        };

        [$rows, $res] = $headers($this->manager);
        $text = json_encode($rows, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('1000000001', $text);
        $this->assertStringNotContainsString('3109998877', $text);
        $this->assertStringNotContainsString('EPS Zzay', $text);
        $this->assertStringNotContainsString('3001112233', $text);
        $this->assertStringContainsString('Zzay Solicitante Uno', $text);
        $this->assertNotNull($res->headers->get('X-Columnas-Quitadas'));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'EXPORT ayudas.excel')->count());

        $allowed = $this->eventUser(Campaign::DEFAULT_ID, ['view.ayudas', 'export.datos_personales']);
        [$rows, $res] = $headers($allowed, "?municipio={$this->lebrija}");
        $text = json_encode($rows, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('1000000051', $text);
        $this->assertStringContainsString('Zzay Dos', $text);
        $this->assertStringNotContainsString('1000000001', $text, 'the filter applies to the file');
        $this->assertNull($res->headers->get('X-Columnas-Quitadas'));

        $this->actingAs($this->eventUser(Campaign::DEFAULT_ID, []))->get('/ayudas/exportar')->assertRedirect('/');
    }

    public function test_the_catalogs_are_seeded_by_the_migration_and_editable_in_the_centro(): void
    {
        (require database_path('migrations/2026_11_19_000001_create_centro_configuracion_tables.php'))->up();
        $migration = require database_path('migrations/2026_12_16_000001_create_ayudas_tables.php');
        DB::table('catalogo_opciones')->whereIn('catalogo', ['ayuda_tipos', 'ayuda_entidades'])->delete();
        $migration->down();
        $migration->up();

        $this->assertSame(['salud', 'educacion', 'traslado_policial', 'otro'], DB::table('catalogo_opciones')->where('catalogo', 'ayuda_tipos')->orderBy('orden')->pluck('valor')->all());
        $this->assertSame(['gobernacion', 'hospital', 'gestor', 'policia', 'otra'], DB::table('catalogo_opciones')->where('catalogo', 'ayuda_entidades')->orderBy('orden')->pluck('valor')->all());
        $this->assertSame('Traslado de policía', DB::table('catalogo_opciones')->where('catalogo', 'ayuda_tipos')->where('valor', 'traslado_policial')->value('etiqueta'));
        $this->assertSame('Gobernación de Santander', Catalogo::etiqueta('ayuda_entidades', 'gobernacion'));
        $this->assertSame(4, DB::table('catalogo_opciones')->where('catalogo', 'ayuda_tipos')->count());

        // Rollback leaves the database as it was.
        $migration->down();
        $this->assertFalse(Schema::hasTable('ayudas'));
        $this->assertFalse(Schema::hasTable('ayuda_seguimientos'));
        $this->assertSame(0, DB::table('catalogo_opciones')->whereIn('catalogo', ['ayuda_tipos', 'ayuda_entidades'])->count());
    }

    public function test_unifying_two_fichas_moves_every_ayuda_link_and_the_snapshot_keeps_no_health_text(): void
    {
        foreach (['lider_seguimientos' => ['lider_id'], 'whatsapp_send_recipients' => ['person_id'], 'favorites' => ['favoritable_id', 'user_id'],
            'recent_views' => ['viewable_id'], 'taggables' => ['taggable_id', 'tag_id']] as $table => $columns) {
            if (! Schema::hasTable($table)) {
                Schema::create($table, function (Blueprint $t) use ($columns) {
                    $t->uuid('id')->primary();
                    foreach ($columns as $c) {
                        $t->uuid($c)->nullable();
                    }
                });
            }
        }
        (require database_path('migrations/2026_11_12_000001_create_merge_history_table.php'))->up();

        $keep = $this->lider(Campaign::DEFAULT_ID, 'Zzay Ficha Principal', '1000000081');
        $drop = $this->lider(Campaign::DEFAULT_ID, 'Zzay Ficha Repetida', null);
        $comoSolicitante = $this->create(['solicitante_lider_id' => $drop, 'beneficiario_cedula' => '1000000082']);
        $comoBeneficiario = $this->create(['beneficiario_lider_id' => $drop, 'beneficiario_cedula' => '1000000083']);
        $enAmbos = $this->create(['solicitante_lider_id' => $drop, 'beneficiario_lider_id' => $drop, 'beneficiario_cedula' => '1000000084', 'detalle' => 'DETALLE-SALUD-ZZAY']);
        $deLaOtra = $this->create(['solicitante_lider_id' => $keep, 'beneficiario_cedula' => '1000000085']);

        $this->actingAs($this->manager);
        request()->setUserResolver(fn () => $this->manager);
        $result = app(UnifyRecords::class)->execute($keep, $drop, null);
        // The action decides which ficha survives; whichever it is, every link must end on it.
        $survivor = $result['id'];
        $gone = $survivor === $keep ? $drop : $keep;
        $this->assertSame(0, DB::table('lideres')->where('id', $gone)->count());

        $rows = DB::table('ayudas')->whereIn('id', [$comoSolicitante, $comoBeneficiario, $enAmbos])->get()->keyBy('id');
        $this->assertSame($survivor, $rows[$comoSolicitante]->solicitante_lider_id);
        $this->assertSame($survivor, $rows[$comoBeneficiario]->beneficiario_lider_id);
        $this->assertSame([$survivor, $survivor], [$rows[$enAmbos]->solicitante_lider_id, $rows[$enAmbos]->beneficiario_lider_id]);
        $this->assertSame($survivor, DB::table('ayudas')->where('id', $deLaOtra)->value('solicitante_lider_id'));
        $this->assertSame(0, DB::table('ayudas')->where('solicitante_lider_id', $gone)->orWhere('beneficiario_lider_id', $gone)->count());

        $persona = $this->actingAs($this->viewer)->getJson("/ayudas/persona/{$survivor}")->assertOk()->json('data');
        $this->assertCount(4, $persona);
        $this->assertEqualsCanonicalizing([$comoSolicitante, $comoBeneficiario, $enAmbos, $deLaOtra], array_column($persona, 'id'));

        // "Separar/Deshacer" gets the ids and the links of the ayudas, never their texts (health data).
        $history = DB::table('merge_history')->first();
        $refs = json_decode($history->snapshot, true)['referencias'];
        $this->assertEqualsCanonicalizing([$comoSolicitante, $enAmbos, $deLaOtra], array_column($refs['ayudas.solicitante_lider_id'], 'id'));
        $this->assertEqualsCanonicalizing([$comoBeneficiario, $enAmbos], array_column($refs['ayudas.beneficiario_lider_id'], 'id'));
        $this->assertSame(['id', 'solicitante_lider_id', 'beneficiario_lider_id'], array_keys($refs['ayudas.solicitante_lider_id'][0]));
        $this->assertStringNotContainsString('DETALLE-SALUD', $history->snapshot);
        $this->assertStringNotContainsString('1000000084', $history->snapshot);
    }

    public function test_limited_territory_must_send_a_municipio_on_create_even_if_the_key_is_missing(): void
    {
        $limited = $this->eventUser(Campaign::DEFAULT_ID, ['view.ayudas', 'manage.ayudas'], 'R02_ADMIN_FUNCIONAL', [$this->giron]);
        $without = $this->payload();
        unset($without['municipio_id']);
        $this->actingAs($limited)->postJson('/ayudas', $without)->assertUnprocessable()->assertJsonValidationErrors('municipio_id')->assertJsonPath('errors.municipio_id.0', 'Elige el municipio de la ayuda.');
        $this->actingAs($limited)->postJson('/ayudas', $this->payload(['municipio_id' => null]))->assertUnprocessable()->assertJsonValidationErrors('municipio_id')->assertJsonPath('errors.municipio_id.0', 'Elige el municipio de la ayuda.');
        $this->actingAs($limited)->postJson('/ayudas', $this->payload(['municipio_id' => $this->lebrija]))->assertForbidden();
        $this->assertSame(0, DB::table('ayudas')->count());
        $this->actingAs($limited)->postJson('/ayudas', $this->payload())->assertCreated()->assertJsonPath('data.municipio.id', $this->giron);

        // Leaving the municipio empty on an edit is refused too; an edit that does not touch it is fine.
        $id = DB::table('ayudas')->value('id');
        $this->actingAs($limited)->putJson("/ayudas/{$id}", ['municipio_id' => null])->assertUnprocessable()->assertJsonValidationErrors('municipio_id')->assertJsonPath('errors.municipio_id.0', 'Elige el municipio de la ayuda.');
        $this->actingAs($limited)->putJson("/ayudas/{$id}", ['descripcion' => 'Otra'])->assertOk();

        // Without territory limits the municipio stays optional.
        $this->actingAs($this->manager)->postJson('/ayudas', $this->payload(['municipio_id' => null, 'beneficiario_cedula' => '1000000099']))->assertCreated();
    }

    public function test_an_edit_does_not_revalidate_links_that_did_not_change_and_hides_names_of_fichas_out_of_territory(): void
    {
        $limited = $this->eventUser(Campaign::DEFAULT_ID, ['view.ayudas', 'manage.ayudas'], 'R02_ADMIN_FUNCIONAL', [$this->giron]);
        $fuera = $this->lider(Campaign::DEFAULT_ID, 'Zzay Ficha Lebrija', '1000000061', ['geographic_unit_id' => $this->lebrija]);
        $dentro = $this->lider(Campaign::DEFAULT_ID, 'Zzay Ficha Giron', '1000000062');
        $id = $this->ayuda(Campaign::DEFAULT_ID, ['solicitante_lider_id' => $fuera, 'beneficiario_lider_id' => $dentro, 'solicitante_nombre' => 'Zzay Texto Libre']);

        $res = $this->actingAs($limited)->getJson("/ayudas/{$id}")->assertOk();
        $this->assertNull($res->json('data.solicitante.lider_nombre'));
        $this->assertSame('Zzay Texto Libre', $res->json('data.solicitante.nombre'));
        $this->assertSame('Zzay Ficha Giron', $res->json('data.beneficiario.lider_nombre'));
        $this->assertSame('Zzay Ficha Lebrija', $this->actingAs($this->manager)->getJson("/ayudas/{$id}")->json('data.solicitante.lider_nombre'));

        $this->actingAs($limited)->putJson("/ayudas/{$id}", ['solicitante_lider_id' => $fuera, 'beneficiario_lider_id' => $dentro, 'descripcion' => 'Editada'])->assertOk();
        $otra = $this->lider(Campaign::DEFAULT_ID, 'Zzay Otra Lebrija', '1000000063', ['geographic_unit_id' => $this->lebrija]);
        $this->actingAs($limited)->putJson("/ayudas/{$id}", ['solicitante_lider_id' => $otra])->assertUnprocessable()->assertJsonValidationErrors('solicitante_lider_id');
        $this->assertSame($fuera, DB::table('ayudas')->where('id', $id)->value('solicitante_lider_id'));
    }

    public function test_a_write_to_an_ayuda_out_of_scope_is_404_or_403_before_any_validation(): void
    {
        $ajena = $this->ayuda($this->campY);
        $sub = $this->ayuda($this->campX);
        $this->actingAs($this->manager)->putJson("/ayudas/{$ajena}", ['solicitante_nombre' => ''])->assertNotFound();
        $this->actingAs($this->manager)->putJson("/ayudas/{$sub}", ['solicitante_nombre' => ''])->assertForbidden();
        $this->actingAs($this->manager)->putJson('/ayudas/'.Str::uuid(), ['tipo' => 'inventado'])->assertNotFound();
        $propia = $this->ayuda(Campaign::DEFAULT_ID);
        $this->actingAs($this->manager)->putJson("/ayudas/{$propia}", ['solicitante_nombre' => ''])->assertUnprocessable();
    }

    public function test_the_page_filter_is_sanitized_and_returned_for_the_screen(): void
    {
        $props = fn (string $q) => $this->actingAs($this->manager)->get('/ayudas'.$q)->assertOk()->viewData('page')['props']['filtros'];
        $this->assertSame(3, $props('?page=3')['page']);
        $this->assertSame(1, $props('')['page']);
        $this->assertSame(1, $props('?page=0')['page']);
        $this->assertSame(1, $props('?page=-4')['page']);
        $this->assertSame(1, $props('?page=abc')['page']);
        $this->assertSame(100000, $props('?page=99999999')['page']);
    }

    // The exact keys of every response the screen reads, against tests/Fixtures/ayudas-contrato.json (which the frontend
    // reads too): any contract change breaks this test and the client's.
    public function test_the_response_shapes_match_the_shared_contract_fixture(): void
    {
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/ayudas-contrato.json')), true, 512, JSON_THROW_ON_ERROR);
        $shape = function ($value) use (&$shape) {
            if (! is_array($value)) {
                return null;
            }
            if (array_is_list($value)) {
                return $value === [] ? [] : [$shape($value[0])];
            }
            ksort($value);

            return array_map($shape, $value);
        };

        $ficha = $this->lider(Campaign::DEFAULT_ID, 'Zzay Ficha Forma', '1000000071');
        $id = $this->create(['solicitante_lider_id' => $ficha, 'beneficiario_lider_id' => $ficha]);
        $this->actingAs($this->manager)->putJson("/ayudas/{$id}/estado", ['estado' => 'en_tramite', 'nota' => 'Nota de forma'])->assertOk();

        $props = $this->actingAs($this->manager)->get('/ayudas')->assertOk()->viewData('page')['props'];
        $this->assertSame(['id', 'nombre', 'provincia', 'santander'], array_keys($props['municipios'][0]));
        $this->assertSame(['tipos', 'entidades', 'estados'], array_keys($props['catalogos']));
        foreach ($props['catalogos'] as $list) {
            $this->assertSame(['codigo', 'etiqueta'], array_keys($list[0]));
        }
        $this->assertSame(['gestionar'], array_keys($props['permisos']));
        $this->assertSame($shape($fixture['pagina']), $shape(array_intersect_key($props, $fixture['pagina'])));

        $lista = $this->actingAs($this->manager)->getJson('/ayudas/lista')->assertOk()->json();
        $this->assertSame($shape($fixture['lista']), $shape($lista));
        $this->assertSame(['page', 'per_page', 'total', 'last_page'], array_keys($lista['meta']));
        $this->assertSame(['total', 'por_estado', 'por_municipio'], array_keys($lista['resumen']));
        $this->assertSame(['municipio_id', 'nombre', 'total', 'por_estado'], array_keys($lista['resumen']['por_municipio'][0]));

        $detalle = $this->actingAs($this->manager)->getJson("/ayudas/{$id}")->assertOk()->json();
        $this->assertSame($shape($fixture['detalle']), $shape($detalle));
        $this->assertSame(['id', 'nota', 'estado_anterior', 'estado_nuevo', 'usuario', 'creada_en'], array_keys($detalle['data']['seguimientos'][0]));
        // Every write answers with the same detail resource.
        $this->assertSame($shape($fixture['detalle']['data']), $shape($this->actingAs($this->manager)->putJson("/ayudas/{$id}", ['descripcion' => 'x'])->json('data')));
    }

    public function test_the_page_says_whether_the_territory_is_limited(): void
    {
        $this->assertFalse($this->actingAs($this->manager)->get('/ayudas')->viewData('page')['props']['territorio_limitado']);
        $limited = $this->eventUser(Campaign::DEFAULT_ID, ['view.ayudas'], 'R02_ADMIN_FUNCIONAL', [$this->giron]);
        $this->assertTrue($this->actingAs($limited)->get('/ayudas')->viewData('page')['props']['territorio_limitado']);
    }

    // Written row by row in chunks: every row of a bigger-than-a-chunk set arrives, and a set over the cap is refused first.
    public function test_the_export_streams_every_row_and_refuses_more_than_the_cap_before_spending_the_quota(): void
    {
        $rows = [];
        for ($i = 0; $i < 2500; $i++) {
            $rows[] = ['id' => (string) Str::uuid(), 'campaign_id' => Campaign::DEFAULT_ID, 'tipo' => 'salud', 'solicitante_nombre' => 'Zzay Fila '.$i, 'estado' => 'solicitada',
                'geographic_unit_id' => $this->giron, 'prioritaria' => false, 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('ayudas')->insert($chunk);
        }
        $res = $this->actingAs($this->manager)->get('/ayudas/exportar')->assertOk()->assertDownload('ayudas.xlsx');
        $path = tempnam(sys_get_temp_dir(), 'ayu').'.xlsx';
        file_put_contents($path, $res->streamedContent());
        $sheet = IOFactory::load($path)->getActiveSheet()->toArray();
        unlink($path);
        $names = array_filter(array_column($sheet, 4), fn ($n) => str_starts_with((string) $n, 'Zzay Fila '));
        $this->assertCount(2500, array_unique($names));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'EXPORT ayudas.excel')->count());
        $this->assertSame(2500, json_decode(DB::table('audit_logs')->where('action', 'EXPORT ayudas.excel')->value('metadata'), true)['filas']);

        // One more than the cap: 422 with the number, no audit row, no quota spent.
        $more = [];
        for ($i = 0; $i < AyudaController::EXPORT_MAX_FILAS - 2500 + 1; $i++) {
            $more[] = ['id' => (string) Str::uuid(), 'campaign_id' => Campaign::DEFAULT_ID, 'tipo' => 'otro', 'solicitante_nombre' => 'Zzay Extra', 'estado' => 'realizada',
                'geographic_unit_id' => $this->lebrija, 'prioritaria' => false, 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($more, 500) as $chunk) {
            DB::table('ayudas')->insert($chunk);
        }
        $refused = $this->actingAs($this->manager)->getJson('/ayudas/exportar')->assertStatus(422);
        $this->assertSame('Hay 20.001 ayudas; filtra para exportar menos de 20.000.', $refused->json('message'));
        $this->assertFalse($refused->json('success'));
        $this->actingAs($this->manager)->get('/ayudas/exportar')->assertStatus(422);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'EXPORT ayudas.excel')->count());
        // Filtering below the cap works again.
        $this->actingAs($this->manager)->get("/ayudas/exportar?municipio={$this->giron}")->assertOk();
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'EXPORT ayudas.excel')->count());
    }

    public function test_the_service_worker_does_not_precache_ayudas(): void
    {
        $sw = file_get_contents(public_path('sw.js'));
        $this->assertStringNotContainsString('/ayudas', $sw);
    }
}
