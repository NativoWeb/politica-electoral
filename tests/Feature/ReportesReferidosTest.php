<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\User;
use App\Services\Configuracion\Ajuste;
use App\Services\Reportes\Fuentes\PersonasFuente;
use App\Services\Reportes\ReporteService;
use App\Services\Reportes\ReportSpec;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Concerns\BuildsReportesB3Scenario;
use Tests\TestCase;

// Excel de personas con «incluir referidos» (docs/reportes.md, PersonasFuente::planExcelReferidos): the referidos come
// from the SAME query as the list, nobody comes out twice, the parts keep every group together (a group bigger than
// the tope is cut with its referente repeated) and the plan counts exactly the rows of the files. Synthetic data
// (prefix «RF»), SQLite. The Postgres twin is ReportesReferidosPostgresTest.
class ReportesReferidosTest extends TestCase
{
    use BuildsReportesB3Scenario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReportesB3();
        Schema::create('ajustes', function (Blueprint $t) {
            $t->string('clave')->primary();
            $t->text('valor');
            $t->string('tipo')->default('int');
            $t->timestamps();
        });
    }

    private function tope(int $filas): void
    {
        DB::table('ajustes')->updateOrInsert(['clave' => 'reportes.excel_max_filas'],
            ['valor' => json_encode($filas), 'tipo' => 'int', 'created_at' => now(), 'updated_at' => now()]);
        Ajuste::olvidar();
    }

    // A ficha of the CD in Girón: cédula RFnnn (the number is the id of the test), named «RF ...».
    private function ficha(string $nombre, string $cedula, ?string $referente = null, array $extra = []): string
    {
        $id = $extra['id'] ?? (string) Str::uuid();

        return $this->lider(Campaign::DEFAULT_ID, $nombre, $cedula, array_merge([
            'id' => $id, 'tipo' => 'votante', 'is_active' => true, 'partido' => 'RF', 'referente_documento' => $referente,
            'autoriza_datos' => false,
        ], $extra));
    }

    private function id(int $n): string
    {
        return sprintf('00000000-0000-4000-8000-%012d', $n);
    }

    private function spec2(array $filtros = [], array $extra = []): array
    {
        return $this->spec('personas', $filtros, ['nombre', 'cedula'], $extra);
    }

    private function excel2(User $user, array $spec, array $body = []): TestResponse
    {
        return $this->actingAs($user)->postJson('/reportes/personas/excel', ['spec' => $spec, 'incluir_referidos' => true] + $body);
    }

    private function plan(User $user, array $spec): TestResponse
    {
        return $this->actingAs($user)->postJson('/reportes/personas/plan-excel-referidos', ['spec' => $spec]);
    }

    // [[nombre, cédula]...] of the data rows of the file.
    private function datos(TestResponse $response): array
    {
        $path = tempnam(sys_get_temp_dir(), 'ref').'.xlsx';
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
        $cabecera = array_search(['Nombre', 'Cédula'], $rows, true);
        $this->assertNotFalse($cabecera, 'the file has its header');

        return array_slice($rows, $cabecera + 1);
    }

    private function nombres(array $datos): array
    {
        return array_column($datos, 0);
    }

    private function solo(array $nombres): array
    {
        return array_values(array_filter($nombres, fn ($n) => str_starts_with((string) $n, 'RF')));
    }

    // ----------------------------------------------------------------------------------------------- the filters

    public function test_the_referidos_obey_the_campaign_the_territory_and_the_state_of_the_list(): void
    {
        $this->ficha('RF Ref A', 'RF001', null, ['partido' => 'RF']);
        $this->ficha('RF Hijo activo', 'RF101', 'RF001');
        $this->ficha('RF Hijo inactivo', 'RF102', 'RF001', ['is_active' => false]);
        $this->ficha('RF Hijo fallecido', 'RF103', 'RF001', ['fallecido' => true]);
        $this->ficha('RF Hijo Lebrija', 'RF104', 'RF001', ['geographic_unit_id' => $this->lebrija, 'municipio' => 'Lebrija']);
        $this->ficha('RF Hijo sin autorizar', 'RF105', 'RF001', ['autoriza_datos' => false]);
        $this->lider($this->campY, 'RF Hijo otra campaña', 'RF106', ['referente_documento' => 'RF001', 'is_active' => true, 'partido' => 'RF']);
        $spec = $this->spec2([], ['busqueda' => 'Ref A']);

        // Without a territory: the Lebrija one comes; inactive, deceased and the other campaign's never do.
        $sin = $this->solo($this->nombres($this->datos($this->excel2($this->cdDatos, $spec)->assertOk())));
        $this->assertSame(['RF Ref A', 'RF Hijo Lebrija', 'RF Hijo activo', 'RF Hijo sin autorizar'], $this->ordenados($sin, 'RF Ref A'));
        // A user with the territory of Girón does not get the Lebrija one.
        $giron = $this->solo($this->nombres($this->datos($this->excel2($this->deGiron, $spec)->assertOk())));
        $this->assertEqualsCanonicalizing(['RF Ref A', 'RF Hijo activo', 'RF Hijo sin autorizar'], $giron);
        // The one who is not authorized comes (the rule: everybody is authorized), and the plan counts the same.
        $this->assertSame(4, $this->plan($this->cdDatos, $spec)->assertOk()->json('total'));
        $this->assertSame(3, $this->plan($this->deGiron, $spec)->json('total'));
    }

    // The referente first, then its referidos (by id): the order inside a group is not the point.
    private function ordenados(array $filas, string $referente): array
    {
        $this->assertSame($referente, $filas[0], 'the referente opens its group');

        return [$filas[0], ...collect(array_slice($filas, 1))->sort()->values()->all()];
    }

    public function test_the_filters_of_the_spec_apply_to_the_referidos_as_to_the_list(): void
    {
        $this->ficha('RF Ref A', 'RF001', null, ['autoriza_datos' => true]);
        $this->ficha('RF Hijo si', 'RF101', 'RF001', ['autoriza_datos' => true]);
        $this->ficha('RF Hijo no', 'RF102', 'RF001', ['autoriza_datos' => false, 'partido' => 'Otro']);

        // Without «autoriza» nobody is left out for the authorization; the partido filter does apply to the referidos.
        $todos = $this->solo($this->nombres($this->datos($this->excel2($this->cdDatos, $this->spec2([], ['busqueda' => 'Ref A']))->assertOk())));
        $this->assertSame(['RF Ref A', 'RF Hijo no', 'RF Hijo si'], $this->ordenados($todos, 'RF Ref A'));

        $conPartido = $this->solo($this->nombres($this->datos($this->excel2($this->cdDatos, $this->spec2(['partido' => ['RF']], ['busqueda' => 'Ref A']))->assertOk())));
        $this->assertSame(['RF Ref A', 'RF Hijo si'], $this->ordenados($conPartido, 'RF Ref A'));

        // The explicit filter «autoriza = sí»: the same rule as the list.
        $autoriza = $this->solo($this->nombres($this->datos($this->excel2($this->cdDatos, $this->spec2(['autoriza' => 'si'], ['busqueda' => 'Ref A']))->assertOk())));
        $this->assertSame(['RF Ref A', 'RF Hijo si'], $this->ordenados($autoriza, 'RF Ref A'));
        $this->assertSame(2, $this->plan($this->cdDatos, $this->spec2(['autoriza' => 'si'], ['busqueda' => 'Ref A']))->json('total'));

        // «tipo»: a referido of another tipo stays out, as in the list.
        $this->ficha('RF Hijo lider', 'RF103', 'RF001', ['tipo' => 'directorio']);
        $tipo = $this->solo($this->nombres($this->datos($this->excel2($this->cdDatos, $this->spec2(['tipo' => ['votante']], ['busqueda' => 'Ref A']))->assertOk())));
        $this->assertNotContains('RF Hijo lider', $tipo);
        $this->assertContains('RF Hijo lider', $this->solo($this->nombres($this->datos($this->excel2($this->cdDatos, $this->spec2([], ['busqueda' => 'Ref A']))->assertOk()))));
    }

    public function test_a_deceased_referido_comes_out_only_when_the_list_includes_the_deceased(): void
    {
        $this->ficha('RF Ref A', 'RF001');
        $this->ficha('RF Hijo muerto', 'RF101', 'RF001', ['fallecido' => true]);
        $busca = ['busqueda' => 'Ref A'];

        $this->assertNotContains('RF Hijo muerto', $this->nombres($this->datos($this->excel2($this->cdDatos, $this->spec2([], $busca))->assertOk())));
        $this->assertContains('RF Hijo muerto', $this->nombres($this->datos($this->excel2($this->cdDatos, $this->spec2(['incluir_fallecidos' => true], $busca))->assertOk())));
    }

    // ------------------------------------------------------------------------------------------- nobody twice

    // The unique index (campaign, cédula) makes two referentes with the same cédula impossible today; the groups do not
    // rely on it (old or imported data), so the index is dropped to prove it.
    private function sinIndiceUnico(): void
    {
        DB::statement('DROP INDEX lideres_campaign_id_cedula_unique');
    }

    public function test_nobody_comes_out_twice_and_the_file_has_the_rows_of_the_list(): void
    {
        $this->sinIndiceUnico();
        $this->ficha('RF 01 Raiz', 'RF001');
        $this->ficha('RF 02 Hijo de raiz', 'RF002', 'RF001');          // referido AND in the list: inside the group of RF001
        $this->ficha('RF 03 Nieto', 'RF003', 'RF002');                  // chain: child of a non-root: its own row
        $this->ficha('RF 04 Ciclo uno', 'RF004', 'RF005');
        $this->ficha('RF 05 Ciclo dos', 'RF005', 'RF004');              // cycle: both keep their own row
        $this->ficha('RF 06 Mismo uno', 'RF900', null, ['id' => $this->id(2)]);
        $this->ficha('RF 07 Mismo dos', 'RF900', null, ['id' => $this->id(1)]); // same cédula: the referidos go with id 1
        $this->ficha('RF 08 Hijo del repetido', 'RF008', 'RF900');
        $this->ficha('RF 09 Se refiere a si mismo', 'RF009', 'RF009');

        $spec = $this->spec2();
        [$f, $s] = $this->preparado($spec, $this->cdDatos);
        $lista = $this->solo(array_column(iterator_to_array($f->filas($s, $this->cdDatos, 5000), false), 'nombre'));
        $archivo = $this->solo($this->nombres($this->datos($this->excel2($this->cdDatos, $spec)->assertOk())));

        $this->assertCount(count($lista), $archivo, 'as many rows as the list');
        $this->assertCount(count(array_unique($archivo)), $archivo, 'nobody twice');
        $this->assertEqualsCanonicalizing($lista, $archivo, 'nobody lost');
        // The group of the root: root, then the referido that is also in the list.
        $i = array_search('RF 01 Raiz', $archivo, true);
        $this->assertSame('RF 02 Hijo de raiz', $archivo[$i + 1]);
        // The shared cédula: its referido is under the smallest id (RF 07), once.
        $j = array_search('RF 07 Mismo dos', $archivo, true);
        $this->assertSame('RF 08 Hijo del repetido', $archivo[$j + 1]);
        // The plan says the same.
        $plan = $this->plan($this->cdDatos, $spec)->assertOk();
        $this->assertSame(count($this->nombres($this->datos($this->excel2($this->cdDatos, $spec)))), $plan->json('total'));
    }

    public function test_the_referidos_outside_the_list_join_the_group_once_and_the_search_does_not_filter_them(): void
    {
        $this->sinIndiceUnico();
        $this->ficha('RF Ref A', 'RF001');
        $this->ficha('RF Ref B', 'RF002', 'RF001');                       // in the list and referido of A: inside A
        $this->ficha('RF Hijo de B', 'RF101', 'RF002');                   // outside the list: goes with A's group (via B)
        $this->ficha('RF Hijo de A', 'RF102', 'RF001');
        $this->ficha('RF Ref Dos A', 'RF900', null, ['id' => $this->id(2)]);
        $this->ficha('RF Ref Dos B', 'RF900', null, ['id' => $this->id(1)]);
        $this->ficha('RF Hijo compartido', 'RF103', 'RF900');

        $archivo = $this->solo($this->nombres($this->datos($this->excel2($this->cdDatos, $this->spec2([], ['busqueda' => 'Ref']))->assertOk())));
        $this->assertCount(count(array_unique($archivo)), $archivo);
        $this->assertEqualsCanonicalizing(['RF Ref A', 'RF Ref B', 'RF Hijo de B', 'RF Hijo de A', 'RF Ref Dos A', 'RF Ref Dos B', 'RF Hijo compartido'], $archivo);
        $this->assertSame('RF Ref A', $archivo[array_search('RF Ref A', $archivo, true)]);
        $this->assertSame('RF Hijo compartido', $archivo[array_search('RF Ref Dos B', $archivo, true) + 1], 'a shared cédula: the smallest id');
        $this->assertSame(7, $this->plan($this->cdDatos, $this->spec2([], ['busqueda' => 'Ref']))->json('total'));
    }

    public function test_tiene_referidos_does_not_filter_the_referidos_themselves(): void
    {
        $this->ficha('RF Ref A', 'RF001');
        $this->ficha('RF Hijo sin referidos', 'RF101', 'RF001');

        $archivo = $this->solo($this->nombres($this->datos($this->excel2($this->cdDatos, $this->spec2(['tiene_referidos' => true]))->assertOk())));
        $this->assertSame(['RF Ref A', 'RF Hijo sin referidos'], $archivo);
    }

    // ------------------------------------------------------------------------------------------------- the parts

    // 400 referentes with 2 referidos, 100 alone and the baseline fichas: the parts (tope 1.000) are the list.
    public function test_the_parts_add_up_to_the_list_without_cutting_a_group_and_the_header_matches_the_rows(): void
    {
        $this->tope(1000);
        $filas = [];
        foreach (range(1, 400) as $i) {
            $filas[] = $this->fila(sprintf('RF G%03d', $i), sprintf('RF%05d', $i));
            foreach ([1, 2] as $h) {
                $filas[] = $this->fila(sprintf('RF G%03d hijo %d', $i, $h), sprintf('RF%05d', 10000 + $i * 10 + $h), sprintf('RF%05d', $i));
            }
        }
        foreach (range(1, 100) as $i) {
            $filas[] = $this->fila(sprintf('RF Solo %03d', $i), sprintf('RF%05d', 20000 + $i));
        }
        foreach (array_chunk($filas, 300) as $c) {
            DB::table('lideres')->insert($c);
        }
        $spec = $this->spec2();
        [$f, $s] = $this->preparado($spec, $this->cdDatos);
        $lista = $this->solo(array_column(iterator_to_array($f->filas($s, $this->cdDatos, 5000), false), 'nombre'));
        $this->assertCount(1300, $lista);

        $plan = $this->plan($this->cdDatos, $spec)->assertOk();
        $partes = $plan->json('partes');
        $this->assertGreaterThan(1, count($partes));
        $union = [];
        foreach ($partes as $i => $p) {
            $r = $this->excel2($this->cdDatos, $spec, ['parte' => $i + 1])->assertOk();
            $datos = $this->datos($r);
            $r->assertHeader('X-Reporte-Filas', (string) count($datos))->assertHeader('X-Reporte-Partes', (string) count($partes))
                ->assertHeader('X-Reporte-Total', (string) $plan->json('total'));
            $this->assertSame($p['filas'], count($datos), 'the plan counts the rows of the file');
            $this->assertLessThanOrEqual(1000, count($datos));
            // A group is never split: a «hijo» of the file has its referente above it in the same file.
            $nombres = $this->nombres($datos);
            foreach ($nombres as $k => $n) {
                if (str_contains((string) $n, ' hijo ')) {
                    $referente = substr((string) $n, 0, 7);
                    $this->assertContains($referente, array_slice($nombres, 0, $k), "{$n} with its referente");
                }
            }
            $union = [...$union, ...$this->solo($nombres)];
        }
        $this->assertSame($plan->json('total'), array_sum(array_column($partes, 'filas')));
        $this->assertCount(count(array_unique($union)), $union, 'nothing repeated between the parts');
        $this->assertEqualsCanonicalizing($lista, $union, 'the union of the parts is the list');
    }

    private function fila(string $nombre, string $cedula, ?string $referente = null): array
    {
        return [
            'id' => (string) Str::uuid(), 'campaign_id' => Campaign::DEFAULT_ID, 'geographic_unit_id' => $this->giron, 'nombre' => $nombre,
            'cedula' => $cedula, 'municipio' => 'Girón', 'tipo' => 'votante', 'is_active' => true, 'partido' => 'RF',
            'referente_documento' => $referente, 'created_at' => now(), 'updated_at' => now(),
        ];
    }

    public function test_a_group_bigger_than_the_tope_is_cut_with_its_referente_repeated_on_top_of_each_part(): void
    {
        $this->tope(1000);
        $filas = [$this->fila('RF AAA grande', 'RF00001')];
        foreach (range(1, 1500) as $i) {
            $filas[] = $this->fila(sprintf('RF hijo %04d', $i), sprintf('RF%05d', 100 + $i), 'RF00001');
        }
        foreach (range(1, 50) as $i) {
            $filas[] = $this->fila(sprintf('RF Zeta %02d', $i), sprintf('RF%05d', 9000 + $i));
        }
        foreach (array_chunk($filas, 300) as $c) {
            DB::table('lideres')->insert($c);
        }
        $spec = $this->spec2([], ['busqueda' => 'RF']);

        $plan = $this->plan($this->cdDatos, $spec)->assertOk();
        $this->assertSame(1552, $plan->json('total'), '1.500 referidos + 50 + the referente twice');
        $this->assertCount(2, $plan->json('partes'));

        $hijos = [];
        $sumaFilas = 0;
        foreach ([1, 2] as $parte) {
            $r = $this->excel2($this->cdDatos, $spec, ['parte' => $parte])->assertOk();
            $datos = $this->datos($r);
            $nombres = $this->nombres($datos);
            $this->assertLessThanOrEqual(1000, count($datos), 'no file goes over the tope');
            $r->assertHeader('X-Reporte-Filas', (string) count($datos));
            $this->assertSame('RF AAA grande', $nombres[0], "the referente tops part {$parte}");
            $sumaFilas += count($datos);
            foreach ($nombres as $n) {
                if (str_starts_with((string) $n, 'RF hijo')) {
                    $hijos[] = $n;
                }
            }
        }
        $this->assertSame(1552, $sumaFilas);
        $this->assertCount(1500, array_unique($hijos), 'every referido once');
        $this->assertCount(1500, $hijos);
        // The aviso explains the rule.
        $aviso = $this->actingAs($this->cdDatos)->postJson('/reportes/personas/excel', ['spec' => $spec, 'incluir_referidos' => true, 'parte' => 1]);
        $path = tempnam(sys_get_temp_dir(), 'av').'.xlsx';
        file_put_contents($path, $aviso->streamedContent());
        $reader = new Reader;
        $reader->open($path);
        $texto = '';
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $texto .= implode(' ', $row->toArray())."\n";
            }
            break;
        }
        $reader->close();
        @unlink($path);
        $this->assertStringContainsString('la persona se repite al inicio de cada parte', $texto);
    }

    // Direct on the fuente with a tiny tope: groups [2, 2, 2, 7, 1] and tope 5.
    public function test_the_plan_packs_groups_and_the_rows_of_every_part_match_it(): void
    {
        foreach (['A', 'B', 'C'] as $k => $l) {
            $this->ficha("RF 1{$l}", "RF1{$k}0");
            $this->ficha("RF 1{$l} h", "RF1{$k}1", "RF1{$k}0");
        }
        $this->ficha('RF 2 grande', 'RF200');
        foreach (range(1, 6) as $i) {
            $this->ficha("RF 2 h{$i}", "RF21{$i}", 'RF200');
        }
        $this->ficha('RF 3 solo', 'RF300');
        [$f, $spec] = $this->preparado($this->spec2([], ['busqueda' => 'RF']), $this->cdDatos);

        $plan = $f->planExcelReferidos($spec, $this->cdDatos, 5);
        $this->assertSame([4, 2, 5, 4], array_column($plan['partes'], 'filas'));
        $this->assertSame([2, 1, 1, 2], array_column($plan['partes'], 'referentes'));
        $this->assertSame([0, 4], [$plan['partes'][2]['hijos_desde'], $plan['partes'][3]['hijos_desde']]);
        $this->assertSame(15, $plan['total']);

        $nombres = [];
        foreach ($plan['partes'] as $p) {
            $filas = iterator_to_array($f->filas($spec, $this->cdDatos, $p['referentes'], $p['desde'], true, $p['hijos_desde'], $p['filas']), false);
            $this->assertCount($p['filas'], $filas, 'the part has exactly the rows the plan says');
            $nombres[] = array_column($filas, 'nombre');
        }
        $this->assertSame('RF 2 grande', $nombres[2][0]);
        $this->assertSame('RF 2 grande', $nombres[3][0], 'the referente is repeated at the top of the tail');
        $todos = array_merge(...$nombres);
        $this->assertCount(15, $todos);
        $unicos = array_unique($todos);
        $this->assertCount(14, $unicos, 'only the referente of the cut group repeats');
        $this->assertSame(2, array_count_values($todos)['RF 2 grande']);
    }

    // ---------------------------------------------------------------------------- guards, order of validation

    public function test_a_part_that_does_not_exist_is_422_without_quota_and_a_bad_one_does_not_even_compute_the_plan(): void
    {
        $this->ficha('RF Ref A', 'RF001');
        $this->ficha('RF Hijo', 'RF101', 'RF001');
        $spec = $this->spec2([], ['busqueda' => 'RF']);

        $consultas = 0;
        DB::listen(function ($q) use (&$consultas) {
            if (str_contains($q->sql, 'tmp_ref_')) {
                $consultas++;
            }
        });
        foreach ([0, -1, 'abc', 1.5, '2.5', true, [2], 99999999999999999999, '-1', '1e3'] as $parte) {
            $this->excel2($this->cdDatos, $spec, ['parte' => $parte])->assertStatus(422)->assertJsonStructure(['errors' => ['parte']]);
        }
        $this->assertSame(0, $consultas, 'a part of a wrong format is refused before any plan');

        // Well formed but beyond the parts: 422 (the plan, one query, is the only cost) and the quota stays whole.
        foreach (range(1, 8) as $_) {
            $this->excel2($this->cdDatos, $spec, ['parte' => 3])->assertStatus(422)
                ->assertJson(['success' => false, 'message' => 'Esa parte no existe: la lista tiene 1 parte.']);
        }
        $this->assertSame(0, AuditLog::count());
        $this->excel2($this->cdDatos, $spec, ['parte' => 1])->assertOk()->streamedContent();
        $this->assertSame(1, AuditLog::count());
    }

    public function test_without_the_personal_data_permission_both_the_plan_and_the_file_are_403_before_any_work(): void
    {
        $this->ficha('RF Ref A', 'RF001');
        $spec = $this->spec2();
        $consultas = 0;
        DB::listen(function ($q) use (&$consultas) {
            if (str_contains($q->sql, 'tmp_ref_')) {
                $consultas++;
            }
        });

        $this->plan($this->cd, $spec)->assertForbidden();
        $this->excel2($this->cd, $spec)->assertForbidden();
        $this->excel2($this->cd, $spec, ['parte' => 2])->assertForbidden();
        $this->assertSame(0, $consultas);
        $this->assertSame(0, AuditLog::count());

        // Without personal columns it works, and the cédula is not in the file.
        $r = $this->excel2($this->cd, $this->spec('personas', [], ['nombre']))->assertOk();
        $this->assertContains('RF Ref A', array_column($this->datosNombre($r), 0));
    }

    private function datosNombre(TestResponse $response): array
    {
        $path = tempnam(sys_get_temp_dir(), 'ref').'.xlsx';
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

        return array_slice($rows, (int) array_search(['Nombre'], $rows, true) + 1);
    }

    public function test_the_plan_needs_the_reportes_permission_and_is_throttled(): void
    {
        $this->postJson('/reportes/personas/plan-excel-referidos', ['spec' => $this->spec2()])->assertUnauthorized();
        $sin = $this->eventUser(Campaign::DEFAULT_ID, ['view.votantes']);
        $this->plan($sin, $this->spec2())->assertForbidden();

        RateLimiter::clear('reportes-plan|'.$this->cdDatos->id);
        foreach (range(1, 20) as $_) {
            $this->plan($this->cdDatos, $this->spec2())->assertOk();
        }
        $this->plan($this->cdDatos, $this->spec2())->assertStatus(429)->assertJson(['success' => false]);
        // The download with referidos shares the budget.
        $this->excel2($this->cdDatos, $this->spec2())->assertStatus(429);
        $this->assertSame(0, AuditLog::count());
    }

    public function test_the_audit_says_the_file_had_referidos_without_personal_data(): void
    {
        $this->ficha('RF Ref A', 'RF001');
        $this->ficha('RF Hijo B', 'RF101', 'RF001');
        $this->excel2($this->cdDatos, $this->spec2([], ['busqueda' => 'Ref A']))->assertOk()->streamedContent();

        $log = AuditLog::where('action', 'EXPORT reportes.personas.excel')->firstOrFail();
        $this->assertTrue($log->metadata['incluir_referidos']);
        $this->assertSame(1, $log->metadata['referidos']);
        $this->assertSame(2, $log->metadata['filas']);
        $this->assertStringNotContainsString('RF Hijo', json_encode($log->metadata));
        $this->assertStringNotContainsString('RF101', json_encode($log->metadata));
    }

    public function test_without_incluir_referidos_the_download_is_the_one_of_before(): void
    {
        $this->ficha('RF Ref A', 'RF001');
        $this->ficha('RF Hijo B', 'RF101', 'RF001');
        $spec = $this->spec2();

        $base = $this->actingAs($this->cdDatos)->postJson('/reportes/personas/excel', ['spec' => $spec])->assertOk();
        $filasBase = $this->datos($base);
        $falso = $this->actingAs($this->cdDatos)->postJson('/reportes/personas/excel', ['spec' => $spec, 'incluir_referidos' => false])->assertOk();
        foreach (['X-Reporte-Filas', 'X-Reporte-Total', 'X-Reporte-Parte', 'X-Reporte-Partes', 'X-Reporte-Recortado'] as $h) {
            $this->assertSame($base->headers->get($h), $falso->headers->get($h), $h);
        }
        $this->assertSame($filasBase, $this->datos($falso));
        $this->assertStringNotContainsString('referidos', $base->headers->get('Content-Disposition'));
        $log = AuditLog::where('action', 'EXPORT reportes.personas.excel')->get();
        $this->assertCount(2, $log);
        $this->assertTrue($log->every(fn ($l) => ! array_key_exists('incluir_referidos', $l->metadata)));
    }

    public function test_the_temporary_tables_are_dropped(): void
    {
        $this->ficha('RF Ref A', 'RF001');
        $this->excel2($this->cdDatos, $this->spec2())->assertOk()->streamedContent();
        $this->plan($this->cdDatos, $this->spec2())->assertOk();

        $this->assertSame(0, DB::table('sqlite_temp_master')->where('name', 'like', 'tmp_ref_%')->count());
    }

    // The order of the referentes ends in the id (what keeps the parts apart) and so does the one of the referidos.
    public function test_the_orders_of_the_referentes_and_the_referidos_end_in_the_row_id(): void
    {
        $f = app(PersonasFuente::class);
        foreach ($f->ordenes() as $orden) {
            [, $s] = $this->preparado($this->spec2([], ['orden' => ['campo' => $orden['clave'], 'dir' => $orden['dir']]]), $this->cdDatos);
            $m = new \ReflectionMethod($f, 'principalesQuery');
            $q = $m->invoke($f, $s, $this->cdDatos, 'tabla_inexistente');
            $this->assertSame('lideres.id', collect($q->orders)->last()['column'], "referentes by {$orden['clave']}");
        }
        [, $s] = $this->preparado($this->spec2(), $this->cdDatos);
        $q = (new \ReflectionMethod($f, 'hijosQuery'))->invoke($f, $s, $this->cdDatos, 'tabla_inexistente');
        $this->assertSame(['rf.anchor', 'lideres.id'], array_column($q->orders, 'column'));
    }

    /** @return array{0: PersonasFuente, 1: ReportSpec} */
    private function preparado(array $spec, User $user): array
    {
        return app(ReporteService::class)->preparar('personas', $spec, $user, true);
    }
}
