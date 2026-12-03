<?php

namespace Tests\Feature;

use App\Models\ElectoralCampaign;
use App\Models\ElectoralCampaignReference;
use App\Models\User;
use App\Services\CampanasElectorales\ElectoralCampaignAccess;
use App\Services\CampanasElectorales\PlantillaReferencia;
use App\Services\Geo\PuestoNormalizer;
use App\Support\CurrentCampaign;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;
use Tests\Concerns\BuildsCampanasScenario;
use Tests\TestCase;

// Elecciones de referencia (ADR-F6) on SQLite with synthetic data: header CRUD and its principal, the batch of figures
// (all or nothing, cross rules, NULL never 0), the puestos created in the common list, access (403/404/422, other
// group, territory, flag), the history, the typing screen and the Excel template and import.
class CampanasReferenciasTest extends TestCase
{
    use BuildsCampanasScenario;

    private ElectoralCampaign $bga;

    private User $user;

    private string $inem;

    private string $sinComuna;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCampanas();
        $this->flag(true);
        $this->bga = $this->campana(['name' => 'Alcaldía Bucaramanga', 'cargo' => 'alcaldia', 'scope_level' => 'municipality'], [$this->bucaramanga]);
        $this->user = $this->manager();
        $this->inem = $this->puesto('IE INEM Custodio García Rovira Sede A', $this->comuna1, ['INEM SEDE A']);
        $this->puesto('Colegio Santander', $this->comuna2);
        $this->sinComuna = $this->puesto('Cárcel Modelo', null);
    }

    private function puesto(string $nombre, ?string $comuna, array $alias = [], ?string $municipio = null): string
    {
        $id = (string) Str::uuid();
        DB::table('puestos_votacion')->insert([
            'id' => $id, 'municipio_id' => $municipio ?? $this->bucaramanga, 'nombre' => mb_strtoupper($nombre),
            'nombre_normalizado' => PuestoNormalizer::normalize($nombre), 'comuna_unit_id' => $comuna, 'comuna_origen' => $comuna ? 'dataset' : null,
            'fuente' => 'datos.gov.co mv2e-prx5', 'anio' => 2023, 'alias' => $alias ? json_encode($alias) : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function url(ElectoralCampaign $c, string $resto = ''): string
    {
        return "/campanas-electorales/{$c->id}/referencias{$resto}";
    }

    private function crear(array $payload = [], ?ElectoralCampaign $c = null, ?User $user = null): string
    {
        $c ??= $this->bga;

        return $this->actingAs($user ?? $this->user)->postJson($this->url($c), $payload + ['nombre' => 'Alcaldía 2023', 'anio' => 2023])
            ->assertCreated()->json('data.referencia.id');
    }

    private function datos(string $ref, array $datos, ?User $user = null, ?ElectoralCampaign $c = null)
    {
        return $this->actingAs($user ?? $this->user)->putJson($this->url($c ?? $this->bga, "/{$ref}/datos"), ['datos' => $datos]);
    }

    private function valores(string $ref): array
    {
        return DB::table('electoral_campaign_reference_values')->where('electoral_campaign_reference_id', $ref)
            ->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    private function fila(string $ref, string $col, string $id): ?array
    {
        $r = DB::table('electoral_campaign_reference_values')->where('electoral_campaign_reference_id', $ref)->where($col, $id)->first();

        return $r ? (array) $r : null;
    }

    // ---------------------------------------------------------------- header

    public function test_the_first_reference_is_the_principal_and_a_new_principal_unmarks_the_old_one(): void
    {
        $primera = $this->crear();
        $this->actingAs($this->user)->getJson("/campanas-electorales/{$this->bga->id}")->assertOk()
            ->assertJsonPath('data.referencias.0.id', $primera)->assertJsonPath('data.referencias.0.es_principal', true)
            ->assertJsonPath('data.referencia.id', $primera);

        $segunda = $this->crear(['nombre' => 'Atípica 2025', 'anio' => 2025, 'fecha' => '2025-03-09', 'fuente' => 'Registraduría', 'es_principal' => true]);
        $this->assertFalse(ElectoralCampaignReference::find($primera)->es_principal);
        $this->assertTrue(ElectoralCampaignReference::find($segunda)->es_principal);
        $this->assertSame(1, ElectoralCampaignReference::where('electoral_campaign_id', $this->bga->id)->where('es_principal', true)->count());

        $this->actingAs($this->user)->putJson($this->url($this->bga, "/{$segunda}"), ['nombre' => 'Atípica 2025', 'anio' => 2025, 'es_principal' => false])
            ->assertStatus(422)->assertJsonValidationErrors('es_principal');
        $this->actingAs($this->user)->putJson($this->url($this->bga, "/{$primera}"), ['nombre' => 'Alcaldía 2023 oficial', 'anio' => 2023, 'es_principal' => true])
            ->assertOk()->assertJsonPath('data.referencia.nombre', 'Alcaldía 2023 oficial');
        $this->assertSame(1, ElectoralCampaignReference::where('electoral_campaign_id', $this->bga->id)->where('es_principal', true)->count());
        $this->assertTrue(ElectoralCampaignReference::find($primera)->es_principal);

        // Deleting the principal one makes the newest left the principal.
        $this->actingAs($this->user)->deleteJson($this->url($this->bga, "/{$primera}"))->assertOk()->assertJsonPath('data.referencia.id', $segunda);
        $this->assertTrue(ElectoralCampaignReference::find($segunda)->es_principal);
    }

    public function test_header_rules(): void
    {
        $this->crear();
        $this->actingAs($this->user)->postJson($this->url($this->bga), ['nombre' => '  ALCALDÍA 2023 ', 'anio' => 2023])
            ->assertStatus(422)->assertJsonPath('errors.nombre.0', 'Ya hay una referencia con ese nombre en esta campaña.');
        $this->actingAs($this->user)->postJson($this->url($this->bga), ['nombre' => '', 'anio' => 1999])->assertStatus(422)
            ->assertJsonValidationErrors(['nombre', 'anio']);
        $this->actingAs($this->user)->postJson($this->url($this->bga), ['nombre' => 'X', 'anio' => 2023, 'fecha' => '2022-10-29'])
            ->assertStatus(422)->assertJsonPath('errors.fecha.0', 'La fecha debe ser del año 2023.');
        for ($i = 2; $i <= 10; $i++) {
            $this->crear(['nombre' => "Elección {$i}", 'anio' => 2010 + $i]);
        }
        $this->actingAs($this->user)->postJson($this->url($this->bga), ['nombre' => 'La once', 'anio' => 2023])
            ->assertStatus(422)->assertJsonValidationErrors('referencia');
        $this->assertSame(10, ElectoralCampaignReference::count());
    }

    // ---------------------------------------------------------------- figures

    public function test_figures_are_saved_and_come_back_in_the_detail(): void
    {
        $ref = $this->crear();
        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'habilitados' => 31000, 'hombres' => 14500, 'mujeres' => 16500, 'votaron' => 23000]])
            ->assertOk()->assertJsonPath('data.cambiadas', 1);

        foreach ([1, 2] as $_) {
            $this->actingAs($this->user)->getJson("/campanas-electorales/{$this->bga->id}?referencia={$ref}")->assertOk()
                ->assertJsonPath("data.referencia.filas_por_unidad.{$this->comuna1}.votaron", 23000)
                ->assertJsonPath("data.referencia.filas_por_unidad.{$this->comuna1}.habilitados", 31000)
                ->assertJsonPath("data.referencia.filas_por_unidad.{$this->comuna1}.mesas", null);
        }
        $fila = $this->fila($ref, 'geographic_unit_id', $this->comuna1);
        $this->assertNull($fila['mesas'], 'a figure not written is NULL, never 0');
        $this->assertNull($fila['puestos']);
    }

    public function test_missing_key_keeps_null_clears_and_all_empty_deletes_the_row(): void
    {
        $ref = $this->crear();
        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'mesas' => 0, 'habilitados' => 500, 'votaron' => 100]])->assertOk();
        $this->assertSame(0, (int) $this->fila($ref, 'geographic_unit_id', $this->comuna1)['mesas'], 'a 0 written is kept');

        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'votaron' => 120]])->assertOk();
        $fila = $this->fila($ref, 'geographic_unit_id', $this->comuna1);
        $this->assertSame([0, 120], [(int) $fila['mesas'], (int) $fila['votaron']]);

        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'mesas' => null]])->assertOk();
        $this->assertNull($this->fila($ref, 'geographic_unit_id', $this->comuna1)['mesas']);

        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'habilitados' => null, 'votaron' => null]])->assertOk();
        $this->assertNull($this->fila($ref, 'geographic_unit_id', $this->comuna1));
    }

    public function test_the_same_batch_twice_is_one_row_and_one_audit(): void
    {
        $ref = $this->crear();
        $lote = [['geographic_unit_id' => $this->bucaramanga, 'puestos' => 88, 'habilitados' => 470000, 'votaron' => 260000]];
        $this->datos($ref, $lote)->assertOk()->assertJsonPath('data.cambiadas', 1);
        $this->datos($ref, $lote)->assertOk()->assertJsonPath('data.cambiadas', 0);
        $this->assertCount(1, $this->valores($ref));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'electoral_campaign.reference.data.updated')->count());
    }

    public function test_cross_rules_block_using_the_saved_values(): void
    {
        $ref = $this->crear();
        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'habilitados' => 150, 'hombres' => 100, 'mujeres' => 100]])
            ->assertStatus(422)->assertJsonPath('errors', ['datos.0.habilitados' => ['hombres + mujeres (200) no da los habilitados (150).']]);
        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'habilitados' => 150, 'votaron' => 200]])
            ->assertStatus(422)->assertJsonPath('errors', ['datos.0.votaron' => ['votaron (200) es más que habilitados (150).']]);

        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'habilitados' => 150]])->assertOk();
        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'votaron' => 200]])->assertStatus(422)->assertJsonValidationErrors('datos.0.votaron');
        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'hombres' => 100, 'mujeres' => 51]])->assertStatus(422)
            ->assertJsonValidationErrors('datos.0.habilitados');
        $this->assertNull($this->fila($ref, 'geographic_unit_id', $this->comuna1)['votaron']);
    }

    public function test_bad_numbers_and_batch_limits(): void
    {
        $ref = $this->crear();
        foreach ([-5, 'abc', 1.5] as $malo) {
            $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'habilitados' => $malo]])->assertStatus(422)
                ->assertJsonPath('errors', ['datos.0.habilitados' => ['Escribe un número entero, 0 o más']]);
        }
        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'habilitados' => 10000001]])->assertStatus(422)
            ->assertJsonPath('errors', fn ($e) => ($e['datos.0.habilitados'][0] ?? null) === 'Escribe un número entero entre 0 y 10.000.000.');
        $this->datos($ref, array_fill(0, 301, ['geographic_unit_id' => $this->comuna1, 'mesas' => 1]))->assertStatus(422)
            ->assertJsonValidationErrors('datos');
        $this->datos($ref, [['puesto_votacion_id' => $this->inem, 'puestos' => 3]])->assertStatus(422)->assertJsonValidationErrors('datos.0.puestos');
        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'mesas' => 1], ['geographic_unit_id' => $this->comuna1, 'mesas' => 2]])
            ->assertStatus(422)->assertJsonValidationErrors('datos.1.geographic_unit_id');
        $this->assertSame([], $this->valores($ref));
    }

    public function test_one_bad_row_among_ten_saves_nothing(): void
    {
        $ref = $this->crear();
        $lote = [
            ['geographic_unit_id' => $this->corregimiento1, 'mesas' => 10],
            ['puesto_votacion_id' => $this->inem, 'mesas' => 5],
            ['puesto_nuevo' => ['nombre' => 'Escuela Normal Superior', 'municipio_id' => $this->bucaramanga, 'comuna_id' => $this->comuna2], 'mesas' => 3],
            ['geographic_unit_id' => $this->giron, 'mesas' => 1],
        ];
        $this->datos($ref, $lote)->assertStatus(422)->assertJsonPath('errors', fn ($e) => ($e['datos.3.geographic_unit_id'][0] ?? null) === 'Ese territorio no es de esta campaña.');
        $this->assertSame([], $this->valores($ref));
        $this->assertSame(0, DB::table('puestos_votacion')->where('fuente', 'digitado campañas')->count());

        array_pop($lote);
        $this->datos($ref, $lote)->assertOk()->assertJsonPath('data.cambiadas', 3)->assertJsonPath('data.recalculadas', 3)
            ->assertJsonPath('message', 'Se guardaron 3 filas (1 puesto nuevo: ESCUELA NORMAL SUPERIOR). Se actualizaron 3 sumas.');
        $this->assertCount(6, $this->valores($ref), '3 typed + comuna 1, comuna 2 and Bucaramanga worked out');
        $this->assertSame(18, (int) $this->fila($ref, 'geographic_unit_id', $this->bucaramanga)['mesas']);
    }

    // ---------------------------------------------------------------- puestos

    public function test_a_new_puesto_goes_to_the_common_list_with_its_comuna_and_is_audited(): void
    {
        $ref = $this->crear();
        $res = $this->datos($ref, [['puesto_nuevo' => ['nombre' => 'Colegio Nuevo Sol', 'municipio_id' => $this->bucaramanga, 'comuna_id' => $this->comuna1],
            'mesas' => 4, 'habilitados' => 1200, 'hombres' => 560, 'mujeres' => 640, 'votaron' => 700]])->assertOk()
            ->assertJsonPath('data.puestos_creados', ['COLEGIO NUEVO SOL'])
            ->assertJsonPath('message', 'Se guardó 1 fila (1 puesto nuevo: COLEGIO NUEVO SOL). Se actualizaron 2 sumas.');

        $p = DB::table('puestos_votacion')->where('nombre_normalizado', PuestoNormalizer::normalize('Colegio Nuevo Sol'))->first();
        $this->assertSame('digitado campañas', $p->fuente);
        $this->assertSame(2023, (int) $p->anio);
        $this->assertSame($this->comuna1, $p->comuna_unit_id);
        $this->assertSame($this->bucaramanga, $p->municipio_id);
        $this->assertSame(700, (int) $this->fila($ref, 'puesto_votacion_id', $p->id)['votaron']);
        $audit = DB::table('audit_logs')->where('action', 'electoral_campaign.reference.puesto_created')->sole();
        $this->assertSame($this->user->id, $audit->user_id);
        $this->assertSame($p->id, json_decode($audit->metadata, true)['puesto_id']);
        $this->assertContains($p->id, collect($res->json('data.puestos'))->pluck('id')->all());

        // The same name again is the existing puesto: no second puesto, no change.
        $this->datos($ref, [['puesto_nuevo' => ['nombre' => 'colegio nuevo sol', 'municipio_id' => $this->bucaramanga, 'comuna_id' => $this->comuna1], 'votaron' => 700]])
            ->assertOk()->assertJsonPath('data.cambiadas', 0)->assertJsonPath('data.puestos_creados', []);
        $this->assertSame(1, DB::table('puestos_votacion')->where('fuente', 'digitado campañas')->count());
    }

    public function test_new_puesto_rules(): void
    {
        $ref = $this->crear();
        $antes = DB::table('puestos_votacion')->count();
        $nuevo = fn (array $p) => $this->datos($ref, [['puesto_nuevo' => $p + ['municipio_id' => $this->bucaramanga], 'mesas' => 1]]);

        $nuevo(['nombre' => 'INEM Custodio Garcia Rovira Sede B', 'comuna_id' => $this->comuna1])->assertStatus(422)
            ->assertJsonPath('errors', fn ($e) => ($e['datos.0.puesto_nuevo'][0] ?? null) === '¿Es «IE INEM CUSTODIO GARCÍA ROVIRA SEDE A»? Escribe ese nombre exacto.');
        $nuevo(['nombre' => 'Puesto Lejano'])->assertStatus(422)
            ->assertJsonPath('errors', fn ($e) => ($e['datos.0.puesto_nuevo'][0] ?? null) === 'Di la comuna o corregimiento del puesto.');
        $nuevo(['nombre' => 'Puesto Lejano', 'comuna_id' => $this->giron])->assertStatus(422)
            ->assertJsonPath('errors', fn ($e) => ($e['datos.0.puesto_nuevo'][0] ?? null) === 'Esa comuna no es de esta campaña.');
        $nuevo(['nombre' => 'Colegio Santander', 'comuna_id' => $this->comuna1])->assertStatus(422)
            ->assertJsonPath('errors', fn ($e) => ($e['datos.0.puesto_nuevo'][0] ?? null) === 'El puesto «COLEGIO SANTANDER» es de Comuna 2 - Nororiental en la lista común; no se cambia desde aquí.');
        $nuevo(['nombre' => '   ', 'comuna_id' => $this->comuna1])->assertStatus(422)->assertJsonValidationErrors('datos.0.puesto_nuevo.nombre');
        $this->datos($ref, [['puesto_nuevo' => ['nombre' => 'Puesto X', 'municipio_id' => $this->giron], 'mesas' => 1]])->assertStatus(422)
            ->assertJsonPath('errors', fn ($e) => ($e['datos.0.puesto_nuevo'][0] ?? null) === 'Ese territorio no es de esta campaña.');
        // An alias is the puesto itself.
        $nuevo(['nombre' => 'inem sede a', 'comuna_id' => $this->comuna1])->assertOk();
        $this->assertSame(1, (int) $this->fila($ref, 'puesto_votacion_id', $this->inem)['mesas']);
        // A puesto of another municipio by id.
        $otro = $this->puesto('Colegio de Girón', null, [], $this->giron);
        $this->datos($ref, [['puesto_votacion_id' => $otro, 'mesas' => 1]])->assertStatus(422)
            ->assertJsonPath('errors', fn ($e) => ($e['datos.0.puesto_votacion_id'][0] ?? null) === 'Ese puesto no es de esta campaña.');

        $this->assertSame($antes + 1, DB::table('puestos_votacion')->count(), 'only the Girón puesto of this test was added');
    }

    public function test_a_new_puesto_needs_a_plausible_name(): void
    {
        $ref = $this->crear();
        $antes = DB::table('puestos_votacion')->count();
        foreach (['<img src=x onerror=alert(1)>', '12', '{{ x }}', '...', 'A1'] as $nombre) {
            $this->datos($ref, [['puesto_nuevo' => ['nombre' => $nombre, 'municipio_id' => $this->bucaramanga, 'comuna_id' => $this->comuna1], 'mesas' => 1]])
                ->assertStatus(422)
                ->assertJsonPath('errors', fn ($e) => str_starts_with($e['datos.0.puesto_nuevo'][0] ?? '', 'Escribe'), $nombre);
        }
        $this->assertSame($antes, DB::table('puestos_votacion')->count());
        $this->datos($ref, [['puesto_nuevo' => ['nombre' => 'Colegio Nuestra Señora del Rosario Sede B (Nº 2)', 'municipio_id' => $this->bucaramanga, 'comuna_id' => $this->comuna1], 'mesas' => 1]])->assertOk();
    }

    public function test_a_deleted_reference_of_this_campaign_falls_back_to_the_principal(): void
    {
        $principal = $this->crear(['nombre' => 'Alcaldía 2023', 'anio' => 2023]);
        $otra = $this->crear(['nombre' => 'Atípica 2025', 'anio' => 2025]);
        $this->actingAs($this->user)->deleteJson($this->url($this->bga, "/{$otra}"))->assertOk();
        // F5 or an old link with the deleted one: the campaign opens with the principal, not a 404.
        $this->actingAs($this->user)->getJson("/campanas-electorales/{$this->bga->id}?referencia={$otra}")->assertOk()
            ->assertJsonPath('data.referencia.id', $principal);
    }

    public function test_two_similar_new_puestos_in_one_batch_save_nothing(): void
    {
        $ref = $this->crear();
        $antes = DB::table('puestos_votacion')->count();
        $nuevo = fn (string $nombre) => ['puesto_nuevo' => ['nombre' => $nombre, 'municipio_id' => $this->bucaramanga, 'comuna_id' => $this->comuna1], 'mesas' => 1];

        $this->datos($ref, [$nuevo('Colegio Nuevo Sol'), $nuevo('Colegio Nuevo Sool')])->assertStatus(422)
            ->assertJsonPath('errors', ['datos.1.puesto_nuevo' => ['¿Es «COLEGIO NUEVO SOL»? Escribe ese nombre exacto.']]);
        $this->datos($ref, [$nuevo('Colegio Nuevo Sol'), $nuevo('colegio  nuevo sol')])->assertStatus(422)
            ->assertJsonPath('errors', ['datos.1.puesto_nuevo' => ['El puesto «COLEGIO NUEVO SOL» está repetido.']]);
        $this->assertSame($antes, DB::table('puestos_votacion')->count());
        $this->assertSame([], $this->valores($ref));
    }

    public function test_an_item_names_a_single_target(): void
    {
        $ref = $this->crear();
        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'puesto_votacion_id' => $this->inem, 'mesas' => 1]])->assertStatus(422)
            ->assertJsonPath('errors', ['datos.0.geographic_unit_id' => ['Elige un solo destino: un territorio, un puesto o un puesto nuevo.']]);
        $this->datos($ref, [['puesto_votacion_id' => $this->inem, 'puesto_nuevo' => ['nombre' => 'Otro', 'municipio_id' => $this->bucaramanga, 'comuna_id' => $this->comuna1], 'mesas' => 1]])
            ->assertStatus(422)->assertJsonValidationErrors('datos.0.puesto_votacion_id');
        $this->assertSame([], $this->valores($ref));
    }

    public function test_choosing_a_reference_reloads_only_the_reference_props(): void
    {
        $primera = $this->crear();
        $segunda = $this->crear(['nombre' => 'Atípica 2025', 'anio' => 2025]);
        $this->datos($segunda, [['geographic_unit_id' => $this->comuna1, 'habilitados' => 100, 'votaron' => 77]])->assertOk();

        $json = array_keys($this->actingAs($this->user)->getJson("/campanas-electorales/{$this->bga->id}")->json('data'));
        $this->actingAs($this->user)->get("/campanas-electorales/{$this->bga->id}")->assertOk()
            ->assertInertia(function (AssertableInertia $p) use ($json, $primera) {
                $props = array_keys($p->toArray()['props']);
                $this->assertSame([], array_values(array_diff($json, $props)), 'the page gets every key of the JSON');
                $p->where('referencia.id', $primera)
                    ->reloadOnly(['referencias', 'referencia'], fn (AssertableInertia $r) => $r->missing('filas')->missing('totales')->missing('campana')
                        ->has('referencias', 2)->where('referencia.id', $primera));
            });

        $this->actingAs($this->user)->get("/campanas-electorales/{$this->bga->id}?referencia={$segunda}")
            ->assertInertia(function (AssertableInertia $p) use ($segunda) {
                // The partial reload never builds the detail (no suggestions from results); since R3 the comparison reads
                // the goals once and the fichas once, grouped.
                $sql = [];
                DB::listen(function ($q) use (&$sql) {
                    $sql[] = $q->sql;
                });
                $p->reloadOnly(['referencias', 'referencia'], fn (AssertableInertia $r) => $r
                    ->missing('filas')->where('referencia.id', $segunda)->where("referencia.filas_por_unidad.{$this->comuna1}.votaron", 77)
                    ->where("referencia.unidades.{$this->comuna1}.comparativo.votaron", 77));
                $this->assertNotSame([], $sql);
                $this->assertCount(1, array_filter($sql, fn ($s) => str_contains($s, 'electoral_campaign_goals')));
                $this->assertCount(1, array_filter($sql, fn ($s) => str_contains($s, '"lideres"')));
                $this->assertSame([], array_values(array_filter($sql, fn ($s) => str_contains($s, 'electoral_results'))));
            });
    }

    public function test_a_jal_only_reaches_the_puestos_of_its_comuna(): void
    {
        $jal = $this->campana(['name' => 'JAL Comuna 1', 'cargo' => 'jal', 'scope_level' => 'comuna'], [$this->comuna1]);
        $ref = $this->crear([], $jal);
        $otraComuna = DB::table('puestos_votacion')->where('comuna_unit_id', $this->comuna2)->value('id');
        $this->datos($ref, [['puesto_votacion_id' => $otraComuna, 'mesas' => 1]], null, $jal)->assertStatus(422)
            ->assertJsonValidationErrors('datos.0.puesto_votacion_id');
        $this->datos($ref, [['puesto_nuevo' => ['nombre' => 'Nuevo de la dos', 'municipio_id' => $this->bucaramanga, 'comuna_id' => $this->comuna2], 'mesas' => 1]], null, $jal)
            ->assertStatus(422)->assertJsonPath('errors', fn ($e) => ($e['datos.0.puesto_nuevo'][0] ?? null) === 'Esa comuna no es de esta campaña.');
        $this->datos($ref, [['geographic_unit_id' => $this->bucaramanga, 'mesas' => 1]], null, $jal)->assertStatus(422);
        // The comuna of a JAL is the sum of its puestos too: it may repeat the sum, never write another figure.
        $this->datos($ref, [['puesto_votacion_id' => $this->inem, 'mesas' => 7], ['geographic_unit_id' => $this->comuna1, 'mesas' => 9]], null, $jal)
            ->assertStatus(422)->assertJsonPath('errors', ['datos.1.mesas' => ['Comuna 1 - Norte suma 7 mesas en sus puestos, no 9. Esa fila se calcula sola: deja vacía la casilla o corrige los puestos.']]);
        $this->datos($ref, [['puesto_votacion_id' => $this->inem, 'mesas' => 7], ['geographic_unit_id' => $this->comuna1, 'mesas' => 7]], null, $jal)->assertOk();
        $this->assertSame(['puestos' => 1, 'mesas' => 7], array_map('intval', array_intersect_key($this->fila($ref, 'geographic_unit_id', $this->comuna1), ['puestos' => 0, 'mesas' => 0])));
    }

    // ---------------------------------------------------------------- bottom-up sums (2026-12-03)

    public function test_three_puestos_make_their_comuna_and_the_comunas_make_the_municipio(): void
    {
        $p2 = $this->puesto('Colegio La Salle', $this->comuna1);
        $p3 = $this->puesto('Escuela Norte Bajo', $this->comuna1);
        $ref = $this->crear();
        $this->datos($ref, [
            ['puesto_votacion_id' => $this->inem, 'mesas' => 22, 'habilitados' => 7900, 'hombres' => 3700, 'mujeres' => 4200, 'votaron' => 5100],
            ['puesto_votacion_id' => $p2, 'mesas' => 10, 'habilitados' => 3000, 'votaron' => 2000],
            ['puesto_votacion_id' => $p3, 'mesas' => 8],
            ['geographic_unit_id' => $this->comuna2, 'mesas' => 40, 'habilitados' => 12000, 'votaron' => 9000],
        ])->assertOk()->assertJsonPath('data.cambiadas', 4)->assertJsonPath('data.recalculadas', 2);

        // In the database, in the same transaction: the comuna is the sum of its 3 puestos (each field over those that
        // have it) and Bucaramanga the sum of its comunas; «puestos» counts the puestos with figures.
        $c1 = $this->fila($ref, 'geographic_unit_id', $this->comuna1);
        $this->assertSame([3, 40, 10900, 3700, 4200, 7100], array_map(fn ($c) => $c1[$c] === null ? null : (int) $c1[$c], ['puestos', 'mesas', 'habilitados', 'hombres', 'mujeres', 'votaron']));
        $bga = $this->fila($ref, 'geographic_unit_id', $this->bucaramanga);
        $this->assertSame([3, 80, 22900, 16100], array_map(fn ($c) => (int) $bga[$c], ['puestos', 'mesas', 'habilitados', 'votaron']));

        // The screen and the Detalle say the same, marked as sums.
        $pantalla = $this->actingAs($this->user)->get($this->url($this->bga, "/{$ref}/editar"))->assertOk();
        $pantalla->assertInertia(fn (AssertableInertia $p) => $p->where('filas', function ($filas) {
            $c1 = collect($filas)->firstWhere('id', $this->comuna1);
            $c2 = collect($filas)->firstWhere('id', $this->comuna2);

            return $c1['calculado'] === true && $c1['valores']['mesas'] === 40 && $c1['suma']['campos']['habilitados'] === 2
                && $c1['suma']['de'] === 3 && $c2['calculado'] === false && $c2['valores']['mesas'] === 40;
        })->etc());
        $u = $this->actingAs($this->user)->getJson("/campanas-electorales/{$this->bga->id}")->assertOk()->json('data.referencia');
        $this->assertSame(80, $u['filas_por_unidad'][$this->bucaramanga]['mesas']);
        $this->assertSame(80, $u['unidades'][$this->bucaramanga]['valores']['mesas']);
        $this->assertArrayNotHasKey('avisos', $u);

        // Changing a puesto moves both sums; emptying every puesto of the comuna removes its sum (vacío, never 0).
        $this->datos($ref, [['puesto_votacion_id' => $p3, 'mesas' => 18]])->assertOk()->assertJsonPath('data.recalculadas', 2);
        $this->assertSame(90, (int) $this->fila($ref, 'geographic_unit_id', $this->bucaramanga)['mesas']);
        $this->datos($ref, [
            ['puesto_votacion_id' => $this->inem, 'mesas' => null, 'habilitados' => null, 'hombres' => null, 'mujeres' => null, 'votaron' => null],
            ['puesto_votacion_id' => $p2, 'mesas' => null, 'habilitados' => null, 'votaron' => null],
            ['puesto_votacion_id' => $p3, 'mesas' => null],
        ])->assertOk();
        $this->assertNull($this->fila($ref, 'geographic_unit_id', $this->comuna1));
        $bga = $this->fila($ref, 'geographic_unit_id', $this->bucaramanga);
        $this->assertSame([null, 40, 12000, 9000], array_map(fn ($c) => $bga[$c] === null ? null : (int) $bga[$c], ['puestos', 'mesas', 'habilitados', 'votaron']));
        // Now the comuna has no puesto with figures: it is typed again.
        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'mesas' => 30]])->assertOk();
        $this->assertSame(70, (int) $this->fila($ref, 'geographic_unit_id', $this->bucaramanga)['mesas']);
        $this->assertNull($this->fila($ref, 'geographic_unit_id', $this->comuna1)['votaron'], 'the old sum does not come back as typed');
    }

    public function test_writing_a_sum_by_hand_is_a_422_and_saves_nothing(): void
    {
        $ref = $this->crear();
        $this->datos($ref, [['puesto_votacion_id' => $this->inem, 'mesas' => 22, 'habilitados' => 7900, 'votaron' => 5100]])->assertOk();
        $antes = $this->valores($ref);

        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'mesas' => 98, 'votaron' => 5100]])->assertStatus(422)
            ->assertJsonPath('errors', ['datos.0.mesas' => ['Comuna 1 - Norte suma 22 mesas en sus puestos, no 98. Esa fila se calcula sola: deja vacía la casilla o corrige los puestos.']]);
        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'hombres' => 9000]])->assertStatus(422)
            ->assertJsonPath('errors', ['datos.0.hombres' => ['Comuna 1 - Norte se calcula de sus puestos y ninguno tiene hombres: deja vacía esa casilla o escribe la cifra en sus puestos.']]);
        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'votaron' => null]])->assertStatus(422)
            ->assertJsonValidationErrors('datos.0.votaron');
        $this->datos($ref, [['geographic_unit_id' => $this->bucaramanga, 'votaron' => 6000]])->assertStatus(422)
            ->assertJsonPath('errors', ['datos.0.votaron' => ['Bucaramanga suma 5.100 que votaron en sus comunas, no 6.000. Esa fila se calcula sola: deja vacía la casilla o corrige las comunas.']]);
        // A comuna typed in the same batch as its puestos: the puestos win, the comuna figure is refused.
        $this->datos($ref, [['puesto_votacion_id' => $this->inem, 'mesas' => 30], ['geographic_unit_id' => $this->comuna1, 'mesas' => 22]])->assertStatus(422)
            ->assertJsonValidationErrors('datos.1.mesas');
        $this->assertSame($antes, $this->valores($ref));

        // Repeating the sum is no change.
        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'mesas' => 22, 'puestos' => 1]])->assertOk()->assertJsonPath('data.cambiadas', 0);
        $this->assertSame($antes, $this->valores($ref));

        // Emptying its puestos and typing the comuna in the same batch: only what is typed stays (never the old sum).
        $this->datos($ref, [['puesto_votacion_id' => $this->inem, 'mesas' => null, 'habilitados' => null, 'votaron' => null], ['geographic_unit_id' => $this->comuna1, 'mesas' => 30]])->assertOk();
        $c1 = $this->fila($ref, 'geographic_unit_id', $this->comuna1);
        $this->assertSame([null, 30, null], [$c1['puestos'], (int) $c1['mesas'], $c1['votaron']]);
        $this->assertSame(30, (int) $this->fila($ref, 'geographic_unit_id', $this->bucaramanga)['mesas']);
    }

    public function test_a_puesto_without_comuna_in_a_municipio_with_comunas_belongs_to_no_sum(): void
    {
        $ref = $this->crear();
        $this->datos($ref, [['puesto_votacion_id' => $this->sinComuna, 'mesas' => 5]])->assertStatus(422)
            ->assertJsonPath('errors', ['datos.0.puesto_votacion_id' => ['El puesto «CÁRCEL MODELO» no tiene comuna en la lista común: sus cifras no sumarían en ninguna comuna. Escríbelas en el puesto de su comuna.']]);
        $this->assertSame([], $this->valores($ref));

        // Figures saved on it before the rule: kept as they are, never changed, can be removed; the template does not offer them.
        DB::table('electoral_campaign_reference_values')->insert(['id' => (string) Str::uuid(), 'electoral_campaign_reference_id' => $ref,
            'puesto_votacion_id' => $this->sinComuna, 'mesas' => 5, 'created_at' => now(), 'updated_at' => now()]);
        $this->datos($ref, [['puesto_votacion_id' => $this->sinComuna, 'mesas' => 5]])->assertOk()->assertJsonPath('data.cambiadas', 0);
        $this->datos($ref, [['puesto_votacion_id' => $this->sinComuna, 'mesas' => 6]])->assertStatus(422)->assertJsonValidationErrors('datos.0.puesto_votacion_id');
        $rows = $this->leerXlsx($this->actingAs($this->user)->get($this->url($this->bga, "/{$ref}/plantilla"))->assertOk()->streamedContent());
        $this->assertSame(['PUESTO', '68001', 'Bucaramanga', 'CÁRCEL MODELO', '', '', '', '', '', '', PlantillaReferencia::SIN_COMUNA], $rows[2]);
        $this->datos($ref, [['puesto_votacion_id' => $this->sinComuna, 'mesas' => null]])->assertOk()->assertJsonPath('data.cambiadas', 1);
        $this->assertSame([], $this->valores($ref));

        // A municipio without comunas adds up its puestos.
        $giron = $this->campana(['name' => 'Alcaldía Girón', 'cargo' => 'alcaldia', 'scope_level' => 'municipality'], [$this->giron]);
        $refG = $this->crear([], $giron);
        $p = $this->puesto('Colegio Gironés', null, [], $this->giron);
        $this->datos($refG, [['puesto_votacion_id' => $p, 'mesas' => 12]], null, $giron)->assertOk()->assertJsonPath('data.recalculadas', 1);
        $this->assertSame([1, 12], [(int) $this->fila($refG, 'geographic_unit_id', $this->giron)['puestos'], (int) $this->fila($refG, 'geographic_unit_id', $this->giron)['mesas']]);
    }

    public function test_a_save_mends_an_old_row_that_did_not_add_up(): void
    {
        $ref = $this->crear();
        // Saved before the bottom-up rule: a comuna that says 23.000 while its puesto says 22.410.
        foreach ([['geographic_unit_id' => $this->comuna1, 'votaron' => 23000], ['puesto_votacion_id' => $this->inem, 'votaron' => 22410]] as $v) {
            DB::table('electoral_campaign_reference_values')->insert($v + ['id' => (string) Str::uuid(), 'electoral_campaign_reference_id' => $ref,
                'created_at' => now(), 'updated_at' => now()]);
        }
        // What is read already adds up.
        $u = $this->actingAs($this->user)->getJson("/campanas-electorales/{$this->bga->id}")->assertOk()->json('data.referencia.unidades');
        $this->assertSame(22410, $u[$this->comuna1]['valores']['votaron']);
        $this->assertSame(22410, $u[$this->bucaramanga]['valores']['votaron']);

        // Any save writes the sums.
        $this->datos($ref, [['geographic_unit_id' => $this->corregimiento1, 'mesas' => 3]])->assertOk()->assertJsonPath('data.recalculadas', 2);
        $this->assertSame(22410, (int) $this->fila($ref, 'geographic_unit_id', $this->comuna1)['votaron']);
        $this->assertSame(22410, (int) $this->fila($ref, 'geographic_unit_id', $this->bucaramanga)['votaron']);
    }

    // ---------------------------------------------------------------- access

    public function test_only_who_manages_the_own_group_writes(): void
    {
        $ref = $this->crear();
        $viewer = $this->viewer();
        $this->actingAs($viewer)->postJson($this->url($this->bga), ['nombre' => 'Otra', 'anio' => 2023])->assertForbidden();
        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'mesas' => 1]], $viewer)->assertForbidden();
        $this->actingAs($viewer)->get($this->url($this->bga, "/{$ref}/editar"))->assertRedirect('/');
        $this->actingAs($viewer)->getJson("/campanas-electorales/{$this->bga->id}")->assertOk()->assertJsonPath('data.referencia.id', $ref);

        $conTerritorio = $this->manager($this->cd, [$this->bucaramanga]);
        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'mesas' => 1]], $conTerritorio)->assertForbidden()
            ->assertJsonPath('message', ElectoralCampaignAccess::CON_TERRITORIO);
        $this->actingAs($conTerritorio)->deleteJson($this->url($this->bga, "/{$ref}"))->assertForbidden();

        $deX = $this->campana(['name' => 'De Alejandro', 'cargo' => 'alcaldia', 'scope_level' => 'municipality'], [$this->bucaramanga], $this->campX);
        $refX = $this->crear([], $deX, $this->manager($this->campX));
        $this->actingAs($this->user)->postJson($this->url($deX), ['nombre' => 'Desde el CD', 'anio' => 2023])->assertForbidden()
            ->assertJsonPath('message', ElectoralCampaignAccess::OTRO_GRUPO);
        $super = $this->superadmin();
        $this->actingAs($super)->withSession([CurrentCampaign::VISTA_SESSION_KEY => [$this->campX]])
            ->putJson($this->url($deX, "/{$refX}/datos"), ['datos' => [['geographic_unit_id' => $this->comuna1, 'mesas' => 1]]])
            ->assertForbidden()->assertJsonPath('message', ElectoralCampaignAccess::OTRO_GRUPO);

        $otro = $this->manager($this->campY);
        $this->actingAs($otro)->getJson("/campanas-electorales/{$this->bga->id}?referencia={$ref}")->assertNotFound();
        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'mesas' => 1]], $otro)->assertNotFound();

        $this->assertSame([], $this->valores($ref));
        $this->assertSame(['Alcaldía 2023'], ElectoralCampaignReference::where('electoral_campaign_id', $this->bga->id)->pluck('nombre')->all());
    }

    public function test_a_reference_of_another_campaign_is_a_404(): void
    {
        $otra = $this->campana(['name' => 'Concejo Bucaramanga', 'cargo' => 'concejo', 'scope_level' => 'municipality'], [$this->bucaramanga]);
        $ajena = $this->crear([], $otra);
        $this->crear();
        $base = $this->url($this->bga, "/{$ajena}");
        $this->actingAs($this->user)->getJson("/campanas-electorales/{$this->bga->id}?referencia={$ajena}")->assertNotFound();
        $this->actingAs($this->user)->getJson("/campanas-electorales/{$this->bga->id}?referencia=no-es-uuid")->assertNotFound();
        $this->actingAs($this->user)->putJson($base, ['nombre' => 'Robada', 'anio' => 2023])->assertNotFound();
        $this->actingAs($this->user)->deleteJson($base)->assertNotFound();
        $this->actingAs($this->user)->putJson("{$base}/datos", ['datos' => [['geographic_unit_id' => $this->comuna1, 'mesas' => 1]]])->assertNotFound();
        $this->actingAs($this->user)->get("{$base}/plantilla")->assertNotFound();
        $this->actingAs($this->user)->get("{$base}/editar")->assertNotFound();
        $this->assertSame('Alcaldía 2023', ElectoralCampaignReference::find($ajena)->nombre);
    }

    public function test_an_archived_campaign_changes_nothing(): void
    {
        $ref = $this->crear();
        $this->bga->forceFill(['status' => ElectoralCampaign::ARCHIVED, 'archived_at' => now()])->save();
        $msg = ElectoralCampaignAccess::ARCHIVADA;
        $this->actingAs($this->user)->postJson($this->url($this->bga), ['nombre' => 'Otra', 'anio' => 2023])->assertStatus(422)->assertJsonPath('message', $msg);
        $this->actingAs($this->user)->putJson($this->url($this->bga, "/{$ref}"), ['nombre' => 'Otra', 'anio' => 2023])->assertStatus(422)->assertJsonPath('message', $msg);
        $this->actingAs($this->user)->deleteJson($this->url($this->bga, "/{$ref}"))->assertStatus(422)->assertJsonPath('message', $msg);
        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'mesas' => 1]])->assertStatus(422)->assertJsonPath('message', $msg);
        $this->actingAs($this->user)->post($this->url($this->bga, "/{$ref}/importar"), ['archivo' => $this->xlsx([['NIVEL']])], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('message', $msg);
        $this->actingAs($this->user)->get($this->url($this->bga, "/{$ref}/editar"))->assertRedirect("/campanas-electorales/{$this->bga->id}");
        $this->assertSame([], $this->valores($ref));
        $this->assertSame('Alcaldía 2023', ElectoralCampaignReference::find($ref)->nombre);
    }

    public function test_a_territory_user_sees_only_its_rows(): void
    {
        $dep = $this->campana(['name' => 'Gobernación', 'cargo' => 'gobernacion', 'scope_level' => 'department']);
        $ref = $this->crear([], $dep);
        $this->datos($ref, [['geographic_unit_id' => $this->giron, 'habilitados' => 50, 'votaron' => 10], ['geographic_unit_id' => $this->comuna1, 'habilitados' => 50, 'votaron' => 20]], null, $dep)->assertOk();

        $giron = $this->viewer($this->cd, [$this->giron]);
        $filas = $this->actingAs($giron)->getJson("/campanas-electorales/{$dep->id}")->assertOk()->json('data.referencia.filas_por_unidad');
        $this->assertSame([$this->giron], array_keys($filas));
    }

    public function test_the_routes_are_hidden_with_the_module_off(): void
    {
        $ref = $this->crear();
        $this->flag(false);
        $super = $this->superadmin();
        $this->actingAs($super)->postJson($this->url($this->bga), ['nombre' => 'X', 'anio' => 2023])->assertNotFound();
        $this->actingAs($super)->putJson($this->url($this->bga, "/{$ref}/datos"), ['datos' => [['geographic_unit_id' => $this->comuna1, 'mesas' => 1]]])->assertNotFound();
        $this->actingAs($super)->get($this->url($this->bga, "/{$ref}/plantilla"))->assertNotFound();
        $this->actingAs($super)->get($this->url($this->bga, "/{$ref}/editar"))->assertNotFound();
    }

    // ---------------------------------------------------------------- history and screen

    public function test_the_history_says_what_changed(): void
    {
        $ref = $this->crear();
        $this->datos($ref, [['geographic_unit_id' => $this->comuna2, 'habilitados' => 31000, 'votaron' => 23000],
            ['puesto_nuevo' => ['nombre' => 'Colegio Nuevo Sol', 'municipio_id' => $this->bucaramanga, 'comuna_id' => $this->comuna1], 'mesas' => 4]])->assertOk();
        $h = collect($this->actingAs($this->user)->getJson("/campanas-electorales/{$this->bga->id}/historial")->assertOk()->json('data'));

        $this->assertNotNull($h->firstWhere('accion_label', 'Referencia creada · Alcaldía 2023'));
        $guardados = $h->firstWhere('accion_label', 'Datos de referencia guardados · Alcaldía 2023');
        $this->assertContains(['territorio' => 'Comuna 2 - Nororiental', 'campo' => 'votaron', 'campo_label' => 'Votaron', 'antes' => null, 'despues' => 23000], $guardados['cambios']);
        $this->assertContains(['territorio' => 'Puesto COLEGIO NUEVO SOL', 'campo' => 'mesas', 'campo_label' => 'Mesas', 'antes' => null, 'despues' => 4], $guardados['cambios']);
        // The sums the save worked out are in the history too.
        $this->assertContains(['territorio' => 'Comuna 1 - Norte', 'campo' => 'mesas', 'campo_label' => 'Mesas', 'antes' => null, 'despues' => 4], $guardados['cambios']);
        $this->assertContains(['territorio' => 'Bucaramanga', 'campo' => 'votaron', 'campo_label' => 'Votaron', 'antes' => null, 'despues' => 23000], $guardados['cambios']);
        $this->assertNotNull($h->firstWhere('accion_label', 'Puesto de votación agregado a la lista común · Alcaldía 2023'));

        $this->actingAs($this->user)->deleteJson($this->url($this->bga, "/{$ref}"))->assertOk();
        $borrado = DB::table('audit_logs')->where('action', 'electoral_campaign.reference.deleted')->sole();
        $this->assertCount(4, json_decode($borrado->before_state, true)['valores'], 'comuna 2, the new puesto and the sums of comuna 1 and Bucaramanga');
        $this->assertSame(0, DB::table('electoral_campaign_reference_values')->count());
        $this->assertSame(1, DB::table('puestos_votacion')->where('fuente', 'digitado campañas')->count(), 'the created puesto stays in the common list');
    }

    public function test_the_typing_screen_has_territories_and_puestos(): void
    {
        $ref = $this->crear();
        $this->datos($ref, [['puesto_votacion_id' => $this->inem, 'habilitados' => 10, 'votaron' => 5]])->assertOk();
        $this->actingAs($this->user)->get($this->url($this->bga, "/{$ref}/editar"))->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->component('CampanasElectorales/Referencia')
                ->where('referencia.id', $ref)
                ->has('filas', 4)
                ->where('filas.0.con_comunas', true)
                ->has('puestos', 3)
                ->where('puestos', fn ($puestos) => collect($puestos)->firstWhere('id', $this->inem)['valores']['votaron'] === 5)
                ->where('limites.lote', 300));
    }

    // ---------------------------------------------------------------- Excel

    public function test_the_template_has_every_territory_and_puesto_with_the_saved_figures(): void
    {
        $ref = $this->crear();
        $this->datos($ref, [['geographic_unit_id' => $this->comuna2, 'habilitados' => 12000, 'votaron' => 9000], ['puesto_votacion_id' => $this->inem, 'mesas' => 22]])->assertOk();
        $res = $this->actingAs($this->user)->get($this->url($this->bga, "/{$ref}/plantilla"))->assertOk();
        $rows = $this->leerXlsx($res->streamedContent());

        $this->assertSame(['NIVEL', 'CÓDIGO', 'MUNICIPIO', 'TERRITORIO / PUESTO', 'PUESTOS', 'MESAS', 'HABILITADOS', 'HOMBRES', 'MUJERES', 'VOTARON', 'NOTA'], $rows[0]);
        $this->assertCount(1 + 1 + 3 + 3, $rows, 'header + municipio + 2 comunas and 1 corregimiento + 3 puestos');
        $this->assertSame(['MUNICIPIO', '68001', 'Bucaramanga', 'Bucaramanga', 1, 22, 12000, '', '', 9000,
            'Se calcula sola: suma de 2 comunas. Si cambias sus comunas, deja esta fila como está o vacía.'], $rows[1]);
        $this->assertSame(['PUESTO', '68001', 'Bucaramanga', 'CÁRCEL MODELO', '', '', '', '', '', '', PlantillaReferencia::SIN_COMUNA], $rows[2]);
        $this->assertSame(['COMUNA', '68001-C01', 'Bucaramanga', 'Comuna 1 - Norte', 1, 22], array_slice($rows[3], 0, 6));
        $this->assertSame(['PUESTO', '68001-C01', 'Bucaramanga', 'IE INEM CUSTODIO GARCÍA ROVIRA SEDE A', '', 22], array_slice($rows[4], 0, 6));
        $this->assertSame(['COMUNA', '68001-C02', 'Bucaramanga', 'Comuna 2 - Nororiental', '', '', 12000, '', '', 9000,
            'Se calcula sola si escribes sus puestos; si no, escríbela aquí.'], $rows[5]);
        $this->assertTrue(DB::table('audit_logs')->where('action', 'electoral_campaign.reference.template_downloaded')->exists());

        $this->actingAs($this->viewer())->get($this->url($this->bga, "/{$ref}/plantilla"))->assertRedirect('/');
    }

    public function test_the_import_loads_figures_and_new_puestos(): void
    {
        $ref = $this->crear();
        $archivo = $this->xlsx([
            ['NIVEL', 'CÓDIGO', 'MUNICIPIO', 'TERRITORIO / PUESTO', 'PUESTOS', 'MESAS', 'HABILITADOS', 'HOMBRES', 'MUJERES', 'VOTARON', 'NOTA'],
            ['MUNICIPIO', '68001', 'Bucaramanga', 'Bucaramanga', null, null, null, null, null, null, 'Se calcula sola si escribes sus comunas o puestos'],
            ['COMUNA', '68001-C01', 'Bucaramanga', 'Comuna 1 - Norte', null, null, null, null, null, null],
            ['PUESTO', '68001-C01', 'Bucaramanga', 'IE INEM Custodio García Rovira Sede A', null, 22, 7900, 3700, 4200, 5100],
            ['PUESTO', '68001-C01', 'Bucaramanga', 'Puesto nuevo escrito por el equipo', null, 4, 1200, 560, 640, 700],
            ['COMUNA', '68001-C02', 'Bucaramanga', 'Comuna 2 - Nororiental', 1, 40, 12000, null, null, 9000],
        ]);
        $this->actingAs($this->user)->post($this->url($this->bga, "/{$ref}/importar"), ['archivo' => $archivo], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.cambiadas', 3)
            ->assertJsonPath('message', 'Se cargaron 3 filas (1 puesto nuevo: PUESTO NUEVO ESCRITO POR EL EQUIPO). Se actualizaron 2 sumas.');

        $this->assertSame(5100, (int) $this->fila($ref, 'puesto_votacion_id', $this->inem)['votaron']);
        $this->assertSame([2, 26, 5800], array_map('intval', array_values(array_intersect_key($this->fila($ref, 'geographic_unit_id', $this->comuna1), ['puestos' => 0, 'mesas' => 0, 'votaron' => 0]))));
        $this->assertSame(14800, (int) $this->fila($ref, 'geographic_unit_id', $this->bucaramanga)['votaron']);
        $nuevo = DB::table('puestos_votacion')->where('fuente', 'digitado campañas')->sole();
        $this->assertSame($this->comuna1, $nuevo->comuna_unit_id);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'electoral_campaign.reference.data.imported')->count());
    }

    public function test_votaron_needs_habilitados_in_the_api_and_the_excel_and_a_sum_never_passes_them(): void
    {
        $ref = $this->crear();
        $this->datos($ref, [['puesto_votacion_id' => $this->inem, 'mesas' => 3, 'votaron' => 999999]])->assertStatus(422)
            ->assertJsonPath('errors', ['datos.0.votaron' => ['Escribe los habilitados (o hombres y mujeres) para poder escribir los que votaron.']]);
        $this->datos($ref, [['geographic_unit_id' => $this->corregimiento1, 'votaron' => 10]])->assertStatus(422)->assertJsonValidationErrors('datos.0.votaron');
        // Hombres and mujeres are enough: habilitados is their sum.
        $this->datos($ref, [['geographic_unit_id' => $this->corregimiento1, 'hombres' => 6, 'mujeres' => 6, 'votaron' => 10]])->assertOk();

        $archivo = $this->xlsx([
            ['NIVEL', 'CÓDIGO', 'MUNICIPIO', 'TERRITORIO / PUESTO', 'PUESTOS', 'MESAS', 'HABILITADOS', 'HOMBRES', 'MUJERES', 'VOTARON'],
            ['PUESTO', '68001-C01', 'Bucaramanga', 'IE INEM Custodio García Rovira Sede A', null, 3, null, null, null, 999999],
        ]);
        $this->actingAs($this->user)->post($this->url($this->bga, "/{$ref}/importar"), ['archivo' => $archivo], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('errors.archivo', ['Fila 2: Escribe los habilitados (o hombres y mujeres) para poder escribir los que votaron.']);
        $this->assertNull($this->fila($ref, 'puesto_votacion_id', $this->inem));

        // Safety net: rows saved before the rule (votaron without habilitados) cannot make a sum with more votaron.
        $otro = $this->puesto('Colegio La Salle', $this->comuna1);
        DB::table('electoral_campaign_reference_values')->insert(['id' => (string) Str::uuid(), 'electoral_campaign_reference_id' => $ref,
            'puesto_votacion_id' => $this->inem, 'votaron' => 999999, 'created_at' => now(), 'updated_at' => now()]);
        $this->datos($ref, [['puesto_votacion_id' => $otro, 'habilitados' => 100, 'votaron' => 50]])->assertStatus(422)
            ->assertJsonPath('errors.datos.0', 'Comuna 1 - Norte: la suma de los que votaron (1.000.049) pasa la de habilitados (100). Revisa sus puestos.');
    }

    public function test_an_old_row_with_hombres_and_mujeres_but_no_habilitados_sums_them_and_does_not_block(): void
    {
        $ref = $this->crear();
        // Saved before the server filled habilitados = hombres + mujeres.
        DB::table('electoral_campaign_reference_values')->insert(['id' => (string) Str::uuid(), 'electoral_campaign_reference_id' => $ref,
            'puesto_votacion_id' => $this->inem, 'hombres' => 50, 'mujeres' => 50, 'votaron' => 90, 'created_at' => now(), 'updated_at' => now()]);
        $otro = $this->puesto('Colegio La Salle', $this->comuna1);

        // The safety net reads it as 100 habilitados: another puesto of the comuna saves.
        $this->datos($ref, [['puesto_votacion_id' => $otro, 'habilitados' => 10, 'votaron' => 5]])->assertOk();
        $comuna = $this->fila($ref, 'geographic_unit_id', $this->comuna1);
        $this->assertSame(110, (int) $comuna['habilitados']);
        $this->assertSame(95, (int) $comuna['votaron']);
    }

    public function test_hombres_and_mujeres_without_habilitados_save_their_sum_from_the_api_and_the_excel(): void
    {
        $ref = $this->crear();
        $this->datos($ref, [['geographic_unit_id' => $this->corregimiento1, 'hombres' => 40, 'mujeres' => 60, 'votaron' => 90]])->assertOk();
        $this->assertSame(100, (int) $this->fila($ref, 'geographic_unit_id', $this->corregimiento1)['habilitados']);

        $archivo = $this->xlsx([
            ['NIVEL', 'CÓDIGO', 'MUNICIPIO', 'TERRITORIO / PUESTO', 'PUESTOS', 'MESAS', 'HABILITADOS', 'HOMBRES', 'MUJERES', 'VOTARON'],
            ['PUESTO', '68001-C01', 'Bucaramanga', 'IE INEM Custodio García Rovira Sede A', null, 22, null, 3700, 4200, 5100],
        ]);
        $this->actingAs($this->user)->post($this->url($this->bga, "/{$ref}/importar"), ['archivo' => $archivo], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame(7900, (int) $this->fila($ref, 'puesto_votacion_id', $this->inem)['habilitados']);
        $this->assertSame(7900, (int) $this->fila($ref, 'geographic_unit_id', $this->comuna1)['habilitados'], 'and the sum of the comuna counts it');
        // A habilitados that does not match is still refused.
        $this->datos($ref, [['puesto_votacion_id' => $this->inem, 'habilitados' => 8000]])->assertStatus(422)->assertJsonValidationErrors('datos.0.habilitados');
    }

    public function test_an_excel_comuna_that_does_not_add_up_is_a_row_error_and_the_sums_it_was_downloaded_with_are_fine(): void
    {
        $ref = $this->crear();
        $this->datos($ref, [['puesto_votacion_id' => $this->inem, 'mesas' => 22, 'habilitados' => 7900, 'votaron' => 5100]])->assertOk();
        $rows = $this->leerXlsx($this->actingAs($this->user)->get($this->url($this->bga, "/{$ref}/plantilla"))->assertOk()->streamedContent());
        $fila = fn (string $nombre) => collect($rows)->search(fn ($r) => ($r[3] ?? null) === $nombre);
        $c1 = $fila('Comuna 1 - Norte');
        $inem = $fila('IE INEM CUSTODIO GARCÍA ROVIRA SEDE A');
        $this->assertSame([1, 22], [$rows[$c1][4], $rows[$c1][5]], 'the comuna comes with its sum');
        $this->assertStringStartsWith('Se calcula sola: suma de 1 puesto.', $rows[$c1][10]);
        $antes = $this->valores($ref);

        // A comuna typed with another figure than its puestos: «Fila N: … suma X mesas en sus puestos, no Y», nothing saved.
        $mal = $rows;
        $mal[$c1][5] = 30;
        $this->actingAs($this->user)->post($this->url($this->bga, "/{$ref}/importar"), ['archivo' => $this->xlsx($mal)], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('errors.archivo', ['La fila '.($c1 + 1).' es una suma que se calcula sola y no coincide con sus puestos o comunas: escribe solo en los puestos o deja esas filas vacías. Si no las cambiaste, la plantilla está desactualizada: descárgala de nuevo.']);
        $this->assertSame($antes, $this->valores($ref));

        // A puesto changed and the comuna left with the sum it was downloaded with: the sums follow the puesto.
        $bien = $rows;
        $bien[$inem][5] = 25;
        $this->actingAs($this->user)->post($this->url($this->bga, "/{$ref}/importar"), ['archivo' => $this->xlsx($bien)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.cambiadas', 1)->assertJsonPath('data.recalculadas', 2);
        $this->assertSame(25, (int) $this->fila($ref, 'geographic_unit_id', $this->comuna1)['mesas']);
        $this->assertSame(25, (int) $this->fila($ref, 'geographic_unit_id', $this->bucaramanga)['mesas']);
    }

    public function test_an_import_with_errors_says_every_row_and_saves_nothing(): void
    {
        $ref = $this->crear();
        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'mesas' => 5]])->assertOk();
        $antes = $this->valores($ref);
        $cab = ['NIVEL', 'CÓDIGO', 'MUNICIPIO', 'TERRITORIO / PUESTO', 'PUESTOS', 'MESAS', 'HABILITADOS', 'HOMBRES', 'MUJERES', 'VOTARON'];
        $archivo = $this->xlsx([
            $cab,
            ['MUNICIPIO', '68001', 'Bucaramanga', 'Bucaramanga', 88, 1450, null, null, null, null],
            ['COMUNA', '68001-C01', 'Bucaramanga', 'Comuna 1', null, 'abc', null, null, null, null],
            ['VEREDA', '68001-C02', 'Bucaramanga', 'Comuna 2', null, 1, null, null, null, null],
            ['COMUNA', '68307', 'Girón', 'Girón', null, 1, null, null, null, null],
            ['PUESTO', '68001-C01', 'Bucaramanga', 'Colegio Nuevo', 3, 1, null, null, null, null],
            ['PUESTO', '68001-C01', 'Bucaramanga', 'INEM Custodio Garcia Rovira Sede B', null, 1, null, null, null, null],
            ['PUESTO', '68001', 'Bucaramanga', 'Puesto sin comuna', null, 1, null, null, null, null],
            ['COMUNA', '68001-C02', 'Bucaramanga', 'Comuna 2', null, null, 150, 100, 100, null],
            ['PUESTO', '68001-C01', 'Bucaramanga', 'Colegio Santander', null, 1, null, null, null, null],
            ['MUNICIPIO', '68001', 'Bucaramanga', 'Bucaramanga', null, 2, null, null, null, null],
        ]);
        $errores = $this->actingAs($this->user)->post($this->url($this->bga, "/{$ref}/importar"), ['archivo' => $archivo], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('message', 'No se cargó nada. Corrige estas filas:')->json('errors.archivo');

        $this->assertSame([
            'La fila 2 es una suma que se calcula sola y no coincide con sus puestos o comunas: escribe solo en los puestos o deja esas filas vacías. Si no las cambiaste, la plantilla está desactualizada: descárgala de nuevo.',
            'Fila 3: MESAS "abc" no es un número.',
            'Fila 4: NIVEL debe ser MUNICIPIO, COMUNA o PUESTO.',
            'Fila 5: el código 68307 no es de esta campaña.',
            'Fila 6: PUESTOS va solo en el municipio o la comuna, no en un puesto.',
            'Fila 7: ¿Es «IE INEM CUSTODIO GARCÍA ROVIRA SEDE A»? Escribe ese nombre exacto.',
            'Fila 8: Di la comuna o corregimiento del puesto.',
            'Fila 9: hombres + mujeres (200) no da los habilitados (150).',
            'Fila 10: El puesto «COLEGIO SANTANDER» es de Comuna 2 - Nororiental en la lista común; no se cambia desde aquí.',
            'Fila 11: el código 68001 está repetido (fila 2).',
        ], $errores);
        $this->assertSame($antes, $this->valores($ref));
        $this->assertSame(0, DB::table('puestos_votacion')->where('fuente', 'digitado campañas')->count());
    }

    public function test_bad_files_are_refused(): void
    {
        $ref = $this->crear();
        $url = $this->url($this->bga, "/{$ref}/importar");
        $post = fn ($archivo) => $this->actingAs($this->user)->post($url, ['archivo' => $archivo], ['Accept' => 'application/json'])->assertStatus(422);

        $post(UploadedFile::fake()->createWithContent('ref.csv', "NIVEL,CODIGO\n"))->assertJsonPath('errors.archivo.0', 'Sube el archivo .xlsx de la plantilla.');
        $post(UploadedFile::fake()->create('ref.xlsx', 2049))->assertJsonPath('errors.archivo.0', 'El archivo pesa más de 2 MB.');
        $post(UploadedFile::fake()->createWithContent('ref.xlsx', 'esto no es un excel'))
            ->assertJsonPath('errors.archivo.0', 'No pudimos leer el archivo: sube el .xlsx de la plantilla.');
        $post($this->xlsx([]))->assertJsonPath('errors.archivo.0', 'El archivo está vacío: usa la plantilla de la referencia.');
        $post($this->xlsx([['CODIGO', 'VOTOS META'], ['68001', 5]]))->assertJsonPath('errors.archivo.0', fn ($m) => str_starts_with($m, 'La primera fila debe tener'));
        $post($this->xlsx([['NIVEL', 'CÓDIGO', 'TERRITORIO / PUESTO', 'MESAS'], ['MUNICIPIO', '68001', 'Bucaramanga', null]]))
            ->assertJsonPath('errors.archivo.0', 'El archivo no trae cifras para cargar: escríbelas en las columnas de cifras.');
        $this->assertSame([], $this->valores($ref));
    }

    // ---------------------------------------------------------------- helpers

    private function xlsx(array $rows): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'ref').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues($row));
        }
        $writer->close();

        return new UploadedFile($path, 'referencia.xlsx', null, null, true);
    }

    private function leerXlsx(string $content): array
    {
        $path = tempnam(sys_get_temp_dir(), 'plantilla').'.xlsx';
        file_put_contents($path, $content);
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

        return $rows;
    }
}
