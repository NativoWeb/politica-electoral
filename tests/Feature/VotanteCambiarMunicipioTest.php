<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Support\AlcancePolitico;
use App\Support\MigracionFlags;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\WithCampaignColumns;
use Tests\TestCase;

// «Ubicación» of Votantes: PUT /votantes/{id} with municipio_id moves the ficha to another municipio
// (docs/alcance-politico.md, «Cambiar el municipio de una ficha»). SQLite; the real schema is in VotanteCambiarMunicipioPostgresTest.
class VotanteCambiarMunicipioTest extends TestCase
{
    use WithCampaignColumns;

    private const CAMPANA_Y = '9d111111-1111-4111-8111-111111111111';

    private string $prov;

    private string $flor;

    private string $pied;

    private string $barr;

    private string $buc;

    private string $comunaPied;

    private string $M;

    private User $admin;

    private User $multi;

    private User $soloFlor;

    private User $lector;

    private User $sinEscritura;

    private User $otroGrupo;

    protected function setUp(): void
    {
        parent::setUp();
        AlcancePolitico::olvidar();
        $this->withoutVite();
        $this->createSchema();
        Schema::table('lideres', function (Blueprint $t) {
            $t->uuid('comuna_id')->nullable();
            $t->string('comuna_source', 20)->nullable();
            $t->string('origen', 20)->nullable();
            $t->json('origen_meta')->nullable();
            $t->json('migracion_flags')->nullable();
        });
        Schema::table('geographic_units', fn (Blueprint $t) => $t->string('official_code')->nullable());
        $this->addCampaignColumns();
        DB::table('campaigns')->insert(['id' => self::CAMPANA_Y, 'name' => 'Independiente', 'slug' => 'independiente', 'parent_id' => null, 've_resultados_electorales' => false, 'whatsapp_enabled' => false]);

        $this->prov = $this->geo('province', 'Soto');
        $this->flor = $this->geo('municipality', 'Floridablanca', $this->prov);
        $this->pied = $this->geo('municipality', 'Piedecuesta', $this->prov);
        $this->barr = $this->geo('municipality', 'Barrancabermeja', $this->prov);
        $this->buc = $this->geo('municipality', 'Bucaramanga', $this->prov);
        $this->comunaPied = $this->geo('comuna', 'Comuna 1 Piedecuesta', $this->pied);

        $campo = Role::create(['code' => 'R09_CAMPO', 'name' => 'Operador', 'level' => 1]);
        $consulta = Role::create(['code' => 'R10_CONSULTA_EJECUTIVA', 'name' => 'Consulta', 'level' => 1]);
        $adminRole = Role::create(['code' => 'R03_ADMIN_DATOS', 'name' => 'Admin datos', 'level' => 5]);
        $this->admin = $this->user('admin', $adminRole, null);
        $this->multi = $this->user('multi', $campo, [$this->pied, $this->flor]);
        $this->soloFlor = $this->user('solo', $campo, [$this->flor]);
        $this->lector = $this->user('lector', $consulta, [$this->pied, $this->flor]);
        $this->sinEscritura = $this->user('sinescritura', $campo, [$this->pied, $this->flor], ['view.votantes']);
        $this->otroGrupo = $this->user('otro', $campo, [$this->pied, $this->flor], null, self::CAMPANA_Y);

        $this->M = $this->ficha('Zzxm Mover Prueba', $this->pied, ['barrio' => 'Centro', 'comuna_id' => $this->comunaPied, 'comuna_source' => 'manual', 'provincia' => 'Soto']);
    }

    private function createSchema(): void
    {
        Schema::create('roles', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('code');
            $t->string('name');
            $t->string('description')->nullable();
            $t->integer('level')->default(1);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('users', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('email');
            $t->string('password');
            $t->uuid('role_id')->nullable();
            $t->boolean('is_active')->default(true);
            $t->boolean('must_change_password')->default(false);
            $t->json('permissions')->nullable();
            $t->json('territory_scope')->nullable();
            $t->string('preferred_density')->nullable();
            $t->boolean('executive_mode')->default(false);
            $t->rememberToken();
            $t->timestamps();
        });

        Schema::create('geographic_units', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('type');
            $t->string('canonical_name');
            $t->uuid('parent_id')->nullable();
            $t->timestamps();
        });

        $booleans = ['is_active', 'destacado', 'militante', 'autoriza_datos', 'verificado', 'fallecido',
            'empresario', 'reservista', 'funcionario', 'exfuncionario', 'gran_elector'];
        Schema::create('lideres', function (Blueprint $t) use ($booleans) {
            $t->uuid('id')->primary();
            $t->uuid('geographic_unit_id')->nullable();
            $t->integer('votos')->default(0);
            foreach ($booleans as $col) {
                $t->boolean($col)->default($col === 'is_active');
            }
            foreach (['nombre', 'provincia', 'municipio', 'cargo', 'tipo', 'telefono', 'cedula', 'email',
                'observacion', 'partido', 'direccion', 'barrio', 'zona', 'profesion', 'tipo_documento',
                'fecha_expedicion_doc', 'genero', 'fecha_nacimiento', 'foto', 'estado_civil',
                'referente_documento', 'referente_nombre', 'referente_apellido', 'departamento_votacion',
                'municipio_votacion', 'puesto_votacion', 'direccion_puesto', 'mesa_votacion',
                'nivel_confianza', 'convenio', 'escolaridad', 'tipo_hoja_vida', 'fecha_registro_hv',
                'facebook', 'twitter', 'instagram'] as $col) {
                $t->string($col)->nullable();
            }
            $t->timestamps();
        });

        Schema::create('lider_contactos', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('lider_id');
            $t->string('tipo')->nullable();
            $t->string('valor')->nullable();
            $t->boolean('principal')->default(false);
            $t->string('estado')->nullable();
            $t->timestamps();
        });

        Schema::create('lider_info_politica', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('lider_id');
            foreach (['cargo_politico', 'departamento', 'municipio', 'partido', 'aliado', 'observacion', 'estado'] as $col) {
                $t->string($col)->nullable();
            }
            $t->integer('votos')->nullable();
            $t->timestamps();
        });

        Schema::create('nexos_familiares', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('person_id');
            foreach (['nombre', 'parentesco', 'cargo', 'gustos', 'observaciones', 'cedula', 'telefono'] as $col) {
                $t->string($col)->nullable();
            }
            $t->integer('edad')->nullable();
            $t->timestamps();
        });

        Schema::create('lider_municipios_influencia', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('lider_id');
            $t->uuid('geographic_unit_id');
            $t->boolean('alcance_politico')->default(false);
            $t->uuid('created_by')->nullable();
            $t->string('origen', 20)->nullable();
            $t->string('municipio_name')->nullable();
            $t->string('provincia_name')->nullable();
            $t->string('nota')->nullable();
            $t->timestamps();
        });

        Schema::create('political_organizations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('canonical_name');
        });

        Schema::create('persons', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('full_name');
            $t->string('cedula')->nullable();
            $t->uuid('merged_into_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('contests', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('geographic_unit_id')->nullable();
            $t->uuid('office_id')->nullable();
            $t->uuid('corporation_id')->nullable();
        });

        Schema::create('candidacies', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('person_id');
            $t->uuid('contest_id');
            $t->string('outcome')->nullable();
        });

        Schema::create('electoral_results', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('candidacy_id')->nullable();
            $t->uuid('geographic_unit_id')->nullable();
            $t->string('metric_type');
            $t->integer('value')->nullable();
        });
        // Every download writes its audit row (DescargaGuard).
        Schema::create('audit_logs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id')->nullable();
            $t->string('action', 80);
            $t->string('entity_type', 80)->nullable();
            $t->uuid('entity_id')->nullable();
            $t->json('metadata')->nullable();
            $t->json('before_state')->nullable();
            $t->json('after_state')->nullable();
            $t->string('ip_address', 45)->nullable();
            $t->text('user_agent')->nullable();
            $t->string('correlation_id', 50)->nullable();
            $t->timestamp('created_at')->useCurrent();
        });
    }

    private function geo(string $type, string $name, ?string $parent = null): string
    {
        $id = (string) Str::uuid();
        DB::table('geographic_units')->insert(['id' => $id, 'type' => $type, 'canonical_name' => $name, 'parent_id' => $parent]);

        return $id;
    }

    private function user(string $name, Role $role, ?array $territory, ?array $permissions = null, ?string $campaign = null): User
    {
        $user = User::create([
            'name' => $name, 'email' => "{$name}@test.local", 'password' => 'secret123', 'role_id' => $role->id,
            'territory_scope' => $territory, 'permissions' => $permissions ?? ['view.mapa', 'view.votantes', 'write.data'],
        ]);
        if ($campaign) {
            DB::table('users')->where('id', $user->id)->update(['campaign_id' => $campaign]);
        }

        return $user->fresh();
    }

    private function ficha(string $nombre, ?string $geo, array $extra = [], ?string $campaign = null): string
    {
        $id = (string) Str::uuid();
        DB::table('lideres')->insert(array_merge([
            'id' => $id, 'nombre' => $nombre, 'geographic_unit_id' => $geo, 'cedula' => (string) random_int(10000000, 99999999),
            'municipio' => $geo ? DB::table('geographic_units')->where('id', $geo)->value('canonical_name') : '',
            'is_active' => true, 'nivel_confianza' => 'sin_llamar', 'created_at' => now(), 'updated_at' => now(),
        ], $campaign ? ['campaign_id' => $campaign] : [], $extra));

        return $id;
    }

    private function mover(User $user, string $liderId, ?string $municipioId, array $extra = [])
    {
        return $this->actingAs($user)->putJson("/votantes/{$liderId}", ['municipio_id' => $municipioId] + $extra);
    }

    private function fila(string $id): object
    {
        return DB::table('lideres')->where('id', $id)->first();
    }

    public function test_moving_a_ficha_updates_its_location_fields_and_answers_what_the_screen_needs(): void
    {
        $this->mover($this->admin, $this->M, $this->flor)->assertOk()
            ->assertJsonPath('success', true)->assertJsonPath('movido', true)
            ->assertJsonPath('ubicacion.municipio_id', $this->flor)->assertJsonPath('ubicacion.municipio', 'Floridablanca')
            ->assertJsonPath('ubicacion.provincia', 'Soto')->assertJsonPath('ubicacion.comuna_id', null)->assertJsonPath('ubicacion.comunas', []);

        $f = $this->fila($this->M);
        $this->assertSame($this->flor, $f->geographic_unit_id);
        $this->assertSame('Floridablanca', $f->municipio);
        $this->assertSame('Soto', $f->provincia);
        $this->assertSame('Zzxm Mover Prueba', $f->nombre, 'nothing else changes');

        // It is where the Votantes list of the new municipio looks for it.
        $this->assertContains($this->M, collect($this->actingAs($this->admin)->get('/votantes?municipio=Floridablanca&alcance=origen')->viewData('page')['props']['votantes']['data'])->pluck('id')->all());
    }

    public function test_the_comuna_of_the_old_municipio_is_cleared(): void
    {
        $this->assertSame($this->comunaPied, $this->fila($this->M)->comuna_id);

        $this->mover($this->admin, $this->M, $this->flor)->assertOk();

        $f = $this->fila($this->M);
        $this->assertNull($f->comuna_id);
        $this->assertNull($f->comuna_source);
    }

    public function test_the_alcance_politico_equal_to_the_new_origin_is_dropped_and_the_rest_stays(): void
    {
        $fila = fn (string $geo, bool $alcance, ?string $origen = null) => DB::table('lider_municipios_influencia')->insert([
            'id' => (string) Str::uuid(), 'lider_id' => $this->M, 'geographic_unit_id' => $geo, 'municipio_name' => 'x',
            'alcance_politico' => $alcance, 'origen' => $origen, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $fila($this->flor, true);
        $fila($this->barr, true);
        $fila($this->buc, false, 'electo');

        $this->mover($this->admin, $this->M, $this->flor)->assertOk();

        $this->assertSame([$this->barr], DB::table('lider_municipios_influencia')->where('lider_id', $this->M)->where('alcance_politico', true)->pluck('geographic_unit_id')->all());
        $this->assertSame(1, DB::table('lider_municipios_influencia')->where('lider_id', $this->M)->where('origen', 'electo')->count(), 'the informative Electo rows stay');
    }

    public function test_a_territory_user_needs_the_ficha_and_the_destination_inside_the_territory(): void
    {
        // Inside both: fine.
        $this->mover($this->multi, $this->M, $this->flor)->assertOk()->assertJsonPath('movido', true);
        $this->assertSame($this->flor, $this->fila($this->M)->geographic_unit_id);

        // Destination outside the territory: 403 and nothing moves.
        $this->mover($this->multi, $this->M, $this->buc)->assertForbidden();
        $this->assertSame($this->flor, $this->fila($this->M)->geographic_unit_id);

        // A ficha of another territory is never moved, nor brought in.
        $ajena = $this->ficha('Zzxm Ajena', $this->barr);
        $this->mover($this->multi, $ajena, $this->flor)->assertForbidden();
        $this->mover($this->soloFlor, $this->M, $this->pied)->assertForbidden();
        $this->assertSame($this->barr, $this->fila($ajena)->geographic_unit_id);
    }

    public function test_a_ficha_seen_only_by_alcance_politico_cannot_be_moved(): void
    {
        $visita = $this->ficha('Zzxm Visita', $this->pied);
        DB::table('lider_municipios_influencia')->insert(['id' => (string) Str::uuid(), 'lider_id' => $visita, 'geographic_unit_id' => $this->flor,
            'municipio_name' => 'Floridablanca', 'alcance_politico' => true, 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($this->soloFlor)->getJson("/votantes/{$visita}")->assertOk()->assertJsonPath('data.via_alcance', true);
        $this->mover($this->soloFlor, $visita, $this->flor)->assertForbidden();
        $this->mover($this->soloFlor, $visita, null, ['telefono' => '3001112233'])->assertForbidden();
        $this->assertSame($this->pied, $this->fila($visita)->geographic_unit_id);
    }

    public function test_other_grupo_read_only_roles_and_missing_permission_are_refused(): void
    {
        $this->mover($this->otroGrupo, $this->M, $this->flor)->assertNotFound();
        $this->mover($this->lector, $this->M, $this->flor)->assertForbidden();
        $this->mover($this->sinEscritura, $this->M, $this->flor)->assertForbidden();
        $this->assertSame($this->pied, $this->fila($this->M)->geographic_unit_id);

        // A subgrupo's ficha is read-only for its parent.
        $x = $this->ficha('Zzxm Subgrupo', $this->pied, [], self::CAMPANA_Y);
        $this->mover($this->admin, $x, $this->flor)->assertStatus(404);
    }

    public function test_an_invalid_destination_is_a_422_and_nothing_changes(): void
    {
        $antes = $this->fila($this->M);
        $this->mover($this->admin, $this->M, $this->prov)->assertUnprocessable()->assertJsonValidationErrors('municipio_id');
        $this->mover($this->admin, $this->M, $this->comunaPied)->assertUnprocessable()->assertJsonValidationErrors('municipio_id');
        $this->mover($this->admin, $this->M, (string) Str::uuid())->assertUnprocessable()->assertJsonValidationErrors('municipio_id');
        $this->mover($this->admin, $this->M, 'no-es-uuid')->assertUnprocessable()->assertJsonValidationErrors('municipio_id');

        $this->assertEquals($antes, $this->fila($this->M));
    }

    public function test_the_same_municipio_is_no_move_and_a_double_submit_is_idempotent(): void
    {
        $audits = DB::table('audit_logs')->count();
        $this->mover($this->admin, $this->M, $this->pied, ['telefono' => '3001112233'])->assertOk()->assertJsonPath('movido', false)
            ->assertJsonPath('ubicacion.municipio_id', $this->pied);
        $this->assertSame($this->pied, $this->fila($this->M)->geographic_unit_id);
        $log = DB::table('audit_logs')->latest('created_at')->first();
        $this->assertNull($log->before_state, 'no move: no before/after of a location');
        $this->assertGreaterThanOrEqual($audits, DB::table('audit_logs')->count());

        $this->mover($this->admin, $this->M, $this->flor)->assertOk()->assertJsonPath('movido', true);
        $this->mover($this->admin, $this->M, $this->flor)->assertOk()->assertJsonPath('movido', false);
        $this->assertSame($this->flor, $this->fila($this->M)->geographic_unit_id);
    }

    public function test_the_move_is_audited_with_ids_only(): void
    {
        $this->mover($this->admin, $this->M, $this->flor)->assertOk();

        $log = DB::table('audit_logs')->where('entity_id', $this->M)->latest('created_at')->first();
        $this->assertSame($this->pied, json_decode($log->before_state, true)['municipio_id']);
        $this->assertSame($this->comunaPied, json_decode($log->before_state, true)['comuna_id']);
        $this->assertSame($this->flor, json_decode($log->after_state, true)['municipio_id']);
        $this->assertStringNotContainsString('Zzxm', $log->before_state.$log->after_state);
    }

    public function test_a_ficha_without_municipio_loses_its_pending_flag_when_it_gets_one(): void
    {
        // The column check is cached per process: forget what an earlier test saw.
        (new \ReflectionProperty(MigracionFlags::class, 'hasColumn'))->setValue(null, null);
        $sin = $this->ficha('Zzxm Sin Municipio', null, ['migracion_flags' => json_encode(['sin_municipio' => true, 'por_completar' => ['municipio']])]);

        $this->mover($this->admin, $sin, $this->flor)->assertOk()->assertJsonPath('movido', true);

        $flags = json_decode((string) $this->fila($sin)->migracion_flags, true);
        $this->assertEmpty($flags['sin_municipio'] ?? null);
        $this->assertSame($this->flor, $this->fila($sin)->geographic_unit_id);
    }

    public function test_an_update_without_municipio_id_is_what_it_was(): void
    {
        $this->actingAs($this->admin)->putJson("/votantes/{$this->M}", ['telefono' => '3001112233'])->assertOk()
            ->assertJsonMissingPath('ubicacion')->assertJsonMissingPath('movido');
        $this->assertSame($this->pied, $this->fila($this->M)->geographic_unit_id);
        $this->assertSame('3001112233', $this->fila($this->M)->telefono);
    }
}
