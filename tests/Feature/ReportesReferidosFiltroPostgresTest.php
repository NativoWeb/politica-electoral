<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\Reportes\Fuentes\AsistenciasFuente;
use App\Services\Reportes\Fuentes\PersonasFuente;
use App\Services\Reportes\ReporteService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

// Filter «Cantidad de personas referidas» on the real schema (docs/reportes.md). Same rules as ReportesReferidosFiltroTest,
// plus the cost on a list as big as production's. Synthetic fixtures in their own grupo político, rolled back.
// RUN_PGSQL_TESTS=1 DB_CONNECTION=pgsql DB_DATABASE=politica_electoral php artisan test --filter=ReportesReferidosFiltroPostgresTest
// REF_PERF=1 adds the volume test (131.000 fichas, ~27.000 referidos, ~8.000 referentes) and prints the EXPLAIN ANALYZE.
//
// Why it is cheap (the 2026-12-28 incident was a correlated CAST + OFFSET): the filter is ONE aggregation, the derived
//   (select campaign_id, referente_documento, count(*) n from lideres r where r.is_active and referente_documento <> ''
//    [and territory] group by 1, 2) rfc
// joined to lideres by (campaign_id, cedula): a HashAggregate over the ~27.000 fichas that have a referente, hashed
// once, probed once per ficha of the list (Hash Join; Seq Scan of lideres for the list itself). No index is needed for
// that shape: 131.000 rows are read once. There is no per-row subquery and no CAST on a column; the page uses
// LIMIT/OFFSET only over the list (50 rows by page), as before. The expected plan of the count is
//   Aggregate -> Hash Join (rfc.campaign_id = l.campaign_id and rfc.referente_documento = l.cedula)
//        -> Seq Scan lideres l / Hash -> HashAggregate (Group Key: campaign_id, referente_documento) -> Seq Scan lideres r (Filter: is_active ...)
// Whoever runs it with REF_PERF=1 reads the real one in the [perf] lines.
class ReportesReferidosFiltroPostgresTest extends TestCase
{
    use DatabaseTransactions;

    private string $grupo;

    private string $otro;

    private string $giron;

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

        $this->grupo = $this->campaign('Grupo RFF');
        $this->otro = $this->campaign('Otro RFF');
        $prov = $this->geo('province', 'Provincia RFF');
        $this->giron = $this->geo('municipality', 'Girón RFF', $prov);
        $user = User::create(['name' => 'Usuaria '.Str::random(4), 'email' => 'rff-'.Str::random(8).'@test.local', 'password' => 'secret123',
            'role_id' => Role::where('code', 'R02_ADMIN_FUNCIONAL')->value('id'), 'territory_scope' => null,
            'permissions' => ['view.reportes', 'view.votantes', 'export.datos_personales']]);
        $user->forceFill(['campaign_id' => $this->grupo])->save();
        $this->admin = $user;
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

    private function spec(array $filtros = [], array $extra = []): array
    {
        return array_merge(['v' => 1, 'fuente' => 'personas', 'filtros' => $filtros, 'columnas' => ['nombre', 'referidos'], 'orden' => ['campo' => 'nombre', 'dir' => 'asc'], 'busqueda' => ''], $extra);
    }

    private function rango(?int $desde, ?int $hasta = null): array
    {
        return ['referidos' => ['desde' => $desde, 'hasta' => $hasta]];
    }

    private function conteo(array $filtros): int
    {
        return $this->actingAs($this->admin)->postJson('/reportes/personas/conteo', ['spec' => $this->spec($filtros)])->assertOk()->json('total');
    }

    // The independent oracle: a correlated count per ficha (slow on purpose, only for the check), with the rules of the
    // column: the list is the active, not deceased fichas of the grupo; a referido is an active ficha of the same grupo.
    private function esperados(?int $desde, ?int $hasta): array
    {
        $rows = DB::select('SELECT l.nombre, l.id FROM lideres l WHERE l.campaign_id = ? AND l.is_active AND NOT l.fallecido
            AND (SELECT count(*) FROM lideres r WHERE r.campaign_id = l.campaign_id AND r.referente_documento = l.cedula AND r.is_active) BETWEEN ? AND ?
            ORDER BY l.nombre, l.id', [$this->grupo, $desde ?? 0, $hasta ?? 1000000]);

        return array_map(fn ($r) => $r->nombre, $rows);
    }

    private function fila(string $nombre, string $cedula, ?string $referente = null, array $extra = []): array
    {
        return array_merge([
            'id' => (string) Str::uuid(), 'campaign_id' => $this->grupo, 'geographic_unit_id' => $this->giron, 'nombre' => $nombre,
            'cedula' => $cedula, 'municipio' => 'Girón RFF', 'tipo' => 'votante', 'is_active' => true, 'partido' => 'RFF',
            'referente_documento' => $referente, 'fallecido' => false, 'autoriza_datos' => false, 'created_at' => now(), 'updated_at' => now(),
        ], $extra);
    }

    public function test_the_rules_on_the_real_schema(): void
    {
        $filas = [];
        foreach ([['RFF Ref 00', 0], ['RFF Ref 03', 3], ['RFF Ref 10', 10], ['RFF Ref 11', 11]] as $i => [$nombre, $n]) {
            $filas[] = $this->fila($nombre, "RFF{$i}");
            for ($k = 1; $k <= $n; $k++) {
                $filas[] = $this->fila("{$nombre} hijo {$k}", "RFF{$i}-{$k}", "RFF{$i}");
            }
        }
        $filas[] = $this->fila('RFF Ref 03 inactivo', 'RFF1-x', 'RFF1', ['is_active' => false]);
        $filas[] = $this->fila('RFF Ref 03 otro grupo', 'RFF1-y', 'RFF1', ['campaign_id' => $this->otro]);
        DB::table('lideres')->insert($filas);

        $solo = fn (array $n) => array_values(array_filter($n, fn ($x) => str_starts_with($x, 'RFF Ref') && ! str_contains($x, ' hijo ') && ! str_contains($x, 'inactivo') && ! str_contains($x, 'otro grupo')));
        foreach ([
            [10, null, ['RFF Ref 10', 'RFF Ref 11']],
            [3, 10, ['RFF Ref 03', 'RFF Ref 10']],
            [null, 0, ['RFF Ref 00']],
            [0, null, ['RFF Ref 00', 'RFF Ref 03', 'RFF Ref 10', 'RFF Ref 11']],
        ] as [$d, $h, $quienes]) {
            $lista = $this->actingAs($this->admin)->postJson('/reportes/personas/lista', ['spec' => $this->spec($this->rango($d, $h))])->assertOk();
            $nombres = array_column(array_column($lista->json('filas'), 'celdas'), 'nombre');
            $this->assertEqualsCanonicalizing($quienes, $solo($nombres), "desde={$d} hasta={$h}");
            $this->assertSame(count($this->esperados($d, $h)), $lista->json('total'), 'the same as the independent count');
            $this->assertSame($lista->json('total'), $this->conteo($this->rango($d, $h)));
        }
        // The checkbox untouched and combined (AND): at least one and at most 3 = «Ref 03».
        $this->assertSame(1, $this->conteo($this->rango(null, 3) + ['tiene_referidos' => true]));
    }

    public function test_the_cost_on_a_list_as_big_as_production(): void
    {
        if (! env('REF_PERF')) {
            $this->markTestSkipped('Opt-in: REF_PERF=1.');
        }
        $total = (int) env('REF_TOTAL', 131000);
        $t = microtime(true);
        // Fichas 1..8.000 are the referentes; 8.001..35.000 (27.000) have one: every 9th goes to one of 300 «heavy»
        // referentes (10 each), the rest are spread over the other ~7.700 (3 or 4 each). Some are inactive, deceased
        // or of another grupo, so the counts are not round.
        DB::statement("INSERT INTO lideres (id, campaign_id, geographic_unit_id, nombre, cedula, municipio, tipo, is_active, fallecido, partido, referente_documento, created_at, updated_at)
            SELECT gen_random_uuid(), CASE WHEN i % 61 = 0 THEN ?::uuid ELSE ?::uuid END, ?::uuid,
                'RFF '||substr(md5(i::text), 1, 10)||' '||i, 'C'||lpad(i::text, 7, '0'), 'Girón RFF', 'votante', (i % 50 <> 0), (i % 97 = 0), 'RFF',
                CASE WHEN i > 8000 AND i <= 35000 THEN 'C'||lpad((CASE WHEN i % 9 = 0 THEN 1 + ((i / 9) % 300) ELSE 301 + ((i * 31) % 7700) END)::text, 7, '0') END,
                now(), now()
            FROM generate_series(1, ?) i", [$this->otro, $this->grupo, $this->giron, $total]);
        DB::statement('ANALYZE lideres');
        fwrite(STDERR, sprintf("\n[perf] %d fichas seeded in %.1fs\n", $total, microtime(true) - $t));

        $consultas = [];
        DB::listen(function ($q) use (&$consultas) {
            $consultas[] = $q;
        });

        $base = $this->conteo([]);
        $t = microtime(true);
        $n10 = $this->conteo($this->rango(10));
        $tConteo = microtime(true) - $t;
        $t = microtime(true);
        $pagina = $this->actingAs($this->admin)->postJson('/reportes/personas/lista', ['spec' => $this->spec($this->rango(10))])->assertOk();
        $tPagina = microtime(true) - $t;
        $t = microtime(true);
        $n0 = $this->conteo($this->rango(null, 0));
        $tCero = microtime(true) - $t;
        fwrite(STDERR, sprintf("[perf] list %d; desde=10: %d in %.2fs (count) and %.2fs (page 1); hasta=0: %d in %.2fs\n", $base, $n10, $tConteo, $tPagina, $n0, $tCero));
        $this->assertLessThan(3, $tConteo, 'live count under 3 s');
        $this->assertLessThan(3, $tPagina, 'page under 3 s');
        $this->assertLessThan(3, $tCero, 'count of «sin referidos» under 3 s');
        $this->assertGreaterThan(100, $n10, 'the heavy referentes are there');

        // Same numbers as the independent query, and the same first page.
        $this->assertSame($n10, $pagina->json('total'));
        $this->assertSame(count($this->esperados(10, null)), $n10);
        $this->assertSame(array_slice($this->esperados(10, null), 0, ReporteService::POR_PAGINA), array_column(array_column($pagina->json('filas'), 'celdas'), 'nombre'));
        $this->assertSame(count($this->esperados(null, 0)), $n0);
        $this->assertSame($base, $n0 + count($this->esperados(1, null)), 'with and without referidos make the whole list');

        // The plan of the count with the filter, for whoever reads the output.
        foreach ($consultas as $q) {
            if (str_contains($q->sql, 'rfc') && str_starts_with($q->sql, 'select count(*)')) {
                $plan = DB::select('EXPLAIN (ANALYZE, BUFFERS) '.$q->sql, $q->bindings);
                fwrite(STDERR, "[perf] EXPLAIN ANALYZE of the count:\n".implode("\n", array_map(fn ($r) => current((array) $r), $plan))."\n");
                break;
            }
        }

        // With the referidos in the Excel: the plan of the groups takes the same filtered list.
        $t = microtime(true);
        $plan = $this->actingAs($this->admin)->postJson('/reportes/personas/plan-excel-referidos', ['spec' => $this->spec($this->rango(10))])->assertOk()->json();
        fwrite(STDERR, sprintf("[perf] plan with referidos (desde=10): %.2fs, %d rows, %d referidos inside the groups\n", microtime(true) - $t, $plan['total'], $plan['referidos']));
        $this->assertSame($n10 + $plan['referidos'], $plan['total']);
    }
}
