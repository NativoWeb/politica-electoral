<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

// Opt-in: moving a ficha to another municipio from Votantes on the real schema (columns, comunas, alcance político).
// RUN_PGSQL_TESTS=1 DB_CONNECTION=pgsql DB_DATABASE=politica_electoral php artisan test --filter=VotanteCambiarMunicipioPostgresTest
// Everything is rolled back by DatabaseTransactions.
class VotanteCambiarMunicipioPostgresTest extends TestCase
{
    use DatabaseTransactions;

    private string $buc;

    private string $flor;

    private string $pied;

    private string $ficha;

    protected function setUp(): void
    {
        parent::setUp();
        if (! env('RUN_PGSQL_TESTS') || DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Opt-in: set RUN_PGSQL_TESTS=1 and DB_CONNECTION=pgsql against a local database.');
        }
        $this->withoutVite();
        foreach (['buc' => 'Bucaramanga', 'flor' => 'Floridablanca', 'pied' => 'Piedecuesta'] as $campo => $nombre) {
            $this->$campo = DB::table('geographic_units')->where('type', 'municipality')->where('canonical_name', $nombre)->value('id');
            $this->assertNotNull($this->$campo);
        }
        $this->ficha = $this->ficha('Zzxmpg Mover Prueba', $this->buc);
    }

    private function ficha(string $nombre, string $geo, array $extra = []): string
    {
        $id = (string) Str::uuid();
        DB::table('lideres')->insert(array_merge([
            'id' => $id, 'campaign_id' => Campaign::DEFAULT_ID, 'geographic_unit_id' => $geo, 'nombre' => $nombre, 'cargo' => 'Líder',
            'municipio' => DB::table('geographic_units')->where('id', $geo)->value('canonical_name'), 'is_active' => true,
            'cedula' => '88'.random_int(10000000, 99999999), 'created_at' => now(), 'updated_at' => now(),
        ], $extra));

        return $id;
    }

    private function user(string $role, ?array $territory): User
    {
        $user = User::create([
            'name' => 'Mover PG', 'email' => 'mover-pg-'.Str::random(8).'@test.local', 'password' => 'secret123',
            'role_id' => Role::where('code', $role)->value('id'), 'territory_scope' => $territory, 'permissions' => ['view.votantes', 'view.mapa', 'write.data'],
        ]);
        $user->forceFill(['campaign_id' => Campaign::DEFAULT_ID])->save();

        return $user->fresh();
    }

    public function test_the_move_updates_the_real_columns_the_comuna_and_the_alcance(): void
    {
        $comuna = DB::table('geographic_units')->where('parent_id', $this->buc)->whereIn('type', ['comuna', 'corregimiento'])->value('id');
        $this->assertNotNull($comuna, 'Bucaramanga has comunas in the local database');
        DB::table('lideres')->where('id', $this->ficha)->update(['comuna_id' => $comuna, 'comuna_source' => 'manual']);
        foreach ([$this->flor, $this->pied] as $geo) {
            DB::table('lider_municipios_influencia')->insert(['id' => (string) Str::uuid(), 'lider_id' => $this->ficha, 'geographic_unit_id' => $geo,
                'municipio_name' => 'x', 'alcance_politico' => true, 'created_at' => now(), 'updated_at' => now()]);
        }

        $this->actingAs($this->user('R03_ADMIN_DATOS', null))->putJson("/votantes/{$this->ficha}", ['municipio_id' => $this->flor])->assertOk()
            ->assertJsonPath('movido', true)->assertJsonPath('ubicacion.municipio', 'Floridablanca');

        $f = DB::table('lideres')->where('id', $this->ficha)->first();
        $this->assertSame($this->flor, $f->geographic_unit_id);
        $this->assertSame('Floridablanca', $f->municipio);
        $this->assertNotSame($comuna, $f->comuna_id, 'the comuna of Bucaramanga does not stay');
        $this->assertSame([$this->pied], DB::table('lider_municipios_influencia')->where('lider_id', $this->ficha)->where('alcance_politico', true)->pluck('geographic_unit_id')->all());
        $log = DB::table('audit_logs')->where('entity_id', $this->ficha)->latest('created_at')->first();
        $this->assertSame($this->buc, json_decode($log->before_state, true)['municipio_id']);
        $this->assertSame($this->flor, json_decode($log->after_state, true)['municipio_id']);
    }

    public function test_the_territory_of_who_moves_is_respected_on_postgresql(): void
    {
        $limitado = $this->user('R09_CAMPO', [$this->buc, $this->flor]);

        $this->actingAs($limitado)->putJson("/votantes/{$this->ficha}", ['municipio_id' => $this->pied])->assertForbidden();
        $this->actingAs($limitado)->putJson("/votantes/{$this->ficha}", ['municipio_id' => $this->flor])->assertOk()->assertJsonPath('movido', true);
        $ajena = $this->ficha('Zzxmpg Ajena', $this->pied);
        $this->actingAs($limitado)->putJson("/votantes/{$ajena}", ['municipio_id' => $this->flor])->assertForbidden();
        $this->actingAs($limitado)->putJson("/votantes/{$this->ficha}", ['municipio_id' => (string) Str::uuid()])->assertUnprocessable();
        $this->assertSame($this->pied, DB::table('lideres')->where('id', $ajena)->value('geographic_unit_id'));
    }
}
