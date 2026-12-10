<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\ElectoralCampaign;
use App\Models\Role;
use App\Models\User;
use App\Services\CampanasElectorales\ConfirmacionesCampana;
use App\Support\NombreSinTildes;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

// Opt-in checks of the confirmations (Fase B + C) on a LOCAL PostgreSQL with the real territory:
// RUN_PGSQL_TESTS=1 DB_CONNECTION=pgsql DB_DATABASE=politica_electoral php artisan test --filter=CampanasConfirmacionesPostgresTest
// timestamptz weeks in Bogotá time, ILIKE with accents, ON CONFLICT and the JSON audit filter, and the time of one page
// of a comuna with 40.000 synthetic fichas. Everything is rolled back.
class CampanasConfirmacionesPostgresTest extends TestCase
{
    use DatabaseTransactions;

    private User $user;

    private string $bucaramanga;

    private string $comuna;

    protected function setUp(): void
    {
        parent::setUp();

        if (! env('RUN_PGSQL_TESTS') || DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Opt-in: set RUN_PGSQL_TESTS=1 and DB_CONNECTION=pgsql against a local database.');
        }
        $this->bucaramanga = (string) DB::table('geographic_units')->where('type', 'municipality')->where('official_code', '68001')->value('id');
        $this->comuna = (string) DB::table('geographic_units')->where('type', 'comuna')->where('parent_id', $this->bucaramanga)->orderBy('official_code')->value('id');
        if (! $this->bucaramanga || ! $this->comuna || ! DB::getSchemaBuilder()->hasTable(ConfirmacionesCampana::TABLA)) {
            $this->markTestSkipped('The local database needs the comunas of Bucaramanga and the confirmaciones migration.');
        }

        config(['features.campanas_electorales' => ['enabled' => true, 'beta_users' => []]]);
        $this->user = User::create([
            'name' => 'Operadora PG', 'email' => 'confirma-pg-'.Str::random(6).'@test.local', 'password' => 'secret123',
            'role_id' => Role::where('code', 'R02_ADMIN_FUNCIONAL')->value('id'),
            'permissions' => ['view.votantes', 'write.data', 'view.campanas', 'manage.campanas'],
        ]);
        $this->user->forceFill(['campaign_id' => Campaign::DEFAULT_ID])->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function campana(): ElectoralCampaign
    {
        $id = $this->actingAs($this->user)->postJson('/campanas-electorales', ['name' => 'PG Confirmaciones '.Str::random(4), 'cargo' => 'alcaldia',
            'scope_level' => 'municipality', 'territorio_ids' => [$this->bucaramanga], 'election_year' => 2027, 'election_date' => '2027-10-31'])
            ->assertCreated()->json('data.campana.id');

        return ElectoralCampaign::findOrFail($id);
    }

    private function fichas(int $n, string $prefijo, array $extra = []): void
    {
        DB::statement("INSERT INTO lideres (id, nombre, cedula, municipio, tipo, cargo, campaign_id, geographic_unit_id, comuna_id, comuna_source, is_active, fallecido, es_lider, created_at, updated_at)
            SELECT uuid_generate_v4(), ? || ' ' || lpad(g::text, 6, '0'), ? || lpad(g::text, 6, '0'), '', ?, ?, ?, ?, ?, 'manual', true, false, false, now(), now() FROM generate_series(1, ?) AS g",
            [$prefijo, $extra['cedula'] ?? '05550', $extra['tipo'] ?? 'votante', $extra['cargo'] ?? null, Campaign::DEFAULT_ID, $this->bucaramanga, $this->comuna, $n]);
    }

    private function ids(string $prefijo): array
    {
        return DB::table('lideres')->where('nombre', 'like', $prefijo.' %')->orderBy('nombre')->pluck('id')->all();
    }

    public function test_weeks_use_bogota_time_on_timestamptz_and_count_the_confirmations_in_force(): void
    {
        $c = $this->campana();
        $this->fichas(12, 'PGCONF SEMANA');
        $ids = $this->ids('PGCONF SEMANA');
        // 7 on Monday 7 dic at 23:30 in Bogotá (04:30 UTC Tuesday), 3 on Sunday 13 dic.
        Carbon::setTestNow(Carbon::parse('2026-12-08 04:30:00', 'UTC'));
        foreach (array_slice($ids, 0, 7) as $id) {
            $this->actingAs($this->user)->putJson("/campanas-electorales/{$c->id}/confirmaciones/{$id}", ['confirmado' => true])->assertOk();
        }
        Carbon::setTestNow(Carbon::parse('2026-12-13 22:00:00', 'UTC'));
        foreach (array_slice($ids, 7, 3) as $id) {
            $this->actingAs($this->user)->putJson("/campanas-electorales/{$c->id}/confirmaciones/{$id}", ['confirmado' => true])->assertOk();
        }
        Carbon::setTestNow(Carbon::parse('2026-12-16 15:00:00', 'UTC'));
        $e = $this->actingAs($this->user)->getJson("/campanas-electorales/{$c->id}/tablero")->assertOk()->json('data.evolucion');
        $semanas = array_column($e['semanas'], 'confirmados', 'inicio');

        $this->assertSame('2026-12-07', $e['desde']);
        $this->assertSame(['2026-12-07' => 10, '2026-12-14' => 0], $semanas);
        $stored = DB::table(ConfirmacionesCampana::TABLA)->where('lider_id', $ids[0])->value('confirmado_at');
        $this->assertSame('2026-12-07 23:30:00', Carbon::parse($stored)->setTimezone('America/Bogota')->format('Y-m-d H:i:s'));

        $this->actingAs($this->user)->putJson("/campanas-electorales/{$c->id}/confirmaciones/{$ids[0]}", ['confirmado' => false, 'version' => 1])->assertOk();
        $e = $this->actingAs($this->user)->getJson("/campanas-electorales/{$c->id}/tablero")->assertOk()->json('data.evolucion');
        $this->assertSame(9, $e['semanas'][0]['confirmados']);

        $comuna = $this->actingAs($this->user)->getJson("/campanas-electorales/{$c->id}/tablero/territorio/{$this->comuna}")->assertOk()->json('data');
        $this->assertSame(9, $comuna['semanas'][0]['confirmados']);
        $this->assertSame(9, $comuna['territorio']['confirmados']['total']);
    }

    public function test_list_search_leaders_conflict_and_history_on_postgres(): void
    {
        $c = $this->campana();
        $this->fichas(3, 'PGCONF JOSÉ ÁLVAREZ', ['cedula' => '07770']);
        $this->fichas(2, 'PGCONF LIDER', ['cedula' => '07771', 'cargo' => 'LÍDER COMUNAL']);
        $this->fichas(1, 'PGCONF LIDERESA', ['cedula' => '07772', 'cargo' => 'Lideresa']);
        $base = "/campanas-electorales/{$c->id}/tablero/territorio/{$this->comuna}/personas";

        $this->assertSame(3, $this->actingAs($this->user)->getJson("{$base}?q=josé álvarez")->assertOk()->json('meta.total'));
        $this->assertSame(3, $this->actingAs($this->user)->getJson("{$base}?q=JOSÉ")->json('meta.total'), 'ILIKE');
        $this->assertSame(1, $this->actingAs($this->user)->getJson("{$base}?q=07770000002")->json('meta.total'));
        $lideres = $this->actingAs($this->user)->getJson("{$base}?tipo=lideres&q=PGCONF")->json('data');
        $this->assertSame(['PGCONF LIDER 000001', 'PGCONF LIDER 000002'], array_column($lideres, 'nombre'));
        $this->assertTrue($lideres[0]['es_lider']);

        $id = $this->ids('PGCONF LIDERESA')[0];
        $url = "/campanas-electorales/{$c->id}/confirmaciones/{$id}";
        $this->actingAs($this->user)->putJson($url, ['confirmado' => true, 'version' => 0])->assertOk()->assertJsonPath('data.version', 1);
        $this->actingAs($this->user)->putJson($url, ['confirmado' => true, 'version' => 0])->assertOk()->assertJsonPath('cambio', false);
        $this->actingAs($this->user)->putJson($url, ['descripcion' => 'Otra cosa', 'version' => 0])->assertStatus(409);
        $this->actingAs($this->user)->putJson($url, ['descripcion' => '  Ya   votó  ', 'version' => 1])->assertOk()->assertJsonPath('data.descripcion', 'Ya votó');
        $this->assertSame(1, DB::table(ConfirmacionesCampana::TABLA)->where('lider_id', $id)->count());

        $h = $this->actingAs($this->user)->getJson("/campanas-electorales/{$c->id}/confirmaciones/{$id}/historial")->assertOk()->json('data');
        // The history is what stands today: confirmed by whom, and the current note with who wrote it. The JSON filter
        // on audit_logs (metadata->lider_id) finds the author of the note of this person and of no other.
        $this->assertTrue($h['confirmado']);
        $this->assertSame('Ya votó', $h['descripcion']);
        $this->assertSame($this->user->name, $h['descripcion_por']);
    }

    public function test_dario_finds_dario_with_accent_in_the_board_list_and_in_votantes(): void
    {
        $c = $this->campana();
        $this->fichas(1, 'PGCONF DARÍO ÑÚÑEZ', ['cedula' => '07773']);
        $id = $this->ids('PGCONF DARÍO ÑÚÑEZ')[0];

        $personas = $this->actingAs($this->user)->getJson("/campanas-electorales/{$c->id}/tablero/territorio/{$this->comuna}/personas?q=dario nunez")->assertOk()->json('data');
        $this->assertSame([$id], array_column($personas, 'id'));
        $this->actingAs($this->user)->get('/votantes?search=pgconf dario')->assertOk()
            ->assertInertia(fn ($page) => $page->where('votantes.data', fn ($data) => collect($data)->pluck('id')->contains($id)));

        // The search uses the indexed f_unaccent, not unaccent (STABLE, not indexable).
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->user)->getJson("/campanas-electorales/{$c->id}/tablero/territorio/{$this->comuna}/personas?q=dario")->assertOk();
        $this->assertStringContainsString('public.f_unaccent(l.nombre) ILIKE public.f_unaccent(?)', collect(DB::getQueryLog())->pluck('query')->implode("\n"));
        DB::disableQueryLog();

        // Without the function (the migration could not create it) the search still works, with accents.
        DB::statement('DROP INDEX IF EXISTS lideres_nombre_unaccent_trgm');
        DB::statement('DROP FUNCTION IF EXISTS public.f_unaccent(text)');
        NombreSinTildes::olvidar();
        $this->assertSame([$id], array_column($this->actingAs($this->user)
            ->getJson("/campanas-electorales/{$c->id}/tablero/territorio/{$this->comuna}/personas?q=darío ñúñez")->assertOk()->json('data'), 'id'));
        NombreSinTildes::olvidar();
    }

    public function test_one_page_of_a_comuna_with_40000_fichas_is_under_500_ms(): void
    {
        $c = $this->campana();
        $this->fichas(40000, 'PGCONF PERF');
        DB::statement('ANALYZE lideres');
        $ids = array_slice($this->ids('PGCONF PERF'), 0, 300);
        DB::table(ConfirmacionesCampana::TABLA)->insert(array_map(fn ($id) => ['id' => (string) Str::uuid(), 'electoral_campaign_id' => $c->id,
            'lider_id' => $id, 'confirmado' => true, 'confirmado_at' => now(), 'version' => 1, 'created_at' => now(), 'updated_at' => now()], $ids));
        $base = "/campanas-electorales/{$c->id}/tablero/territorio/{$this->comuna}/personas";

        $this->actingAs($this->user)->getJson("{$base}?page=2")->assertOk();
        $tiempos = [];
        foreach (['?page=800', '?estado=sin_confirmar&page=3', '?tipo=votantes&page=40', '?q=PGCONF PERF 0399'] as $q) {
            $start = microtime(true);
            $r = $this->actingAs($this->user)->getJson($base.$q)->assertOk()->json();
            $tiempos[$q] = (microtime(true) - $start) * 1000;
            $this->assertLessThanOrEqual(25, count($r['data']));
        }
        fwrite(STDERR, "\nPersonas 40.000 fichas: ".json_encode(array_map(fn ($ms) => (int) round($ms), $tiempos))." ms\n");
        foreach ($tiempos as $q => $ms) {
            $this->assertLessThan(500, $ms, "{$q}: {$ms} ms");
        }
        $this->assertSame(300, $this->actingAs($this->user)->getJson("{$base}?estado=confirmados")->json('meta.total') - 0);
    }
}
