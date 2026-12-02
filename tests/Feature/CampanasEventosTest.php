<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignEvent;
use App\Models\ElectoralCampaign;
use App\Models\User;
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

    public function test_bug06_a_text_instead_of_a_list_gets_one_clear_message(): void
    {
        $res = $this->actingAs($this->editor)->putJson('/eventos/'.$this->evento->id, ['electoral_campaign_ids' => $this->alcaldia->id])
            ->assertUnprocessable();
        $this->assertSame(['El campo campañas electorales debe ser una lista.'], $res->json('errors.electoral_campaign_ids'));
        $this->assertSame([], $this->pivote());

        $this->asociar(array_map(fn () => (string) Str::uuid(), range(1, 21)))->assertUnprocessable()
            ->assertJsonPath('errors.electoral_campaign_ids.0', 'Puede asociar como máximo 20 campañas electorales.');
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

    // No people figure by territory (attendees, nuevos) anywhere in the JSON: only activities.
    private function assertSinDesglose(array $d): void
    {
        $this->assertFalse($d['desglose_personas']);
        foreach (['asistentes', 'personas', 'nuevos', 'por_aprobar'] as $campo) {
            $this->assertArrayNotHasKey($campo, $d, "No total of people ({$campo}) without Eventos.");
        }
        $this->assertSame('Las cifras de asistentes las ve quien maneja Eventos.', $d['nota']);
        foreach ($d['por_territorio'] as $f) {
            $this->assertSame(['id', 'nombre', 'tipo', 'municipio_id', 'eventos', 'proximos', 'compromisos'], array_keys($f), $f['nombre']);
            $this->assertNotContains($f['tipo'], ['comuna', 'corregimiento'], 'Comunas only come from attendees.');
        }
    }

    public function test_without_view_eventos_no_people_figure_only_activities(): void
    {
        $this->escenarioEventos();
        $d = $this->estadisticas()->assertOk()->assertJsonPath('success', true)->json('data');

        $this->assertTrue($d['hay_eventos']);
        $this->assertSame(2, $d['realizados']);
        $this->assertSame(1, $d['proximos']);
        $this->assertSame(['pendiente' => 1, 'en_curso' => 0, 'cumplido' => 1, 'no_cumplido' => 0, 'total' => 2], $d['compromisos']);
        $this->assertSinDesglose($d);

        $t = $d['por_territorio'];
        $this->assertSame(['eventos' => 1, 'proximos' => 1, 'compromisos' => 1],
            array_intersect_key($t[$this->bucaramanga], array_flip(['eventos', 'proximos', 'compromisos'])));
        $this->assertSame(['eventos' => 1, 'proximos' => 0, 'compromisos' => 1],
            array_intersect_key($t[$this->giron], array_flip(['eventos', 'proximos', 'compromisos'])), 'A compromiso with its own municipio counts there.');
        $this->assertNull($d['lista']);
        $this->assertFalse($d['ver_eventos']);
    }

    public function test_with_view_eventos_the_breakdown_is_exact(): void
    {
        $this->escenarioEventos();
        foreach ([['view.campanas', 'view.eventos'], ['view.campanas', 'manage.eventos']] as $permisos) {
            $d = $this->estadisticas($this->eventUser(Campaign::DEFAULT_ID, $permisos))->assertOk()->json('data');

            $this->assertTrue($d['desglose_personas']);
            $this->assertSame(31, $d['asistentes']);
            $this->assertSame(30, $d['personas'], 'The same ficha in two events is one person.');
            $this->assertSame(7, $d['nuevos']);
            $this->assertSame(3, $d['por_aprobar'], 'Exact: they see these attendees in Eventos.');
            $t = $d['por_territorio'];
            $this->assertSame(29, $t[$this->bucaramanga]['asistentes']);
            $this->assertSame(6, $t[$this->bucaramanga]['nuevos']);
            $this->assertSame(2, $t[$this->giron]['asistentes']);
            $this->assertSame(1, $t[$this->giron]['nuevos']);
            $this->assertSame(3, $t[$this->comuna1]['asistentes']);
            $this->assertSame(7, $t[$this->comuna2]['asistentes']);
            $this->assertNull($t[$this->comuna2]['eventos']);
            $this->assertSame($this->bucaramanga, $t[$this->comuna2]['municipio_id']);
            $this->assertSame('Comuna 2 - Nororiental', $t[$this->comuna2]['nombre']);
        }
    }

    public function test_small_cells_cannot_be_subtracted_without_view_eventos(): void
    {
        // 1 / 1 / 100: with figures of people the small ones could be worked out; without Eventos there are none.
        $c = $this->campana(['name' => 'Gobernación 1-1-100', 'cargo' => 'gobernacion', 'scope_level' => 'department']);
        foreach ([$this->giron => 1, $this->lebrija => 1, $this->bucaramanga => 100] as $municipio => $n) {
            $e = $this->makeEvent(Campaign::DEFAULT_ID, ['municipio_id' => $municipio]);
            $this->vincular($e, $c);
            $this->asistentes($e, 'aprobado', $n);
        }
        $d = $this->estadisticas(null, $c)->assertOk()->json('data');

        $this->assertSinDesglose($d);
        $this->assertSame(1, $d['por_territorio'][$this->giron]['eventos']);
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
        $this->assertArrayNotHasKey('asistentes', $d);
        $this->assertSame([], $d['por_territorio']);
    }

    public function test_a_user_with_territory_only_counts_their_municipios(): void
    {
        $this->escenarioEventos();
        $d = $this->estadisticas($this->viewer(territory: [$this->bucaramanga]))->assertOk()->json('data');

        $this->assertSame(1, $d['realizados']);
        $this->assertSinDesglose($d);
        $this->assertArrayNotHasKey($this->giron, $d['por_territorio']);
        $this->assertSame(['pendiente' => 1, 'en_curso' => 0, 'cumplido' => 0, 'no_cumplido' => 0, 'total' => 1], $d['compromisos'],
            'The compromiso of Girón is outside the territory.');

        $conEventos = $this->eventUser(Campaign::DEFAULT_ID, ['view.campanas', 'view.eventos'], territory: [$this->bucaramanga]);
        $e = $this->estadisticas($conEventos)->assertOk()->json('data');
        $this->assertSame(29, $e['asistentes']);
        $this->assertSame(6, $e['nuevos']);
        $this->assertSame(29, $e['por_territorio'][$this->bucaramanga]['asistentes']);
        $this->assertArrayNotHasKey($this->giron, $e['por_territorio']);
    }

    // BUG-08: what the board's panel and «Eventos» column read for each territory.
    public function test_bug08_by_territory_the_board_gets_realised_events_and_compromisos_and_people_only_with_eventos(): void
    {
        $this->escenarioEventos();
        $this->compromiso($this->evento, 'en_curso', $this->comuna1);

        $sin = $this->estadisticas()->assertOk()->json('data')['por_territorio'];
        $this->assertSame(1, $sin[$this->bucaramanga]['eventos'], 'Realised only: not the cancelled, deleted, future nor other group ones');
        $this->assertSame(1, $sin[$this->bucaramanga]['compromisos']);
        $this->assertSame(['eventos' => null, 'compromisos' => 1], array_intersect_key($sin[$this->comuna1], array_flip(['eventos', 'compromisos'])),
            'A comuna has no events of its own, only its compromisos');
        foreach ($sin as $f) {
            $this->assertArrayNotHasKey('asistentes', $f, $f['nombre']);
        }

        $con = $this->estadisticas($this->eventUser(Campaign::DEFAULT_ID, ['view.campanas', 'view.eventos']))->assertOk()->json('data')['por_territorio'];
        $this->assertSame(1, $con[$this->bucaramanga]['eventos']);
        $this->assertSame(3, $con[$this->comuna1]['asistentes']);
        $this->assertSame(1, $con[$this->comuna1]['compromisos']);
    }

    public function test_a_user_of_one_small_municipio_without_view_eventos_gets_no_people_figure(): void
    {
        $this->escenarioEventos();
        $d = $this->estadisticas($this->viewer(territory: [$this->giron]))->assertOk()->json('data');

        $this->assertSame(1, $d['realizados']);
        $this->assertSinDesglose($d);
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
