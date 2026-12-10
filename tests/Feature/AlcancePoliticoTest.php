<?php

namespace Tests\Feature;

use App\Actions\Votantes\SetAlcancePolitico;
use App\Exports\GenericExport;
use App\Http\Controllers\MapaPoliticoController;
use App\Http\Controllers\VotanteController;
use App\Models\Campaign;
use App\Models\Role;
use App\Models\User;
use App\Services\Reportes\Fuentes\PersonasFuente;
use App\Services\Reportes\ReportSpec;
use App\Support\AlcancePolitico;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Concerns\WithCampaignColumns;
use Tests\TestCase;

// Alcance político (docs/alcance-politico.md) on SQLite: the municipios, besides its origin, where a ficha is also listed
// and opened read-only. Same fixture as TerritoryScopeTest (the real migrations need PostgreSQL/PostGIS); PostgreSQL
// paths (ILIKE, index, EXPLAIN) are in AlcancePoliticoPostgresTest.
class AlcancePoliticoTest extends TestCase
{
    use WithCampaignColumns;

    private const CAMPANA_Y = '9d111111-1111-4111-8111-111111111111';

    private const CAMPANA_X = '9d222222-2222-4222-8222-222222222222';

    private string $prov;

    private string $flor;

    private string $pied;

    private string $barr;

    private string $buc;

    // L: origin Piedecuesta, alcance Floridablanca. M: Piedecuesta, no alcance. N: Floridablanca. O: Bucaramanga, alcance
    // Floridablanca and Piedecuesta. P: another grupo político, Piedecuesta, alcance Floridablanca.
    private string $L;

    private string $M;

    private string $N;

    private string $O;

    private string $P;

    private User $a;

    private User $g;

    private User $f;

    private User $d;

    private User $e;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        AlcancePolitico::olvidar();
        $this->withoutVite();
        $this->createSchema();
        Schema::table('lideres', function (Blueprint $t) {
            $t->uuid('comuna_id')->nullable();
            $t->string('comuna_source', 20)->nullable();
        });
        $this->addCampaignColumns();
        (require database_path('migrations/2026_10_31_000001_create_eventos_tables.php'))->up();
        $this->seed2();
    }

    protected function tearDown(): void
    {
        AlcancePolitico::olvidar();
        parent::tearDown();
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

    private function seed2(): void
    {
        DB::table('campaigns')->insert([
            ['id' => self::CAMPANA_Y, 'name' => 'Independiente', 'slug' => 'independiente', 'parent_id' => null, 've_resultados_electorales' => false, 'whatsapp_enabled' => false],
            ['id' => self::CAMPANA_X, 'name' => 'Subcampaña', 'slug' => 'subcampana', 'parent_id' => Campaign::DEFAULT_ID, 've_resultados_electorales' => false, 'whatsapp_enabled' => false],
        ]);
        $this->prov = $this->geo('province', 'Soto');
        $this->flor = $this->geo('municipality', 'Floridablanca', $this->prov);
        $this->pied = $this->geo('municipality', 'Piedecuesta', $this->prov);
        $this->barr = $this->geo('municipality', 'Barrancabermeja', $this->prov);
        $this->buc = $this->geo('municipality', 'Bucaramanga', $this->prov);

        $campo = Role::create(['code' => 'R09_CAMPO', 'name' => 'Operador', 'level' => 1]);
        $consulta = Role::create(['code' => 'R10_CONSULTA_EJECUTIVA', 'name' => 'Consulta', 'level' => 1]);
        $admin = Role::create(['code' => 'R03_ADMIN_DATOS', 'name' => 'Admin datos', 'level' => 5]);
        $this->a = $this->user('a', $campo, [$this->flor]);
        $this->g = $this->user('g', $campo, [$this->pied, $this->flor]);
        $this->f = $this->user('f', $campo, [$this->barr]);
        $this->d = $this->user('d', $consulta, [$this->flor]);
        $this->e = $this->user('e', $campo, [$this->flor], self::CAMPANA_Y);
        $this->admin = $this->user('admin', $admin, []);
        DB::table('users')->where('id', $this->admin->id)->update(['territory_scope' => null]);
        $this->admin = $this->admin->fresh();

        $this->L = $this->lider($this->pied, 'Lila Alcance', '1001');
        $this->M = $this->lider($this->pied, 'Mario Sin Alcance', '1002');
        $this->N = $this->lider($this->flor, 'Nora Nativa', '1003');
        $this->O = $this->lider($this->buc, 'Omar Dos Alcances', '1004');
        $this->P = $this->lider($this->pied, 'Paola Otro Grupo', '1005', self::CAMPANA_Y);
        $this->mark($this->L, $this->flor);
        $this->mark($this->O, $this->flor);
        $this->mark($this->O, $this->pied);
        $this->mark($this->P, $this->flor);
    }

    private function user(string $name, Role $role, array $territory, ?string $campaign = null): User
    {
        $user = User::create([
            'name' => $name, 'email' => "{$name}@test.local", 'password' => 'secret123', 'role_id' => $role->id,
            'territory_scope' => $territory, 'permissions' => ['view.mapa', 'view.votantes', 'write.data', 'view.reportes', 'export.datos_personales'],
        ]);
        if ($campaign) {
            DB::table('users')->where('id', $user->id)->update(['campaign_id' => $campaign]);
        }

        return $user->fresh();
    }

    private function geo(string $type, string $name, ?string $parent = null): string
    {
        $id = (string) Str::uuid();
        DB::table('geographic_units')->insert(['id' => $id, 'type' => $type, 'canonical_name' => $name, 'parent_id' => $parent]);

        return $id;
    }

    private function lider(string $geoId, string $nombre, string $cedula, ?string $campaign = null, array $extra = []): string
    {
        $id = (string) Str::uuid();
        DB::table('lideres')->insert(array_merge([
            'id' => $id, 'geographic_unit_id' => $geoId, 'nombre' => $nombre, 'cedula' => $cedula,
            'municipio' => DB::table('geographic_units')->where('id', $geoId)->value('canonical_name'),
            'telefono' => '300'.$cedula, 'is_active' => true, 'nivel_confianza' => 'sin_llamar',
        ], $campaign ? ['campaign_id' => $campaign] : [], $extra));

        return $id;
    }

    private function mark(string $liderId, string $geoId, bool $alcance = true, ?string $origen = null): string
    {
        $id = (string) Str::uuid();
        DB::table('lider_municipios_influencia')->insert([
            'id' => $id, 'lider_id' => $liderId, 'geographic_unit_id' => $geoId,
            'municipio_name' => DB::table('geographic_units')->where('id', $geoId)->value('canonical_name'),
            'alcance_politico' => $alcance, 'origen' => $origen, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function alcanceDe(string $liderId, bool $soloMarcadas = true): array
    {
        return DB::table('lider_municipios_influencia')->where('lider_id', $liderId)
            ->when($soloMarcadas, fn ($q) => $q->where('alcance_politico', true))->pluck('geographic_unit_id')->sort()->values()->all();
    }

    private function ids(array ...$g): array
    {
        return collect($g)->flatten()->sort()->values()->all();
    }

    // The props of the Votantes screen.
    private function votantes(User $user, string $query = ''): array
    {
        $props = [];
        $this->actingAs($user)->get('/votantes'.$query)->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$props) {
                $props = $page->toArray()['props'];
            });

        return $props;
    }

    private function votanteIds(User $user, string $query = ''): array
    {
        return collect($this->votantes($user, $query)['votantes']['data'])->pluck('id')->sort()->values()->all();
    }

    private function guardar(User $user, string $liderId, array $municipios)
    {
        return $this->actingAs($user)->putJson("/votantes/{$liderId}/alcance", ['municipios' => $municipios]);
    }

    // A request built by code (no route), as the agent builds its own, bound as the app's request for the user.
    private function codeRequest(User $user, string $uri, array $query): Request
    {
        $request = Request::create($uri, 'GET', $query);
        $this->actingAs($user);
        $this->app->instance('request', $request);

        return $request;
    }

    private function sorted(string ...$ids): array
    {
        sort($ids);

        return $ids;
    }

    // ---------------------------------------------------------------- the migration

    public function test_the_migration_adds_the_columns_and_marks_only_the_hand_made_rows_then_reverts(): void
    {
        Schema::drop('lider_municipios_influencia');
        Schema::create('lider_municipios_influencia', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('lider_id');
            $t->uuid('geographic_unit_id');
            $t->string('origen', 20)->nullable();
        });
        DB::table('lider_municipios_influencia')->insert([
            ['id' => (string) Str::uuid(), 'lider_id' => $this->L, 'geographic_unit_id' => $this->barr, 'origen' => null],
            ['id' => (string) Str::uuid(), 'lider_id' => $this->L, 'geographic_unit_id' => $this->buc, 'origen' => 'electo'],
        ]);
        AlcancePolitico::olvidar();
        $this->assertFalse(AlcancePolitico::disponible());

        $migration = require database_path('migrations/2026_12_10_000001_add_alcance_politico_to_lider_municipios_influencia.php');
        $migration->up();
        $migration->up(); // idempotent

        AlcancePolitico::olvidar();
        $this->assertTrue(AlcancePolitico::disponible());
        $this->assertTrue((bool) DB::table('lider_municipios_influencia')->where('geographic_unit_id', $this->barr)->value('alcance_politico'));
        $this->assertFalse((bool) DB::table('lider_municipios_influencia')->where('geographic_unit_id', $this->buc)->value('alcance_politico'));
        $this->assertTrue(Schema::hasColumn('lider_municipios_influencia', 'created_by'));

        $migration->down();
        $this->assertFalse(Schema::hasColumn('lider_municipios_influencia', 'alcance_politico'));
        $this->assertFalse(Schema::hasColumn('lider_municipios_influencia', 'created_by'));
        $this->assertSame(2, DB::table('lider_municipios_influencia')->count());
    }

    public function test_without_the_column_everything_stays_as_before(): void
    {
        Schema::drop('lider_municipios_influencia');
        AlcancePolitico::olvidar();

        $this->assertSame([$this->N], $this->votanteIds($this->a));
        $this->actingAs($this->a)->getJson("/votantes/{$this->N}")->assertOk()->assertJsonPath('data.via_alcance', false);
        $this->actingAs($this->a)->getJson("/votantes/{$this->L}")->assertForbidden();
        $this->guardar($this->admin, $this->M, [$this->flor])->assertStatus(503);
    }

    public function test_the_config_switch_turns_everything_off_without_touching_the_data(): void
    {
        config(['alcance.activo' => false]);
        AlcancePolitico::olvidar();

        $this->assertSame([$this->N], $this->votanteIds($this->a));
        $this->assertSame([$this->N], array_column($this->mapa($this->a, ['tipo' => 'lideres', 'alcance' => 'ambos'])['data'], 'id'));
        $this->actingAs($this->a)->getJson("/votantes/{$this->L}")->assertForbidden();
        $this->guardar($this->admin, $this->M, [$this->flor])->assertStatus(503);
        $this->assertSame([$this->flor], $this->alcanceDe($this->L), 'the marks stay');

        config(['alcance.activo' => true]);
        AlcancePolitico::olvidar();
        $this->assertContains($this->L, $this->votanteIds($this->a));
    }

    // ---------------------------------------------------------------- PUT /votantes/{id}/alcance

    public function test_a_user_marks_alcance_inside_their_territory_and_it_persists_with_its_audit(): void
    {
        $this->guardar($this->g, $this->M, [$this->flor])
            ->assertOk()->assertJsonPath('success', true)
            ->assertJsonPath('alcance_politico.0.id', $this->flor)
            ->assertJsonPath('alcance_politico.0.nombre', 'Floridablanca');

        $fila = DB::table('lider_municipios_influencia')->where('lider_id', $this->M)->first();
        $this->assertTrue((bool) $fila->alcance_politico);
        $this->assertSame($this->g->id, $fila->created_by);
        $this->assertSame('Floridablanca', $fila->municipio_name);
        $this->assertSame('Soto', $fila->provincia_name);

        $this->actingAs($this->g)->getJson("/votantes/{$this->M}")->assertOk()
            ->assertJsonPath('data.alcance_politico.0.id', $this->flor)
            ->assertJsonPath('data.via_alcance', false);

        $log = DB::table('audit_logs')->where('entity_id', $this->M)->latest('created_at')->first();
        $this->assertNotNull($log, 'the PUT leaves an audit row');
        $this->assertSame('votante', $log->entity_type);
        $this->assertSame(['alcance_politico' => []], json_decode($log->before_state, true));
        $this->assertSame(['alcance_politico' => [$this->flor]], json_decode($log->after_state, true));
    }

    public function test_sending_the_same_set_twice_leaves_one_row_and_duplicates_in_the_array_count_once(): void
    {
        $this->guardar($this->g, $this->M, [$this->flor, $this->flor])->assertOk();
        $this->guardar($this->g, $this->M, [$this->flor])->assertOk();

        $this->assertSame(1, DB::table('lider_municipios_influencia')->where('lider_id', $this->M)->count());
    }

    public function test_removing_one_municipio_deletes_only_that_row_and_an_empty_set_clears_the_marked_ones_not_electos(): void
    {
        $electo = $this->mark($this->M, $this->barr, false, 'electo');
        $this->guardar($this->admin, $this->M, [$this->flor, $this->buc])->assertOk();
        $this->assertSame($this->sorted($this->flor, $this->buc), $this->alcanceDe($this->M));

        $this->guardar($this->admin, $this->M, [$this->buc])->assertOk();
        $this->assertSame([$this->buc], $this->alcanceDe($this->M));

        $this->guardar($this->admin, $this->M, [])->assertOk();
        $this->assertSame([], $this->alcanceDe($this->M));
        $this->assertDatabaseHas('lider_municipios_influencia', ['id' => $electo, 'alcance_politico' => false, 'origen' => 'electo']);
    }

    public function test_an_electo_assignment_can_be_taken_as_alcance_and_given_back_without_losing_it(): void
    {
        $electo = $this->mark($this->M, $this->barr, false, 'electo');

        $this->guardar($this->admin, $this->M, [$this->barr])->assertOk();
        $this->assertDatabaseHas('lider_municipios_influencia', ['id' => $electo, 'alcance_politico' => true]);
        $this->assertSame(1, DB::table('lider_municipios_influencia')->where('lider_id', $this->M)->count());

        $this->guardar($this->admin, $this->M, [])->assertOk();
        $this->assertDatabaseHas('lider_municipios_influencia', ['id' => $electo, 'alcance_politico' => false, 'origen' => 'electo']);
    }

    public function test_the_put_is_forbidden_without_write_permission_and_changes_nothing(): void
    {
        $this->guardar($this->d, $this->M, [$this->flor])->assertForbidden();
        $this->actingAs($this->d)->putJson("/votantes/{$this->M}/alcance", ['municipios' => [$this->flor]])->assertForbidden();
        $this->assertSame([], $this->alcanceDe($this->M));

        $sin = User::create(['name' => 's', 'email' => 's@test.local', 'password' => 'secret123', 'role_id' => $this->a->role_id, 'territory_scope' => [$this->pied], 'permissions' => ['view.votantes']]);
        $this->guardar($sin, $this->M, [$this->flor])->assertForbidden();
        $this->assertSame([], $this->alcanceDe($this->M));
    }

    public function test_the_put_on_a_ficha_of_another_grupo_is_404_and_on_a_subcampana_ficha_is_403(): void
    {
        $this->guardar($this->e, $this->L, [$this->flor])->assertNotFound();
        $this->guardar($this->a, $this->P, [$this->buc])->assertNotFound();

        $x = $this->lider($this->pied, 'Xavier Subcampaña', '1090', self::CAMPANA_X);
        $this->guardar($this->admin, $x, [$this->flor])->assertForbidden();
        $this->assertSame([], $this->alcanceDe($x));
    }

    public function test_the_put_needs_the_ficha_origin_inside_the_users_territory(): void
    {
        // L's origin is Piedecuesta: Floridablanca's user sees it by alcance but cannot edit its alcance.
        $this->guardar($this->a, $this->L, [$this->flor, $this->buc])->assertForbidden();
        $this->guardar($this->a, $this->L, [])->assertForbidden();
        $this->assertSame([$this->flor], $this->alcanceDe($this->L));
    }

    public function test_the_put_validates_the_id_and_the_municipios(): void
    {
        $this->guardar($this->admin, 'no-es-uuid', [$this->flor])->assertNotFound();
        $this->guardar($this->admin, (string) Str::uuid(), [$this->flor])->assertNotFound();

        $this->guardar($this->admin, $this->M, [$this->prov])->assertUnprocessable()->assertJsonValidationErrors('municipios');
        $this->guardar($this->admin, $this->M, [(string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('municipios');
        $this->guardar($this->admin, $this->M, [$this->pied])->assertUnprocessable()->assertJsonPath('errors.municipios.0', 'Ese municipio ya es el municipio de origen de la ficha.');
        $this->guardar($this->admin, $this->M, ['no-uuid'])->assertUnprocessable();
        $this->guardar($this->admin, $this->M, array_map(fn () => (string) Str::uuid(), range(1, 101)))->assertUnprocessable();
        $this->actingAs($this->admin)->putJson("/votantes/{$this->M}/alcance", [])->assertUnprocessable();
        $this->actingAs($this->admin)->putJson("/votantes/{$this->M}/alcance", ['municipios' => 'x'])->assertUnprocessable();
        $this->assertSame([], $this->alcanceDe($this->M), 'a rejected set leaves nothing behind, not even the valid ones');
        $this->guardar($this->admin, $this->M, [$this->flor, $this->prov])->assertUnprocessable();
        $this->assertSame([], $this->alcanceDe($this->M));
    }

    public function test_a_limited_territory_only_adds_inside_it_and_keeps_what_it_cannot_see(): void
    {
        $this->mark($this->M, $this->barr); // marked by an admin, outside g's territory

        $this->guardar($this->g, $this->M, [$this->buc])->assertForbidden();
        $this->assertSame([$this->barr], $this->alcanceDe($this->M));

        $respuesta = $this->guardar($this->g, $this->M, [$this->flor])->assertOk()
            ->assertJsonCount(1, 'alcance_politico')->assertJsonPath('alcance_fuera_de_territorio', 1);
        $this->assertSame($this->sorted($this->flor, $this->barr), $this->alcanceDe($this->M), 'the one outside the territory is kept');

        $this->guardar($this->g, $this->M, [])->assertOk();
        $this->assertSame([$this->barr], $this->alcanceDe($this->M));
        $this->assertNotNull($respuesta);
    }

    public function test_changing_the_origin_of_a_ficha_to_its_alcance_municipio_drops_that_alcance(): void
    {
        $this->actingAs($this->admin)->putJson("/mapa-politico/persona/{$this->L}", ['municipio_id' => $this->flor])->assertOk();

        $this->assertSame($this->flor, DB::table('lideres')->where('id', $this->L)->value('geographic_unit_id'));
        $this->assertSame([], $this->alcanceDe($this->L, false));
    }

    public function test_the_old_influence_endpoints_are_the_same_alcance_with_the_same_rules(): void
    {
        $this->actingAs($this->admin)->postJson("/mapa-politico/persona/{$this->M}/municipios-influencia", ['geographic_unit_id' => $this->flor])
            ->assertOk()->assertJsonPath('municipios_influencia.0.alcance_politico', true);
        $this->assertSame([$this->flor], $this->alcanceDe($this->M));

        $this->actingAs($this->admin)->postJson("/mapa-politico/persona/{$this->M}/municipios-influencia", ['geographic_unit_id' => $this->flor])->assertUnprocessable();
        $this->actingAs($this->admin)->postJson("/mapa-politico/persona/{$this->M}/municipios-influencia", ['geographic_unit_id' => $this->prov])->assertUnprocessable();
        $this->actingAs($this->admin)->postJson("/mapa-politico/persona/{$this->M}/municipios-influencia", ['geographic_unit_id' => $this->pied])->assertUnprocessable();
        $this->actingAs($this->g)->postJson("/mapa-politico/persona/{$this->M}/municipios-influencia", ['geographic_unit_id' => $this->buc])->assertForbidden();

        $fila = DB::table('lider_municipios_influencia')->where('lider_id', $this->M)->value('id');
        $this->actingAs($this->admin)->deleteJson("/mapa-politico/persona/{$this->M}/municipios-influencia/{$fila}")->assertOk();
        $this->assertSame([], $this->alcanceDe($this->M, false));
    }

    public function test_the_old_influence_endpoints_still_work_without_the_alcance_column(): void
    {
        Schema::drop('lider_municipios_influencia');
        Schema::create('lider_municipios_influencia', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('lider_id');
            $t->uuid('geographic_unit_id');
            $t->string('municipio_name')->nullable();
            $t->string('provincia_name')->nullable();
            $t->string('nota')->nullable();
            $t->timestamps();
        });
        AlcancePolitico::olvidar();

        $this->actingAs($this->admin)->postJson("/mapa-politico/persona/{$this->M}/municipios-influencia", ['geographic_unit_id' => $this->flor, 'nota' => 'x'])
            ->assertOk()->assertJsonPath('municipios_influencia.0.municipio_name', 'Floridablanca')->assertJsonPath('municipios_influencia.0.alcance_politico', false);
        $fila = DB::table('lider_municipios_influencia')->where('lider_id', $this->M)->value('id');
        $this->actingAs($this->admin)->postJson("/mapa-politico/persona/{$this->M}/municipios-influencia", ['geographic_unit_id' => $this->flor])->assertUnprocessable();
        $this->actingAs($this->admin)->deleteJson("/mapa-politico/persona/{$this->M}/municipios-influencia/{$fila}")->assertOk();
        $this->assertSame(0, DB::table('lider_municipios_influencia')->count());
    }

    public function test_the_old_influence_post_with_the_switch_off_adds_only_an_informative_row(): void
    {
        config(['alcance.activo' => false]);
        AlcancePolitico::olvidar();

        $this->actingAs($this->admin)->postJson("/mapa-politico/persona/{$this->M}/municipios-influencia", ['geographic_unit_id' => $this->flor])->assertOk();

        $this->assertDatabaseHas('lider_municipios_influencia', ['lider_id' => $this->M, 'geographic_unit_id' => $this->flor, 'alcance_politico' => false]);
    }

    public function test_the_persona_panel_only_lists_the_influence_rows_inside_the_territory(): void
    {
        $this->mark($this->M, $this->barr);
        $this->mark($this->M, $this->flor, false, 'electo');
        DB::table('lideres')->where('id', $this->M)->update(['geographic_unit_id' => $this->flor, 'municipio' => 'Floridablanca']);

        $this->actingAs($this->a)->getJson("/mapa-politico/persona/{$this->M}")->assertOk()
            ->assertJsonCount(1, 'municipios_influencia')->assertJsonPath('municipios_influencia.0.geographic_unit_id', $this->flor)
            ->assertJsonPath('alcance_fuera_de_territorio', 1);
        $this->actingAs($this->admin)->getJson("/mapa-politico/persona/{$this->M}")->assertOk()->assertJsonCount(2, 'municipios_influencia');
    }

    public function test_adding_one_municipio_after_another_keeps_both(): void
    {
        $set = app(SetAlcancePolitico::class);
        $this->be($this->admin);
        $set->agregar($this->M, $this->flor, $this->admin->id);
        $set->agregar($this->M, $this->buc, $this->admin->id);

        $this->assertSame($this->sorted($this->flor, $this->buc), $this->alcanceDe($this->M));
    }

    public function test_the_migration_marks_hand_made_rows_again_on_a_retry(): void
    {
        $migration = require database_path('migrations/2026_12_10_000001_add_alcance_politico_to_lider_municipios_influencia.php');
        $manual = $this->mark($this->M, $this->barr, false, null);
        $electo = $this->mark($this->M, $this->buc, false, 'electo');

        $migration->up(); // the column exists (a retry after a partial failure): the update still runs

        $this->assertTrue((bool) DB::table('lider_municipios_influencia')->where('id', $manual)->value('alcance_politico'));
        $this->assertFalse((bool) DB::table('lider_municipios_influencia')->where('id', $electo)->value('alcance_politico'));
    }

    // ---------------------------------------------------------------- reading: lists

    public function test_a_territory_user_sees_the_fichas_of_other_municipios_that_have_alcance_in_theirs(): void
    {
        $props = $this->votantes($this->a);
        $this->assertSame($this->sorted($this->N, $this->L, $this->O), collect($props['votantes']['data'])->pluck('id')->sort()->values()->all());
        $porId = collect($props['votantes']['data'])->keyBy('id');
        $this->assertTrue($porId[$this->L]['por_alcance']);
        $this->assertSame('Piedecuesta', $porId[$this->L]['municipio_origen']);
        $this->assertTrue($porId[$this->O]['por_alcance']);
        $this->assertSame('Bucaramanga', $porId[$this->O]['municipio_origen']);
        $this->assertArrayNotHasKey('por_alcance', $porId[$this->N], 'only the fichas that show by alcance carry the mark');
        $this->assertNotContains($this->M, $porId->keys()->all(), 'a ficha without alcance there does not show');
        $this->assertNotContains($this->P, $porId->keys()->all(), 'nor does another grupo político');
    }

    public function test_the_modes_origen_solo_and_ambos(): void
    {
        $this->assertSame([$this->N], $this->votanteIds($this->a, '?alcance=origen'));
        $this->assertSame($this->sorted($this->L, $this->O), $this->votanteIds($this->a, '?alcance=solo'));
        $this->assertSame($this->sorted($this->N, $this->L, $this->O), $this->votanteIds($this->a, '?alcance=ambos'));
        $this->assertSame($this->sorted($this->N, $this->L, $this->O), $this->votanteIds($this->a, '?alcance=basura'));
        $this->assertSame($this->sorted($this->N, $this->L, $this->O), $this->votanteIds($this->a, '?municipio=Floridablanca'));
        $this->assertSame([$this->N], $this->votanteIds($this->a, '?municipio=Floridablanca&alcance=origen'));
    }

    public function test_a_territory_without_relation_does_not_see_it_nor_a_municipio_outside_its_territory(): void
    {
        $this->assertSame([], $this->votanteIds($this->f));
        $this->assertSame([], $this->votanteIds($this->f, '?municipio=Floridablanca'));
        // A Floridablanca user asking for Piedecuesta sees nothing from there: its alcance is only in Floridablanca.
        $this->assertSame([], $this->votanteIds($this->a, '?municipio=Piedecuesta'));
    }

    public function test_without_a_territory_the_municipio_filter_includes_alcance_and_each_ficha_shows_once(): void
    {
        $this->assertSame($this->sorted($this->N, $this->L, $this->O), $this->votanteIds($this->admin, '?municipio=Floridablanca'));
        $this->assertSame($this->sorted($this->L, $this->O), $this->votanteIds($this->admin, '?municipio=Floridablanca&alcance=solo'));
        $this->assertSame([$this->N], $this->votanteIds($this->admin, '?municipio=Floridablanca&alcance=origen'));

        // O has alcance in two municipios and a filter with both would still list it once; with no filter nothing is added.
        $todas = $this->votanteIds($this->admin);
        $this->assertSame($this->sorted($this->L, $this->M, $this->N, $this->O), $todas, 'the other grupo (P) is not there');
        $this->assertSame(array_values(array_unique($todas)), $todas);
        $this->assertArrayNotHasKey('por_alcance', collect($this->votantes($this->admin)['votantes']['data'])->first());
        $this->assertSame([], $this->votanteIds($this->admin, '?alcance=solo'));
    }

    public function test_another_grupo_never_sees_it_and_its_own_alcance_is_its_own(): void
    {
        // e (grupo Y, territorio Floridablanca): P is its own; L and O belong to the other grupo.
        $this->assertSame($this->sorted($this->P), $this->votanteIds($this->e));
        $this->assertSame([$this->P], $this->votanteIds($this->e, '?municipio=Floridablanca'));
        $this->actingAs($this->e)->getJson("/votantes/{$this->L}")->assertNotFound();
        $this->actingAs($this->e)->getJson("/votantes/{$this->O}")->assertNotFound();
        $this->actingAs($this->a)->getJson("/votantes/{$this->P}")->assertNotFound();
        $this->actingAs($this->a)->getJson("/votantes/{$this->P}/referidos")->assertNotFound();
        $this->actingAs($this->a)->getJson("/mapa-politico/persona/{$this->P}")->assertNotFound();
    }

    public function test_the_alcance_of_a_subcampana_ficha_is_visible_read_only_to_the_parent_grupo(): void
    {
        $x = $this->lider($this->pied, 'Xavier Subcampaña', '1090', self::CAMPANA_X);
        $this->mark($x, $this->flor);

        $this->assertContains($x, $this->votanteIds($this->a));
        $this->actingAs($this->a)->getJson("/votantes/{$x}")->assertOk()->assertJsonPath('data.via_alcance', true);
        $this->actingAs($this->a)->putJson("/votantes/{$x}", ['telefono' => '1'])->assertForbidden();
        $this->guardar($this->a, $x, [])->assertForbidden();
    }

    public function test_the_counters_do_not_change_and_por_alcance_is_apart(): void
    {
        $this->lider($this->flor, 'Nico Nativo Gran Elector', '1010', null, ['gran_elector' => true]);
        $this->lider($this->pied, 'Pablo Con Alcance GE', '1011', null, ['gran_elector' => true]);
        $pablo = DB::table('lideres')->where('cedula', '1011')->value('id');
        $this->mark($pablo, $this->flor);

        $ambos = $this->votantes($this->a);
        $origen = $this->votantes($this->a, '?alcance=origen');
        foreach (['total', 'gran_elector', 'con_referidos'] as $k) {
            $this->assertSame($origen['counters'][$k], $ambos['counters'][$k], "counters.{$k} stays by origin");
        }
        $this->assertSame(2, $ambos['counters']['total']);
        $this->assertSame(1, $ambos['counters']['gran_elector']);
        $this->assertSame(3, $ambos['counters']['por_alcance'], 'L, O and Pablo');
        // The card pressed: the table also has the alcance ones that fit, and +N is recomputed with that filter.
        $conTarjeta = $this->votantes($this->a, '?gran_elector=1');
        $this->assertSame(2, $conTarjeta['votantes']['total']);
        $this->assertSame(1, $conTarjeta['counters']['por_alcance']);
        $this->assertArrayNotHasKey('por_alcance', $this->votantes($this->admin)['counters'], 'without alcance the counters are the old ones');
    }

    public function test_pagination_has_no_repeats_and_the_total_is_origin_plus_alcance(): void
    {
        for ($i = 1; $i <= 11; $i++) {
            $this->lider($this->flor, sprintf('Nativo %02d', $i), '20'.$i);
        }
        for ($i = 1; $i <= 10; $i++) {
            $id = $this->lider($this->pied, sprintf('Visitante %02d', $i), '30'.$i);
            $this->mark($id, $this->flor);
        }
        $p1 = $this->votantes($this->admin, '?municipio=Floridablanca');
        $p2 = $this->votantes($this->admin, '?municipio=Floridablanca&page=2');

        $this->assertSame(24, $p1['votantes']['total']);
        $this->assertCount(20, $p1['votantes']['data']);
        $this->assertCount(4, $p2['votantes']['data']);
        $todos = array_merge(array_column($p1['votantes']['data'], 'id'), array_column($p2['votantes']['data'], 'id'));
        $this->assertSame(24, count(array_unique($todos)));
        $this->assertSame(12, $p1['counters']['total']);
        $this->assertSame(12, $p1['counters']['por_alcance']);
    }

    public function test_the_comuna_filter_drops_the_alcance_because_the_comuna_belongs_to_the_origin(): void
    {
        $this->assertSame([$this->N], $this->votanteIds($this->admin, '?municipio=Floridablanca&comuna=sin_comuna'));
        $this->assertSame([], $this->votanteIds($this->admin, '?municipio=Floridablanca&comuna=sin_comuna&alcance=solo'));
    }

    public function test_without_any_alcance_in_the_listed_municipios_the_sql_is_the_old_one(): void
    {
        DB::table('lider_municipios_influencia')->delete();
        $controller = app(VotanteController::class);
        foreach (['', '?municipio=Floridablanca'] as $query) {
            parse_str(ltrim($query, '?'), $params);
            $request = $this->codeRequest($this->a, '/votantes', $params);
            $ambos = $controller->listing($request, true, AlcancePolitico::AMBOS);
            $origen = $controller->listing($request, true, AlcancePolitico::ORIGEN);
            $this->assertSame($origen->toSql(), $ambos->toSql());
            $this->assertSame($origen->getBindings(), $ambos->getBindings());
        }
    }

    public function test_listings_built_by_code_such_as_the_whatsapp_agents_never_include_alcance(): void
    {
        $request = $this->codeRequest($this->a, '/votantes', ['estado' => 'activos']); // no route: how the agent builds it

        $this->assertSame(AlcancePolitico::ORIGEN, AlcancePolitico::modoDe($request));
        $this->assertSame([$this->N], app(VotanteController::class)->listing($request)->pluck('lideres.id')->all());
    }

    // ---------------------------------------------------------------- reading: opening a ficha

    public function test_opening_a_ficha_by_alcance_is_read_only_and_referidos_stay_in_the_users_territory(): void
    {
        DB::table('lideres')->where('id', $this->L)->update(['cedula' => '777']);
        $enFlor = $this->lider($this->flor, 'Referido En Flor', '4001', null, ['referente_documento' => '777']);
        $this->lider($this->pied, 'Referido En Pied', '4002', null, ['referente_documento' => '777']);

        $this->actingAs($this->a)->getJson("/votantes/{$this->L}")->assertOk()
            ->assertJsonPath('data.via_alcance', true)->assertJsonPath('data.referidos_count', 1)
            ->assertJsonPath('data.referidos.0.id', $enFlor);
        $this->actingAs($this->a)->getJson("/votantes/{$this->L}/referidos")->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $enFlor);
        $this->actingAs($this->a)->getJson("/mapa-politico/persona/{$this->L}")->assertOk()
            ->assertJsonPath('via_alcance', true)->assertJsonPath('id', $this->L)->assertJsonPath('referidos_count', 1);

        // A ficha seen by its origin is not «via alcance».
        $this->actingAs($this->g)->getJson("/votantes/{$this->L}")->assertOk()->assertJsonPath('data.via_alcance', false);
        $this->actingAs($this->admin)->getJson("/votantes/{$this->L}")->assertOk()->assertJsonPath('data.via_alcance', false);
    }

    public function test_no_relation_or_unknown_ids_are_still_refused(): void
    {
        $this->actingAs($this->a)->getJson("/votantes/{$this->M}")->assertForbidden();
        $this->actingAs($this->a)->getJson("/votantes/{$this->M}/referidos")->assertForbidden();
        $this->actingAs($this->a)->getJson("/mapa-politico/persona/{$this->M}")->assertForbidden();
        $this->actingAs($this->f)->getJson("/votantes/{$this->L}")->assertForbidden();
        $this->actingAs($this->f)->getJson("/votantes/{$this->L}/referidos")->assertForbidden();
        $this->actingAs($this->f)->getJson("/mapa-politico/persona/{$this->L}")->assertForbidden();
        $this->actingAs($this->a)->getJson('/votantes/no-es-uuid')->assertNotFound();
        $this->actingAs($this->a)->getJson('/mapa-politico/persona/no-es-uuid')->assertNotFound();
        $this->actingAs($this->a)->getJson('/votantes/'.Str::uuid())->assertNotFound();
    }

    public function test_alcance_gives_visibility_never_edition(): void
    {
        $contacto = (string) Str::uuid();
        DB::table('lider_contactos')->insert(['id' => $contacto, 'lider_id' => $this->L, 'tipo' => 'celular', 'valor' => '1']);
        $nexo = (string) Str::uuid();
        DB::table('nexos_familiares')->insert(['id' => $nexo, 'person_id' => $this->L, 'nombre' => 'Hermana']);
        $antes = DB::table('lideres')->where('id', $this->L)->first();
        $a = $this->actingAs($this->a);

        $a->putJson("/votantes/{$this->L}", ['nombre' => 'Hackeada', 'telefono' => '999'])->assertForbidden();
        $a->putJson("/mapa-politico/persona/{$this->L}", ['telefono' => '999'])->assertForbidden();
        $a->deleteJson("/votantes/{$this->L}")->assertForbidden();
        $a->deleteJson("/mapa-politico/persona/{$this->L}")->assertForbidden();
        $a->postJson("/mapa-politico/persona/{$this->L}/toggle")->assertForbidden();
        $a->postJson("/votantes/{$this->L}/contactos", ['tipo' => 'celular', 'valor' => '2'])->assertForbidden();
        $a->putJson("/votantes/contactos/{$contacto}", ['valor' => '3'])->assertForbidden();
        $a->deleteJson("/votantes/contactos/{$contacto}")->assertForbidden();
        $a->postJson("/votantes/{$this->L}/info-politica", ['cargo_politico' => 'X'])->assertForbidden();
        $a->postJson("/mapa-politico/persona/{$this->L}/nexos", ['nombre' => 'Otro', 'parentesco' => 'Primo'])->assertForbidden();
        $a->putJson("/mapa-politico/nexos/{$nexo}", ['nombre' => 'Cambiado', 'parentesco' => 'Primo'])->assertForbidden();
        $a->deleteJson("/mapa-politico/nexos/{$nexo}")->assertForbidden();
        $a->postJson("/mapa-politico/persona/{$this->L}/add-referido", ['lider_id' => $this->N])->assertForbidden();
        $a->postJson("/mapa-politico/persona/{$this->N}/add-referido", ['lider_id' => $this->L])->assertForbidden();
        $a->patchJson("/votantes/{$this->L}/comuna", ['comuna_id' => null])->assertForbidden();
        $a->postJson("/mapa-politico/persona/{$this->L}/unificar", ['duplicado_id' => $this->N])->assertForbidden();
        $a->postJson("/mapa-politico/persona/{$this->N}/unificar", ['duplicado_id' => $this->L])->assertForbidden();
        $a->postJson("/mapa-politico/persona/{$this->L}/municipios-influencia", ['geographic_unit_id' => $this->flor])->assertForbidden();
        $a->putJson("/votantes/{$this->L}/alcance", ['municipios' => []])->assertForbidden();
        $fila = DB::table('lider_municipios_influencia')->where('lider_id', $this->L)->value('id');
        $a->deleteJson("/mapa-politico/persona/{$this->L}/municipios-influencia/{$fila}")->assertForbidden();

        $this->assertEquals($antes, DB::table('lideres')->where('id', $this->L)->first());
        $this->assertDatabaseHas('lider_contactos', ['id' => $contacto, 'valor' => '1']);
        $this->assertDatabaseHas('nexos_familiares', ['id' => $nexo, 'nombre' => 'Hermana']);
        $this->assertSame([$this->flor], $this->alcanceDe($this->L));
    }

    public function test_the_read_only_role_sees_what_the_territory_user_sees_and_edits_nothing(): void
    {
        $this->assertSame($this->sorted($this->N, $this->L, $this->O), $this->votanteIds($this->d));
        $this->actingAs($this->d)->getJson("/votantes/{$this->L}")->assertOk()->assertJsonPath('data.via_alcance', true);
        $this->actingAs($this->d)->putJson("/votantes/{$this->L}", ['telefono' => '1'])->assertForbidden();
        $this->guardar($this->d, $this->L, [])->assertForbidden();
    }

    // ---------------------------------------------------------------- the Mapa Político

    private function mapa(User $user, array $query): array
    {
        $request = $this->codeRequest($user, '/mapa-politico', $query);

        return app(MapaPoliticoController::class)->rows($request);
    }

    public function test_the_map_lists_the_alcance_in_the_person_sections_and_counts_them_apart(): void
    {
        $resultado = $this->mapa($this->a, ['tipo' => 'lideres', 'alcance' => 'ambos']);
        $filas = collect($resultado['data'])->keyBy('id');

        $this->assertEqualsCanonicalizing([$this->N, $this->L, $this->O], $filas->keys()->all());
        $this->assertTrue($filas[$this->L]['por_alcance']);
        $this->assertSame('Piedecuesta', $filas[$this->L]['municipio_origen']);
        $this->assertSame('Bucaramanga', $filas[$this->O]['municipio_origen']);
        $this->assertArrayNotHasKey('por_alcance', $filas[$this->N], 'only the fichas that show by alcance carry the mark');
        $this->assertSame(['Líderes' => 2], $resultado['alcancePorSeccion']);
        $this->assertSame(3, MapaPoliticoController::sectionCounts($resultado['data'])['Líderes'], 'sectionCounts includes them: subtract sectionAlcance for the count by origin');

        $origen = $this->mapa($this->a, ['tipo' => 'lideres', 'alcance' => 'origen']);
        $this->assertSame([$this->N], array_column($origen['data'], 'id'));
        $this->assertSame([], $origen['alcancePorSeccion']);
        $this->assertEqualsCanonicalizing([$this->L, $this->O], array_column($this->mapa($this->a, ['tipo' => 'lideres', 'alcance' => 'solo'])['data'], 'id'));
        $this->assertSame([], $this->mapa($this->f, ['tipo' => 'lideres', 'alcance' => 'ambos'])['data']);
        $this->assertSame([$this->P], array_column($this->mapa($this->e, ['tipo' => 'lideres', 'alcance' => 'ambos'])['data'], 'id'));
        // A request built by code (the agent) never includes alcance.
        $this->assertSame([$this->N], array_column($this->mapa($this->a, ['tipo' => 'lideres'])['data'], 'id'));
        // With a municipio chosen the alcance of that municipio shows; one outside the territory is ignored (as always).
        $this->assertEqualsCanonicalizing([$this->N, $this->L, $this->O], array_column($this->mapa($this->admin, ['tipo' => 'lideres', 'alcance' => 'ambos', 'municipio' => $this->flor])['data'], 'id'));
        $this->assertEqualsCanonicalizing([$this->N, $this->L, $this->O], array_column($this->mapa($this->a, ['tipo' => 'lideres', 'alcance' => 'ambos', 'municipio' => $this->pied])['data'], 'id'));
    }

    public function test_the_next_page_of_a_section_carries_the_alcance_marks(): void
    {
        $this->actingAs($this->a)->getJson('/mapa-politico/seccion?seccion=lideres&offset=0&tipo=lideres')->assertOk()
            ->assertJsonCount(3, 'data')->assertJsonPath('success', true);
        $filas = collect($this->actingAs($this->a)->getJson('/mapa-politico/seccion?seccion=lideres&offset=0&tipo=lideres')->json('data'))->keyBy('id');
        $this->assertTrue($filas[$this->L]['por_alcance']);
        $this->assertArrayNotHasKey('por_alcance', $filas[$this->N]);
        $this->actingAs($this->a)->getJson('/mapa-politico/seccion?seccion=lideres&offset=0&tipo=lideres&alcance=origen')->assertOk()->assertJsonCount(1, 'data');
    }

    // ---------------------------------------------------------------- exports follow the screen

    public function test_the_votantes_export_follows_the_screen_and_marks_the_alcance_column(): void
    {
        $descargar = function (User $user, string $query = '') {
            Excel::fake();
            $this->actingAs($user)->get("/exportar/excel?source=votantes&title=Votantes&columns=nombre,por_alcance{$query}")->assertOk();
            $exported = null;
            Excel::assertDownloaded('Votantes.xlsx', function (GenericExport $export) use (&$exported) {
                $exported = $export->array();

                return true;
            });

            return $exported;
        };

        $this->assertEqualsCanonicalizing(
            [['Lila Alcance', 'Sí'], ['Nora Nativa', 'No'], ['Omar Dos Alcances', 'Sí']],
            $descargar($this->a),
        );
        $this->assertSame([['Nora Nativa', 'No']], $descargar($this->a, '&alcance=origen'));
        $this->assertSame([['Lila Alcance', 'Sí'], ['Omar Dos Alcances', 'Sí']], collect($descargar($this->a, '&alcance=solo'))->sortBy(0)->values()->all());
    }

    // ---------------------------------------------------------------- other modules stay by origin

    public function test_other_screens_keep_counting_by_origin(): void
    {
        $this->actingAs($this->a)->get("/lideres/{$this->flor}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('totalLideres', 1));
        $this->actingAs($this->admin)->get("/lideres/{$this->flor}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('totalLideres', 4));
    }

    // ---------------------------------------------------------------- Reportes

    private function reporte(User $user, array $filtros, array $columnas = ['nombre']): array
    {
        $spec = ['v' => 1, 'fuente' => 'personas', 'filtros' => $filtros, 'columnas' => $columnas, 'orden' => ['campo' => 'nombre', 'dir' => 'asc'], 'busqueda' => ''];
        $total = $this->actingAs($user)->postJson('/reportes/personas/conteo', ['spec' => $spec])->assertOk()->json('total');
        $lista = $this->actingAs($user)->postJson('/reportes/personas/lista', ['spec' => $spec])->assertOk()->json();

        return [$total, $lista];
    }

    public function test_reportes_by_alcance_matches_votantes_and_shows_the_alcance_columns(): void
    {
        $columnas = ['nombre', 'municipio', 'por_alcance', 'municipios_alcance'];
        [$total, $lista] = $this->reporte($this->admin, ['municipio' => [$this->flor], 'alcance' => 'ambos'], $columnas);
        $this->assertSame(3, $total);
        $this->assertSame(count($this->votanteIds($this->admin, '?municipio=Floridablanca')), $total);
        $filas = collect($lista['filas'] ?? $lista['data'] ?? [])->mapWithKeys(fn ($f) => [$f['celdas']['nombre'] => $f['celdas']]);
        $this->assertSame('Sí', $filas['Lila Alcance']['por_alcance']);
        $this->assertSame('Piedecuesta', $filas['Lila Alcance']['municipio']);
        $this->assertSame('Floridablanca', $filas['Lila Alcance']['municipios_alcance']);
        $this->assertSame('No', $filas['Nora Nativa']['por_alcance']);
        $this->assertSame('Floridablanca, Piedecuesta', $filas['Omar Dos Alcances']['municipios_alcance']);

        $this->assertSame(1, $this->reporte($this->admin, ['municipio' => [$this->flor]])[0], 'without the filter it is by origin, as before');
        $this->assertSame(1, $this->reporte($this->admin, ['municipio' => [$this->flor], 'alcance' => 'basura'])[0]);
        $this->assertSame(2, $this->reporte($this->admin, ['municipio' => [$this->flor], 'alcance' => 'solo'])[0]);
        // Two municipios with alcance at once: the ficha is one row.
        [$totalDos] = $this->reporte($this->admin, ['municipio' => [$this->flor, $this->pied], 'alcance' => 'ambos']);
        $this->assertSame(4, $totalDos, 'L, M, N and O once each');
    }

    private function specPersonas(array $filtros, array $columnas): array
    {
        return ['v' => 1, 'fuente' => 'personas', 'filtros' => $filtros, 'columnas' => $columnas, 'orden' => ['campo' => 'nombre', 'dir' => 'asc'], 'busqueda' => ''];
    }

    public function test_reportes_never_name_the_alcance_outside_the_territory_of_who_asks(): void
    {
        $spec = $this->specPersonas(['alcance' => 'ambos'], ['nombre', 'municipios_alcance', 'por_alcance']);
        $celdas = fn (array $lista) => collect($lista['filas'] ?? $lista['data'] ?? [])->mapWithKeys(fn ($f) => [$f['celdas']['nombre'] => $f['celdas']['municipios_alcance']]);

        // O has alcance in Floridablanca (inside a's territory) and Piedecuesta (outside it).
        $limitada = $celdas($this->actingAs($this->a)->postJson('/reportes/personas/lista', ['spec' => $spec])->assertOk()->json());
        $this->assertSame('Floridablanca', $limitada['Omar Dos Alcances']);
        $this->assertSame('Floridablanca', $limitada['Lila Alcance']);
        $libre = $celdas($this->actingAs($this->admin)->postJson('/reportes/personas/lista', ['spec' => $spec])->assertOk()->json());
        $this->assertSame('Floridablanca, Piedecuesta', $libre['Omar Dos Alcances']);

        // The same query feeds the Excel and the PDF rows.
        $fuente = app(PersonasFuente::class);
        $reportSpec = ReportSpec::desde($spec, 'personas');
        $this->codeRequest($this->a, '/', []);
        $this->assertNotContains('Piedecuesta', array_column(iterator_to_array($fuente->filas($reportSpec, $this->a, 50), false), 'municipios_alcance'));
        $this->assertContains('Floridablanca, Piedecuesta', array_column(iterator_to_array($fuente->filas($reportSpec, $this->admin, 50), false), 'municipios_alcance') ?: []);

        $excel = $this->actingAs($this->a)->postJson('/reportes/personas/excel', ['spec' => $spec])->assertOk();
        $this->assertStringNotContainsString('Piedecuesta', $excel->streamedContent());
        $pdf = $this->actingAs($this->a)->postJson('/reportes/personas/pdf', ['spec' => $spec]);
        $pdf->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
    }

    public function test_the_pdf_summary_explains_the_people_that_show_by_alcance(): void
    {
        $fuente = app(PersonasFuente::class);
        $this->codeRequest($this->admin, '/', []);
        $spec = ReportSpec::desde($this->specPersonas(['municipio' => [$this->flor], 'alcance' => 'ambos'], ['nombre']), 'personas');
        $desglose = $fuente->porMunicipio($spec, $this->admin, 10);

        $this->assertSame(2, $desglose['por_alcance']);
        $this->assertSame([['nombre' => 'Floridablanca', 'total' => 1]], $desglose['municipios']);
        $html = view('reportes.lista', [
            'titulo' => 't', 'grupo' => null, 'logo' => null, 'generado' => 'g', 'atribuciones' => [], 'filtros' => [], 'total' => 3,
            'unidad' => $fuente->unidad([]), 'desglose' => $desglose, 'aviso' => null, 'columnas' => ['nombre' => 'Nombre'], 'filas' => [],
        ])->render();
        $this->assertStringContainsString('Por alcance político', $html);

        $sin = $fuente->porMunicipio(ReportSpec::desde($this->specPersonas(['municipio' => [$this->flor]], ['nombre']), 'personas'), $this->admin, 10);
        $this->assertArrayNotHasKey('por_alcance', $sin);
    }

    public function test_the_mapa_export_says_si_or_no_in_the_alcance_column(): void
    {
        Excel::fake();
        $this->actingAs($this->a)->get('/exportar/excel?source=mapa-politico&title=Mapa&tipo=lideres&columns=nombre,por_alcance')->assertOk();
        $exported = null;
        Excel::assertDownloaded('Mapa.xlsx', function (GenericExport $export) use (&$exported) {
            $exported = $export->array();

            return true;
        });
        $this->assertEqualsCanonicalizing([['Lila Alcance', 'Sí'], ['Nora Nativa', 'No'], ['Omar Dos Alcances', 'Sí']], $exported);
    }

    public function test_the_ficha_says_whether_the_alcance_is_on(): void
    {
        $this->actingAs($this->a)->getJson("/votantes/{$this->N}")->assertOk()->assertJsonPath('data.alcance_disponible', true);
        $this->actingAs($this->a)->getJson("/mapa-politico/persona/{$this->N}")->assertOk()->assertJsonPath('alcance_disponible', true);
        config(['alcance.activo' => false]);
        AlcancePolitico::olvidar();
        $this->actingAs($this->a)->getJson("/votantes/{$this->N}")->assertOk()->assertJsonPath('data.alcance_disponible', false);
        $this->actingAs($this->a)->getJson("/mapa-politico/persona/{$this->N}")->assertOk()->assertJsonPath('alcance_disponible', false);
    }

    public function test_reportes_respects_territory_grupo_and_comuna(): void
    {
        $this->assertSame(3, $this->reporte($this->a, ['alcance' => 'ambos'])[0]);
        $this->assertSame(1, $this->reporte($this->a, [])[0]);
        $this->assertSame(0, $this->reporte($this->f, ['alcance' => 'ambos'])[0]);
        $this->assertSame(1, $this->reporte($this->e, ['alcance' => 'ambos'])[0], 'only its own grupo');
        // A municipio outside the territory is discarded by the filters' normalization, as always.
        $this->assertSame(3, $this->reporte($this->a, ['municipio' => [$this->pied], 'alcance' => 'ambos'])[0]);
        $this->assertSame(0, $this->reporte($this->admin, ['alcance' => 'solo'])[0], 'without municipio nor territory nothing is «only by alcance»');
    }

    public function test_reportes_old_specs_without_the_key_run_and_the_text_says_when_it_applies(): void
    {
        $this->assertSame(1, $this->reporte($this->a, ['municipio' => [$this->flor]])[0]);
        $fuente = app(PersonasFuente::class);
        $describir = fn (array $filtros) => $fuente->describir(new ReportSpec('personas', $filtros, ['nombre'], 'nombre', 'asc', ''), $this->a);
        $this->assertNotContains('Incluye alcance político', $describir(['municipio' => [$this->flor]]));
        $this->assertContains('Incluye alcance político', $describir(['municipio' => [$this->flor], 'alcance' => 'ambos']));
        $this->assertContains('Solo por alcance político', $describir(['municipio' => [$this->flor], 'alcance' => 'solo']));
    }

    public function test_la_ficha_dice_que_municipios_puede_asignar_cada_usuaria(): void
    {
        // Sin territorio limitado: cualquier municipio (null).
        $this->actingAs($this->admin)->getJson("/votantes/{$this->N}")->assertOk()->assertJsonPath('data.alcance_municipios_asignables', null);

        // Con territorio limitado: solo los municipios de su territorio.
        $this->actingAs($this->a)->getJson("/votantes/{$this->N}")->assertOk()->assertJsonPath('data.alcance_municipios_asignables', [$this->flor]);
        $dos = $this->actingAs($this->g)->getJson("/votantes/{$this->N}")->assertOk()->json('data.alcance_municipios_asignables');
        $this->assertEqualsCanonicalizing([$this->pied, $this->flor], $dos);

        // La respuesta del PUT y la ficha del Mapa llevan la misma clave.
        $this->actingAs($this->a)->putJson("/votantes/{$this->N}/alcance", ['municipios' => []])->assertOk()
            ->assertJsonPath('alcance_municipios_asignables', [$this->flor]);
        $this->actingAs($this->a)->getJson("/mapa-politico/persona/{$this->N}")->assertOk()
            ->assertJsonPath('alcance_municipios_asignables', [$this->flor]);
    }
}
