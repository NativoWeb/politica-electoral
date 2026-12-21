<?php

namespace Tests\Feature;

use App\Http\Controllers\MapaPoliticoController;
use App\Models\Role;
use App\Models\User;
use App\Services\CachedQueries;
use App\Services\Cupos\CuposElectorales;
use App\Support\AlcancePolitico;
use App\Support\Cargos2027;
use App\Support\CurrentCampaign;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\WithCampaignColumns;
use Tests\TestCase;

// The «cupos 2027» card of the Mapa Político (MapaPoliticoController::resumen2027 -> Resumen2027 -> CuposElectorales) on SQLite, with
// invented data (prefix «Zzcu»). The page itself (the Inertia prop resumen2027, null without the 2027 filter) is in
// MapaPoliticoCuposPostgresTest, because the cargo filter of the table is PostgreSQL's.
class MapaPoliticoCuposTest extends TestCase
{
    use WithCampaignColumns;

    private const CAMPANA_Y = '9d111111-1111-4111-8111-111111111111';

    private string $p1;

    private string $p2;

    private string $a;

    private string $b;

    private string $c;

    private string $d;

    private User $admin;

    private User $limitado;

    private User $grupoY;

    protected function setUp(): void
    {
        parent::setUp();
        AlcancePolitico::olvidar();
        Cache::flush();
        $this->createSchema();
        foreach (['electoral_events' => fn (Blueprint $t) => [$t->string('name'), $t->date('election_date')->nullable()],
            'offices' => fn (Blueprint $t) => [$t->string('name')], 'corporations' => fn (Blueprint $t) => [$t->string('name')]] as $tabla => $columnas) {
            Schema::create($tabla, function (Blueprint $t) use ($columnas) {
                $t->uuid('id')->primary();
                $columnas($t);
            });
        }
        Schema::dropIfExists('contests');
        Schema::create('contests', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('electoral_event_id');
            $t->uuid('office_id')->nullable();
            $t->uuid('corporation_id')->nullable();
            $t->uuid('geographic_unit_id')->nullable();
            $t->string('name')->default('x');
            $t->integer('seats')->default(1);
        });
        $this->addCampaignColumns();
        DB::table('campaigns')->insert(['id' => self::CAMPANA_Y, 'name' => 'Independiente', 'slug' => 'independiente', 'parent_id' => null, 've_resultados_electorales' => false, 'whatsapp_enabled' => false]);

        $this->p1 = $this->unidad('province', 'Zzcu Provincia Uno');
        $this->p2 = $this->unidad('province', 'Zzcu Provincia Dos');
        $this->a = $this->unidad('municipality', 'Zzcu A', $this->p1);
        $this->b = $this->unidad('municipality', 'Zzcu B', $this->p1);
        $this->c = $this->unidad('municipality', 'Zzcu C', $this->p2);
        $this->d = $this->unidad('municipality', 'Zzcu D Sin Datos', $this->p2);

        // The most recent territorial election has the seats; an older one with other numbers must not be used.
        $viejo = $this->evento('Zzcu Elecciones territoriales 2019', '2019-10-27');
        $nuevo = $this->evento('Zzcu Elecciones territoriales 2023', '2023-10-29');
        $this->contest($viejo, 'concejo', $this->a, 15);
        foreach ([[$this->a, 18], [$this->b, 11], [$this->c, 16]] as [$mun, $seats]) {
            $this->contest($nuevo, 'concejo', $mun, $seats);
            $this->contest($nuevo, 'alcaldia', $mun, 1);
        }
        $this->contest($nuevo, 'asamblea', null, 16);

        $campo = Role::create(['code' => 'R09_CAMPO', 'name' => 'Operador', 'level' => 1]);
        $adminRole = Role::create(['code' => 'R03_ADMIN_DATOS', 'name' => 'Admin datos', 'level' => 5]);
        $this->admin = $this->user('admin', $adminRole, null);
        $this->limitado = $this->user('limitado', $campo, [$this->a]);
        $this->grupoY = $this->user('grupoy', $adminRole, null, self::CAMPANA_Y);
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

    private function unidad(string $type, string $name, ?string $parent = null): string
    {
        $id = (string) Str::uuid();
        DB::table('geographic_units')->insert(['id' => $id, 'type' => $type, 'canonical_name' => $name, 'parent_id' => $parent]);

        return $id;
    }

    private function evento(string $name, string $fecha): string
    {
        $id = (string) Str::uuid();
        DB::table('electoral_events')->insert(['id' => $id, 'name' => $name, 'election_date' => $fecha]);

        return $id;
    }

    private function contest(string $evento, string $tipo, ?string $mun, int $seats): void
    {
        $oficina = $tipo === 'alcaldia' ? $this->nombre('offices', 'Alcaldía') : null;
        $corporacion = $tipo === 'concejo' ? $this->nombre('corporations', 'Concejo') : ($tipo === 'asamblea' ? $this->nombre('corporations', 'Asamblea') : null);
        DB::table('contests')->insert(['id' => (string) Str::uuid(), 'electoral_event_id' => $evento, 'office_id' => $oficina, 'corporation_id' => $corporacion,
            'geographic_unit_id' => $mun, 'seats' => $seats]);
    }

    private function nombre(string $tabla, string $name): string
    {
        return DB::table($tabla)->where('name', $name)->value('id') ?? tap((string) Str::uuid(), fn ($id) => DB::table($tabla)->insert(['id' => $id, 'name' => $name]));
    }

    private function user(string $name, Role $role, ?array $territory, ?string $campaign = null): User
    {
        $user = User::create(['name' => $name, 'email' => "{$name}@test.local", 'password' => 'secret123', 'role_id' => $role->id,
            'territory_scope' => $territory, 'permissions' => ['view.mapa', 'view.votantes', 'write.data']]);
        if ($campaign) {
            DB::table('users')->where('id', $user->id)->update(['campaign_id' => $campaign]);
        }

        return $user->fresh();
    }

    private function fichas(int $n, string $cargo, string $mun, array $extra = [], ?string $campaign = null): array
    {
        $ids = [];
        for ($i = 0; $i < $n; $i++) {
            $ids[] = $id = (string) Str::uuid();
            DB::table('lideres')->insert(array_merge([
                'id' => $id, 'geographic_unit_id' => $mun, 'nombre' => 'Zzcu '.Str::random(8), 'cargo' => $cargo, 'tipo' => 'directorio', 'is_active' => true,
                'municipio' => DB::table('geographic_units')->where('id', $mun)->value('canonical_name'), 'nivel_confianza' => 'sin_llamar',
            ], $campaign ? ['campaign_id' => $campaign] : [], $extra));
        }

        return $ids;
    }

    // The card as the page builds it for this user and these filters.
    private function resumen(User $user, array $query = []): ?array
    {
        $request = Request::create('/mapa-politico', 'GET', $query);
        $this->actingAs($user);
        $this->app->instance('request', $request);

        return app(MapaPoliticoController::class)->resumen2027($request);
    }

    private function linea(array $resumen, string $clave): array
    {
        return collect($resumen['lineas'])->firstWhere('clave', $clave);
    }

    public function test_the_concejo_of_a_municipio_has_18_cupos_5_candidates_and_13_missing(): void
    {
        $this->fichas(5, 'Candidato Concejo 2027', $this->a);

        $r = $this->resumen($this->admin, ['municipio' => $this->a]);

        $this->assertSame(['tipo' => 'municipio', 'nombre' => 'Zzcu A'], $r['alcance']);
        $this->assertSame('Cupos provisionales según Zzcu Elecciones territoriales 2023', $r['fuente'], 'the most recent event, never the 2019 one (15 seats)');
        $this->assertEquals(['clave' => 'concejo', 'etiqueta' => 'Concejo', 'unidad' => 'candidatos', 'cupos' => 18, 'tenemos' => 5, 'faltan' => 13, 'excedido' => 0, 'sin_dato' => false, 'parcial' => false, 'sin_cupo_candidatos' => 0], $this->linea($r, 'concejo'));
        $this->assertSame(0, $r['incompletos']);
    }

    public function test_more_candidates_than_cupos_is_an_excess_not_a_negative_missing(): void
    {
        $this->fichas(20, 'Candidato Concejo 2027', $this->a);

        $linea = $this->linea($this->resumen($this->admin, ['municipio' => $this->a]), 'concejo');

        $this->assertSame([18, 20, 0, 2], [$linea['cupos'], $linea['tenemos'], $linea['faltan'], $linea['excedido']]);
    }

    public function test_a_provincia_adds_its_municipios_and_without_filters_every_municipio_the_user_sees(): void
    {
        $this->fichas(3, 'Candidato Concejo 2027', $this->a);
        $this->fichas(2, 'Candidato Concejo 2027', $this->b);
        $this->fichas(4, 'Candidato Concejo 2027', $this->c);

        $provincia = $this->resumen($this->admin, ['provincia' => 'Zzcu Provincia Uno']);
        $this->assertSame(['tipo' => 'provincia', 'nombre' => 'Zzcu Provincia Uno'], $provincia['alcance']);
        $this->assertSame([29, 5, 24], [$this->linea($provincia, 'concejo')['cupos'], $this->linea($provincia, 'concejo')['tenemos'], $this->linea($provincia, 'concejo')['faltan']]);

        $todos = $this->resumen($this->admin);
        $this->assertSame(['tipo' => 'departamento', 'nombre' => 'Santander'], $todos['alcance']);
        $concejo = $this->linea($todos, 'concejo');
        $this->assertSame([45, 9, 36], [$concejo['cupos'], $concejo['tenemos'], $concejo['faltan']], '18 + 11 + 16 cupos; the municipio without data adds none');
        $this->assertSame(1, $todos['incompletos'], 'Zzcu D has no data of cupos');
    }

    public function test_alcaldias_count_the_municipios_that_have_a_candidate(): void
    {
        $this->fichas(2, 'Candidato Alcaldía 2027', $this->a);
        $this->fichas(1, 'Candidato Alcaldía 2027', $this->b);
        $this->fichas(5, 'Candidato Alcaldía', $this->c);
        $this->fichas(1, 'Candidato Alcaldía 2026', $this->c);

        $linea = $this->linea($this->resumen($this->admin, ['provincia' => 'Zzcu Provincia Uno']), 'alcaldia');

        $this->assertSame(['municipios', 2, 2, 0, 3], [$linea['unidad'], $linea['cupos'], $linea['tenemos'], $linea['faltan'], $linea['candidatos']]);
        $todos = $this->linea($this->resumen($this->admin), 'alcaldia');
        $this->assertSame([3, 2, 1, 3], [$todos['cupos'], $todos['tenemos'], $todos['faltan'], $todos['candidatos']], 'cupos = Alcaldía contests of the source (A, B, C); C only has «sin año» and 2026: it does not count; D has no contest');
    }

    public function test_a_territory_user_only_counts_its_own_territory_and_cupos(): void
    {
        $this->fichas(2, 'Candidato Concejo 2027', $this->a);
        $this->fichas(7, 'Candidato Concejo 2027', $this->b);

        $r = $this->resumen($this->limitado);

        $this->assertSame(['tipo' => 'municipio', 'nombre' => 'Zzcu A'], $r['alcance']);
        $concejo = $this->linea($r, 'concejo');
        $this->assertSame([18, 2, 16], [$concejo['cupos'], $concejo['tenemos'], $concejo['faltan']], 'B is not theirs: neither its cupos nor its candidates');
        $this->assertSame(0, $r['incompletos']);
    }

    public function test_the_asamblea_is_always_the_department(): void
    {
        $this->fichas(3, 'Candidato Asamblea 2027', $this->a);
        $this->fichas(4, 'Candidato Asamblea 2027', $this->c);

        // A municipio or a provincia filter does not narrow it.
        foreach ([['municipio' => $this->a], ['provincia' => 'Zzcu Provincia Uno'], []] as $filtros) {
            $asamblea = $this->linea($this->resumen($this->admin, $filtros), 'asamblea');
            $this->assertSame(['departamento', 16, 7, 9, 0], [$asamblea['ambito'], $asamblea['cupos'], $asamblea['tenemos'], $asamblea['faltan'], $asamblea['excedido']], json_encode($filtros));
        }
        // A limited user: cupos 16 (the department's), tenemos what they see, but faltan and excedido are not computed (the group may have more).
        $limitado = $this->linea($this->resumen($this->limitado), 'asamblea');
        $this->assertSame([16, 3, null, null, true, false], [$limitado['cupos'], $limitado['tenemos'], $limitado['faltan'], $limitado['excedido'], $limitado['parcial'], $limitado['sin_dato']]);
        $this->assertFalse($this->linea($this->resumen($this->admin), 'asamblea')['parcial']);
    }

    public function test_the_asamblea_counts_only_fichas_of_santander_municipios(): void
    {
        $this->fichas(2, 'Candidato Asamblea 2027', $this->a);
        $this->fichas(3, 'Candidato Asamblea 2027', $this->a, ['geographic_unit_id' => null]);
        $fuera = $this->unidad('municipality', 'Zzcu Fuera', $this->unidad('department', 'Zzcu Otro Departamento'));
        $this->fichas(4, 'Candidato Asamblea 2027', $fuera);

        $this->assertSame(2, $this->linea($this->resumen($this->admin), 'asamblea')['tenemos']);
    }

    public function test_a_line_without_data_has_null_cupos_and_sin_dato_never_a_zero(): void
    {
        $this->fichas(4, 'Candidato Concejo 2027', $this->d);
        DB::table('contests')->whereNull('geographic_unit_id')->delete();

        $r = $this->resumen($this->admin, ['municipio' => $this->d]);

        $this->assertEquals(['clave' => 'concejo', 'etiqueta' => 'Concejo', 'unidad' => 'candidatos', 'cupos' => null, 'tenemos' => 4, 'faltan' => null, 'excedido' => null, 'sin_dato' => true, 'parcial' => false, 'sin_cupo_candidatos' => 0], $this->linea($r, 'concejo'));
        $this->assertNull($this->linea($r, 'alcaldia')['cupos']);
        $this->assertTrue($this->linea($r, 'alcaldia')['sin_dato']);
        $asamblea = $this->linea($r, 'asamblea');
        $this->assertSame([null, null, null, true], [$asamblea['cupos'], $asamblea['faltan'], $asamblea['excedido'], $asamblea['sin_dato']]);
        $this->assertSame(1, $r['incompletos']);
    }

    public function test_candidates_of_municipios_without_cupos_are_apart_not_in_tenemos(): void
    {
        $this->fichas(4, 'Candidato Concejo 2027', $this->a);
        $this->fichas(3, 'Candidato Concejo 2027', $this->d);
        $this->fichas(1, 'Candidato Alcaldía 2027', $this->a);
        $this->fichas(2, 'Candidato Alcaldía 2027', $this->d);

        $r = $this->resumen($this->admin, ['municipio' => $this->a]);
        $this->assertSame([18, 4, 0], [$this->linea($r, 'concejo')['cupos'], $this->linea($r, 'concejo')['tenemos'], $this->linea($r, 'concejo')['sin_cupo_candidatos']]);

        // Provincia Dos = C (16 cupos, no candidates) + D (no data, 3 candidates): the 3 are not in the numerator.
        $r = $this->resumen($this->admin, ['provincia' => 'Zzcu Provincia Dos']);
        $concejo = $this->linea($r, 'concejo');
        $this->assertSame([16, 0, 16, 3, false], [$concejo['cupos'], $concejo['tenemos'], $concejo['faltan'], $concejo['sin_cupo_candidatos'], $concejo['sin_dato']]);
        $this->assertSame(1, $r['incompletos']);
        $alcaldia = $this->linea($r, 'alcaldia');
        $this->assertSame([1, 0, 1, 2, 2], [$alcaldia['cupos'], $alcaldia['tenemos'], $alcaldia['faltan'], $alcaldia['candidatos'], $alcaldia['sin_cupo_candidatos']]);

        // Everything: 18+11+16 cupos; tenemos only A (4); D's 3 apart.
        $todos = $this->linea($this->resumen($this->admin), 'concejo');
        $this->assertSame([45, 4, 41, 3], [$todos['cupos'], $todos['tenemos'], $todos['faltan'], $todos['sin_cupo_candidatos']]);

        // A single municipio without data keeps sin_dato with tenemos = its candidates, nothing apart.
        $solo = $this->linea($this->resumen($this->admin, ['municipio' => $this->d]), 'concejo');
        $this->assertSame([null, 3, null, 0, true], [$solo['cupos'], $solo['tenemos'], $solo['faltan'], $solo['sin_cupo_candidatos'], $solo['sin_dato']]);
        $soloAlcaldia = $this->linea($this->resumen($this->admin, ['municipio' => $this->d]), 'alcaldia');
        $this->assertSame([null, 1, true, 0], [$soloAlcaldia['cupos'], $soloAlcaldia['tenemos'], $soloAlcaldia['sin_dato'], $soloAlcaldia['sin_cupo_candidatos']]);
    }

    public function test_a_non_string_campana_or_cargo_is_no_filter(): void
    {
        $this->actingAs($this->admin);
        $this->assertNull(app(CurrentCampaign::class)->filterId(['x']));
        $controller = app(MapaPoliticoController::class);
        $parse = new \ReflectionMethod($controller, 'parseCargos');
        $this->assertSame([], $parse->invoke($controller, ['x']));
        $this->assertSame(['a', 'b'], $parse->invoke($controller, 'a, b'));
        $this->assertSame([], $parse->invoke($controller, null));
    }

    public function test_outside_santander_there_is_no_card(): void
    {
        $dep = $this->unidad('department', 'Zzcu Otro Dep');
        $fuera = $this->unidad('municipality', 'Zzcu Fuera Mun', $dep);
        $this->fichas(1, 'Candidato Concejo 2027', $fuera);
        Cache::flush();

        $this->assertNull($this->resumen($this->admin, ['municipio' => $fuera]));
        $this->assertNull($this->resumen($this->admin, ['provincia' => CachedQueries::FUERA_DE_SANTANDER]));
        $this->assertSame('departamento', $this->resumen($this->admin)['alcance']['tipo']);
    }

    public function test_a_partial_event_loaded_later_does_not_replace_the_complete_one(): void
    {
        $parcial = $this->evento('Zzcu Elecciones parciales 2025', '2025-03-01');
        $this->contest($parcial, 'concejo', $this->a, 3);

        $cupos = app(CuposElectorales::class)->cupos();

        $this->assertSame(18, $cupos['concejo'][$this->a]);
        $this->assertSame('Cupos provisionales según Zzcu Elecciones territoriales 2023', $cupos['fuente']);
    }

    public function test_edil_and_directorio_have_no_cupos(): void
    {
        $this->fichas(2, 'Candidato Edil 2027', $this->a);
        $this->fichas(3, 'Candidato Directorio 2027', $this->b);

        $r = $this->resumen($this->admin);

        $this->assertEquals(['clave' => 'edil', 'etiqueta' => 'Edil', 'unidad' => 'candidatos', 'cupos' => null, 'tenemos' => 2, 'faltan' => null, 'excedido' => 0, 'sin_dato' => false, 'parcial' => false], $this->linea($r, 'edil'));
        $this->assertEquals(['clave' => 'directorio', 'etiqueta' => 'Directorio', 'unidad' => 'candidatos', 'cupos' => null, 'tenemos' => 3, 'faltan' => null, 'excedido' => 0, 'sin_dato' => false, 'parcial' => false], $this->linea($r, 'directorio'));
        $this->assertSame(['alcaldia', 'concejo', 'asamblea', 'edil', 'directorio'], array_column($r['lineas'], 'clave'));
    }

    public function test_who_counts_as_ours(): void
    {
        $cargo = 'Candidato Concejo 2027';
        $this->fichas(1, $cargo, $this->a);
        $this->fichas(1, 'Líder, '.$cargo.', Exalcalde', $this->a);
        $this->fichas(1, 'candidato concejo 2027', $this->a);
        $this->fichas(1, 'Líder', $this->a);
        $this->fichas(1, $cargo, $this->a, ['is_active' => false]);
        $this->fichas(1, $cargo, $this->a, ['fallecido' => true]);
        $this->fichas(4, $cargo, $this->a, [], self::CAMPANA_Y);
        // A ficha with the cargo twice counts once.
        $this->fichas(1, $cargo.', '.$cargo, $this->a);

        $this->assertSame(4, $this->linea($this->resumen($this->admin, ['municipio' => $this->a]), 'concejo')['tenemos'], 'compound and lower case count; inactive, deceased, other cargo and other grupo do not');
        $this->assertSame(4, $this->linea($this->resumen($this->grupoY, ['municipio' => $this->a]), 'concejo')['tenemos'], 'the other grupo counts only its own');
    }

    public function test_a_search_a_party_or_the_estado_do_not_change_the_comparison(): void
    {
        $this->fichas(5, 'Candidato Concejo 2027', $this->a, ['partido' => 'Zzcu Verde']);
        $base = $this->resumen($this->admin, ['municipio' => $this->a]);

        $this->assertSame($base, $this->resumen($this->admin, ['municipio' => $this->a, 'search' => 'nadie se llama asi', 'partido' => 'Otro', 'estado' => 'inactivos']));
    }

    public function test_a_ficha_seen_only_by_alcance_politico_is_not_ours(): void
    {
        [$visitante] = $this->fichas(1, 'Candidato Concejo 2027', $this->b);
        $this->fichas(1, 'Candidato Concejo 2027', $this->a);
        DB::table('lider_municipios_influencia')->insert(['id' => (string) Str::uuid(), 'lider_id' => $visitante, 'geographic_unit_id' => $this->a,
            'municipio_name' => 'Zzcu A', 'alcance_politico' => true, 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame(1, $this->linea($this->resumen($this->limitado, ['alcance' => 'ambos']), 'concejo')['tenemos']);
        // At its origin it counts (B), at A it does not.
        $this->assertSame(1, $this->linea($this->resumen($this->admin, ['municipio' => $this->b]), 'concejo')['tenemos']);
        $this->assertSame(1, $this->linea($this->resumen($this->admin, ['municipio' => $this->a]), 'concejo')['tenemos']);
    }

    public function test_the_source_of_the_cupos_is_one_class(): void
    {
        $cupos = app(CuposElectorales::class)->cupos();

        $this->assertSame([$this->a => 18, $this->b => 11, $this->c => 16], $cupos['concejo']);
        $this->assertSame([$this->a => 1, $this->b => 1, $this->c => 1], $cupos['alcaldia']);
        $this->assertSame(16, $cupos['asamblea']);
        $this->assertSame('Cupos provisionales según Zzcu Elecciones territoriales 2023', $cupos['fuente']);
        $this->assertTrue($cupos['provisional']);
        DB::table('electoral_events')->delete();
        DB::table('contests')->delete();
        $this->assertSame(['fuente' => 'Cupos provisionales según el último evento electoral territorial con datos', 'concejo' => [], 'alcaldia' => [], 'asamblea' => null, 'provisional' => true, 'periodo' => null], app(CuposElectorales::class)->cupos());
    }

    public function test_the_five_cargos_are_the_ones_of_the_catalog_and_of_the_frontend(): void
    {
        $semilla = file_get_contents(database_path('seeders/CargoCategorySeeder.php'));
        preg_match_all("/'name' => '(Candidato [^']+ 2027)'/", $semilla, $m);
        $this->assertEqualsCanonicalizing($m[1], array_values(Cargos2027::LISTA), 'CargoCategorySeeder');

        $js = file_get_contents(resource_path('js/lib/vista2027.js'));
        preg_match_all("/'(Candidato [^']+ 2027)'/", $js, $j);
        $this->assertEqualsCanonicalizing($j[1], array_values(Cargos2027::LISTA), 'vista2027.js');
    }

    public function test_the_2027_view_is_only_a_filter_made_of_2027_cargos(): void
    {
        $this->assertTrue(Cargos2027::esVista(['Candidato Alcaldía 2027']));
        $this->assertTrue(Cargos2027::esVista(['candidato alcaldia 2027', ' CANDIDATO EDIL 2027 ', 'Candidato Directorio 2027']));
        $this->assertFalse(Cargos2027::esVista([]));
        $this->assertFalse(Cargos2027::esVista(['']));
        $this->assertFalse(Cargos2027::esVista(['Líder']));
        $this->assertFalse(Cargos2027::esVista(['Candidato Alcaldía 2027', 'Líder']));
        $this->assertFalse(Cargos2027::esVista(['Candidato Alcaldía']));
        $this->assertFalse(Cargos2027::esVista(['Candidato Alcaldía 2026']));
    }
}
