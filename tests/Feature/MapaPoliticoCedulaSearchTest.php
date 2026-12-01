<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsEventosScenario;
use Tests\TestCase;

// The Mapa Político «Buscar» box with a cédula: only digits (dots, spaces and dashes ignored) search the cédula, exact
// or by prefix from 6 digits; the candidates are found through the own ficha they unify with. Campaigns: CD (root)
// sees its subcampaign X; Y is independent. Synthetic cédulas only. SQLite (the name search uses ilike: see
// MapaPoliticoCedulaSearchPostgresTest).
class MapaPoliticoCedulaSearchTest extends TestCase
{
    use BuildsEventosScenario;

    private const PERMS = ['view.mapa', 'view.votantes'];

    private User $cd;

    private User $y;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpEventos();
        $this->addMapaVotantesTables();

        $this->cd = $this->eventUser(Campaign::DEFAULT_ID, self::PERMS);
        $this->y = $this->eventUser($this->campY, self::PERMS);

        $this->lider(Campaign::DEFAULT_ID, 'Ana Prueba Cedula', '9990001234');
        $this->lider(Campaign::DEFAULT_ID, 'Bruno Prueba Cedula', '9990005678');
        $this->lider(Campaign::DEFAULT_ID, 'Corto Prueba', '777');
        $this->lider(Campaign::DEFAULT_ID, 'Largo Prueba', '7770001111');
        $this->lider(Campaign::DEFAULT_ID, 'Ines Inactiva', '9990009999', ['is_active' => false]);
        $this->lider(Campaign::DEFAULT_ID, 'Luz Lebrija', '9990004444', ['geographic_unit_id' => $this->lebrija, 'municipio' => 'Lebrija']);
        $this->lider($this->campY, 'Yolanda Otro Grupo', '8880001234');
    }

    private function names(User $user, string $query): array
    {
        $props = $this->actingAs($user)->get('/mapa-politico?'.$query)->assertOk()->viewData('page')['props'];
        $names = array_column($props['data'], 'nombre');
        sort($names);

        return $names;
    }

    public function test_the_exact_cedula_finds_the_ficha_with_or_without_dots_spaces_and_dashes(): void
    {
        foreach (['9990001234', '9.990.001.234', ' 999 000 1234 ', '999-000-1234'] as $search) {
            $this->assertSame(['Ana Prueba Cedula'], $this->names($this->cd, 'tipo=lideres&search='.urlencode($search)), $search);
        }
    }

    public function test_six_digits_or_more_also_match_the_cedulas_starting_with_them(): void
    {
        $this->assertSame(['Ana Prueba Cedula', 'Bruno Prueba Cedula', 'Luz Lebrija'], $this->names($this->cd, 'tipo=lideres&search=999000'));
        // Never in the middle of a cédula.
        $this->assertSame([], $this->names($this->cd, 'tipo=lideres&search=0001234'));
    }

    public function test_fewer_than_six_digits_match_only_the_exact_cedula(): void
    {
        $this->assertSame(['Corto Prueba'], $this->names($this->cd, 'tipo=lideres&search=777'));
        $this->assertSame([], $this->names($this->cd, 'tipo=lideres&search=99900'));
    }

    public function test_a_cedula_of_another_group_finds_nothing(): void
    {
        $this->assertSame([], $this->names($this->cd, 'tipo=lideres&search=8880001234'));
        $this->assertSame([], $this->names($this->y, 'tipo=lideres&search=9990001234'));
        $this->assertSame(['Yolanda Otro Grupo'], $this->names($this->y, 'tipo=lideres&search=8880001234'));
    }

    public function test_an_inactive_ficha_is_found_only_with_estado_inactivos(): void
    {
        $this->assertSame([], $this->names($this->cd, 'tipo=lideres&search=9990009999'));
        $this->assertSame(['Ines Inactiva'], $this->names($this->cd, 'tipo=lideres&estado=inactivos&search=9990009999'));
        $this->assertSame(['Ines Inactiva'], $this->names($this->cd, 'tipo=lideres&estado=todos&search=9990009999'));
    }

    public function test_a_ficha_outside_the_users_territory_is_not_found(): void
    {
        $giron = $this->eventUser(Campaign::DEFAULT_ID, self::PERMS, territory: [$this->giron]);

        $this->assertSame([], $this->names($giron, 'tipo=lideres&search=9990004444'));
        $this->assertSame(['Ana Prueba Cedula', 'Bruno Prueba Cedula'], $this->names($giron, 'tipo=lideres&search=999000'));
        // Nor through a municipio filter of another place.
        $this->assertSame([], $this->names($this->cd, "tipo=lideres&municipio={$this->giron}&search=9990004444"));
    }

    public function test_a_candidate_is_found_through_the_own_ficha_with_that_cedula(): void
    {
        $alcaldia = (string) Str::uuid();
        DB::table('offices')->insert(['id' => $alcaldia, 'name' => 'Alcaldía']);
        $event = (string) Str::uuid();
        DB::table('electoral_events')->insert(['id' => $event, 'name' => 'Locales', 'election_date' => '2023-10-29']);
        $candidate = function (string $name, string $geo) use ($alcaldia, $event): void {
            $contest = (string) Str::uuid();
            DB::table('contests')->insert(['id' => $contest, 'electoral_event_id' => $event, 'office_id' => $alcaldia, 'geographic_unit_id' => $geo, 'name' => 'Alcaldía']);
            $person = (string) Str::uuid();
            DB::table('persons')->insert(['id' => $person, 'full_name' => $name]);
            DB::table('candidacies')->insert(['id' => (string) Str::uuid(), 'person_id' => $person, 'contest_id' => $contest, 'outcome' => 'elected']);
        };
        $candidate('Ana Prueba Cedula', $this->giron);
        // A namesake candidate somewhere else is another person.
        $candidate('Ana Prueba Cedula', $this->velez);

        $props = $this->actingAs($this->cd)->get('/mapa-politico?tipo=alcaldia,lideres&search=9.990.001.234')->assertOk()->viewData('page')['props'];

        $this->assertCount(1, $props['data']);
        $row = $props['data'][0];
        $this->assertSame('Ana Prueba Cedula', $row['nombre']);
        $this->assertSame('Girón', $row['municipio']);
        $this->assertStringContainsString('Alcaldía', $row['tipo_registro']);
        $this->assertStringContainsString('Líderes', $row['tipo_registro']);
        $this->assertSame('9990001234', $row['cedula']);

        // Another group's cédula does not lead to the candidate either.
        $this->assertSame([], $this->names($this->y, 'tipo=alcaldia,lideres&search=9990001234'));
    }

    public function test_the_ver_mas_pages_apply_the_cedula_search(): void
    {
        $this->actingAs($this->cd)->getJson('/mapa-politico/seccion?seccion=lideres&offset=0&tipo=lideres&search=9.990.001.234')
            ->assertOk()->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.nombre', 'Ana Prueba Cedula');
    }
}
