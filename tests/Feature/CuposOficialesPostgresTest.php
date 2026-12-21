<?php

namespace Tests\Feature;

use App\Services\Cupos\CuposElectorales;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

// Opt-in: cupos:importar-excel + CuposElectorales on the REAL schema (uuid, FK to geographic_units, unique key), with SYNTHETIC municipios
// (prefix «Zzcq»). RUN_PGSQL_TESTS=1 DB_CONNECTION=pgsql DB_DATABASE=politica_electoral php artisan test --filter=CuposOficialesPostgresTest
// Only against a scratch/local database. The migration is run inside the transaction when the table does not exist yet; everything rolls back.
class CuposOficialesPostgresTest extends TestCase
{
    use DatabaseTransactions;

    private string $dir = '';

    private array $m = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (! env('RUN_PGSQL_TESTS') || DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Opt-in: set RUN_PGSQL_TESTS=1 and DB_CONNECTION=pgsql against a local database.');
        }
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'zzcq_'.Str::random(8);
        mkdir($this->dir);
        if (! Schema::hasTable('cupos_oficiales')) {
            (require database_path('migrations/2026_12_21_000001_create_cupos_oficiales_table.php'))->up();
        }

        $santander = DB::table('geographic_units')->where('type', 'department')->where('canonical_name', 'Santander')->value('id')
            ?? tap((string) Str::uuid(), fn ($id) => DB::table('geographic_units')->insert(['id' => $id, 'type' => 'department', 'canonical_name' => 'Santander', 'created_at' => now(), 'updated_at' => now()]));
        $prov = $this->unidad('province', 'Zzcq Provincia', $santander);
        foreach (['Zzcq Alfa', 'Zzcq Beta'] as $n) {
            $this->m[$n] = $this->unidad('municipality', $n, $prov);
        }
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '') {
            foreach (glob($this->dir.DIRECTORY_SEPARATOR.'*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->dir);
        }
        parent::tearDown();
    }

    private function unidad(string $type, string $name, string $parent): string
    {
        $id = (string) Str::uuid();
        DB::table('geographic_units')->insert(['id' => $id, 'type' => $type, 'canonical_name' => $name, 'parent_id' => $parent, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function excel(array $filas, int $total): string
    {
        $libro = new Spreadsheet;
        $sheet = $libro->getActiveSheet()->setTitle('Concejales Santander 2023');
        $sheet->fromArray([['Departamento', 'Municipio', 'Curules']], null, 'A3');
        $fila = 4;
        foreach ($filas as [$mun, $cur]) {
            $sheet->setCellValueExplicit([1, $fila], 'Santander', DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([2, $fila], $mun, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([3, $fila], (string) $cur, DataType::TYPE_STRING);
            $fila++;
        }
        $sheet->setCellValueExplicit([2, $fila], 'TOTAL DE CURULES', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit([3, $fila], (string) $total, DataType::TYPE_STRING);
        $ruta = $this->dir.DIRECTORY_SEPARATOR.'zzcq.xlsx';
        (new Xlsx($libro))->save($ruta);

        return $ruta;
    }

    public function test_import_and_cuposelectorales_on_the_real_schema(): void
    {
        $archivo = $this->excel([['Zzcq Alfa', 19], ['Zzcq Beta', 7]], 26);
        $this->assertSame(0, DB::table('cupos_oficiales')->count(), 'scratch database: the table starts empty');

        $this->assertSame(0, Artisan::call('cupos:importar-excel', ['archivo' => $archivo]));
        $this->assertStringContainsString('ENSAYO', Artisan::output());
        $this->assertSame(0, DB::table('cupos_oficiales')->count());

        $this->assertSame(0, Artisan::call('cupos:importar-excel', ['archivo' => $archivo, '--aplicar' => true]), Artisan::output());
        $this->assertSame(2, DB::table('cupos_oficiales')->count());
        $this->assertSame(0, Artisan::call('cupos:importar-excel', ['archivo' => $archivo, '--aplicar' => true]));
        $this->assertSame(2, DB::table('cupos_oficiales')->count(), 'idempotent');
        $audit = DB::table('audit_logs')->where('action', 'CUPOS_OFICIALES_IMPORTADOS')->orderByDesc('created_at')->first();
        $this->assertSame('zzcq.xlsx', json_decode($audit->metadata, true)['archivo']);

        $c = app(CuposElectorales::class)->cupos();
        $this->assertEquals([$this->m['Zzcq Alfa'] => 19, $this->m['Zzcq Beta'] => 7], $c['concejo']);
        $this->assertFalse($c['provisional']);
        $this->assertStringStartsWith('Cupos de concejo: oficiales (periodo 2024-2027). ', $c['fuente']);
    }

    public function test_a_bad_file_aborts_and_the_database_enforces_fk_and_uniqueness(): void
    {
        $this->assertSame(1, Artisan::call('cupos:importar-excel', ['archivo' => $this->excel([['Zzcq Alfa', 19], ['Zzcq Fantasma', 7]], 26), '--aplicar' => true]));
        $this->assertSame(0, DB::table('cupos_oficiales')->count());

        $fila = ['corporacion' => 'concejo', 'cupos' => 5, 'periodo' => '2024-2027', 'fuente' => 'x', 'created_at' => now(), 'updated_at' => now()];
        try {
            DB::transaction(fn () => DB::table('cupos_oficiales')->insert(['id' => (string) Str::uuid(), 'geographic_unit_id' => (string) Str::uuid()] + $fila));
            $this->fail('the FK must refuse a municipio that does not exist');
        } catch (QueryException $e) {
            $this->assertStringContainsString('cupos_oficiales_geographic_unit_id_foreign', $e->getMessage());
        }
        DB::table('cupos_oficiales')->insert(['id' => (string) Str::uuid(), 'geographic_unit_id' => $this->m['Zzcq Alfa']] + $fila);
        try {
            DB::transaction(fn () => DB::table('cupos_oficiales')->insert(['id' => (string) Str::uuid(), 'geographic_unit_id' => $this->m['Zzcq Alfa']] + $fila));
            $this->fail('the unique key must refuse a repeated municipio and periodo');
        } catch (QueryException $e) {
            $this->assertStringContainsString('cupos_oficiales_unico', $e->getMessage());
        }
    }
}
