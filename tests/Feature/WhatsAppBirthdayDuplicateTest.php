<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

// The birthday greeting goes out once per campaign and day: a second send asks first (409 duplicado) and only
// confirmar_repetido=1 sends it again. Two requests at once cannot both create a send.
class WhatsAppBirthdayDuplicateTest extends TestCase
{
    private const WEBHOOK = 'https://n8n.test/webhook';

    private string $campY;

    private User $adminCd;

    private User $adminY;

    private int $birthdayCd;

    private int $normalCd;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        // 10:30 in Bogotá (UTC-5).
        Carbon::setTestNow(Carbon::parse('2026-12-01 15:30:00', 'UTC'));
        config(['services.n8n.whatsapp_webhook' => self::WEBHOOK]);
        $this->createSchema();

        DB::table('campaigns')->insert([
            ['id' => Campaign::DEFAULT_ID, 'name' => 'Centro Democrático', 'slug' => 'centro-democratico', 'parent_id' => null, 'whatsapp_enabled' => true],
            ['id' => $this->campY = (string) Str::uuid(), 'name' => 'Otra', 'slug' => 'otra', 'parent_id' => null, 'whatsapp_enabled' => true],
        ]);
        $role = Role::create(['code' => 'R02_ADMIN_FUNCIONAL', 'name' => 'Admin', 'level' => 4])->id;
        $this->adminCd = $this->user('admin-cd', Campaign::DEFAULT_ID, $role);
        $this->adminY = $this->user('admin-y', $this->campY, $role);

        $this->lider(Campaign::DEFAULT_ID, 'Ana CD');
        $this->lider(Campaign::DEFAULT_ID, 'Beto CD');
        $this->lider($this->campY, 'Ceci Y');
        $this->birthdayCd = $this->template(Campaign::DEFAULT_ID, 'oscarfc');
        $this->normalCd = $this->template(Campaign::DEFAULT_ID, 'aviso_general');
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
            foreach (['nombre', 'telefono', 'municipio', 'partido', 'cargo', 'provincia', 'tipo', 'profesion', 'barrio'] as $col) {
                $t->string($col)->nullable();
            }
            $t->date('fecha_nacimiento')->nullable();
            $t->boolean('is_active')->default(true);
            $t->boolean('fallecido')->default(false);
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

    private function user(string $key, string $campaignId, string $roleId): User
    {
        $user = User::create([
            'name' => "Usuario {$key}", 'email' => "{$key}@test.local", 'password' => 'secret123',
            'role_id' => $roleId, 'permissions' => ['view.admin', 'write.data', 'send.whatsapp'],
        ]);
        $user->forceFill(['campaign_id' => $campaignId])->save();

        return $user->fresh();
    }

    private int $nextPhone = 0;

    // Each ficha has its OWN phone: one phone is one message (the selection dedupes by phone), so fichas that share a number would
    // count as a single recipient and these tests are about distinct recipients.
    private function lider(string $campaignId, string $nombre): void
    {
        DB::table('lideres')->insert([
            'id' => (string) Str::uuid(), 'campaign_id' => $campaignId, 'nombre' => $nombre,
            'telefono' => '30011122'.str_pad((string) (++$this->nextPhone), 2, '0', STR_PAD_LEFT), 'is_active' => true,
        ]);
    }

    private function template(string $campaignId, string $metaName): int
    {
        return DB::table('whatsapp_templates')->insertGetId([
            'name' => $metaName, 'meta_name' => $metaName, 'body_text' => 'Hola', 'language' => 'es',
            'is_active' => true, 'campaign_id' => $campaignId, 'filters' => '[]',
        ]);
    }

    // A send already in the table: $recipients people, created at $createdAt (UTC).
    private function previousSend(string $campaignId, string $campaignDate, int $recipients, string $createdAt = '2026-12-01 13:05:00'): int
    {
        $templateId = DB::table('whatsapp_templates')->where('campaign_id', $campaignId)->where('meta_name', 'oscarfc')->value('id')
            ?? $this->template($campaignId, 'oscarfc');
        $id = DB::table('whatsapp_sends')->insertGetId([
            'template_id' => $templateId, 'campaign_type' => 'birthday', 'campaign_date' => $campaignDate,
            'campaign_id' => $campaignId, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        for ($i = 0; $i < $recipients; $i++) {
            DB::table('whatsapp_send_recipients')->insert([
                'whatsapp_send_id' => $id, 'name' => "Persona {$i}", 'phone' => '3000000000', 'status' => 'enviado',
            ]);
        }

        return $id;
    }

    private function send(User $actor, int $templateId, array $extra = [])
    {
        return $this->actingAs($actor)->postJson('/admin/whatsapp/prepare', [
            'template_id' => $templateId, 'source' => 'lideres', 'select_all_matching' => true, ...$extra,
        ]);
    }

    private function sendsOf(string $campaignId): int
    {
        return DB::table('whatsapp_sends')->where('campaign_id', $campaignId)->count();
    }

    private function historySend(string $campaignType, int $templateId): int
    {
        return DB::table('whatsapp_sends')->insertGetId([
            'template_id' => $templateId,
            'campaign_type' => $campaignType,
            'campaign_date' => '2026-12-01',
            'campaign_id' => Campaign::DEFAULT_ID,
        ]);
    }

    private function historyRecipient(int $sendId, string $personId, string $name): int
    {
        return DB::table('whatsapp_send_recipients')->insertGetId([
            'whatsapp_send_id' => $sendId,
            'person_id' => $personId,
            'name' => $name,
            'phone' => '3001112233',
            'status' => 'error',
        ]);
    }

    private function fichaRecords(string $votanteId, string $liderId, string $personId, string $ambiguousId): void
    {
        foreach ([
            [$votanteId, 'Votante', 'votante'],
            [$liderId, 'Líder', 'directorio'],
            [$ambiguousId, 'Ambigua', 'directorio'],
        ] as [$id, $nombre, $tipo]) {
            DB::table('lideres')->insert([
                'id' => $id,
                'campaign_id' => Campaign::DEFAULT_ID,
                'nombre' => $nombre,
                'tipo' => $tipo,
                'fecha_nacimiento' => '1990-12-01',
                'is_active' => true,
                'fallecido' => false,
            ]);
        }

        foreach ([[$personId, 'Persona'], [$ambiguousId, 'Ambigua']] as [$id, $name]) {
            DB::table('persons')->insert([
                'id' => $id,
                'full_name' => $name,
                'birth_date' => '1990-12-01',
            ]);
        }
    }

    public function test_event_history_resolves_source_and_keeps_ambiguous_recipients_unopenable(): void
    {
        $votanteId = (string) Str::uuid();
        $liderId = (string) Str::uuid();
        $personId = (string) Str::uuid();
        $ambiguousId = (string) Str::uuid();
        $this->fichaRecords($votanteId, $liderId, $personId, $ambiguousId);

        $sendId = $this->historySend('event', $this->template(Campaign::DEFAULT_ID, 'invitacion_evento'));
        $recipientIds = [
            'Votante' => $this->historyRecipient($sendId, $votanteId, 'Votante'),
            'Líder' => $this->historyRecipient($sendId, $liderId, 'Líder'),
            'Persona' => $this->historyRecipient($sendId, $personId, 'Persona'),
            'Ambigua' => $this->historyRecipient($sendId, $ambiguousId, 'Ambigua'),
        ];

        $recipients = collect($this->actingAs($this->adminCd)
            ->getJson('/admin/whatsapp/events/history?date=2026-12-01')
            ->assertOk()
            ->json('recipients'))->keyBy('name');

        $this->assertSame($recipientIds['Votante'], $recipients['Votante']['id']);
        $this->assertSame($votanteId, $recipients['Votante']['person_id']);
        $this->assertSame('lideres', $recipients['Votante']['person_source']);
        $this->assertSame('votante', $recipients['Votante']['person_type']);
        $this->assertSame('lideres', $recipients['Líder']['person_source']);
        $this->assertSame('lider', $recipients['Líder']['person_type']);
        $this->assertSame('persons', $recipients['Persona']['person_source']);
        $this->assertSame('persona', $recipients['Persona']['person_type']);
        $this->assertSame($ambiguousId, $recipients['Ambigua']['person_id']);
        $this->assertNull($recipients['Ambigua']['person_source']);
        $this->assertNull($recipients['Ambigua']['person_type']);
    }

    public function test_birthday_history_includes_source_for_resolved_records_and_keeps_ambiguous_filter(): void
    {
        $votanteId = (string) Str::uuid();
        $liderId = (string) Str::uuid();
        $personId = (string) Str::uuid();
        $ambiguousId = (string) Str::uuid();
        $this->fichaRecords($votanteId, $liderId, $personId, $ambiguousId);

        $sendId = $this->historySend('birthday', $this->birthdayCd);
        $this->historyRecipient($sendId, $votanteId, 'Votante');
        $this->historyRecipient($sendId, $liderId, 'Líder');
        $this->historyRecipient($sendId, $personId, 'Persona');
        $this->historyRecipient($sendId, $ambiguousId, 'Ambigua');

        $recipients = collect($this->actingAs($this->adminCd)
            ->getJson('/admin/whatsapp/birthdays/history?date=2026-12-01')
            ->assertOk()
            ->json('recipients'))->keyBy('name');

        $this->assertSame('lideres', $recipients['Votante']['person_source']);
        $this->assertSame('votante', $recipients['Votante']['person_type']);
        $this->assertSame('lideres', $recipients['Líder']['person_source']);
        $this->assertSame('persons', $recipients['Persona']['person_source']);
        $this->assertSame(3, $recipients->count());
        $this->assertArrayNotHasKey('Ambigua', $recipients->all());
    }

    public function test_the_first_birthday_send_of_the_day_goes_out_as_before(): void
    {
        Http::fake([self::WEBHOOK => Http::response(['ok' => true])]);

        $this->send($this->adminCd, $this->birthdayCd)->assertOk()->assertJsonPath('recipients_count', 2);

        $send = DB::table('whatsapp_sends')->sole();
        $this->assertSame('birthday', $send->campaign_type);
        $this->assertSame('2026-12-01', Carbon::parse($send->campaign_date)->toDateString());
        Http::assertSentCount(1);
    }

    public function test_a_second_birthday_send_the_same_day_asks_first_and_creates_nothing(): void
    {
        Http::fake();
        $this->previousSend(Campaign::DEFAULT_ID, '2026-12-01', 234);

        $this->send($this->adminCd, $this->birthdayCd)->assertStatus(409)->assertExactJson([
            'success' => false,
            'duplicado' => true,
            'message' => 'Ya se envió el saludo de cumpleaños de hoy a 234 personas (a las 08:05). ¿Enviarlo de nuevo?',
            'enviados' => 234,
            'hora' => '08:05',
        ]);

        $this->assertSame(1, $this->sendsOf(Campaign::DEFAULT_ID));
        $this->assertSame(234, DB::table('whatsapp_send_recipients')->count());
        Http::assertNothingSent();
    }

    public function test_two_sends_in_a_row_create_one_send_and_call_n8n_once(): void
    {
        Http::fake([self::WEBHOOK => Http::response(['ok' => true])]);

        $this->send($this->adminCd, $this->birthdayCd)->assertOk();
        $this->send($this->adminCd, $this->birthdayCd)->assertStatus(409)
            ->assertJsonPath('duplicado', true)->assertJsonPath('enviados', 2)->assertJsonPath('hora', '10:30');

        $this->assertSame(1, $this->sendsOf(Campaign::DEFAULT_ID));
        Http::assertSentCount(1);
    }

    public function test_confirming_sends_it_again(): void
    {
        Http::fake([self::WEBHOOK => Http::response(['ok' => true])]);
        $this->previousSend(Campaign::DEFAULT_ID, '2026-12-01', 234);

        $this->send($this->adminCd, $this->birthdayCd, ['confirmar_repetido' => '1'])->assertOk()->assertJsonPath('recipients_count', 2);

        $this->assertSame(2, $this->sendsOf(Campaign::DEFAULT_ID));
        Http::assertSentCount(1);
    }

    public function test_the_warning_counts_everyone_greeted_today_across_sends(): void
    {
        Http::fake([self::WEBHOOK => Http::response(['ok' => true])]);
        $this->previousSend(Campaign::DEFAULT_ID, '2026-12-01', 234);
        $this->previousSend(Campaign::DEFAULT_ID, '2026-12-01', 2);

        $this->send($this->adminCd, $this->birthdayCd)->assertStatus(409)->assertJsonPath('enviados', 236);
        Http::assertNothingSent();
    }

    public function test_another_campaigns_send_today_does_not_count(): void
    {
        Http::fake([self::WEBHOOK => Http::response(['ok' => true])]);
        $this->previousSend($this->campY, '2026-12-01', 50);

        $this->send($this->adminCd, $this->birthdayCd)->assertOk();

        $this->assertSame(1, $this->sendsOf(Campaign::DEFAULT_ID));
        Http::assertSentCount(1);
    }

    public function test_the_other_campaign_is_still_asked_about_its_own_send(): void
    {
        Http::fake();
        $this->previousSend($this->campY, '2026-12-01', 1, '2026-12-01 20:45:00');

        $templateY = DB::table('whatsapp_templates')->where('campaign_id', $this->campY)->value('id');
        $this->send($this->adminY, $templateY)->assertStatus(409)
            ->assertJsonPath('message', 'Ya se envió el saludo de cumpleaños de hoy a 1 persona (a las 15:45). ¿Enviarlo de nuevo?');
        Http::assertNothingSent();
    }

    public function test_yesterdays_send_does_not_count(): void
    {
        Http::fake([self::WEBHOOK => Http::response(['ok' => true])]);
        $this->previousSend(Campaign::DEFAULT_ID, '2026-11-30', 234, '2026-11-30 13:05:00');

        $this->send($this->adminCd, $this->birthdayCd)->assertOk();

        $this->assertSame(2, $this->sendsOf(Campaign::DEFAULT_ID));
    }

    // At 21:00 in Bogotá it is already the next day in UTC: today is Bogotá's day, as the send records it.
    public function test_the_day_is_bogotas_not_utcs(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 02:00:00', 'UTC'));
        Http::fake();
        $this->previousSend(Campaign::DEFAULT_ID, '2026-12-01', 3);

        $this->send($this->adminCd, $this->birthdayCd)->assertStatus(409)->assertJsonPath('duplicado', true);
        Http::assertNothingSent();
    }

    // n8n's daily list with nobody in it (the campaign had no birthdays) greeted no one: it does not block.
    public function test_a_send_without_recipients_does_not_count(): void
    {
        Http::fake([self::WEBHOOK => Http::response(['ok' => true])]);
        $this->previousSend(Campaign::DEFAULT_ID, '2026-12-01', 0);

        $this->send($this->adminCd, $this->birthdayCd)->assertOk();
    }

    // A send n8n refused is deleted: the next try is not a duplicate.
    public function test_a_send_that_n8n_refused_does_not_count(): void
    {
        Http::fake([self::WEBHOOK => Http::sequence()->push('error', 500)->push(['ok' => true])]);

        $this->send($this->adminCd, $this->birthdayCd)->assertStatus(502);
        $this->send($this->adminCd, $this->birthdayCd)->assertOk();

        $this->assertSame(1, $this->sendsOf(Campaign::DEFAULT_ID));
    }

    public function test_a_normal_template_is_sent_twice_without_asking(): void
    {
        Http::fake([self::WEBHOOK => Http::response(['ok' => true])]);

        $this->send($this->adminCd, $this->normalCd)->assertOk();
        $this->send($this->adminCd, $this->normalCd)->assertOk();

        $this->assertSame(2, $this->sendsOf(Campaign::DEFAULT_ID));
        $this->assertSame([null, null], DB::table('whatsapp_sends')->pluck('campaign_type')->all());
    }

    // The other request of a double click arrives while the first still holds the lock: it creates nothing.
    public function test_a_request_while_another_is_sending_creates_nothing(): void
    {
        Http::fake([self::WEBHOOK => Http::response(['ok' => true])]);
        $lock = Cache::lock('whatsapp-cumpleanos:'.Campaign::DEFAULT_ID.':2026-12-01', 120);
        $this->assertTrue($lock->get());

        $this->send($this->adminCd, $this->birthdayCd, ['confirmar_repetido' => '1'])->assertStatus(409)
            ->assertJsonPath('success', false)->assertJsonPath('en_curso', true)
            ->assertJsonPath('message', 'Ya se está preparando el saludo de cumpleaños de hoy. Espera unos segundos y revisa el historial.');
        $this->assertSame(0, $this->sendsOf(Campaign::DEFAULT_ID));
        Http::assertNothingSent();

        $lock->release();
        $this->send($this->adminCd, $this->birthdayCd)->assertOk();
        $this->assertSame(1, $this->sendsOf(Campaign::DEFAULT_ID));
    }

    // The lock is freed after every answer, also an error: a later send is not stuck behind it.
    public function test_the_lock_is_released_after_a_duplicate_answer_and_after_a_failure(): void
    {
        $isFree = function () {
            $lock = Cache::lock('whatsapp-cumpleanos:'.Campaign::DEFAULT_ID.':2026-12-01', 1);
            $this->assertTrue($lock->get());
            $lock->release();
        };

        Http::fake(fn () => throw new \RuntimeException('n8n caído'));
        $this->send($this->adminCd, $this->birthdayCd)->assertStatus(502);
        $isFree();

        $this->previousSend(Campaign::DEFAULT_ID, '2026-12-01', 5);
        $this->send($this->adminCd, $this->birthdayCd)->assertStatus(409);
        $isFree();
    }
}
