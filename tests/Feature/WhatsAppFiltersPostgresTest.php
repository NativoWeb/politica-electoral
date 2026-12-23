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

// Opt-in: the same universe on the screen, in the count and in the send (prepare), the minimum of referidos over
// the platform persons, and the filters as text or as a list (ILIKE, only PostgreSQL). Synthetic data only.
// RUN_PGSQL_TESTS=1 DB_CONNECTION=pgsql DB_DATABASE=politica_electoral php artisan test --filter=WhatsAppFiltersPostgresTest
class WhatsAppFiltersPostgresTest extends TestCase
{
    use DatabaseTransactions;

    private const TAG = 'zzf';

    private int $templateId;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        if (! env('RUN_PGSQL_TESTS') || DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Opt-in: set RUN_PGSQL_TESTS=1 and DB_CONNECTION=pgsql against a local database.');
        }

        $this->withoutVite();
        Http::fake(['*' => Http::response(['ok' => true])]);
        config(['services.n8n.whatsapp_webhook' => 'https://n8n.test/webhook']);
        DB::table('campaigns')->where('id', Campaign::DEFAULT_ID)->update(['whatsapp_enabled' => true]);
        $this->templateId = (int) DB::table('whatsapp_templates')->insertGetId([
            'name' => 'Filtros', 'meta_name' => 'flt_'.Str::random(6), 'body_text' => 'Hola', 'language' => 'es', 'is_active' => true,
            'filters' => json_encode(['municipio', 'partido', 'referidos']), 'campaign_id' => Campaign::DEFAULT_ID,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->user = User::create([
            'name' => 'Filtros PG', 'email' => 'flt-'.Str::random(8).'@test.local', 'password' => 'secret123',
            'role_id' => Role::where('code', 'R02_ADMIN_FUNCIONAL')->value('id'),
            'permissions' => ['view.admin', 'view.mapa', 'view.votantes', 'write.data', 'send.whatsapp'],
        ]);
        $this->user->forceFill(['campaign_id' => Campaign::DEFAULT_ID])->save();

        // L1 has 3 referidos; the rest 0. Plus a platform person with a mobile.
        $this->lider('Zzf Uno', 'Zzf Bucaramanga', 'Partido A', '9001', null, '3009000001');
        $this->lider('Zzf Dos', 'Zzf Giron', 'Partido B', '9002', null, '3009000002');
        foreach ([3, 4, 5] as $n) {
            $this->lider("Zzf Referido {$n}", 'Zzf Bucaramanga', 'Partido B', null, '9001', '300900000'.$n);
        }
        $person = (string) Str::uuid();
        DB::table('persons')->insert([
            'id' => $person, 'first_name' => 'Zzf', 'last_name' => 'Persona', 'full_name' => 'Zzf Persona Plataforma', 'normalized_name' => 'zzf persona plataforma',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('person_contact_points')->insert([
            'id' => (string) Str::uuid(), 'person_id' => $person, 'type' => 'mobile', 'value_raw' => '3109000009',
            'value_normalized' => '3109000009', 'is_current' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function lider(string $nombre, string $municipio, string $partido, ?string $cedula, ?string $referente, string $phone): void
    {
        DB::table('lideres')->insert([
            'id' => (string) Str::uuid(), 'campaign_id' => Campaign::DEFAULT_ID, 'nombre' => $nombre, 'municipio' => $municipio,
            'partido' => $partido, 'cedula' => $cedula, 'referente_documento' => $referente, 'tipo' => 'directorio',
            'telefono' => $phone, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // Everything the screen shows for the fixtures: the page, plus the count of selectable phones.
    private function screen(array $query = []): array
    {
        return $this->actingAs($this->user)->get('/admin/whatsapp?'.http_build_query([
            'template_id' => $this->templateId, 'search' => self::TAG, ...$query,
        ]))->assertOk()->viewData('page')['props'];
    }

    private function prepare(array $extra = [])
    {
        return $this->actingAs($this->user)->postJson('/admin/whatsapp/prepare', [
            'template_id' => $this->templateId, 'select_all_matching' => true, 'search' => self::TAG, ...$extra,
        ]);
    }

    private function sentNames(): array
    {
        return DB::table('whatsapp_send_recipients')->orderBy('name')->pluck('name')->all();
    }

    public function test_the_screen_the_count_and_the_send_share_one_universe_without_a_minimum(): void
    {
        $screen = $this->screen();
        $send = $this->prepare()->assertOk()->json();

        $this->assertSame(6, $screen['contacts']['total']);
        $this->assertSame(6, $screen['selectable_total']);
        $this->assertSame(6, $send['recipients_count']);
        $this->assertContains('Zzf Persona Plataforma', $this->sentNames());
    }

    public function test_a_minimum_of_referidos_leaves_the_persons_out_of_the_screen_the_count_and_the_send(): void
    {
        $screen = $this->screen(['filter_referidos' => 3]);
        $send = $this->prepare(['filter_referidos' => 3])->assertOk()->json();

        $this->assertSame(1, $screen['contacts']['total']);
        $this->assertSame(1, $screen['selectable_total']);
        $this->assertSame(1, $send['recipients_count']);
        $this->assertSame(['Zzf Uno'], $this->sentNames());
        $this->assertSame(1, DB::table('whatsapp_send_recipients')->count());
    }

    public function test_a_minimum_of_zero_changes_nothing_and_a_bad_minimum_is_ignored_on_screen_but_refused_on_send(): void
    {
        $this->assertSame(6, $this->screen(['filter_referidos' => 0])['selectable_total']);

        foreach ([-1, 'abc', 99999999999] as $bad) {
            $this->assertSame(6, $this->screen(['filter_referidos' => $bad])['selectable_total']);
            $this->prepare(['filter_referidos' => $bad])->assertStatus(422)->assertJsonValidationErrors('filter_referidos');
        }
        $this->assertSame(0, DB::table('whatsapp_sends')->count());
    }

    public function test_a_single_text_filter_and_a_list_of_one_give_the_same_universe_everywhere(): void
    {
        foreach (['zzf giron', ['zzf giron']] as $value) {
            $screen = $this->screen(['filter_municipio' => $value]);
            $this->assertSame(1, $screen['contacts']['total']);
            $this->assertSame(1, $screen['selectable_total']);
            $this->prepare(['filter_municipio' => $value])->assertOk()->assertJsonPath('recipients_count', 1);
        }
        $this->assertSame(['Zzf Dos', 'Zzf Dos'], $this->sentNames());
    }

    public function test_several_values_of_a_field_are_an_or_and_different_fields_are_an_and(): void
    {
        $or = ['zzf bucaramanga', 'zzf giron'];
        $this->assertSame(5, $this->screen(['filter_municipio' => $or])['selectable_total']);
        $this->prepare(['filter_municipio' => $or])->assertOk()->assertJsonPath('recipients_count', 5);

        $both = ['filter_municipio' => $or, 'filter_partido' => ['Partido A']];
        $this->assertSame(1, $this->screen($both)['selectable_total']);
        $this->prepare($both)->assertOk()->assertJsonPath('recipients_count', 1);
    }

    public function test_the_minimum_combines_as_an_and_with_the_other_filters(): void
    {
        $query = ['filter_referidos' => 3, 'filter_municipio' => ['zzf giron']];

        $this->assertSame(0, $this->screen($query)['selectable_total']);
        $this->prepare($query)->assertStatus(422)->assertJsonPath('message', 'No se encontraron destinatarios válidos para el envío.');
    }
}
