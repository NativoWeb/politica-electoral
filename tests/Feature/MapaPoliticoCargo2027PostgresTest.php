<?php

namespace Tests\Feature;

use App\Exports\GenericExport;
use App\Models\Campaign;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

// Opt-in: the Mapa Político submenu «2027» is a link to /mapa-politico?cargo=<the four 2027 cargos>. No code was added for it: this
// proves the existing filter does what the link needs, on the real schema (the filter uses PostgreSQL's unaccent and unnest).
// RUN_PGSQL_TESTS=1 DB_CONNECTION=pgsql DB_DATABASE=politica_electoral php artisan test --filter=MapaPoliticoCargo2027PostgresTest
// Invented data (prefix «Zzc27»); everything is rolled back by DatabaseTransactions.
class MapaPoliticoCargo2027PostgresTest extends TestCase
{
    use DatabaseTransactions;

    private const CARGOS = 'Candidato Alcaldía 2027,Candidato Concejo 2027,Candidato Asamblea 2027,Candidato Directorio 2027';

    private string $mun;

    private string $otro;

    private string $campY;

    private array $f = [];

    private User $cd;

    private User $limitado;

    private User $sinMapa;

    private User $grupoY;

    protected function setUp(): void
    {
        parent::setUp();
        if (! env('RUN_PGSQL_TESTS') || DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Opt-in: set RUN_PGSQL_TESTS=1 and DB_CONNECTION=pgsql against a local database.');
        }
        $this->withoutVite();
        $this->mun = $this->unidad('Zzc27 Municipio Uno');
        $this->otro = $this->unidad('Zzc27 Municipio Dos');
        $this->campY = (string) Str::uuid();
        DB::table('campaigns')->insert(['id' => $this->campY, 'name' => 'Zzc27 Independiente', 'slug' => 'zzc27-'.Str::random(6), 'parent_id' => null,
            've_resultados_electorales' => false, 'created_at' => now(), 'updated_at' => now()]);

        // The ones that MUST appear.
        $this->f['alcaldia'] = $this->ficha('Zzc27 Alcaldia', 'Candidato Alcaldía 2027');
        $this->f['concejo'] = $this->ficha('Zzc27 Concejo', 'Candidato Concejo 2027');
        $this->f['asamblea'] = $this->ficha('Zzc27 Asamblea', 'Candidato Asamblea 2027');
        $this->f['directorio'] = $this->ficha('Zzc27 Directorio', 'Candidato Directorio 2027');
        $this->f['compuesto'] = $this->ficha('Zzc27 Compuesto', 'Líder, Candidato Alcaldía 2027, Exalcalde');
        $this->f['minusculas'] = $this->ficha('Zzc27 Minusculas', 'candidato alcaldia 2027');
        // The ones that must NOT.
        $this->f['lider'] = $this->ficha('Zzc27 Lider', 'Líder');
        $this->f['exalcalde'] = $this->ficha('Zzc27 Exalcalde', 'Exalcalde');
        $this->f['alcaldia2026'] = $this->ficha('Zzc27 Alcaldia 2026', 'Candidato Alcaldía 2026');
        $this->f['concejal'] = $this->ficha('Zzc27 Concejal', 'Concejal');
        $this->f['sinAnio'] = $this->ficha('Zzc27 Sin Anio', 'Candidato Alcaldía');
        // Out of reach: another municipio (outside the limited user's territory), and another grupo político.
        $this->f['fuera'] = $this->ficha('Zzc27 Fuera Territorio', 'Candidato Alcaldía 2027', $this->otro);
        $this->f['otroGrupo'] = $this->ficha('Zzc27 Otro Grupo', 'Candidato Alcaldía 2027', $this->mun, $this->campY);

        $this->cd = $this->user('R03_ADMIN_DATOS', null, Campaign::DEFAULT_ID);
        $this->limitado = $this->user('R09_CAMPO', [$this->mun], Campaign::DEFAULT_ID);
        $this->sinMapa = $this->user('R09_CAMPO', [$this->mun], Campaign::DEFAULT_ID, ['view.votantes']);
        $this->grupoY = $this->user('R03_ADMIN_DATOS', [$this->mun], $this->campY);
    }

    private function unidad(string $nombre): string
    {
        $id = (string) Str::uuid();
        DB::table('geographic_units')->insert(['id' => $id, 'type' => 'municipality', 'canonical_name' => $nombre]);

        return $id;
    }

    private function ficha(string $nombre, string $cargo, ?string $geo = null, string $campaign = Campaign::DEFAULT_ID): string
    {
        $geo ??= $this->mun;
        $id = (string) Str::uuid();
        DB::table('lideres')->insert([
            'id' => $id, 'campaign_id' => $campaign, 'geographic_unit_id' => $geo, 'nombre' => $nombre, 'cargo' => $cargo, 'tipo' => 'directorio',
            'municipio' => DB::table('geographic_units')->where('id', $geo)->value('canonical_name'), 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function user(string $role, ?array $territory, string $campaign, ?array $permissions = null): User
    {
        $user = User::create([
            'name' => 'Cargo 2027 PG', 'email' => 'c27-pg-'.Str::random(8).'@test.local', 'password' => 'secret123',
            'role_id' => Role::where('code', $role)->value('id'), 'territory_scope' => $territory,
            'permissions' => $permissions ?? ['view.mapa', 'view.votantes', 'write.data', 'export.datos_personales'],
        ]);
        $user->forceFill(['campaign_id' => $campaign])->save();

        return $user->fresh();
    }

    private function props(User $user, string $query): array
    {
        return $this->actingAs($user)->get('/mapa-politico?'.$query)->assertOk()->viewData('page')['props'];
    }

    private function ids(array $rows): array
    {
        return collect($rows)->pluck('id')->sort()->values()->all();
    }

    private function sorted(string ...$claves): array
    {
        $ids = array_map(fn ($c) => $this->f[$c], $claves);
        sort($ids);

        return $ids;
    }

    private function conCargos(): string
    {
        return 'cargo='.rawurlencode(self::CARGOS);
    }

    public function test_the_four_cargos_of_2027_show_exactly_those_fichas(): void
    {
        $props = $this->props($this->limitado, $this->conCargos());

        $this->assertSame($this->sorted('alcaldia', 'concejo', 'asamblea', 'directorio', 'compuesto', 'minusculas'), $this->ids($props['data']));
        // Every row is a ficha of the group (no electoral result of 2023 slips in).
        $this->assertEmpty(array_filter($props['data'], fn ($r) => ! array_key_exists('campaign_id', $r)));
    }

    public function test_the_next_page_of_a_section_and_the_export_give_the_same_fichas_as_the_table(): void
    {
        $tabla = $this->ids($this->props($this->limitado, $this->conCargos())['data']);

        $seccion = $this->actingAs($this->limitado)->getJson('/mapa-politico/seccion?seccion=lideres&offset=0&tipo=lideres&'.$this->conCargos())
            ->assertOk()->json('data');
        $this->assertSame($tabla, $this->ids($seccion), '«Ver más» uses the same filter');
        $this->assertSame([], $this->actingAs($this->limitado)->getJson('/mapa-politico/seccion?seccion=lideres&offset=1000&tipo=lideres&'.$this->conCargos())->assertOk()->json('data'));

        Excel::fake();
        $this->actingAs($this->limitado)->get('/exportar/excel?source=mapa-politico&title=Mapa&columns=nombre&'.$this->conCargos())->assertOk();
        $exportados = null;
        Excel::assertDownloaded('Mapa.xlsx', function (GenericExport $export) use (&$exportados) {
            $exportados = array_column($export->array(), 0);

            return true;
        });
        $nombres = collect($this->props($this->limitado, $this->conCargos())['data'])->pluck('nombre')->sort()->values()->all();
        $this->assertSame($nombres, collect($exportados)->sort()->values()->all());
    }

    public function test_one_cargo_alone_and_the_accents_and_case_still_match(): void
    {
        $solo = $this->props($this->limitado, 'cargo='.rawurlencode('Candidato Alcaldía 2027'));
        $this->assertSame($this->sorted('alcaldia', 'compuesto', 'minusculas'), $this->ids($solo['data']));
        $sinTilde = $this->props($this->limitado, 'cargo='.rawurlencode('CANDIDATO ALCALDIA 2027'));
        $this->assertSame($this->ids($solo['data']), $this->ids($sinTilde['data']));
    }

    public function test_without_parameters_the_map_is_what_it_was(): void
    {
        $sin = $this->props($this->limitado, '');
        $vacio = $this->props($this->limitado, 'cargo=');

        $this->assertSame($this->ids($sin['data']), $this->ids($vacio['data']), 'an empty cargo is no filter');
        $todas = array_merge(
            $this->sorted('alcaldia', 'concejo', 'asamblea', 'directorio', 'compuesto', 'minusculas', 'lider', 'exalcalde', 'alcaldia2026', 'concejal', 'sinAnio'),
        );
        $this->assertSame($todas, $this->ids($sin['data']), 'every ficha of the territory and the group, with and without the 2027 cargo');
        $this->assertArrayNotHasKey('cargo', $sin['filters']);
    }

    public function test_the_territory_the_permission_and_the_other_group_are_respected(): void
    {
        $ids = $this->ids($this->props($this->limitado, $this->conCargos())['data']);
        $this->assertNotContains($this->f['fuera'], $ids, 'outside the territory');
        $this->assertNotContains($this->f['otroGrupo'], $ids, 'another grupo político');

        // Without view.mapa the page does not render (the web sends the user to a screen they may see); the JSON of «Ver más» is a 403.
        $this->actingAs($this->sinMapa)->get('/mapa-politico?'.$this->conCargos())->assertRedirect();
        $this->actingAs($this->sinMapa)->getJson('/mapa-politico/seccion?seccion=lideres&offset=0&'.$this->conCargos())->assertForbidden();

        // Without territory the other municipio shows, the other grupo still does not.
        $admin = $this->ids($this->props($this->cd, $this->conCargos().'&tipo=lideres')['data']);
        $this->assertContains($this->f['fuera'], $admin);
        $this->assertNotContains($this->f['otroGrupo'], $admin);
    }

    public function test_a_group_without_the_electoral_results_only_sees_its_own_fichas_of_2027(): void
    {
        $this->ficha('Zzc27 Y Alcaldia', 'Candidato Alcaldía 2027', $this->mun, $this->campY);
        $this->ficha('Zzc27 Y Concejo', 'Candidato Concejo 2027', $this->mun, $this->campY);

        $props = $this->props($this->grupoY, $this->conCargos());

        $this->assertSame(['Zzc27 Otro Grupo', 'Zzc27 Y Alcaldia', 'Zzc27 Y Concejo'], collect($props['data'])->pluck('nombre')->sort()->values()->all());
        $this->assertEmpty(array_filter($props['data'], fn ($r) => ! array_key_exists('campaign_id', $r) || ($r['outcome'] ?? null) !== null), 'no row of the 2023 results');
        $this->assertSame([], $props['partyTotals'], 'no party totals either');
    }

    public function test_a_ficha_seen_only_by_alcance_politico_is_marked_as_always(): void
    {
        DB::table('lider_municipios_influencia')->insert(['id' => (string) Str::uuid(), 'lider_id' => $this->f['fuera'], 'geographic_unit_id' => $this->mun,
            'municipio_name' => 'Zzc27 Municipio Uno', 'alcance_politico' => true, 'created_at' => now(), 'updated_at' => now()]);

        $filas = collect($this->props($this->limitado, $this->conCargos())['data'])->keyBy('id');

        $this->assertTrue($filas[$this->f['fuera']]['por_alcance']);
        $this->assertSame('Zzc27 Municipio Dos', $filas[$this->f['fuera']]['municipio_origen']);
        $this->assertArrayNotHasKey('por_alcance', $filas[$this->f['alcaldia']]);
    }

    // Answer for the architect: with a cargo active, partyTotals still carries the 2023 party totals (the controller sends them
    // whenever the group sees the electoral results; only «partido» filters them).
    public function test_party_totals_ignore_the_cargo_filter(): void
    {
        $con = $this->props($this->cd, $this->conCargos())['partyTotals'];
        $sin = $this->props($this->cd, '')['partyTotals'];

        $this->assertSame($sin, $con, 'the cargo filter does not touch partyTotals');
        $this->assertNotEmpty(array_filter($con), 'and they are the electoral results of 2023 (the local database has them)');
    }

    // The cost of the filter: whereCargoIn (unnest(string_to_array(cargo))) over ~129.000 fichas, one cargo against the four of 2027.
    public function test_the_cargo_filter_over_129k_fichas(): void
    {
        DB::statement(<<<'SQL'
            INSERT INTO lideres (id, nombre, municipio, tipo, campaign_id, geographic_unit_id, cargo, is_active, created_at, updated_at)
            SELECT uuid_generate_v4(), 'Zzc27perf ' || g, 'Zzc27 Municipio Uno', 'directorio', ?, ?,
                   CASE g % 50 WHEN 0 THEN 'Candidato Alcaldía 2027' WHEN 1 THEN 'Candidato Concejo 2027' WHEN 2 THEN 'Líder, Candidato Asamblea 2027, Exalcalde'
                               WHEN 3 THEN 'Candidato Directorio 2027' WHEN 4 THEN 'Candidato Alcaldía 2026' ELSE 'Líder' END, true, now(), now()
            FROM generate_series(1, 129000) g
            SQL, [Campaign::DEFAULT_ID, $this->mun]);
        DB::statement('ANALYZE lideres');

        $medir = function (string $cargos) {
            $mejor = INF;
            for ($i = 0; $i < 3; $i++) {
                $t = microtime(true);
                $this->props($this->cd, 'tipo=lideres&municipio='.$this->mun.'&cargo='.rawurlencode($cargos));
                $mejor = min($mejor, (microtime(true) - $t) * 1000);
            }

            return $mejor;
        };
        $uno = $medir('Candidato Alcaldía 2027');
        $cuatro = $medir(self::CARGOS);
        $sql = "EXISTS (SELECT 1 FROM unnest(string_to_array(cargo, ',')) AS t(v) WHERE lower(unaccent(trim(t.v))) IN (lower(unaccent(?)),lower(unaccent(?)),lower(unaccent(?)),lower(unaccent(?))))";
        $plan = DB::select("EXPLAIN (ANALYZE) SELECT count(*) FROM lideres WHERE campaign_id = ? AND is_active AND {$sql}", [Campaign::DEFAULT_ID, ...explode(',', self::CARGOS)]);
        $tiempo = (float) preg_replace('/.*Execution Time: ([\d.]+) ms.*/s', '$1', implode("\n", array_map(fn ($r) => $r->{'QUERY PLAN'}, $plan)));

        fwrite(STDERR, sprintf("\n[cargo 2027] 129.000 fichas: pantalla con 1 cargo %.0f ms, con 4 cargos %.0f ms; solo el filtro (EXPLAIN ANALYZE, 4 cargos) %.0f ms\n", $uno, $cuatro, $tiempo));
        $this->assertLessThan(5000, $cuatro, 'the screen with the four cargos over 129.000 fichas');
    }
}
