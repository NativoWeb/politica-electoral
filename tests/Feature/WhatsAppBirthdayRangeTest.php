<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

// Consulta de cumpleaños por rango (/admin/whatsapp/birthdays/range): solo fichas de la campaña PROPIA, en el territorio del
// usuario, activas, no fallecidas y mayores de edad el día del cumpleaños; máximo 92 días y un tope de filas.
class WhatsAppBirthdayRangeTest extends TestCase
{
    private const URL = '/admin/whatsapp/birthdays/range';

    private string $roleId;

    private string $sub;

    private string $other;

    private string $munA;

    private string $munB;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->createSchema();

        DB::table('campaigns')->insert([
            ['id' => Campaign::DEFAULT_ID, 'name' => 'Raiz Br', 'slug' => 'raiz-br', 'parent_id' => null, 'whatsapp_enabled' => true],
            ['id' => $this->sub = (string) Str::uuid(), 'name' => 'Sub Br', 'slug' => 'sub-br', 'parent_id' => Campaign::DEFAULT_ID, 'whatsapp_enabled' => true],
            ['id' => $this->other = (string) Str::uuid(), 'name' => 'Sin WA Br', 'slug' => 'sin-wa-br', 'parent_id' => null, 'whatsapp_enabled' => false],
        ]);
        foreach ([$this->munA = (string) Str::uuid() => 'Giron Br', $this->munB = (string) Str::uuid() => 'Floridablanca Br'] as $id => $name) {
            DB::table('geographic_units')->insert(['id' => $id, 'type' => 'municipality', 'canonical_name' => $name]);
        }
        $this->roleId = Role::create(['code' => 'R02_ADMIN_FUNCIONAL', 'name' => 'Admin', 'level' => 4])->id;
        $this->admin = $this->user('admin');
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
            $t->string('whatsapp_phone')->nullable();
            $t->timestamp('whatsapp_verified_at')->nullable();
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
        Schema::create('lideres', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('campaign_id');
            $t->uuid('geographic_unit_id')->nullable();
            foreach (['nombre', 'telefono', 'municipio', 'tipo', 'cargo', 'partido'] as $col) {
                $t->string($col)->nullable();
            }
            $t->date('fecha_nacimiento')->nullable();
            $t->boolean('is_active')->default(true);
            $t->boolean('fallecido')->nullable()->default(false);
            $t->timestamps();
        });
        Schema::create('persons', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('full_name');
            $t->date('birth_date')->nullable();
            $t->uuid('merged_into_id')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('lider_contactos', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('lider_id');
            $t->string('valor')->nullable();
            $t->string('estado')->nullable();
            $t->boolean('principal')->default(false);
            $t->timestamps();
        });
        Schema::create('whatsapp_sends', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('template_id')->nullable();
            $t->string('campaign_type')->nullable();
            $t->date('campaign_date')->nullable();
            $t->uuid('campaign_id')->default(Campaign::DEFAULT_ID);
            $t->timestamps();
        });
        Schema::create('whatsapp_send_recipients', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('whatsapp_send_id');
            $t->uuid('person_id')->nullable();
            $t->string('name')->nullable();
            $t->string('phone')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
    }

    private function user(string $key, string $campaignId = Campaign::DEFAULT_ID, array $permissions = ['view.admin', 'write.data', 'send.whatsapp'], ?array $territory = null): User
    {
        $user = User::create([
            'name' => "Usuario {$key}", 'email' => "{$key}-".Str::random(5).'@test.local', 'password' => 'secret123',
            'role_id' => $this->roleId, 'permissions' => $permissions, 'territory_scope' => $territory,
        ]);
        $user->forceFill(['campaign_id' => $campaignId])->save();

        return $user->fresh();
    }

    private function lider(string $nombre, ?string $birth, array $extra = []): string
    {
        DB::table('lideres')->insert([
            'id' => $id = $extra['id'] ?? (string) Str::uuid(), 'campaign_id' => Campaign::DEFAULT_ID, 'geographic_unit_id' => $this->munA,
            'nombre' => $nombre, 'telefono' => '3009990000', 'fecha_nacimiento' => $birth, 'is_active' => true, 'fallecido' => false,
            ...array_diff_key($extra, ['id' => 1]),
        ]);

        return $id;
    }

    private function range(string $from, string $to, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->admin)->getJson(self::URL.'?'.http_build_query(['from' => $from, 'to' => $to]));
    }

    private function names($response): array
    {
        return array_column($response->json('recipients'), 'name');
    }

    public function test_returns_only_the_birthdays_of_the_range_ordered_by_birthday_and_name(): void
    {
        $this->lider('Zzbr Beta', '1980-12-03');
        $this->lider('Zzbr Alfa', '1975-12-03');
        $this->lider('Zzbr Cinco', '1990-12-05');
        $this->lider('Zzbr Fuera Antes', '1990-11-30');
        $this->lider('Zzbr Fuera Despues', '1990-12-09');

        $response = $this->range('2026-12-01', '2026-12-08')->assertOk();

        $this->assertSame(['Zzbr Alfa', 'Zzbr Beta', 'Zzbr Cinco'], $this->names($response));
        $this->assertSame(['2026-12-03', '2026-12-03', '2026-12-05'], array_column($response->json('recipients'), 'birthday_date'));
        $this->assertSame('1975-12-03', $response->json('recipients.0.birth_date'));
        $this->assertSame('3009990000', $response->json('recipients.0.phone'));
        $this->assertSame(3, $response->json('total'));
        $this->assertFalse($response->json('truncated'));
    }

    public function test_a_range_crossing_the_year_keeps_chronological_order(): void
    {
        $this->lider('Zzbr Enero', '1985-01-02');
        $this->lider('Zzbr Diciembre', '1985-12-30');

        $response = $this->range('2026-12-28', '2027-01-03')->assertOk();

        $this->assertSame(['Zzbr Diciembre', 'Zzbr Enero'], $this->names($response));
        $this->assertSame(['2026-12-30', '2027-01-02'], array_column($response->json('recipients'), 'birthday_date'));
    }

    public function test_feb_29_is_celebrated_on_feb_28_in_non_leap_years_and_on_feb_29_in_leap_years(): void
    {
        $this->lider('Zzbr Bisiesto', '2000-02-29');
        $this->lider('Zzbr Veintiocho', '1990-02-28');
        $this->lider('Zzbr Primero', '1990-03-01');

        $normal = $this->range('2027-02-27', '2027-03-02')->assertOk();
        $this->assertSame(['Zzbr Bisiesto', 'Zzbr Veintiocho', 'Zzbr Primero'], $this->names($normal));
        $this->assertSame(['2027-02-28', '2027-02-28', '2027-03-01'], array_column($normal->json('recipients'), 'birthday_date'));

        $leap = $this->range('2028-02-28', '2028-03-01')->assertOk();
        $this->assertSame(['Zzbr Veintiocho', 'Zzbr Bisiesto', 'Zzbr Primero'], $this->names($leap));
        $this->assertSame(['2028-02-28', '2028-02-29', '2028-03-01'], array_column($leap->json('recipients'), 'birthday_date'));
    }

    public function test_a_range_of_92_days_is_accepted_and_93_days_is_refused(): void
    {
        // 2026-12-01 .. 2027-03-02 son 92 días contados los dos extremos.
        $this->range('2026-12-01', '2027-03-02')->assertOk();

        $this->range('2026-12-01', '2027-03-03')
            ->assertStatus(422)
            ->assertJsonPath('errors.to.0', 'El rango no puede pasar de 92 días.');
    }

    public function test_an_inverted_or_malformed_range_is_refused(): void
    {
        $this->range('2026-12-10', '2026-12-01')->assertStatus(422)->assertJsonValidationErrors(['to']);
        $this->range('01/12/2026', '2026-12-05')->assertStatus(422)->assertJsonValidationErrors(['from']);
        $this->range('2026-02-30', '2026-03-05')->assertStatus(422)->assertJsonValidationErrors(['from']);
        $this->actingAs($this->admin)->getJson(self::URL)->assertStatus(422)->assertJsonValidationErrors(['from', 'to']);
    }

    public function test_a_user_limited_to_a_territory_never_sees_fichas_of_another_municipio(): void
    {
        $this->lider('Zzbr Giron', '1980-12-03');
        $this->lider('Zzbr Florida', '1980-12-03', ['geographic_unit_id' => $this->munB]);
        $this->lider('Zzbr Sin Municipio', '1980-12-03', ['geographic_unit_id' => null]);

        $limited = $this->user('giron', territory: [$this->munA]);
        $this->assertSame(['Zzbr Giron'], $this->names($this->range('2026-12-01', '2026-12-08', $limited)->assertOk()));

        // El usuario sin restricción ve las tres.
        $this->assertCount(3, $this->names($this->range('2026-12-01', '2026-12-08')));
    }

    public function test_the_root_campaign_does_not_see_the_fichas_of_its_subcampaign(): void
    {
        $this->lider('Zzbr Propia', '1980-12-03');
        $this->lider('Zzbr De La Sub', '1980-12-03', ['campaign_id' => $this->sub]);

        $this->assertSame(['Zzbr Propia'], $this->names($this->range('2026-12-01', '2026-12-08')->assertOk()));

        $subAdmin = $this->user('sub', $this->sub);
        $this->assertSame(['Zzbr De La Sub'], $this->names($this->range('2026-12-01', '2026-12-08', $subAdmin)->assertOk()));
    }

    public function test_inactive_deceased_and_minors_are_left_out_and_the_age_is_the_one_of_the_birthday(): void
    {
        $this->lider('Zzbr Adulto', '1980-12-03');
        $this->lider('Zzbr Inactivo', '1980-12-03', ['is_active' => false]);
        $this->lider('Zzbr Fallecido', '1980-12-03', ['fallecido' => true]);
        $this->lider('Zzbr Fallecido Nulo', '1980-12-03', ['fallecido' => null]);
        // Cumple 18 ese día: ya es mayor de edad. Cumple 17: menor.
        $this->lider('Zzbr Cumple Dieciocho', '2008-12-04');
        $this->lider('Zzbr Cumple Diecisiete', '2009-12-04');
        $this->lider('Zzbr Nace Este Anio', '2026-12-04');

        $this->assertSame(
            ['Zzbr Adulto', 'Zzbr Fallecido Nulo', 'Zzbr Cumple Dieciocho'],
            $this->names($this->range('2026-12-01', '2026-12-08')->assertOk())
        );
    }

    public function test_a_corrupt_birth_date_does_not_break_the_query(): void
    {
        $this->lider('Zzbr Bueno', '1980-12-03');
        DB::table('lideres')->insert(['id' => (string) Str::uuid(), 'campaign_id' => Campaign::DEFAULT_ID, 'nombre' => 'Zzbr Basura', 'fecha_nacimiento' => 'basura', 'is_active' => true]);
        DB::table('lideres')->insert(['id' => (string) Str::uuid(), 'campaign_id' => Campaign::DEFAULT_ID, 'nombre' => 'Zzbr Mes 13', 'fecha_nacimiento' => '1980-13-45', 'is_active' => true]);
        DB::table('lideres')->insert(['id' => (string) Str::uuid(), 'campaign_id' => Campaign::DEFAULT_ID, 'nombre' => 'Zzbr Vacia', 'fecha_nacimiento' => '', 'is_active' => true]);

        $this->assertSame(['Zzbr Bueno'], $this->names($this->range('2026-12-01', '2026-12-08')->assertOk()));
    }

    public function test_electoral_persons_are_not_part_of_the_query(): void
    {
        $this->lider('Zzbr Lider', '1980-12-03');
        DB::table('persons')->insert(['id' => (string) Str::uuid(), 'full_name' => 'Zzbr Persona Electoral', 'birth_date' => '1970-12-03']);

        $this->assertSame(['Zzbr Lider'], $this->names($this->range('2026-12-01', '2026-12-08')->assertOk()));
    }

    public function test_without_the_whatsapp_permission_or_campaign_the_query_is_forbidden(): void
    {
        $this->lider('Zzbr Lider', '1980-12-03');

        $sinPermiso = $this->user('sinpermiso', permissions: ['view.admin']);
        $this->range('2026-12-01', '2026-12-08', $sinPermiso)->assertForbidden();

        $sinWhatsapp = $this->user('sinwa', $this->other);
        $this->range('2026-12-01', '2026-12-08', $sinWhatsapp)->assertForbidden();

        auth()->logout();
        $this->getJson(self::URL.'?from=2026-12-01&to=2026-12-08')->assertUnauthorized();
    }

    public function test_each_birthday_carries_the_tipo_cargo_and_partido_of_the_ficha(): void
    {
        $this->lider('Zzbr Con Datos', '1980-12-03', ['tipo' => 'Líder', 'cargo' => 'Candidato Concejo 2027', 'partido' => 'Partido Zz']);
        $this->lider('Zzbr Sin Datos', '1981-12-04');

        $rows = array_column($this->range('2026-12-01', '2026-12-08')->assertOk()->json('recipients'), null, 'name');

        $this->assertSame('Líder', $rows['Zzbr Con Datos']['tipo']);
        $this->assertSame('Candidato Concejo 2027', $rows['Zzbr Con Datos']['cargo']);
        $this->assertSame('Partido Zz', $rows['Zzbr Con Datos']['partido']);
        // Without data the three keys are still there, empty: the screen, the Excel and the PDF show «—».
        $this->assertSame(['tipo' => '', 'cargo' => '', 'partido' => ''], array_intersect_key($rows['Zzbr Sin Datos'], array_flip(['tipo', 'cargo', 'partido'])));
    }

    public function test_each_birthday_carries_the_municipio_text_of_the_ficha(): void
    {
        $this->lider('Zzbr Con Municipio', '1980-12-03', ['municipio' => 'Girón']);
        $this->lider('Zzbr Sin Municipio', '1981-12-04', ['municipio' => null]);

        $rows = array_column($this->range('2026-12-01', '2026-12-08')->assertOk()->json('recipients'), null, 'name');

        $this->assertSame('Girón', $rows['Zzbr Con Municipio']['municipio']);
        $this->assertSame('', $rows['Zzbr Sin Municipio']['municipio']);
    }

    public function test_the_optional_filters_by_tipo_cargo_and_partido_narrow_the_range_and_combine_with_and(): void
    {
        $this->lider('Zzbr Rojo Concejo', '1980-12-03', ['tipo' => 'Líder', 'cargo' => 'Concejal', 'partido' => 'Partido Rojo']);
        $this->lider('Zzbr Rojo Alcalde', '1981-12-04', ['tipo' => 'Líder', 'cargo' => 'Alcalde', 'partido' => 'Partido Rojo']);
        $this->lider('Zzbr Azul Concejo', '1982-12-05', ['tipo' => 'Directorio', 'cargo' => 'Concejal', 'partido' => 'Partido Azul']);
        $base = '/admin/whatsapp/birthdays/range?from=2026-12-01&to=2026-12-08';

        $this->assertCount(3, $this->actingAs($this->admin)->getJson($base)->assertOk()->json('recipients'));
        $this->assertEqualsCanonicalizing(['Zzbr Rojo Concejo', 'Zzbr Rojo Alcalde'], $this->names($this->actingAs($this->admin)->getJson($base.'&filter_partido[]=Partido Rojo')->assertOk()));
        $this->assertEqualsCanonicalizing(['Zzbr Rojo Concejo', 'Zzbr Azul Concejo'], $this->names($this->actingAs($this->admin)->getJson($base.'&filter_cargo[]=Concejal')->assertOk()));
        $this->assertSame(['Zzbr Rojo Concejo'], $this->names($this->actingAs($this->admin)->getJson($base.'&filter_partido[]=Partido Rojo&filter_cargo[]=Concejal')->assertOk()));
        $this->assertEqualsCanonicalizing(['Zzbr Rojo Concejo', 'Zzbr Azul Concejo'], $this->names($this->actingAs($this->admin)->getJson($base.'&filter_partido[]=Partido Rojo&filter_partido[]=Partido Azul&filter_tipo[]=Directorio&filter_tipo[]=Líder&filter_cargo[]=Concejal')->assertOk()));
        $this->assertSame([], $this->names($this->actingAs($this->admin)->getJson($base.'&filter_tipo[]=Inexistente')->assertOk()));
    }

    public function test_the_filters_never_widen_the_territory_and_refuse_oversized_or_malformed_values(): void
    {
        $this->lider('Zzbr Girón', '1980-12-03', ['partido' => 'Partido Rojo']);
        $this->lider('Zzbr Otro Municipio', '1981-12-04', ['partido' => 'Partido Rojo', 'geographic_unit_id' => $this->munB]);
        $limitado = $this->user('giron-filtros', territory: [$this->munA]);
        $base = '/admin/whatsapp/birthdays/range?from=2026-12-01&to=2026-12-08';

        // A filter only narrows: the user limited to a municipio never sees the other one, whatever the filter says.
        $names = $this->names($this->actingAs($limitado)->getJson($base.'&filter_partido[]=Partido Rojo')->assertOk());
        $this->assertSame(['Zzbr Girón'], $names);

        $this->actingAs($this->admin)->getJson($base.'&filter_partido=Partido Rojo')->assertStatus(422);
        $this->actingAs($this->admin)->getJson($base.'&'.http_build_query(['filter_cargo' => array_fill(0, 51, 'x')]))->assertStatus(422);
        $this->actingAs($this->admin)->getJson($base.'&'.http_build_query(['filter_tipo' => [str_repeat('x', 256)]]))->assertStatus(422);
        $this->actingAs($this->admin)->getJson($base.'&filter_partido[][a]=b')->assertStatus(422);
    }

    public function test_the_phone_is_the_ficha_or_its_first_active_contact(): void
    {
        $sinTelefono = $this->lider('Zzbr Contacto', '1980-12-03', ['telefono' => null]);
        foreach ([['3100000001', 'inactivo', true], ['3100000002', 'activo', false], ['3100000003', 'activo', true]] as [$valor, $estado, $principal]) {
            DB::table('lider_contactos')->insert(['id' => (string) Str::uuid(), 'lider_id' => $sinTelefono, 'valor' => $valor, 'estado' => $estado, 'principal' => $principal]);
        }
        $this->lider('Zzbr Sin Nada', '1980-12-03', ['telefono' => null]);

        $phones = array_column($this->range('2026-12-01', '2026-12-08')->assertOk()->json('recipients'), 'phone', 'name');

        $this->assertSame('3100000003', $phones['Zzbr Contacto']);
        $this->assertSame('', $phones['Zzbr Sin Nada']);
    }

    public function test_over_the_limit_the_answer_is_truncated_with_the_real_total_and_keeps_the_earliest_birthdays(): void
    {
        config(['services.n8n.birthday_range_limit' => 3]);
        foreach (['03', '04', '05', '06', '07'] as $day) {
            $this->lider("Zzbr Dia {$day}", "1980-12-{$day}");
        }

        $response = $this->range('2026-12-01', '2026-12-08')->assertOk();

        $this->assertTrue($response->json('truncated'));
        $this->assertSame(5, $response->json('total'));
        $this->assertSame(3, $response->json('shown'));
        $this->assertSame(3, $response->json('limit'));
        $this->assertSame(['Zzbr Dia 03', 'Zzbr Dia 04', 'Zzbr Dia 05'], $this->names($response));
    }

    public function test_whatsapp_record_follows_the_birthday_history_criteria(): void
    {
        $enviado = $this->lider('Zzbr Enviado', '1980-12-03');
        $this->lider('Zzbr Sin Envio', '1980-12-03');
        $otraCampania = $this->lider('Zzbr Envio Otra Campana', '1980-12-03');
        $noCumple = $this->lider('Zzbr Envio No Cumple', '1980-12-03');
        $ambiguo = $this->lider('Zzbr Ambiguo', '1980-12-03');
        DB::table('persons')->insert(['id' => $ambiguo, 'full_name' => 'Zzbr Persona Mismo Id']);

        $send = fn (string $campaign, string $type, string $personId) => DB::table('whatsapp_send_recipients')->insert([
            'whatsapp_send_id' => DB::table('whatsapp_sends')->insertGetId(['campaign_id' => $campaign, 'campaign_type' => $type, 'campaign_date' => '2025-12-03']),
            'person_id' => $personId, 'name' => 'x', 'phone' => '3000000000', 'status' => 'enviado',
        ]);
        $send(Campaign::DEFAULT_ID, 'birthday', $enviado);
        $send($this->sub, 'birthday', $otraCampania);
        $send(Campaign::DEFAULT_ID, 'event', $noCumple);
        $send(Campaign::DEFAULT_ID, 'birthday', $ambiguo);

        $response = $this->range('2026-12-01', '2026-12-08')->assertOk();
        $records = array_column($response->json('recipients'), 'whatsapp_record', 'name');

        ksort($records);
        $this->assertSame([
            'Zzbr Ambiguo' => false,
            'Zzbr Enviado' => true,
            'Zzbr Envio No Cumple' => false,
            'Zzbr Envio Otra Campana' => false,
            'Zzbr Sin Envio' => false,
        ], $records);
        $this->assertSame(1, $response->json('with_whatsapp_record'));
        $this->assertSame(4, $response->json('without_whatsapp_record'));
    }
}
