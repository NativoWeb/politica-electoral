<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignEvent;
use App\Models\ElectoralCampaign;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

// Opt-in checks of fase D on a LOCAL PostgreSQL with the real territory (comunas of Bucaramanga):
// RUN_PGSQL_TESTS=1 DB_CONNECTION=pgsql DB_DATABASE=politica_electoral php artisan test --filter=CampanasEventosPostgresTest
// The pivot's keys and foreign keys, the uuid casts of «personas distintas», k by comuna, territory, 403 and 404.
// Everything is rolled back.
class CampanasEventosPostgresTest extends TestCase
{
    use DatabaseTransactions;

    private string $bucaramanga;

    private string $giron;

    private array $comunas;

    protected function setUp(): void
    {
        parent::setUp();

        if (! env('RUN_PGSQL_TESTS') || DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Opt-in: set RUN_PGSQL_TESTS=1 and DB_CONNECTION=pgsql against a local database.');
        }
        $this->bucaramanga = (string) DB::table('geographic_units')->where('type', 'municipality')->where('official_code', '68001')->value('id');
        $this->giron = (string) DB::table('geographic_units')->where('type', 'municipality')->where('official_code', '68307')->value('id');
        $this->comunas = DB::table('geographic_units')->where('type', 'comuna')->where('parent_id', $this->bucaramanga)->orderBy('official_code')->limit(2)->pluck('id')->all();
        if (! $this->bucaramanga || ! $this->giron || count($this->comunas) < 2 || ! DB::table('event_types')->exists()) {
            $this->markTestSkipped('The local database has no Santander territory with the comunas of Bucaramanga and event types.');
        }
        config(['features.campanas_electorales' => ['enabled' => true, 'beta_users' => []]]);
    }

    private function usuario(array $permissions, ?array $territory = null, string $grupo = Campaign::DEFAULT_ID): User
    {
        $user = User::create([
            'name' => 'Eventos PG', 'email' => 'eventos-pg-'.Str::random(8).'@test.local', 'password' => 'secret123',
            'role_id' => Role::where('code', 'R02_ADMIN_FUNCIONAL')->value('id'), 'permissions' => $permissions, 'territory_scope' => $territory,
        ]);
        $user->forceFill(['campaign_id' => $grupo])->save();

        return $user;
    }

    private function campana(User $manager, string $name, string $municipio): ElectoralCampaign
    {
        $id = $this->actingAs($manager)->postJson('/campanas-electorales', [
            'name' => $name, 'cargo' => 'alcaldia', 'scope_level' => 'municipality', 'territorio_ids' => [$municipio], 'election_year' => 2027,
        ])->assertCreated()->json('data.campana.id');

        return ElectoralCampaign::findOrFail($id);
    }

    private function evento(string $municipio, string $grupo = Campaign::DEFAULT_ID, array $extra = []): CampaignEvent
    {
        $e = new CampaignEvent([
            'event_type_id' => DB::table('event_types')->value('id'), 'nombre' => 'PG evento '.Str::random(4), 'starts_at' => now()->subDay(),
            'sitio_encuentro' => 'Parque', 'municipio_id' => $municipio,
            'provincia_id' => DB::table('geographic_units')->where('id', $municipio)->value('parent_id'),
        ]);
        $e->forceFill(['campaign_id' => $grupo, 'status' => 'abierto', 'public_token' => Str::random(43)] + $extra)->save();

        return $e;
    }

    private function asistentes(CampaignEvent $e, string $status, int $n, ?string $comuna = null, ?string $lider = null): void
    {
        DB::statement("INSERT INTO event_attendees (id, event_id, campaign_id, lider_id, nombres, apellidos, cedula, source, link_status, client_uuid, comuna_id, created_at, updated_at)
            SELECT uuid_generate_v4(), ?::uuid, ?::uuid, ?::uuid, 'PG', 'ASISTENTE', CASE WHEN ?::uuid IS NULL THEN (?::bigint + g)::text ELSE NULL END, 'operador', ?, uuid_generate_v4(), ?::uuid, now(), now()
            FROM generate_series(1, ?) AS g", [$e->id, $e->campaign_id, $lider, $lider, random_int(1, 9000) * 100000 + 9000000000, $status, $comuna, $n]);
    }

    public function test_association_and_figures_on_postgres(): void
    {
        $manager = $this->usuario(['view.campanas', 'manage.campanas', 'manage.eventos', 'view.eventos']);
        $c = $this->campana($manager, 'PG Alcaldía Bucaramanga eventos', $this->bucaramanga);
        $evento = $this->evento($this->bucaramanga);
        $giron = $this->evento($this->giron);

        $this->actingAs($manager)->putJson("/eventos/{$evento->id}", ['electoral_campaign_ids' => [$c->id]])->assertOk();
        $this->actingAs($manager)->putJson("/eventos/{$evento->id}", ['electoral_campaign_ids' => [$c->id]])->assertOk();
        $this->actingAs($manager)->putJson("/eventos/{$giron->id}", ['electoral_campaign_ids' => [$c->id]])->assertOk();
        $this->assertSame(1, DB::table('electoral_campaign_events')->where('event_id', $evento->id)->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'event.electoral_campaigns.updated')->where('entity_id', $evento->id)->count());

        $lider = (string) Str::uuid();
        DB::table('lideres')->insert(['id' => $lider, 'campaign_id' => Campaign::DEFAULT_ID, 'nombre' => 'PG LIDER', 'municipio' => '', 'tipo' => 'votante',
            'geographic_unit_id' => $this->bucaramanga, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->asistentes($evento, 'vinculado', 3, $this->comunas[0]);
        $this->asistentes($evento, 'aprobado', 6, $this->comunas[1]);
        $this->asistentes($evento, 'pendiente', 3);
        $this->asistentes($evento, 'descartado', 2);
        $this->asistentes($evento, 'vinculado', 1, null, $lider);
        $this->asistentes($giron, 'vinculado', 1, null, $lider);
        $this->asistentes($giron, 'aprobado', 2);

        $d = $this->actingAs($manager)->getJson("/campanas-electorales/{$c->id}/tablero/eventos")->assertOk()->json('data');
        $this->assertSame(2, $d['realizados']);
        $this->assertSame(16, $d['asistentes']);
        $this->assertSame(15, $d['personas'], 'The ficha in both events is one person (uuid cast to text).');
        $this->assertSame(8, $d['nuevos']);
        $this->assertNull($d['por_aprobar'], '3: less than 5.');
        // Girón (3) hidden, so Bucaramanga (13) too; Comuna A (3) hidden, so Comuna B (6) too.
        $this->assertNull($d['por_territorio'][$this->bucaramanga]['asistentes']);
        $this->assertTrue($d['por_territorio'][$this->bucaramanga]['asistentes_reservado'], '13 is reserved, not «menos de 5».');
        $this->assertFalse($d['por_territorio'][$this->giron]['asistentes_reservado']);
        $this->assertNull($d['por_territorio'][$this->comunas[0]]['asistentes']);
        $this->assertNull($d['por_territorio'][$this->comunas[1]]['asistentes']);
        $this->assertNull($d['por_territorio'][$this->giron]['asistentes']);

        $bgaSolo = $this->actingAs($this->usuario(['view.campanas'], [$this->bucaramanga]))->getJson("/campanas-electorales/{$c->id}/tablero/eventos")->assertOk()->json('data');
        $this->assertSame(13, $bgaSolo['asistentes']);
        $this->assertSame(13, $bgaSolo['por_territorio'][$this->bucaramanga]['asistentes']);
        $this->assertNull($bgaSolo['por_territorio'][$this->comunas[1]]['asistentes'], 'Its comunas stay hidden: 13 - 6 would not reveal Comuna A.');
        // The Girón event counts for a Bucaramanga campaign (regional events are allowed), but a Girón-only user does
        // not see that campaign at all.
        $this->actingAs($this->usuario(['view.campanas'], [$this->giron]))->getJson("/campanas-electorales/{$c->id}/tablero/eventos")->assertNotFound();
        $this->assertCount(2, $d['lista']);

        $bga = $this->usuario(['view.campanas'], [$this->bucaramanga]);
        $t = $this->actingAs($bga)->getJson("/campanas-electorales/{$c->id}/tablero/eventos")->assertOk()->json('data');
        $this->assertSame(1, $t['realizados']);
        $this->assertArrayNotHasKey($this->giron, $t['por_territorio']);
        $this->assertNull($t['lista']);

        $otro = (string) Str::uuid();
        DB::table('campaigns')->insert(['id' => $otro, 'name' => 'PG otro grupo', 'slug' => 'pg-otro-'.Str::random(6), 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->usuario(['view.campanas'], null, $otro))->getJson("/campanas-electorales/{$c->id}/tablero/eventos")->assertNotFound();
        $this->actingAs($this->usuario(['view.eventos']))->getJson("/campanas-electorales/{$c->id}/tablero/eventos")->assertForbidden();

        $ajena = $this->campana($this->usuario(['view.campanas', 'manage.campanas'], null, $otro), 'PG campaña ajena', $this->bucaramanga);
        $this->actingAs($manager)->putJson("/eventos/{$evento->id}", ['electoral_campaign_ids' => [$ajena->id]])->assertUnprocessable()
            ->assertJsonValidationErrors(['electoral_campaign_ids']);
        $this->assertSame([$c->id], DB::table('electoral_campaign_events')->where('event_id', $evento->id)->pluck('electoral_campaign_id')->all());
    }

    public function test_the_pivot_keys_reject_a_duplicate_and_cascade_with_the_campaign(): void
    {
        $manager = $this->usuario(['view.campanas', 'manage.campanas', 'manage.eventos']);
        $c = $this->campana($manager, 'PG Alcaldía cascada', $this->giron);
        $evento = $this->evento($this->giron);
        $fila = ['electoral_campaign_id' => $c->id, 'event_id' => $evento->id, 'created_at' => now()];
        DB::table('electoral_campaign_events')->insert($fila);

        $this->assertSame(0, DB::table('electoral_campaign_events')->insertOrIgnore($fila));
        DB::table('electoral_campaign_territories')->where('electoral_campaign_id', $c->id)->delete();
        DB::table('electoral_campaign_organizations')->where('electoral_campaign_id', $c->id)->delete();
        DB::table('electoral_campaigns')->where('id', $c->id)->delete();
        $this->assertSame(0, DB::table('electoral_campaign_events')->where('event_id', $evento->id)->count());
    }
}
