<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\ElectoralCampaign;
use App\Models\User;
use App\Services\CampanasElectorales\ComparativoReferencia;
use App\Services\CampanasElectorales\PuestosReferencia;
use App\Services\CampanasElectorales\TableroCampana;
use App\Services\Geo\PuestoNormalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Concerns\BuildsCampanasScenario;
use Tests\TestCase;

// Phases A (map always coloured), R3 (reference against what the campaign has) and R4 (puestos) on SQLite with
// synthetic data: the comparison sentence and cards, sums of comunas and puestos, density by quantiles, the board's
// cache, the exports, «tenemos» per puesto with k and the buckets, and who may see what (404).
class CampanasComparativoTest extends TestCase
{
    use BuildsCampanasScenario;

    private ElectoralCampaign $bga;

    private User $user;

    private string $inem;

    private string $carcel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCampanas();
        $this->flag(true);
        $this->bga = $this->campana(['name' => 'Alcaldía Bucaramanga', 'cargo' => 'alcaldia', 'scope_level' => 'municipality'], [$this->bucaramanga]);
        $this->user = $this->manager();
        $this->inem = $this->puesto('IE INEM Custodio García Rovira Sede A', $this->comuna1, ['INEM SEDE A']);
        $this->puesto('Colegio Santander', $this->comuna2);
        $this->carcel = $this->puesto('Cárcel Modelo', null);
    }

    private function puesto(string $nombre, ?string $comuna, array $alias = []): string
    {
        $id = (string) Str::uuid();
        DB::table('puestos_votacion')->insert([
            'id' => $id, 'municipio_id' => $this->bucaramanga, 'nombre' => mb_strtoupper($nombre),
            'nombre_normalizado' => PuestoNormalizer::normalize($nombre), 'comuna_unit_id' => $comuna, 'comuna_origen' => $comuna ? 'dataset' : null,
            'fuente' => 'datos.gov.co mv2e-prx5', 'anio' => 2023, 'alias' => $alias ? json_encode($alias) : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    // $n fichas of Bucaramanga in one insert per 500.
    private function fichas(int $n, array $attrs = [], string $grupo = Campaign::DEFAULT_ID): void
    {
        $filas = [];
        for ($i = 0; $i < $n; $i++) {
            $filas[] = array_merge([
                'id' => (string) Str::uuid(), 'campaign_id' => $grupo, 'geographic_unit_id' => $this->bucaramanga, 'nombre' => 'COMPARATIVO '.Str::random(8),
                'municipio' => 'Bucaramanga', 'tipo' => 'votante', 'cargo' => null, 'is_active' => true, 'fallecido' => false,
                'comuna_id' => null, 'puesto_votacion' => null, 'municipio_votacion' => null, 'created_at' => now(), 'updated_at' => now(),
            ], $attrs);
        }
        foreach (array_chunk($filas, 500) as $lote) {
            DB::table('lideres')->insert($lote);
        }
    }

    private function referencia(?ElectoralCampaign $c = null, array $payload = []): string
    {
        $c ??= $this->bga;

        return $this->actingAs($this->user)->postJson("/campanas-electorales/{$c->id}/referencias", $payload + ['nombre' => 'Alcaldía 2023', 'anio' => 2023])
            ->assertCreated()->json('data.referencia.id');
    }

    private function datos(string $ref, array $datos, ?ElectoralCampaign $c = null): void
    {
        $c ??= $this->bga;
        $this->actingAs($this->user)->putJson("/campanas-electorales/{$c->id}/referencias/{$ref}/datos", ['datos' => $datos])->assertOk();
    }

    private function meta(string $unit, array $valores, ?ElectoralCampaign $c = null): void
    {
        $c ??= $this->bga;
        $this->actingAs($this->user)->putJson("/campanas-electorales/{$c->id}/metas", ['metas' => [['geographic_unit_id' => $unit] + $valores]])->assertOk();
    }

    private function detalle(?User $u = null, ?ElectoralCampaign $c = null): array
    {
        $c ??= $this->bga;

        return $this->actingAs($u ?? $this->user)->getJson("/campanas-electorales/{$c->id}")->assertOk()->json('data');
    }

    private function tablero(?User $u = null, ?ElectoralCampaign $c = null, string $q = ''): array
    {
        $c ??= $this->bga;

        return $this->actingAs($u ?? $this->user)->getJson("/campanas-electorales/{$c->id}/tablero{$q}")->assertOk()->json('data');
    }

    private function puestos(string $ref, string $unidad, ?User $u = null, ?ElectoralCampaign $c = null)
    {
        $c ??= $this->bga;

        return $this->actingAs($u ?? $this->user)->getJson("/campanas-electorales/{$c->id}/referencias/{$ref}/puestos?unidad={$unidad}");
    }

    // ---------------------------------------------------------------- R3: the comparison

    public function test_the_comuna_says_votaron_tenemos_and_the_goal_in_one_sentence_and_the_cards_add_up(): void
    {
        $this->fichas(2000, ['comuna_id' => $this->comuna1]);
        $this->fichas(300);
        $this->meta($this->comuna1, ['votantes_meta' => 10000]);
        $ref = $this->referencia();
        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'habilitados' => 31000, 'hombres' => 14500, 'mujeres' => 16500, 'votaron' => 23000, 'mesas' => 98]]);

        $r = $this->detalle()['referencia'];
        $c1 = $r['unidades'][$this->comuna1];
        $this->assertSame('En Comuna 1 - Norte votaron 23.000; tenemos 2.000 votantes → 8,7 %; la meta es 10.000 → vamos en 20 %.', $c1['comparativo']['frase']);
        $this->assertSame(0.087, $c1['comparativo']['pct_votaron']);
        $this->assertSame(0.4348, $c1['comparativo']['meta_pct_votaron']);
        $this->assertSame(0.2, $c1['comparativo']['avance']);
        $this->assertSame(0.7419, $c1['comparativo']['participacion']);
        $this->assertFalse($c1['calculado']);

        // Bucaramanga has no figures of its own: the sum of its comunas, compared only with the comuna that has them
        // (its 300 fichas without comuna do not count against 23.000).
        $b = $r['unidades'][$this->bucaramanga];
        $this->assertTrue($b['calculado']);
        $this->assertTrue($b['parcial']);
        $this->assertSame(['con' => 1, 'de' => 3, 'nivel' => 'comunas',
            'campos' => ['mesas' => 1, 'habilitados' => 1, 'hombres' => 1, 'mujeres' => 1, 'votaron' => 1, 'puestos' => 0]], $b['suma']);
        $this->assertSame(23000, $b['valores']['votaron']);
        $this->assertSame(2000, $b['comparativo']['votantes']);

        $t = $r['tarjetas'];
        $this->assertSame('Votaron 23.000 · tenemos 2.000 → 8,7 % · meta 10.000 → 20 %', $t['frase']);
        $this->assertSame([1, 1, 31000, 23000, 98, 0.7419, 0.4677, 0.5323], [$t['con_datos'], $t['total'], $t['habilitados'], $t['votaron'], $t['mesas'],
            $t['participacion'], $t['pct_hombres'], $t['pct_mujeres']]);
        $this->assertSame('en 1 de 3 comunas de Bucaramanga con datos', $t['nota'], 'One municipio added up from part of its comunas says so');

        // The same in the board, and the map can paint «% de los que votaron» (8,7 % is the 5 to 9 tramo).
        $d = $this->tablero();
        $this->assertSame($t, $d['referencia']['tarjetas']);
        $tc1 = collect($d['territorios'])->firstWhere('id', $this->comuna1);
        $this->assertSame($c1['comparativo']['frase'], $tc1['referencia']['comparativo']['frase']);
        $this->assertSame(1, $tc1['tramo']['votaron']);
        $this->assertNull(collect($d['territorios'])->firstWhere('id', $this->comuna2)['tramo']['votaron']);
    }

    public function test_without_votaron_the_ratios_are_null_never_zero_and_a_comuna_without_figures_adds_its_puestos(): void
    {
        $this->fichas(10, ['comuna_id' => $this->comuna2]);
        $ref = $this->referencia();
        $this->datos($ref, [
            ['geographic_unit_id' => $this->comuna2, 'habilitados' => 5000],
            ['puesto_votacion_id' => $this->inem, 'habilitados' => 7900, 'hombres' => 3700, 'mujeres' => 4200, 'votaron' => 5100, 'mesas' => 22],
        ]);
        $r = $this->detalle()['referencia'];

        $c2 = $r['unidades'][$this->comuna2]['comparativo'];
        $this->assertSame([null, null, null, null], [$c2['pct_votaron'], $c2['meta_pct_votaron'], $c2['avance'], $c2['participacion']]);
        $this->assertSame('En Comuna 2 - Nororiental aún no hay dato de cuántos votaron.', $c2['frase']);

        $c1 = $r['unidades'][$this->comuna1];
        $this->assertTrue($c1['calculado']);
        $this->assertSame(['con' => 1, 'de' => 1, 'nivel' => 'puestos',
            'campos' => ['mesas' => 1, 'habilitados' => 1, 'hombres' => 1, 'mujeres' => 1, 'votaron' => 1, 'puestos' => 1]], $c1['suma']);
        $this->assertSame(['puestos' => 1, 'mesas' => 22, 'habilitados' => 7900, 'hombres' => 3700, 'mujeres' => 4200, 'votaron' => 5100], $c1['valores']);
        $this->assertNull($r['unidades'][$this->corregimiento1]['valores']);
        // Bucaramanga adds 7.900 + 5.000 habilitados, but its participation only uses what has «votaron» too.
        $this->assertSame(12900, $r['unidades'][$this->bucaramanga]['valores']['habilitados']);
        $this->assertSame(0.6456, $r['unidades'][$this->bucaramanga]['comparativo']['participacion']);
        $this->assertSame(0.6456, $r['tarjetas']['participacion']);
        $this->assertEquals(0, $r['tarjetas']['pct_votaron'], 'No fichas in the comuna with votaron: 0 %, a real figure');
    }

    public function test_the_board_shows_a_new_reference_figure_at_once_and_a_territory_user_only_their_own(): void
    {
        $dep = $this->campana(['name' => 'Gobernación', 'cargo' => 'gobernacion', 'scope_level' => 'department']);
        $this->meta($this->giron, ['votantes_meta' => 100], $dep);
        $ref = $this->referencia($dep);
        $this->datos($ref, [['geographic_unit_id' => $this->giron, 'habilitados' => 5000, 'votaron' => 1000], ['geographic_unit_id' => $this->bucaramanga, 'habilitados' => 90000, 'votaron' => 50000]], $dep);
        $this->assertSame(51000, $this->tablero(null, $dep)['referencia']['tarjetas']['votaron']);

        $this->datos($ref, [['geographic_unit_id' => $this->giron, 'votaron' => 2000]], $dep);
        $this->assertSame(52000, $this->tablero(null, $dep)['referencia']['tarjetas']['votaron'], 'The cache key follows the figures');

        $giron = $this->manager(Campaign::DEFAULT_ID, [$this->giron]);
        $r = $this->detalle($giron, $dep)['referencia'];
        $this->assertSame([$this->giron], array_keys($r['unidades']));
        $this->assertSame(2000, $r['tarjetas']['votaron']);
        $this->assertNull($r['tarjetas']['nota']);
        $b = $this->tablero($giron, $dep);
        $this->assertSame(2000, $b['referencia']['tarjetas']['votaron']);
        $this->assertStringNotContainsString('50000', json_encode($b['referencia']));
    }

    // ---------------------------------------------------------------- A: the map always has a colour

    public function test_every_comuna_has_a_density_tramo_and_a_goal_moves_one_to_the_goal_palette(): void
    {
        $this->meta($this->bucaramanga, ['votantes_meta' => 1000]);
        $this->fichas(30, ['comuna_id' => $this->comuna1]);
        $this->fichas(5, ['comuna_id' => $this->comuna2]);
        $this->fichas(500);
        $d = $this->tablero();
        $t = fn ($id) => collect($d['territorios'])->firstWhere('id', $id);

        $this->assertSame('comunas', $d['mapa']['capa']);
        $this->assertSame(4, $t($this->comuna1)['tramo']['densidad'], 'The comuna with most fichas is the darkest');
        $this->assertSame(2, $t($this->comuna2)['tramo']['densidad'], 'Two comunas with fichas: the other one in the middle');
        $this->assertSame(0, $t($this->corregimiento1)['tramo']['densidad'], 'No fichas: the lightest, never gray');
        $this->assertSame('sin_meta', $t($this->comuna1)['estado']);
        $this->assertTrue($t($this->comuna1)['cobertura_baja'], 'Low coverage: a dashed border, with or without a goal');
        $this->assertSame('Solo 35 de 535 fichas de Bucaramanga (6 %) tienen comuna', $t($this->comuna1)['motivo']);
        $this->assertFalse($t($this->bucaramanga)['cobertura_baja']);
        $this->assertSame([['tramo' => 0, 'min' => 0, 'max' => 0, 'cuantos' => 1], ['tramo' => 2, 'min' => 5, 'max' => 5, 'cuantos' => 1],
            ['tramo' => 4, 'min' => 30, 'max' => 30, 'cuantos' => 1]], $d['mapa']['densidad']['comunas']);
        $this->assertNull($t($this->comuna1)['tramo']['votantes']);

        $this->meta($this->bucaramanga, ['votantes_meta' => null]);
        $this->meta($this->comuna1, ['votantes_meta' => 60]);
        $d = $this->tablero();
        $t = fn ($id) => collect($d['territorios'])->firstWhere('id', $id);
        $this->assertSame(2, $t($this->comuna1)['tramo']['votantes'], '30 of 60: the goal palette');
        $this->assertSame('insuficiente', $t($this->comuna1)['estado'], 'With a goal and low coverage it stays out of the ranking');
        $this->assertSame([], $d['ranking']['mejores']);
        $this->assertNull($t($this->comuna2)['tramo']['votantes'], 'The others stay by density');
        $this->assertSame(2, $t($this->comuna2)['tramo']['densidad']);
    }

    public function test_density_ties_share_a_tramo_and_few_territories_keep_real_ranges(): void
    {
        $r = TableroCampana::tramosDensidad(['a' => 10, 'b' => 10, 'c' => 0, 'd' => 3]);
        $this->assertSame(['a' => 4, 'b' => 4, 'c' => 0, 'd' => 1], $r['tramos']);
        $this->assertSame([['tramo' => 0, 'min' => 0, 'max' => 0, 'cuantos' => 1], ['tramo' => 1, 'min' => 3, 'max' => 3, 'cuantos' => 1],
            ['tramo' => 4, 'min' => 10, 'max' => 10, 'cuantos' => 2]], $r['rangos']);
        $this->assertSame(['x' => 0, 'y' => 0], TableroCampana::tramosDensidad(['x' => 0, 'y' => 0])['tramos']);
        $muchos = TableroCampana::tramosDensidad(array_combine(range(1, 20), range(1, 20)))['tramos'];
        $this->assertSame([0, 0, 0, 0, 1, 1, 1, 1, 2, 2, 2, 2, 3, 3, 3, 3, 4, 4, 4, 4], array_values($muchos), 'Quintiles of 20');
    }

    // ---------------------------------------------------------------- exports

    public function test_the_excel_and_pdf_carry_the_reference_figures_and_no_person(): void
    {
        $this->fichas(2000, ['comuna_id' => $this->comuna1]);
        $this->lider(Campaign::DEFAULT_ID, 'ZZPERSONA PRIVADA', '1098000111', ['geographic_unit_id' => $this->bucaramanga, 'comuna_id' => $this->comuna1, 'is_active' => true]);
        $this->meta($this->comuna1, ['votantes_meta' => 10000]);
        $ref = $this->referencia();
        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'habilitados' => 31000, 'votaron' => 23000]]);

        $res = $this->actingAs($this->user)->get("/campanas-electorales/{$this->bga->id}/tablero/exportar.xlsx")->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'cmp').'.xlsx';
        file_put_contents($path, $res->streamedContent());
        $reader = new Reader;
        $reader->open($path);
        $x = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $x[$sheet->getName()][] = $row->toArray();
            }
        }
        $reader->close();
        @unlink($path);

        $resumen = array_column(array_filter($x['Resumen'], fn ($r) => count($r) >= 2), 1, 0);
        $this->assertSame('Alcaldía 2023 (2023)', $resumen['Elección de referencia']);
        $this->assertSame(23000, $resumen['Votaron']);
        $this->assertSame(2001, $resumen['Fichas en territorios con votaron']);
        $this->assertEqualsWithDelta(0.087, $resumen['Registrados / votaron'], 0.0001);
        $this->assertSame(['Habilitados (referencia)', 'Votaron (referencia)', 'Fichas', '% de los que votaron', 'Referencia sumada'], array_slice($x['Territorios'][0], 15));
        $c1 = collect($x['Territorios'])->first(fn ($f) => ($f[1] ?? null) === 'Comuna 1 - Norte');
        $this->assertSame([31000, 23000, 2001, 0.087, 'No'], array_slice($c1, 15));
        $todo = json_encode($x);
        $this->assertStringNotContainsString('ZZPERSONA', $todo);
        $this->assertStringNotContainsString('1098000111', $todo);

        $pdf = $this->actingAs($this->user)->get("/campanas-electorales/{$this->bga->id}/tablero/exportar.pdf")->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_a_participation_over_part_of_the_habilitados_says_its_denominator(): void
    {
        $otro = $this->puesto('Colegio La Salle', $this->comuna1);
        $tercero = $this->puesto('Escuela Norte Bajo', $this->comuna1);
        $ref = $this->referencia();
        $this->datos($ref, [
            ['puesto_votacion_id' => $this->inem, 'habilitados' => 5000, 'votaron' => 3500],
            ['puesto_votacion_id' => $otro, 'habilitados' => 4900, 'votaron' => 3000],
            ['puesto_votacion_id' => $tercero, 'habilitados' => 4500],
        ]);

        $r = $this->detalle()['referencia'];
        $texto = 'participación 65,7 % en 2 de 3 puestos con habilitados y votaron (6.500 de 9.900)';
        $this->assertSame(14400, $r['tarjetas']['habilitados']);
        $this->assertSame($texto, $r['tarjetas']['participacion_texto']);
        $this->assertSame($texto, $r['unidades'][$this->comuna1]['comparativo']['participacion_texto']);
        $this->assertSame('en 1 de 3 comunas de Bucaramanga con datos', $r['tarjetas']['nota']);
        $this->assertSame($texto, $this->tablero()['referencia']['tarjetas']['participacion_texto']);

        // Every row with habilitados has votaron: the plain percentage.
        $this->datos($ref, [['puesto_votacion_id' => $tercero, 'votaron' => 3000]]);
        $this->assertSame('participación 66 %', $this->detalle()['referencia']['tarjetas']['participacion_texto']);
    }

    public function test_the_detail_the_board_and_the_excel_use_the_sums_of_the_puestos(): void
    {
        $this->fichas(100, ['comuna_id' => $this->comuna1]);
        $otro = $this->puesto('Colegio La Salle', $this->comuna1);
        $ref = $this->referencia();
        $this->datos($ref, [
            ['puesto_votacion_id' => $this->inem, 'habilitados' => 7900, 'votaron' => 5100],
            ['puesto_votacion_id' => $otro, 'habilitados' => 2100, 'votaron' => 900],
        ]);

        $u = $this->detalle()['referencia']['unidades'];
        $this->assertSame([10000, 6000, true], [$u[$this->comuna1]['valores']['habilitados'], $u[$this->comuna1]['valores']['votaron'], $u[$this->comuna1]['calculado']]);
        $this->assertSame([10000, 6000], [$u[$this->bucaramanga]['valores']['habilitados'], $u[$this->bucaramanga]['valores']['votaron']]);

        $t = $this->tablero();
        $this->assertSame([10000, 6000], [$t['referencia']['tarjetas']['habilitados'], $t['referencia']['tarjetas']['votaron']]);

        $res = $this->actingAs($this->user)->get("/campanas-electorales/{$this->bga->id}/tablero/exportar.xlsx")->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'cmp').'.xlsx';
        file_put_contents($path, $res->streamedContent());
        $reader = new Reader;
        $reader->open($path);
        $territorios = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            if ($sheet->getName() === 'Territorios') {
                foreach ($sheet->getRowIterator() as $row) {
                    $territorios[] = $row->toArray();
                }
            }
        }
        $reader->close();
        @unlink($path);
        $c1 = collect($territorios)->first(fn ($f) => ($f[1] ?? null) === 'Comuna 1 - Norte');
        $bga = collect($territorios)->first(fn ($f) => in_array('Bucaramanga', array_slice($f, 0, 2), true) && ($f[1] ?? null) !== 'Comuna 1 - Norte');
        $this->assertSame([10000, 6000], array_slice($c1, 15, 2));
        $this->assertSame([10000, 6000], array_slice($bga, 15, 2));
    }

    // ---------------------------------------------------------------- R4: puestos

    public function test_tenemos_per_puesto_crosses_the_written_names_exact_for_view_votantes_and_the_buckets_add_up(): void
    {
        $bga = ['municipio_votacion' => 'BUCARAMANGA'];
        // The same puesto written three ways (official name with dots, lowercase without accents, curated alias).
        $this->fichas(1, ['puesto_votacion' => 'I.E. INEM Custodio García Rovira Sede A'] + $bga);
        $this->fichas(1, ['puesto_votacion' => 'inem custodio garcia rovira sede a'] + $bga);
        $this->fichas(1, ['puesto_votacion' => 'INEM SEDE A', 'municipio_votacion' => '68001']);
        // Not counted: a subgroup's, inactive or deceased.
        $this->fichas(4, ['puesto_votacion' => 'INEM SEDE A'] + $bga, $this->campX);
        $this->fichas(2, ['puesto_votacion' => 'INEM SEDE A', 'is_active' => false] + $bga);
        $this->fichas(2, ['puesto_votacion' => 'INEM SEDE A', 'fallecido' => true] + $bga);
        // Buckets.
        $this->fichas(6, ['puesto_votacion' => 'INEM SEDE A', 'municipio_votacion' => 'Floridablanca']);
        $this->fichas(5, ['puesto_votacion' => 'INEM SEDE A', 'municipio_votacion' => '']);
        $this->fichas(7);
        $this->fichas(5, ['puesto_votacion' => 'Puesto que nadie conoce'] + $bga);
        $this->puesto('IE La Salle', $this->comuna1);
        $this->puesto('Colegio La Salle', $this->comuna2);
        $this->fichas(5, ['puesto_votacion' => 'LA SALLE'] + $bga);
        $this->fichas(5, ['puesto_votacion' => 'Cárcel Modelo'] + $bga);
        $ref = $this->referencia();
        $this->datos($ref, [['puesto_votacion_id' => $this->inem, 'habilitados' => 7900, 'votaron' => 5100, 'mesas' => 22]]);

        $d = $this->puestos($ref, $this->comuna1)->assertOk()->json('data');
        $inem = collect($d['puestos'])->firstWhere('id', $this->inem);
        // view.votantes: exact, no k (a k per cell would be undone by subtracting).
        $this->assertTrue($d['nuestro']);
        $this->assertSame(['votantes' => 3, 'lideres' => 0], $inem['tenemos']);
        $this->assertSame(0.0006, $inem['pct_votaron']);
        $this->assertSame(['mesas' => 22, 'habilitados' => 7900, 'hombres' => null, 'mujeres' => null, 'votaron' => 5100], $inem['valores']);
        $this->assertSame(0.6456, $inem['participacion']);
        $this->assertNull($d['no_cruza'], 'Buckets only for the municipio');
        $this->assertSame(['IE INEM CUSTODIO GARCÍA ROVIRA SEDE A', 'IE LA SALLE'], array_column($d['puestos'], 'nombre'));

        $this->fichas(3, ['puesto_votacion' => 'INEM SEDE A', 'cargo' => 'Líder'] + $bga);
        cache()->flush(); // «tenemos» per puesto is cached 5 minutes per group, municipio and catalog
        $inem = collect($this->puestos($ref, $this->comuna1)->json('data.puestos'))->firstWhere('id', $this->inem);
        $this->assertSame(['votantes' => 6, 'lideres' => 3], $inem['tenemos']);
        $this->assertSame(0.0012, $inem['pct_votaron']);

        $m = $this->puestos($ref, $this->bucaramanga)->assertOk()->json('data');
        $this->assertSame([$this->carcel], array_column($m['puestos'], 'id'), 'The municipio lists its puestos without comuna');
        $this->assertSame(['votantes' => 5, 'lideres' => 0], $m['puestos'][0]['tenemos']);
        $baldes = array_column($m['no_cruza'], 'votantes', 'clave');
        $this->assertSame(['sin_puesto' => 7, 'otro_municipio' => 11, 'ambiguo' => 5, 'no_reconocido' => 5], $baldes);

        $raw = app(PuestosReferencia::class)->tenemos(Campaign::DEFAULT_ID, $this->bucaramanga);
        $total = DB::table('lideres')->where('campaign_id', Campaign::DEFAULT_ID)->where('geographic_unit_id', $this->bucaramanga)
            ->where('is_active', true)->where('fallecido', false)->count();
        $this->assertSame($total, array_sum(array_column($raw['puestos'], 'votantes')) + array_sum(array_column($raw['baldes'], 'votantes')));
        $this->assertSame($total, $raw['total']['votantes']);
        $this->assertSame(['con_puesto' => $total - 7, 'fichas' => $total, 'pct' => round(($total - 7) / $total, 4)], $m['cobertura']);
        $this->assertSame(['clave' => 'sin_puesto', 'etiqueta' => 'Sin puesto de votación', 'votantes' => 7, 'lideres' => 0], $m['no_cruza'][0]);

        // Without view.votantes: only the reference figures, not one figure of ours per puesto.
        $v = $this->puestos($ref, $this->bucaramanga, $this->viewer())->assertOk()->json('data');
        $c1 = $this->puestos($ref, $this->comuna1, $this->viewer())->assertOk()->json('data');
        foreach ([$v, $c1] as $sin) {
            $this->assertFalse($sin['nuestro']);
            $this->assertNull($sin['no_cruza']);
            $this->assertNull($sin['cobertura']);
            $this->assertSame('Las fichas por puesto las ve quien tiene acceso a Votantes.', $sin['nota']);
            foreach ($sin['puestos'] as $p) {
                $this->assertSame(['id', 'nombre', 'digitado', 'sin_suma', 'valores', 'participacion'], array_keys($p));
            }
        }
        $inemSin = collect($c1['puestos'])->firstWhere('id', $this->inem);
        $this->assertSame(5100, $inemSin['valores']['votaron']);
        $this->assertStringNotContainsString('tenemos', json_encode($c1));
    }

    public function test_a_jal_gets_no_coverage_of_the_whole_municipio(): void
    {
        $jal = $this->campana(['name' => 'JAL Comuna 1', 'cargo' => 'jal', 'scope_level' => 'comuna'], [$this->comuna1]);
        $this->fichas(8, ['puesto_votacion' => 'INEM SEDE A', 'municipio_votacion' => 'BUCARAMANGA']);
        $this->fichas(20);
        $ref = $this->referencia($jal);
        $d = $this->puestos($ref, $this->comuna1, null, $jal)->assertOk()->json('data');
        $this->assertTrue($d['nuestro']);
        $this->assertSame(['votantes' => 8, 'lideres' => 0], collect($d['puestos'])->firstWhere('id', $this->inem)['tenemos']);
        $this->assertNull($d['cobertura'], 'The coverage would speak of the whole municipio');
        $this->assertNull($d['no_cruza']);
    }

    public function test_puestos_are_seen_only_inside_the_campaign_and_territory_of_the_user(): void
    {
        $ref = $this->referencia();
        $this->puestos($ref, $this->comuna1, $this->viewer())->assertOk();
        $this->puestos($ref, $this->bogota)->assertNotFound();
        $this->puestos($ref, 'no-es-uuid')->assertNotFound();
        $this->actingAs($this->user)->getJson("/campanas-electorales/{$this->bga->id}/referencias/{$ref}/puestos")->assertNotFound();

        $otra = $this->campana(['name' => 'Alcaldía Girón', 'cargo' => 'alcaldia', 'scope_level' => 'municipality'], [$this->giron]);
        $refOtra = $this->referencia($otra);
        $this->puestos($refOtra, $this->comuna1)->assertNotFound();
        $this->puestos($refOtra, $this->comuna1, null, $this->bga)->assertNotFound();

        $dep = $this->campana(['name' => 'Gobernación', 'cargo' => 'gobernacion', 'scope_level' => 'department']);
        $refDep = $this->referencia($dep);
        $giron = $this->manager(Campaign::DEFAULT_ID, [$this->giron]);
        $this->puestos($refDep, $this->comuna1, $giron, $dep)->assertNotFound();
        $this->puestos($refDep, $this->giron, $giron, $dep)->assertOk();

        $ajena = $this->campana(['name' => 'De otro grupo', 'cargo' => 'alcaldia', 'scope_level' => 'municipality'], [$this->bucaramanga], $this->campY);
        $this->actingAs($this->user)->getJson("/campanas-electorales/{$ajena->id}/referencias/{$ref}/puestos?unidad={$this->comuna1}")->assertNotFound();

        $this->actingAs($this->eventUser(Campaign::DEFAULT_ID, ['view.mapa'], 'R02_ADMIN_FUNCIONAL'))->getJson("/campanas-electorales/{$this->bga->id}/referencias/{$ref}/puestos?unidad={$this->comuna1}")
            ->assertForbidden();

        $this->flag(false);
        $this->puestos($ref, $this->comuna1, $this->superadmin())->assertNotFound();
    }

    // ---------------------------------------------------------------- QA 2026-12-02

    /** @return array<string, array<int, array<int, mixed>>> sheet => rows */
    private function xlsx(?ElectoralCampaign $c = null): array
    {
        $res = $this->actingAs($this->user)->get('/campanas-electorales/'.($c ?? $this->bga)->id.'/tablero/exportar.xlsx')->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'cmp').'.xlsx';
        file_put_contents($path, $res->streamedContent());
        $reader = new Reader;
        $reader->open($path);
        $x = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $x[$sheet->getName()][] = $row->toArray();
            }
        }
        $reader->close();
        @unlink($path);

        return $x;
    }

    // The text of the board's PDF: dompdf writes Helvetica as WinAnsi literals inside Flate streams.
    private function textoPdf(?ElectoralCampaign $c = null): string
    {
        $pdf = $this->actingAs($this->user)->get('/campanas-electorales/'.($c ?? $this->bga)->id.'/tablero/exportar.pdf')->assertOk()->getContent();
        $this->assertStringStartsWith('%PDF', $pdf);
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $streams);
        $texto = '';
        foreach ($streams[1] as $s) {
            $plano = @gzuncompress($s);
            if ($plano === false) {
                continue;
            }
            preg_match_all('/\[\((.*?)\)\]\s*TJ/s', $plano, $runs);
            foreach ($runs[1] as $run) {
                $texto .= stripcslashes($run);
            }
        }

        return preg_replace('/\s+/u', ' ', mb_convert_encoding($texto, 'UTF-8', 'Windows-1252'));
    }

    // Goal in 2 comunas (40 + 20), fichas there (30 + 12), in a comuna without goal (5) and without comuna (16).
    private function metaEnDosComunas(): void
    {
        $this->fichas(30, ['comuna_id' => $this->comuna1]);
        $this->fichas(12, ['comuna_id' => $this->comuna2]);
        $this->fichas(5, ['comuna_id' => $this->corregimiento1]);
        $this->fichas(16);
        $this->meta($this->comuna1, ['votantes_meta' => 40]);
        $this->meta($this->comuna2, ['votantes_meta' => 20]);
        $ref = $this->referencia();
        $this->datos($ref, [['geographic_unit_id' => $this->bucaramanga, 'habilitados' => 20000, 'votaron' => 10000]]);
    }

    public function test_bug01_a_goal_from_some_comunas_counts_only_their_fichas_in_board_detalle_excel_and_pdf(): void
    {
        $this->metaEnDosComunas();

        $d = $this->tablero();
        $bga = collect($d['territorios'])->firstWhere('id', $this->bucaramanga);
        $this->assertSame(['registrados' => 42, 'meta' => 60, 'pct' => 0.7], array_intersect_key($bga['votantes'], array_flip(['registrados', 'meta', 'pct'])));
        $this->assertSame(16, $bga['sin_comuna']['votantes']);
        $this->assertSame(5, $bga['otras_comunas']['votantes']);

        // The reference: «tenemos» and «% de los que votaron» with all 63; the progress against the goal with the 42.
        $cmp = $bga['referencia']['comparativo'];
        $this->assertSame([63, 42, 60, 0.7, 0.0063], [$cmp['votantes'], $cmp['votantes_con_meta'], $cmp['meta'], $cmp['avance'], $cmp['pct_votaron']]);
        $this->assertSame('En Bucaramanga votaron 10.000; tenemos 63 votantes → 0,6 %; la meta es 60 → vamos en 70 % (cuenta 42 fichas de las comunas con meta).', $cmp['frase']);
        $t = $d['referencia']['tarjetas'];
        $this->assertSame([63, 60, 42, 0.7], [$t['votantes'], $t['meta'], $t['votantes_con_meta'], $t['avance']]);
        $this->assertSame('Votaron 10.000 · tenemos 63 → 0,6 % · meta 60 → 70 % (cuenta 42 fichas de los territorios con meta)', $t['frase']);
        $this->assertSame(0.7, $bga['votantes']['pct'], 'The same 70 % as the main card');

        $r = $this->detalle()['referencia'];
        $this->assertSame($t, $r['tarjetas']);
        $this->assertSame($cmp, $r['unidades'][$this->bucaramanga]['comparativo']);

        $resumen = array_column(array_filter($this->xlsx()['Resumen'], fn ($f) => count($f) >= 2), 1, 0);
        $this->assertEqualsWithDelta(0.7, $resumen['Avance contra la meta (territorios con votaron)'], 0.00001);
        $this->assertSame(63, $resumen['Fichas en territorios con votaron']);
        $this->assertEqualsWithDelta(0.7, $resumen['Avance votantes'], 0.00001);

        $pdf = $this->textoPdf();
        $this->assertStringContainsString('Votaron 10.000 · tenemos 63: 0,6 % · meta 60: 70 %', $pdf);
        $this->assertStringNotContainsString('105 %', $pdf);
    }

    public function test_bug01_a_municipio_with_its_own_goal_still_counts_every_ficha(): void
    {
        $this->metaEnDosComunas();
        $this->actingAs($this->user)->putJson("/campanas-electorales/{$this->bga->id}/metas", ['metas' => [
            ['geographic_unit_id' => $this->comuna1, 'votantes_meta' => null], ['geographic_unit_id' => $this->comuna2, 'votantes_meta' => null],
        ]])->assertOk();
        $this->meta($this->bucaramanga, ['votantes_meta' => 90]);

        $cmp = collect($this->tablero()['territorios'])->firstWhere('id', $this->bucaramanga)['referencia']['comparativo'];
        $this->assertSame([63, 63, 90, 0.7], [$cmp['votantes'], $cmp['votantes_con_meta'], $cmp['meta'], $cmp['avance']]);
        $this->assertStringEndsWith('la meta es 90 → vamos en 70 %.', $cmp['frase']);
    }

    public function test_bug02_the_pdf_has_no_question_mark_where_the_sentence_had_an_arrow(): void
    {
        $this->metaEnDosComunas();
        $pdf = $this->textoPdf();

        $this->assertStringContainsString('Referencia: Alcaldía 2023 (2023)', $pdf, 'The reader sees the PDF text');
        $this->assertStringContainsString('tenemos 63: 0,6 %', $pdf);
        $this->assertStringNotContainsString('?', $pdf);
    }

    public function test_bug05_a_share_above_zero_never_reads_zero(): void
    {
        $this->assertSame('menos de 0,1 %', ComparativoReferencia::porcentaje(0.0003));
        $this->assertSame('menos de 0,1 %', ComparativoReferencia::porcentaje(ComparativoReferencia::razon(1, 250000)));
        $this->assertGreaterThan(0, ComparativoReferencia::razon(1, 250000), 'A positive ratio is never rounded to 0');
        $this->assertSame(0.0, ComparativoReferencia::razon(0, 250000));
        $this->assertSame('0 %', ComparativoReferencia::porcentaje(0.0));
        $this->assertSame('0,1 %', ComparativoReferencia::porcentaje(0.001));
        $this->assertSame('8,7 %', ComparativoReferencia::porcentaje(0.087));

        $this->fichas(6, ['comuna_id' => $this->comuna1]);
        $ref = $this->referencia();
        $this->datos($ref, [['geographic_unit_id' => $this->comuna1, 'habilitados' => 31000, 'votaron' => 23000]]);
        $c1 = $this->detalle()['referencia']['unidades'][$this->comuna1]['comparativo'];
        $this->assertSame('En Comuna 1 - Norte votaron 23.000; tenemos 6 votantes → menos de 0,1 %.', $c1['frase']);
    }

    public function test_bug07_the_excel_says_only_the_weeks_hide_small_counts(): void
    {
        $this->fichas(3, ['comuna_id' => $this->comuna1]);
        $this->meta($this->comuna1, ['votantes_meta' => 10]);
        $x = $this->xlsx();

        $pie = fn (string $hoja) => implode(' ', array_map(fn ($f) => (string) ($f[0] ?? ''), array_slice($x[$hoja], -1)));
        foreach (['Resumen', 'Territorios'] as $hoja) {
            $this->assertStringNotContainsString('menos de 5', $pie($hoja), "{$hoja}: its figures are exact");
        }
        $this->assertStringContainsString('Las semanas con 1 a 4 confirmados se muestran como «menos de 5».', $pie('Evolución'));
        $c1 = collect($x['Territorios'])->first(fn ($f) => ($f[1] ?? null) === 'Comuna 1 - Norte');
        $this->assertSame(3, $c1[3], 'The row is exact, as the note now says');
    }
}
