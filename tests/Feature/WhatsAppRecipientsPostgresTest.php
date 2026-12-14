<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

// Opt-in: the WhatsApp screen with tens of thousands of lideres: filters and pages in SQL, and "select all that match"
// counted before reading, with a cap per send.
// RUN_PGSQL_TESTS=1 DB_CONNECTION=pgsql DB_DATABASE=politica_electoral php artisan test --filter=WhatsAppRecipientsPostgresTest
class WhatsAppRecipientsPostgresTest extends TestCase
{
    use DatabaseTransactions;

    private const MUNICIPIO = 'Municipio WhatsApp Paginado PG';

    private string $mun;

    private int $templateId;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        if (! env('RUN_PGSQL_TESTS') || DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Opt-in: set RUN_PGSQL_TESTS=1 and DB_CONNECTION=pgsql against a local database.');
        }

        $this->withoutVite();
        DB::table('campaigns')->where('id', Campaign::DEFAULT_ID)->update(['whatsapp_enabled' => true]);
        $this->mun = (string) Str::uuid();
        DB::table('geographic_units')->insert(['id' => $this->mun, 'type' => 'municipality', 'canonical_name' => self::MUNICIPIO]);
        $this->templateId = (int) DB::table('whatsapp_templates')->insertGetId([
            'name' => 'Plantilla paginada', 'meta_name' => 'pag_pg_'.Str::random(6), 'body_text' => 'Hola {{1}}',
            'language' => 'es', 'is_active' => true, 'filters' => json_encode(['municipio']),
            'campaign_id' => Campaign::DEFAULT_ID, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->user = User::create([
            'name' => 'WhatsApp PG', 'email' => 'wa-pg-'.Str::random(8).'@test.local', 'password' => 'secret123',
            'role_id' => Role::where('code', 'R02_ADMIN_FUNCIONAL')->value('id'),
            'permissions' => ['view.admin', 'view.mapa', 'view.votantes', 'write.data', 'send.whatsapp'],
        ]);
        $this->user->forceFill(['campaign_id' => Campaign::DEFAULT_ID])->save();

        $rows = [];
        for ($i = 0; $i < 120; $i++) {
            $rows[] = [
                'id' => (string) Str::uuid(), 'campaign_id' => Campaign::DEFAULT_ID, 'geographic_unit_id' => $this->mun,
                'nombre' => sprintf('Zzwa Persona %03d', $i), 'municipio' => self::MUNICIPIO, 'tipo' => 'votante',
                'telefono' => '3009'.str_pad((string) $i, 6, '0', STR_PAD_LEFT), 'is_active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ];
        }
        DB::table('lideres')->insert($rows);
    }

    private function screen(array $query = []): array
    {
        return $this->actingAs($this->user)->get('/admin/whatsapp?'.http_build_query([
            'source' => 'lideres', 'template_id' => $this->templateId, 'filter_municipio' => 'whatsapp paginado', ...$query,
        ]))->assertOk()->viewData('page')['props'];
    }

    private function prepare()
    {
        return $this->actingAs($this->user)->postJson('/admin/whatsapp/prepare', [
            'template_id' => $this->templateId, 'select_all_matching' => true, 'source' => 'lideres',
            'filter_municipio' => 'whatsapp paginado',
        ]);
    }

    public function test_a_birthday_day_with_a_leading_zero_is_accepted(): void
    {
        // The screen sends the day of a date input («2026-12-01»): «01» used to fail «birth day debe ser un número entero».
        $this->actingAs($this->user)->postJson('/admin/whatsapp/prepare', [
            'template_id' => $this->templateId, 'select_all_matching' => true, 'source' => 'lideres',
            'filter_municipio' => 'whatsapp paginado', 'birth_month' => '12', 'birth_day' => '01',
        ])->assertJsonMissingValidationErrors(['birth_day', 'birth_month']);
    }

    public function test_the_screen_filters_and_pages_the_lideres_in_sql(): void
    {
        $first = $this->screen();

        $this->assertSame(120, $first['contacts']['total']);
        $this->assertSame('todos', $first['filters']['source']);
        $this->assertCount(10, $first['contacts']['data']);
        $this->assertSame('Zzwa Persona 000', $first['contacts']['data'][0]['name']);
        $this->assertSame('Zzwa Persona 009', $first['contacts']['data'][9]['name']);
        $this->assertSame('3009000000', $first['contacts']['data'][0]['phone']);
        $this->assertSame(self::MUNICIPIO, $first['contacts']['data'][0]['municipio']);
        $this->assertContains(self::MUNICIPIO, $first['filter_options']['municipio']);

        $second = $this->screen(['page' => 2]);
        $this->assertCount(10, $second['contacts']['data']);
        $this->assertSame('Zzwa Persona 010', $second['contacts']['data'][0]['name']);
        $this->assertSame('Zzwa Persona 019', $second['contacts']['data'][9]['name']);
    }

    public function test_select_all_over_the_cap_is_refused_before_reading_the_fichas(): void
    {
        config(['services.n8n.whatsapp_max_recipients' => 50, 'services.n8n.whatsapp_webhook' => 'https://n8n.test/webhook']);
        Http::fake();

        $this->prepare()->assertStatus(422)->assertJsonPath('message', 'Son 120 destinatarios y el máximo por envío es 50. Usa los filtros para dividir el envío.');

        Http::assertNothingSent();
        $this->assertSame(0, DB::table('whatsapp_sends')->where('template_id', $this->templateId)->count());
    }

    // Before: the screen answered 500 («operator does not exist: character varying = boolean») whenever a lider could use a contact.
    public function test_the_phone_of_a_ficha_without_one_is_its_first_active_contact_never_an_inactive_one(): void
    {
        $sinTelefono = (string) Str::uuid();
        DB::table('lideres')->insert([
            'id' => $sinTelefono, 'campaign_id' => Campaign::DEFAULT_ID, 'geographic_unit_id' => $this->mun, 'nombre' => 'Zzwa Contactos',
            'municipio' => self::MUNICIPIO, 'tipo' => 'votante', 'telefono' => null, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([['3100000001', 'inactivo', true], ['3100000002', 'activo', true], ['3100000003', 'activo', false]] as $i => [$valor, $estado, $principal]) {
            DB::table('lider_contactos')->insert(['id' => (string) Str::uuid(), 'lider_id' => $sinTelefono, 'tipo' => 'celular', 'valor' => $valor,
                'principal' => $principal, 'estado' => $estado, 'created_at' => now(), 'updated_at' => now()]);
        }
        $soloInactivo = (string) Str::uuid();
        DB::table('lideres')->insert([
            'id' => $soloInactivo, 'campaign_id' => Campaign::DEFAULT_ID, 'geographic_unit_id' => $this->mun, 'nombre' => 'Zzwa Solo Inactivo',
            'municipio' => self::MUNICIPIO, 'tipo' => 'votante', 'telefono' => null, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('lider_contactos')->insert(['id' => (string) Str::uuid(), 'lider_id' => $soloInactivo, 'tipo' => 'celular', 'valor' => '3100000009',
            'principal' => true, 'estado' => 'inactivo', 'created_at' => now(), 'updated_at' => now()]);

        $pantalla = $this->screen(['source' => 'lideres']);
        $this->assertSame(121, $pantalla['selectable_total'], 'the one with only an inactive contact has no phone');
        $this->assertSame('3100000002', collect($this->screen(['source' => 'lideres', 'search' => 'Zzwa Contactos'])['contacts']['data'])->firstWhere('id', $sinTelefono)['phone']);
        $this->assertNull(collect($this->screen(['source' => 'lideres', 'search' => 'Zzwa Solo'])['contacts']['data'])->firstWhere('id', $soloInactivo)['phone'] ?? null);

        config(['services.n8n.whatsapp_webhook' => 'https://n8n.test/webhook']);
        Http::fake(['*' => Http::response(['ok' => true])]);
        $this->prepare()->assertOk()->assertJsonPath('recipients_count', 121);
        $sendId = DB::table('whatsapp_sends')->where('template_id', $this->templateId)->value('id');
        $this->assertContains('3100000002', DB::table('whatsapp_send_recipients')->where('whatsapp_send_id', $sendId)->pluck('phone')->all());
        $this->assertNotContains('3100000001', DB::table('whatsapp_send_recipients')->where('whatsapp_send_id', $sendId)->pluck('phone')->all());
    }

    // Before: «select all» loaded every ficha and only then counted rows (not phones) against the cap.
    public function test_select_all_counts_phones_before_reading_any_ficha(): void
    {
        config(['services.n8n.whatsapp_max_recipients' => 50, 'services.n8n.whatsapp_webhook' => 'https://n8n.test/webhook']);
        Http::fake();
        $consultas = [];
        DB::listen(function ($q) use (&$consultas) {
            $consultas[] = $q->sql;
        });

        $this->prepare()->assertStatus(422)->assertJsonPath('message', 'Son 120 destinatarios y el máximo por envío es 50. Usa los filtros para dividir el envío.');

        $this->assertNotEmpty(array_filter($consultas, fn ($sql) => stripos($sql, 'count(distinct') !== false), 'it counted distinct phones');
        $this->assertEmpty(array_filter($consultas, fn ($sql) => str_contains($sql, 'order by "l"."id"')), 'and no ficha was read');
        Http::assertNothingSent();
    }

    public function test_a_phone_shared_by_several_fichas_counts_once_and_is_sent_once(): void
    {
        config(['services.n8n.whatsapp_max_recipients' => 120, 'services.n8n.whatsapp_webhook' => 'https://n8n.test/webhook']);
        Http::fake(['*' => Http::response(['ok' => true])]);
        for ($i = 0; $i < 5; $i++) {
            DB::table('lideres')->insert([
                'id' => (string) Str::uuid(), 'campaign_id' => Campaign::DEFAULT_ID, 'geographic_unit_id' => $this->mun, 'nombre' => "Zzwa Repetida {$i}",
                'municipio' => self::MUNICIPIO, 'tipo' => 'votante', 'telefono' => '3009000000', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        // 125 fichas but 120 phones: under the cap of 120, and 120 messages.
        $this->prepare()->assertOk()->assertJsonPath('recipients_count', 120);
        Http::assertSent(fn ($request) => count($request['recipients']) === 120 && count(array_unique(array_column($request['recipients'], 'phone'))) === 120);
    }

    // Before: ordered by bytes («COLLATE C»): lower case and accents went to the end.
    public function test_names_sort_without_accents_or_case(): void
    {
        foreach (['Zzwo Beto', 'zzwo alicia', 'Zzwo Álvaro', 'ZZWO ana', 'Zzwo Ángela'] as $i => $nombre) {
            DB::table('lideres')->insert([
                'id' => (string) Str::uuid(), 'campaign_id' => Campaign::DEFAULT_ID, 'geographic_unit_id' => $this->mun, 'nombre' => $nombre,
                'municipio' => self::MUNICIPIO, 'tipo' => 'votante', 'telefono' => '30080000'.$i.'0', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $nombres = collect($this->screen(['source' => 'lideres', 'search' => 'Zzwo'])['contacts']['data'])->pluck('name')->all();

        $this->assertSame(['zzwo alicia', 'Zzwo Álvaro', 'ZZWO ana', 'Zzwo Ángela', 'Zzwo Beto'], $nombres);
    }

    public function test_the_ones_unchecked_by_hand_do_not_count_against_the_cap(): void
    {
        config(['services.n8n.whatsapp_max_recipients' => 119, 'services.n8n.whatsapp_webhook' => 'https://n8n.test/webhook']);
        Http::fake(['*' => Http::response(['ok' => true])]);
        $excluded = DB::table('lideres')->where('nombre', 'Zzwa Persona 000')->value('id');

        $this->actingAs($this->user)->postJson('/admin/whatsapp/prepare', [
            'template_id' => $this->templateId, 'select_all_matching' => true, 'source' => 'lideres',
            'filter_municipio' => 'whatsapp paginado', 'excluded_contact_ids' => [$excluded],
        ])->assertOk()->assertJsonPath('recipients_count', 119);
    }

    public function test_select_all_excludes_no_phone_and_duplicate_across_pages(): void
    {
        $duplicateId = (string) Str::uuid();
        $noPhoneId = (string) Str::uuid();

        DB::table('lideres')->insert([
            [
                'id' => $duplicateId, 'campaign_id' => Campaign::DEFAULT_ID, 'geographic_unit_id' => $this->mun,
                'nombre' => 'Zzwa Persona 120', 'municipio' => self::MUNICIPIO, 'tipo' => 'votante',
                'telefono' => '3009000000', 'is_active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => $noPhoneId, 'campaign_id' => Campaign::DEFAULT_ID, 'geographic_unit_id' => $this->mun,
                'nombre' => 'Zzwa Sin Telefono', 'municipio' => self::MUNICIPIO, 'tipo' => 'votante',
                'telefono' => null, 'is_active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ],
        ]);

        $first = $this->screen();
        $this->assertSame(120, $first['selectable_total']);
        $this->assertSame([], $first['duplicate_contact_ids']);

        $last = $this->screen(['page' => 13]);
        $this->assertContains($duplicateId, $last['duplicate_contact_ids']);
        $this->assertNotContains($noPhoneId, $last['duplicate_contact_ids']);

        config(['services.n8n.whatsapp_webhook' => 'https://n8n.test/webhook']);
        Http::fake(['*' => Http::response(['ok' => true])]);

        $this->prepare()->assertOk()->assertJsonPath('recipients_count', 120);
    }

    public function test_zero_phone_uses_alternate_contact_and_deterministic_tie(): void
    {
        DB::table('whatsapp_templates')->where('id', $this->templateId)->update([
            'filters' => json_encode([]),
        ]);

        $leaderId = (string) Str::uuid();
        $lowerContactId = '00000000-0000-0000-0000-000000000001';
        $higherContactId = '00000000-0000-0000-0000-000000000002';

        DB::table('lideres')->insert([
            'id' => $leaderId, 'campaign_id' => Campaign::DEFAULT_ID, 'geographic_unit_id' => $this->mun,
            'nombre' => 'Zzwa Cero', 'municipio' => self::MUNICIPIO, 'tipo' => 'votante',
            'telefono' => '0', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('lider_contactos')->insert([
            [
                'id' => $lowerContactId, 'lider_id' => $leaderId, 'tipo' => 'celular',
                'valor' => '3111111111', 'principal' => true, 'estado' => 'activo',
                'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => $higherContactId, 'lider_id' => $leaderId, 'tipo' => 'celular',
                'valor' => '3222222222', 'principal' => true, 'estado' => 'activo',
                'created_at' => now(), 'updated_at' => now(),
            ],
        ]);

        // The template has no filters here: «search» keeps the screen on this test's invented fichas (the database may have others).
        $screen = $this->screen(['source' => 'lideres', 'search' => 'Zzwa']);
        $leader = collect($screen['contacts']['data'])->firstWhere('id', $leaderId);

        $this->assertSame('3111111111', $leader['phone']);
        $this->assertSame(121, $screen['selectable_total']);
    }

    public function test_cross_source_duplicate_is_deduped_in_manual_and_global_selection(): void
    {
        DB::table('whatsapp_templates')->where('id', $this->templateId)->update([
            'filters' => json_encode([]),
        ]);

        $personId = (string) Str::uuid();
        $leaderId = (string) Str::uuid();
        $phone = '3021112233';

        DB::table('persons')->insert([
            'id' => $personId, 'first_name' => 'Zzwa', 'last_name' => 'Persona 120',
            'full_name' => 'Zzwa Persona 120', 'normalized_name' => 'Zzwa Persona 120',
            'identity_status' => 'unverified', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('person_contact_points')->insert([
            'id' => (string) Str::uuid(), 'person_id' => $personId, 'type' => 'mobile',
            'value_raw' => $phone, 'value_normalized' => null, 'is_current' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('lideres')->insert([
            'id' => $leaderId, 'campaign_id' => Campaign::DEFAULT_ID, 'geographic_unit_id' => $this->mun,
            'nombre' => 'Zzwa Persona 121', 'municipio' => self::MUNICIPIO, 'tipo' => 'votante',
            'telefono' => $phone, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $first = $this->screen(['source' => 'todos', 'search' => 'Zzwa']);
        $this->assertSame(121, $first['selectable_total']);
        $this->assertSame([], $first['duplicate_contact_ids']);

        $last = $this->screen(['source' => 'todos', 'search' => 'Zzwa', 'page' => 13]);
        $this->assertContains($leaderId, $last['duplicate_contact_ids']);
        $this->assertNotContains($personId, $last['duplicate_contact_ids']);

        config([
            'services.n8n.whatsapp_max_recipients' => 121,
            'services.n8n.whatsapp_webhook' => 'https://n8n.test/webhook',
        ]);
        Http::fake(['*' => Http::response(['ok' => true])]);

        $this->actingAs($this->user)->postJson('/admin/whatsapp/prepare', [
            'template_id' => $this->templateId, 'source' => 'todos',
            'contact_ids' => [$personId, $leaderId],
        ])->assertOk()->assertJsonPath('recipients_count', 1);

        $manualSendId = DB::table('whatsapp_sends')->latest('id')->value('id');
        $this->assertSame(
            ['Zzwa Persona 120'],
            DB::table('whatsapp_send_recipients')
                ->where('whatsapp_send_id', $manualSendId)
                ->pluck('name')
                ->all()
        );

        $this->actingAs($this->user)->postJson('/admin/whatsapp/prepare', [
            'template_id' => $this->templateId, 'source' => 'todos',
            'select_all_matching' => true, 'search' => 'Zzwa',
        ])->assertOk()->assertJsonPath('recipients_count', 121);

        $this->actingAs($this->user)->postJson('/admin/whatsapp/prepare', [
            'template_id' => $this->templateId, 'source' => 'todos',
            'select_all_matching' => true, 'search' => 'Zzwa', 'excluded_contact_ids' => [$personId],
        ])->assertOk()->assertJsonPath('recipients_count', 120);
    }

    public function test_minors_deceased_and_inactive_are_not_sent_even_when_chosen_by_hand(): void
    {
        config(['services.n8n.whatsapp_webhook' => 'https://n8n.test/webhook']);
        Http::fake(['*' => Http::response(['ok' => true])]);
        $ficha = fn (string $nombre, array $extra) => tap((string) Str::uuid(), fn ($id) => DB::table('lideres')->insert([
            'id' => $id, 'campaign_id' => Campaign::DEFAULT_ID, 'geographic_unit_id' => $this->mun, 'nombre' => $nombre,
            'municipio' => self::MUNICIPIO, 'tipo' => 'votante', 'telefono' => '3011112233', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(), ...$extra,
        ]));
        $adulto = $ficha('Zzwa Adulto', ['fecha_nacimiento' => now()->subYears(30)->toDateString()]);
        $menor = $ficha('Zzwa Menor', ['fecha_nacimiento' => now()->subYears(17)->toDateString()]);
        $fallecido = $ficha('Zzwa Fallecido', ['fallecido' => true]);
        $inactivo = $ficha('Zzwa Inactivo', ['is_active' => false]);

        $this->actingAs($this->user)->postJson('/admin/whatsapp/prepare', [
            'template_id' => $this->templateId, 'source' => 'lideres', 'contact_ids' => [$adulto, $menor, $fallecido, $inactivo],
        ])->assertOk()->assertJsonPath('recipients_count', 1);

        $sendId = DB::table('whatsapp_sends')->where('template_id', $this->templateId)->value('id');
        $this->assertSame(['Zzwa Adulto'], DB::table('whatsapp_send_recipients')->where('whatsapp_send_id', $sendId)->pluck('name')->all());
    }

    public function test_select_all_under_the_cap_creates_every_recipient(): void
    {
        config(['services.n8n.whatsapp_max_recipients' => 500, 'services.n8n.whatsapp_webhook' => 'https://n8n.test/webhook']);
        Http::fake(['*' => Http::response(['ok' => true])]);

        $this->prepare()->assertOk()->assertJsonPath('recipients_count', 120);

        $sendId = DB::table('whatsapp_sends')->where('template_id', $this->templateId)->value('id');
        $this->assertSame(120, DB::table('whatsapp_send_recipients')->where('whatsapp_send_id', $sendId)->count());
        Http::assertSent(fn ($request) => count($request['recipients']) === 120);
    }

    public function test_the_birthday_greeting_asks_before_going_out_twice_the_same_day(): void
    {
        if (DB::table('whatsapp_templates')->where('meta_name', 'oscarfc')->exists()) {
            $this->markTestSkipped('This database already has the oscarfc template (meta_name is unique).');
        }
        config(['services.n8n.whatsapp_webhook' => 'https://n8n.test/webhook']);
        Http::fake(['*' => Http::response(['ok' => true])]);
        DB::table('whatsapp_templates')->where('id', $this->templateId)->update(['meta_name' => 'oscarfc']);

        $this->prepare()->assertOk()->assertJsonPath('recipients_count', 120);
        $this->prepare()->assertStatus(409)->assertJsonPath('duplicado', true)->assertJsonPath('enviados', 120);
        $this->assertSame(1, DB::table('whatsapp_sends')->where('template_id', $this->templateId)->count());
        Http::assertSentCount(1);

        $this->actingAs($this->user)->postJson('/admin/whatsapp/prepare', [
            'template_id' => $this->templateId, 'select_all_matching' => true, 'source' => 'lideres',
            'filter_municipio' => 'whatsapp paginado', 'confirmar_repetido' => '1',
        ])->assertOk();
        $this->assertSame(2, DB::table('whatsapp_sends')->where('template_id', $this->templateId)->count());
        Http::assertSentCount(2);
    }
}
