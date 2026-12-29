<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\Configuracion\Ajuste;
use App\Services\Reportes\Fuentes\AsistenciasFuente;
use App\Services\Reportes\Fuentes\PersonasFuente;
use App\Services\Reportes\ReporteService;
use App\Services\Reportes\ReportSpec;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

// Excel de personas con referidos on the real schema (the groups are built in SQL: CTE, temporary table, uuid casts):
// more than 1.000 and than 2.000 referentes (the old plan OR-ed one pair per referente and SQLite refused over 1.000),
// the rules of ReportesReferidosTest, and the cost of the plan. Synthetic fixtures in their own grupo político.
// RUN_PGSQL_TESTS=1 DB_CONNECTION=pgsql DB_DATABASE=politica_electoral php artisan test --filter=ReportesReferidosPostgresTest
// REF_PERF=1 adds the timing test (130.000 fichas, 25.000 referidos; inside the transaction, rolled back).
class ReportesReferidosPostgresTest extends TestCase
{
    use DatabaseTransactions;

    private string $grupo;

    private string $otro;

    private string $giron;

    private string $lebrija;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        if (! env('RUN_PGSQL_TESTS') || DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Opt-in: set RUN_PGSQL_TESTS=1 and DB_CONNECTION=pgsql against a local database.');
        }
        $this->withoutVite();
        PersonasFuente::olvidarEsquema();
        AsistenciasFuente::olvidarEsquema();

        $this->grupo = $this->campaign('Grupo RF');
        $this->otro = $this->campaign('Otro RF');
        $prov = $this->geo('province', 'Provincia RF');
        $this->giron = $this->geo('municipality', 'Girón RF', $prov);
        $this->lebrija = $this->geo('municipality', 'Lebrija RF', $prov);
        $this->admin = $this->user($this->grupo, null);
    }

    private function campaign(string $name): string
    {
        $id = (string) Str::uuid();
        DB::table('campaigns')->insert(['id' => $id, 'name' => $name, 'slug' => Str::slug($name).'-'.Str::random(6), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function geo(string $type, string $name, ?string $parent = null): string
    {
        $id = (string) Str::uuid();
        DB::table('geographic_units')->insert(['id' => $id, 'type' => $type, 'canonical_name' => $name, 'parent_id' => $parent]);

        return $id;
    }

    private function user(string $campaign, ?array $territorio): User
    {
        $user = User::create(['name' => 'Usuaria '.Str::random(4), 'email' => 'rf-'.Str::random(8).'@test.local', 'password' => 'secret123',
            'role_id' => Role::where('code', 'R02_ADMIN_FUNCIONAL')->value('id'), 'territory_scope' => $territorio,
            'permissions' => ['view.reportes', 'view.votantes', 'export.datos_personales']]);
        $user->forceFill(['campaign_id' => $campaign])->save();

        return $user;
    }

    private function fila(string $nombre, string $cedula, ?string $referente = null, array $extra = []): array
    {
        return array_merge([
            'id' => (string) Str::uuid(), 'campaign_id' => $this->grupo, 'geographic_unit_id' => $this->giron, 'nombre' => $nombre,
            'cedula' => $cedula, 'municipio' => 'Girón RF', 'tipo' => 'votante', 'is_active' => true, 'partido' => 'RF',
            'referente_documento' => $referente, 'fallecido' => false, 'autoriza_datos' => false, 'created_at' => now(), 'updated_at' => now(),
        ], $extra);
    }

    private function insertar(array $filas): void
    {
        foreach (array_chunk($filas, 1000) as $c) {
            DB::table('lideres')->insert($c);
        }
    }

    private function spec(array $filtros = [], array $extra = []): array
    {
        return array_merge(['v' => 1, 'fuente' => 'personas', 'filtros' => $filtros, 'columnas' => ['nombre', 'cedula'], 'orden' => [], 'busqueda' => ''], $extra);
    }

    /** @return array{0: PersonasFuente, 1: ReportSpec} */
    private function preparado(array $spec, User $user): array
    {
        return app(ReporteService::class)->preparar('personas', $spec, $user, true);
    }

    private function excel(User $user, array $spec, array $body = []): TestResponse
    {
        return $this->actingAs($user)->postJson('/reportes/personas/excel', ['spec' => $spec, 'incluir_referidos' => true] + $body);
    }

    private function nombres(TestResponse $response): array
    {
        $path = tempnam(sys_get_temp_dir(), 'rf').'.xlsx';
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
        $this->assertNotFalse($cabecera);

        return array_column(array_slice($rows, $cabecera + 1), 0);
    }

    // The plan has no OR per referente: 1.500 and 2.600 referentes (each with one referido) plan and download as they are.
    public function test_more_than_1000_and_more_than_2000_referentes_plan_and_download_whole(): void
    {
        foreach ([1500, 2600] as $n) {
            DB::table('lideres')->where('campaign_id', $this->grupo)->delete();
            $filas = [];
            foreach (range(1, $n) as $i) {
                $filas[] = $this->fila(sprintf('RF R%05d', $i), sprintf('R%06d', $i));
                $filas[] = $this->fila(sprintf('RF R%05d h', $i), sprintf('H%06d', $i), sprintf('R%06d', $i));
            }
            $this->insertar($filas);

            $plan = $this->actingAs($this->admin)->postJson('/reportes/personas/plan-excel-referidos', ['spec' => $this->spec()])->assertOk();
            $this->assertSame(2 * $n, $plan->json('total'), "{$n} referentes with their referido");
            $this->assertCount(1, $plan->json('partes'));

            $r = $this->excel($this->admin, $this->spec())->assertOk();
            $r->assertHeader('X-Reporte-Filas', (string) (2 * $n));
            $nombres = $this->nombres($r);
            $this->assertCount(2 * $n, $nombres);
            $this->assertCount(2 * $n, array_unique($nombres));
            // Every referido right under its referente.
            $this->assertSame('RF R00001', $nombres[0]);
            $this->assertSame('RF R00001 h', $nombres[1]);
        }
    }

    public function test_the_rules_hold_on_postgres(): void
    {
        $this->insertar([
            $this->fila('RF 01 Raiz', 'RF001'),
            $this->fila('RF 02 Hijo de raiz', 'RF002', 'RF001'),
            $this->fila('RF 03 Nieto', 'RF003', 'RF002'),
            $this->fila('RF 04 Ciclo uno', 'RF004', 'RF005'),
            $this->fila('RF 05 Ciclo dos', 'RF005', 'RF004'),
            $this->fila('RF 06 Propio', 'RF006', 'RF006'),
            $this->fila('RF 07 Inactivo', 'RF007', 'RF001', ['is_active' => false]),
            $this->fila('RF 08 Fallecido', 'RF008', 'RF001', ['fallecido' => true]),
            $this->fila('RF 09 Lebrija', 'RF009', 'RF001', ['geographic_unit_id' => $this->lebrija, 'municipio' => 'Lebrija RF']),
            $this->fila('RF 10 Otra campaña', 'RF001', null, ['campaign_id' => $this->otro]),
            $this->fila('RF 11 Hijo otra campaña', 'RF011', 'RF001', ['campaign_id' => $this->otro]),
            $this->fila('RF 12 Sin autorizar', 'RF012', 'RF001', ['autoriza_datos' => false]),
        ]);
        $deGiron = $this->user($this->grupo, [$this->giron]);

        $todos = $this->nombres($this->excel($this->admin, $this->spec())->assertOk());
        $this->assertCount(count(array_unique($todos)), $todos, 'nobody twice');
        $esperados = ['RF 01 Raiz', 'RF 02 Hijo de raiz', 'RF 03 Nieto', 'RF 04 Ciclo uno', 'RF 05 Ciclo dos', 'RF 06 Propio', 'RF 09 Lebrija', 'RF 12 Sin autorizar'];
        $this->assertEqualsCanonicalizing($esperados, $todos);
        $this->assertContains($todos[array_search('RF 01 Raiz', $todos, true) + 1], ['RF 02 Hijo de raiz', 'RF 09 Lebrija', 'RF 12 Sin autorizar'], 'its group follows the referente');

        $giron = $this->nombres($this->excel($deGiron, $this->spec())->assertOk());
        $this->assertNotContains('RF 09 Lebrija', $giron);
        $this->assertContains('RF 12 Sin autorizar', $giron);

        // The explicit filter «autoriza = sí» is the list's rule: nobody here is authorized.
        $this->assertSame([], $this->nombres($this->excel($this->admin, $this->spec(['autoriza' => 'si']))->assertOk()));

        $plan = $this->actingAs($this->admin)->postJson('/reportes/personas/plan-excel-referidos', ['spec' => $this->spec()])->assertOk();
        $this->assertSame(count($todos), $plan->json('total'));
        $this->assertSame(0, DB::selectOne("select count(*) as n from pg_class where relname like 'tmp_ref_%' and relpersistence = 't'")->n, 'temporary tables dropped');
    }

    public function test_a_group_bigger_than_the_tope_is_cut_and_streams_with_the_tope_as_cap(): void
    {
        $filas = [$this->fila('RF AAA grande', 'G00000')];
        foreach (range(1, 2500) as $i) {
            $filas[] = $this->fila(sprintf('RF h%05d', $i), sprintf('G%05d', $i), 'G00000');
        }
        $filas[] = $this->fila('RF Zeta', 'Z0001');
        $this->insertar($filas);
        [$f, $spec] = $this->preparado($this->spec([], ['busqueda' => 'RF']), $this->admin);

        $plan = $f->planExcelReferidos($spec, $this->admin, 1000);
        $this->assertSame([1000, 1000, 504], array_column($plan['partes'], 'filas'), '2.500 referidos: 999 + 999 + 502, the tail shares its file with Zeta');
        $this->assertSame(2504, $plan['total'], '2.500 referidos + Zeta + the referente three times');
        $referidos = [];
        foreach ($plan['partes'] as $p) {
            $filas = iterator_to_array($f->filas($spec, $this->admin, $p['referentes'], $p['desde'], true, $p['hijos_desde'], $p['filas']), false);
            $this->assertCount($p['filas'], $filas);
            $this->assertSame('RF AAA grande', $filas[0]['nombre']);
            foreach ($filas as $fila) {
                if (str_starts_with($fila['nombre'], 'RF h')) {
                    $referidos[] = $fila['nombre'];
                }
            }
        }
        $this->assertCount(2500, array_unique($referidos));
        $this->assertCount(2500, $referidos);
    }

    // Timing of the plan and of the parts on a list as big as production's (opt-in: REF_PERF=1; the data is seeded by
    // SQL inside the transaction and rolled back): 131.000 fichas (some inactive, deceased or of another grupo), 30.000
    // referidos of ~8.000 referentes (two of them with 1.600), parts of 50.000 rows and a small tope that cuts big groups.
    public function test_the_cost_of_the_plan_and_of_the_parts_on_a_big_list(): void
    {
        if (! env('REF_PERF')) {
            $this->markTestSkipped('Opt-in: REF_PERF=1.');
        }
        $total = (int) env('REF_TOTAL', 131000);
        $t = microtime(true);
        DB::statement("INSERT INTO lideres (id, campaign_id, geographic_unit_id, nombre, cedula, municipio, tipo, is_active, fallecido, partido, referente_documento, created_at, updated_at)
            SELECT gen_random_uuid(), CASE WHEN i % 61 = 0 THEN ?::uuid ELSE ?::uuid END, ?::uuid,
                'RF '||substr(md5(i::text), 1, 10)||' '||i, 'C'||lpad(i::text, 7, '0'), 'Girón RF', 'votante', (i % 50 <> 0), (i % 97 = 0), 'RF',
                CASE WHEN i > 8000 AND i <= 38000 THEN 'C'||lpad((CASE WHEN i - 8000 <= 3200 THEN 1 + (i % 2) ELSE 3 + ((i * 31) % 7997) END)::text, 7, '0') END,
                now(), now()
            FROM generate_series(1, ?) i", [$this->otro, $this->grupo, $this->giron, $total]);
        DB::statement('ANALYZE lideres');
        fwrite(STDERR, sprintf('
[perf] %d fichas seeded in %.1fs
', $total, microtime(true) - $t));

        // Through the real routes (the grupo político scope of the list comes from the request).
        $lista = $this->actingAs($this->admin)->postJson('/reportes/personas/conteo', ['spec' => $this->spec()])->assertOk()->json('total');

        $t = microtime(true);
        $plan = $this->actingAs($this->admin)->postJson('/reportes/personas/plan-excel-referidos', ['spec' => $this->spec()])->assertOk()->json();
        $tPlan = microtime(true) - $t;
        $filas = array_column($plan['partes'], 'filas');
        fwrite(STDERR, sprintf('[perf] plan (tope 50.000): %.2fs, list %d, %d referidos inside groups, %d rows, parts %s
', $tPlan, $lista, $plan['referidos'], $plan['total'], json_encode($filas)));
        $this->assertLessThan(5, $tPlan, 'plan under 5 s');
        $this->assertSame($lista, $plan['total'], 'nobody lost or repeated: the rows are the list (no group is cut at this tope)');
        $this->assertGreaterThanOrEqual(3, count($filas));

        foreach ([1, 3] as $parte) {
            $t = microtime(true);
            $r = $this->excel($this->admin, $this->spec(), ['parte' => $parte])->assertOk();
            $r->assertHeader('X-Reporte-Filas', (string) $filas[$parte - 1]);
            $bytes = strlen($r->streamedContent());
            $seg = microtime(true) - $t;
            fwrite(STDERR, sprintf('[perf] part %d as xlsx: %.2fs, %d rows, %.1f MB, PHP peak so far %.0f MB
', $parte, $seg, $filas[$parte - 1], $bytes / 1048576, memory_get_peak_usage(true) / 1048576));
            $this->assertLessThan(60, $seg);
            DB::table('cache_locks')->delete();
            RateLimiter::clear('reportes-descarga|min|'.$this->admin->id);
        }

        // Big groups (1.600 referidos) cut by a small tope: nothing over it.
        DB::table('ajustes')->updateOrInsert(['clave' => 'reportes.excel_max_filas'], ['valor' => json_encode(1000), 'tipo' => 'int', 'created_at' => now(), 'updated_at' => now()]);
        Ajuste::olvidar();
        $t = microtime(true);
        $chico = $this->actingAs($this->admin)->postJson('/reportes/personas/plan-excel-referidos', ['spec' => $this->spec()])->assertOk()->json();
        $maximo = max(array_column($chico['partes'], 'filas'));
        fwrite(STDERR, sprintf('[perf] plan (tope 1.000): %.2fs, %d parts, max rows %d, total %d
', microtime(true) - $t, count($chico['partes']), $maximo, $chico['total']));
        $this->assertLessThanOrEqual(1000, $maximo);
        $this->assertGreaterThan($lista, $chico['total'], 'the repeated referentes of the cut groups');
    }
}
