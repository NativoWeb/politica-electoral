<?php

namespace Tests\Feature;

use App\Http\Controllers\MapaPoliticoController;
use App\Models\Campaign;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

// Opt-in: the Inertia prop resumen2027 of /mapa-politico (the «cupos 2027» card) on the real schema.
// RUN_PGSQL_TESTS=1 DB_CONNECTION=pgsql DB_DATABASE=politica_electoral php artisan test --filter=MapaPoliticoCuposPostgresTest
// Invented data (prefix «Zzcp»), with an invented territorial event dated in the future so it is «the most recent»; DatabaseTransactions rolls back.
class MapaPoliticoCuposPostgresTest extends TestCase
{
    use DatabaseTransactions;

    private const CARGOS = 'Candidato Alcaldía 2027,Candidato Concejo 2027,Candidato Asamblea 2027,Candidato Edil 2027,Candidato Directorio 2027';

    private string $a;

    private string $b;

    private User $cd;

    private User $limitado;

    private User $sinMapa;

    protected function setUp(): void
    {
        parent::setUp();
        if (! env('RUN_PGSQL_TESTS') || DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Opt-in: set RUN_PGSQL_TESTS=1 and DB_CONNECTION=pgsql against a local database.');
        }
        $this->withoutVite();
        Cache::flush();
        $this->a = $this->unidad('Zzcp Municipio A');
        $this->b = $this->unidad('Zzcp Municipio B');

        $evento = (string) Str::uuid();
        DB::table('electoral_events')->insert(['id' => $evento, 'name' => 'Zzcp Elecciones territoriales', 'election_date' => '2090-10-29', 'event_type' => 'territorial']);
        $concejo = DB::table('corporations')->where('name', 'Concejo')->value('id');
        $asamblea = DB::table('corporations')->where('name', 'Asamblea')->value('id');
        $alcaldia = DB::table('offices')->where('name', 'Alcaldía')->value('id');
        foreach ([[$concejo, null, $this->a, 18], [$concejo, null, $this->b, 11], [null, $alcaldia, $this->a, 1], [null, $alcaldia, $this->b, 1], [$asamblea, null, null, 16]] as [$corp, $ofi, $mun, $seats]) {
            DB::table('contests')->insert(['id' => (string) Str::uuid(), 'electoral_event_id' => $evento, 'corporation_id' => $corp, 'office_id' => $ofi,
                'geographic_unit_id' => $mun, 'name' => 'Zzcp', 'seats' => $seats, 'created_at' => now(), 'updated_at' => now()]);
        }

        // The source picks, among the two most recent events, the one with MORE contests: this invented one needs more than the real 2023 one.
        DB::statement("INSERT INTO contests (id, electoral_event_id, corporation_id, geographic_unit_id, name, seats, created_at, updated_at)
            SELECT uuid_generate_v4(), ?, ?, ?, 'Zzcp relleno', 1, now(), now() FROM generate_series(1, 400)", [$evento, $concejo, $this->unidad('Zzcp Relleno')]);

        foreach ([1, 2, 3, 4, 5] as $i) {
            $this->ficha("Zzcp Concejal $i", 'Candidato Concejo 2027', $this->a);
        }
        $this->ficha('Zzcp Alcalde', 'Candidato Alcaldía 2027', $this->a);
        $this->ficha('Zzcp Concejo B', 'Líder, Candidato Concejo 2027', $this->b);
        $this->ficha('Zzcp Inactivo', 'Candidato Concejo 2027', $this->a, ['is_active' => false]);
        $this->ficha('Zzcp Otro grupo', 'Candidato Concejo 2027', $this->a, ['campaign_id' => $this->campanaAjena()]);

        $this->cd = $this->user('R03_ADMIN_DATOS', null);
        $this->limitado = $this->user('R09_CAMPO', [$this->a]);
        $this->sinMapa = $this->user('R09_CAMPO', [$this->a], ['view.votantes']);
    }

    private function unidad(string $nombre): string
    {
        $id = (string) Str::uuid();
        DB::table('geographic_units')->insert(['id' => $id, 'type' => 'municipality', 'canonical_name' => $nombre]);

        return $id;
    }

    private function campanaAjena(): string
    {
        $id = (string) Str::uuid();
        DB::table('campaigns')->insert(['id' => $id, 'name' => 'Zzcp Ajeno', 'slug' => 'zzcp-'.Str::random(6), 'parent_id' => null, 've_resultados_electorales' => false,
            'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function ficha(string $nombre, string $cargo, string $geo, array $extra = []): void
    {
        DB::table('lideres')->insert(array_merge([
            'id' => (string) Str::uuid(), 'campaign_id' => Campaign::DEFAULT_ID, 'geographic_unit_id' => $geo, 'nombre' => $nombre, 'cargo' => $cargo, 'tipo' => 'directorio',
            'municipio' => DB::table('geographic_units')->where('id', $geo)->value('canonical_name'), 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ], $extra));
    }

    private function user(string $role, ?array $territory, ?array $permissions = null): User
    {
        $user = User::create(['name' => 'Cupos PG', 'email' => 'cupos-pg-'.Str::random(8).'@test.local', 'password' => 'secret123',
            'role_id' => Role::where('code', $role)->value('id'), 'territory_scope' => $territory,
            'permissions' => $permissions ?? ['view.mapa', 'view.votantes', 'write.data', 'export.datos_personales']]);
        $user->forceFill(['campaign_id' => Campaign::DEFAULT_ID])->save();

        return $user->fresh();
    }

    private function props(User $user, string $query): array
    {
        return $this->actingAs($user)->get('/mapa-politico?'.$query)->assertOk()->viewData('page')['props'];
    }

    private function linea(array $resumen, string $clave): array
    {
        return collect($resumen['lineas'])->firstWhere('clave', $clave);
    }

    public function test_the_page_sends_the_card_only_with_the_2027_filter(): void
    {
        $this->assertNull($this->props($this->cd, '')['resumen2027']);
        $this->assertNull($this->props($this->cd, 'cargo='.rawurlencode('Líder'))['resumen2027']);
        $this->assertNull($this->props($this->cd, 'cargo='.rawurlencode('Candidato Alcaldía 2027,Líder'))['resumen2027']);
        $this->assertNull($this->props($this->cd, 'cargo='.rawurlencode('Candidato Alcaldía'))['resumen2027']);
        $this->assertNotNull($this->props($this->cd, 'cargo='.rawurlencode('candidato alcaldia 2027'))['resumen2027']);
    }

    public function test_the_card_with_real_contests_and_fichas(): void
    {
        $r = $this->props($this->cd, 'cargo='.rawurlencode(self::CARGOS).'&municipio='.$this->a)['resumen2027'];

        $this->assertSame(['tipo' => 'municipio', 'nombre' => 'Zzcp Municipio A'], $r['alcance']);
        $this->assertSame('Cupos provisionales según Zzcp Elecciones territoriales', $r['fuente']);
        $this->assertSame([18, 5, 13, 0], [$this->linea($r, 'concejo')['cupos'], $this->linea($r, 'concejo')['tenemos'], $this->linea($r, 'concejo')['faltan'], $this->linea($r, 'concejo')['excedido']]);
        $this->assertSame([1, 1, 0, 1], [$this->linea($r, 'alcaldia')['cupos'], $this->linea($r, 'alcaldia')['tenemos'], $this->linea($r, 'alcaldia')['faltan'], $this->linea($r, 'alcaldia')['candidatos']]);
        $this->assertSame(16, $this->linea($r, 'asamblea')['cupos']);

        // The search, the party and the estado do not change it; the table does.
        $buscado = $this->props($this->cd, 'cargo='.rawurlencode(self::CARGOS).'&municipio='.$this->a.'&search=Zzcp+Concejal+1&estado=todos');
        $this->assertSame($r, $buscado['resumen2027']);
    }

    public function test_a_non_string_cargo_or_campana_is_no_filter_not_a_500(): void
    {
        foreach (['cargo[]=x', 'campana[]=x', 'cargo[a][b]=x&campana[]=y'] as $query) {
            $respuesta = $this->actingAs($this->cd)->get('/mapa-politico?'.$query);
            $this->assertContains($respuesta->getStatusCode(), [200, 302], $query);
            $this->assertNull($respuesta->viewData('page')['props']['resumen2027'], $query);
        }
        // With a real 2027 cargo plus a junk campana the card still comes.
        $this->assertNotNull($this->props($this->cd, 'cargo='.rawurlencode(self::CARGOS).'&campana[]=x')['resumen2027']);
    }

    public function test_a_limited_user_and_a_user_without_the_map(): void
    {
        $r = $this->props($this->limitado, 'cargo='.rawurlencode(self::CARGOS).'&municipio='.$this->b)['resumen2027'];

        // B is not theirs: the filter falls back to their territory, and B's cupos and fichas never show.
        $this->assertSame(['tipo' => 'municipio', 'nombre' => 'Zzcp Municipio A'], $r['alcance']);
        $this->assertSame([18, 5], [$this->linea($r, 'concejo')['cupos'], $this->linea($r, 'concejo')['tenemos']]);
        $this->assertSame(16, $this->linea($r, 'asamblea')['cupos']);

        $this->actingAs($this->sinMapa)->get('/mapa-politico?cargo='.rawurlencode(self::CARGOS))->assertRedirect();
    }

    public function test_it_costs_little_with_129k_fichas(): void
    {
        DB::statement("INSERT INTO lideres (id, campaign_id, geographic_unit_id, nombre, cargo, tipo, municipio, is_active, created_at, updated_at)
            SELECT uuid_generate_v4(), ?, (ARRAY[?::uuid, ?::uuid])[1 + (g % 2)], 'Zzcp Sintetico ' || g,
                   CASE WHEN g % 50 = 0 THEN 'Candidato Concejo 2027' WHEN g % 400 = 0 THEN 'Líder, Candidato Edil 2027' ELSE 'Líder' END,
                   'directorio', 'Zzcp', true, now(), now() FROM generate_series(1, 129000) g", [Campaign::DEFAULT_ID, $this->a, $this->b]);
        DB::statement('ANALYZE lideres');
        $this->actingAs($this->cd);
        $request = Request::create('/mapa-politico', 'GET', ['municipio' => $this->a]);
        $this->app->instance('request', $request);
        $controller = app(MapaPoliticoController::class);
        $controller->resumen2027($request);

        $t = microtime(true);
        $r = $controller->resumen2027($request);
        $ms = round((microtime(true) - $t) * 1000);
        fwrite(STDERR, "\n[cupos 2027] resumen con 129k fichas: {$ms} ms\n");

        $this->assertSame(18, $this->linea($r, 'concejo')['cupos']);
        $this->assertGreaterThan(1000, $this->linea($r, 'concejo')['tenemos']);
        $this->assertLessThan(500, $ms);
    }
}
