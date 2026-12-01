<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\ElectoralCampaign;
use App\Models\Role;
use App\Models\User;
use App\Services\Geo\PuestoMatcher;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

// Opt-in checks of the elecciones de referencia (ADR-F6) on a LOCAL PostgreSQL with the real Bucaramanga comunas and
// puestos: RUN_PGSQL_TESTS=1 DB_CONNECTION=pgsql DB_DATABASE=politica_electoral php artisan test --filter=CampanasReferenciasPostgresTest
// The CHECK and partial unique indexes, the template of a Bucaramanga campaign against the database, a round trip of
// the Excel, a puesto created in the common list that the PuestoMatcher finds, territory rows, and the migration's
// down/up with data. Everything is rolled back.
class CampanasReferenciasPostgresTest extends TestCase
{
    use DatabaseTransactions;

    private User $user;

    private string $bucaramanga;

    private string $giron;

    protected function setUp(): void
    {
        parent::setUp();

        if (! env('RUN_PGSQL_TESTS') || DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Opt-in: set RUN_PGSQL_TESTS=1 and DB_CONNECTION=pgsql against a local database.');
        }
        $this->bucaramanga = (string) DB::table('geographic_units')->where('type', 'municipality')->where('official_code', '68001')->value('id');
        $this->giron = (string) DB::table('geographic_units')->where('type', 'municipality')->where('official_code', '68307')->value('id');
        if (! $this->bucaramanga || ! $this->giron || ! Schema::hasTable('electoral_campaign_references')
            || DB::table('puestos_votacion')->where('municipio_id', $this->bucaramanga)->whereNotNull('comuna_unit_id')->count() < 2) {
            $this->markTestSkipped('The local database has no Bucaramanga puestos or the references migration is not run.');
        }

        config(['features.campanas_electorales' => ['enabled' => true, 'beta_users' => []]]);
        $this->user = $this->usuario(['view.mapa', 'view.votantes', 'write.data', 'view.campanas', 'manage.campanas']);
    }

    private function usuario(array $permisos, ?array $territorio = null): User
    {
        $u = User::create([
            'name' => 'Referencias PG', 'email' => 'referencias-pg-'.Str::random(6).'@test.local', 'password' => 'secret123',
            'role_id' => Role::where('code', 'R02_ADMIN_FUNCIONAL')->value('id'), 'permissions' => $permisos, 'territory_scope' => $territorio,
        ]);
        $u->forceFill(['campaign_id' => Campaign::DEFAULT_ID])->save();

        return $u;
    }

    private function campana(array $payload): ElectoralCampaign
    {
        $id = $this->actingAs($this->user)->postJson('/campanas-electorales', $payload + ['election_year' => 2027])->assertCreated()->json('data.campana.id');

        return ElectoralCampaign::findOrFail($id);
    }

    private function alcaldia(): ElectoralCampaign
    {
        return $this->campana(['name' => 'PG Ref Alcaldía '.Str::random(4), 'cargo' => 'alcaldia', 'scope_level' => 'municipality',
            'territorio_ids' => [$this->bucaramanga]]);
    }

    private function referencia(ElectoralCampaign $c, string $nombre = 'Alcaldía 2023'): string
    {
        return $this->actingAs($this->user)->postJson("/campanas-electorales/{$c->id}/referencias", ['nombre' => $nombre, 'anio' => 2023])
            ->assertCreated()->json('data.referencia.id');
    }

    public function test_the_checks_and_unique_indexes_hold_in_the_database(): void
    {
        $c = $this->alcaldia();
        $ref = $this->referencia($c);
        $puesto = (string) DB::table('puestos_votacion')->where('municipio_id', $this->bucaramanga)->value('id');
        $fila = fn (array $v) => DB::table('electoral_campaign_reference_values')->insert($v + [
            'id' => (string) Str::uuid(), 'electoral_campaign_reference_id' => $ref, 'created_at' => now(), 'updated_at' => now()]);

        foreach ([
            [],
            ['geographic_unit_id' => $this->bucaramanga, 'puesto_votacion_id' => $puesto],
            ['puesto_votacion_id' => $puesto, 'puestos' => 3],
            ['geographic_unit_id' => $this->bucaramanga, 'votaron' => -1],
        ] as $mala) {
            $this->assertRejected(fn () => $fila($mala));
        }
        $fila(['geographic_unit_id' => $this->bucaramanga, 'votaron' => 0]);
        $this->assertRejected(fn () => $fila(['geographic_unit_id' => $this->bucaramanga, 'votaron' => 5]));

        $nueva = fn (array $v) => DB::table('electoral_campaign_references')->insert($v + [
            'id' => (string) Str::uuid(), 'electoral_campaign_id' => $c->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertRejected(fn () => $nueva(['nombre' => 'ALCALDÍA 2023', 'anio' => 2023]));
        $this->assertRejected(fn () => $nueva(['nombre' => 'Vieja', 'anio' => 1999]));
        $this->assertRejected(fn () => $nueva(['nombre' => 'Otra principal', 'anio' => 2019, 'es_principal' => true]));
        $nueva(['nombre' => 'No principal', 'anio' => 2019, 'es_principal' => false]);
    }

    private function assertRejected(callable $fn): void
    {
        DB::beginTransaction();
        try {
            $fn();
            DB::rollBack();
            $this->fail('The database accepted a row it must reject.');
        } catch (QueryException) {
            DB::rollBack();
            $this->addToAssertionCount(1);
        }
    }

    public function test_the_template_has_every_comuna_and_puesto_and_a_round_trip_loads_only_the_changes(): void
    {
        $c = $this->alcaldia();
        $ref = $this->referencia($c);
        $comunas = DB::table('geographic_units')->whereIn('type', ['comuna', 'corregimiento'])->where('parent_id', $this->bucaramanga)->count();
        $puestos = DB::table('puestos_votacion')->where('municipio_id', $this->bucaramanga)->count();

        $res = $this->actingAs($this->user)->get("/campanas-electorales/{$c->id}/referencias/{$ref}/plantilla")->assertOk();
        $rows = $this->leer($res->streamedContent());
        $this->assertCount(1 + 1 + $comunas + $puestos, $rows);
        $this->assertSame(['NIVEL', 'CÓDIGO', 'MUNICIPIO', 'TERRITORIO / PUESTO', 'PUESTOS', 'MESAS', 'HABILITADOS', 'HOMBRES', 'MUJERES', 'VOTARON'], $rows[0]);

        // Five cells typed in five rows (municipio, two comunas, two puestos), the rest untouched.
        $cambiadas = 0;
        foreach ($rows as $i => &$r) {
            if ($i === 0 || $cambiadas >= 5) {
                continue;
            }
            if ($r[0] === 'MUNICIPIO' || ($r[0] === 'COMUNA' && $cambiadas < 3) || ($r[0] === 'PUESTO' && $cambiadas >= 3)) {
                $r[5] = 10 + $i;
                $cambiadas++;
            }
        }
        unset($r);
        $this->actingAs($this->user)->post("/campanas-electorales/{$c->id}/referencias/{$ref}/importar", ['archivo' => $this->xlsx($rows)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.cambiadas', 5)->assertJsonPath('message', 'Se cargaron 5 filas.');
        $this->assertSame(5, DB::table('electoral_campaign_reference_values')->where('electoral_campaign_reference_id', $ref)->count());
        $this->assertSame(0, DB::table('electoral_campaign_reference_values')->where('electoral_campaign_reference_id', $ref)->whereNotNull('votaron')->count(),
            'nothing typed is NULL, never 0');

        // The same file again changes nothing.
        $this->actingAs($this->user)->post("/campanas-electorales/{$c->id}/referencias/{$ref}/importar", ['archivo' => $this->xlsx($rows)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.cambiadas', 0);
    }

    public function test_a_new_puesto_joins_the_common_list_and_the_matcher_finds_it_in_its_comuna(): void
    {
        $c = $this->alcaldia();
        $ref = $this->referencia($c);
        $existente = DB::table('puestos_votacion')->where('municipio_id', $this->bucaramanga)->whereNotNull('comuna_unit_id')->orderBy('nombre')->first();
        $comuna = $existente->comuna_unit_id;
        $url = "/campanas-electorales/{$c->id}/referencias/{$ref}/datos";

        $this->actingAs($this->user)->putJson($url, ['datos' => [['puesto_nuevo' => ['nombre' => $existente->nombre.' X', 'municipio_id' => $this->bucaramanga,
            'comuna_id' => $comuna], 'mesas' => 1]]])->assertStatus(422)
            ->assertJsonPath('errors', fn ($e) => str_starts_with($e['datos.0.puesto_nuevo'][0] ?? '', '¿Es «'));

        $nombre = 'Zzq Puesto De Prueba Referencias';
        $antes = DB::table('puestos_votacion')->count();
        $this->actingAs($this->user)->putJson($url, ['datos' => [['puesto_nuevo' => ['nombre' => $nombre, 'municipio_id' => $this->bucaramanga, 'comuna_id' => $comuna],
            'habilitados' => 1200, 'hombres' => 560, 'mujeres' => 640, 'votaron' => 700]]])->assertOk()->assertJsonPath('data.puestos_creados', [mb_strtoupper($nombre)]);
        $this->assertSame($antes + 1, DB::table('puestos_votacion')->count());
        $nuevo = DB::table('puestos_votacion')->where('fuente', 'digitado campañas')->where('municipio_id', $this->bucaramanga)->latest('created_at')->first();
        $this->assertSame($comuna, $nuevo->comuna_unit_id);
        $this->assertSame(2023, (int) $nuevo->anio);

        $match = app(PuestoMatcher::class)->match($this->bucaramanga, 'zzq puesto de prueba referencias');
        $this->assertSame([PuestoMatcher::ASIGNADO, $comuna, $nuevo->id], [$match['status'], $match['comuna_id'], $match['puesto_id']]);
    }

    public function test_a_territory_user_only_gets_its_municipio(): void
    {
        $c = $this->campana(['name' => 'PG Ref Gobernación '.Str::random(4), 'cargo' => 'gobernacion', 'scope_level' => 'department']);
        $ref = $this->referencia($c, 'Gobernación 2023');
        $this->actingAs($this->user)->putJson("/campanas-electorales/{$c->id}/referencias/{$ref}/datos", ['datos' => [
            ['geographic_unit_id' => $this->giron, 'votaron' => 50000], ['geographic_unit_id' => $this->bucaramanga, 'votaron' => 260000],
        ]])->assertOk();

        $giron = $this->usuario(['view.mapa', 'view.campanas'], [$this->giron]);
        $filas = $this->actingAs($giron)->getJson("/campanas-electorales/{$c->id}")->assertOk()->json('data.referencia.filas_por_unidad');
        $this->assertSame([$this->giron], array_keys($filas));
        $this->actingAs($giron)->putJson("/campanas-electorales/{$c->id}/referencias/{$ref}/datos", ['datos' => [['geographic_unit_id' => $this->giron, 'votaron' => 1]]])
            ->assertForbidden();
    }

    public function test_the_migration_goes_down_and_up_with_data(): void
    {
        $c = $this->alcaldia();
        $ref = $this->referencia($c);
        $this->actingAs($this->user)->putJson("/campanas-electorales/{$c->id}/referencias/{$ref}/datos", ['datos' => [['geographic_unit_id' => $this->bucaramanga, 'votaron' => 1]]])
            ->assertOk();
        $migration = require database_path('migrations/2026_12_02_000001_create_electoral_campaign_references_tables.php');

        $migration->down();
        $this->assertFalse(Schema::hasTable('electoral_campaign_reference_values'));
        $this->assertFalse(Schema::hasTable('electoral_campaign_references'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('electoral_campaign_reference_values'));
    }

    private function xlsx(array $rows): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'refpg').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues($row));
        }
        $writer->close();

        return new UploadedFile($path, 'referencia.xlsx', null, null, true);
    }

    private function leer(string $content): array
    {
        $path = tempnam(sys_get_temp_dir(), 'refpg').'.xlsx';
        file_put_contents($path, $content);
        $reader = new Reader;
        $reader->open($path);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
            break;
        }
        $reader->close();

        return $rows;
    }
}
