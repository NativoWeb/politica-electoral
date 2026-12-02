<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignEvent;
use App\Models\ElectoralCampaign;
use App\Models\User;
use App\Services\CampanasElectorales\EventosCampana;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsCampanasScenario;
use Tests\TestCase;

// Fase D on SQLite (synthetic data): events associated with electoral campaigns from the event form, and the figures
// of GET /campanas-electorales/{id}/tablero/eventos. Associating never confirms anybody.
class CampanasEventosTest extends TestCase
{
    use BuildsCampanasScenario;

    private ElectoralCampaign $alcaldia;

    private ElectoralCampaign $gobernacion;

    private ElectoralCampaign $archivada;

    private ElectoralCampaign $otroGrupo;

    private User $editor;

    private CampaignEvent $evento;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCampanas();
        (require database_path('migrations/2026_11_10_000001_create_event_actas_tables.php'))->up();
        (require database_path('migrations/2026_11_11_000001_add_created_flags_to_event_acta_participantes.php'))->up();
        (require database_path('migrations/2026_11_13_000002_add_organizacion_to_event_actas.php'))->up();
        (require database_path('migrations/2026_11_28_000001_add_municipio_to_event_compromisos.php'))->up();
        (require database_path('migrations/2026_12_03_000001_create_electoral_campaign_events_table.php'))->up();
        $this->flag(true);

        $this->alcaldia = $this->campana(['name' => 'Alcaldía Bucaramanga 2027', 'cargo' => 'alcaldia', 'scope_level' => 'municipality'], [$this->bucaramanga]);
        $this->gobernacion = $this->campana(['name' => 'Gobernación 2027', 'cargo' => 'gobernacion', 'scope_level' => 'department']);
        $this->archivada = $this->campana(['name' => 'Concejo Girón 2023', 'cargo' => 'concejo', 'scope_level' => 'municipality'], [$this->giron],
            status: ElectoralCampaign::ARCHIVED);
        $this->otroGrupo = $this->campana(['name' => 'Alcaldía Girón otro grupo', 'cargo' => 'alcaldia', 'scope_level' => 'municipality'], [$this->giron], $this->campY);

        $this->editor = $this->eventUser(Campaign::DEFAULT_ID, ['manage.eventos', 'view.eventos', 'view.campanas']);
        $this->evento = $this->makeEvent(Campaign::DEFAULT_ID, ['nombre' => 'Encuentro Norte', 'municipio_id' => $this->bucaramanga]);
    }

    private function pivote(?string $eventId = null): array
    {
        return DB::table('electoral_campaign_events')->where('event_id', $eventId ?? $this->evento->id)
            ->orderBy('electoral_campaign_id')->pluck('electoral_campaign_id')->all();
    }

    private function asociar(array $ids, ?User $user = null, ?CampaignEvent $evento = null)
    {
        return $this->actingAs($user ?? $this->editor)->putJson('/eventos/'.($evento ?? $this->evento)->id, ['electoral_campaign_ids' => $ids]);
    }

    // --- association from the event form

    public function test_associating_a_campaign_saves_one_row_audits_and_shows_it_in_the_detail(): void
    {
        $this->asociar([$this->alcaldia->id])->assertOk()->assertJsonPath('success', true);
        $this->asociar([$this->alcaldia->id])->assertOk();

        $this->assertSame([$this->alcaldia->id], $this->pivote());
        $this->assertSame($this->editor->id, DB::table('electoral_campaign_events')->value('created_by'));
        $audits = DB::table('audit_logs')->where('action', 'event.electoral_campaigns.updated')->get();
        $this->assertCount(1, $audits, 'The second, identical send changes nothing and is not audited again.');
        $this->assertSame($this->evento->id, $audits[0]->entity_id);
        $this->assertSame([$this->alcaldia->id], json_decode($audits[0]->after_state, true)['electoral_campaign_ids']);
        $this->assertSame(0, DB::table('lideres')->count(), 'Associating creates or confirms nobody.');

        $this->actingAs($this->editor)->get("/eventos/{$this->evento->id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('evento.campanas_electorales.0.id', $this->alcaldia->id)
                ->where('evento.campanas_electorales.0.nombre', 'Alcaldía Bucaramanga 2027')
                ->has('evento.campanas_electorales', 1)
                ->where('campanasElectorales', fn ($opciones) => collect($opciones)->pluck('id')->sort()->values()->all()
                    === collect([$this->alcaldia->id, $this->gobernacion->id])->sort()->values()->all()));
    }

    public function test_an_empty_list_removes_them_and_a_missing_key_changes_nothing(): void
    {
        $this->asociar([$this->alcaldia->id, $this->gobernacion->id])->assertOk();
        $this->assertCount(2, $this->pivote());

        $this->actingAs($this->editor)->putJson("/eventos/{$this->evento->id}", ['nombre' => 'Encuentro Norte II'])->assertOk();
        $this->assertCount(2, $this->pivote());

        $this->asociar([])->assertOk();
        $this->assertSame([], $this->pivote());
        $audit = DB::table('audit_logs')->where('action', 'event.electoral_campaigns.updated')->orderByDesc('created_at')->orderByDesc('id')->get()
            ->first(fn ($a) => json_decode($a->after_state, true)['electoral_campaign_ids'] === []);
        $this->assertNotNull($audit);
    }

    public function test_creating_an_event_with_campaigns(): void
    {
        $tipo = DB::table('event_types')->where('nombre', 'Gira')->value('id');
        $id = $this->actingAs($this->editor)->postJson('/eventos', [
            'nombre' => 'Gira Girón', 'event_type_id' => $tipo, 'starts_at' => '2026-12-10 09:00', 'sitio_encuentro' => 'Parque',
            'municipio_id' => $this->giron, 'electoral_campaign_ids' => [$this->gobernacion->id],
        ])->assertCreated()->json('data.id');

        $this->assertSame([$this->gobernacion->id], $this->pivote($id));
    }

    public function test_an_event_outside_the_campaign_territory_can_be_associated(): void
    {
        $velez = $this->makeEvent(Campaign::DEFAULT_ID, ['municipio_id' => $this->velez]);
        $this->asociar([$this->alcaldia->id], null, $velez)->assertOk();

        $this->assertSame([$this->alcaldia->id], $this->pivote($velez->id), 'Regional events are allowed (decision of the coordinator).');
    }

    public function test_a_campaign_of_another_group_is_rejected_and_nothing_changes(): void
    {
        $this->asociar([$this->alcaldia->id])->assertOk();

        $this->asociar([$this->alcaldia->id, $this->otroGrupo->id])->assertUnprocessable()
            ->assertJsonValidationErrors(['electoral_campaign_ids']);
        $this->asociar([(string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors(['electoral_campaign_ids']);
        $this->asociar(['no-es-uuid'])->assertUnprocessable()->assertJsonValidationErrors(['electoral_campaign_ids.0']);
        $this->asociar([$this->alcaldia->id, $this->alcaldia->id])->assertUnprocessable();

        $this->assertSame([$this->alcaldia->id], $this->pivote());
    }

    public function test_an_archived_campaign_cannot_be_added_but_an_existing_link_survives(): void
    {
        $this->asociar([$this->archivada->id])->assertUnprocessable()
            ->assertJsonPath('errors.electoral_campaign_ids.0', 'La campaña «Concejo Girón 2023» está archivada: no se le pueden asociar eventos nuevos.');
        $this->assertSame([], $this->pivote());

        DB::table('electoral_campaign_events')->insert(['electoral_campaign_id' => $this->archivada->id, 'event_id' => $this->evento->id, 'created_at' => now()]);
        $this->asociar([$this->archivada->id, $this->alcaldia->id])->assertOk();
        $this->assertEqualsCanonicalizing([$this->archivada->id, $this->alcaldia->id], $this->pivote());
    }

    public function test_without_manage_eventos_it_is_403_and_for_another_group_event_too(): void
    {
        $consulta = $this->eventUser(Campaign::DEFAULT_ID, ['view.eventos', 'view.campanas', 'manage.campanas']);
        $this->asociar([$this->alcaldia->id], $consulta)->assertForbidden();

        $ajeno = $this->makeEvent($this->campY, ['municipio_id' => $this->giron]);
        $this->asociar([$this->alcaldia->id], null, $ajeno)->assertNotFound();
        $this->assertSame([], $this->pivote());
        $this->assertSame([], $this->pivote($ajeno->id));
    }

    public function test_with_the_module_off_or_without_campaign_permission_the_key_is_ignored(): void
    {
        $this->flag(false);
        $this->asociar([$this->alcaldia->id])->assertOk();
        $this->asociar(['basura'])->assertOk();
        $this->assertSame([], $this->pivote());
        $this->actingAs($this->editor)->get("/eventos/{$this->evento->id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('evento.campanas_electorales', null)->where('campanasElectorales', null));

        $this->flag(true);
        $sinCampanas = $this->eventUser(Campaign::DEFAULT_ID, ['manage.eventos', 'view.eventos']);
        $this->asociar([$this->alcaldia->id], $sinCampanas)->assertOk();
        $this->assertSame([], $this->pivote());
    }

    public function test_a_user_with_territory_only_reaches_campaigns_crossing_it_and_keeps_the_others(): void
    {
        $evGiron = $this->makeEvent(Campaign::DEFAULT_ID, ['municipio_id' => $this->giron]);
        DB::table('electoral_campaign_events')->insert(['electoral_campaign_id' => $this->alcaldia->id, 'event_id' => $evGiron->id, 'created_at' => now()]);
        $gironUser = $this->eventUser(Campaign::DEFAULT_ID, ['manage.eventos', 'view.eventos', 'view.campanas'], territory: [$this->giron]);

        $this->asociar([$this->alcaldia->id], $gironUser, $evGiron)->assertUnprocessable();
        $this->asociar([$this->gobernacion->id], $gironUser, $evGiron)->assertOk();
        $this->assertEqualsCanonicalizing([$this->alcaldia->id, $this->gobernacion->id], $this->pivote($evGiron->id),
            'The Bucaramanga campaign the user cannot see stays.');
        $this->asociar([], $gironUser, $evGiron)->assertOk();
        $this->assertSame([$this->alcaldia->id], $this->pivote($evGiron->id));
    }

    // --- figures of the board

    private function asistentes(CampaignEvent $e, string $status, int $n, array $extra = []): void
    {
        $rows = [];
        for ($i = 0; $i < $n; $i++) {
            $rows[] = array_merge([
                'id' => (string) Str::uuid(), 'event_id' => $e->id, 'campaign_id' => $e->campaign_id, 'nombres' => 'ASISTENTE', 'apellidos' => 'PRUEBA',
                'cedula' => (string) random_int(100000000, 999999999), 'source' => 'operador', 'link_status' => $status,
                'client_uuid' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now(),
            ], $extra);
        }
        DB::table('event_attendees')->insert($rows);
    }

    private function compromiso(CampaignEvent $e, string $estado, ?string $unidad = null): void
    {
        $acta = (string) Str::uuid();
        DB::table('event_actas')->insert(['id' => $acta, 'event_id' => $e->id, 'campaign_id' => $e->campaign_id, 'titulo' => 'Acta', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('event_compromisos')->insert(['id' => (string) Str::uuid(), 'acta_id' => $acta, 'event_id' => $e->id, 'campaign_id' => $e->campaign_id,
            'descripcion' => 'Arreglar la vía', 'estado' => $estado, 'geographic_unit_id' => $unidad, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function vincular(CampaignEvent $e, ?ElectoralCampaign $c = null): void
    {
        DB::table('electoral_campaign_events')->insert(['electoral_campaign_id' => ($c ?? $this->gobernacion)->id, 'event_id' => $e->id, 'created_at' => now()]);
    }

    // Departmental campaign: a realised event in Bucaramanga with 30 attendees (20 vinculado, 6 aprobado, 3 pendiente,
    // 1 descartado; 3 in Comuna 1 and 7 in Comuna 2), one in Girón with 2 aprobado, one cancelled, one deleted, one
    // future, and one of another group forced into the pivot.
    private function escenarioEventos(): void
    {
        $this->vincular($this->evento);
        $lider = $this->lider(Campaign::DEFAULT_ID, 'REPETIDO', '111');
        $this->asistentes($this->evento, 'vinculado', 3, ['comuna_id' => $this->comuna1]);
        $this->asistentes($this->evento, 'vinculado', 7, ['comuna_id' => $this->comuna2]);
        $this->asistentes($this->evento, 'vinculado', 9);
        $this->asistentes($this->evento, 'vinculado', 1, ['lider_id' => $lider]);
        $this->asistentes($this->evento, 'aprobado', 6);
        $this->asistentes($this->evento, 'pendiente', 3);
        $this->asistentes($this->evento, 'descartado', 1);
        $this->compromiso($this->evento, 'pendiente');
        $this->compromiso($this->evento, 'cumplido', $this->giron);

        $giron = $this->makeEvent(Campaign::DEFAULT_ID, ['nombre' => 'Gira Girón', 'municipio_id' => $this->giron]);
        $this->vincular($giron);
        $this->asistentes($giron, 'aprobado', 1);
        $this->asistentes($giron, 'vinculado', 1, ['lider_id' => $lider]);

        foreach ([['status' => 'cancelado'], ['deleted_at' => now()]] as $extra) {
            $fuera = $this->makeEvent(Campaign::DEFAULT_ID, ['municipio_id' => $this->bucaramanga] + $extra);
            $this->vincular($fuera);
            $this->asistentes($fuera, 'aprobado', 8);
            $this->compromiso($fuera, 'pendiente');
        }
        $futuro = $this->makeEvent(Campaign::DEFAULT_ID, ['municipio_id' => $this->bucaramanga, 'starts_at' => now()->addWeek()]);
        $this->vincular($futuro);
        $this->asistentes($futuro, 'vinculado', 5);

        $ajeno = $this->makeEvent($this->campY, ['municipio_id' => $this->bucaramanga]);
        $this->vincular($ajeno);
        $this->asistentes($ajeno, 'aprobado', 9, ['campaign_id' => $this->campY]);
    }

    private function estadisticas(?User $user = null, ?ElectoralCampaign $c = null)
    {
        return $this->actingAs($user ?? $this->viewer())->getJson('/campanas-electorales/'.($c ?? $this->gobernacion)->id.'/tablero/eventos');
    }

    public function test_figures_of_the_associated_events(): void
    {
        $this->escenarioEventos();
        $d = $this->estadisticas()->assertOk()->assertJsonPath('success', true)->json('data');

        $this->assertTrue($d['hay_eventos']);
        $this->assertSame(2, $d['realizados']);
        $this->assertSame(1, $d['proximos']);
        $this->assertSame(31, $d['asistentes']);
        $this->assertSame(30, $d['personas'], 'The same ficha in two events is one person.');
        $this->assertSame(7, $d['nuevos']);
        $this->assertNull($d['por_aprobar'], '3 people: less than 5, also in the totals.');
        $this->assertSame(['pendiente' => 1, 'en_curso' => 0, 'cumplido' => 1, 'no_cumplido' => 0, 'total' => 2], $d['compromisos']);

        $t = $d['por_territorio'];
        // Girón (2) is hidden; Bucaramanga (29) too, or 31 - 29 would give Girón.
        $this->assertSame(['eventos' => 1, 'asistentes' => null, 'nuevos' => null, 'compromisos' => 1],
            array_intersect_key($t[$this->bucaramanga], array_flip(['eventos', 'asistentes', 'nuevos', 'compromisos'])));
        $this->assertSame(1, $t[$this->giron]['eventos']);
        $this->assertNull($t[$this->giron]['asistentes'], '2 attendees: less than 5.');
        $this->assertNull($t[$this->giron]['nuevos']);
        $this->assertSame(1, $t[$this->giron]['compromisos'], 'A compromiso with its own municipio counts there.');
        $this->assertNull($t[$this->comuna1]['asistentes'], '3 attendees in the comuna: less than 5.');
        $this->assertNull($t[$this->comuna2]['asistentes'], 'Hidden too, the only other comuna with attendees.');

        $this->assertNoDeducible($d);
        $this->assertNull($t[$this->comuna2]['eventos']);
        $this->assertSame($this->bucaramanga, $t[$this->comuna2]['municipio_id']);
        $this->assertSame('Comuna 2 - Nororiental', $t[$this->comuna2]['nombre']);
        $this->assertNull($d['lista'], 'Without view.eventos there is no list.');
        $this->assertFalse($d['ver_eventos']);
    }

    public function test_the_list_only_with_view_eventos(): void
    {
        $this->escenarioEventos();
        $user = $this->eventUser(Campaign::DEFAULT_ID, ['view.campanas', 'view.eventos']);
        $d = $this->estadisticas($user)->assertOk()->json('data');

        $this->assertTrue($d['ver_eventos']);
        $this->assertCount(3, $d['lista'], 'Realised and future; not cancelled, deleted or of another group.');
        $this->assertFalse($d['lista'][0]['realizado']);
        $porId = array_column($d['lista'], null, 'id');
        $this->assertSame(29, $porId[$this->evento->id]['asistentes']);
        $this->assertSame('Bucaramanga', $porId[$this->evento->id]['municipio']);
    }

    public function test_a_campaign_without_events(): void
    {
        $d = $this->estadisticas()->assertOk()->json('data');

        $this->assertFalse($d['hay_eventos']);
        $this->assertSame(0, $d['asistentes']);
        $this->assertSame([], $d['por_territorio']);
    }

    public function test_a_user_with_territory_only_counts_their_municipios(): void
    {
        $this->escenarioEventos();
        $d = $this->estadisticas($this->viewer(territory: [$this->bucaramanga]))->assertOk()->json('data');

        $this->assertSame(1, $d['realizados']);
        $this->assertSame(29, $d['asistentes']);
        $this->assertSame(6, $d['nuevos']);
        $this->assertSame(29, $d['por_territorio'][$this->bucaramanga]['asistentes']);
        $this->assertNull($d['por_territorio'][$this->comuna1]['asistentes']);
        $this->assertNull($d['por_territorio'][$this->comuna2]['asistentes']);
        $this->assertArrayNotHasKey($this->giron, $d['por_territorio']);
        $this->assertNoDeducible($d);
        $this->assertSame(['pendiente' => 1, 'en_curso' => 0, 'cumplido' => 0, 'no_cumplido' => 0, 'total' => 1], $d['compromisos'],
            'The compromiso of Girón is outside the territory.');
    }

    public function test_a_user_of_one_small_municipio_gets_no_exact_total(): void
    {
        $this->escenarioEventos();
        $d = $this->estadisticas($this->viewer(territory: [$this->giron]))->assertOk()->json('data');

        $this->assertSame(1, $d['realizados']);
        $this->assertNull($d['asistentes'], 'Total 2: less than 5, it is the Girón row.');
        $this->assertNull($d['personas']);
        $this->assertNull($d['nuevos']);
        $this->assertSame(0, $d['por_aprobar']);
        $this->assertNull($d['por_territorio'][$this->giron]['asistentes']);
        $this->assertNoDeducible($d);
    }

    public function test_a_lone_small_comuna_reserves_its_municipio_and_the_total(): void
    {
        $this->vincular($this->evento, $this->alcaldia);
        $this->asistentes($this->evento, 'vinculado', 3, ['comuna_id' => $this->comuna1]);
        $this->asistentes($this->evento, 'vinculado', 5);
        $d = $this->estadisticas(null, $this->alcaldia)->assertOk()->json('data');
        $t = $d['por_territorio'];

        $this->assertNull($t[$this->comuna1]['asistentes']);
        $this->assertNull($t[$this->bucaramanga]['asistentes'], '8 - nothing visible would give the comuna.');
        $this->assertNull($d['asistentes']);
        $this->assertNoDeducible($d);
    }

    // Departmental campaign with one realised event per municipio and the given attendees: the people part of the JSON.
    private function figurasCon(array $porMunicipio): array
    {
        $c = $this->campana(['name' => 'Gobernación '.Str::random(4), 'cargo' => 'gobernacion', 'scope_level' => 'department']);
        foreach ($porMunicipio as $municipio => $n) {
            $e = $this->makeEvent(Campaign::DEFAULT_ID, ['municipio_id' => $municipio]);
            $this->vincular($e, $c);
            $this->asistentes($e, 'vinculado', $n);
        }
        $d = $this->estadisticas(null, $c)->assertOk()->json('data');
        $this->assertStringNotContainsString('reservado', json_encode($d), 'No reason is ever given for a hidden cell.');

        return [
            'asistentes' => $d['asistentes'], 'personas' => $d['personas'], 'nuevos' => $d['nuevos'],
            'filas' => array_map(fn ($f) => [$f['asistentes'], $f['nuevos']], $d['por_territorio']),
        ];
    }

    // 1 / 5 / 100 and 2 / 6 / 50: the small cell and the one hidden to protect it come out the same, so swapping their
    // values gives the very same JSON and none of them can be worked out.
    public function test_hidden_cells_are_indistinguishable(): void
    {
        foreach ([[1, 5, 100], [2, 6, 50]] as [$pequena, $protege, $grande]) {
            $a = $this->figurasCon([$this->giron => $pequena, $this->lebrija => $protege, $this->bucaramanga => $grande]);
            $b = $this->figurasCon([$this->giron => $protege, $this->lebrija => $pequena, $this->bucaramanga => $grande]);

            $this->assertNull($a['filas'][$this->giron][0]);
            $this->assertNull($a['filas'][$this->lebrija][0]);
            $this->assertSame($grande, $a['filas'][$this->bucaramanga][0]);
            $this->assertSame($pequena + $protege + $grande, $a['asistentes']);
            $this->assertSame($a, $b, "{$pequena}/{$protege}/{$grande}: swapping the hidden values changes nothing.");
        }
    }

    // Whatever is shown, no hidden cell is the only unknown of its level: in each level (the comunas of a municipio
    // under it, the municipios under the total) either its total is hidden or 0 or 2+ cells are.
    private function assertNoDeducible(array $d): void
    {
        foreach (['asistentes', 'nuevos'] as $campo) {
            $t = $d['por_territorio'];
            foreach ($t as $f) {
                $this->assertFalse($f[$campo] !== null && $f[$campo] > 0 && $f[$campo] < 5, "{$campo} {$f['nombre']} between 1 and 4");
            }
            $this->assertFalse($d[$campo] !== null && $d[$campo] > 0 && $d[$campo] < 5);
            $niveles = [[$d[$campo], array_filter($t, fn ($f) => $f['municipio_id'] === $f['id'])]];
            foreach ($t as $m) {
                if ($m['municipio_id'] === $m['id']) {
                    $niveles[] = [$m[$campo], array_filter($t, fn ($f) => $f['municipio_id'] === $m['id'] && $f['id'] !== $m['id'])];
                }
            }
            foreach ($niveles as [$padre, $celdas]) {
                $ocultas = count(array_filter($celdas, fn ($f) => $f[$campo] === null));
                $this->assertTrue($padre === null || $ocultas !== 1, "{$campo}: one hidden cell under a visible total");
            }
        }
    }

    // Random levels: a hidden cell is never the only unknown under a visible total, nothing from 1 to 4 is shown,
    // visible figures are exact and a zero is never hidden.
    public function test_secondary_suppression_on_random_territories(): void
    {
        mt_srand(20261201);
        for ($caso = 0; $caso < 500; $caso++) {
            $filas = [];
            $total = 0;
            for ($m = 0; $m < mt_rand(1, 4); $m++) {
                $mid = "m{$m}";
                $sumaComunas = 0;
                $comunas = [];
                for ($c = 0; $c < mt_rand(0, 3); $c++) {
                    $n = mt_rand(0, 8);
                    $sumaComunas += $n;
                    $comunas["{$mid}c{$c}"] = ['id' => "{$mid}c{$c}", 'municipio_id' => $mid, 'asistentes' => $n];
                }
                $valor = $sumaComunas + mt_rand(0, 6);
                $total += $valor;
                $filas[$mid] = ['id' => $mid, 'municipio_id' => $mid, 'asistentes' => $valor];
                $filas += $comunas;
            }
            [$v, $tot] = EventosCampana::suprimir($filas, 'asistentes', $total);

            $this->assertTrue($tot === null || $tot === $total);
            $this->assertFalse($tot !== null && $tot > 0 && $tot < 5);
            foreach ($filas as $id => $f) {
                $this->assertTrue($v[$id] === null || $v[$id] === $f['asistentes']);
                $this->assertFalse($v[$id] !== null && $v[$id] > 0 && $v[$id] < 5, "caso {$caso}: {$id} shown with {$v[$id]}");
                if ($f['asistentes'] === 0) {
                    $this->assertSame(0, $v[$id], 'A zero is never hidden.');
                }
            }
            $niveles = [[$tot, array_keys(array_filter($filas, fn ($f) => $f['municipio_id'] === $f['id']))]];
            foreach ($filas as $f) {
                if ($f['municipio_id'] === $f['id']) {
                    $niveles[] = [$v[$f['id']], array_keys(array_filter($filas, fn ($x) => $x['municipio_id'] === $f['id'] && $x['id'] !== $f['id']))];
                }
            }
            foreach ($niveles as [$padre, $ids]) {
                $ocultas = count(array_filter($ids, fn ($id) => $v[$id] === null));
                $this->assertTrue($padre === null || $ocultas !== 1, "caso {$caso}: one hidden cell under a visible total");
            }
        }
    }

    public function test_access_to_the_figures(): void
    {
        $this->escenarioEventos();
        $url = "/campanas-electorales/{$this->gobernacion->id}/tablero/eventos";

        $this->actingAs($this->eventUser(Campaign::DEFAULT_ID, ['view.eventos', 'manage.eventos']))->getJson($url)->assertForbidden();
        $this->estadisticas($this->viewer($this->campY))->assertNotFound();
        $this->estadisticas(null, $this->otroGrupo)->assertNotFound();
        $this->actingAs($this->viewer())->getJson('/campanas-electorales/'.Str::uuid().'/tablero/eventos')->assertNotFound();
        $this->actingAs($this->viewer())->getJson('/campanas-electorales/no-uuid/tablero/eventos')->assertNotFound();
        $this->estadisticas($this->viewer(territory: [$this->velez]), $this->alcaldia)->assertNotFound();
        $this->flag(false);
        $this->estadisticas()->assertNotFound();

        $this->flag(true);
        $this->app['auth']->forgetGuards();
        $this->getJson($url)->assertUnauthorized();
    }

    public function test_the_subgroup_sees_its_root_group_campaign_figures_only_through_visibility(): void
    {
        $this->escenarioEventos();
        // CD's user sees the subgroup X; X's user does not see CD's campaigns.
        $this->estadisticas($this->viewer($this->campX))->assertNotFound();
    }
}
