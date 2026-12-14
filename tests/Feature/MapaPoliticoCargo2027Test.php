<?php

namespace Tests\Feature;

use App\Http\Controllers\MapaPoliticoController;
use App\Models\Role;
use App\Models\User;
use App\Support\AlcancePolitico;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\WithCampaignColumns;
use Tests\TestCase;

// The submenu «2027» of the Mapa Político is a link to /mapa-politico?cargo=<four 2027 cargos>: no code was added for it. The filter by
// cargo uses PostgreSQL (unaccent, unnest), so the four-cargo cases are in MapaPoliticoCargo2027PostgresTest; here, on SQLite, what must
// not change with it: the map without parameters (an empty cargo is no filter), the territory, the grupo político, the permission and
// the alcance político mark. Invented data (prefix «Zzc27»).
class MapaPoliticoCargo2027Test extends TestCase
{
    use WithCampaignColumns;

    private const CAMPANA_Y = '9d111111-1111-4111-8111-111111111111';

    private string $uno;

    private string $dos;

    private array $f = [];

    private User $limitado;

    private User $admin;

    private User $sinMapa;

    private User $grupoY;

    protected function setUp(): void
    {
        parent::setUp();
        AlcancePolitico::olvidar();
        $this->withoutVite();
        $this->createSchema();
        $this->addCampaignColumns();
        DB::table('campaigns')->insert(['id' => self::CAMPANA_Y, 'name' => 'Independiente', 'slug' => 'independiente', 'parent_id' => null, 've_resultados_electorales' => false, 'whatsapp_enabled' => false]);
        $this->uno = $this->unidad('Zzc27 Uno');
        $this->dos = $this->unidad('Zzc27 Dos');

        foreach (['alcaldia' => 'Candidato Alcaldía 2027', 'concejo' => 'Candidato Concejo 2027', 'lider' => 'Líder', 'sinAnio' => 'Candidato Alcaldía'] as $k => $cargo) {
            $this->f[$k] = $this->ficha("Zzc27 {$k}", $cargo, $this->uno);
        }
        $this->f['fuera'] = $this->ficha('Zzc27 fuera', 'Candidato Alcaldía 2027', $this->dos);
        $this->f['otroGrupo'] = $this->ficha('Zzc27 otro grupo', 'Candidato Alcaldía 2027', $this->uno, self::CAMPANA_Y);

        $campo = Role::create(['code' => 'R09_CAMPO', 'name' => 'Operador', 'level' => 1]);
        $adminRole = Role::create(['code' => 'R03_ADMIN_DATOS', 'name' => 'Admin datos', 'level' => 5]);
        $this->limitado = $this->user('limitado', $campo, [$this->uno]);
        $this->admin = $this->user('admin', $adminRole, null);
        $this->sinMapa = $this->user('sinmapa', $campo, [$this->uno], ['view.votantes']);
        $this->grupoY = $this->user('grupoy', $adminRole, [$this->uno], null, self::CAMPANA_Y);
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

    private function unidad(string $nombre): string
    {
        $id = (string) Str::uuid();
        DB::table('geographic_units')->insert(['id' => $id, 'type' => 'municipality', 'canonical_name' => $nombre]);

        return $id;
    }

    private function ficha(string $nombre, string $cargo, string $geo, ?string $campaign = null): string
    {
        $id = (string) Str::uuid();
        DB::table('lideres')->insert(array_merge([
            'id' => $id, 'geographic_unit_id' => $geo, 'nombre' => $nombre, 'cargo' => $cargo, 'tipo' => 'directorio', 'is_active' => true,
            'municipio' => DB::table('geographic_units')->where('id', $geo)->value('canonical_name'), 'nivel_confianza' => 'sin_llamar',
        ], $campaign ? ['campaign_id' => $campaign] : []));

        return $id;
    }

    private function user(string $name, Role $role, ?array $territory, ?array $permissions = null, ?string $campaign = null): User
    {
        $user = User::create(['name' => $name, 'email' => "{$name}@test.local", 'password' => 'secret123', 'role_id' => $role->id,
            'territory_scope' => $territory, 'permissions' => $permissions ?? ['view.mapa', 'view.votantes', 'write.data']]);
        if ($campaign) {
            DB::table('users')->where('id', $user->id)->update(['campaign_id' => $campaign]);
        }

        return $user->fresh();
    }

    // The rows of the listing (the same ones the page and «Ver más» are made of) for a request built by code.
    private function filas(User $user, array $query): array
    {
        $request = Request::create('/mapa-politico', 'GET', $query);
        $this->actingAs($user);
        $this->app->instance('request', $request);

        return array_column(app(MapaPoliticoController::class)->rows($request)['data'], null, 'id');
    }

    public function test_an_empty_cargo_is_no_filter_and_the_map_without_parameters_lists_the_same(): void
    {
        $sin = $this->filas($this->limitado, ['tipo' => 'lideres']);
        $vacio = $this->filas($this->limitado, ['tipo' => 'lideres', 'cargo' => '']);

        $this->assertEquals($sin, $vacio);
        $this->assertEqualsCanonicalizing([$this->f['alcaldia'], $this->f['concejo'], $this->f['lider'], $this->f['sinAnio']], array_keys($sin));
    }

    public function test_the_territory_and_the_grupo_politico_limit_what_the_link_shows(): void
    {
        $this->assertNotContains($this->f['fuera'], array_keys($this->filas($this->limitado, ['tipo' => 'lideres'])), 'outside the territory');
        $this->assertNotContains($this->f['otroGrupo'], array_keys($this->filas($this->admin, ['tipo' => 'lideres'])), 'another grupo político');
        $this->assertContains($this->f['fuera'], array_keys($this->filas($this->admin, ['tipo' => 'lideres'])), 'without territory the other municipio shows');
        $this->assertSame([$this->f['otroGrupo']], array_keys($this->filas($this->grupoY, ['tipo' => 'lideres'])), 'each grupo sees its own');
    }

    public function test_without_view_mapa_the_page_and_the_next_page_are_refused(): void
    {
        $this->actingAs($this->sinMapa)->get('/mapa-politico?cargo='.rawurlencode('Candidato Alcaldía 2027'))->assertRedirect();
        $this->actingAs($this->sinMapa)->getJson('/mapa-politico/seccion?seccion=lideres&offset=0&cargo='.rawurlencode('Candidato Alcaldía 2027'))->assertForbidden();
    }

    public function test_a_ficha_seen_only_by_alcance_politico_is_marked(): void
    {
        DB::table('lider_municipios_influencia')->insert(['id' => (string) Str::uuid(), 'lider_id' => $this->f['fuera'], 'geographic_unit_id' => $this->uno,
            'municipio_name' => 'Zzc27 Uno', 'alcance_politico' => true, 'created_at' => now(), 'updated_at' => now()]);

        $filas = $this->filas($this->limitado, ['tipo' => 'lideres', 'alcance' => 'ambos']);

        $this->assertTrue($filas[$this->f['fuera']]['por_alcance']);
        $this->assertArrayNotHasKey('por_alcance', $filas[$this->f['alcaldia']]);
    }
}
