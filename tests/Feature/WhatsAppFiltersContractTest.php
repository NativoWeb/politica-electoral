<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

// Contract of the manual send (prepare): filters as text or as a list, the minimum of referidos, the platform persons,
// the campaign type of a send and the Christmas history. Synthetic data only.
class WhatsAppFiltersContractTest extends TestCase
{
    private User $admin;

    private int $templateId;

    private int $nextPhone = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Carbon::setTestNow(Carbon::parse('2026-12-20 15:00:00', 'UTC'));
        config(['services.n8n.whatsapp_webhook' => 'https://n8n.test/webhook']);
        Http::fake(['https://n8n.test/*' => Http::response(['ok' => true])]);
        $this->createSchema();

        DB::table('campaigns')->insert([
            'id' => Campaign::DEFAULT_ID, 'name' => 'Centro Democrático', 'slug' => 'centro-democratico', 'parent_id' => null,
            'whatsapp_enabled' => true,
        ]);
        $role = Role::create(['code' => 'R02_ADMIN_FUNCIONAL', 'name' => 'Admin', 'level' => 4])->id;
        $this->admin = $this->user('admin', $role, ['view.admin', 'write.data', 'send.whatsapp']);
        $this->templateId = $this->template('general', ['municipio', 'partido', 'referidos']);

        // 5 fichas: L1 has 3 referidos (R1..R3 name its cédula); everyone else has 0.
        $this->lider('Lider Uno', 'Bucaramanga', 'Partido A', '1001', null);
        $this->lider('Lider Dos', 'Giron', 'Partido B', '1002', null);
        foreach (['R1', 'R2', 'R3'] as $name) {
            $this->lider("Referido {$name}", 'Bucaramanga', 'Partido B', null, '1001');
        }
        $this->person('Persona Plataforma', '3105550001');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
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
            foreach (['nombre', 'telefono', 'municipio', 'partido', 'cargo', 'provincia', 'tipo', 'profesion', 'barrio', 'cedula', 'referente_documento'] as $col) {
                $t->string($col)->nullable();
            }
            $t->date('fecha_nacimiento')->nullable();
            $t->boolean('is_active')->default(true);
            $t->boolean('fallecido')->default(false);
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
        Schema::create('persons', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('full_name');
            $t->date('birth_date')->nullable();
            $t->string('identity_status')->nullable();
            $t->uuid('merged_into_id')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('person_contact_points', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('person_id');
            $t->string('type');
            $t->string('value_raw')->nullable();
            $t->string('value_normalized')->nullable();
            $t->boolean('is_current')->default(true);
        });
        Schema::create('candidacies', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('person_id')->nullable();
            $t->uuid('contest_id')->nullable();
            $t->uuid('electoral_list_id')->nullable();
            $t->timestamp('outcome_date')->nullable();
        });
        Schema::create('whatsapp_templates', function (Blueprint $t) {
            $t->id();
            foreach (['name', 'meta_name', 'body_text', 'header_type', 'header_text', 'language', 'category', 'description'] as $col) {
                $t->string($col)->nullable();
            }
            $t->json('variables')->nullable();
            $t->json('filters')->nullable();
            $t->boolean('is_active')->default(true);
            $t->uuid('campaign_id')->default(Campaign::DEFAULT_ID);
            $t->timestamps();
        });
        Schema::create('whatsapp_sends', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('template_id');
            $t->string('campaign_type')->nullable();
            $t->date('campaign_date')->nullable();
            $t->uuid('campaign_id')->default(Campaign::DEFAULT_ID);
            $t->string('image_url')->nullable();
            $t->timestamps();
        });
        Schema::create('whatsapp_send_recipients', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('whatsapp_send_id');
            $t->uuid('person_id')->nullable();
            $t->string('name')->nullable();
            $t->string('phone')->nullable();
            $t->string('status')->nullable();
            $t->string('error_reason')->nullable();
            $t->text('message_text')->nullable();
            $t->string('image_url')->nullable();
            $t->timestamps();
        });
    }

    private function user(string $key, string $roleId, array $permissions): User
    {
        $user = User::create([
            'name' => "Usuario {$key}", 'email' => "{$key}@test.local", 'password' => 'secret123',
            'role_id' => $roleId, 'permissions' => $permissions,
        ]);
        $user->forceFill(['campaign_id' => Campaign::DEFAULT_ID])->save();

        return $user->fresh();
    }

    private function template(string $metaName, array $filters = []): int
    {
        return DB::table('whatsapp_templates')->insertGetId([
            'name' => $metaName, 'meta_name' => $metaName, 'body_text' => 'Hola', 'language' => 'es',
            'is_active' => true, 'campaign_id' => Campaign::DEFAULT_ID, 'filters' => json_encode($filters),
        ]);
    }

    private function lider(string $nombre, string $municipio, string $partido, ?string $cedula, ?string $referente): void
    {
        DB::table('lideres')->insert([
            'id' => (string) Str::uuid(), 'campaign_id' => Campaign::DEFAULT_ID, 'nombre' => $nombre, 'municipio' => $municipio,
            'partido' => $partido, 'cedula' => $cedula, 'referente_documento' => $referente, 'tipo' => 'directorio',
            'telefono' => '30011122'.str_pad((string) (++$this->nextPhone), 2, '0', STR_PAD_LEFT), 'is_active' => true,
        ]);
    }

    private function person(string $name, string $phone): void
    {
        $id = (string) Str::uuid();
        DB::table('persons')->insert(['id' => $id, 'full_name' => $name]);
        DB::table('person_contact_points')->insert([
            'id' => (string) Str::uuid(), 'person_id' => $id, 'type' => 'mobile', 'value_raw' => $phone, 'is_current' => true,
        ]);
    }

    private function prepare(array $extra = [], ?int $templateId = null)
    {
        return $this->actingAs($this->admin)->postJson('/admin/whatsapp/prepare', [
            'template_id' => $templateId ?? $this->templateId, 'select_all_matching' => true, ...$extra,
        ]);
    }

    private function recipientNames(): array
    {
        return DB::table('whatsapp_send_recipients')->orderBy('id')->pluck('name')->all();
    }

    private function clearSends(): void
    {
        DB::table('whatsapp_sends')->delete();
        DB::table('whatsapp_send_recipients')->delete();
    }

    public function test_without_a_minimum_the_send_reaches_fichas_and_persons(): void
    {
        $this->prepare()->assertOk()->assertJsonPath('recipients_count', 6);
        $this->assertContains('Persona Plataforma', $this->recipientNames());
    }

    public function test_a_minimum_of_referidos_leaves_the_platform_persons_out_of_the_send(): void
    {
        $this->prepare(['filter_referidos' => 3])->assertOk()->assertJsonPath('recipients_count', 1);

        $this->assertSame(['Lider Uno'], $this->recipientNames());
    }

    public function test_a_minimum_of_zero_filters_nobody_out_persons_included(): void
    {
        $this->prepare(['filter_referidos' => 0])->assertOk()->assertJsonPath('recipients_count', 6);
    }

    public function test_the_minimum_also_leaves_persons_out_when_the_fichas_are_picked_by_hand(): void
    {
        $lider = DB::table('lideres')->where('nombre', 'Lider Uno')->value('id');
        $personId = DB::table('persons')->value('id');

        $this->actingAs($this->admin)->postJson('/admin/whatsapp/prepare', [
            'template_id' => $this->templateId, 'contact_ids' => [$lider, $personId], 'filter_referidos' => 3,
        ])->assertOk()->assertJsonPath('recipients_count', 1);
        $this->assertSame(['Lider Uno'], $this->recipientNames());
    }

    public function test_an_invalid_minimum_is_refused_with_422_and_creates_nothing(): void
    {
        foreach ([-1, 'abc', '1.5', 99999999999, 50001] as $bad) {
            $this->prepare(['filter_referidos' => $bad])->assertStatus(422)->assertJsonValidationErrors('filter_referidos');
        }

        $this->assertSame(0, DB::table('whatsapp_sends')->count());
        Http::assertNothingSent();
    }

    public function test_blank_values_are_no_filter_whether_text_list_or_null(): void
    {
        foreach (['   ', ['', '  '], [''], '', []] as $blank) {
            $this->prepare(['filter_municipio' => $blank])->assertOk()->assertJsonPath('recipients_count', 6);
            $this->clearSends();
        }
    }

    public function test_a_filter_that_is_neither_text_nor_a_list_of_texts_is_refused(): void
    {
        $this->prepare(['filter_municipio' => [['x']]])->assertStatus(422)->assertJsonValidationErrors('filter_municipio.0');
        $this->assertSame(0, DB::table('whatsapp_sends')->count());
    }

    public function test_the_navidad_template_saves_a_christmas_send_and_keeps_the_n8n_payload(): void
    {
        $id = $this->template('navidad_jojo');

        $this->prepare([], $id)->assertOk();

        $send = DB::table('whatsapp_sends')->first();
        $this->assertSame('christmas', $send->campaign_type);
        $this->assertStringStartsWith('2026-12-20', $send->campaign_date);
        Http::assertSent(fn ($request) => $request->url() === 'https://n8n.test/webhook'
            && $request['template']['meta_name'] === 'navidad_jojo'
            && $request['send_id'] === $send->id
            && count($request['recipients']) === 6);
    }

    public function test_a_normal_template_leaves_the_campaign_type_empty(): void
    {
        $this->prepare()->assertOk();

        $send = DB::table('whatsapp_sends')->first();
        $this->assertNull($send->campaign_type);
        $this->assertNull($send->campaign_date);
    }

    private function seedSend(?string $campaignType, string $templateMeta, string $date, string $campaignId = Campaign::DEFAULT_ID, int $recipients = 2): int
    {
        $templateId = DB::table('whatsapp_templates')->where('meta_name', $templateMeta)->where('campaign_id', $campaignId)->value('id')
            ?? DB::table('whatsapp_templates')->insertGetId([
                'name' => $templateMeta, 'meta_name' => $templateMeta, 'body_text' => 'x', 'is_active' => true, 'campaign_id' => $campaignId, 'filters' => '[]',
            ]);
        $id = DB::table('whatsapp_sends')->insertGetId([
            'template_id' => $templateId, 'campaign_type' => $campaignType, 'campaign_date' => $date, 'campaign_id' => $campaignId,
        ]);
        $rows = [];
        for ($i = 0; $i < $recipients; $i++) {
            $rows[] = ['whatsapp_send_id' => $id, 'name' => "{$campaignType} {$campaignId} {$i}", 'phone' => '3000000000', 'status' => $i % 2 ? 'leido' : 'enviado'];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('whatsapp_send_recipients')->insert($chunk);
        }

        return $id;
    }

    public function test_the_christmas_history_shows_only_this_campaigns_christmas_sends_of_the_day(): void
    {
        $other = (string) Str::uuid();
        DB::table('campaigns')->insert(['id' => $other, 'name' => 'Otra', 'slug' => 'otra', 'whatsapp_enabled' => true]);

        $mine = $this->seedSend('christmas', 'navidad_jojo', '2026-12-20');
        $this->seedSend('christmas', 'navidad_jojo', '2026-12-20', $other);
        $this->seedSend('christmas', 'navidad_jojo', '2026-12-19');
        $this->seedSend('birthday', 'oscarfc', '2026-12-20');
        $this->seedSend('event', 'invitacion_evento', '2026-12-20');
        $this->seedSend(null, 'navidad_jojo', '2026-12-20');

        $json = $this->actingAs($this->admin)->getJson('/admin/whatsapp/christmas/history?date=2026-12-20')->assertOk()->json();

        $this->assertSame(1, $json['campaigns_count']);
        $this->assertSame(2, $json['recipients_count']);
        $this->assertFalse($json['truncated']);
        $this->assertSame(1, $json['summary']['enviado']);
        $this->assertSame(1, $json['summary']['leido']);
        $this->assertSame([$mine, $mine], array_column($json['recipients'], 'send_id'));
        $this->assertSame(
            ['christmas '.Campaign::DEFAULT_ID.' 0', 'christmas '.Campaign::DEFAULT_ID.' 1'],
            array_column($json['recipients'], 'name')
        );
    }

    public function test_a_huge_christmas_send_lists_at_most_5000_rows_but_counts_them_all(): void
    {
        $this->seedSend('christmas', 'navidad_jojo', '2026-12-20', Campaign::DEFAULT_ID, 5003);

        $json = $this->actingAs($this->admin)->getJson('/admin/whatsapp/christmas/history?date=2026-12-20')->assertOk()->json();

        $this->assertTrue($json['truncated']);
        $this->assertCount(5000, $json['recipients']);
        $this->assertSame(5003, $json['recipients_count']);
        $this->assertSame(2502, $json['summary']['enviado']);
        $this->assertSame(2501, $json['summary']['leido']);
    }

    public function test_the_christmas_history_requires_the_send_whatsapp_permission(): void
    {
        $sinPermiso = $this->user('sin-permiso', Role::first()->id, ['view.admin']);

        $this->actingAs($sinPermiso)->getJson('/admin/whatsapp/christmas/history?date=2026-12-20')->assertForbidden();
    }

    public function test_the_christmas_history_refuses_a_bad_date(): void
    {
        $this->actingAs($this->admin)->getJson('/admin/whatsapp/christmas/history?date=20-12-2026')->assertStatus(422);
    }
}
