<?php

namespace Tests\Feature;

use App\Actions\Votantes\MergeLideres;
use App\Models\Campaign;
use App\Models\ElectoralCampaign;
use App\Models\ElectoralCampaignGoal;
use App\Models\User;
use App\Services\CampanasElectorales\ConfirmacionesCampana;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Concerns\BuildsCampanasScenario;
use Tests\TestCase;

// Personas y confirmaciones del tablero (docs/campanas-electorales.md, Fase B, ADR-F7) on SQLite with synthetic fichas.
// Scenario: departamental campaign of the CD; Bucaramanga with 30 fichas in Comuna 1, 4 without comuna and 2 leaders
// by cargo, tipo and box plus a «Lideresa» (not a leader); Girón with 3 fichas; fichas of subgroup X and of group Y,
// an inactive and a deceased one in Comuna 1.
class CampanasConfirmacionesTest extends TestCase
{
    use BuildsCampanasScenario;

    private ElectoralCampaign $c;

    private array $comuna1Ids = [];

    private string $porCargo;

    private string $porTipo;

    private string $porCasilla;

    private string $lideresa;

    private string $inactiva;

    private string $fallecida;

    private string $deX;

    private string $deY;

    private string $enGiron;

    private string $sinComuna;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCampanas();
        $this->flag(true);
        Carbon::setTestNow(Carbon::parse('2026-12-09 15:00:00', 'UTC'));

        $this->c = $this->campana(['name' => 'Gobernación 2027', 'cargo' => 'gobernacion', 'election_date' => '2027-10-31']);
        ElectoralCampaignGoal::create(['electoral_campaign_id' => $this->c->id, 'geographic_unit_id' => $this->bucaramanga, 'votantes_meta' => 100]);

        for ($i = 1; $i <= 26; $i++) {
            $this->comuna1Ids[] = $this->persona(sprintf('Persona %02d', $i), ['cedula' => '10986'.sprintf('%05d', $i)]);
        }
        $this->porCargo = $this->persona('Zoila Cargo', ['cargo' => 'Líder comunal']);
        $this->porTipo = $this->persona('Zoe Tipo', ['tipo' => 'nuevo_lider']);
        $this->porCasilla = $this->persona('Zara Casilla', ['es_lider' => true]);
        $this->lideresa = $this->persona('Zulma Lideresa', ['cargo' => 'Lideresa']);
        $this->inactiva = $this->persona('Inactiva Uno', ['is_active' => false]);
        $this->fallecida = $this->persona('Fallecida Uno', ['fallecido' => true]);
        $this->deX = $this->persona('De Subgrupo', [], $this->campX);
        $this->deY = $this->persona('De Otro Grupo', [], $this->campY);
        $this->sinComuna = $this->persona('Sin Comuna', ['comuna_id' => null]);
        for ($i = 0; $i < 3; $i++) {
            $this->persona('Sin Comuna '.$i, ['comuna_id' => null]);
        }
        $this->enGiron = $this->persona('Vive En Giron', ['geographic_unit_id' => $this->giron, 'comuna_id' => null]);
        $this->persona('Giron Dos', ['geographic_unit_id' => $this->giron, 'comuna_id' => null]);
        $this->persona('Giron Tres', ['geographic_unit_id' => $this->giron, 'comuna_id' => null]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function persona(string $nombre, array $extra = [], string $grupo = Campaign::DEFAULT_ID): string
    {
        $id = (string) Str::uuid();
        DB::table('lideres')->insert(array_merge([
            'id' => $id, 'campaign_id' => $grupo, 'geographic_unit_id' => $this->bucaramanga, 'comuna_id' => $this->comuna1,
            'nombre' => $nombre, 'cedula' => '7'.random_int(100000000, 999999999), 'telefono' => '3001112233', 'municipio' => '',
            'barrio' => 'Centro', 'puesto_votacion' => 'Colegio 1', 'tipo' => 'votante', 'cargo' => null,
            'is_active' => true, 'fallecido' => false, 'es_lider' => false, 'created_at' => '2026-10-05 15:00:00', 'updated_at' => '2026-10-05 15:00:00',
        ], $extra));

        return $id;
    }

    // Who calls: sees people and writes data, without managing campaigns.
    private function operadora(?array $territorio = null, string $grupo = Campaign::DEFAULT_ID): User
    {
        return $this->eventUser($grupo, ['view.votantes', 'write.data', 'view.campanas'], 'R02_ADMIN_FUNCIONAL', $territorio);
    }

    private function personas(User $u, string $unit, string $query = '', ?ElectoralCampaign $c = null)
    {
        return $this->actingAs($u)->getJson('/campanas-electorales/'.($c ?? $this->c)->id."/tablero/territorio/{$unit}/personas{$query}");
    }

    private function marcar(User $u, string $liderId, array $body, ?ElectoralCampaign $c = null)
    {
        return $this->actingAs($u)->putJson('/campanas-electorales/'.($c ?? $this->c)->id."/confirmaciones/{$liderId}", $body);
    }

    private function filas(): int
    {
        return DB::table('electoral_campaign_confirmaciones')->count();
    }

    private function audits(): int
    {
        return DB::table('audit_logs')->where('action', ConfirmacionesCampana::ACCION)->count();
    }

    private function t(array $data, string $id): array
    {
        return collect($data['territorios'])->firstWhere('id', $id);
    }

    // ---------------------------------------------------------------- list

    public function test_the_list_of_a_comuna_has_its_active_living_fichas_of_the_group_25_per_page_by_name(): void
    {
        $esperado = DB::table('lideres')->where('comuna_id', $this->comuna1)->where('campaign_id', Campaign::DEFAULT_ID)
            ->where('is_active', true)->where('fallecido', false)->count();
        $u = $this->operadora();
        $p1 = $this->personas($u, $this->comuna1)->assertOk()->json();
        $p2 = $this->personas($u, $this->comuna1, '?page=2')->assertOk()->json();

        $this->assertSame(30, $esperado);
        $this->assertSame(['total' => 30, 'page' => 1, 'per_page' => 25], $p1['meta']);
        $this->assertCount(25, $p1['data']);
        $this->assertCount(5, $p2['data']);
        $p99 = $this->personas($u, $this->comuna1, '?page=99')->assertOk()->json();
        $this->assertSame(['total' => 30, 'page' => 2, 'per_page' => 25], $p99['meta'], 'A page past the end shows the last one');
        $this->assertSame(array_column($p2['data'], 'id'), array_column($p99['data'], 'id'));
        $this->assertSame(1, $this->personas($u, $this->comuna1, '?page=5&q=nadie')->json('meta.page'), 'With nobody it is page 1');
        $ids = array_column([...$p1['data'], ...$p2['data']], 'id');
        $this->assertNotContains($this->inactiva, $ids);
        $this->assertNotContains($this->fallecida, $ids);
        $this->assertNotContains($this->deX, $ids, 'Never the fichas of a subgroup');
        $this->assertNotContains($this->deY, $ids);
        $this->assertSame('Persona 01', $p1['data'][0]['nombre']);
        $this->assertSame(['id', 'nombre', 'cedula', 'celular', 'barrio', 'puesto_votacion', 'es_lider', 'municipio', 'tipo', 'cargo', 'partido',
            'destacado', 'confirmado', 'descripcion', 'confirmado_por_nombre', 'confirmado_at', 'version'], array_keys($p1['data'][0]));
        $this->assertSame(['confirmar' => true], $p1['can']);
    }

    public function test_each_person_carries_the_mapa_politico_columns_municipio_tipo_cargo_partido_and_star(): void
    {
        DB::table('lideres')->where('id', $this->porCargo)->update(['partido' => 'CENTRO DEMOCRÁTICO', 'destacado' => true, 'municipio' => 'BUCARAMANGA']);
        $u = $this->operadora();
        $fila = fn (string $id, User $quien) => collect($this->personas($quien, $this->comuna1, '?q='.urlencode(DB::table('lideres')->where('id', $id)->value('nombre')))->assertOk()->json('data'))->firstWhere('id', $id);

        $this->assertSame(['municipio' => 'BUCARAMANGA', 'tipo' => 'Votantes', 'cargo' => 'Líder comunal', 'partido' => 'CENTRO DEMOCRÁTICO', 'destacado' => true],
            array_intersect_key($fila($this->porCargo, $u), array_flip(['municipio', 'tipo', 'cargo', 'partido', 'destacado'])));
        $otra = $fila($this->porTipo, $u);
        $this->assertSame('Bucaramanga', $otra['municipio'], 'Without the text of the ficha, the name of its municipio');
        $this->assertSame('Nuevos Líderes', $otra['tipo']);
        $this->assertNull($otra['partido']);
        $this->assertFalse($otra['destacado']);

        // An event attendee reads as a lider to who does not see Eventos, as in the Mapa Político.
        DB::table('lideres')->where('id', $this->comuna1Ids[0])->update(['tipo' => 'asistente_evento']);
        $this->assertSame('Líderes', $fila($this->comuna1Ids[0], $u)['tipo']);
        $conEventos = $this->eventUser(Campaign::DEFAULT_ID, ['view.votantes', 'write.data', 'view.campanas', 'view.eventos'], 'R02_ADMIN_FUNCIONAL');
        $this->assertSame('Asistentes a eventos', $fila($this->comuna1Ids[0], $conEventos)['tipo']);
    }

    public function test_filters_by_leaders_votantes_state_sin_comuna_and_search_by_name_or_cedula(): void
    {
        $u = $this->operadora();
        $lideres = array_column($this->personas($u, $this->comuna1, '?tipo=lideres')->assertOk()->json('data'), 'id');
        $this->assertEqualsCanonicalizing([$this->porCargo, $this->porTipo, $this->porCasilla], $lideres, '«Lideresa» is not a leader');
        $votantes = $this->personas($u, $this->comuna1, '?tipo=votantes')->json();
        $this->assertSame(27, $votantes['meta']['total']);
        $this->assertSame([$this->lideresa], array_column($this->personas($u, $this->comuna1, '?tipo=votantes&q=zulma')->json('data'), 'id'));

        $this->assertSame([$this->comuna1Ids[4]], array_column($this->personas($u, $this->comuna1, '?q=1098600005')->json('data'), 'id'));
        $this->assertSame([$this->comuna1Ids[4]], array_column($this->personas($u, $this->comuna1, '?q=1.098.600.005')->json('data'), 'id'));
        $this->assertSame(26, $this->personas($u, $this->comuna1, '?q=109860')->json('meta.total'), 'A prefix from 6 digits');
        $this->assertSame([$this->porCargo], array_column($this->personas($u, $this->comuna1, '?q=zoila')->json('data'), 'id'));
        $this->assertSame(0, $this->personas($u, $this->comuna1, '?q=%25')->json('meta.total'), 'A % is searched as text');

        $this->assertSame(34, $this->personas($u, $this->bucaramanga)->json('meta.total'), 'The municipio lists all its fichas');
        $this->assertSame(4, $this->personas($u, $this->bucaramanga, '?sin_comuna=1')->json('meta.total'));

        $this->marcar($u, $this->porTipo, ['confirmado' => true])->assertOk();
        $this->assertSame([$this->porTipo], array_column($this->personas($u, $this->comuna1, '?estado=confirmados')->json('data'), 'id'));
        $this->assertSame(29, $this->personas($u, $this->comuna1, '?estado=sin_confirmar')->json('meta.total'));
        $this->personas($u, $this->comuna1, '?tipo=todos')->assertUnprocessable();
    }

    // ---------------------------------------------------------------- confirm

    public function test_confirming_saves_who_one_row_an_audit_and_moves_the_board_without_waiting_for_the_cache(): void
    {
        $u = $this->operadora();
        $antes = $this->actingAs($u)->getJson("/campanas-electorales/{$this->c->id}/tablero")->assertOk()->json('data');
        $this->assertSame(0, $antes['totales']['confirmados']['total']);

        $r = $this->marcar($u, $this->comuna1Ids[0], ['confirmado' => true, 'version' => 0])->assertOk()->json();
        $this->assertTrue($r['data']['confirmado']);
        $this->assertSame($u->name, $r['data']['confirmado_por_nombre']);
        $this->assertSame('2026-12-09T15:00:00+00:00', $r['data']['confirmado_at']);
        $this->assertSame(1, $r['data']['version']);
        $this->assertSame(['total' => 1, 'lideres' => 0], $r['conteos'][$this->bucaramanga]);
        $this->assertSame(['total' => 1, 'lideres' => 0], $r['conteos'][$this->comuna1]);

        $row = DB::table('electoral_campaign_confirmaciones')->first();
        $this->assertSame(1, $this->filas());
        $this->assertSame($u->id, $row->confirmado_por);
        $this->assertSame($u->id, $row->updated_by);
        $audit = DB::table('audit_logs')->where('action', ConfirmacionesCampana::ACCION)->first();
        $this->assertSame('electoral_campaign', $audit->entity_type);
        $this->assertSame($this->c->id, $audit->entity_id);
        $this->assertSame($this->comuna1Ids[0], json_decode($audit->metadata, true)['lider_id']);
        $this->assertSame(['confirmado' => false, 'descripcion' => null], json_decode($audit->before_state, true));
        $this->assertSame(['confirmado' => true, 'descripcion' => null], json_decode($audit->after_state, true));

        $fila = collect($this->personas($u, $this->comuna1)->json('data'))->firstWhere('id', $this->comuna1Ids[0]);
        $this->assertTrue($fila['confirmado'], 'Still marked after a reload');

        $despues = $this->actingAs($u)->getJson("/campanas-electorales/{$this->c->id}/tablero")->assertOk()->json('data');
        $this->assertSame(['total' => 1, 'fichas' => 37, 'pct' => 0.027, 'lideres' => 0, 'lideres_fichas' => 3], $despues['totales']['confirmados']);
        $this->assertSame(['total' => 1, 'lideres' => 0], $this->t($despues, $this->comuna1)['confirmados']);
        $this->assertSame(['total' => 1, 'lideres' => 0], $this->t($despues, $this->bucaramanga)['confirmados']);
        $this->assertSame(['total' => 0, 'lideres' => 0], $this->t($despues, $this->giron)['confirmados']);
    }

    public function test_a_double_click_writes_one_row_and_one_audit_and_unconfirming_keeps_the_description(): void
    {
        $u = $this->operadora();
        $this->marcar($u, $this->porCargo, ['confirmado' => true, 'descripcion' => 'Va con la familia', 'version' => 0])->assertOk();
        $this->marcar($u, $this->porCargo, ['confirmado' => true, 'descripcion' => 'Va con la familia', 'version' => 0])->assertOk()
            ->assertJsonPath('cambio', false);
        $this->assertSame(1, $this->filas());
        $this->assertSame(1, $this->audits());

        $r = $this->marcar($u, $this->porCargo, ['confirmado' => false, 'version' => 1])->assertOk()->json('data');
        $this->assertFalse($r['confirmado']);
        $this->assertNull($r['confirmado_at']);
        $this->assertNull($r['confirmado_por_nombre']);
        $this->assertSame('Va con la familia', $r['descripcion']);
        $row = DB::table('electoral_campaign_confirmaciones')->first();
        $this->assertNull($row->confirmado_at);
        $this->assertNull($row->confirmado_por);
        $this->assertSame(2, $this->audits());

        // The history shows only what stands today: unconfirmed, with its note and who wrote it.
        $h = $this->actingAs($u)->getJson("/campanas-electorales/{$this->c->id}/confirmaciones/{$this->porCargo}/historial")->assertOk()->json('data');
        $this->assertFalse($h['confirmado']);
        $this->assertNull($h['confirmado_por']);
        $this->assertSame('Va con la familia', $h['descripcion']);
        $this->assertSame($u->name, $h['descripcion_por']);
    }

    public function test_the_history_hides_a_note_that_was_deleted_or_replaced(): void
    {
        $u = $this->operadora();
        $url = "/campanas-electorales/{$this->c->id}/confirmaciones/{$this->porCargo}/historial";
        $this->marcar($u, $this->porCargo, ['descripcion' => 'Dato equivocado', 'version' => 0])->assertOk();
        $this->marcar($u, $this->porCargo, ['descripcion' => null, 'version' => 1])->assertOk();
        $h = $this->actingAs($u)->getJson($url)->assertOk()->json('data');
        $this->assertNull($h['descripcion']);
        $this->assertNull($h['descripcion_por']);
        $this->assertStringNotContainsString('Dato equivocado', json_encode($h));

        $this->marcar($u, $this->porCargo, ['descripcion' => 'Primera', 'version' => 2])->assertOk();
        $this->marcar($u, $this->porCargo, ['descripcion' => 'Corregida', 'version' => 3])->assertOk();
        $h = $this->actingAs($u)->getJson($url)->assertOk()->json('data');
        $this->assertSame('Corregida', $h['descripcion']);
        $this->assertStringNotContainsString('Primera', json_encode($h));
        $this->assertStringNotContainsString('Dato equivocado', json_encode($h));
        // The audit keeps everything for the audit.
        $this->assertSame(4, $this->audits());
    }

    public function test_the_description_up_to_280_spaces_only_is_null_and_an_empty_body_is_refused(): void
    {
        $u = $this->operadora();
        $this->marcar($u, $this->comuna1Ids[1], ['descripcion' => str_repeat('a', 281)])->assertUnprocessable()->assertJsonValidationErrors('descripcion');
        $this->marcar($u, $this->comuna1Ids[1], [])->assertUnprocessable()->assertJsonValidationErrors('confirmado');
        $this->assertSame(0, $this->filas());

        $this->marcar($u, $this->comuna1Ids[1], ['descripcion' => str_repeat('a', 280)])->assertOk()->assertJsonPath('data.descripcion', str_repeat('a', 280));
        $this->marcar($u, $this->comuna1Ids[1], ['descripcion' => '   '])->assertOk()->assertJsonPath('data.descripcion', null);
        $this->assertFalse((bool) DB::table('electoral_campaign_confirmaciones')->value('confirmado'), 'Writing the description does not confirm');
    }

    public function test_a_put_with_only_the_defaults_on_someone_untouched_writes_nothing(): void
    {
        $u = $this->operadora();
        $huella = app(ConfirmacionesCampana::class)->huella($this->c);
        foreach ([['confirmado' => false], ['descripcion' => '   '], ['descripcion' => null], ['confirmado' => false, 'descripcion' => '']] as $body) {
            $this->marcar($u, $this->comuna1Ids[3], $body + ['version' => 0])->assertOk()
                ->assertJsonPath('cambio', false)->assertJsonPath('data.confirmado', false)->assertJsonPath('data.version', 0);
        }
        $this->assertSame(0, $this->filas());
        $this->assertSame(0, $this->audits());
        $this->assertSame($huella, app(ConfirmacionesCampana::class)->huella($this->c), 'The board cache is not invalidated');
    }

    public function test_an_old_version_is_a_409_without_changes(): void
    {
        $ana = $this->operadora();
        $luis = $this->operadora();
        $this->marcar($ana, $this->comuna1Ids[2], ['confirmado' => true, 'version' => 0])->assertOk();

        $this->marcar($luis, $this->comuna1Ids[2], ['descripcion' => 'No contesta', 'version' => 0])
            ->assertStatus(409)->assertJsonPath('message', ConfirmacionesCampana::CONFLICTO);
        $row = DB::table('electoral_campaign_confirmaciones')->first();
        $this->assertNull($row->descripcion);
        $this->assertSame($ana->id, $row->confirmado_por);
        $this->assertSame(1, $this->audits());
    }

    // ---------------------------------------------------------------- permissions, group and territory

    public function test_without_view_votantes_there_are_no_people_and_without_write_data_no_writing(): void
    {
        $consulta = $this->viewer();
        $this->personas($consulta, $this->comuna1)->assertForbidden()->assertHeader('Content-Type', 'application/json');
        $this->marcar($consulta, $this->comuna1Ids[0], ['confirmado' => true])->assertForbidden();
        $this->actingAs($consulta)->getJson("/campanas-electorales/{$this->c->id}/confirmaciones/{$this->comuna1Ids[0]}/historial")->assertForbidden();

        $lectora = $this->eventUser(Campaign::DEFAULT_ID, ['view.votantes', 'view.campanas']);
        $this->assertSame(['confirmar' => false], $this->personas($lectora, $this->comuna1)->assertOk()->json('can'));
        $this->marcar($lectora, $this->comuna1Ids[0], ['confirmado' => true])->assertForbidden();

        $sinCampanas = $this->eventUser(Campaign::DEFAULT_ID, ['view.votantes', 'write.data']);
        $this->personas($sinCampanas, $this->comuna1)->assertForbidden();
        $this->marcar($sinCampanas, $this->comuna1Ids[0], ['confirmado' => true])->assertForbidden();
        $this->assertSame(0, $this->filas());
    }

    public function test_a_territory_operator_confirms_in_their_municipio_and_gets_404_outside(): void
    {
        $giron = $this->operadora([$this->giron]);
        $this->personas($giron, $this->comuna1)->assertNotFound();
        $this->personas($giron, $this->bucaramanga)->assertNotFound();
        $this->marcar($giron, $this->comuna1Ids[0], ['confirmado' => true])->assertNotFound();

        $this->assertSame(3, $this->personas($giron, $this->giron)->assertOk()->json('meta.total'));
        $this->marcar($giron, $this->enGiron, ['confirmado' => true])->assertOk();
        $d = $this->actingAs($giron)->getJson("/campanas-electorales/{$this->c->id}/tablero")->assertOk()->json('data');
        $this->assertSame(['total' => 1, 'fichas' => 3, 'pct' => 0.3333, 'lideres' => 0, 'lideres_fichas' => 0], $d['totales']['confirmados']);
    }

    public function test_fichas_outside_the_universe_are_404_and_other_groups_campaigns_403_archived_422(): void
    {
        $u = $this->operadora();
        foreach ([$this->deX, $this->deY, $this->inactiva, $this->fallecida, (string) Str::uuid()] as $id) {
            $this->marcar($u, $id, ['confirmado' => true])->assertNotFound();
        }

        $deSubgrupo = $this->campana(['name' => 'Campaña de X', 'cargo' => 'gobernacion'], null, $this->campX);
        $this->personas($u, $this->comuna1, '', $deSubgrupo)->assertOk()->assertJsonPath('can.confirmar', false);
        $this->marcar($u, $this->deX, ['confirmado' => true], $deSubgrupo)->assertForbidden();

        $deOtro = $this->campana(['name' => 'Campaña de Y', 'cargo' => 'gobernacion'], null, $this->campY);
        $this->personas($u, $this->comuna1, '', $deOtro)->assertNotFound();
        $this->marcar($u, $this->deY, ['confirmado' => true], $deOtro)->assertNotFound();

        $archivada = $this->campana(['name' => 'Archivada', 'cargo' => 'gobernacion'], null, Campaign::DEFAULT_ID, ElectoralCampaign::ARCHIVED);
        $this->marcar($u, $this->comuna1Ids[0], ['confirmado' => true], $archivada)->assertUnprocessable();
        $this->assertSame(['confirmar' => false], $this->personas($u, $this->comuna1, '', $archivada)->json('can'));

        $alcGiron = $this->campana(['name' => 'Alcaldía Girón', 'cargo' => 'alcaldia', 'scope_level' => 'municipality'], [$this->giron]);
        $this->marcar($u, $this->comuna1Ids[0], ['confirmado' => true], $alcGiron)->assertNotFound();
        $this->personas($u, $this->comuna1, '', $alcGiron)->assertNotFound();
        $this->assertSame(0, $this->filas());
    }

    public function test_a_superadmin_looking_at_a_subgroup_only_reads(): void
    {
        $deSubgrupo = $this->campana(['name' => 'Campaña de X', 'cargo' => 'gobernacion'], null, $this->campX);
        $super = $this->superadmin();
        $this->personas($super, $this->comuna1, '', $deSubgrupo)->assertOk();
        $this->marcar($super, $this->deX, ['confirmado' => true], $deSubgrupo)->assertForbidden();
    }

    // ---------------------------------------------------------------- events, unify, privacy

    public function test_approving_event_attendees_never_confirms_them(): void
    {
        $manager = $this->manager(Campaign::DEFAULT_ID, null, ['manage.eventos']);
        $event = $this->makeEvent(Campaign::DEFAULT_ID);
        $att = (string) Str::uuid();
        DB::table('event_attendees')->insert([
            'id' => $att, 'event_id' => $event->id, 'campaign_id' => Campaign::DEFAULT_ID, 'lider_id' => null,
            'nombres' => 'Asiste', 'apellidos' => 'Al Evento', 'cedula' => '55667788', 'celular' => '3001234567',
            'barrio' => 'Centro', 'barrio_normalizado' => 'centro', 'source' => 'operador', 'link_status' => 'pendiente',
            'client_uuid' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($manager)->postJson("/eventos/{$event->id}/asistentes/aprobar", ['ids' => [$att]])->assertOk();
        $ficha = DB::table('event_attendees')->where('id', $att)->value('lider_id');

        $this->assertNotNull($ficha, 'The attendee became a ficha');
        $this->assertSame(0, $this->filas(), 'but nobody confirmed it');
        $fila = collect($this->personas($manager, $this->giron)->assertOk()->json('data'))->firstWhere('id', $ficha);
        $this->assertFalse($fila['confirmado']);
    }

    public function test_alcance_politico_never_enters_the_board_nor_the_list_of_people_of_a_campana(): void
    {
        if (! Schema::hasTable('lider_municipios_influencia')) {
            Schema::create('lider_municipios_influencia', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('lider_id');
                $t->uuid('geographic_unit_id');
                $t->string('municipio_name')->nullable();
                $t->string('origen', 20)->nullable();
                $t->boolean('alcance_politico')->default(false);
                $t->uuid('created_by')->nullable();
                $t->timestamps();
            });
        }
        $giron = $this->operadora([$this->giron]);
        $admin = $this->operadora();
        $leer = fn () => [
            collect($this->personas($giron, $this->giron)->assertOk()->json('data'))->pluck('id')->sort()->values()->all(),
            $this->personas($giron, $this->giron)->json('meta.total'),
            $this->personas($admin, $this->bucaramanga)->assertOk()->json('meta.total'),
            $this->actingAs($giron)->getJson("/campanas-electorales/{$this->c->id}/tablero")->assertOk()->json('data.totales'),
            $this->actingAs($admin)->getJson("/campanas-electorales/{$this->c->id}/tablero")->assertOk()->json('data.totales'),
        ];
        $this->marcar($giron, $this->enGiron, ['confirmado' => true])->assertOk();
        $sin = $leer();

        // A person of Bucaramanga (and a leader of the same comuna) with alcance in Girón, marked by hand.
        foreach ([$this->comuna1Ids[0], $this->porCargo] as $id) {
            DB::table('lider_municipios_influencia')->insert([
                'id' => (string) Str::uuid(), 'lider_id' => $id, 'geographic_unit_id' => $this->giron, 'municipio_name' => 'Girón',
                'alcance_politico' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->assertSame($sin, $leer(), 'same people, same totals and same confirmations with and without the marks');
        $this->marcar($giron, $this->comuna1Ids[0], ['confirmado' => true])->assertNotFound();
    }

    public function test_unifying_two_fichas_keeps_the_confirmation_on_the_one_that_stays(): void
    {
        foreach ([...MergeLideres::references(), ['favorites', 'user_id'], ['taggables', 'tag_id'], ['lider_municipios_influencia', 'geographic_unit_id']] as [$tabla, $columna]) {
            if (! Schema::hasTable($tabla)) {
                Schema::create($tabla, function (Blueprint $t) {
                    $t->uuid('id')->primary();
                });
            }
            if (! Schema::hasColumn($tabla, $columna)) {
                Schema::table($tabla, fn (Blueprint $t) => $t->string($columna)->nullable());
            }
        }
        if (! Schema::hasTable('merge_history')) {
            Schema::create('merge_history', function (Blueprint $t) {
                $t->uuid('id')->primary();
                foreach (['type', 'kept_id', 'absorbed_id', 'campaign_id', 'user_id'] as $c) {
                    $t->string($c)->nullable();
                }
                $t->text('snapshot')->nullable();
                $t->timestamp('created_at')->nullable();
            });
        }
        $u = $this->manager();
        $a = $this->comuna1Ids[10];
        $b = $this->persona('Persona 11 Duplicada', ['cedula' => null]);
        $otra = $this->campana(['name' => 'Concejo Bga', 'cargo' => 'concejo', 'scope_level' => 'municipality'], [$this->bucaramanga]);
        $this->marcar($u, $b, ['confirmado' => true, 'descripcion' => 'Confirmó por WhatsApp'])->assertOk();
        $this->marcar($u, $a, ['descripcion' => 'Llamar en la tarde'])->assertOk();
        $this->marcar($u, $b, ['confirmado' => true], $otra)->assertOk();

        $this->actingAs($u)->postJson("/mapa-politico/persona/{$a}/unificar-con", ['con' => $b])->assertOk();
        $queda = DB::table('lideres')->whereIn('id', [$a, $b])->value('id');
        $rows = DB::table('electoral_campaign_confirmaciones')->get();

        $this->assertCount(2, $rows, 'One per campaign, none lost');
        $this->assertSame([$queda], $rows->pluck('lider_id')->unique()->values()->all());
        $gob = $rows->firstWhere('electoral_campaign_id', $this->c->id);
        $this->assertTrue((bool) $gob->confirmado);
        $this->assertNotNull($gob->confirmado_at);
        $this->assertEqualsCanonicalizing(['Llamar en la tarde', 'Confirmó por WhatsApp'], explode(' · ', $gob->descripcion));
        $this->assertTrue((bool) $rows->firstWhere('electoral_campaign_id', $otra->id)->confirmado);
    }

    public function test_board_totals_and_exports_have_no_names_and_k_still_hides_1_to_4(): void
    {
        $u = $this->operadora();
        $this->marcar($u, $this->comuna1Ids[0], ['confirmado' => true, 'descripcion' => 'DESCRIPCION PRIVADA'])->assertOk();
        DB::table('lideres')->whereIn('id', array_slice($this->comuna1Ids, 0, 3))->update(['comuna_source' => 'puesto']);
        $manager = $this->manager();

        $json = json_encode($this->actingAs($manager)->getJson("/campanas-electorales/{$this->c->id}/tablero?actualizar=1")->assertOk()->json('data'));
        $c1 = collect(json_decode($json, true)['territorios'])->firstWhere('id', $this->comuna1);
        $this->assertNull($c1['por_origen']['puesto'], '3 by polling station: still «menos de 5»');
        $semanas = json_decode($json, true)['evolucion']['semanas'];
        $this->assertNull(end($semanas)['confirmados'], '1 confirmation this week: «menos de 5»');
        $territorio = $this->actingAs($manager)->getJson("/campanas-electorales/{$this->c->id}/tablero/territorio/{$this->comuna1}")->assertOk()->json('data');
        $this->assertNull(end($territorio['semanas'])['confirmados']);

        $xlsx = $this->actingAs($manager)->get("/campanas-electorales/{$this->c->id}/tablero/exportar.xlsx")->assertOk()->streamedContent();
        $path = tempnam(sys_get_temp_dir(), 'tab').'.xlsx';
        file_put_contents($path, $xlsx);
        $reader = new Reader;
        $reader->open($path);
        $texto = '';
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $texto .= implode('|', array_map(fn ($v) => is_scalar($v) ? (string) $v : '', $row->toArray()))."\n";
            }
        }
        $reader->close();
        @unlink($path);

        $datos = null;
        $this->app['events']->listen('composing: exports.tablero-campana', function ($view) use (&$datos) {
            $datos = $view->getData();
        });
        $this->actingAs($manager)->get("/campanas-electorales/{$this->c->id}/tablero/exportar.pdf")->assertOk();
        $html = view('exports.tablero-campana', $datos)->render();

        foreach (['Persona 01', 'DESCRIPCION PRIVADA', DB::table('lideres')->where('id', $this->comuna1Ids[0])->value('cedula')] as $privado) {
            $this->assertStringNotContainsString($privado, $json);
            $this->assertStringNotContainsString($privado, $texto);
            $this->assertStringNotContainsString($privado, $html);
        }
        $this->assertStringContainsString('Confirmados|1', $texto);
    }
}
