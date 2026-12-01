<?php

namespace Tests\Feature;

use App\Models\ElectoralCampaign;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Concerns\BuildsCampanasScenario;
use Tests\TestCase;

// Several parties per campaign (coalitions): electoral_campaign_organizations, the principal one in
// electoral_campaigns.political_organization_id, and the form without the suggestion factors.
class CampanasPartidosTest extends TestCase
{
    use BuildsCampanasScenario;

    private string $cdParty;

    private string $verde;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCampanas();
        $this->flag(true);
        $this->cdParty = $this->partido('Centro Democrático');
        $this->verde = $this->partido('Alianza Verde');
    }

    private function payload(array $over = []): array
    {
        return array_merge([
            'name' => 'Gobernación 2027', 'cargo' => 'gobernacion', 'election_year' => 2027,
            'scope_level' => 'department', 'territorio_ids' => [],
        ], $over);
    }

    private function pivote(string $campanaId): array
    {
        return DB::table('electoral_campaign_organizations')->where('electoral_campaign_id', $campanaId)
            ->orderBy('orden')->pluck('political_organization_id')->all();
    }

    public function test_two_parties_are_saved_in_order_and_shown_in_list_detail_and_tablero(): void
    {
        $user = $this->manager();
        $id = $this->actingAs($user)->postJson('/campanas-electorales', $this->payload([
            'political_organization_ids' => [$this->verde, $this->cdParty],
        ]))->assertCreated()
            ->assertJsonPath('data.campana.partidos', [['id' => $this->verde, 'nombre' => 'Alianza Verde'], ['id' => $this->cdParty, 'nombre' => 'Centro Democrático']])
            ->assertJsonPath('data.campana.partido.id', $this->verde)
            ->json('data.campana.id');

        $c = ElectoralCampaign::findOrFail($id);
        $this->assertSame($this->verde, $c->political_organization_id, 'the principal party is the first one marked');
        $this->assertSame([$this->verde, $this->cdParty], $this->pivote($id));
        $created = json_decode(DB::table('audit_logs')->where('action', 'electoral_campaign.created')->value('metadata'), true);
        $this->assertSame([$this->verde, $this->cdParty], $created['partidos']);

        $lista = $this->actingAs($user)->getJson('/campanas-electorales')->assertOk()->json('data.campanas');
        $this->assertSame(['Alianza Verde', 'Centro Democrático'], array_column($lista[0]['partidos'], 'nombre'));
        $this->actingAs($user)->getJson("/campanas-electorales/{$id}")->assertOk()
            ->assertJsonPath('data.campana.partidos.1.nombre', 'Centro Democrático');
        $this->actingAs($user)->getJson("/campanas-electorales/{$id}/tablero")->assertOk()
            ->assertJsonPath('data.campana.partidos.0.nombre', 'Alianza Verde');
        $this->actingAs($user)->get("/campanas-electorales/{$id}/editar")->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->where('campana.political_organization_ids', [$this->verde, $this->cdParty]));
    }

    public function test_deleting_the_main_party_makes_the_next_one_main(): void
    {
        $id = $this->actingAs($this->manager())->postJson('/campanas-electorales', $this->payload([
            'political_organization_ids' => [$this->verde, $this->cdParty],
        ]))->assertCreated()->json('data.campana.id');

        // The platform admin deletes a party for good (Admin -> Partidos).
        $this->actingAs($this->superadmin())->delete("/admin/partidos/{$this->verde}/force")->assertRedirect();

        $this->assertNull(DB::table('political_organizations')->where('id', $this->verde)->first());
        $this->assertSame([$this->cdParty], $this->pivote($id));
        $this->assertSame($this->cdParty, ElectoralCampaign::findOrFail($id)->political_organization_id, 'the main column follows the list');
    }

    public function test_unchecking_every_party_leaves_the_campaign_without_party_and_the_history_says_it(): void
    {
        $user = $this->manager();
        $id = $this->actingAs($user)->postJson('/campanas-electorales', $this->payload(['political_organization_ids' => [$this->cdParty, $this->verde]]))
            ->assertCreated()->json('data.campana.id');

        $this->actingAs($user)->putJson("/campanas-electorales/{$id}", $this->payload(['political_organization_ids' => []]))
            ->assertOk()->assertJsonPath('data.campana.partidos', [])->assertJsonPath('data.campana.partido', null);

        $this->assertNull(ElectoralCampaign::findOrFail($id)->political_organization_id);
        $this->assertSame([], $this->pivote($id));
        $cambios = json_decode(DB::table('audit_logs')->where('action', 'electoral_campaign.updated')->sole()->metadata, true)['cambios'];
        $this->assertSame([['campo' => 'partidos', 'antes' => 'Centro Democrático · Alianza Verde', 'despues' => null]], $cambios,
            'one readable change, not the principal id apart');
        $hist = $this->actingAs($user)->getJson("/campanas-electorales/{$id}/historial")->assertOk()->json('data.0.cambios.0');
        $this->assertSame(['Partidos', 'Centro Democrático · Alianza Verde', null], [$hist['campo_label'], $hist['antes'], $hist['despues']]);

        // Saving the same parties again records nothing new.
        $this->actingAs($user)->putJson("/campanas-electorales/{$id}", $this->payload(['political_organization_ids' => []]))->assertOk();
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'electoral_campaign.updated')->count());
    }

    public function test_the_party_list_is_validated(): void
    {
        $user = $this->manager();
        $post = fn (array $ids) => $this->actingAs($user)->postJson('/campanas-electorales', $this->payload(['name' => 'V '.Str::random(6), 'political_organization_ids' => $ids]));

        $post([$this->cdParty, $this->cdParty])->assertStatus(422)->assertJsonValidationErrors('political_organization_ids.1');
        $post([$this->cdParty, strtoupper($this->cdParty)])->assertStatus(422)->assertJsonValidationErrors('political_organization_ids.1');
        $post(['no-es-uuid'])->assertStatus(422)->assertJsonValidationErrors('political_organization_ids.0');
        $post([$this->cdParty, '00000000-0000-4000-8000-000000000999'])->assertStatus(422)
            ->assertJsonPath('errors.political_organization_ids.0', 'Elige los partidos de la lista.');
        $fusionado = $this->partido('Fusionado');
        DB::table('political_organizations')->where('id', $fusionado)->update(['merged_into_id' => $this->cdParty]);
        $post([$fusionado])->assertStatus(422)->assertJsonValidationErrors('political_organization_ids');
        $muchos = array_map(fn ($i) => $this->partido("Partido {$i}"), range(1, 21));
        $post($muchos)->assertStatus(422)->assertJsonPath('errors.political_organization_ids.0', 'Puedes marcar hasta 20 partidos.');
        $this->assertSame(0, ElectoralCampaign::count());

        $post(array_slice($muchos, 0, 20))->assertCreated();
        $this->assertCount(20, $this->pivote(ElectoralCampaign::sole()->id));
    }

    public function test_the_old_single_party_body_still_works(): void
    {
        $user = $this->manager();
        $id = $this->actingAs($user)->postJson('/campanas-electorales', $this->payload(['political_organization_id' => $this->cdParty]))
            ->assertCreated()->json('data.campana.id');

        $this->assertSame([$this->cdParty], $this->pivote($id));
        $this->assertSame($this->cdParty, ElectoralCampaign::findOrFail($id)->political_organization_id);
    }

    public function test_without_factors_in_the_body_the_defaults_or_the_saved_ones_stay(): void
    {
        $user = $this->manager();
        $id = $this->actingAs($user)->postJson('/campanas-electorales', $this->payload())->assertCreated()->json('data.campana.id');
        $c = ElectoralCampaign::findOrFail($id);
        $this->assertSame([1.1, 1.0, 50], [$c->factor_votos, $c->factor_registro, $c->votos_por_lider]);

        $guardada = $this->campana(['name' => 'Con factores', 'factor_votos' => 1.5, 'factor_registro' => 0.5, 'votos_por_lider' => 100]);
        $this->actingAs($user)->putJson("/campanas-electorales/{$guardada->id}", $this->payload(['name' => 'Con factores 2']))->assertOk();
        $guardada->refresh();
        $this->assertSame([1.5, 0.5, 100], [$guardada->factor_votos, $guardada->factor_registro, $guardada->votos_por_lider]);
    }

    public function test_a_campaign_without_rows_in_the_pivot_still_shows_its_party_and_the_migration_copies_it(): void
    {
        $user = $this->manager();
        $c = $this->campana(['name' => 'Antigua', 'political_organization_id' => $this->cdParty]);
        $sin = $this->campana(['name' => 'Sin partido']);
        DB::table('electoral_campaign_organizations')->delete();

        $this->actingAs($user)->getJson("/campanas-electorales/{$c->id}")->assertOk()
            ->assertJsonPath('data.campana.partidos', [['id' => $this->cdParty, 'nombre' => 'Centro Democrático']]);

        $migracion = require database_path('migrations/2026_12_01_000001_create_electoral_campaign_organizations_table.php');
        $migracion->down();
        $migracion->up();
        $this->assertSame([$this->cdParty], $this->pivote($c->id));
        $this->assertSame([], $this->pivote($sin->id));
        $this->assertSame(0, (int) DB::table('electoral_campaign_organizations')->where('electoral_campaign_id', $c->id)->value('orden'));
    }

    public function test_another_group_does_not_see_the_campaign_nor_its_parties(): void
    {
        $id = $this->actingAs($this->manager())->postJson('/campanas-electorales', $this->payload(['political_organization_ids' => [$this->cdParty]]))
            ->assertCreated()->json('data.campana.id');
        $otro = $this->manager($this->campY);

        $this->actingAs($otro)->getJson("/campanas-electorales/{$id}")->assertNotFound();
        $this->actingAs($otro)->getJson("/campanas-electorales/{$id}/tablero")->assertNotFound();
        $this->actingAs($otro)->putJson("/campanas-electorales/{$id}", $this->payload(['political_organization_ids' => [$this->verde]]))->assertNotFound();
        $this->assertSame([], $this->actingAs($otro)->getJson('/campanas-electorales')->assertOk()->json('data.campanas'));
        $this->assertSame([$this->cdParty], $this->pivote($id));
    }

    public function test_the_tablero_excel_and_pdf_carry_the_parties(): void
    {
        $user = $this->manager();
        $id = $this->actingAs($user)->postJson('/campanas-electorales', $this->payload(['political_organization_ids' => [$this->cdParty, $this->verde]]))
            ->assertCreated()->json('data.campana.id');

        $path = tempnam(sys_get_temp_dir(), 'tab').'.xlsx';
        file_put_contents($path, $this->actingAs($user)->get("/campanas-electorales/{$id}/tablero/exportar.xlsx")->assertOk()->streamedContent());
        $reader = new Reader;
        $reader->open($path);
        $resumen = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $resumen[] = $row->toArray();
            }
            break;
        }
        $reader->close();
        @unlink($path);
        $this->assertContains(['Partidos', 'Centro Democrático · Alianza Verde'], $resumen);

        $this->actingAs($user)->get("/campanas-electorales/{$id}/tablero/exportar.pdf")->assertOk();
        $html = view('exports.tablero-campana', [
            'data' => $this->actingAs($user)->getJson("/campanas-electorales/{$id}/tablero")->json('data'),
            'c' => ElectoralCampaign::findOrFail($id), 'fecha' => 'hoy', 'mejores' => [], 'porApoyar' => [], 'nombres' => [], 'estados' => [], 'fuente' => '',
        ])->render();
        $this->assertStringContainsString('Centro Democrático · Alianza Verde', $html);
    }
}
