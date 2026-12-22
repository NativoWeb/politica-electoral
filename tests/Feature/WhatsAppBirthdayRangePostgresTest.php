<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

// Opt-in: la consulta de cumpleaños por rango en PostgreSQL (to_char, uuid, índices reales) y con volumen: decenas de miles de
// fichas no deben agotar la memoria ni tardar. BR_BIG_SEED=131000 repite la medición con el volumen de producción.
// RUN_PGSQL_TESTS=1 DB_CONNECTION=pgsql DB_DATABASE=politica_electoral php artisan test --filter=WhatsAppBirthdayRangePostgresTest
class WhatsAppBirthdayRangePostgresTest extends TestCase
{
    use DatabaseTransactions;

    private User $user;

    private string $mun;

    protected function setUp(): void
    {
        parent::setUp();

        if (! env('RUN_PGSQL_TESTS') || DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Opt-in: set RUN_PGSQL_TESTS=1 and DB_CONNECTION=pgsql against a local database.');
        }

        $this->withoutVite();
        DB::table('campaigns')->where('id', Campaign::DEFAULT_ID)->update(['whatsapp_enabled' => true]);
        $this->mun = (string) Str::uuid();
        DB::table('geographic_units')->insert(['id' => $this->mun, 'type' => 'municipality', 'canonical_name' => 'Municipio Cumple PG']);
        $this->user = User::create([
            'name' => 'Cumple PG', 'email' => 'br-pg-'.Str::random(8).'@test.local', 'password' => 'secret123',
            'role_id' => Role::where('code', 'R02_ADMIN_FUNCIONAL')->value('id'),
            'permissions' => ['view.admin', 'write.data', 'send.whatsapp'],
        ]);
        $this->user->forceFill(['campaign_id' => Campaign::DEFAULT_ID])->save();
    }

    private function seedLideres(int $count): void
    {
        // Cumpleaños repartidos en todo el año; 1 de cada 20 inactiva y 1 de cada 25 menor de edad.
        DB::statement(<<<'SQL'
            INSERT INTO lideres (id, campaign_id, geographic_unit_id, nombre, municipio, tipo, telefono, fecha_nacimiento, is_active, created_at, updated_at)
            SELECT uuid_generate_v4(), ?, ?, 'Zzbp Persona ' || lpad(i::text, 7, '0'), 'Municipio Cumple PG', 'votante',
                   '3' || lpad(i::text, 9, '0'),
                   CASE WHEN i % 25 = 0 THEN date '2015-01-01' + (i % 365) ELSE date '1950-01-01' + ((i * 7) % 16000) END,
                   (i % 20 <> 0), now(), now()
            FROM generate_series(1, ?) AS i
            SQL, [Campaign::DEFAULT_ID, $this->mun, $count]);
        DB::statement('ANALYZE lideres');
    }

    private function measure(string $from, string $to): array
    {
        $baseline = memory_get_usage();
        memory_reset_peak_usage();
        $start = microtime(true);
        $response = $this->actingAs($this->user)->getJson('/admin/whatsapp/birthdays/range?'.http_build_query(['from' => $from, 'to' => $to]));
        $seconds = microtime(true) - $start;
        $peakMb = (memory_get_peak_usage() - $baseline) / 1048576;

        fwrite(STDERR, sprintf("\n[BR-PG] %s..%s total=%s shown=%s truncated=%s time=%.2fs peak_over_base=%.1fMB\n",
            $from, $to, $response->json('total'), $response->json('shown'), var_export($response->json('truncated'), true), $seconds, $peakMb));

        return [$response, $seconds, $peakMb];
    }

    public function test_a_range_over_a_big_table_answers_fast_and_with_little_memory(): void
    {
        $this->seedLideres(20000);

        [$response, $seconds, $peakMb] = $this->measure('2026-12-01', '2026-12-31');

        $response->assertOk();
        $this->assertGreaterThan(0, $response->json('total'));
        $this->assertLessThan(40, $peakMb, "Pico de memoria {$peakMb} MB");
        $this->assertLessThan(3.0, $seconds, "Tardó {$seconds} s");

        // Mismo conteo que una consulta independiente por mes-día sobre la misma tabla.
        $expected = DB::table('lideres')
            ->where('campaign_id', Campaign::DEFAULT_ID)->where('is_active', true)
            ->whereRaw("to_char(fecha_nacimiento, 'MM') = '12'")
            ->whereDate('fecha_nacimiento', '<=', '2008-12-31')
            ->count();
        $this->assertSame($expected, $response->json('total'));
        $this->assertCount(min($expected, 5000), $response->json('recipients'));

        // Orden por fecha de cumpleaños.
        $dates = array_column($response->json('recipients'), 'birthday_date');
        $sorted = $dates;
        sort($sorted);
        $this->assertSame($sorted, $dates);
    }

    public function test_a_92_day_range_over_the_production_volume(): void
    {
        $big = (int) env('BR_BIG_SEED', 0);
        if ($big < 1) {
            $this->markTestSkipped('Set BR_BIG_SEED=131000 to measure the production volume.');
        }

        $this->seedLideres($big);

        [$response, $seconds, $peakMb] = $this->measure('2026-12-23', '2027-03-23');

        $response->assertOk();
        $this->assertLessThan(40, $peakMb, "Pico de memoria {$peakMb} MB");
        $this->assertLessThan(5.0, $seconds, "Tardó {$seconds} s");
    }

    public function test_feb_29_and_corrupt_free_dates_in_postgresql(): void
    {
        DB::table('lideres')->insert([
            ['id' => (string) Str::uuid(), 'campaign_id' => Campaign::DEFAULT_ID, 'geographic_unit_id' => $this->mun, 'nombre' => 'Zzbp Bisiesto',
                'municipio' => 'Municipio Cumple PG', 'tipo' => 'votante', 'fecha_nacimiento' => '2000-02-29', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => (string) Str::uuid(), 'campaign_id' => Campaign::DEFAULT_ID, 'geographic_unit_id' => $this->mun, 'nombre' => 'Zzbp Veintiocho',
                'municipio' => 'Municipio Cumple PG', 'tipo' => 'votante', 'fecha_nacimiento' => '1990-02-28', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $response = $this->actingAs($this->user)->getJson('/admin/whatsapp/birthdays/range?from=2027-02-27&to=2027-03-01')->assertOk();

        $found = array_column($response->json('recipients'), 'birthday_date', 'name');
        $this->assertSame('2027-02-28', $found['Zzbp Bisiesto']);
        $this->assertSame('2027-02-28', $found['Zzbp Veintiocho']);

        $this->actingAs($this->user)->getJson('/admin/whatsapp/birthdays/range?from=2026-12-01&to=2027-03-03')
            ->assertStatus(422)->assertJsonPath('errors.to.0', 'El rango no puede pasar de 92 días.');
    }
}
