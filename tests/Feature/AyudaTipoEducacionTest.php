<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CatalogoOpcion;
use App\Models\User;
use App\Services\Configuracion\Catalogo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;
use Tests\Concerns\BuildsEventosScenario;
use Tests\TestCase;

// Tipo «Educación: cupo en entidad educativa o beca» (migración 2026_12_26_000001): se siembra al final de la lista, antes
// de «Otra», sin duplicar ni tocar ayudas, y funciona en lista, filtro, detalle, Excel y PDF. SQLite. Datos inventados.
class AyudaTipoEducacionTest extends TestCase
{
    use BuildsEventosScenario;

    private const VALOR = 'educacion_cupo_beca';

    private const ETIQUETA = 'Educación: cupo en entidad educativa o beca';

    private const BASE = ['salud', 'educacion', 'traslado_policial', 'otro'];

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpEventos();
        $this->addMapaVotantesTables();
        (require database_path('migrations/2026_11_19_000001_create_centro_configuracion_tables.php'))->up();
        (require database_path('migrations/2026_12_16_000001_create_ayudas_tables.php'))->up();
        (require database_path('migrations/2026_12_18_000001_add_nombre_normalizado_to_catalogo_opciones.php'))->up();
        $this->manager = $this->eventUser(Campaign::DEFAULT_ID, ['view.ayudas', 'manage.ayudas']);
        RateLimiter::clear('ayudas-catalogo|'.$this->manager->id);
    }

    private function migracion(): object
    {
        return require database_path('migrations/2026_12_26_000001_add_ayuda_tipo_educacion_cupo_beca.php');
    }

    private function tipos(): array
    {
        return DB::table('catalogo_opciones')->where('catalogo', 'ayuda_tipos')->orderBy('orden')->get(['valor', 'etiqueta', 'orden', 'activo'])->map(fn ($f) => (array) $f)->all();
    }

    private function valores(): array
    {
        return array_column($this->tipos(), 'valor');
    }

    private function payload(array $o = []): array
    {
        return array_merge([
            'tipo' => self::VALOR, 'fecha_solicitud' => '2026-12-20', 'solicitante_nombre' => 'Zzay Solicitante Edu',
            'municipio_id' => $this->giron, 'descripcion' => 'Cupo en colegio', 'beneficiario_nombre' => 'Zzay Estudiante Uno',
            'entidad' => 'gobernacion',
        ], $o);
    }

    private function crearTipo(string $valor, string $etiqueta, int $orden, bool $activo): void
    {
        CatalogoOpcion::create(['catalogo' => 'ayuda_tipos', 'valor' => $valor, 'etiqueta' => $etiqueta, 'orden' => $orden, 'activo' => $activo]);
        DB::table('catalogo_opciones')->where('catalogo', 'ayuda_tipos')->where('valor', 'otro')->update(['orden' => $orden + 1]);
        Catalogo::olvidar();
    }

    public function test_it_seeds_the_tipo_active_before_otra_and_otra_stays_last(): void
    {
        $antes = $this->tipos();
        $this->assertSame(self::BASE, array_column($antes, 'valor'));

        $this->migracion()->up();

        $filas = $this->tipos();
        $this->assertSame(['salud', 'educacion', 'traslado_policial', self::VALOR, 'otro'], array_column($filas, 'valor'));
        $this->assertSame([1, 2, 3, 4, 5], array_column($filas, 'orden'), 'sin números repetidos');
        $this->assertSame(self::ETIQUETA, $filas[3]['etiqueta']);
        $this->assertEquals(1, $filas[3]['activo']);
        $this->assertSame('educacion cupo en entidad educativa o beca', DB::table('catalogo_opciones')->where('valor', self::VALOR)->value('nombre_normalizado'));
        $this->assertSame(array_slice($antes, 0, 3), array_slice($filas, 0, 3), 'los demás tipos no cambian');
        $this->assertSame(self::ETIQUETA, Catalogo::etiqueta('ayuda_tipos', self::VALOR));
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $this->migracion()->up();
        $todo = fn () => DB::table('catalogo_opciones')->orderBy('catalogo')->orderBy('orden')->get()->map(fn ($f) => (array) $f)->all();
        $copia = $todo();

        $this->migracion()->up();

        $this->assertSame($copia, $todo());
        $this->assertSame(1, DB::table('catalogo_opciones')->where('valor', self::VALOR)->count());
    }

    public function test_an_equivalent_tipo_even_inactive_or_with_other_accents_is_not_duplicated_nor_reactivated(): void
    {
        foreach ([
            'mismo nombre con otra tilde y mayúsculas' => ['zzay_otro_codigo', 'EDUCACION:  Cupo en entidad educativa o BECA.'],
            'mismo código con otro nombre' => [self::VALOR, 'Zzay nombre distinto'],
        ] as $caso => [$valor, $etiqueta]) {
            DB::table('catalogo_opciones')->where('catalogo', 'ayuda_tipos')->whereNotIn('valor', self::BASE)->delete();
            $this->crearTipo($valor, $etiqueta, 4, false);
            $antes = $this->tipos();

            $this->migracion()->up();

            $this->assertSame($antes, $this->tipos(), $caso);
            $this->assertEquals(0, DB::table('catalogo_opciones')->where('valor', $valor)->value('activo'), "$caso: sigue inactivo");
        }
    }

    public function test_it_does_nothing_with_an_empty_list_or_without_the_table(): void
    {
        DB::table('catalogo_opciones')->where('catalogo', 'ayuda_tipos')->delete();
        $this->migracion()->up();
        $this->assertSame(0, DB::table('catalogo_opciones')->where('catalogo', 'ayuda_tipos')->count());

        Schema::drop('catalogo_opciones');
        $this->migracion()->up();
        $this->migracion()->down();
        $this->assertFalse(Schema::hasTable('catalogo_opciones'));
    }

    public function test_it_does_not_touch_ayudas_nor_other_lists_nor_the_history(): void
    {
        $this->actingAs($this->manager)->postJson('/ayudas', $this->payload(['tipo' => 'salud']))->assertCreated();
        $ayudas = DB::table('ayudas')->get()->all();
        $otras = fn () => DB::table('catalogo_opciones')->where('catalogo', '!=', 'ayuda_tipos')->orderBy('id')->get()->all();
        $antes = $otras();

        $this->migracion()->up();

        $this->assertEquals($ayudas, DB::table('ayudas')->get()->all());
        $this->assertEquals($antes, $otras());
        $this->assertSame(0, DB::table('config_cambios')->count(), 'como las migraciones que siembran listas, no escribe historial');
    }

    public function test_down_removes_only_its_row_when_nobody_uses_it_and_otra_stays_last(): void
    {
        $this->migracion()->up();
        $this->migracion()->down();

        $this->assertSame(self::BASE, $this->valores());
        $this->assertSame([1, 2, 3, 4], array_column($this->tipos(), 'orden'));
        $this->assertSame(5, DB::table('catalogo_opciones')->where('catalogo', 'ayuda_entidades')->count());

        $this->migracion()->up();
        $this->assertSame(['salud', 'educacion', 'traslado_policial', self::VALOR, 'otro'], $this->valores());
    }

    public function test_down_refuses_when_an_ayuda_uses_the_tipo_even_a_deleted_one(): void
    {
        $this->migracion()->up();
        $id = $this->actingAs($this->manager)->postJson('/ayudas', $this->payload())->assertCreated()->json('data.id');

        foreach ([false, true] as $borrada) {
            if ($borrada) {
                DB::table('ayudas')->where('id', $id)->update(['deleted_at' => now()]);
            }
            try {
                $this->migracion()->down();
                $this->fail('down debía negarse');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('hay ayudas que lo usan', $e->getMessage());
            }
            $this->assertSame(['salud', 'educacion', 'traslado_policial', self::VALOR, 'otro'], $this->valores());
        }
    }

    public function test_down_leaves_a_renamed_row_alone(): void
    {
        $this->migracion()->up();
        DB::table('catalogo_opciones')->where('valor', self::VALOR)->update(['etiqueta' => 'Zzay renombrado']);

        $this->migracion()->down();

        $this->assertContains(self::VALOR, $this->valores());
    }

    public function test_an_ayuda_with_the_new_tipo_is_created_listed_filtered_detailed_and_exported(): void
    {
        $this->migracion()->up();
        $this->actingAs($this->manager)->postJson('/ayudas', $this->payload(['tipo' => 'salud', 'solicitante_nombre' => 'Zzay Otra Salud']))->assertCreated();
        $res = $this->actingAs($this->manager)->postJson('/ayudas', $this->payload())->assertCreated();
        $id = $res->json('data.id');
        $this->assertSame(['codigo' => self::VALOR, 'etiqueta' => self::ETIQUETA], $res->json('data.tipo'));
        $this->assertSame(self::VALOR, DB::table('ayudas')->where('id', $id)->value('tipo'));

        $this->actingAs($this->manager)->postJson('/ayudas', $this->payload(['tipo' => 'zzay_inventado']))->assertStatus(422)->assertJsonValidationErrors('tipo');

        $props = $this->actingAs($this->manager)->get('/ayudas')->assertOk()->viewData('page')['props'];
        $this->assertContains(self::VALOR, array_column($props['catalogos']['tipos'], 'codigo'));
        $this->assertSame('otro', last($props['catalogos']['tipos'])['codigo']);
        $lista = $this->actingAs($this->manager)->getJson('/ayudas/lista?tipo='.self::VALOR)->assertOk()->json('data');
        $this->assertSame([$id], array_column($lista, 'id'));
        $this->assertSame(self::ETIQUETA, $lista[0]['tipo']['etiqueta']);
        $this->assertCount(2, $this->actingAs($this->manager)->getJson('/ayudas/lista')->json('data'));

        $this->actingAs($this->manager)->getJson("/ayudas/{$id}")->assertOk()->assertJsonPath('data.tipo.etiqueta', self::ETIQUETA);

        $excel = function (string $query) {
            $res = $this->actingAs($this->manager)->get('/ayudas/exportar'.$query)->assertOk();
            $path = tempnam(sys_get_temp_dir(), 'ayu').'.xlsx';
            file_put_contents($path, $res->streamedContent());
            $rows = IOFactory::load($path)->getActiveSheet()->toArray();
            unlink($path);

            return json_encode($rows, JSON_UNESCAPED_UNICODE);
        };
        $this->assertStringContainsString(self::ETIQUETA, $excel('?tipo='.self::VALOR));
        $this->assertStringNotContainsString('Zzay Otra Salud', $excel('?tipo='.self::VALOR));
        $this->assertStringContainsString('Zzay Otra Salud', $excel(''));

        $captured = null;
        View::composer('ayudas.pdf', function ($view) use (&$captured) {
            $captured = $view->getData();
        });
        $pdf = $this->actingAs($this->manager)->get('/ayudas/exportar?formato=pdf&tipo='.self::VALOR)->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $html = view('ayudas.pdf', $captured)->render();
        $this->assertStringContainsString(self::ETIQUETA, $html);
        $this->assertStringNotContainsString('Zzay Otra Salud', $html);
    }

    public function test_creating_an_equivalent_tipo_from_otra_is_a_409_pointing_at_the_new_one(): void
    {
        $this->migracion()->up();
        $antes = DB::table('catalogo_opciones')->where('catalogo', 'ayuda_tipos')->count();
        $idNuevo = DB::table('catalogo_opciones')->where('valor', self::VALOR)->value('id');

        foreach (['educacion: cupo en entidad educativa o beca', 'EDUCACIÓN - Cupo en entidad educativa o beca.', self::ETIQUETA] as $nombre) {
            $this->actingAs($this->manager)->postJson('/ayudas/catalogos/tipos', ['nombre' => $nombre])
                ->assertStatus(409)->assertJsonPath('existente.id', $idNuevo)->assertJsonPath('existente.codigo', self::VALOR);
        }
        $this->assertSame($antes, DB::table('catalogo_opciones')->where('catalogo', 'ayuda_tipos')->count());
    }
}
