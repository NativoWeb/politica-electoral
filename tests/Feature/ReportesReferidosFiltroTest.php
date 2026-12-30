<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\User;
use App\Services\Reportes\ReporteService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Concerns\BuildsReportesB3Scenario;
use Tests\TestCase;

// Filter «Cantidad de personas referidas» of the Personas builder (docs/reportes.md): desde = minimum, hasta = maximum,
// counted with the SAME query as the column «Personas que ha traído» and the order «Más personas referidas».
// Synthetic data (prefix «RF»), SQLite. The Postgres twin (volume and timing) is ReportesReferidosFiltroPostgresTest.
class ReportesReferidosFiltroTest extends TestCase
{
    use BuildsReportesB3Scenario;

    private ?array $vista = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReportesB3();
        View::composer('reportes.lista', function ($view) {
            $this->vista = $view->getData();
        });
        $this->escenario();
    }

    private int $n = 0;

    // A ficha of the CD: cédula RFnnnn.
    private function ficha(string $nombre, ?string $referente = null, array $extra = [], ?string $campania = null): string
    {
        return $this->lider($campania ?? Campaign::DEFAULT_ID, $nombre, sprintf('RF%04d', ++$this->n), array_merge([
            'id' => (string) Str::uuid(), 'tipo' => 'votante', 'is_active' => true, 'partido' => 'RF',
            'referente_documento' => $referente, 'autoriza_datos' => false,
        ], $extra));
    }

    // A referente and the referidos that count (active, same campaign, in Girón) plus the ones that must not.
    private function referente(string $nombre, int $activos, array $extra = []): string
    {
        $this->ficha($nombre);
        $cedula = sprintf('RF%04d', $this->n);
        for ($i = 1; $i <= $activos; $i++) {
            $this->ficha("{$nombre} hijo {$i}", $cedula);
        }

        return $cedula;
    }

    // Referentes with 0, 3, 10, 11 referidos; A03 and A10 also carry referidos the helper must not count.
    private function escenario(): void
    {
        $this->referente('RF Ref 00', 0);
        $c3 = $this->referente('RF Ref 03', 3);
        $this->ficha('RF Ref 03 inactivo', $c3, ['is_active' => false]);                       // inactive: not counted
        $this->ficha('RF Ref 03 otra campaña', $c3, [], $this->campY);                          // other campaign: not counted
        $c10 = $this->referente('RF Ref 10', 9);
        $this->ficha('RF Ref 10 fallecido', $c10, ['fallecido' => true]);                       // deceased: counted (as the column does)
        $this->referente('RF Ref 11', 11);
        $cT = $this->referente('RF Ref T', 2);                                                   // 2 in Girón
        for ($i = 1; $i <= 3; $i++) {                                                            // + 3 in Lebrija: the CD sees 5, Girón sees 2
            $this->ficha("RF Ref T lebrija {$i}", $cT, ['geographic_unit_id' => $this->lebrija, 'municipio' => 'Lebrija']);
        }
    }

    private function spec2(array $filtros = [], array $extra = [], array $columnas = ['nombre', 'referidos']): array
    {
        return $this->spec('personas', $filtros, $columnas, $extra);
    }

    private function referidos(array $desdeHasta): array
    {
        return ['referidos' => $desdeHasta];
    }

    private function solo(array $nombres): array
    {
        return array_values(array_filter($nombres, fn ($n) => str_starts_with((string) $n, 'RF Ref') && ! str_contains($n, ' hijo ') && ! str_contains($n, 'lebrija') && ! str_contains($n, ' inactivo') && ! str_contains($n, 'fallecido') && ! str_contains($n, 'otra campaña')));
    }

    // Names of the referentes the list shows (ordered as the list is) for these filters.
    private function nombres(User $user, array $filtros, array $extra = []): array
    {
        $filas = $this->lista($user, 'personas', $filtros, ['nombre', 'referidos'], $extra)['filas'];

        return $this->solo(array_column(array_column($filas, 'celdas'), 'nombre'));
    }

    private function celdasDe(array $respuesta): array
    {
        return array_column($respuesta['filas'], 'celdas');
    }

    // The data rows of the Excel of the spec.
    private function filasExcel(User $user, array $spec, array $body = []): array
    {
        Cache::flush();   // downloads are limited per minute (DescargaGuard): this file asks for several
        $response = $this->actingAs($user)->postJson('/reportes/personas/excel', ['spec' => $spec] + $body)->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'rff').'.xlsx';
        file_put_contents($path, $response->streamedContent());
        $reader = new Reader;
        $reader->open($path);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
            break;
        }
        $reader->close();
        @unlink($path);

        return $rows;
    }

    private function datosExcel(array $rows): array
    {
        $cabecera = array_search(['Nombre', 'Personas que ha traído'], $rows, true);
        $this->assertNotFalse($cabecera);

        return array_slice($rows, $cabecera + 1);
    }

    // --------------------------------------------------------------------------------------------- the filter

    public function test_desde_is_a_minimum_and_ten_returns_ten_and_more(): void
    {
        $this->assertEqualsCanonicalizing(['RF Ref 10', 'RF Ref 11'], $this->nombres($this->cdDatos, $this->referidos(['desde' => 10, 'hasta' => null])));
        // 3 active + 1 inactive + 1 from another campaign: 3. 9 active + 1 deceased: 10 (the column counts the deceased).
        $this->assertEqualsCanonicalizing(['RF Ref 03', 'RF Ref 10', 'RF Ref 11', 'RF Ref T'], $this->nombres($this->cdDatos, $this->referidos(['desde' => 3, 'hasta' => null])));
        $this->assertSame([], $this->nombres($this->cdDatos, $this->referidos(['desde' => 12, 'hasta' => null])));
    }

    public function test_the_filter_counts_what_the_column_shows(): void
    {
        $todos = $this->celdasDe($this->lista($this->cdDatos, 'personas', [], ['nombre', 'referidos'], ['orden' => ['campo' => 'nombre', 'dir' => 'asc']]));
        $porNombre = array_column($todos, 'referidos', 'nombre');
        $this->assertSame(3, $porNombre['RF Ref 03']);
        $this->assertSame(10, $porNombre['RF Ref 10']);
        $this->assertSame(5, $porNombre['RF Ref T']);
        foreach ([[0, null], [1, null], [3, 10], [5, 5], [10, null], [null, 3], [null, 0], [11, 11]] as [$d, $h]) {
            $esperados = array_keys(array_filter($porNombre, fn ($n) => ($d === null || $n >= $d) && ($h === null || $n <= $h)));
            $filtro = $this->lista($this->cdDatos, 'personas', $this->referidos(['desde' => $d, 'hasta' => $h]), ['nombre', 'referidos']);
            $this->assertEqualsCanonicalizing($esperados, array_column($this->celdasDe($filtro), 'nombre'), "desde={$d} hasta={$h}");
            $this->assertSame(count($esperados), $filtro['total'], 'the count of the page is the one of the list');
        }
    }

    public function test_desde_y_hasta_make_a_range(): void
    {
        $this->assertEqualsCanonicalizing(['RF Ref 03', 'RF Ref 10', 'RF Ref T'], $this->nombres($this->cdDatos, $this->referidos(['desde' => 3, 'hasta' => 10])));
        $this->assertEqualsCanonicalizing(['RF Ref 03'], $this->nombres($this->cdDatos, $this->referidos(['desde' => 3, 'hasta' => 3])));
    }

    public function test_hasta_cero_keeps_only_who_has_no_referidos_and_tiene_referidos_is_unchanged(): void
    {
        $sin = $this->nombres($this->cdDatos, $this->referidos(['desde' => null, 'hasta' => 0]));
        $this->assertSame(['RF Ref 00'], $sin);
        // desde 0 is «no minimum»: the same list as without the filter.
        $this->assertSame($this->nombres($this->cdDatos, []), $this->nombres($this->cdDatos, $this->referidos(['desde' => 0, 'hasta' => null])));
        // The old checkbox still means «have at least one».
        $this->assertEqualsCanonicalizing(['RF Ref 03', 'RF Ref 10', 'RF Ref 11', 'RF Ref T'], $this->nombres($this->cdDatos, ['tiene_referidos' => true]));
        // Both set: AND.
        $this->assertEqualsCanonicalizing(['RF Ref 03'], $this->nombres($this->cdDatos, ['tiene_referidos' => true] + $this->referidos(['desde' => null, 'hasta' => 3])));
        $this->assertSame([], $this->nombres($this->cdDatos, ['tiene_referidos' => true] + $this->referidos(['desde' => null, 'hasta' => 0])));
    }

    public function test_the_referente_counts_only_the_referidos_of_the_territory_and_the_campaign(): void
    {
        // The CD sees 5 referidos of «T» (2 Girón + 3 Lebrija), the user of Girón only 2.
        $this->assertContains('RF Ref T', $this->nombres($this->cdDatos, $this->referidos(['desde' => 5, 'hasta' => null])));
        $this->assertNotContains('RF Ref T', $this->nombres($this->deGiron, $this->referidos(['desde' => 3, 'hasta' => null])));
        $this->assertContains('RF Ref T', $this->nombres($this->deGiron, $this->referidos(['desde' => 2, 'hasta' => 2])));
        // The other campaign's referido is nobody's: «Ref 03» keeps 3 for a user that sees both campaigns' data.
        $this->assertContains('RF Ref 03', $this->nombres($this->cdDatos, $this->referidos(['desde' => 3, 'hasta' => 3])));
        $this->assertNotContains('RF Ref 03', $this->nombres($this->cdDatos, $this->referidos(['desde' => 4, 'hasta' => null])));
    }

    public function test_invalid_values_are_a_422_with_a_clear_message(): void
    {
        foreach ([
            [['desde' => 'abc'], '«Desde»'],
            [['desde' => -1], '«Desde»'],
            [['desde' => 1.5], '«Desde»'],
            [['hasta' => '10x'], '«Hasta»'],
            [['desde' => 100001], '100000'],
            [['desde' => 5, 'hasta' => 4], 'no puede ser mayor'],
            [['desde' => 1, 'hasta' => 0], 'no puede ser mayor'],
            [['desde' => ['x']], '«Desde»'],
            [[1, 2], 'no es válida'],
        ] as [$valor, $texto]) {
            foreach (['conteo', 'lista'] as $ruta) {
                $r = $this->actingAs($this->cdDatos)->postJson("/reportes/personas/{$ruta}", ['spec' => $this->spec2($this->referidos($valor))]);
                $r->assertStatus(422)->assertJson(['success' => false]);
                $this->assertStringContainsString($texto, $r->json('message'), json_encode($valor));
            }
        }
        // Texts of digits are accepted (a URL carries them so); empty boxes mean no filter.
        $this->assertSame(2, $this->conteo($this->cdDatos, 'personas', $this->referidos(['desde' => '10', 'hasta' => ''])));
        $todos = $this->conteo($this->cdDatos, 'personas');
        $this->assertSame($todos, $this->conteo($this->cdDatos, 'personas', $this->referidos(['desde' => '', 'hasta' => null])));
        $this->assertSame($todos, $this->conteo($this->cdDatos, 'personas', $this->referidos([])));
    }

    public function test_without_the_filter_nothing_changes(): void
    {
        $fuente = app(ReporteService::class)->preparar('personas', $this->spec2(), $this->cdDatos, true)[0];
        $base = $fuente->normalizarFiltros(['estado' => 'activas'], $this->cdDatos);
        foreach ([[], ['referidos' => null], ['referidos' => []], ['referidos' => ['desde' => 0]], ['referidos' => ['desde' => '', 'hasta' => '']]] as $extra) {
            $this->assertSame($base, $fuente->normalizarFiltros(['estado' => 'activas'] + $extra, $this->cdDatos));
        }
        $this->assertArrayNotHasKey('referidos', $base);
        $sin = $this->lista($this->cdDatos, 'personas', [], ['nombre', 'referidos']);
        $con = $this->lista($this->cdDatos, 'personas', $this->referidos(['desde' => 0, 'hasta' => null]), ['nombre', 'referidos']);
        $this->assertSame($sin, $con);
    }

    public function test_it_is_in_the_contract_next_to_the_other_referente_filters(): void
    {
        $fuente = $this->fuente($this->cdDatos, 'personas');
        $filtro = collect($fuente['filtros'])->flatMap(fn ($g) => $g['filtros'])->firstWhere('clave', 'referidos');
        $this->assertSame('rango', $filtro['tipo']);
        $this->assertSame('Cantidad de personas referidas', $filtro['etiqueta']);
        $this->assertSame(100000, $filtro['maximo']);
        $this->assertSame('Pon 10 para ver a quienes refirieron 10 personas o más.', $filtro['ayuda']);
        $seccion = collect($fuente['filtros'])->first(fn ($g) => in_array('referidos', array_column($g['filtros'], 'clave'), true));
        $this->assertSame('¿Quién los trajo?', $seccion['etiqueta']);
        $this->assertSame(['referente', 'tiene_referidos', 'referidos'], array_column($seccion['filtros'], 'clave'));
    }

    // ------------------------------------------------------------------------------- order, Excel, PDF, referidos

    public function test_the_filter_works_with_the_order_by_referidos(): void
    {
        $spec = $this->spec2($this->referidos(['desde' => 3, 'hasta' => null]), ['orden' => ['campo' => 'referidos', 'dir' => 'desc']]);
        $filas = $this->actingAs($this->cdDatos)->postJson('/reportes/personas/lista', ['spec' => $spec])->assertOk()->json('filas');
        $this->assertSame([['RF Ref 11', 11], ['RF Ref 10', 10], ['RF Ref T', 5], ['RF Ref 03', 3]],
            array_map(fn ($c) => [$c['nombre'], $c['referidos']], array_slice(array_column($filas, 'celdas'), 0, 4)));
        $asc = $this->spec2($this->referidos(['desde' => 3, 'hasta' => 10]), ['orden' => ['campo' => 'referidos', 'dir' => 'asc']]);
        $filas = $this->actingAs($this->cdDatos)->postJson('/reportes/personas/lista', ['spec' => $asc])->assertOk()->json('filas');
        $this->assertSame([3, 5, 10], array_column(array_column($filas, 'celdas'), 'referidos'));
    }

    public function test_the_count_the_list_and_the_excel_have_the_same_rows_and_the_header_says_the_filter(): void
    {
        $spec = $this->spec2($this->referidos(['desde' => 3, 'hasta' => 10]));
        $total = $this->conteo($this->cdDatos, 'personas', $spec['filtros']);
        $lista = $this->lista($this->cdDatos, 'personas', $spec['filtros'], ['nombre', 'referidos']);
        $respuesta = $this->actingAs($this->cdDatos)->postJson('/reportes/personas/excel', ['spec' => $spec])->assertOk();
        $respuesta->streamedContent();   // reading it releases the download lock
        $rows = $this->filasExcel($this->cdDatos, $spec);
        $datos = $this->datosExcel($rows);

        $this->assertSame(3, $total);
        $this->assertSame($total, $lista['total']);
        $this->assertCount($total, $datos);
        $this->assertSame((string) $total, $respuesta->headers->get('X-Reporte-Filas'));
        $this->assertEqualsCanonicalizing(array_column($this->celdasDe($lista), 'nombre'), array_column($datos, 0));
        $this->assertSame('Filtros: De 3 a 10 personas referidas', $rows[1][0]);
    }

    public function test_the_pdf_says_the_filter(): void
    {
        $r = $this->actingAs($this->cdDatos)->postJson('/reportes/personas/pdf', ['spec' => $this->spec2($this->referidos(['desde' => 10, 'hasta' => null]), [], ['nombre'])])->assertOk();
        $this->assertSame('application/pdf', $r->headers->get('Content-Type'));
        $this->assertContains('10 o más personas referidas', $this->vista['filtros']);
        $this->assertSame('2', $r->headers->get('X-Reporte-Filas'));
    }

    public function test_the_words_of_each_case(): void
    {
        $f = app(ReporteService::class);
        foreach ([
            [['desde' => 10, 'hasta' => null], '10 o más personas referidas'],
            [['desde' => 5, 'hasta' => 9], 'De 5 a 9 personas referidas'],
            [['desde' => null, 'hasta' => 3], 'Hasta 3 personas referidas'],
            [['desde' => null, 'hasta' => 1], 'Hasta 1 persona referida'],
            [['desde' => null, 'hasta' => 0], 'Sin personas referidas'],
            [['desde' => 4, 'hasta' => 4], 'Exactamente 4 personas referidas'],
            [['desde' => 0, 'hasta' => 0], 'Sin personas referidas'],
        ] as [$valor, $texto]) {
            [$fuente, $spec] = $f->preparar('personas', $this->spec2($this->referidos($valor)), $this->cdDatos, true);
            $this->assertContains($texto, $fuente->describir($spec, $this->cdDatos), json_encode($valor));
        }
    }

    public function test_the_audit_keeps_only_the_numbers_of_the_filter(): void
    {
        $this->actingAs($this->cdDatos)->postJson('/reportes/personas/excel', ['spec' => $this->spec2($this->referidos(['desde' => 10, 'hasta' => null]))])->assertOk();
        $log = AuditLog::where('action', 'EXPORT reportes.personas.excel')->latest('created_at')->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('"referidos":{"desde":10,"hasta":null}', json_encode($log->metadata));
    }

    public function test_incluir_referidos_keeps_the_groups_complete_and_the_filter_is_not_applied_to_the_referidos(): void
    {
        $spec = $this->spec2($this->referidos(['desde' => 10, 'hasta' => null]));
        $plan = $this->actingAs($this->cdDatos)->postJson('/reportes/personas/plan-excel-referidos', ['spec' => $spec])->assertOk();
        // «Ref 10»: itself + 9 active referidos listed (the deceased one is not on the list); «Ref 11»: itself + 11.
        $this->assertSame(2 + 9 + 11, $plan->json('total'));
        $this->assertSame(20, $plan->json('referidos'));

        $r = $this->actingAs($this->cdDatos)->postJson('/reportes/personas/excel', ['spec' => $spec, 'incluir_referidos' => true])->assertOk();
        $r->streamedContent();
        $this->assertSame('22', $r->headers->get('X-Reporte-Filas'));
        $rows = $this->filasExcel($this->cdDatos, $spec, ['incluir_referidos' => true]);
        $nombres = array_column($this->datosExcel($rows), 0);
        $this->assertCount(22, $nombres);
        $this->assertCount(22, array_unique($nombres), 'nobody twice');
        $this->assertSame(['RF Ref 10', 'RF Ref 11'], array_values(array_filter($nombres, fn ($n) => ! str_contains($n, ' hijo '))));
        $this->assertCount(9, array_filter($nombres, fn ($n) => str_starts_with($n, 'RF Ref 10 hijo')));
        $this->assertCount(11, array_filter($nombres, fn ($n) => str_starts_with($n, 'RF Ref 11 hijo')));
        $this->assertSame('Filtros: 10 o más personas referidas', $rows[1][0]);
        // The referente without the minimum (3) is not there, with its referidos either.
        $this->assertNotContains('RF Ref 03', $nombres);

        // hasta 0 + referidos: the referentes without referidos come alone; nobody is lost or repeated.
        $cero = $this->spec2($this->referidos(['desde' => null, 'hasta' => 0]), ['busqueda' => 'RF Ref 00']);
        $datos = array_column($this->datosExcel($this->filasExcel($this->cdDatos, $cero, ['incluir_referidos' => true])), 0);
        $this->assertSame(['RF Ref 00'], array_values(array_filter($datos, fn ($n) => str_starts_with($n, 'RF'))));
    }
}
