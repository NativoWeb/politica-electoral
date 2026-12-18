<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CatalogoOpcion;
use App\Models\Role;
use App\Models\User;
use App\Services\Configuracion\Catalogo;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Tests\TestCase;

// Opt-in: Ayudas on the real PostgreSQL schema (CHECK of estado, unique token, unaccent search with literal wildcards,
// resumen by SQL, territory with the real municipios, audit without free text). Uses municipios already loaded
// (Simacota, Socorro); everything else is fictitious and rolled back by DatabaseTransactions.
// RUN_PGSQL_TESTS=1 DB_CONNECTION=pgsql DB_DATABASE=politica_electoral php artisan test --filter=AyudasPostgresTest
class AyudasPostgresTest extends TestCase
{
    use DatabaseTransactions;

    private string $simacota;

    private string $socorro;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        if (! env('RUN_PGSQL_TESTS') || DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Opt-in: set RUN_PGSQL_TESTS=1 and DB_CONNECTION=pgsql against a local database.');
        }
        $this->simacota = (string) DB::table('geographic_units')->where('type', 'municipality')->where('canonical_name', 'Simacota')->value('id');
        $this->socorro = (string) DB::table('geographic_units')->where('type', 'municipality')->where('canonical_name', 'Socorro')->value('id');
        if ($this->simacota === '' || $this->socorro === '' || ! Schema::hasTable('ayudas')) {
            $this->markTestSkipped('Needs the municipios of Santander and the ayudas migration applied.');
        }

        $this->withoutVite();
        $this->manager = $this->user(['view.ayudas', 'manage.ayudas']);
    }

    private function user(array $permissions, ?array $territory = null): User
    {
        $user = User::create([
            'name' => 'Ayudas PG', 'email' => 'ayudas-pg-'.Str::random(8).'@test.local', 'password' => 'secret123',
            'role_id' => Role::where('code', 'R02_ADMIN_FUNCIONAL')->value('id'), 'permissions' => $permissions, 'territory_scope' => $territory,
        ]);
        $user->forceFill(['campaign_id' => Campaign::DEFAULT_ID])->save();

        return $user;
    }

    private function payload(array $o = []): array
    {
        return array_merge(['tipo' => 'salud', 'solicitante_nombre' => 'Zzay José Núñez', 'municipio_id' => $this->simacota,
            'beneficiario_cedula' => '1000000001', 'descripcion' => 'Cita con cardiología 100%'], $o);
    }

    public function test_flow_search_summary_and_constraints_on_postgres(): void
    {
        $a = $this->actingAs($this->manager)->postJson('/ayudas', $this->payload(['request_token' => $token = (string) Str::uuid()]))->assertCreated();
        $b = $this->actingAs($this->manager)->postJson('/ayudas', $this->payload(['beneficiario_cedula' => '1000000002', 'municipio_id' => $this->socorro, 'solicitante_nombre' => 'Zzay Ana', 'descripcion' => 'Sin porcentaje']))->assertCreated();
        $this->actingAs($this->manager)->postJson('/ayudas', $this->payload(['request_token' => $token]))->assertOk()->assertJsonPath('data.id', $a->json('data.id'));
        $this->actingAs($this->manager)->postJson('/ayudas', $this->payload(['tipo' => 'otro', 'solicitante_nombre' => 'Zzay Tres', 'descripcion' => 'Sin porcentaje', 'beneficiario_cedula' => null, 'municipio_id' => null, 'fecha_solicitud' => '']))->assertCreated();
        $this->actingAs($this->manager)->postJson('/ayudas', $this->payload())->assertStatus(409)->assertJsonPath('duplicado.id', $a->json('data.id'));
        $this->assertSame(3, DB::table('ayudas')->where('solicitante_nombre', 'like', 'Zzay%')->count());

        $this->actingAs($this->manager)->putJson('/ayudas/'.$a->json('data.id').'/estado', ['estado' => 'realizada', 'nota' => 'Atendido'])->assertOk()
            ->assertJsonPath('data.seguimientos.0.estado_nuevo', 'realizada');
        $this->assertNotNull(DB::table('ayudas')->where('id', $a->json('data.id'))->value('fecha_cierre'));

        // unaccent + ILIKE-like search; "%" is literal text.
        $names = fn (string $q) => collect($this->actingAs($this->manager)->getJson('/ayudas/lista?q='.urlencode($q))->assertOk()->json('data'))->pluck('solicitante.nombre')->sort()->values()->all();
        $this->assertSame(['Zzay José Núñez'], $names('jose nunez'));
        $this->assertSame(['Zzay José Núñez'], $names('NÚÑEZ'));
        $this->assertSame(['Zzay José Núñez'], $names('100%'));
        $this->assertSame(['Zzay José Núñez'], $names('%'));
        $this->assertSame([], $names('cardio_ogía'));
        $this->assertSame([], $names('a\\b'));

        $lista = $this->actingAs($this->manager)->getJson('/ayudas/lista?q=zzay')->json();
        $sql = DB::table('ayudas')->whereNull('deleted_at')->where('solicitante_nombre', 'like', 'Zzay%')->selectRaw('estado, count(*) n')->groupBy('estado')->pluck('n', 'estado');
        $this->assertSame((int) $sql['realizada'], $lista['resumen']['por_estado']['realizada']);
        $this->assertSame((int) $sql['solicitada'], $lista['resumen']['por_estado']['solicitada']);
        $sin = collect($lista['resumen']['por_municipio'])->firstWhere('municipio_id', null);
        $this->assertSame('Sin municipio', $sin['nombre']);
        $this->assertSame(1, $sin['total']);
        $this->assertSame($lista['resumen']['total'], collect($lista['resumen']['por_municipio'])->sum('total'));

        // The database refuses what the app would never send.
        try {
            DB::transaction(fn () => DB::table('ayudas')->where('id', $b->json('data.id'))->update(['estado' => 'archivada']));
            $this->fail('the CHECK of estado did not fire');
        } catch (QueryException $e) {
            $this->assertStringContainsString('ayudas_estado_check', $e->getMessage());
        }
        try {
            DB::transaction(fn () => DB::table('ayudas')->insert(['id' => (string) Str::uuid(), 'campaign_id' => Campaign::DEFAULT_ID, 'tipo' => 'salud', 'solicitante_nombre' => 'Zzay Token',
                'request_token' => $token, 'created_at' => now(), 'updated_at' => now()]));
            $this->fail('the unique token did not fire');
        } catch (QueryException $e) {
            $this->assertStringContainsString('ayudas_campaign_id_request_token_unique', $e->getMessage());
        }
        try {
            DB::transaction(fn () => DB::table('ayuda_seguimientos')->insert(['id' => (string) Str::uuid(), 'ayuda_id' => $b->json('data.id'), 'estado_nuevo' => 'archivada']));
            $this->fail('the CHECK of the bitácora did not fire');
        } catch (QueryException $e) {
            $this->assertStringContainsString('ayuda_seguimientos_estado_check', $e->getMessage());
        }

        // Soft delete leaves the row, and the bitácora survives it.
        $this->actingAs($this->manager)->deleteJson('/ayudas/'.$a->json('data.id'))->assertOk();
        $this->assertSame(1, DB::table('ayuda_seguimientos')->where('ayuda_id', $a->json('data.id'))->count());
        $this->actingAs($this->manager)->getJson('/ayudas/'.$a->json('data.id'))->assertNotFound();
    }

    public function test_territory_with_real_municipios_and_audit_without_free_text(): void
    {
        $limited = $this->user(['view.ayudas', 'manage.ayudas'], [$this->simacota]);
        $inSimacota = $this->actingAs($limited)->postJson('/ayudas', $this->payload(['detalle' => 'DETALLE-SECRETO-ZZAY']))->assertCreated()->json('data.id');
        $inSocorro = $this->actingAs($this->manager)->postJson('/ayudas', $this->payload(['beneficiario_cedula' => '1000000003', 'municipio_id' => $this->socorro]))->assertCreated()->json('data.id');
        $this->actingAs($limited)->postJson('/ayudas', $this->payload(['beneficiario_cedula' => '1000000004', 'municipio_id' => $this->socorro]))->assertForbidden();

        $this->assertSame([$inSimacota], collect($this->actingAs($limited)->getJson('/ayudas/lista?q=zzay')->json('data'))->pluck('id')->all());
        $this->actingAs($limited)->getJson("/ayudas/{$inSocorro}")->assertNotFound();
        $this->actingAs($this->manager)->putJson("/ayudas/{$inSimacota}/estado", ['estado' => 'en_tramite', 'nota' => 'NOTA-SECRETA-ZZAY'])->assertOk();
        $this->actingAs($this->manager)->get('/ayudas/exportar')->assertOk()->assertDownload('ayudas.xlsx');

        $dump = json_encode(DB::table('audit_logs')->where('user_id', $this->manager->id)->orWhere('user_id', $limited->id)->get(), JSON_UNESCAPED_UNICODE);
        foreach (['SECRET', 'Zzay', '1000000001', '1000000003'] as $leak) {
            $this->assertStringNotContainsString($leak, $dump);
        }
        // Only this test's ayuda: the table keeps rows of other tests and runs.
        $this->assertSame(['a' => 'en_tramite', 'ayuda_id' => $inSimacota, 'de' => 'solicitada'],
            collect(json_decode(DB::table('audit_logs')->where('action', 'AYUDA_ESTADO')->where('entity_id', $inSimacota)->value('metadata'), true))->sortKeys()->all());
    }

    // The PDF of the list on PostgreSQL: the group by estado, the narrow select over the listing's joins and the territory.
    public function test_the_pdf_export_on_postgres_keeps_the_filters_and_the_territory(): void
    {
        $limited = $this->user(['view.ayudas'], [$this->simacota]);
        $this->actingAs($this->manager)->postJson('/ayudas', $this->payload(['solicitante_nombre' => 'Zzay Pdf Simacota', 'beneficiario_cedula' => '1000000011']))->assertCreated();
        $this->actingAs($this->manager)->postJson('/ayudas', $this->payload(['solicitante_nombre' => 'Zzay Pdf Socorro', 'beneficiario_cedula' => '1000000012', 'municipio_id' => $this->socorro]))->assertCreated();

        $data = null;
        View::composer('ayudas.pdf', function ($view) use (&$data) {
            $data = $view->getData();
        });
        $res = $this->actingAs($limited)->get('/ayudas/exportar?formato=pdf&q=zzay+pdf')->assertOk();
        $this->assertStringStartsWith('%PDF', $res->getContent());
        $html = view('ayudas.pdf', $data)->render();
        $this->assertStringContainsString('Zzay Pdf Simacota', $html);
        $this->assertStringNotContainsString('Zzay Pdf Socorro', $html);
        $this->assertStringContainsString('1 <span>ayuda</span>', $html);
        $this->assertStringNotContainsString('1000000011', $html);
        $this->assertStringNotContainsString('cardiología', $html);

        $this->actingAs($this->manager)->get("/ayudas/exportar?formato=pdf&municipio={$this->socorro}&q=zzay+pdf")->assertOk();
        $html = view('ayudas.pdf', $data)->render();
        $this->assertStringContainsString('Zzay Pdf Socorro', $html);
        $this->assertStringNotContainsString('Zzay Pdf Simacota', $html);
        $this->assertStringContainsString('Municipio: Socorro', $html);
    }

    // «Otra» creates a tipo / entidad: the unique index (catalogo, nombre_normalizado) decides a race. A second REAL
    // connection commits the same name between our read and our insert (the exact window of two simultaneous requests):
    // one row, the loser gets a 409 with the winner, never a 500. Needs the migration of nombre_normalizado.
    public function test_two_requests_with_the_same_new_name_leave_one_row_and_no_500(): void
    {
        if (! Schema::hasColumn('catalogo_opciones', 'nombre_normalizado')) {
            $this->markTestSkipped('Needs the nombre_normalizado migration applied.');
        }
        config(['database.connections.pgsql_race' => config('database.connections.pgsql')]);
        $race = DB::connection('pgsql_race');
        $winner = (string) Str::uuid();
        $fired = false;
        CatalogoOpcion::creating(function () use (&$fired, $race, $winner) {
            if ($fired) {
                return;
            }
            $fired = true;
            $race->table('catalogo_opciones')->insert(['id' => $winner, 'catalogo' => 'ayuda_entidades', 'valor' => 'zzay_race_gana', 'etiqueta' => 'Zzay Carrera Entidad',
                'orden' => 99, 'activo' => true, 'nombre_normalizado' => 'zzay carrera entidad', 'created_at' => now(), 'updated_at' => now()]);
        });

        try {
            $res = $this->actingAs($this->manager)->postJson('/ayudas/catalogos/entidades', ['nombre' => 'ZZAY Carrera  Entidad.']);
            $this->assertTrue($fired, 'the competing insert ran inside the window');
            $res->assertStatus(409)->assertJsonPath('existente.id', $winner)->assertJsonPath('inactivo', false);
            $this->assertSame(1, $race->table('catalogo_opciones')->where('catalogo', 'ayuda_entidades')->where('nombre_normalizado', 'zzay carrera entidad')->count());
            $this->assertSame(0, DB::table('catalogo_opciones')->where('catalogo', 'ayuda_entidades')->where('valor', 'like', 'otro_zzay_carrera%')->count());
            $this->assertSame(1, DB::table('audit_logs')->where('action', 'AYUDA_CATALOGO_DUPLICADO')->where('entity_id', $winner)->count());
        } finally {
            $race->table('catalogo_opciones')->where('id', $winner)->delete();
            Catalogo::olvidar();
        }

        // Sequential on the real schema: created, then every variant is a 409 and «Otra» is still the last one.
        $nuevo = $this->actingAs($this->manager)->postJson('/ayudas/catalogos/tipos', ['nombre' => 'Zzay Tipo PG'])->assertCreated()->json('item');
        $this->actingAs($this->manager)->postJson('/ayudas/catalogos/tipos', ['nombre' => 'zzay  tipo pg.'])->assertStatus(409)->assertJsonPath('existente.id', $nuevo['id']);
        $this->actingAs($this->manager)->postJson('/ayudas/catalogos/tipos', ['nombre' => 'Policia nacional'])->assertCreated();
        $this->assertSame('otro', DB::table('catalogo_opciones')->where('catalogo', 'ayuda_tipos')->orderByDesc('orden')->value('valor'));
        $this->actingAs($this->manager)->postJson('/ayudas/catalogos/entidades', ['nombre' => 'POLICIA   NACIONAL'])->assertStatus(409)->assertJsonPath('existente.codigo', 'policia');
        Catalogo::olvidar();
    }
}
