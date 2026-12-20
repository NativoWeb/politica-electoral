<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Services\Lideres\ImportadorLideresExcel;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

// Opt-in: lideres:importar-excel en el esquema real (PostgreSQL) con fichas SINTÉTICAS (prefijo «Zzxpg», cédulas 9100xxxx).
// RUN_PGSQL_TESTS=1 DB_CONNECTION=pgsql DB_DATABASE=politica_electoral php artisan test --filter=LideresImportarExcelPostgresTest
// Todo se deshace con DatabaseTransactions.
class LideresImportarExcelPostgresTest extends TestCase
{
    use DatabaseTransactions;

    private string $dir = '';

    private string $excel = '';

    protected function setUp(): void
    {
        parent::setUp();
        if (! env('RUN_PGSQL_TESTS') || DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Opt-in: set RUN_PGSQL_TESTS=1 and DB_CONNECTION=pgsql against a local database.');
        }
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'lidpg_'.Str::random(8);
        mkdir($this->dir);
        $this->excel = $this->dir.DIRECTORY_SEPARATOR.'lideres.xlsx';
    }

    protected function tearDown(): void
    {
        if ($this->excel !== '') {
            @unlink($this->excel);
            @rmdir($this->dir);
        }
        parent::tearDown();
    }

    private function escribirExcel(array $filas): void
    {
        $libro = new Spreadsheet;
        $hoja = $libro->getActiveSheet();
        $hoja->setCellValue('A1', 'EQUIPO LIDERES GIRON');
        foreach (['No.', 'NOMBRE', 'CEDULA', 'CELULAR', 'DIRECCIÓN', 'BARRIO', 'FECHA DE CUMPLEAÑOS', 'PROFESIÓN/ACTIVIDAD'] as $j => $h) {
            $hoja->setCellValue([$j + 1, 2], $h);
        }
        foreach ($filas as $i => $fila) {
            foreach ($fila as $j => $v) {
                $hoja->setCellValueExplicit([$j + 2, $i + 3], (string) $v, DataType::TYPE_STRING);
            }
        }
        (new Xlsx($libro))->save($this->excel);
    }

    public function test_el_esquema_real_llena_vacios_crea_revierte_y_es_idempotente(): void
    {
        $giron = DB::table('geographic_units')->where('type', 'municipality')->where('canonical_name', 'Girón')->value('id');
        $this->assertNotNull($giron, 'la BD local debe tener Girón');
        $existente = (string) Str::uuid();
        DB::table('lideres')->insert([
            'id' => $existente, 'campaign_id' => Campaign::DEFAULT_ID, 'nombre' => 'Zzxpg Existente Uno', 'cedula' => '91000001', 'municipio' => 'Girón',
            'geographic_unit_id' => $giron, 'cargo' => 'Concejal', 'telefono' => null, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->escribirExcel([
            ['ZZXPG EXISTENTE UNO', '91.000.001', '3001110001', 'Calle 1', 'giron centro', '04/03/1985', 'Docente'],
            ['Zzxpg Nueva Dos', '91000002', '3001110002', '', '', '', ''],
            ['Zzxpg Sin Cedula', '', '3001110003', '', '', '', ''],
        ]);
        $antes = DB::table('lideres')->count();

        $this->assertSame(0, Artisan::call('lideres:importar-excel', ['archivo' => $this->excel]));
        $this->assertSame($antes, DB::table('lideres')->count(), 'el ensayo no escribe');

        $this->assertSame(0, Artisan::call('lideres:importar-excel', ['archivo' => $this->excel, '--aplicar' => true, '--grupo' => 'centro-democratico']));
        $marca = json_decode((string) DB::table('audit_logs')->where('action', ImportadorLideresExcel::ACCION)->where('entity_id', $existente)->value('metadata'), true)['marca'];
        $f = DB::table('lideres')->where('id', $existente)->first();
        $this->assertSame('3001110001', $f->telefono);
        $this->assertSame('Concejal, Líder', $f->cargo);
        $this->assertSame('1985-03-04', $f->fecha_nacimiento);
        $nueva = DB::table('lideres')->where('cedula', '91000002')->first();
        $this->assertSame('Girón', $nueva->municipio);
        $this->assertSame('Líder', $nueva->cargo);
        $this->assertSame($antes + 1, DB::table('lideres')->count());

        $this->assertSame(0, Artisan::call('lideres:importar-excel', ['archivo' => $this->excel, '--aplicar' => true, '--grupo' => 'centro-democratico']));
        $this->assertSame($antes + 1, DB::table('lideres')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', ImportadorLideresExcel::ACCION)->where('entity_id', $existente)->count(), 'la 2.ª corrida no audita nada');

        $this->assertSame(0, Artisan::call('lideres:importar-excel', ['--revertir' => $marca, '--aplicar' => true, '--grupo' => 'centro-democratico']));
        $this->assertSame($antes, DB::table('lideres')->count());
        $f = DB::table('lideres')->where('id', $existente)->first();
        $this->assertNull($f->telefono);
        $this->assertSame('Concejal', $f->cargo);
    }
}
