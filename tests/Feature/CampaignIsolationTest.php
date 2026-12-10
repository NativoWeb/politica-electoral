<?php

namespace Tests\Feature;

use App\Actions\Votantes\AddNexo;
use App\Exports\GenericExport;
use App\Models\Campaign;
use App\Models\Role;
use App\Models\User;
use App\Services\Configuracion\AjusteStore;
use App\Services\Reportes\DescargaGuard;
use App\Support\CurrentCampaign;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Maatwebsite\Excel\Facades\Excel;
use Mockery;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

// Multi-campaign step 2: campaign CD (root) with subcampaign X, and an independent root campaign Y.
// A user sees their campaign and its subcampaigns, edits only their own, and gets a 404 for the rest.
// Built on SQLite like TerritoryScopeTest; the ILIKE paths live in CampaignIsolationPostgresTest.
class CampaignIsolationTest extends TestCase
{
    private string $mun;

    private string $campX;

    private string $campY;

    private string $liderA;

    private string $liderB;

    private string $liderC;

    private User $userCd;

    private User $userX;

    private User $userY;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->createSchema();
        $this->seedScenario();
    }

    private function createSchema(): void
    {
        Schema::create('campaigns', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('slug')->unique();
            $t->uuid('parent_id')->nullable();
            $t->uuid('candidate_person_id')->nullable();
            $t->boolean('whatsapp_enabled')->default(false);
            $t->boolean('ve_resultados_electorales')->default(false);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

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
            $t->uuid('campaign_id')->default(Campaign::DEFAULT_ID);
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
            $t->uuid('campaign_id')->default(Campaign::DEFAULT_ID);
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
        DB::statement("CREATE UNIQUE INDEX lideres_campaign_id_cedula_unique ON lideres (campaign_id, cedula) WHERE cedula IS NOT NULL AND cedula <> ''");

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
            $t->uuid('campaign_id')->default(Campaign::DEFAULT_ID);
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
        });

        Schema::create('offices', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name');
        });

        Schema::create('corporations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name');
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

        Schema::create('candidacy_endorsements', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('candidacy_id');
            $t->uuid('organization_id');
            $t->boolean('is_primary')->default(true);
            $t->string('endorsement_type')->nullable();
            $t->timestamps();
        });

        Schema::create('electoral_results', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('candidacy_id')->nullable();
            $t->uuid('contest_id')->nullable();
            $t->uuid('organization_id')->nullable();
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
        Schema::create('cargo_categories', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->integer('display_order')->default(0);
            $t->boolean('is_highlighted')->default(false);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
    }

    private function seedScenario(): void
    {
        DB::table('campaigns')->insert([
            ['id' => Campaign::DEFAULT_ID, 'name' => 'Centro Democrático', 'slug' => 'centro-democratico', 'parent_id' => null],
            ['id' => $this->campX = (string) Str::uuid(), 'name' => 'Alejandro', 'slug' => 'alejandro', 'parent_id' => Campaign::DEFAULT_ID],
            ['id' => $this->campY = (string) Str::uuid(), 'name' => 'Otra', 'slug' => 'otra', 'parent_id' => null],
        ]);
        DB::table('campaigns')->where('id', Campaign::DEFAULT_ID)->update(['ve_resultados_electorales' => true]);

        $provincia = $this->geo('province', 'Soto');
        $this->mun = $this->geo('municipality', 'Girón', $provincia);

        $this->liderA = $this->lider(Campaign::DEFAULT_ID, 'Ana Campaña CD', '111');
        $this->liderB = $this->lider($this->campX, 'Beto Campaña X', '222');
        $this->liderC = $this->lider($this->campY, 'Ceci Campaña Y', '333');

        $role = Role::create(['code' => 'R02_ADMIN_FUNCIONAL', 'name' => 'Admin funcional', 'level' => 9]);
        $this->userCd = $this->user('cd', Campaign::DEFAULT_ID, $role->id);
        $this->userX = $this->user('x', $this->campX, $role->id);
        $this->userY = $this->user('y', $this->campY, $role->id);
    }

    private function user(string $key, string $campaignId, string $roleId): User
    {
        $user = User::create([
            'name' => "Usuario {$key}", 'email' => "{$key}@test.local", 'password' => 'secret123', 'role_id' => $roleId,
            'permissions' => ['view.mapa', 'view.votantes', 'write.data'],
        ]);
        // campaign_id is never mass-assignable.
        $user->forceFill(['campaign_id' => $campaignId])->save();

        return $user;
    }

    private function geo(string $type, string $name, ?string $parent = null): string
    {
        $id = (string) Str::uuid();
        DB::table('geographic_units')->insert(['id' => $id, 'type' => $type, 'canonical_name' => $name, 'parent_id' => $parent]);

        return $id;
    }

    private function lider(string $campaignId, string $nombre, ?string $cedula, array $extra = []): string
    {
        $id = (string) Str::uuid();
        DB::table('lideres')->insert(array_merge([
            'id' => $id, 'campaign_id' => $campaignId, 'geographic_unit_id' => $this->mun, 'nombre' => $nombre,
            'cedula' => $cedula, 'municipio' => 'Girón', 'telefono' => '300'.$cedula, 'cargo' => 'Líder',
            'tipo' => 'directorio', 'is_active' => true, 'nivel_confianza' => 'sin_llamar', 'observacion' => "Nota de {$nombre}",
            'barrio' => "Barrio {$nombre}",
        ], $extra));

        return $id;
    }

    private function nexo(string $campaignId, string $personId, string $nombre): string
    {
        $id = (string) Str::uuid();
        DB::table('nexos_familiares')->insert(['id' => $id, 'campaign_id' => $campaignId, 'person_id' => $personId, 'nombre' => $nombre]);

        return $id;
    }

    private function snapshot(string $liderId): array
    {
        return (array) DB::table('lideres')->where('id', $liderId)->first();
    }

    // Every endpoint that touches a single lider, as [method, uri, payload].
    private function writeEndpoints(string $id, string $otherId): array
    {
        return [
            ['putJson', "/votantes/{$id}", ['nombre' => 'Hackeado', 'telefono' => '999']],
            ['deleteJson', "/votantes/{$id}", []],
            ['postJson', "/mapa-politico/persona/{$id}/unificar", ['duplicado_id' => $otherId]],
            ['postJson', "/mapa-politico/persona/{$id}/nexos", ['nombre' => 'Intruso', 'parentesco' => 'Primo']],
            ['postJson', "/mapa-politico/persona/{$id}/add-referido", ['lider_id' => $otherId]],
            ['postJson', "/mapa-politico/persona/{$id}/toggle", []],
            ['putJson', "/mapa-politico/persona/{$id}", ['telefono' => '999', 'observacion' => 'Hackeado']],
            ['deleteJson', "/mapa-politico/persona/{$id}", []],
            ['postJson', "/votantes/{$id}/contactos", ['tipo' => 'celular', 'valor' => '1']],
            ['postJson', "/votantes/{$id}/info-politica", ['cargo_politico' => 'X']],
            ['postJson', "/mapa-politico/persona/{$id}/municipios-influencia", ['geographic_unit_id' => $this->mun]],
        ];
    }

    private function assertWritesRejected(User $user, string $id, string $otherId, int $status): void
    {
        $before = $this->snapshot($id);
        $otherBefore = $this->snapshot($otherId);
        $contactos = DB::table('lider_contactos')->count();
        $nexos = DB::table('nexos_familiares')->count();
        $info = DB::table('lider_info_politica')->count();
        $influencia = DB::table('lider_municipios_influencia')->count();

        foreach ($this->writeEndpoints($id, $otherId) as [$method, $uri, $payload]) {
            $this->actingAs($user)->{$method}($uri, $payload)->assertStatus($status);
        }

        $this->assertSame($before, $this->snapshot($id));
        $this->assertSame($otherBefore, $this->snapshot($otherId));
        $this->assertSame($contactos, DB::table('lider_contactos')->count());
        $this->assertSame($nexos, DB::table('nexos_familiares')->count());
        $this->assertSame($info, DB::table('lider_info_politica')->count());
        $this->assertSame($influencia, DB::table('lider_municipios_influencia')->count());
    }

    // Child records of a lider, reached by their own id.
    private function assertChildWritesRejected(User $user, string $liderId, int $status): void
    {
        $contacto = (string) Str::uuid();
        DB::table('lider_contactos')->insert(['id' => $contacto, 'lider_id' => $liderId, 'tipo' => 'celular', 'valor' => 'original']);
        $info = (string) Str::uuid();
        DB::table('lider_info_politica')->insert(['id' => $info, 'lider_id' => $liderId, 'cargo_politico' => 'original']);
        $campaign = DB::table('lideres')->where('id', $liderId)->value('campaign_id');
        $nexo = $this->nexo($campaign, $liderId, 'original');
        $influencia = (string) Str::uuid();
        DB::table('lider_municipios_influencia')->insert(['id' => $influencia, 'lider_id' => $liderId, 'geographic_unit_id' => $this->mun]);

        $this->actingAs($user)->putJson("/votantes/contactos/{$contacto}", ['valor' => 'cambiado'])->assertStatus($status);
        $this->actingAs($user)->deleteJson("/votantes/contactos/{$contacto}")->assertStatus($status);
        $this->actingAs($user)->putJson("/votantes/info-politica/{$info}", ['cargo_politico' => 'cambiado'])->assertStatus($status);
        $this->actingAs($user)->deleteJson("/votantes/info-politica/{$info}")->assertStatus($status);
        $this->actingAs($user)->putJson("/mapa-politico/nexos/{$nexo}", ['nombre' => 'cambiado'])->assertStatus($status);
        $this->actingAs($user)->deleteJson("/mapa-politico/nexos/{$nexo}")->assertStatus($status);
        $this->actingAs($user)->deleteJson("/mapa-politico/persona/{$liderId}/municipios-influencia/{$influencia}")->assertStatus($status);

        $this->assertDatabaseHas('lider_contactos', ['id' => $contacto, 'valor' => 'original']);
        $this->assertDatabaseHas('lider_info_politica', ['id' => $info, 'cargo_politico' => 'original']);
        $this->assertDatabaseHas('nexos_familiares', ['id' => $nexo, 'nombre' => 'original']);
        $this->assertDatabaseHas('lider_municipios_influencia', ['id' => $influencia]);
    }

    // --- 1. A campaign the user cannot see: 404 everywhere, nothing changes ---

    public function test_subcampaign_user_gets_404_reading_a_lider_of_the_parent_campaign(): void
    {
        $this->actingAs($this->userX)->getJson("/votantes/{$this->liderA}")->assertNotFound();
        $this->actingAs($this->userX)->getJson("/mapa-politico/persona/{$this->liderA}")->assertNotFound();
        $this->actingAs($this->userX)->getJson("/votantes/{$this->liderA}/referidos")->assertNotFound();
        $this->actingAs($this->userX)->getJson("/mapa-politico/persona/{$this->liderA}/posibles-duplicados")->assertNotFound();
    }

    public function test_subcampaign_user_gets_404_writing_a_lider_of_the_parent_campaign(): void
    {
        $this->assertWritesRejected($this->userX, $this->liderA, $this->liderB, 404);
        $this->assertChildWritesRejected($this->userX, $this->liderA, 404);
    }

    public function test_a_missing_lider_and_an_invisible_one_answer_the_same(): void
    {
        $missing = (string) Str::uuid();

        $this->actingAs($this->userX)->getJson("/votantes/{$missing}/referidos")->assertNotFound();
        $this->actingAs($this->userX)->getJson("/mapa-politico/persona/{$missing}/posibles-duplicados")->assertNotFound();
        $this->actingAs($this->userX)->getJson("/votantes/{$missing}")->assertNotFound();
    }

    // AddNexo refuses an invisible lider by itself too (any caller that skips authorizeFor), like a missing id.
    public function test_a_nexo_never_points_to_a_lider_of_an_invisible_campaign(): void
    {
        $nexos = DB::table('nexos_familiares')->count();
        $missing = (string) Str::uuid();

        $invisible = $this->actingAs($this->userX)->postJson("/mapa-politico/persona/{$this->liderA}/nexos", ['nombre' => 'Intruso']);
        $absent = $this->actingAs($this->userX)->postJson("/mapa-politico/persona/{$missing}/nexos", ['nombre' => 'Intruso']);
        $invisible->assertNotFound();
        $this->assertSame($absent->status(), $invisible->status());
        $this->assertSame($absent->json(), $invisible->json());

        $this->actingAs($this->userX);
        try {
            app(AddNexo::class)->handle($this->liderA, ['nombre' => 'Por la acción']);
            $this->fail('AddNexo::handle() accepted a lider of an invisible campaign.');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }
        $this->assertSame($nexos, DB::table('nexos_familiares')->count());

        // The visible ones keep working: own campaign and, for the parent campaign's user, the subcampaign's lider.
        app(AddNexo::class)->handle($this->liderB, ['nombre' => 'Hermana por la acción']);
        $this->assertDatabaseHas('nexos_familiares', ['person_id' => $this->liderB, 'nombre' => 'Hermana por la acción', 'campaign_id' => $this->campX]);
    }

    public function test_removing_a_referido_across_campaigns_is_404(): void
    {
        DB::table('lideres')->where('id', $this->liderB)->update(['referente_documento' => '111']);

        $this->actingAs($this->userX)->deleteJson("/mapa-politico/persona/{$this->liderA}/referido/{$this->liderB}")->assertNotFound();

        $this->assertSame('111', DB::table('lideres')->where('id', $this->liderB)->value('referente_documento'));
    }

    // --- 2. A subcampaign is visible to the parent's users, but read-only ---

    public function test_parent_campaign_user_can_read_a_subcampaign_lider(): void
    {
        $this->actingAs($this->userCd)->getJson("/votantes/{$this->liderB}")
            ->assertOk()->assertJsonPath('data.id', $this->liderB);
        $this->actingAs($this->userCd)->getJson("/mapa-politico/persona/{$this->liderB}")
            ->assertOk()->assertJsonPath('id', $this->liderB);
        $this->actingAs($this->userCd)->getJson("/votantes/{$this->liderB}/referidos")->assertOk();
    }

    public function test_parent_campaign_user_cannot_write_a_subcampaign_lider(): void
    {
        $other = $this->lider($this->campX, 'Beto Duplicado X', null);

        $this->assertWritesRejected($this->userCd, $this->liderB, $other, 403);
        $this->assertChildWritesRejected($this->userCd, $this->liderB, 403);
    }

    public function test_parent_campaign_user_gets_404_on_an_independent_campaign(): void
    {
        $this->actingAs($this->userCd)->getJson("/votantes/{$this->liderC}")->assertNotFound();
        $this->actingAs($this->userCd)->getJson("/mapa-politico/persona/{$this->liderC}")->assertNotFound();
        $this->assertWritesRejected($this->userCd, $this->liderC, $this->liderA, 404);
        $this->assertChildWritesRejected($this->userCd, $this->liderC, 404);
    }

    public function test_own_campaign_writes_keep_working(): void
    {
        $this->actingAs($this->userX)->putJson("/votantes/{$this->liderB}", ['telefono' => '3115550000'])->assertOk();
        $this->actingAs($this->userX)->postJson("/votantes/{$this->liderB}/contactos", ['tipo' => 'celular', 'valor' => '1'])->assertCreated();
        $this->actingAs($this->userX)->postJson("/mapa-politico/persona/{$this->liderB}/nexos", ['nombre' => 'Hermana de Beto'])->assertOk();
        $this->actingAs($this->userCd)->putJson("/votantes/{$this->liderA}", ['telefono' => '3001112233'])->assertOk();

        $this->assertDatabaseHas('lideres', ['id' => $this->liderB, 'telefono' => '3115550000']);
        $this->assertDatabaseHas('lideres', ['id' => $this->liderA, 'telefono' => '3001112233']);
        $this->assertDatabaseHas('nexos_familiares', ['person_id' => $this->liderB, 'nombre' => 'Hermana de Beto', 'campaign_id' => $this->campX]);
    }

    // --- 3. Listings and counters ---

    public function test_votantes_listing_and_counters_follow_campaign_visibility(): void
    {
        $this->actingAs($this->userX)->get('/votantes')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Votantes')
                ->has('votantes.data', 1)
                ->where('votantes.data.0.id', $this->liderB)
                ->where('counters.total', 1));

        $this->actingAs($this->userCd)->get('/votantes')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('votantes.data', 2)
                ->where('votantes.data', fn ($rows) => collect($rows)->pluck('id')->sort()->values()->all()
                    === collect([$this->liderA, $this->liderB])->sort()->values()->all())
                ->where('counters.total', 2));

        $this->actingAs($this->userY)->get('/votantes')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->has('votantes.data', 1)->where('votantes.data.0.id', $this->liderC));
    }

    public function test_referidos_never_cross_campaigns(): void
    {
        // Same referente cédula in two campaigns: each lider only counts its own campaign's referidos.
        $this->lider($this->campX, 'Referida en X', '444', ['referente_documento' => '111']);
        $this->lider(Campaign::DEFAULT_ID, 'Referida en CD', '555', ['referente_documento' => '111']);
        $clonA = $this->lider($this->campX, 'Ana en X', '111');

        $this->actingAs($this->userCd)->getJson("/votantes/{$this->liderA}/referidos")
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.nombre', 'Referida en CD');
        $this->actingAs($this->userX)->getJson("/votantes/{$clonA}/referidos")
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.nombre', 'Referida en X');

        $this->actingAs($this->userCd)->get('/votantes')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('counters.con_referidos', 2)
                ->where('votantes.data', fn ($rows) => collect($rows)->firstWhere('id', $this->liderA)['referidos_count'] === 1
                    && collect($rows)->firstWhere('id', $clonA)['referidos_count'] === 1));
    }

    public function test_mapa_politico_lideres_follow_campaign_visibility(): void
    {
        $names = fn (User $user) => $this->actingAs($user)->get('/mapa-politico?tipo=lideres')->assertOk()
            ->viewData('page')['props']['data'];

        $x = collect($names($this->userX))->pluck('nombre')->all();
        $cd = collect($names($this->userCd))->pluck('nombre')->sort()->values()->all();

        $this->assertSame(['Beto Campaña X'], $x);
        $this->assertSame(['Ana Campaña CD', 'Beto Campaña X'], $cd);

        $this->actingAs($this->userX)->get('/mapa-politico?tipo=lideres')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('sectionCounts', ['Líderes' => 1])
                ->where('barrios', ['Barrio Beto Campaña X']));
    }

    public function test_cargo_options_list_each_cargo_once_whatever_its_spelling(): void
    {
        DB::table('cargo_categories')->insert(['id' => (string) Str::uuid(), 'name' => 'Líder']);
        $this->lider($this->campX, 'Dora Sin Tilde', '444', ['cargo' => 'Lider']);
        $this->lider($this->campX, 'Eva Minuscula', '555', ['cargo' => 'concejal']);

        $cargos = $this->actingAs($this->userCd)->get('/mapa-politico?tipo=lideres')->assertOk()
            ->viewData('page')['props']['cargosPorTipo'];

        foreach (['lideres', 'todos'] as $tipo) {
            $lider = array_values(array_filter($cargos[$tipo], fn ($c) => mb_strtolower(Str::ascii($c)) === 'lider'));
            $this->assertSame(['Líder'], $lider, $tipo);
        }
        $concejal = array_values(array_filter($cargos['todos'], fn ($c) => mb_strtolower($c) === 'concejal'));
        $this->assertSame(['Concejal'], $concejal);
    }

    public function test_lideres_page_follows_campaign_visibility(): void
    {
        $this->actingAs($this->userX)->get("/lideres/{$this->mun}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Lideres')
                ->has('lideres', 1)
                ->where('lideres.0.id', $this->liderB)
                ->where('totalLideres', 1)
                ->where('statsByCargo.0.total', 1));

        $this->actingAs($this->userCd)->get("/lideres/{$this->mun}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('lideres', 2)
                ->where('totalLideres', 2));
    }

    // --- 3b. Campaign labels and filter for the frontend (step 4) ---

    public function test_visible_campaigns_are_shared_only_when_there_is_more_than_one(): void
    {
        $this->actingAs($this->userCd)->get('/votantes')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('visibleCampaigns', [
                    ['id' => Campaign::DEFAULT_ID, 'name' => 'Centro Democrático'],
                    ['id' => $this->campX, 'name' => 'Alejandro'],
                ])
                ->where('auth.user.campaign.id', Campaign::DEFAULT_ID)
                ->where('auth.user.campaign.is_subcampaign', false));

        $this->actingAs($this->userX)->get('/votantes')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('visibleCampaigns', [])
                ->where('auth.user.campaign.name', 'Alejandro')
                ->where('auth.user.campaign.is_subcampaign', true)
                ->where('auth.user.canEditElectoral', false));

        $this->actingAs($this->userY)->get('/votantes')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('visibleCampaigns', []));
    }

    public function test_listings_and_the_ficha_carry_the_campaign_of_each_lider(): void
    {
        $rows = $this->actingAs($this->userCd)->get('/mapa-politico?tipo=lideres')->assertOk()
            ->viewData('page')['props']['data'];
        $this->assertEqualsCanonicalizing(
            [$this->liderA => Campaign::DEFAULT_ID, $this->liderB => $this->campX],
            collect($rows)->mapWithKeys(fn ($r) => [$r['id'] => $r['campaign_id']])->all(),
        );

        $this->actingAs($this->userCd)->get('/votantes')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('votantes.data', fn ($data) => collect($data)->firstWhere('id', $this->liderB)['campaign_id'] === $this->campX));

        $this->actingAs($this->userCd)->getJson("/mapa-politico/persona/{$this->liderB}")
            ->assertOk()->assertJsonPath('campaign_id', $this->campX);
        $this->actingAs($this->userCd)->getJson("/votantes/{$this->liderB}")
            ->assertOk()->assertJsonPath('data.campaign_id', $this->campX);
    }

    public function test_mapa_politico_campaign_filter_works_inside_the_visible_campaigns(): void
    {
        $this->candidateNamedLikeC();
        $names = fn (User $user, string $query) => collect($this->actingAs($user)->get("/mapa-politico?tipo=alcaldia,lideres&municipio={$this->mun}{$query}")
            ->assertOk()->viewData('page')['props']['data'])->pluck('nombre')->sort()->values()->all();

        // Without the filter the shared electoral candidate is listed with the visible lideres.
        $this->assertSame(['Ana Campaña CD', 'Beto Campaña X', 'Ceci Campaña Y'], $names($this->userCd, ''));

        // A visible campaign: only its lideres, no shared electoral rows.
        $this->assertSame(['Beto Campaña X'], $names($this->userCd, "&campana={$this->campX}"));
        $this->assertSame(['Ana Campaña CD'], $names($this->userCd, '&campana='.Campaign::DEFAULT_ID));
        $this->actingAs($this->userCd)->get("/mapa-politico?tipo=lideres&campana={$this->campX}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('filters.campana', $this->campX));

        // A campaign the user cannot see (or garbage) is ignored, never a way in.
        $this->assertSame(['Ana Campaña CD', 'Beto Campaña X', 'Ceci Campaña Y'], $names($this->userCd, "&campana={$this->campY}"));
        $this->assertSame(['Ana Campaña CD', 'Beto Campaña X', 'Ceci Campaña Y'], $names($this->userCd, '&campana=no-es-uuid'));
        // X does not see the electoral results (ve_resultados_electorales off): only its own lideres, never the candidate.
        $this->assertSame(['Beto Campaña X'], $names($this->userX, '&campana='.Campaign::DEFAULT_ID));
        $this->actingAs($this->userCd)->get("/mapa-politico?tipo=lideres&campana={$this->campY}")
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('filters.campana'));
    }

    public function test_votantes_campaign_filter_works_inside_the_visible_campaigns(): void
    {
        $this->actingAs($this->userCd)->get("/votantes?campana={$this->campX}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('votantes.data', 1)
                ->where('votantes.data.0.id', $this->liderB)
                ->where('counters.total', 1)
                ->where('filters.campana', $this->campX));

        $this->actingAs($this->userCd)->get("/votantes?campana={$this->campY}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('votantes.data', 2)
                ->where('counters.total', 2)
                ->missing('filters.campana'));

        $this->actingAs($this->userX)->get('/votantes?campana='.Campaign::DEFAULT_ID)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('votantes.data', 1)
                ->where('votantes.data.0.id', $this->liderB));
    }

    public function test_votantes_export_follows_campaign_visibility_and_the_campaign_filter(): void
    {
        $names = function (User $user, string $query = '') {
            Excel::fake();
            $this->actingAs($user)->get("/exportar/excel?source=votantes&title=Votantes{$query}")->assertOk();
            $exported = null;
            Excel::assertDownloaded('Votantes.xlsx', function (GenericExport $export) use (&$exported) {
                $exported = $export->array();

                return true;
            });

            return array_column($exported, 0);
        };

        $this->assertSame(['Ana Campaña CD', 'Beto Campaña X'], $names($this->userCd));
        $this->assertSame(['Beto Campaña X'], $names($this->userCd, "&campana={$this->campX}"));
        // Not visible: ignored, never a way into another campaign.
        $this->assertSame(['Ana Campaña CD', 'Beto Campaña X'], $names($this->userCd, "&campana={$this->campY}"));
        $this->assertSame(['Beto Campaña X'], $names($this->userX, '&campana='.Campaign::DEFAULT_ID));
        $this->assertSame(['Ceci Campaña Y'], $names($this->userY));

        $captured = null;
        $pdf = Mockery::mock(\Barryvdh\DomPDF\PDF::class);
        $pdf->shouldReceive('setPaper')->andReturnSelf();
        $pdf->shouldReceive('setOption')->andReturnSelf();
        $pdf->shouldReceive('download')->andReturn(response('pdf'));
        Pdf::shouldReceive('loadView')->andReturnUsing(function ($view, $data) use (&$captured, $pdf) {
            $captured = $data['data'];

            return $pdf;
        });
        $this->actingAs($this->userX)->get('/exportar/pdf?source=votantes')->assertOk();
        $this->assertSame(['Beto Campaña X'], array_column($captured, 'nombre'));
    }

    public function test_a_leftover_campaign_filter_is_ignored_with_a_single_visible_campaign(): void
    {
        // X sees only its own campaign: there is no filter on screen, so ?campana= must not narrow anything.
        $this->actingAs($this->userX)->get("/votantes?campana={$this->campX}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('votantes.data', 1)
                ->missing('filters.campana'));
        $this->actingAs($this->userX)->get("/mapa-politico?tipo=lideres&campana={$this->campX}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('data', 1)
                ->missing('filters.campana'));
        $this->actingAs($this->userY)->get("/votantes?campana={$this->campY}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('filters.campana'));
    }

    public function test_namesake_lideres_of_different_campaigns_stay_in_separate_rows(): void
    {
        $twin = $this->lider($this->campX, 'Ana Campaña CD', '777');

        $rows = collect($this->actingAs($this->userCd)->get('/mapa-politico?tipo=lideres')->assertOk()
            ->viewData('page')['props']['data'])->where('nombre', 'Ana Campaña CD');

        $this->assertCount(2, $rows);
        $this->assertEqualsCanonicalizing(
            [$this->liderA => Campaign::DEFAULT_ID, $twin => $this->campX],
            $rows->mapWithKeys(fn ($r) => [$r['id'] => $r['campaign_id']])->all(),
        );
    }

    public function test_a_shared_electoral_row_still_merges_with_the_own_campaign_lider(): void
    {
        $this->candidateNamedLike('Ana Campaña CD');
        $this->lider($this->campX, 'Ana Campaña CD', '777');

        $rows = collect($this->actingAs($this->userCd)->get("/mapa-politico?tipo=alcaldia,lideres&municipio={$this->mun}")->assertOk()
            ->viewData('page')['props']['data'])->where('nombre', 'Ana Campaña CD')->values();

        $this->assertCount(2, $rows);
        $merged = $rows->firstWhere('campaign_id', Campaign::DEFAULT_ID);
        $this->assertStringContainsString('Alcaldía', $merged['tipo_registro']);
        $this->assertStringContainsString('Líderes', $merged['tipo_registro']);
        $this->assertSame('Líderes', $rows->firstWhere('campaign_id', $this->campX)['tipo_registro']);
    }

    // A Cámara candidate of the whole department, with votes in the municipio.
    private function camaraCandidateNamedLike(string $name): string
    {
        $dept = $this->geo('department', 'Santander');
        DB::table('geographic_units')->where('id', DB::table('geographic_units')->where('id', $this->mun)->value('parent_id'))
            ->update(['parent_id' => $dept]);
        $corp = DB::table('corporations')->where('name', 'Cámara de Representantes')->value('id');
        if (! $corp) {
            $corp = (string) Str::uuid();
            DB::table('corporations')->insert(['id' => $corp, 'name' => 'Cámara de Representantes']);
        }
        $contest = (string) Str::uuid();
        DB::table('contests')->insert(['id' => $contest, 'geographic_unit_id' => $dept, 'corporation_id' => $corp]);
        $person = (string) Str::uuid();
        DB::table('persons')->insert(['id' => $person, 'full_name' => $name]);
        $candidacy = (string) Str::uuid();
        DB::table('candidacies')->insert(['id' => $candidacy, 'person_id' => $person, 'contest_id' => $contest]);
        DB::table('electoral_results')->insert(['id' => (string) Str::uuid(), 'candidacy_id' => $candidacy, 'geographic_unit_id' => $this->mun, 'metric_type' => 'votes', 'value' => 50]);

        return $person;
    }

    private function mapaRowsNamed(string $name): Collection
    {
        return collect($this->actingAs($this->userCd)->get('/mapa-politico?tipo=camara,lideres')->assertOk()
            ->viewData('page')['props']['data'])->where('nombre', $name)->values();
    }

    public function test_a_departmental_camara_row_merges_with_the_only_namesake_lider_of_the_campaign(): void
    {
        $this->camaraCandidateNamedLike('Ana Campaña CD');

        $rows = $this->mapaRowsNamed('Ana Campaña CD');

        $this->assertCount(1, $rows);
        $this->assertSame($this->liderA, $rows[0]['id']);
        $this->assertStringContainsString('Cámara', $rows[0]['tipo_registro']);
        $this->assertStringContainsString('Líderes', $rows[0]['tipo_registro']);
        $this->assertArrayNotHasKey('_contest_geo_id', $rows[0]);
        $this->assertArrayNotHasKey('_mun_key', $rows[0]);
    }

    public function test_a_departmental_camara_row_stays_apart_when_the_campaign_has_two_namesakes(): void
    {
        $this->camaraCandidateNamedLike('Ana Campaña CD');
        $otroMun = $this->geo('municipality', 'Lebrija', DB::table('geographic_units')->where('id', $this->mun)->value('parent_id'));
        $this->lider(Campaign::DEFAULT_ID, 'Ana Campaña CD', '888', ['geographic_unit_id' => $otroMun, 'municipio' => 'Lebrija']);

        $rows = $this->mapaRowsNamed('Ana Campaña CD');

        $this->assertCount(3, $rows);
        $this->assertSame(['Cámara'], $rows->pluck('tipo_registro')->filter(fn ($t) => str_contains($t, 'Cámara'))->values()->all());
    }

    public function test_exports_apply_the_campaign_filter_inside_the_visible_campaigns(): void
    {
        $this->candidateNamedLikeC();
        $rows = function (string $query) {
            Excel::fake();
            $this->actingAs($this->userCd)->get("/exportar/excel?source=mapa-politico&tipo=alcaldia,lideres{$query}")->assertOk();
            $exported = null;
            Excel::assertDownloaded('Exportacion.xlsx', function (GenericExport $export) use (&$exported) {
                $exported = $export->array();

                return true;
            });

            return collect($exported)->map(fn ($r) => implode('|', array_map('strval', $r)))->implode("\n");
        };

        $x = $rows("&campana={$this->campX}");
        $this->assertStringContainsString('Beto Campaña X', $x);
        $this->assertStringNotContainsString('Ana Campaña CD', $x);
        $this->assertStringNotContainsString('Ceci Campaña Y', $x);

        // Not visible: ignored, the export is what the unfiltered listing shows.
        $y = $rows("&campana={$this->campY}");
        $this->assertStringContainsString('Ana Campaña CD', $y);
        $this->assertStringContainsString('Beto Campaña X', $y);
        $this->assertStringContainsString('Ceci Campaña Y', $y);

        $captured = null;
        $pdf = Mockery::mock(\Barryvdh\DomPDF\PDF::class);
        $pdf->shouldReceive('setPaper')->andReturnSelf();
        $pdf->shouldReceive('setOption')->andReturnSelf();
        $pdf->shouldReceive('download')->andReturn(response('pdf'));
        Pdf::shouldReceive('loadView')->andReturnUsing(function ($view, $data) use (&$captured, $pdf) {
            $captured = $data['data'];

            return $pdf;
        });
        $this->actingAs($this->userCd)->get('/exportar/pdf?source=mapa-politico&tipo=alcaldia,lideres&campana='.Campaign::DEFAULT_ID)->assertOk();
        $this->assertSame(['Ana Campaña CD'], array_column($captured, 'nombre'));
    }

    // --- 4. Exports and offline packages ---

    // A territory is a restriction, not a filter: with nothing filtered a user with a territory sees, like everybody,
    // only the elected candidates of the shared electoral rows.
    public function test_a_territory_user_without_filters_sees_only_the_elected_candidates(): void
    {
        $this->candidateNamedLike('Electo Territorio');
        $this->candidateNamedLike('Perdedor Territorio');
        DB::table('candidacies')->whereIn('person_id', DB::table('persons')->where('full_name', 'Perdedor Territorio')->select('id'))
            ->update(['outcome' => 'not_elected']);
        $this->userCd->forceFill(['territory_scope' => [$this->mun]])->save();

        $names = collect($this->actingAs($this->userCd)->get('/mapa-politico?tipo=alcaldia')->assertOk()
            ->viewData('page')['props']['data'])->pluck('nombre');
        $this->assertTrue($names->contains('Electo Territorio'));
        $this->assertFalse($names->contains('Perdedor Territorio'));

        // Choosing the municipio shows every candidate, as before.
        $names = collect($this->actingAs($this->userCd)->get("/mapa-politico?tipo=alcaldia&municipio={$this->mun}")->assertOk()
            ->viewData('page')['props']['data'])->pluck('nombre');
        $this->assertTrue($names->contains('Perdedor Territorio'));
    }

    private function candidateNamedLikeC(): void
    {
        $this->candidateNamedLike('Ceci Campaña Y');
    }

    private function candidateNamedLike(string $name): void
    {
        $office = DB::table('offices')->where('name', 'Alcaldía')->value('id');
        if (! $office) {
            $office = (string) Str::uuid();
            DB::table('offices')->insert(['id' => $office, 'name' => 'Alcaldía']);
        }
        $contest = (string) Str::uuid();
        DB::table('contests')->insert(['id' => $contest, 'geographic_unit_id' => $this->mun, 'office_id' => $office]);
        $person = (string) Str::uuid();
        DB::table('persons')->insert(['id' => $person, 'full_name' => $name]);
        DB::table('candidacies')->insert(['id' => (string) Str::uuid(), 'person_id' => $person, 'contest_id' => $contest, 'outcome' => 'elected']);
    }

    public function test_excel_export_follows_campaign_visibility_including_observaciones(): void
    {
        $this->candidateNamedLikeC();
        // Observaciones travel only with export.datos_personales (DescargaGuard, H3).
        foreach ([$this->userCd, $this->userX, $this->userY] as $user) {
            $user->update(['permissions' => [...($user->permissions ?? []), 'export.datos_personales']]);
        }
        $rows = function (User $user) {
            Excel::fake();
            $this->actingAs($user)->get('/exportar/excel?source=mapa-politico&tipo=alcaldia,lideres')->assertOk();
            $exported = null;
            Excel::assertDownloaded('Exportacion.xlsx', function (GenericExport $export) use (&$exported) {
                $exported = $export->array();

                return true;
            });

            return collect($exported)->map(fn ($r) => implode('|', array_map('strval', $r)))->implode("\n");
        };

        $x = $rows($this->userX);
        $this->assertStringContainsString('Beto Campaña X', $x);
        $this->assertStringNotContainsString('Ana Campaña CD', $x);
        $this->assertStringNotContainsString('Nota de Ceci', $x);

        $cd = $rows($this->userCd);
        $this->assertStringContainsString('Ana Campaña CD', $cd);
        $this->assertStringContainsString('Beto Campaña X', $cd);
        $this->assertStringNotContainsString('Nota de Ceci', $cd);

        // The electoral candidate is public: Y sees it with the note of its own lider record.
        $this->assertStringContainsString('Nota de Ceci', $rows($this->userY));
    }

    public function test_pdf_export_follows_campaign_visibility(): void
    {
        $captured = null;
        $pdf = Mockery::mock(\Barryvdh\DomPDF\PDF::class);
        $pdf->shouldReceive('setPaper')->andReturnSelf();
        $pdf->shouldReceive('setOption')->andReturnSelf();
        $pdf->shouldReceive('download')->andReturn(response('pdf'));
        Pdf::shouldReceive('loadView')->andReturnUsing(function ($view, $data) use (&$captured, $pdf) {
            $captured = $data['data'];

            return $pdf;
        });

        $this->actingAs($this->userX)->get('/exportar/pdf?source=mapa-politico&tipo=lideres')->assertOk();
        $this->assertSame(['Beto Campaña X'], array_column($captured, 'nombre'));

        $this->actingAs($this->userCd)->get('/exportar/pdf?source=mapa-politico&tipo=lideres')->assertOk();
        $this->assertSame(['Ana Campaña CD', 'Beto Campaña X'], array_column($captured, 'nombre'));
    }

    // --- 5. Creating: own campaign, cédula unique per campaign, no leaks ---

    public function test_creating_with_a_cedula_of_another_campaign_succeeds_in_the_own_campaign(): void
    {
        $response = $this->actingAs($this->userX)
            ->postJson('/votantes', ['nombre' => 'Ana en X', 'municipio_id' => $this->mun, 'cedula' => '111'])
            ->assertCreated();
        $this->assertStringNotContainsString('Ana Campaña CD', $response->json('message'));
        $this->assertDatabaseHas('lideres', ['id' => $response->json('id'), 'campaign_id' => $this->campX, 'cedula' => '111']);

        $this->actingAs($this->userY)
            ->postJson('/mapa-politico/crear-lider', ['nombre' => 'Ana en Y', 'municipio_id' => $this->mun, 'cedula' => '111'])
            ->assertOk()->assertJsonPath('success', true);
        $this->assertDatabaseHas('lideres', ['nombre' => 'Ana en Y', 'campaign_id' => $this->campY]);
    }

    public function test_a_duplicate_cedula_inside_the_own_campaign_is_rejected(): void
    {
        $this->actingAs($this->userX)
            ->postJson('/votantes', ['nombre' => 'Beto otra vez', 'municipio_id' => $this->mun, 'cedula' => '222'])
            ->assertStatus(422);
        $this->actingAs($this->userX)
            ->postJson('/mapa-politico/crear-lider', ['nombre' => 'Beto otra vez', 'municipio_id' => $this->mun, 'cedula' => '222'])
            ->assertStatus(422);
        $this->assertDatabaseMissing('lideres', ['nombre' => 'Beto otra vez']);
    }

    public function test_the_parent_user_never_hits_or_reveals_a_subcampaign_cedula(): void
    {
        // The cédula exists only in X: the CD user creates it in CD without a duplicate warning.
        $this->actingAs($this->userCd)
            ->postJson('/votantes', ['nombre' => 'Beto en CD', 'municipio_id' => $this->mun, 'cedula' => '222'])
            ->assertCreated();

        $update = $this->actingAs($this->userX)->putJson("/votantes/{$this->liderB}", ['cedula' => '111'])->assertOk();
        $this->assertStringNotContainsString('Ana', (string) $update->json('message'));
        $this->assertSame('111', DB::table('lideres')->where('id', $this->liderB)->value('cedula'));
    }

    public function test_campaign_id_in_the_request_is_ignored(): void
    {
        $id = $this->actingAs($this->userX)
            ->postJson('/votantes', ['nombre' => 'Colado', 'municipio_id' => $this->mun, 'campaign_id' => Campaign::DEFAULT_ID])
            ->assertCreated()->json('id');
        $this->actingAs($this->userX)->putJson("/votantes/{$id}", ['campaign_id' => $this->campY])->assertOk();

        $this->assertSame($this->campX, DB::table('lideres')->where('id', $id)->value('campaign_id'));
    }

    // --- 7. Duplicates and merges stay inside one campaign ---

    public function test_possible_duplicates_and_merge_never_cross_campaigns(): void
    {
        $clonA = $this->lider($this->campX, 'Ana Campaña CD', '111');

        $this->actingAs($this->userCd)->getJson("/mapa-politico/persona/{$this->liderA}/posibles-duplicados")
            ->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($this->userX)->getJson("/mapa-politico/persona/{$clonA}/posibles-duplicados")
            ->assertOk()->assertJsonCount(0, 'data');

        $this->actingAs($this->userCd)
            ->postJson("/mapa-politico/persona/{$this->liderA}/unificar", ['duplicado_id' => $clonA])
            ->assertStatus(422);
        $this->actingAs($this->userX)
            ->postJson("/mapa-politico/persona/{$clonA}/unificar", ['duplicado_id' => $this->liderA])
            ->assertNotFound();

        $this->assertDatabaseHas('lideres', ['id' => $this->liderA]);
        $this->assertDatabaseHas('lideres', ['id' => $clonA]);
    }

    public function test_possible_duplicates_inside_the_campaign_are_still_found(): void
    {
        DB::table('lideres')->where('id', $this->liderB)->update(['telefono' => '3001234567']);
        $dup = $this->lider($this->campX, 'Beto Campaña X', null, ['telefono' => '3001234567']);
        $this->lider(Campaign::DEFAULT_ID, 'Beto Campaña X', null, ['telefono' => '3001234567']);

        $this->actingAs($this->userX)->getJson("/mapa-politico/persona/{$this->liderB}/posibles-duplicados")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $dup);
    }

    public function test_possible_duplicates_of_a_read_only_lider_are_not_offered(): void
    {
        DB::table('lideres')->where('id', $this->liderB)->update(['telefono' => '3001234567']);
        $this->lider($this->campX, 'Beto Campaña X', null, ['telefono' => '3001234567']);

        $this->actingAs($this->userCd)->getJson("/mapa-politico/persona/{$this->liderB}/posibles-duplicados")
            ->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($this->userX)->getJson("/mapa-politico/persona/{$this->liderB}/posibles-duplicados")
            ->assertOk()->assertJsonCount(1, 'data');
    }

    // --- Admin writes on data shared by every campaign belong to the platform ---

    public function test_admin_writes_on_shared_electoral_data_are_platform_only(): void
    {
        Schema::table('persons', function (Blueprint $t) {
            foreach (['first_name', 'last_name', 'normalized_name', 'gender', 'birth_date', 'identity_status', 'data_classification'] as $col) {
                $t->string($col)->nullable();
            }
            $t->softDeletes();
        });
        $person = (string) Str::uuid();
        DB::table('persons')->insert(['id' => $person, 'full_name' => 'Persona Compartida', 'first_name' => 'Persona', 'last_name' => 'Compartida']);
        $party = (string) Str::uuid();
        DB::table('political_organizations')->insert(['id' => $party, 'canonical_name' => 'Partido Compartido']);
        DB::table('lideres')->where('id', $this->liderC)->update(['partido' => 'Partido Compartido']);
        foreach ([$this->userCd, $this->userX] as $user) {
            $user->update(['permissions' => ['view.admin']]);
        }
        $rename = ['first_name' => 'Renombrada', 'last_name' => 'Por X'];

        $this->actingAs($this->userX)->put("/admin/personas/{$person}", $rename)->assertForbidden();
        $this->actingAs($this->userX)->delete("/admin/partidos/{$party}/force")->assertForbidden();
        $this->actingAs($this->userX)->post('/admin/cargos/graduar', [])->assertForbidden();
        $this->actingAs($this->userX)->post('/admin/catalogos/partidos', ['canonical_name' => 'Nuevo'])->assertForbidden();
        $this->assertSame('Persona Compartida', DB::table('persons')->where('id', $person)->value('full_name'));
        $this->assertDatabaseHas('political_organizations', ['id' => $party]);
        $this->assertSame('Partido Compartido', DB::table('lideres')->where('id', $this->liderC)->value('partido'));

        // The platform's admin screens are closed too: the subcampaign reads that data from the map and voters.
        $this->actingAs($this->userX)->get('/admin/cargos')->assertForbidden();

        $this->actingAs($this->userCd)->put("/admin/personas/{$person}", ['first_name' => 'Renombrada', 'last_name' => 'Por CD'])->assertRedirect();
        $this->actingAs($this->userCd)->delete("/admin/partidos/{$party}/force")->assertRedirect();
        $this->assertSame('Renombrada Por CD', DB::table('persons')->where('id', $person)->value('full_name'));
        $this->assertDatabaseMissing('political_organizations', ['id' => $party]);
    }

    // --- Nexos of a shared electoral person belong to the campaign that wrote them ---

    public function test_nexos_of_an_electoral_person_are_private_to_each_campaign(): void
    {
        $person = (string) Str::uuid();
        DB::table('persons')->insert(['id' => $person, 'full_name' => 'Candidato Compartido']);
        $nexoCd = $this->nexo(Campaign::DEFAULT_ID, $person, 'Nexo del CD');
        // Only a group that sees the electoral results reaches an electoral person (ElectoralResultsAccessTest).
        DB::table('campaigns')->where('id', $this->campY)->update(['ve_resultados_electorales' => true]);

        $this->actingAs($this->userY)->postJson("/mapa-politico/persona/{$person}/nexos", ['nombre' => 'Nexo de Y'])->assertOk();
        $this->assertDatabaseHas('nexos_familiares', ['person_id' => $person, 'nombre' => 'Nexo de Y', 'campaign_id' => $this->campY]);

        $nexoX = $this->nexo($this->campX, $person, 'Nexo de X');

        $this->actingAs($this->userY)->putJson("/mapa-politico/nexos/{$nexoCd}", ['nombre' => 'Cambiado'])->assertNotFound();
        $this->actingAs($this->userX)->deleteJson("/mapa-politico/nexos/{$nexoCd}")->assertNotFound();
        $this->actingAs($this->userCd)->deleteJson("/mapa-politico/nexos/{$nexoX}")->assertForbidden();
        $this->assertDatabaseHas('nexos_familiares', ['id' => $nexoCd, 'nombre' => 'Nexo del CD']);
        $this->assertDatabaseHas('nexos_familiares', ['id' => $nexoX]);
    }

    public function test_another_campaign_cannot_link_a_shared_candidate_to_its_lider(): void
    {
        $this->candidateNamedLike('Ceci C');
        $person = DB::table('persons')->where('full_name', 'Ceci C')->value('id');

        // Campaign Y has a lider with that person's cédula in the municipio, but persons are shared electoral data.
        $this->actingAs($this->userY)->postJson("/mapa-politico/persona/{$person}/unificar", ['duplicado_id' => $this->liderC])
            ->assertForbidden();
        $this->assertSame('Ceci C', DB::table('persons')->where('id', $person)->value('full_name'));
    }

    public function test_the_superadmin_sees_every_campaign_and_others_only_their_branch(): void
    {
        $superRole = Role::firstOrCreate(['code' => 'R01_SUPERADMIN'], ['name' => 'Superadmin', 'level' => 10]);
        $super = $this->user('super', Campaign::DEFAULT_ID, $superRole->id);

        // Campaign Y is independent (no parent): only the superadmin reaches it, and can filter by it.
        $this->actingAs($super)->getJson("/votantes/{$this->liderC}")->assertOk();
        $this->actingAs($this->userCd)->getJson("/votantes/{$this->liderC}")->assertNotFound();

        $names = collect($this->actingAs($super)->get("/mapa-politico?tipo=lideres&campana={$this->campY}")->assertOk()
            ->viewData('page')['props']['data'])->pluck('nombre')->all();
        $this->assertSame(['Ceci Campaña Y'], $names);

        // Seeing is not editing: another campaign's records stay read only for the superadmin too.
        $this->actingAs($super)->putJson("/votantes/{$this->liderC}", ['nombre' => 'Otro'])->assertForbidden();
    }

    public function test_creating_a_lider_keeps_every_field_of_the_form(): void
    {
        $this->actingAs($this->userCd)->postJson('/mapa-politico/crear-lider', [
            'nombre' => 'Carlo Prueba Garza', 'municipio_id' => $this->mun, 'tipos' => ['Nuevos Líderes'], 'cargo' => 'Lider',
            'observacion' => 'Es cafetero y gallero.', 'genero' => 'Masculino', 'tipo_documento' => 'CC',
            'fecha_nacimiento' => '1971-08-01', 'fecha_expedicion_doc' => '1997-07-30', 'estado_civil' => 'Soltero/a',
            'direccion' => 'Cra 5 # 3-12', 'barrio' => 'Centro', 'zona' => 'urbana', 'profesion' => 'agricultor',
            'escolaridad' => 'Primaria', 'partido' => 'Centro Democrático',
        ])->assertOk();

        $l = DB::table('lideres')->where('nombre', 'Carlo Prueba Garza')->first();
        foreach (['observacion' => 'Es cafetero y gallero.', 'genero' => 'Masculino', 'tipo_documento' => 'CC', 'estado_civil' => 'Soltero/a',
            'direccion' => 'Cra 5 # 3-12', 'barrio' => 'Centro', 'zona' => 'urbana', 'profesion' => 'agricultor', 'escolaridad' => 'Primaria'] as $k => $v) {
            $this->assertSame($v, $l->$k, $k);
        }
        $this->assertStringStartsWith('1971-08-01', (string) $l->fecha_nacimiento);
        $this->assertStringStartsWith('1997-07-30', (string) $l->fecha_expedicion_doc);
        $this->assertSame('CENTRO DEMOCRÁTICO', $l->partido, 'partido');
    }

    public function test_the_panel_shows_every_field_of_a_new_lider(): void
    {
        $id = (string) Str::uuid();
        $this->actingAs($this->userCd)->postJson('/mapa-politico/crear-lider', [
            'client_id' => $id, 'nombre' => 'Carlo Panel Garza', 'municipio_id' => $this->mun, 'tipos' => ['Nuevos Líderes'], 'cargo' => 'Lider',
            'observacion' => 'Es cafetero.', 'genero' => 'Masculino', 'tipo_documento' => 'CC', 'estado_civil' => 'Soltero/a',
            'fecha_nacimiento' => '1971-08-01', 'direccion' => 'Cra 5', 'zona' => 'urbana',
        ])->assertOk();

        $json = $this->actingAs($this->userCd)->getJson("/mapa-politico/persona/{$id}")->assertOk()->json();
        foreach (['observacion' => 'Es cafetero.', 'genero' => 'Masculino', 'tipo_documento' => 'CC', 'estado_civil' => 'Soltero/a', 'direccion' => 'Cra 5', 'zona' => 'urbana'] as $k => $v) {
            $this->assertSame($v, $json[$k] ?? null, $k);
        }
    }

    // --- Header selector of grupo político (superadmin) ---

    private function superadmin(): User
    {
        $superRole = Role::firstOrCreate(['code' => 'R01_SUPERADMIN'], ['name' => 'Superadmin', 'level' => 10]);
        // The superadmin sees event attendees: Votantes counts them and lists the events.
        Schema::create('events', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('campaign_id');
            $t->uuid('municipio_id')->nullable();
            $t->string('nombre');
            $t->timestamp('starts_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('event_attendees', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('event_id');
            $t->uuid('lider_id')->nullable();
        });

        return $this->user('super', Campaign::DEFAULT_ID, $superRole->id);
    }

    private function votanteIds(User $user, string $query = ''): array
    {
        return collect($this->actingAs($user)->get('/votantes'.$query)->assertOk()->viewData('page')['props']['votantes']['data'])
            ->pluck('id')->sort()->values()->all();
    }

    private function mapaLideres(User $user): array
    {
        return collect($this->actingAs($user)->get('/mapa-politico?tipo=lideres')->assertOk()->viewData('page')['props']['data'])
            ->pluck('nombre')->sort()->values()->all();
    }

    public function test_the_superadmin_picks_one_grupo_politico_for_the_whole_app_and_back_to_all(): void
    {
        $super = $this->superadmin();
        $all = collect([$this->liderA, $this->liderB, $this->liderC])->sort()->values()->all();
        $this->assertSame($all, $this->votanteIds($super));

        $this->actingAs($super)->postJson('/grupo-politico/vista', ['campaign_id' => $this->campX])
            ->assertOk()->assertJson(['success' => true, 'selected' => [$this->campX]]);

        $this->assertSame([$this->liderB], $this->votanteIds($super));
        $this->assertSame(['Beto Campaña X'], $this->mapaLideres($super));
        // A leftover ?campana= of another group never widens the choice.
        $this->assertSame([$this->liderB], $this->votanteIds($super, '?campana='.Campaign::DEFAULT_ID));
        // Fichas outside the chosen group are not reachable while it is chosen.
        $this->actingAs($super)->getJson("/votantes/{$this->liderA}")->assertNotFound();
        $this->actingAs($super)->get('/votantes')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('counters.total', 1)
            ->where('grupoVista.selected', [$this->campX])
            ->where('grupoVista.options', fn ($o) => collect($o)->pluck('id')->sort()->values()->all()
                === collect([Campaign::DEFAULT_ID, $this->campX, $this->campY])->sort()->values()->all())
            ->where('grupoVista.options.0.id', Campaign::DEFAULT_ID));

        $this->actingAs($super)->postJson('/grupo-politico/vista', ['campaign_id' => null])->assertOk()->assertJson(['selected' => null]);
        $this->assertSame($all, $this->votanteIds($super));
        $this->assertSame(['Ana Campaña CD', 'Beto Campaña X', 'Ceci Campaña Y'], $this->mapaLideres($super));

        $this->assertSame(2, DB::table('audit_logs')->where('action', 'GRUPO_POLITICO_VISTA')->where('user_id', $super->id)->count());
        $last = DB::table('audit_logs')->where('action', 'GRUPO_POLITICO_VISTA')->get()
            ->first(fn ($row) => json_decode($row->after_state, true)['grupo'] === 'Todos los grupos');
        $this->assertSame(['grupo' => 'Alejandro', 'ids' => [$this->campX]], json_decode($last->before_state, true));
    }

    public function test_only_the_superadmin_can_change_the_grupo_politico_of_the_header(): void
    {
        $this->actingAs($this->userCd)->postJson('/grupo-politico/vista', ['campaign_id' => $this->campX])->assertForbidden();
        // Nothing narrowed for that user, and no selector in the props.
        $this->actingAs($this->userCd)->get('/votantes')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('counters.total', 2)
            ->where('grupoVista', null));
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'GRUPO_POLITICO_VISTA')->count());
    }

    public function test_the_grupo_politico_of_the_header_must_be_a_real_visible_group(): void
    {
        $super = $this->superadmin();

        $this->actingAs($super)->postJson('/grupo-politico/vista', ['campaign_id' => 'no-es-uuid'])
            ->assertUnprocessable()->assertJsonValidationErrors('campaign_id');
        $this->actingAs($super)->postJson('/grupo-politico/vista', ['campaign_id' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJson(['success' => false, 'message' => 'No puedes ver ese grupo político.']);

        $this->assertSame(3, count($this->votanteIds($super)));
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'GRUPO_POLITICO_VISTA')->count());
    }

    public function test_a_stale_choice_in_the_session_is_ignored(): void
    {
        $super = $this->superadmin();
        $this->actingAs($super)->postJson('/grupo-politico/vista', ['campaign_id' => $this->campY])->assertOk();
        $this->assertSame([$this->liderC], $this->votanteIds($super));

        // The group disappears: the app goes back to every group instead of showing nothing.
        DB::table('lideres')->where('campaign_id', $this->campY)->delete();
        DB::table('campaigns')->where('id', $this->campY)->delete();
        app()->forgetInstance(CurrentCampaign::class);
        $this->assertSame(collect([$this->liderA, $this->liderB])->sort()->values()->all(), $this->votanteIds($super));
    }

    public function test_nothing_is_created_while_the_header_shows_another_group(): void
    {
        $super = $this->superadmin();
        $this->actingAs($super)->postJson('/grupo-politico/vista', ['campaign_id' => $this->campX])->assertOk();
        $message = 'Estás viendo «Alejandro». Para crear, incluye tu grupo o elige «Todos los grupos» arriba.';
        $before = DB::table('lideres')->count();

        $this->actingAs($super)->postJson('/votantes', ['nombre' => 'Nueva Fuera De Vista', 'cedula' => '7001', 'municipio_id' => $this->mun])
            ->assertUnprocessable()->assertJsonPath('errors.grupo.0', $message);
        $this->actingAs($super)->postJson('/mapa-politico/crear-lider', ['nombre' => 'Otra Fuera De Vista', 'municipio_id' => $this->mun])
            ->assertUnprocessable()->assertJsonPath('errors.grupo.0', $message);
        foreach (['/eventos', '/eventos/tipos', '/empresarios', '/empresarios/catalogos'] as $uri) {
            $this->actingAs($super)->postJson($uri, ['nombre' => 'X'])->assertUnprocessable()->assertJsonPath('errors.grupo.0', $message);
        }
        $this->assertSame($before, DB::table('lideres')->count());
        $this->actingAs($super)->get('/votantes')->assertInertia(fn (AssertableInertia $page) => $page->where('grupoVista.createBlocked', $message));

        // The own group or every group: creating works again.
        foreach ([Campaign::DEFAULT_ID, null] as $i => $grupo) {
            $this->actingAs($super)->postJson('/grupo-politico/vista', ['campaign_id' => $grupo])->assertOk();
            $this->actingAs($super)->get('/votantes')->assertInertia(fn (AssertableInertia $page) => $page->where('grupoVista.createBlocked', null));
            $this->actingAs($super)->postJson('/votantes', ['nombre' => 'Nueva En Vista '.['A', 'B'][$i], 'cedula' => "700{$i}2", 'municipio_id' => $this->mun])->assertSuccessful();
        }
        $this->assertSame(2, DB::table('lideres')->where('nombre', 'like', 'Nueva En Vista%')->where('campaign_id', Campaign::DEFAULT_ID)->count());
    }

    // --- Several grupos políticos marked in the header ---

    private function vista(User $user, array $ids)
    {
        return $this->actingAs($user)->postJson('/grupo-politico/vista', ['campaign_ids' => $ids]);
    }

    private static function sortedIds(iterable $ids): array
    {
        return collect($ids)->sort()->values()->all();
    }

    public function test_the_superadmin_marks_one_or_two_groups_and_every_screen_follows(): void
    {
        $super = $this->superadmin();

        $this->vista($super, [$this->campX])->assertOk()->assertJson(['success' => true, 'selected' => [$this->campX]]);
        $this->assertSame([$this->liderB], $this->votanteIds($super));
        $this->assertSame(['Beto Campaña X'], $this->mapaLideres($super));

        $this->vista($super, [$this->campY, $this->campX])->assertOk();
        $this->assertSame(self::sortedIds([$this->liderB, $this->liderC]), $this->votanteIds($super));
        $this->assertSame(['Beto Campaña X', 'Ceci Campaña Y'], $this->mapaLideres($super));
        $this->actingAs($super)->getJson("/votantes/{$this->liderA}")->assertNotFound();
        $this->actingAs($super)->get('/votantes')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('grupoVista.selected', fn ($s) => self::sortedIds($s) === self::sortedIds([$this->campX, $this->campY]))
            // Two groups in sight: the screens label and filter by group, only between those two.
            ->where('visibleCampaigns', fn ($v) => self::sortedIds(collect($v)->pluck('id')) === self::sortedIds([$this->campX, $this->campY])));
        // A ?campana= outside the marked groups never widens them.
        $this->assertSame(self::sortedIds([$this->liderB, $this->liderC]), $this->votanteIds($super, '?campana='.Campaign::DEFAULT_ID));

        $audit = DB::table('audit_logs')->where('action', 'GRUPO_POLITICO_VISTA')->orderBy('created_at')->get()
            ->map(fn ($r) => json_decode($r->after_state, true)['grupo'])->sort()->values()->all();
        $this->assertSame(['Alejandro', 'Alejandro, Otra'], $audit);
    }

    public function test_marking_every_group_or_none_is_every_group(): void
    {
        $super = $this->superadmin();
        $all = self::sortedIds([$this->liderA, $this->liderB, $this->liderC]);

        $this->vista($super, [$this->campX])->assertOk();
        $this->vista($super, [Campaign::DEFAULT_ID, $this->campX, $this->campY])->assertOk()->assertJson(['selected' => null]);
        $this->assertSame($all, $this->votanteIds($super));
        $this->actingAs($super)->get('/votantes')->assertInertia(fn (AssertableInertia $page) => $page->where('grupoVista.selected', null));

        $this->vista($super, [$this->campX])->assertOk();
        $this->vista($super, [])->assertOk()->assertJson(['selected' => null]);
        $this->assertSame($all, $this->votanteIds($super));
        $this->assertSame(4, DB::table('audit_logs')->where('action', 'GRUPO_POLITICO_VISTA')->count());
        // The same choice again writes no audit row.
        $this->vista($super, [])->assertOk();
        $this->assertSame(4, DB::table('audit_logs')->where('action', 'GRUPO_POLITICO_VISTA')->count());
    }

    public function test_a_list_with_a_group_out_of_sight_or_not_an_id_is_refused_and_keeps_the_choice(): void
    {
        $super = $this->superadmin();
        $this->vista($super, [$this->campX])->assertOk();

        $this->vista($super, [$this->campY, (string) Str::uuid()])
            ->assertUnprocessable()->assertJson(['success' => false, 'message' => 'No puedes ver ese grupo político.']);
        $this->vista($super, [$this->campY, 'no-es-uuid'])->assertUnprocessable()->assertJsonValidationErrors('campaign_ids.1');
        $this->vista($super, [$this->campY, $this->campY])->assertUnprocessable()->assertJsonValidationErrors('campaign_ids.0');
        $this->actingAs($super)->postJson('/grupo-politico/vista', ['campaign_ids' => $this->campY])->assertUnprocessable()->assertJsonValidationErrors('campaign_ids');

        $this->assertSame([$this->liderB], $this->votanteIds($super));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'GRUPO_POLITICO_VISTA')->count());
    }

    public function test_only_the_superadmin_can_mark_groups(): void
    {
        $this->vista($this->userCd, [$this->campX])->assertForbidden();
        $this->vista($this->userX, [$this->campX])->assertForbidden();
        $this->assertSame(2, count($this->votanteIds($this->userCd)));
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'GRUPO_POLITICO_VISTA')->count());
    }

    public function test_creating_needs_the_own_group_among_the_marked_ones(): void
    {
        $super = $this->superadmin();
        $message = 'Estás viendo «Alejandro, Otra». Para crear, incluye tu grupo o elige «Todos los grupos» arriba.';

        $this->vista($super, [$this->campX, $this->campY])->assertOk();
        $this->actingAs($super)->postJson('/votantes', ['nombre' => 'Fuera De Los Marcados', 'cedula' => '7201', 'municipio_id' => $this->mun])
            ->assertUnprocessable()->assertJsonPath('errors.grupo.0', $message);
        $this->actingAs($super)->postJson('/eventos', ['nombre' => 'X'])->assertUnprocessable()->assertJsonPath('errors.grupo.0', $message);
        $this->assertDatabaseMissing('lideres', ['nombre' => 'Fuera De Los Marcados']);
        $this->actingAs($super)->get('/votantes')->assertInertia(fn (AssertableInertia $page) => $page->where('grupoVista.createBlocked', $message));

        $this->vista($super, [Campaign::DEFAULT_ID, $this->campX])->assertOk();
        $this->actingAs($super)->get('/votantes')->assertInertia(fn (AssertableInertia $page) => $page->where('grupoVista.createBlocked', null));
        $this->actingAs($super)->postJson('/votantes', ['nombre' => 'Con El Propio Marcado', 'cedula' => '7202', 'municipio_id' => $this->mun])->assertSuccessful();
        $this->assertDatabaseHas('lideres', ['nombre' => 'Con El Propio Marcado', 'campaign_id' => Campaign::DEFAULT_ID]);
    }

    public function test_a_session_saved_with_a_single_group_still_narrows_the_app(): void
    {
        $super = $this->superadmin();

        $this->actingAs($super)->withSession([CurrentCampaign::VISTA_SESSION_KEY => $this->campX]);
        $this->assertSame([$this->liderB], $this->votanteIds($super));
        $this->actingAs($super)->get('/votantes')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('grupoVista.selected', [$this->campX])
            ->where('grupoVista.createBlocked', 'Estás viendo «Alejandro». Para crear, incluye tu grupo o elige «Todos los grupos» arriba.'));

        // A page loaded before the change still sends campaign_id: it keeps working.
        $this->actingAs($super)->postJson('/grupo-politico/vista', ['campaign_id' => $this->campY])->assertOk()->assertJson(['selected' => [$this->campY]]);
        $this->assertSame([$this->liderC], $this->votanteIds($super));
        $this->actingAs($super)->postJson('/grupo-politico/vista', ['campaign_id' => null])->assertOk()->assertJson(['selected' => null]);
        $this->assertSame(3, count($this->votanteIds($super)));
    }

    public function test_the_create_guard_never_applies_to_other_users(): void
    {
        $this->actingAs($this->userX)->postJson('/votantes', ['nombre' => 'De Alejandro', 'cedula' => '7101', 'municipio_id' => $this->mun])->assertSuccessful();
        $this->assertDatabaseHas('lideres', ['nombre' => 'De Alejandro', 'campaign_id' => $this->campX]);
    }

    // --- KPI cards of Votantes as filters ---

    public function test_the_votantes_cards_filter_the_table_and_keep_their_numbers(): void
    {
        DB::table('lideres')->where('id', $this->liderA)->update(['gran_elector' => true, 'municipio' => 'Lebrija']);
        // Two people refer to Beto (cédula 222), one inactive: Beto has referidos; Ana does not.
        $this->lider($this->campX, 'Referida de Beto', '901', ['referente_documento' => '222']);
        $this->lider($this->campX, 'Inactiva de Beto', '902', ['referente_documento' => '222', 'is_active' => false]);
        $counters = ['counters.total' => 3, 'counters.gran_elector' => 1, 'counters.con_referidos' => 1];

        $page = fn (string $query) => $this->actingAs($this->userCd)->get('/votantes'.$query)->assertOk();

        $page('')->assertInertia(fn (AssertableInertia $p) => $p->whereAll($counters)->where('votantes.total', 3)->missing('filters.con_referidos'));
        $page('?gran_elector=1')->assertInertia(fn (AssertableInertia $p) => $p->whereAll($counters)
            ->where('votantes.total', 1)->where('votantes.data.0.id', $this->liderA)->where('filters.gran_elector', '1'));
        $page('?con_referidos=1')->assertInertia(fn (AssertableInertia $p) => $p->whereAll($counters)
            ->where('votantes.total', 1)->where('votantes.data.0.id', $this->liderB)->where('filters.con_referidos', '1'));
        // Combined with each other (nobody is both) and with the other filters (the cards follow those).
        $page('?gran_elector=1&con_referidos=1')->assertInertia(fn (AssertableInertia $p) => $p->where('votantes.total', 0));
        $page('?con_referidos=1&municipio=Lebrija')->assertInertia(fn (AssertableInertia $p) => $p
            ->where('votantes.total', 0)->where('counters.total', 1)->where('counters.con_referidos', 0)->where('counters.gran_elector', 1));
        $page('?con_referidos=0')->assertInertia(fn (AssertableInertia $p) => $p->where('votantes.total', 3)->missing('filters.con_referidos'));
    }

    // --- The header "Exportar" from /votantes: the same rows as the table ---

    private bool $pdfMocked = false;

    private ?array $pdfData = null;

    // Names of the table and of the Excel and the PDF for the same query (the scenario fits in one page).
    private function tableAndExports(User $user, string $query): array
    {
        RateLimiter::for(DescargaGuard::LIMITADOR, fn () => Limit::none());
        $props = $this->actingAs($user)->get('/votantes'.($query === '' ? '' : '?'.$query))->assertOk()->viewData('page')['props'];
        $table = collect($props['votantes']['data'])->pluck('nombre')->sort()->values()->all();

        Excel::fake();
        $this->actingAs($user)->get('/exportar/excel?'.$query.'&source=votantes&title=Votantes')->assertOk();
        $excel = null;
        Excel::assertDownloaded('Votantes.xlsx', function (GenericExport $export) use (&$excel) {
            $excel = $export->array();

            return true;
        });

        if (! $this->pdfMocked) {
            $this->pdfMocked = true;
            $pdf = Mockery::mock(\Barryvdh\DomPDF\PDF::class);
            $pdf->shouldReceive('setPaper')->andReturnSelf();
            $pdf->shouldReceive('setOption')->andReturnSelf();
            $pdf->shouldReceive('download')->andReturn(response('pdf'));
            Pdf::shouldReceive('loadView')->andReturnUsing(function ($view, $data) use ($pdf) {
                $this->pdfData = $data;

                return $pdf;
            });
        }
        $this->pdfData = null;
        $this->actingAs($user)->get('/exportar/pdf?'.$query.'&source=votantes&title=Votantes')->assertOk();
        $pdfData = $this->pdfData;
        $this->assertSame($props['votantes']['total'], $pdfData['totalCount'], "PDF total ?{$query}");

        return [
            $table,
            collect($excel)->pluck(0)->sort()->values()->all(),
            collect($pdfData['data'])->pluck('nombre')->sort()->values()->all(),
        ];
    }

    public function test_the_votantes_export_has_exactly_the_rows_of_the_table_with_its_filters_and_cards(): void
    {
        DB::table('lideres')->where('id', $this->liderA)->update(['gran_elector' => true, 'municipio' => 'Lebrija', 'militante' => true]);
        $this->lider($this->campX, 'Referida de Beto', '901', ['referente_documento' => '222', 'partido' => 'Partido Azul']);
        $this->lider($this->campX, 'Inactiva de Beto', '902', ['referente_documento' => '222', 'is_active' => false]);
        $this->lider(Campaign::DEFAULT_ID, 'Dora Confirmada', '903', ['nivel_confianza' => 'confirmado', 'verificado' => true]);

        $cases = [
            '' => ['Ana Campaña CD', 'Beto Campaña X', 'Dora Confirmada', 'Referida de Beto'],
            'gran_elector=1' => ['Ana Campaña CD'],
            'con_referidos=1' => ['Beto Campaña X'],
            'gran_elector=1&con_referidos=1' => [],
            'municipio=Lebrija' => ['Ana Campaña CD'],
            'nivel_confianza=confirmado&verificado=1' => ['Dora Confirmada'],
            'militante=1' => ['Ana Campaña CD'],
            'estado=inactivos' => ['Inactiva de Beto'],
            'estado=todos' => ['Ana Campaña CD', 'Beto Campaña X', 'Dora Confirmada', 'Inactiva de Beto', 'Referida de Beto'],
            "campana={$this->campX}" => ['Beto Campaña X', 'Referida de Beto'],
            "campana={$this->campX}&con_referidos=1" => ['Beto Campaña X'],
            // The page of the table and a group the user cannot see change nothing.
            'page=2&gran_elector=1' => ['Ana Campaña CD'],
            "campana={$this->campY}&gran_elector=1" => ['Ana Campaña CD'],
        ];
        foreach ($cases as $query => $expected) {
            [$table, $excel, $pdf] = $this->tableAndExports($this->userCd, $query);
            if (! str_starts_with($query, 'page=')) {
                $this->assertSame($expected, $table, "table ?{$query}");
            }
            $this->assertSame($expected, $excel, "Excel ?{$query}");
            $this->assertSame($expected, $pdf, "PDF ?{$query}");
        }
    }

    public function test_the_votantes_export_follows_the_groups_marked_in_the_header(): void
    {
        $super = $this->superadmin();
        DB::table('lideres')->whereIn('id', [$this->liderB, $this->liderC])->update(['gran_elector' => true]);

        $this->vista($super, [$this->campX, $this->campY])->assertOk();
        [$table, $excel, $pdf] = $this->tableAndExports($super, '');
        $this->assertSame(['Beto Campaña X', 'Ceci Campaña Y'], $table);
        $this->assertSame($table, $excel);
        $this->assertSame($table, $pdf);

        // The groups of the header and the filters of the screen together.
        [$table, $excel, $pdf] = $this->tableAndExports($super, "gran_elector=1&campana={$this->campY}");
        $this->assertSame(['Ceci Campaña Y'], $table);
        $this->assertSame($table, $excel);
        $this->assertSame($table, $pdf);

        $this->vista($super, [])->assertOk();
        [$table, $excel] = $this->tableAndExports($super, '');
        $this->assertSame(['Ana Campaña CD', 'Beto Campaña X', 'Ceci Campaña Y'], $table);
        $this->assertSame($table, $excel);
    }

    public function test_a_votantes_export_over_the_setting_is_cut_and_says_so(): void
    {
        RateLimiter::for(DescargaGuard::LIMITADOR, fn () => Limit::none());
        config(['exports.stream_after_rows' => 50]);
        $this->mock(AjusteStore::class)->shouldReceive('guardados')->andReturn(['votantes.export_max_filas' => 1000]);
        $rows = [];
        for ($i = 0; $i < 1004; $i++) {
            $rows[] = ['id' => (string) Str::uuid(), 'campaign_id' => Campaign::DEFAULT_ID, 'geographic_unit_id' => $this->mun,
                'nombre' => sprintf('Masivo %04d', $i), 'municipio' => 'Masivo', 'is_active' => true, 'gran_elector' => $i % 2 === 0];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('lideres')->insert($chunk);
        }

        $total = fn (string $query) => $this->actingAs($this->userCd)->get('/votantes?'.$query)->viewData('page')['props']['votantes']['total'];
        $this->assertSame(1004, $total('municipio=Masivo'));
        // Without export.datos_personales the file says so first and leaves the locked columns out.
        $sheet = $this->streamedSheet($this->userCd, '/exportar/excel?municipio=Masivo&source=votantes&title=Votantes');
        $this->assertSame(DescargaGuard::AVISO_SIN_DATOS, $sheet[0][0]);
        $this->assertSame('Archivo recortado: 1.000 de 1.004 registros. Filtra por municipio, tipo o barrio para exportar el resto.', $sheet[1][0]);
        $this->assertSame(['NOMBRE', 'MUNICIPIO', 'TIPO', 'CARGO', 'PARTIDO', 'VOTOS'], array_values(array_filter($sheet[2])));
        $this->assertCount(1000, array_slice($sheet, 3));
        $this->assertSame('Masivo 0000', $sheet[3][0]);

        // Under the setting: every row of the table and no cut notice (the Gran Elector card keeps half).
        $this->assertSame(502, $total('municipio=Masivo&gran_elector=1'));
        $sheet = $this->streamedSheet($this->userCd, '/exportar/excel?municipio=Masivo&gran_elector=1&source=votantes&title=Votantes');
        $this->assertSame(DescargaGuard::AVISO_SIN_DATOS, $sheet[0][0]);
        $this->assertSame('NOMBRE', $sheet[1][0]);
        $this->assertCount(502, array_slice($sheet, 2));
    }

    private function streamedSheet(User $user, string $url): array
    {
        $response = $this->actingAs($user)->get($url)->assertOk()->assertHeader('X-Columnas-Quitadas', 'telefono,observacion');
        $file = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($file, $response->streamedContent());
        try {
            return IOFactory::load($file)->getActiveSheet()->toArray();
        } finally {
            unlink($file);
        }
    }
}
