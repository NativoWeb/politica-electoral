<?php

namespace Tests\Feature;

use App\Models\ElectoralCampaign;
use App\Models\ElectoralCampaignReference;
use App\Models\User;
use App\Services\CampanasElectorales\ElectoralCampaignAccess;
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
        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'mesas' => 0, 'votaron' => 100]])->assertOk();
        $this->assertSame(0, (int) $this->fila($ref, 'geographic_unit_id', $this->comuna1)['mesas'], 'a 0 written is kept');

        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'votaron' => 120]])->assertOk();
        $fila = $this->fila($ref, 'geographic_unit_id', $this->comuna1);
        $this->assertSame([0, 120], [(int) $fila['mesas'], (int) $fila['votaron']]);

        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'mesas' => null]])->assertOk();
        $this->assertNull($this->fila($ref, 'geographic_unit_id', $this->comuna1)['mesas']);

        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'votaron' => null]])->assertOk();
        $this->assertNull($this->fila($ref, 'geographic_unit_id', $this->comuna1));
    }

    public function test_the_same_batch_twice_is_one_row_and_one_audit(): void
    {
        $ref = $this->crear();
        $lote = [['geographic_unit_id' => $this->bucaramanga, 'puestos' => 88, 'votaron' => 260000]];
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
        $lote = [];
        foreach ([$this->bucaramanga, $this->comuna1, $this->comuna2, $this->corregimiento1] as $u) {
            $lote[] = ['geographic_unit_id' => $u, 'mesas' => 10];
        }
        $lote[] = ['puesto_votacion_id' => $this->inem, 'mesas' => 5];
        $lote[] = ['puesto_votacion_id' => $this->sinComuna, 'mesas' => 5];
        $lote[] = ['puesto_nuevo' => ['nombre' => 'Escuela Normal Superior', 'municipio_id' => $this->bucaramanga, 'comuna_id' => $this->comuna2], 'mesas' => 3];
        $lote[] = ['geographic_unit_id' => $this->giron, 'mesas' => 1];
        $this->datos($ref, $lote)->assertStatus(422)->assertJsonPath('errors', fn ($e) => ($e['datos.7.geographic_unit_id'][0] ?? null) === 'Ese territorio no es de esta campaña.');
        $this->assertSame([], $this->valores($ref));
        $this->assertSame(0, DB::table('puestos_votacion')->where('fuente', 'digitado campañas')->count());

        array_pop($lote);
        $this->datos($ref, $lote)->assertOk()->assertJsonPath('data.cambiadas', 7);
        $this->assertCount(7, $this->valores($ref));
    }

    // ---------------------------------------------------------------- puestos

    public function test_a_new_puesto_goes_to_the_common_list_with_its_comuna_and_is_audited(): void
    {
        $ref = $this->crear();
        $res = $this->datos($ref, [['puesto_nuevo' => ['nombre' => 'Colegio Nuevo Sol', 'municipio_id' => $this->bucaramanga, 'comuna_id' => $this->comuna1],
            'mesas' => 4, 'habilitados' => 1200, 'hombres' => 560, 'mujeres' => 640, 'votaron' => 700]])->assertOk()
            ->assertJsonPath('data.puestos_creados', ['COLEGIO NUEVO SOL'])
            ->assertJsonPath('message', 'Se guardó 1 fila (1 puesto nuevo: COLEGIO NUEVO SOL).');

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
        $this->datos($segunda, [['geographic_unit_id' => $this->comuna1, 'votaron' => 77]])->assertOk();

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
        $this->datos($ref, [['puesto_votacion_id' => $this->inem, 'mesas' => 7], ['geographic_unit_id' => $this->comuna1, 'mesas' => 9]], null, $jal)->assertOk();
    }

    public function test_sums_between_levels_only_warn(): void
    {
        $ref = $this->crear();
        $this->datos($ref, [
            ['geographic_unit_id' => $this->comuna1, 'votaron' => 23000],
            ['puesto_votacion_id' => $this->inem, 'votaron' => 22410],
        ])->assertOk()->assertJsonPath('data.avisos.0.mensaje', 'Comuna 1 - Norte: los puestos suman 22.410 en votaron; la comuna dice 23.000 (diferencia 590).');

        // Comunas of a municipio: only when all of them have the figure (or they already pass it).
        $this->datos($ref, [['geographic_unit_id' => $this->bucaramanga, 'mesas' => 100], ['geographic_unit_id' => $this->comuna2, 'mesas' => 40]])->assertOk();
        $avisos = $this->actingAs($this->user)->getJson("/campanas-electorales/{$this->bga->id}")->json('data.referencia.avisos');
        $this->assertSame(['votaron'], array_column($avisos, 'campo'));
        $avisos = $this->datos($ref, [['geographic_unit_id' => $this->comuna2, 'mesas' => 140]])->assertOk()->json('data.avisos');
        $this->assertSame([
            'Bucaramanga: las comunas suman 140 en mesas; el municipio dice 100 (diferencia 40).',
            'Comuna 1 - Norte: los puestos suman 22.410 en votaron; la comuna dice 23.000 (diferencia 590).',
        ], array_column($avisos, 'mensaje'));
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
        $this->datos($ref, [['geographic_unit_id' => $this->giron, 'votaron' => 10], ['geographic_unit_id' => $this->comuna1, 'votaron' => 20]], null, $dep)->assertOk();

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
        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'votaron' => 23000],
            ['puesto_nuevo' => ['nombre' => 'Colegio Nuevo Sol', 'municipio_id' => $this->bucaramanga, 'comuna_id' => $this->comuna1], 'mesas' => 4]])->assertOk();
        $h = collect($this->actingAs($this->user)->getJson("/campanas-electorales/{$this->bga->id}/historial")->assertOk()->json('data'));

        $this->assertNotNull($h->firstWhere('accion_label', 'Referencia creada · Alcaldía 2023'));
        $guardados = $h->firstWhere('accion_label', 'Datos de referencia guardados · Alcaldía 2023');
        $this->assertContains(['territorio' => 'Comuna 1 - Norte', 'campo' => 'votaron', 'campo_label' => 'Votaron', 'antes' => null, 'despues' => 23000], $guardados['cambios']);
        $this->assertContains(['territorio' => 'Puesto COLEGIO NUEVO SOL', 'campo' => 'mesas', 'campo_label' => 'Mesas', 'antes' => null, 'despues' => 4], $guardados['cambios']);
        $this->assertNotNull($h->firstWhere('accion_label', 'Puesto de votación agregado a la lista común · Alcaldía 2023'));

        $this->actingAs($this->user)->deleteJson($this->url($this->bga, "/{$ref}"))->assertOk();
        $borrado = DB::table('audit_logs')->where('action', 'electoral_campaign.reference.deleted')->sole();
        $this->assertCount(2, json_decode($borrado->before_state, true)['valores']);
        $this->assertSame(0, DB::table('electoral_campaign_reference_values')->count());
        $this->assertSame(1, DB::table('puestos_votacion')->where('fuente', 'digitado campañas')->count(), 'the created puesto stays in the common list');
    }

    public function test_the_typing_screen_has_territories_and_puestos(): void
    {
        $ref = $this->crear();
        $this->datos($ref, [['puesto_votacion_id' => $this->inem, 'votaron' => 5]])->assertOk();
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
        $this->datos($ref, [['geographic_unit_id' => $this->bucaramanga, 'puestos' => 88, 'votaron' => 260000], ['puesto_votacion_id' => $this->inem, 'mesas' => 22]])->assertOk();
        $res = $this->actingAs($this->user)->get($this->url($this->bga, "/{$ref}/plantilla"))->assertOk();
        $rows = $this->leerXlsx($res->streamedContent());

        $this->assertSame(['NIVEL', 'CÓDIGO', 'MUNICIPIO', 'TERRITORIO / PUESTO', 'PUESTOS', 'MESAS', 'HABILITADOS', 'HOMBRES', 'MUJERES', 'VOTARON'], $rows[0]);
        $this->assertCount(1 + 1 + 3 + 3, $rows, 'header + municipio + 2 comunas and 1 corregimiento + 3 puestos');
        $this->assertSame(['MUNICIPIO', '68001', 'Bucaramanga', 'Bucaramanga', 88, '', '', '', '', 260000], $rows[1]);
        $this->assertSame(['PUESTO', '68001', 'Bucaramanga', 'CÁRCEL MODELO'], array_slice($rows[2], 0, 4));
        $this->assertSame(['COMUNA', '68001-C01', 'Bucaramanga', 'Comuna 1 - Norte'], array_slice($rows[3], 0, 4));
        $this->assertSame(['PUESTO', '68001-C01', 'Bucaramanga', 'IE INEM CUSTODIO GARCÍA ROVIRA SEDE A', '', 22], array_slice($rows[4], 0, 6));
        $this->assertTrue(DB::table('audit_logs')->where('action', 'electoral_campaign.reference.template_downloaded')->exists());

        $this->actingAs($this->viewer())->get($this->url($this->bga, "/{$ref}/plantilla"))->assertRedirect('/');
    }

    public function test_the_import_loads_figures_and_new_puestos(): void
    {
        $ref = $this->crear();
        $archivo = $this->xlsx([
            ['NIVEL', 'CÓDIGO', 'MUNICIPIO', 'TERRITORIO / PUESTO', 'PUESTOS', 'MESAS', 'HABILITADOS', 'HOMBRES', 'MUJERES', 'VOTARON'],
            ['MUNICIPIO', '68001', 'Bucaramanga', 'Bucaramanga', 88, 1450, 470000, 220000, 250000, 260000],
            ['COMUNA', '68001-C01', 'Bucaramanga', 'Comuna 1 - Norte', 6, 98, 31000, 14500, 16500, 23000],
            ['PUESTO', '68001-C01', 'Bucaramanga', 'IE INEM Custodio García Rovira Sede A', null, 22, 7900, 3700, 4200, 5100],
            ['PUESTO', '68001-C02', 'Bucaramanga', 'Puesto nuevo escrito por el equipo', null, 4, 1200, 560, 640, 700],
            ['COMUNA', '68001-C02', 'Bucaramanga', 'Comuna 2 - Nororiental', null, null, null, null, null, null],
        ]);
        $this->actingAs($this->user)->post($this->url($this->bga, "/{$ref}/importar"), ['archivo' => $archivo], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.cambiadas', 4)
            ->assertJsonPath('message', 'Se cargaron 4 filas (1 puesto nuevo: PUESTO NUEVO ESCRITO POR EL EQUIPO).');

        $this->assertSame(260000, (int) $this->fila($ref, 'geographic_unit_id', $this->bucaramanga)['votaron']);
        $this->assertSame(5100, (int) $this->fila($ref, 'puesto_votacion_id', $this->inem)['votaron']);
        $nuevo = DB::table('puestos_votacion')->where('fuente', 'digitado campañas')->sole();
        $this->assertSame($this->comuna2, $nuevo->comuna_unit_id);
        $this->assertNull($this->fila($ref, 'geographic_unit_id', $this->comuna2), 'an empty row changes nothing');
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'electoral_campaign.reference.data.imported')->count());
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
