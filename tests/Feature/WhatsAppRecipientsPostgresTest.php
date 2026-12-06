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
        $this->assertCount(15, $first['contacts']['data']);
        $this->assertSame('Zzwa Persona 000', $first['contacts']['data'][0]['name']);
        $this->assertSame('Zzwa Persona 014', $first['contacts']['data'][14]['name']);
        $this->assertSame('3009000000', $first['contacts']['data'][0]['phone']);
        $this->assertSame(self::MUNICIPIO, $first['contacts']['data'][0]['municipio']);
        $this->assertContains(self::MUNICIPIO, $first['filter_options']['municipio']);

        $second = $this->screen(['page' => 2]);
        $this->assertCount(15, $second['contacts']['data']);
        $this->assertSame('Zzwa Persona 015', $second['contacts']['data'][0]['name']);
        $this->assertSame('Zzwa Persona 029', $second['contacts']['data'][14]['name']);
    }

    public function test_select_all_over_the_cap_is_refused_before_reading_the_fichas(): void
    {
        config(['services.n8n.whatsapp_max_recipients' => 50, 'services.n8n.whatsapp_webhook' => 'https://n8n.test/webhook']);
        Http::fake();

        $this->prepare()->assertStatus(422)->assertJsonPath('message', 'Son 120 destinatarios y el máximo por envío es 50. Usa los filtros para dividir el envío.');

        Http::assertNothingSent();
        $this->assertSame(0, DB::table('whatsapp_sends')->where('template_id', $this->templateId)->count());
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
