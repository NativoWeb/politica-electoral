<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CatalogoOpcion;
use App\Models\User;
use App\Services\Configuracion\Catalogo;
use App\Services\Configuracion\ConfiguracionException;
use App\Services\Configuracion\ConfiguracionService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\BuildsEventosScenario;
use Tests\TestCase;

// «Otra» of the ayuda form creates the tipo / entidad on the spot, never twice (docs/ayudas.md). SQLite; the race between
// two connections is in AyudasPostgresTest. Datos inventados.
class AyudaCatalogosTest extends TestCase
{
    use BuildsEventosScenario;

    private User $manager;

    private User $viewer;

    private const MIGRACION = 'migrations/2026_12_18_000001_add_nombre_normalizado_to_catalogo_opciones.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpEventos();
        $this->addMapaVotantesTables();
        (require database_path('migrations/2026_11_19_000001_create_centro_configuracion_tables.php'))->up();
        (require database_path('migrations/2026_12_16_000001_create_ayudas_tables.php'))->up();
        (require database_path(self::MIGRACION))->up();
        $this->manager = $this->eventUser(Campaign::DEFAULT_ID, ['view.ayudas', 'manage.ayudas']);
        $this->viewer = $this->eventUser(Campaign::DEFAULT_ID, ['view.ayudas']);
        RateLimiter::clear('ayudas-catalogo|'.$this->manager->id);
    }

    private function crear(string $catalogo, mixed $nombre, ?User $user = null)
    {
        return $this->actingAs($user ?? $this->manager)->postJson("/ayudas/catalogos/{$catalogo}", ['nombre' => $nombre]);
    }

    private function filas(string $lista): int
    {
        return DB::table('catalogo_opciones')->where('catalogo', $lista)->count();
    }

    private function orden(string $lista): array
    {
        return DB::table('catalogo_opciones')->where('catalogo', $lista)->orderBy('orden')->orderBy('etiqueta')->pluck('valor')->all();
    }

    public function test_a_new_name_is_created_active_before_otra_and_reaches_the_form_the_filters_and_the_export(): void
    {
        $res = $this->crear('entidades', '  Defensoría   del Pueblo ')->assertCreated();
        $item = $res->json('item');
        $this->assertSame(['id', 'codigo', 'etiqueta'], array_keys($item));
        $this->assertSame('Defensoría del Pueblo', $item['etiqueta'], 'accents and capitals as typed, spaces collapsed');
        $this->assertSame('otro_defensoria_del_pueblo', $item['codigo']);
        $this->assertDatabaseHas('catalogo_opciones', ['id' => $item['id'], 'catalogo' => 'ayuda_entidades', 'activo' => 1, 'nombre_normalizado' => 'defensoria del pueblo']);
        // «Otra» is still the last option.
        $this->assertSame(['gobernacion', 'hospital', 'gestor', 'policia', $item['codigo'], 'otra'], $this->orden('ayuda_entidades'));
        $this->crear('entidades', 'Personería Municipal')->assertCreated();
        $this->assertSame('otra', last($this->orden('ayuda_entidades')));
        $this->assertSame(7, $this->filas('ayuda_entidades'));

        $tipo = $this->crear('tipos', 'Vivienda: mejoras')->assertCreated()->json('item');
        $this->assertSame(['salud', 'educacion', 'traslado_policial', $tipo['codigo'], 'otro'], $this->orden('ayuda_tipos'));

        // The form and the filters read the same catalogs: the new option is there, nothing else changed.
        $props = $this->actingAs($this->manager)->get('/ayudas')->assertOk()->viewData('page')['props'];
        $this->assertContains(['codigo' => $item['codigo'], 'etiqueta' => 'Defensoría del Pueblo'], $props['catalogos']['entidades']);
        $this->assertContains(['codigo' => $tipo['codigo'], 'etiqueta' => 'Vivienda: mejoras'], $props['catalogos']['tipos']);
        $this->assertSame('Otra', last($props['catalogos']['entidades'])['etiqueta']);

        // An ayuda is created and edited with the new tipo and entidad, and shows in list, detail, filters and Excel.
        $payload = ['tipo' => $tipo['codigo'], 'entidad' => $item['codigo'], 'solicitante_nombre' => 'Zzay Solicitante', 'municipio_id' => $this->giron, 'beneficiario_cedula' => '1000000301'];
        $id = $this->actingAs($this->manager)->postJson('/ayudas', $payload)->assertCreated()->json('data.id');
        $this->actingAs($this->manager)->postJson('/ayudas', array_merge($payload, ['tipo' => 'salud', 'entidad' => 'hospital', 'beneficiario_cedula' => '1000000302']))->assertCreated();
        $this->assertSame(['codigo' => $tipo['codigo'], 'etiqueta' => 'Vivienda: mejoras'], $this->actingAs($this->manager)->getJson("/ayudas/{$id}")->json('data.tipo'));
        $this->assertSame('Defensoría del Pueblo', $this->actingAs($this->manager)->getJson("/ayudas/{$id}")->json('data.entidad.etiqueta'));
        $this->actingAs($this->manager)->putJson("/ayudas/{$id}", ['descripcion' => 'editada', 'tipo' => $tipo['codigo'], 'entidad' => $item['codigo']])->assertOk();

        $porEntidad = $this->actingAs($this->manager)->getJson('/ayudas/lista?entidad='.$item['codigo'])->assertOk()->json();
        $this->assertSame([$id], array_column($porEntidad['data'], 'id'));
        $porTipo = $this->actingAs($this->manager)->getJson('/ayudas/lista?tipo='.$tipo['codigo'])->json();
        $this->assertSame([$id], array_column($porTipo['data'], 'id'));
        $this->assertSame(2, $this->actingAs($this->manager)->getJson('/ayudas/lista')->json('meta.total'));

        $res = $this->actingAs($this->manager)->get('/ayudas/exportar?entidad='.$item['codigo'])->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'ayu').'.xlsx';
        file_put_contents($path, $res->streamedContent());
        $rows = IOFactory::load($path)->getActiveSheet()->toArray();
        unlink($path);
        $text = json_encode($rows, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Vivienda: mejoras', $text);
        $this->assertStringContainsString('Defensoría del Pueblo', $text);
        $this->assertStringNotContainsString('Hospital o clínica', $text, 'the filter applies to the file');
    }

    public function test_the_code_never_collides_with_an_existing_one(): void
    {
        // A code «otro_hospital_norte» is already taken by a name that normalizes differently.
        DB::table('catalogo_opciones')->insert(['id' => (string) Str::uuid(), 'catalogo' => 'ayuda_entidades', 'valor' => 'otro_hospital_norte',
            'etiqueta' => 'Zzay otra cosa', 'orden' => 9, 'activo' => true, 'nombre_normalizado' => 'zzay otra cosa', 'created_at' => now(), 'updated_at' => now()]);
        $item = $this->crear('entidades', 'Hospital Norte')->assertCreated()->json('item');
        $this->assertSame('otro_hospital_norte_2', $item['codigo']);
        $this->assertSame(1, DB::table('catalogo_opciones')->where('catalogo', 'ayuda_entidades')->where('etiqueta', 'Hospital Norte')->count());
    }

    public static function equivalentes(): array
    {
        return [
            'seeded without accent' => ['entidades', 'Policia nacional', 'policia'],
            'seeded spaces and dot' => ['entidades', ' POLICÍA   NACIONAL. ', 'policia'],
            'seeded exact' => ['entidades', 'Policía Nacional', 'policia'],
            'seeded lower' => ['entidades', 'gobernacion de santander', 'gobernacion'],
            'seeded punctuation' => ['entidades', 'Gobernación, de Santander!', 'gobernacion'],
            'tipo with colon' => ['tipos', 'salud traslado o atencion', 'salud'],
            'tipo NFD' => ['tipos', "Educacio\u{0301}n: ubicacio\u{0301}n docente", 'educacion'],
            'otra' => ['entidades', 'otra', 'otra'],
            'otro in entidades' => ['entidades', 'OTRO', 'otra'],
            'otras' => ['tipos', 'Otras.', 'otro'],
            'otros' => ['tipos', ' otros ', 'otro'],
        ];
    }

    #[DataProvider('equivalentes')]
    public function test_an_equivalent_name_is_a_409_with_the_existing_option_and_creates_nothing(string $catalogo, string $nombre, string $codigo): void
    {
        $lista = $catalogo === 'tipos' ? 'ayuda_tipos' : 'ayuda_entidades';
        $antes = $this->filas($lista);
        $res = $this->crear($catalogo, $nombre)->assertStatus(409);

        $this->assertFalse($res->json('success'));
        $this->assertSame($codigo, $res->json('existente.codigo'));
        $this->assertSame(['id', 'codigo', 'etiqueta'], array_keys($res->json('existente')));
        $this->assertSame(Catalogo::etiqueta($lista, $codigo), $res->json('existente.etiqueta'));
        $this->assertFalse($res->json('inactivo'));
        $this->assertNotEmpty($res->json('message'));
        $this->assertSame($antes, $this->filas($lista), 'nothing created');
    }

    public function test_a_name_created_here_cannot_be_created_again_with_other_accents_capitals_or_punctuation(): void
    {
        $item = $this->crear('tipos', 'Educación superior')->assertCreated()->json('item');
        foreach (['educacion superior', 'EDUCACIÓN   SUPERIOR.', "Educacio\u{0301}n Superior", 'Educación-superior'] as $variant) {
            $this->crear('tipos', $variant)->assertStatus(409)->assertJsonPath('existente.id', $item['id']);
        }
        $this->assertSame(5, $this->filas('ayuda_tipos'));
        // The same words in the other list are another option.
        $this->crear('entidades', 'Educación superior')->assertCreated();
    }

    public function test_an_inactive_equivalent_is_a_409_flagged_inactive_and_is_not_reactivated(): void
    {
        DB::table('catalogo_opciones')->where('catalogo', 'ayuda_entidades')->where('valor', 'gestor')->update(['activo' => false]);
        Catalogo::olvidar();

        $res = $this->crear('entidades', 'medico o gestor')->assertStatus(409);
        $this->assertTrue($res->json('inactivo'));
        $this->assertSame('gestor', $res->json('existente.codigo'));
        $this->assertDatabaseHas('catalogo_opciones', ['catalogo' => 'ayuda_entidades', 'valor' => 'gestor', 'activo' => 0]);
        $this->assertSame(5, $this->filas('ayuda_entidades'));
        // It still cannot be used for a new ayuda.
        $this->actingAs($this->manager)->postJson('/ayudas', ['tipo' => 'salud', 'entidad' => 'gestor', 'solicitante_nombre' => 'Zzay'])->assertStatus(422)->assertJsonValidationErrors('entidad');
    }

    public function test_otra_is_reserved_even_if_the_list_lost_it_and_the_screen_words_are_not_options(): void
    {
        DB::table('catalogo_opciones')->where('catalogo', 'ayuda_tipos')->where('valor', 'otro')->delete();
        Catalogo::olvidar();
        $this->crear('tipos', 'Otro')->assertStatus(422)->assertJsonValidationErrors('nombre');
        foreach (['Aún no se sabe', 'aun no se sabe.', 'Ninguna'] as $vacio) {
            $this->crear('tipos', $vacio)->assertStatus(422)->assertJsonValidationErrors('nombre');
        }
        $this->assertSame(3, $this->filas('ayuda_tipos'));
    }

    public function test_permissions_session_and_unknown_catalog(): void
    {
        $antes = $this->filas('ayuda_tipos');
        $this->crear('tipos', 'Zzay Tipo Nuevo', $this->viewer)->assertForbidden();
        $this->crear('tipos', 'Zzay Tipo Nuevo', $this->eventUser(Campaign::DEFAULT_ID, []))->assertForbidden();
        // manage.ayudas on a role that cannot write data is refused too (same as the form itself).
        $this->crear('tipos', 'Zzay Tipo Nuevo', $this->eventUser(Campaign::DEFAULT_ID, ['view.ayudas', 'manage.ayudas'], 'R10_CONSULTA_EJECUTIVA'))->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->postJson('/ayudas/catalogos/tipos', ['nombre' => 'Zzay Tipo Nuevo'])->assertUnauthorized();
        $this->assertSame($antes, $this->filas('ayuda_tipos'));

        $this->crear('otra-cosa', 'Zzay Tipo Nuevo')->assertNotFound();
        $this->crear('ayuda_tipos', 'Zzay Tipo Nuevo')->assertNotFound();
        $this->assertSame($antes, $this->filas('ayuda_tipos'));
    }

    public static function invalidos(): array
    {
        return [
            'missing' => [null],
            'empty' => [''],
            'spaces' => ['     '],
            'two chars' => ['ab'],
            'two after trim' => ['  ab  '],
            'only symbols' => ['!!!???'],
            'only emojis' => ['😀😀😀'],
            'only digits' => ['12345'],
            'script' => ['<script>alert(1)</script>'],
            'angle' => ['Hospital > norte'],
            '81 chars' => [str_repeat('a', 81)],
            'array' => [['Hospital']],
            'number' => [12345],
            'bool' => [true],
            'object' => [['nombre' => 'x']],
        ];
    }

    #[DataProvider('invalidos')]
    public function test_an_invalid_name_is_a_422_and_creates_nothing(mixed $nombre): void
    {
        $antes = $this->filas('ayuda_tipos');
        $res = $this->crear('tipos', $nombre)->assertStatus(422);
        $this->assertArrayHasKey('nombre', $res->json('errors'));
        $this->assertSame($antes, $this->filas('ayuda_tipos'));
    }

    public function test_length_limits_are_counted_after_trimming(): void
    {
        $this->crear('tipos', '  '.str_repeat('á', 80).'  ')->assertCreated();
        $this->crear('tipos', 'abc')->assertCreated();
        $this->assertSame(6, $this->filas('ayuda_tipos'));
        $this->crear('entidades', str_repeat('ñ', 81))->assertStatus(422);
    }

    public function test_the_database_refuses_two_names_that_normalize_the_same(): void
    {
        $row = fn (string $valor, string $etiqueta) => ['id' => (string) Str::uuid(), 'catalogo' => 'ayuda_tipos', 'valor' => $valor, 'etiqueta' => $etiqueta,
            'orden' => 9, 'activo' => true, 'nombre_normalizado' => 'zzay nombre', 'created_at' => now(), 'updated_at' => now()];
        DB::table('catalogo_opciones')->insert($row('zzay_uno', 'Zzay Nombre'));
        $this->expectException(QueryException::class);
        DB::table('catalogo_opciones')->insert($row('zzay_dos', 'zzay  nómbre'));
    }

    public function test_the_model_keeps_the_normalized_name_and_the_centro_refuses_an_equivalent_one(): void
    {
        $admin = $this->eventUser(Campaign::DEFAULT_ID, ['*']);
        $opcion = CatalogoOpcion::where('catalogo', 'ayuda_entidades')->where('valor', 'hospital')->first();
        $opcion->update(['etiqueta' => 'Clínica u Hospital']);
        $this->assertSame('clinica u hospital', $opcion->fresh()->nombre_normalizado);

        $service = app(ConfiguracionService::class);
        try {
            $service->crearOpcion('ayuda_entidades', ['etiqueta' => 'POLICIA nacional'], $admin);
            $this->fail('it must be refused');
        } catch (ConfiguracionException $e) {
            $this->assertStringContainsString('Policía Nacional', $e->getMessage());
        }
        try {
            $service->editarOpcion(CatalogoOpcion::where('valor', 'gestor')->first(), ['etiqueta' => 'gobernación de santander.'], $admin);
            $this->fail('it must be refused');
        } catch (ConfiguracionException) {
        }
        $this->assertSame('Médico o gestor', CatalogoOpcion::where('valor', 'gestor')->value('etiqueta'));
        $service->crearOpcion('ayuda_entidades', ['etiqueta' => 'Zzay Nueva'], $admin);
        $this->assertSame('zzay nueva', CatalogoOpcion::where('valor', 'zzay_nueva')->value('nombre_normalizado'));
        // Lists that allow equivalents keep a null normalized name.
        $this->assertNull(CatalogoOpcion::where('catalogo', 'genero')->first()?->nombre_normalizado);
    }

    public function test_the_creation_and_the_blocked_duplicate_are_audited_without_free_text(): void
    {
        $item = $this->crear('entidades', 'Zzay Defensoría')->assertCreated()->json('item');
        $this->crear('entidades', 'ZZAY   DEFENSORIA')->assertStatus(409);
        $this->crear('entidades', '<b>Zzay SECRETO</b>')->assertStatus(422);

        $creada = DB::table('audit_logs')->where('action', 'AYUDA_CATALOGO_CREADO')->first();
        $this->assertSame($this->manager->id, $creada->user_id);
        $this->assertSame($item['id'], $creada->entity_id);
        $this->assertSame(['catalogo' => 'ayuda_entidades', 'codigo' => 'otro_zzay_defensoria', 'etiqueta' => 'Zzay Defensoría'], json_decode($creada->metadata, true));

        $dup = DB::table('audit_logs')->where('action', 'AYUDA_CATALOGO_DUPLICADO')->first();
        $this->assertSame($item['id'], $dup->entity_id);
        $this->assertSame(['catalogo' => 'ayuda_entidades', 'existente' => 'otro_zzay_defensoria', 'inactivo' => false], json_decode($dup->metadata, true));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'AYUDA_CATALOGO_DUPLICADO')->count());

        // What was typed in the duplicate and the invalid attempts is nowhere in the trail; the generic row has only field names.
        $dump = json_encode(DB::table('audit_logs')->get(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('DEFENSORIA', $dump);
        $this->assertStringNotContainsString('SECRETO', $dump);
        $generic = DB::table('audit_logs')->where('action', 'like', 'POST ayudas.catalogos.store%')->first();
        $this->assertSame(['campos' => ['nombre']], json_decode($generic->metadata, true));
        // The Centro de configuración sees who added it.
        $this->assertDatabaseHas('config_cambios', ['catalogo' => 'ayuda_entidades', 'referencia' => 'otro_zzay_defensoria', 'accion' => 'crear', 'user_id' => $this->manager->id]);
    }

    public function test_it_is_limited_to_20_creations_a_minute_per_user(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->crear('tipos', 'Zzay Tipo '.chr(97 + $i).' prueba')->assertCreated();
        }
        $this->crear('tipos', 'Zzay Tipo vigésimo primero')->assertStatus(429);
        $this->assertSame(24, $this->filas('ayuda_tipos'));
        // Another user has their own quota.
        $this->crear('tipos', 'Zzay Otro Usuario Tipo', $this->eventUser(Campaign::DEFAULT_ID, ['view.ayudas', 'manage.ayudas']))->assertCreated();
    }

    public function test_ayuda_request_still_refuses_unknown_and_inactive_codes_and_accepts_the_created_ones(): void
    {
        $nuevo = $this->crear('tipos', 'Zzay Tipo Nuevo')->assertCreated()->json('item');
        $base = ['solicitante_nombre' => 'Zzay', 'municipio_id' => $this->giron];
        $this->actingAs($this->manager)->postJson('/ayudas', $base + ['tipo' => $nuevo['codigo']])->assertCreated();
        $this->actingAs($this->manager)->postJson('/ayudas', $base + ['tipo' => 'otro_no_existe'])->assertStatus(422)->assertJsonValidationErrors('tipo');
        $this->actingAs($this->manager)->postJson('/ayudas', $base + ['tipo' => 'salud', 'entidad' => 'otro_no_existe'])->assertStatus(422)->assertJsonValidationErrors('entidad');
        DB::table('catalogo_opciones')->where('id', $nuevo['id'])->update(['activo' => false]);
        Catalogo::olvidar();
        $this->actingAs($this->manager)->postJson('/ayudas', $base + ['tipo' => $nuevo['codigo']])->assertStatus(422)->assertJsonValidationErrors('tipo');
    }

    public function test_the_responses_match_the_shared_contract_fixture(): void
    {
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/ayudas-contrato.json')), true, 512, JSON_THROW_ON_ERROR)['catalogo_crear'];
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

        $creado = $this->crear('entidades', 'Zzay Forma')->assertCreated();
        $this->assertSame($shape($fixture['creado']['cuerpo']), $shape($creado->json()));
        $this->assertSame($fixture['creado']['estado'], 201);
        $repetido = $this->crear('entidades', 'zzay forma')->assertStatus(409);
        $this->assertSame($shape($fixture['repetido']['cuerpo']), $shape($repetido->json()));
        $this->assertSame($fixture['repetido']['estado'], 409);
        $invalido = $this->crear('entidades', '!!')->assertStatus(422);
        $this->assertSame($shape($fixture['invalido']['cuerpo']), $shape($invalido->json()));
        $this->assertSame($fixture['invalido']['estado'], 422);
    }

    public function test_every_response_is_no_store(): void
    {
        $this->assertStringContainsString('no-store', (string) $this->crear('tipos', 'Zzay Cache')->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $this->crear('tipos', '')->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $this->crear('tipos', 'zzay cache')->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $this->crear('tipos', 'x', $this->viewer)->headers->get('Cache-Control'));
    }

    public function test_the_migration_fills_existing_rows_is_idempotent_and_rolls_back_clean(): void
    {
        $migration = require database_path(self::MIGRACION);
        $this->assertSame('policia nacional', DB::table('catalogo_opciones')->where('valor', 'policia')->value('nombre_normalizado'));
        $this->assertSame('otra', DB::table('catalogo_opciones')->where('catalogo', 'ayuda_tipos')->where('valor', 'otro')->value('nombre_normalizado'));

        // Down: no column, no index; up again from a table that already has rows (as in production).
        $migration->down();
        $this->assertFalse(Schema::hasColumn('catalogo_opciones', 'nombre_normalizado'));
        $this->assertFalse(Schema::hasIndex('catalogo_opciones', 'catalogo_opciones_catalogo_nombre_normalizado_unique'));
        $migration->down();
        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasIndex('catalogo_opciones', 'catalogo_opciones_catalogo_nombre_normalizado_unique'));
        $this->assertSame(0, DB::table('catalogo_opciones')->whereIn('catalogo', ['ayuda_tipos', 'ayuda_entidades'])->whereNull('nombre_normalizado')->count());
        $this->assertSame(0, DB::table('catalogo_opciones')->whereNotIn('catalogo', ['ayuda_tipos', 'ayuda_entidades'])->whereNotNull('nombre_normalizado')->count());
        $this->assertSame(9, DB::table('catalogo_opciones')->whereNotNull('nombre_normalizado')->count());

        // A partially applied schema (column there, index not, a stale value) is repaired.
        Schema::table('catalogo_opciones', fn ($t) => $t->dropUnique('catalogo_opciones_catalogo_nombre_normalizado_unique'));
        DB::table('catalogo_opciones')->where('valor', 'gestor')->update(['nombre_normalizado' => 'viejo']);
        $migration->up();
        $this->assertSame('medico o gestor', DB::table('catalogo_opciones')->where('valor', 'gestor')->value('nombre_normalizado'));
        $this->assertTrue(Schema::hasIndex('catalogo_opciones', 'catalogo_opciones_catalogo_nombre_normalizado_unique'));
    }

    public function test_the_migration_aborts_before_changing_anything_when_two_rows_collide(): void
    {
        $migration = require database_path(self::MIGRACION);
        $migration->down();
        foreach ([['zzay_a', 'Hospital Norte'], ['zzay_b', 'hospital  NORTE.']] as $i => [$valor, $etiqueta]) {
            DB::table('catalogo_opciones')->insert(['id' => (string) Str::uuid(), 'catalogo' => 'ayuda_entidades', 'valor' => $valor,
                'etiqueta' => $etiqueta, 'orden' => 20 + $i, 'activo' => true, 'created_at' => now(), 'updated_at' => now()]);
        }

        try {
            $migration->up();
            $this->fail('it must abort');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('zzay_a', $e->getMessage());
            $this->assertStringContainsString('zzay_b', $e->getMessage());
            $this->assertStringContainsString('ayuda_entidades', $e->getMessage());
        }
        $this->assertFalse(Schema::hasColumn('catalogo_opciones', 'nombre_normalizado'), 'nothing was changed');
        $this->assertSame(7, DB::table('catalogo_opciones')->where('catalogo', 'ayuda_entidades')->count(), 'nothing deleted or merged');
    }
}
