<?php

namespace Tests\Feature;

use App\Http\Controllers\VotanteController;
use App\Models\Campaign;
use App\Models\Role;
use App\Models\User;
use App\Support\AlcancePolitico;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

// Opt-in: alcance político (docs/alcance-politico.md) on PostgreSQL: the real schema and index, ILIKE searches, parity of
// Votantes and Reportes, the packages that must stay by origin and the plan of the query with 128.000 fichas.
// RUN_PGSQL_TESTS=1 DB_CONNECTION=pgsql DB_DATABASE=politica_electoral php artisan test --filter=AlcancePoliticoPostgresTest
// Everything is rolled back by DatabaseTransactions (the synthetic fichas too).
class AlcancePoliticoPostgresTest extends TestCase
{
    use DatabaseTransactions;

    private string $flor;

    private string $pied;

    private string $buc;

    private string $barr;

    private string $campY;

    private string $L;

    private string $M;

    private string $N;

    private string $O;

    private string $P;

    private User $a;

    private User $f;

    private User $admin;

    private User $e;

    protected function setUp(): void
    {
        parent::setUp();

        if (! env('RUN_PGSQL_TESTS') || DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Opt-in: set RUN_PGSQL_TESTS=1 and DB_CONNECTION=pgsql against a local database.');
        }

        $this->withoutVite();
        $this->flor = $this->municipio('Floridablanca');
        $this->pied = $this->municipio('Piedecuesta');
        $this->buc = $this->municipio('Bucaramanga');
        $this->barr = $this->municipio('Barrancabermeja');
        $this->campY = (string) Str::uuid();
        DB::table('campaigns')->insert([
            'id' => $this->campY, 'name' => 'Zzalc Independiente', 'slug' => 'zzalc-'.Str::random(6), 'parent_id' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->L = $this->lider($this->pied, 'Zzalc Lila Alcance');
        $this->M = $this->lider($this->pied, 'Zzalc Mario Sin Alcance');
        $this->N = $this->lider($this->flor, 'Zzalc Nora Nativa');
        $this->O = $this->lider($this->buc, 'Zzalc Omar Dos Alcances');
        $this->P = $this->lider($this->pied, 'Zzalc Paola Otro Grupo', $this->campY);
        $this->mark($this->L, $this->flor);
        $this->mark($this->O, $this->flor);
        $this->mark($this->O, $this->pied);
        $this->mark($this->P, $this->flor);

        $this->a = $this->user('R09_CAMPO', [$this->flor]);
        $this->f = $this->user('R09_CAMPO', [$this->barr]);
        $this->e = $this->user('R09_CAMPO', [$this->flor], $this->campY);
        $this->admin = $this->user('R03_ADMIN_DATOS', null);
    }

    private function municipio(string $nombre): string
    {
        $id = DB::table('geographic_units')->where('type', 'municipality')->where('canonical_name', $nombre)->value('id');
        $this->assertNotNull($id, "The local database has {$nombre}.");

        return $id;
    }

    private function user(string $role, ?array $territory, ?string $campaign = null): User
    {
        $user = User::create([
            'name' => 'Alcance PG', 'email' => 'alc-pg-'.Str::random(8).'@test.local', 'password' => 'secret123',
            'role_id' => Role::where('code', $role)->value('id'), 'territory_scope' => $territory,
            'permissions' => ['view.votantes', 'view.mapa', 'write.data', 'view.reportes', 'export.datos_personales'],
        ]);
        $user->forceFill(['campaign_id' => $campaign ?? Campaign::DEFAULT_ID])->save();

        return $user->fresh();
    }

    private function lider(string $geoId, string $nombre, ?string $campaign = null): string
    {
        $id = (string) Str::uuid();
        DB::table('lideres')->insert([
            'id' => $id, 'campaign_id' => $campaign ?? Campaign::DEFAULT_ID, 'geographic_unit_id' => $geoId, 'nombre' => $nombre,
            'municipio' => DB::table('geographic_units')->where('id', $geoId)->value('canonical_name'), 'cargo' => 'Líder',
            'is_active' => true, 'cedula' => '88'.random_int(10000000, 99999999), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function mark(string $liderId, string $geoId, bool $alcance = true, ?string $origen = null): void
    {
        DB::table('lider_municipios_influencia')->insert([
            'id' => (string) Str::uuid(), 'lider_id' => $liderId, 'geographic_unit_id' => $geoId,
            'municipio_name' => DB::table('geographic_units')->where('id', $geoId)->value('canonical_name'),
            'alcance_politico' => $alcance, 'origen' => $origen, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function sorted(string ...$ids): array
    {
        sort($ids);

        return $ids;
    }

    private function votantes(User $user, string $query = ''): array
    {
        $props = [];
        $this->actingAs($user)->get('/votantes?search=Zzalc'.$query)->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$props) {
                $props = $page->toArray()['props'];
            });

        return $props;
    }

    private function ids(User $user, string $query = ''): array
    {
        return collect($this->votantes($user, $query)['votantes']['data'])->pluck('id')->sort()->values()->all();
    }

    private function reporte(User $user, array $filtros): int
    {
        $spec = ['v' => 1, 'fuente' => 'personas', 'filtros' => $filtros, 'columnas' => ['nombre'], 'orden' => [], 'busqueda' => 'Zzalc'];

        return $this->actingAs($user)->postJson('/reportes/personas/conteo', ['spec' => $spec])->assertOk()->json('total');
    }

    // ---------------------------------------------------------------- schema

    public function test_the_migration_left_the_column_and_a_valid_partial_index(): void
    {
        $columna = DB::selectOne("SELECT data_type, is_nullable, column_default FROM information_schema.columns WHERE table_name = 'lider_municipios_influencia' AND column_name = 'alcance_politico'");
        $this->assertSame('boolean', $columna->data_type);
        $this->assertSame('NO', $columna->is_nullable);
        $this->assertSame('false', $columna->column_default);
        $this->assertSame('uuid', DB::selectOne("SELECT data_type FROM information_schema.columns WHERE table_name = 'lider_municipios_influencia' AND column_name = 'created_by'")->data_type);

        $indice = DB::selectOne("SELECT i.indisvalid, pg_get_indexdef(i.indexrelid) AS def FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = 'lider_muni_alcance_geo_lider_idx'");
        $this->assertNotNull($indice, 'the partial index exists');
        $this->assertTrue($indice->indisvalid);
        $this->assertStringContainsString('(geographic_unit_id, lider_id)', $indice->def);
        $this->assertStringContainsString('WHERE alcance_politico', $indice->def);
    }

    public function test_the_agent_read_only_views_do_not_depend_on_the_table(): void
    {
        $dependen = DB::select("SELECT DISTINCT v.relname FROM pg_depend d JOIN pg_rewrite r ON r.oid = d.objid JOIN pg_class v ON v.oid = r.ev_class JOIN pg_class t ON t.oid = d.refobjid WHERE t.relname = 'lider_municipios_influencia' AND v.relkind = 'v'");
        $this->assertSame([], $dependen);
    }

    // ---------------------------------------------------------------- reading on PostgreSQL

    public function test_visibility_and_the_modes_on_postgresql(): void
    {
        $this->assertSame($this->sorted($this->N, $this->L, $this->O), $this->ids($this->a));
        $this->assertSame([$this->N], $this->ids($this->a, '&alcance=origen'));
        $this->assertSame($this->sorted($this->L, $this->O), $this->ids($this->a, '&alcance=solo'));
        $this->assertSame([], $this->ids($this->f), 'a territory without relation sees nothing');
        $this->assertSame([$this->P], $this->ids($this->e), 'another grupo sees only its own');
        $this->assertSame($this->sorted($this->N, $this->L, $this->O), $this->ids($this->admin, '&municipio=Floridablanca'));

        $props = $this->votantes($this->a);
        $this->assertSame(1, $props['counters']['total'], 'the cards stay by origin');
        $this->assertSame(2, $props['counters']['por_alcance']);
        $this->actingAs($this->a)->getJson("/votantes/{$this->L}")->assertOk()->assertJsonPath('data.via_alcance', true);
        $this->actingAs($this->f)->getJson("/votantes/{$this->L}")->assertForbidden();
        $this->actingAs($this->e)->getJson("/votantes/{$this->L}")->assertNotFound();
        $this->actingAs($this->a)->putJson("/votantes/{$this->L}", ['telefono' => '3000000000'])->assertForbidden();
    }

    public function test_reportes_and_votantes_agree(): void
    {
        $municipio = [$this->flor];
        $this->assertSame(count($this->ids($this->admin, '&municipio=Floridablanca')), $this->reporte($this->admin, ['municipio' => $municipio, 'alcance' => 'ambos']));
        $this->assertSame(count($this->ids($this->admin, '&municipio=Floridablanca&alcance=origen')), $this->reporte($this->admin, ['municipio' => $municipio]));
        $this->assertSame(count($this->ids($this->admin, '&municipio=Floridablanca&alcance=solo')), $this->reporte($this->admin, ['municipio' => $municipio, 'alcance' => 'solo']));
        $this->assertSame(count($this->ids($this->a)), $this->reporte($this->a, ['alcance' => 'ambos']));
        $this->assertSame(1, $this->reporte($this->a, []));
        $this->assertSame(1, $this->reporte($this->e, ['alcance' => 'ambos']));
        $this->assertSame(0, $this->reporte($this->f, ['alcance' => 'ambos']));
        // Two municipios with alcance at once: a ficha is one row.
        $this->assertSame(4, $this->reporte($this->admin, ['municipio' => [$this->flor, $this->pied], 'alcance' => 'ambos']));
    }

    public function test_the_offline_package_and_the_agents_stay_by_origin(): void
    {
        $offline = $this->actingAs($this->a)->getJson("/api/offline/download/{$this->flor}")->assertOk()->getContent();
        $this->assertStringContainsString($this->N, $offline);
        $this->assertStringNotContainsString($this->L, $offline);
        $this->assertStringNotContainsString($this->O, $offline);

        $request = Request::create('/votantes', 'GET', ['estado' => 'activos', 'search' => 'Zzalc']);
        $this->actingAs($this->a);
        $this->app->instance('request', $request);
        $this->assertSame([$this->N], app(VotanteController::class)->listing($request)->pluck('lideres.id')->all());
    }

    // ---------------------------------------------------------------- performance (128.000 fichas)

    private function explain(Request $request, string $modo): string
    {
        $query = app(VotanteController::class)->listing($request, true, $modo)->orderBy('nombre')->orderBy('lideres.id')->limit(20);

        return implode("\n", array_map(fn ($r) => $r->{'QUERY PLAN'}, DB::select('EXPLAIN (ANALYZE, BUFFERS) '.$query->toSql(), $query->getBindings())));
    }

    private function bestMs(Request $request, string $modo, int $times = 3): float
    {
        $best = INF;
        for ($i = 0; $i < $times; $i++) {
            $t = microtime(true);
            app(VotanteController::class)->listing($request, true, $modo)->orderBy('nombre')->orderBy('lideres.id')->limit(20)->get();
            app(VotanteController::class)->listing($request, false, $modo)->count();
            $best = min($best, (microtime(true) - $t) * 1000);
        }

        return $best;
    }

    public function test_with_128k_fichas_the_alcance_query_is_a_hashed_subplan_and_at_most_twice_the_old_time(): void
    {
        // 128.000 synthetic fichas over the 87 municipios of the database, and 500 rows of alcance.
        DB::statement(<<<'SQL'
            INSERT INTO lideres (id, nombre, municipio, tipo, campaign_id, geographic_unit_id, cargo, is_active, created_at, updated_at)
            SELECT uuid_generate_v4(), 'Zzperf Persona ' || g, m.canonical_name, 'votante', ?, m.id, 'Votante', true, now(), now()
            FROM generate_series(1, 128000) g
            JOIN (SELECT id, canonical_name, row_number() OVER (ORDER BY id) AS n FROM geographic_units WHERE type = 'municipality') m ON m.n = (g % 87) + 1
            SQL, [Campaign::DEFAULT_ID]);
        DB::statement(<<<'SQL'
            INSERT INTO lider_municipios_influencia (id, lider_id, geographic_unit_id, municipio_name, alcance_politico, created_at, updated_at)
            SELECT uuid_generate_v4(), l.id, ?, 'Floridablanca', true, now(), now()
            FROM (SELECT id FROM lideres WHERE nombre LIKE 'Zzperf%' AND geographic_unit_id <> ? ORDER BY id LIMIT 500) l
            SQL, [$this->flor, $this->flor]);
        DB::statement('ANALYZE lideres');
        DB::statement('ANALYZE lider_municipios_influencia');
        $this->assertSame(128000, DB::table('lideres')->where('nombre', 'like', 'Zzperf%')->count());

        $request = Request::create('/votantes', 'GET', ['municipio' => 'Floridablanca']);
        $this->actingAs($this->admin);
        $this->app->instance('request', $request);

        $plan = $this->explain($request, AlcancePolitico::AMBOS);
        $this->assertStringContainsString('hashed SubPlan', $plan, $plan);
        $this->assertStringNotContainsString('loops=128', $plan, 'no subplan run once per ficha');

        $base = $this->bestMs($request, AlcancePolitico::ORIGEN);
        $con = $this->bestMs($request, AlcancePolitico::AMBOS);
        fwrite(STDERR, sprintf("\n[alcance perf] base=%.1f ms con_alcance=%.1f ms ratio=%.2f\n", $base, $con, $con / max($base, 0.001)));
        $this->assertLessThanOrEqual(max($base * 2, $base + 50), $con, "base {$base} ms, with alcance {$con} ms");

        // Without alcance rows in the listed municipio the old plan and the old SQL.
        $this->assertSame(
            app(VotanteController::class)->listing(Request::create('/votantes', 'GET', ['municipio' => 'Barrancabermeja']), true, AlcancePolitico::ORIGEN)->toSql(),
            app(VotanteController::class)->listing(Request::create('/votantes', 'GET', ['municipio' => 'Barrancabermeja']), true, AlcancePolitico::AMBOS)->toSql(),
        );
    }
}
