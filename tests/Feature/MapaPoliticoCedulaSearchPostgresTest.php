<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

// Opt-in: the Mapa Político «Buscar» box with a cédula on PostgreSQL (indexes, ilike name search, ~130.000 fichas).
// Synthetic names and cédulas only.
// RUN_PGSQL_TESTS=1 DB_CONNECTION=pgsql DB_DATABASE=politica_electoral php artisan test --filter=MapaPoliticoCedulaSearchPostgresTest
class MapaPoliticoCedulaSearchPostgresTest extends TestCase
{
    use DatabaseTransactions;

    private const MUNICIPIO = 'Municipio Cedula PG';

    private string $mun;

    private string $otroMun;

    private string $otroGrupo;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        if (! env('RUN_PGSQL_TESTS') || DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Opt-in: set RUN_PGSQL_TESTS=1 and DB_CONNECTION=pgsql against a local database.');
        }

        $this->withoutVite();
        $this->mun = (string) Str::uuid();
        $this->otroMun = (string) Str::uuid();
        DB::table('geographic_units')->insert([
            ['id' => $this->mun, 'type' => 'municipality', 'canonical_name' => self::MUNICIPIO],
            ['id' => $this->otroMun, 'type' => 'municipality', 'canonical_name' => 'Otro Municipio Cedula PG'],
        ]);
        $this->otroGrupo = (string) Str::uuid();
        DB::table('campaigns')->insert([
            'id' => $this->otroGrupo, 'name' => 'Grupo Cedula PG', 'slug' => 'grupo-cedula-pg-'.Str::random(6),
            'parent_id' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->user = $this->user(Campaign::DEFAULT_ID, [$this->mun, $this->otroMun]);

        $this->ficha('Zzced Ana Prueba', '5550001234');
        $this->ficha('Zzced Bruno Prueba', '5550005678');
        $this->ficha('Zzced Corto', '555');
        $this->ficha('Zzced Inactiva', '5550009999', ['is_active' => false]);
        $this->ficha('Zzced Otro Municipio', '5550004444', ['geographic_unit_id' => $this->otroMun, 'municipio' => 'Otro Municipio Cedula PG']);
        $this->ficha('Zzced Otro Grupo', '5550007777', ['campaign_id' => $this->otroGrupo]);
    }

    private function user(string $campaignId, array $territory): User
    {
        $user = User::create([
            'name' => 'Cedula PG', 'email' => 'ced-pg-'.Str::random(8).'@test.local', 'password' => 'secret123',
            'role_id' => Role::where('code', 'R02_ADMIN_FUNCIONAL')->value('id'),
            'territory_scope' => $territory, 'permissions' => ['view.votantes', 'view.mapa'],
        ]);
        $user->forceFill(['campaign_id' => $campaignId])->save();

        return $user;
    }

    private function ficha(string $nombre, ?string $cedula, array $extra = []): string
    {
        $id = (string) Str::uuid();
        DB::table('lideres')->insert([
            'id' => $id, 'campaign_id' => Campaign::DEFAULT_ID, 'geographic_unit_id' => $this->mun, 'nombre' => $nombre,
            'municipio' => self::MUNICIPIO, 'tipo' => 'directorio', 'cargo' => 'Coordinador', 'cedula' => $cedula,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(), ...$extra,
        ]);

        return $id;
    }

    private function props(User $user, string $query): array
    {
        return $this->actingAs($user)->get('/mapa-politico?'.$query)->assertOk()->viewData('page')['props'];
    }

    private function names(string $query, ?User $user = null): array
    {
        $names = array_column($this->props($user ?? $this->user, $query)['data'], 'nombre');
        sort($names);

        return $names;
    }

    public function test_cedula_exact_with_dots_and_by_prefix(): void
    {
        $this->assertSame(['Zzced Ana Prueba'], $this->names('tipo=lideres&search=5550001234'));
        $this->assertSame(['Zzced Ana Prueba'], $this->names('tipo=lideres&search=5.550.001.234'));
        $this->assertSame(['Zzced Ana Prueba', 'Zzced Bruno Prueba', 'Zzced Otro Municipio'], $this->names('tipo=lideres&search=555000'));
        $this->assertSame(['Zzced Corto'], $this->names('tipo=lideres&search=555'));
        $this->assertSame([], $this->names('tipo=lideres&search=55500'));
        $this->assertSame([], $this->names('tipo=lideres&search=0001234'));
    }

    public function test_group_estado_and_territory_are_respected(): void
    {
        $this->assertSame([], $this->names('tipo=lideres&search=5550007777'));
        $this->assertSame([], $this->names('tipo=lideres&search=5550009999'));
        $this->assertSame(['Zzced Inactiva'], $this->names('tipo=lideres&estado=inactivos&search=5550009999'));

        $soloMun = $this->user(Campaign::DEFAULT_ID, [$this->mun]);
        $this->assertSame([], $this->names('tipo=lideres&search=5550004444', $soloMun));
        $this->assertSame(['Zzced Ana Prueba', 'Zzced Bruno Prueba'], $this->names('tipo=lideres&search=555000', $soloMun));

        $otro = $this->user($this->otroGrupo, [$this->mun]);
        $this->assertSame([], $this->names('tipo=lideres&search=5550001234', $otro));
        $this->assertSame(['Zzced Otro Grupo'], $this->names('tipo=lideres&search=5550007777', $otro));
    }

    public function test_the_name_search_is_unchanged(): void
    {
        $this->assertSame(['Zzced Ana Prueba', 'Zzced Bruno Prueba'], $this->names('tipo=lideres&search=PRUEBA'));
        $this->assertSame(['Zzced Ana Prueba'], $this->names('tipo=lideres&search=zzced+ana'));
        // Letters and digits together are a name search, as before.
        $this->assertSame([], $this->names('tipo=lideres&search=Ana+5550001234'));
    }

    public function test_a_candidate_comes_through_the_own_ficha_with_that_cedula(): void
    {
        $contestId = (string) Str::uuid();
        DB::table('contests')->insert([
            'id' => $contestId, 'name' => 'Alcaldía cédula', 'electoral_event_id' => DB::table('contests')->whereNotNull('electoral_event_id')->value('electoral_event_id'),
            'office_id' => DB::table('offices')->where('name', 'Alcaldía')->value('id'), 'geographic_unit_id' => $this->mun,
        ]);
        $personId = (string) Str::uuid();
        DB::table('persons')->insert(['id' => $personId, 'first_name' => 'Zzced', 'last_name' => 'Ana',
            'full_name' => 'Zzced Ana Prueba', 'normalized_name' => 'zzced ana prueba']);
        DB::table('candidacies')->insert(['id' => (string) Str::uuid(), 'person_id' => $personId, 'contest_id' => $contestId, 'outcome' => 'elected']);

        $rows = $this->props($this->user, 'tipo=alcaldia,lideres&search=5.550.001.234')['data'];

        $this->assertCount(1, $rows);
        $this->assertSame('Zzced Ana Prueba', $rows[0]['nombre']);
        $this->assertSame('Alcaldía, Líderes', $rows[0]['tipo_registro']);
        $this->assertSame('5550001234', $rows[0]['cedula']);
        // Without that ficha (another cédula) the candidate is not listed by the digits.
        $this->assertSame([], $this->names('tipo=alcaldia&search=5550001235'));
    }

    // ~130.000 fichas: the exact cédula, a 6-digit prefix that matches 10.000 of them and a 3-digit search.
    public function test_a_cedula_search_over_130000_fichas_stays_fast(): void
    {
        foreach (array_chunk(range(0, 129_999), 2000) as $chunk) {
            DB::table('lideres')->insert(array_map(fn ($i) => [
                'id' => (string) Str::uuid(), 'campaign_id' => Campaign::DEFAULT_ID, 'geographic_unit_id' => $this->mun,
                'nombre' => sprintf('Zzced Masivo %06d', $i), 'municipio' => self::MUNICIPIO, 'tipo' => $i % 3 ? 'votante' : 'directorio',
                'cedula' => sprintf('77%08d', $i), 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ], $chunk));
        }
        DB::statement('ANALYZE lideres');

        $timings = [];
        foreach (['7700123456' => 1, '7.700.123.456' => 1, '770012' => null, '770' => 0] as $search => $expected) {
            $this->props($this->user, 'search='.urlencode($search)); // warm-up (caches, plans)
            $start = hrtime(true);
            $props = $this->props($this->user, 'search='.urlencode($search));
            $timings[$search] = (hrtime(true) - $start) / 1e6;

            $masivo = array_filter($props['data'], fn ($r) => str_starts_with($r['nombre'], 'Zzced Masivo'));
            if ($expected !== null) {
                $this->assertCount($expected, $masivo, $search);
            } else {
                // 10.000 matches: capped sections with their real total, never the whole table.
                $total = count($masivo) + array_sum(array_map(fn ($p) => $p['total'] - $p['loaded'], $props['sectionPaging']));
                $this->assertSame(10_000, $total);
            }
        }
        fwrite(STDERR, 'Tiempos búsqueda por cédula (ms): '.json_encode(array_map(fn ($t) => round($t), $timings))."\n");
        foreach ($timings as $search => $ms) {
            $this->assertLessThan(1500, $ms, "search={$search}");
        }
    }
}
