<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\ElectoralCampaign;
use App\Models\Role;
use App\Models\User;
use App\Services\CampanasElectorales\PuestosReferencia;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

// Opt-in checks of phases A, R3 and R4 on a LOCAL PostgreSQL with the real Bucaramanga comunas and puestos:
// RUN_PGSQL_TESTS=1 DB_CONNECTION=pgsql DB_DATABASE=politica_electoral php vendor/bin/phpunit --filter=CampanasComparativoPostgresTest
// «Tenemos» per puesto with 130.000 synthetic fichas in Bucaramanga and more than 5.000 distinct written puestos (time
// without and with cache, and that puestos + buckets add up to the fichas), and the board and the Detalle with a
// reference at that volume. Everything is rolled back.
class CampanasComparativoPostgresTest extends TestCase
{
    use DatabaseTransactions;

    private User $user;

    private string $bucaramanga;

    protected function setUp(): void
    {
        parent::setUp();

        if (! env('RUN_PGSQL_TESTS') || DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Opt-in: set RUN_PGSQL_TESTS=1 and DB_CONNECTION=pgsql against a local database.');
        }
        $this->bucaramanga = (string) DB::table('geographic_units')->where('type', 'municipality')->where('official_code', '68001')->value('id');
        if (! $this->bucaramanga || ! Schema::hasTable('electoral_campaign_references')
            || DB::table('puestos_votacion')->where('municipio_id', $this->bucaramanga)->whereNotNull('comuna_unit_id')->count() < 20) {
            $this->markTestSkipped('The local database has no Bucaramanga puestos or the references migration is not run.');
        }
        config(['features.campanas_electorales' => ['enabled' => true, 'beta_users' => []]]);
        $this->user = User::create([
            'name' => 'Comparativo PG', 'email' => 'comparativo-pg-'.Str::random(6).'@test.local', 'password' => 'secret123',
            'role_id' => Role::where('code', 'R02_ADMIN_FUNCIONAL')->value('id'),
            'permissions' => ['view.mapa', 'view.votantes', 'write.data', 'view.campanas', 'manage.campanas'],
        ]);
        $this->user->forceFill(['campaign_id' => Campaign::DEFAULT_ID])->save();
    }

    private function medir(callable $fn): array
    {
        $start = microtime(true);
        $out = $fn();

        return [$out, (microtime(true) - $start) * 1000];
    }

    public function test_tenemos_per_puesto_with_130000_fichas_and_5000_written_puestos_is_fast(): void
    {
        $puestos = DB::table('puestos_votacion')->where('municipio_id', $this->bucaramanga)->whereNotNull('comuna_unit_id')
            ->orderBy('nombre')->get(['id', 'nombre', 'comuna_unit_id']);
        $nombres = '{'.implode(',', $puestos->map(fn ($p) => '"'.str_replace('"', '', $p->nombre).'"')->all()).'}';
        // 130.000 fichas of Bucaramanga: 30 % with a written puesto (the official name in lowercase, or with « SEDE n»
        // for n up to 60: more than 5.000 distinct texts that only trigram similarity resolves), most voting in
        // Bucaramanga, some in Floridablanca or without municipio; 6 % leaders.
        DB::statement("INSERT INTO lideres (id, nombre, municipio, cargo, tipo, campaign_id, geographic_unit_id, puesto_votacion, municipio_votacion, is_active, fallecido, es_lider, created_at, updated_at)
            SELECT uuid_generate_v4(), 'PERF PUESTOS '||g, 'Bucaramanga', CASE WHEN g % 17 = 0 THEN 'Líder' END, 'votante', ?, ?,
                   CASE WHEN g % 10 < 3 THEN
                        CASE WHEN g % 2 = 0 THEN lower((?::text[])[1 + (g / 10) % ?])
                             ELSE (?::text[])[1 + (g / 10) % ?] || ' SEDE ' || ((g / 7) % 61) END
                   END,
                   CASE WHEN g % 23 = 0 THEN 'FLORIDABLANCA' WHEN g % 29 = 0 THEN NULL ELSE 'BUCARAMANGA' END,
                   true, false, false, now(), now()
            FROM generate_series(1, 130000) AS g",
            [Campaign::DEFAULT_ID, $this->bucaramanga, $nombres, $puestos->count(), $nombres, $puestos->count()]);
        DB::statement('ANALYZE lideres');
        $textos = DB::table('lideres')->where('nombre', 'like', 'PERF PUESTOS %')->whereNotNull('puesto_votacion')->distinct()->count('puesto_votacion');
        $this->assertGreaterThan(5000, $textos);

        $id = $this->actingAs($this->user)->postJson('/campanas-electorales', ['name' => 'PG Comparativo '.Str::random(4), 'cargo' => 'alcaldia',
            'scope_level' => 'municipality', 'territorio_ids' => [$this->bucaramanga], 'election_year' => 2027])->assertCreated()->json('data.campana.id');
        $c = ElectoralCampaign::findOrFail($id);
        $ref = $this->actingAs($this->user)->postJson("/campanas-electorales/{$c->id}/referencias", ['nombre' => 'Alcaldía 2023', 'anio' => 2023])
            ->assertCreated()->json('data.referencia.id');
        $comuna = (string) $puestos[0]->comuna_unit_id;
        $this->actingAs($this->user)->putJson("/campanas-electorales/{$c->id}/referencias/{$ref}/datos", ['datos' => [
            // The comuna is the sum of its puestos (bottom-up, 2026-12-03): only the puesto is typed.
            ['puesto_votacion_id' => $puestos[0]->id, 'habilitados' => 7900, 'votaron' => 5100],
        ]])->assertOk();
        $this->actingAs($this->user)->putJson("/campanas-electorales/{$c->id}/metas", ['metas' => [['geographic_unit_id' => $this->bucaramanga, 'votantes_meta' => 50000]]])->assertOk();

        $url = "/campanas-electorales/{$c->id}/referencias/{$ref}/puestos?unidad={$comuna}";
        $this->actingAs($this->user)->getJson("/campanas-electorales/{$c->id}/referencias/{$ref}/puestos?unidad={$this->bucaramanga}")->assertOk(); // warm up PHP
        Cache::flush();
        app()->forgetScopedInstances();
        [$sin, $sinMs] = $this->medir(fn () => $this->actingAs($this->user)->getJson($url)->assertOk()->json('data'));
        [$con, $conMs] = $this->medir(fn () => $this->actingAs($this->user)->getJson($url)->assertOk()->json('data'));
        [$detalle, $detalleMs] = $this->medir(fn () => $this->actingAs($this->user)->getJson("/campanas-electorales/{$c->id}")->assertOk()->json('data'));
        [$tablero, $tableroMs] = $this->medir(fn () => $this->actingAs($this->user)->getJson("/campanas-electorales/{$c->id}/tablero?actualizar=1")->assertOk()->json('data'));
        fwrite(STDERR, sprintf("\nPuestos con 130.000 fichas y %d textos: sin caché %.0f ms, con caché %.0f ms; Detalle %.0f ms; Tablero %.0f ms\n",
            $textos, $sinMs, $conMs, $detalleMs, $tableroMs));

        $this->assertLessThan(1500, $sinMs, "Puestos sin caché: {$sinMs} ms");
        $this->assertLessThan(100, $conMs, "Puestos con caché: {$conMs} ms");
        $this->assertLessThan(1500, $detalleMs, "Detalle: {$detalleMs} ms");
        $this->assertLessThan(1500, $tableroMs, "Tablero: {$tableroMs} ms");
        $this->assertSame($sin, $con);

        // Every ficha of the municipio is in one puesto or one bucket.
        $raw = app(PuestosReferencia::class)->tenemos(Campaign::DEFAULT_ID, $this->bucaramanga);
        $total = DB::table('lideres')->where('campaign_id', Campaign::DEFAULT_ID)->where('geographic_unit_id', $this->bucaramanga)
            ->where('is_active', true)->where(fn ($q) => $q->where('fallecido', false)->orWhereNull('fallecido'))->count();
        $this->assertSame($total, $raw['total']['votantes']);
        $this->assertSame($total, array_sum(array_column($raw['puestos'], 'votantes')) + array_sum(array_column($raw['baldes'], 'votantes')));
        $this->assertGreaterThan(20000, array_sum(array_column($raw['puestos'], 'votantes')), 'Most written puestos cross');

        $primero = collect($sin['puestos'])->firstWhere('id', $puestos[0]->id);
        $this->assertSame(5100, $primero['valores']['votaron']);
        $this->assertGreaterThan(5, $primero['tenemos']['votantes']);
        $this->assertSame($raw['puestos'][$puestos[0]->id]['votantes'], $primero['tenemos']['votantes'], 'Exact for view.votantes');
        $this->assertEqualsWithDelta($primero['tenemos']['votantes'] / 5100, $primero['pct_votaron'], 0.0001);

        $c1 = $detalle['referencia']['unidades'][$comuna]['comparativo'];
        $this->assertSame(5100, $c1['votaron']);
        $this->assertStringStartsWith('En ', $c1['frase']);
        $this->assertSame(5100, $tablero['referencia']['tarjetas']['votaron']);
        $this->assertSame('comunas', $tablero['mapa']['capa']);
        $this->assertNotNull(collect($tablero['territorios'])->firstWhere('id', $comuna)['tramo']['densidad']);
    }

    // QA 2026-12-02 BUG-01 on the real comunas: a goal in two comunas measures the reference progress with their fichas
    // only, the same 70 % as the board's card; «tenemos» keeps every ficha.
    public function test_bug01_a_goal_from_two_comunas_counts_only_their_fichas(): void
    {
        $comunas = DB::table('geographic_units')->where('parent_id', $this->bucaramanga)->where('type', 'comuna')->orderBy('official_code')->limit(3)->pluck('id')->all();
        $this->assertCount(3, $comunas);
        $id = $this->actingAs($this->user)->postJson('/campanas-electorales', ['name' => 'PG BUG-01 '.Str::random(4), 'cargo' => 'alcaldia',
            'scope_level' => 'municipality', 'territorio_ids' => [$this->bucaramanga], 'election_year' => 2027])->assertCreated()->json('data.campana.id');
        $fichas = fn (int $n, ?string $comuna) => DB::statement("INSERT INTO lideres (id, nombre, municipio, tipo, campaign_id, geographic_unit_id, comuna_id, is_active, fallecido, es_lider, created_at, updated_at)
            SELECT uuid_generate_v4(), 'PG BUG01 '||g, 'Bucaramanga', 'votante', ?, ?, ?, true, false, false, now(), now() FROM generate_series(1, ?) AS g",
            [Campaign::DEFAULT_ID, $this->bucaramanga, $comuna, $n]);
        $antes = $this->actingAs($this->user)->getJson("/campanas-electorales/{$id}/tablero?actualizar=1")->assertOk()->json('data');
        $base = collect($antes['territorios'])->firstWhere('id', $this->bucaramanga)['fichas'];
        $baseComunas = array_map(fn ($c) => collect($antes['territorios'])->firstWhere('id', $c)['fichas'], $comunas);
        $fichas(30, $comunas[0]);
        $fichas(12, $comunas[1]);
        $fichas(5, $comunas[2]);
        $fichas(16, null);
        $this->actingAs($this->user)->putJson("/campanas-electorales/{$id}/metas", ['metas' => [
            ['geographic_unit_id' => $comunas[0], 'votantes_meta' => 40 + $baseComunas[0]], ['geographic_unit_id' => $comunas[1], 'votantes_meta' => 20 + $baseComunas[1]],
        ]])->assertOk();
        $ref = $this->actingAs($this->user)->postJson("/campanas-electorales/{$id}/referencias", ['nombre' => 'Alcaldía 2023', 'anio' => 2023])
            ->assertCreated()->json('data.referencia.id');
        $this->actingAs($this->user)->putJson("/campanas-electorales/{$id}/referencias/{$ref}/datos", ['datos' => [
            ['geographic_unit_id' => $this->bucaramanga, 'habilitados' => 470000, 'votaron' => 100000],
        ]])->assertOk();

        $d = $this->actingAs($this->user)->getJson("/campanas-electorales/{$id}/tablero?actualizar=1")->assertOk()->json('data');
        $bga = collect($d['territorios'])->firstWhere('id', $this->bucaramanga);
        $conMeta = 42 + $baseComunas[0] + $baseComunas[1];
        $this->assertSame($conMeta, $bga['votantes']['registrados']);
        $cmp = $bga['referencia']['comparativo'];
        $this->assertSame([$base + 63, $conMeta], [$cmp['votantes'], $cmp['votantes_con_meta']]);
        $this->assertSame($bga['votantes']['pct'], $cmp['avance'], 'The reference progress is the board card progress');
        $this->assertSame($cmp['avance'], $d['referencia']['tarjetas']['avance']);
        $detalle = $this->actingAs($this->user)->getJson("/campanas-electorales/{$id}")->assertOk()->json('data.referencia');
        $this->assertSame($cmp, $detalle['unidades'][$this->bucaramanga]['comparativo']);
    }
}
