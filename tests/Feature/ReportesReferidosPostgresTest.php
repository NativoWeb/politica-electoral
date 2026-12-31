<?php

namespace Tests\Feature;

use App\Models\Lider;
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

// Excel de personas con referidos on the real schema (the blocks are built in SQL + one walk: CTE, temporary tables, uuid casts):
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
        // Blocks: [01][02, 09, 12 by id][02][03]; the cycle 04 <-> 05 opened by the smallest id (each one twice); 06 alone.
        $this->assertCount(11, $todos);
        $this->assertEquals(['RF 01 Raiz' => 1, 'RF 02 Hijo de raiz' => 2, 'RF 03 Nieto' => 1, 'RF 04 Ciclo uno' => 2, 'RF 05 Ciclo dos' => 2,
            'RF 06 Propio' => 1, 'RF 09 Lebrija' => 1, 'RF 12 Sin autorizar' => 1], array_count_values($todos));
        $this->assertSame('RF 01 Raiz', $todos[0]);
        $i = array_keys($todos, 'RF 02 Hijo de raiz', true)[1];
        $this->assertSame('RF 03 Nieto', $todos[$i + 1], 'the block of 02 (head + its referido) follows the block of 01');

        $giron = $this->nombres($this->excel($deGiron, $this->spec())->assertOk());
        $this->assertNotContains('RF 09 Lebrija', $giron);
        $this->assertContains('RF 12 Sin autorizar', $giron);

        // The explicit filter «autoriza = sí» is the list's rule: nobody here is authorized.
        $this->assertSame([], $this->nombres($this->excel($this->admin, $this->spec(['autoriza' => 'si']))->assertOk()));

        $plan = $this->actingAs($this->admin)->postJson('/reportes/personas/plan-excel-referidos', ['spec' => $this->spec()])->assertOk();
        $this->assertSame(count($todos), $plan->json('total'));
        $this->assertSame(count($todos), $plan->json('bloques') + $plan->json('referidos'), 'every row is a head or a referido');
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

    // The oracle: the blocks of the file computed in plain PHP from the rows (independent of the SQL and of the walk of
    // PersonasFuente). $filas: [nombre => [id, cedula, referente, activo]] of ONE grupo político, the whole list being P = C.
    // Returns [[nombre, resaltada]...] in the order of the file.
    private function esperado(array $filas): array
    {
        $c = array_filter($filas, fn ($f) => $f['activo']);
        $menor = [];
        foreach ($c as $f) {
            if ($f['cedula'] !== '' && (! isset($menor[$f['cedula']]) || strcmp($f['id'], $menor[$f['cedula']]) < 0)) {
                $menor[$f['cedula']] = $f['id'];
            }
        }
        $porId = [];
        foreach ($c as $n => $f) {
            $porId[$f['id']] = $n;
        }
        $padre = [];
        foreach ($c as $f) {
            $ref = $f['referente'];
            if ($ref !== null && $ref !== '' && isset($menor[$ref]) && $menor[$ref] !== $f['id']) {
                $padre[$f['id']] = $menor[$ref];
            }
        }
        $hijos = [];
        foreach ($padre as $h => $p) {
            $hijos[$p][] = $h;
        }
        foreach ($hijos as &$lista) {
            sort($lista, SORT_STRING);
        }
        unset($lista);

        // Roots: nobody above them, or the smallest id of a cycle with nobody above it.
        $raices = [];
        $visto = [];
        foreach (array_keys($porId) as $id) {
            $ruta = [];
            $x = $id;
            while (isset($padre[$x]) && ! isset($ruta[$x])) {
                $ruta[$x] = true;
                $x = $padre[$x];
            }
            if (! isset($padre[$x])) {
                if ($x === $id) {
                    $raices[$id] = true;
                }

                continue;
            }
            // $x is inside a cycle: its members.
            $miembros = [$x];
            for ($y = $padre[$x]; $y !== $x; $y = $padre[$y]) {
                $miembros[] = $y;
            }
            sort($miembros, SORT_STRING);
            $raices[$miembros[0]] = true;
        }
        $raices = array_keys($raices);
        usort($raices, fn ($a, $b) => strcmp($porId[$a], $porId[$b]) ?: strcmp($a, $b));

        $salida = [];
        $ruta = [];
        $bloque = function (string $r) use (&$bloque, &$salida, &$ruta, $hijos, $porId) {
            $salida[] = [$porId[$r], true];
            foreach ($hijos[$r] ?? [] as $h) {
                $salida[] = [$porId[$h], false];
            }
            foreach ($hijos[$r] ?? [] as $h) {
                if (! empty($hijos[$h]) && ! isset($ruta[$h])) {
                    $ruta[$h] = true;
                    $bloque($h);
                    unset($ruta[$h]);
                }
            }
        };
        foreach ($raices as $r) {
            $ruta = [$r => true];
            $bloque($r);
        }

        return $salida;
    }

    // Random forest of 3.000 fichas (depth of a random recursive tree), cycles with tails, self-references, referentes
    // that do not exist, inactive, deceased and of another grupo: the file is exactly what the oracle says, whole and cut.
    public function test_the_blocks_match_an_independent_oracle_on_a_random_forest(): void
    {
        mt_srand(7);
        $n = 3000;
        $filas = [];
        $ced = fn (int $i) => sprintf('C%06d', $i);
        for ($i = 1; $i <= $n; $i++) {
            $ref = match (true) {
                $i <= 300 => null,
                $i > 2900 && $i <= 2940 => $ced($i % 2 === 0 ? $i - 1 : $i + 1),          // pairs A <-> B
                $i > 2940 && $i <= 2960 => $this->miembroDeTrio($i, 2941, 2960, $ced),                      // A -> B -> C -> A
                $i > 2960 && $i <= 2965 => $ced($i),                                          // names itself
                $i > 2965 => $ced(2901 + mt_rand(0, 39)),                                     // tails hanging from the pairs
                mt_rand(1, 100) <= 5 => 'NOEXISTE'.$i,
                mt_rand(1, 100) <= 5 => null,
                default => $ced(mt_rand(1, $i - 1)),
            };
            $otra = $i % 67 === 0;
            $filas[sprintf('RF %06d', $i)] = [
                'id' => (string) Str::uuid(), 'cedula' => $ced($i), 'referente' => $ref,
                'activo' => ! $otra && $i % 40 !== 0 && $i % 53 !== 0,
                'otra' => $otra, 'inactivo' => $i % 40 === 0, 'muerto' => $i % 53 === 0,
            ];
        }
        // A referente with 900 referidos: a block that fits the tope of 1.000 and is cut at 400.
        $filas['RF 000000'] = ['id' => (string) Str::uuid(), 'cedula' => 'C000000', 'referente' => null, 'activo' => true, 'otra' => false, 'inactivo' => false, 'muerto' => false];
        for ($i = 5001; $i <= 5900; $i++) {
            $filas[sprintf('RF %06d', $i)] = ['id' => (string) Str::uuid(), 'cedula' => $ced($i), 'referente' => 'C000000', 'activo' => true, 'otra' => false, 'inactivo' => false, 'muerto' => false];
        }
        $this->insertar(array_map(fn ($nombre, $f) => $this->fila($nombre, $f['cedula'], $f['referente'], [
            'id' => $f['id'], 'is_active' => ! $f['inactivo'], 'fallecido' => $f['muerto'],
        ] + ($f['otra'] ? ['campaign_id' => $this->otro] : [])), array_keys($filas), $filas));

        $esperado = array_map(fn ($x) => $x[0].($x[1] ? '*' : ''), $this->esperado($filas));
        $this->assertGreaterThan(count(array_filter($filas, fn ($f) => $f['activo'])), count($esperado), 'the oracle has repeated rows (heads of sub-blocks)');

        $this->actingAs($this->admin);
        request()->setUserResolver(fn () => $this->admin);
        [$f, $spec] = $this->preparado($this->spec(), $this->admin);
        foreach ([50000, 1000, 400] as $tope) {
            $plan = $f->planExcelReferidos($spec, $this->admin, $tope);
            $this->assertSame(count($esperado), array_sum(array_column($plan['partes'], 'filas')) - $this->repetidas($plan, $tope), "tope {$tope}: rows of the plan");
            $real = [];
            foreach ($plan['partes'] as $p) {
                $rows = iterator_to_array($f->filas($spec, $this->admin, $p['referentes'], $p['desde'], true, $p['hijos_desde'], $p['filas']), false);
                $this->assertCount($p['filas'], $rows, "tope {$tope}: the part has the rows of the plan");
                $this->assertLessThanOrEqual($tope, count($rows));
                $this->assertNotEmpty($rows[0]['_resaltar_referente'] ?? null, 'a part starts with a head');
                foreach ($rows as $r) {
                    $real[] = $r['nombre'].(empty($r['_resaltar_referente']) ? '' : '*');
                }
            }
            if ($tope >= 1000) {
                $this->assertSame($esperado, $real, "tope {$tope}: the file is the oracle's sequence");
            } else {
                // A block bigger than the tope is cut repeating its head: the referido rows are the oracle's, in order.
                $sinCabezas = fn (array $x) => array_values(array_filter($x, fn ($n) => ! str_ends_with($n, '*')));
                $this->assertSame($sinCabezas($esperado), $sinCabezas($real), "tope {$tope}: same referido rows in the same order");
            }
        }
    }

    // The referente of the i-th of the trios [desde, hasta]: each one brought by the next of its trio; a leftover has none.
    private function miembroDeTrio(int $i, int $desde, int $hasta, \Closure $ced): ?string
    {
        $base = $desde + intdiv($i - $desde, 3) * 3;

        return $base + 2 > $hasta ? null : $ced($base + ($i - $base + 1) % 3);
    }

    // Rows a plan adds because a block bigger than the tope repeats its head in each of its parts.
    private function repetidas(array $plan, int $tope): int
    {
        $repetidas = 0;
        foreach ($plan['partes'] as $i => $p) {
            if ($p['hijos_desde'] > 0) {
                $repetidas++;
            }
        }

        return $repetidas;
    }

    // Production-sized timing with deep trees, cycles, a chain of 1.000 and a group of 50.000 (opt-in: REF_PERF=1; seeded
    // by SQL inside the transaction and rolled back). Prints the times, the PHP peak memory and the slowest statements.
    public function test_the_cost_with_deep_trees_cycles_a_chain_and_a_giant_group(): void
    {
        if (! env('REF_PERF')) {
            $this->markTestSkipped('Opt-in: REF_PERF=1.');
        }
        $total = (int) env('REF_TOTAL', 131000);
        $c = fn (string $expr) => "'C'||lpad(({$expr})::text, 7, '0')";
        $t = microtime(true);
        DB::statement("INSERT INTO lideres (id, campaign_id, geographic_unit_id, nombre, cedula, municipio, tipo, is_active, fallecido, partido, referente_documento, created_at, updated_at)
            SELECT gen_random_uuid(), CASE WHEN i % 61 = 0 AND NOT (i BETWEEN 120001 AND 121000) THEN ?::uuid ELSE ?::uuid END, ?::uuid,
                'RF '||lpad(i::text, 7, '0'), {$c('i')}, 'Girón RF', 'votante', (i % 50 <> 0 OR i BETWEEN 120001 AND 121000), (i % 97 = 0 AND NOT (i BETWEEN 120001 AND 121000)), 'RF',
                CASE
                    WHEN i <= 500 THEN NULL
                    WHEN i <= 2500 THEN {$c('1 + (i * 7) % 500')}
                    WHEN i <= 6000 THEN {$c('501 + (i * 13) % 2000')}
                    WHEN i <= 8000 THEN {$c('2501 + (i * 17) % 3500')}
                    WHEN i <= 9600 THEN {$c('1')}
                    WHEN i <= 27000 THEN {$c('1 + (i * 31) % 8000')}
                    WHEN i BETWEEN 120002 AND 121000 THEN {$c('i - 1')}
                    WHEN i = 130001 THEN {$c('130002')} WHEN i = 130002 THEN {$c('130001')}
                    WHEN i = 130010 THEN {$c('130012')} WHEN i = 130011 THEN {$c('130010')} WHEN i = 130012 THEN {$c('130011')}
                    WHEN i = 130020 THEN {$c('130020')}
                END,
                now(), now()
            FROM generate_series(1, ?) i", [$this->otro, $this->grupo, $this->giron, $total]);
        DB::statement('ANALYZE lideres');
        fwrite(STDERR, sprintf("\n[perf] %d fichas seeded in %.1fs\n", $total, microtime(true) - $t));

        $this->actingAs($this->admin);
        request()->setUserResolver(fn () => $this->admin);
        $consultas = [];
        DB::listen(function ($q) use (&$consultas) {
            $consultas[] = [$q->time, substr(preg_replace('/\s+/', ' ', $q->sql), 0, 150)];
        });

        $t = microtime(true);
        $plan = $this->actingAs($this->admin)->postJson('/reportes/personas/plan-excel-referidos', ['spec' => $this->spec()])->assertOk()->json();
        $tPlan = microtime(true) - $t;
        $filas = array_column($plan['partes'], 'filas');
        fwrite(STDERR, sprintf("[perf] plan (tope 50.000): %.2fs, %d roots, %d blocks, %d referido rows, %d rows, parts %s, peak %.0f MB\n",
            $tPlan, $plan['principales'], $plan['bloques'], $plan['referidos'], $plan['total'], json_encode($filas), memory_get_peak_usage(true) / 1048576));
        usort($consultas, fn ($a, $b) => $b[0] <=> $a[0]);
        foreach (array_slice($consultas, 0, 6) as [$ms, $sql]) {
            fwrite(STDERR, sprintf("[perf]   %8.0f ms  %s\n", $ms, $sql));
        }
        $this->assertLessThan(5, $tPlan, 'plan under 5 s');
        $this->assertGreaterThanOrEqual(3, count($filas));
        $this->assertSame($plan['total'], array_sum($filas));
        $this->assertGreaterThan($plan['principales'], $plan['bloques'], 'there are sub-blocks');

        $tiempos = [];
        foreach ([1, count($filas)] as $parte) {
            $consultas = [];
            $t = microtime(true);
            $r = $this->excel($this->admin, $this->spec(), ['parte' => $parte])->assertOk();
            $r->assertHeader('X-Reporte-Filas', (string) $filas[$parte - 1]);
            $bytes = strlen($r->streamedContent());
            $seg = microtime(true) - $t;
            $tiempos[$parte] = $seg;
            usort($consultas, fn ($a, $b) => $b[0] <=> $a[0]);
            fwrite(STDERR, sprintf("[perf] part %d as xlsx: %.2fs, %d rows, %.1f MB, PHP peak so far %.0f MB, %d statements, slowest %.0f ms\n",
                $parte, $seg, $filas[$parte - 1], $bytes / 1048576, memory_get_peak_usage(true) / 1048576, count($consultas), $consultas[0][0] ?? 0));
            $this->assertLessThan(60, $seg);
            DB::table('cache_locks')->delete();
            RateLimiter::clear('reportes-descarga|min|'.$this->admin->id);
        }

        // The slowest statements of one plan, with EXPLAIN of the two that read a part.
        $f = app(ReporteService::class)->preparar('personas', $this->spec(), $this->admin, true);
        [$fuente, $spec] = $f;
        $preparar = new \ReflectionMethod($fuente, 'prepararReferidos');
        $t = microtime(true);
        $tablas = $preparar->invoke($fuente, $spec, $this->admin);
        fwrite(STDERR, sprintf("[perf] tables built in %.2fs\n", microtime(true) - $t));
        try {
            $sobre = new \ReflectionMethod($fuente, 'filasSobre');
            $medio = (int) (DB::table($tablas['k'])->count() / 2);
            $rango = [$medio, $medio + 200];
            $cabezas = $sobre->invoke($fuente, Lider::query()->join("{$tablas['k']} as b", 'b.id', '=', 'lideres.id'), $spec, $this->admin)
                ->addSelect('b.ord as bloque_ord')->whereBetween('b.ord', $rango)->reorder()->orderBy('b.ord');
            $hijos = $sobre->invoke($fuente, Lider::query()->join("{$tablas['g']} as e", 'e.hid', '=', 'lideres.id')
                ->join("{$tablas['k']} as b", 'b.id', '=', 'e.pid'), $spec, $this->admin)
                ->addSelect('b.ord as bloque_ord')->whereBetween('b.ord', $rango)->reorder()->orderBy('b.ord')->orderBy('lideres.id');
            foreach (['heads' => $cabezas, 'referidos' => $hijos] as $nombre => $q) {
                $lineas = array_map(fn ($l) => array_values((array) $l)[0], DB::select('EXPLAIN (ANALYZE, COSTS OFF, TIMING OFF) '.$q->toSql(), $q->getBindings()));
                fwrite(STDERR, "[perf] EXPLAIN {$nombre} of 200 blocks:\n    ".implode("\n    ", array_slice($lineas, 0, 14))."\n");
            }
        } finally {
            (new \ReflectionMethod($fuente, 'soltarReferidos'))->invoke($fuente, $tablas);
        }

        // A chain of 1.000 (names «RF 0120001»...): the list is the chain, the walk is 1.000 sub-blocks deep.
        $t = microtime(true);
        $cadena = $this->actingAs($this->admin)->postJson('/reportes/personas/plan-excel-referidos', ['spec' => $this->spec([], ['busqueda' => 'RF 012'])])->assertOk()->json();
        fwrite(STDERR, sprintf("[perf] chain of ~1.000: plan %.2fs, %d roots, %d blocks, %d rows\n", microtime(true) - $t, $cadena['principales'], $cadena['bloques'], $cadena['total']));
        $this->assertGreaterThanOrEqual(999, $cadena['bloques']);

        // One referente with 50.000 referidos: a block that alone is over the tope is cut in parts of at most 50.000.
        DB::statement("INSERT INTO lideres (id, campaign_id, geographic_unit_id, nombre, cedula, municipio, tipo, is_active, fallecido, partido, referente_documento, created_at, updated_at)
            SELECT gen_random_uuid(), ?::uuid, ?::uuid, 'GG '||lpad(i::text, 7, '0'), 'G'||lpad(i::text, 7, '0'), 'Girón RF', 'votante', true, false, 'RF',
                'C0000003', now(), now() FROM generate_series(1, 50000) i", [$this->grupo, $this->giron]);
        DB::statement('ANALYZE lideres');
        RateLimiter::clear('reportes-plan|'.$this->admin->id);
        $t = microtime(true);
        $gigante = $this->actingAs($this->admin)->postJson('/reportes/personas/plan-excel-referidos', ['spec' => $this->spec([], ['busqueda' => 'RF 0000003'])])->assertOk()->json();
        $tGig = microtime(true) - $t;
        $this->assertLessThan(5, $tGig);
        $this->assertSame(array_sum(array_column($gigante['partes'], 'filas')), $gigante['total']);
        $this->assertLessThanOrEqual(50000, max(array_column($gigante['partes'], 'filas')));
        $parte = $this->excel($this->admin, $this->spec([], ['busqueda' => 'RF 0000003']), ['parte' => 1])->assertOk();
        $parte->assertHeader('X-Reporte-Filas', (string) $gigante['partes'][0]['filas']);
        fwrite(STDERR, sprintf("[perf] giant group (50.000+ referidos): plan %.2fs, parts %s, part 1 in %.2fs, PHP peak %.0f MB\n",
            $tGig, json_encode(array_column($gigante['partes'], 'filas')), microtime(true) - $t - $tGig, memory_get_peak_usage(true) / 1048576));
    }
}
