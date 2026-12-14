<?php

namespace Tests\Feature;

use App\Models\Campaign;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

// Opt-in: votantes:marcar-funcionarios on the real schema, with SYNTHETIC data (prefix «Zzxpf», cédulas 9100000xx), and the time
// of the match against 129.000 fichas. RUN_PGSQL_TESTS=1 DB_CONNECTION=pgsql DB_DATABASE=politica_electoral php artisan test --filter=MarcarFuncionariosPostgresTest
// Everything is rolled back by DatabaseTransactions.
class MarcarFuncionariosPostgresTest extends TestCase
{
    use DatabaseTransactions;

    private string $dir;

    private string $excel;

    protected function setUp(): void
    {
        parent::setUp();
        if (! env('RUN_PGSQL_TESTS') || DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Opt-in: set RUN_PGSQL_TESTS=1 and DB_CONNECTION=pgsql against a local database.');
        }
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'funcpg_'.Str::random(8);
        mkdir($this->dir);
        $this->excel = $this->dir.DIRECTORY_SEPARATOR.'funcionarios.xlsx';
    }

    private function ficha(string $nombre, ?string $cedula, ?string $tel = null, array $extra = []): string
    {
        $id = (string) Str::uuid();
        DB::table('lideres')->insert(array_merge([
            'id' => $id, 'campaign_id' => Campaign::DEFAULT_ID, 'nombre' => $nombre, 'cedula' => $cedula, 'telefono' => $tel, 'municipio' => 'Bucaramanga',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ], $extra));

        return $id;
    }

    private function excel(array $filas): void
    {
        $libro = new Spreadsheet;
        $hoja = $libro->getActiveSheet();
        $hoja->setTitle('Activos');
        $hoja->fromArray([['CEDULA', 'NOMBRE', 'PERFIL', 'CONTACTO', 'PROVINCIA', 'MUNICIPIO POLITICO', 'BARRIO', 'DIRECCION', 'MUNICIPIO LABORAL', 'ENTIDAD', 'PROGRAMA', 'edad']]);
        foreach ($filas as $i => $f) {
            foreach (['cedula', 'nombre', 'perfil', 'contacto', 'provincia', 'municipio'] as $c => $clave) {
                $hoja->setCellValueExplicit(chr(65 + $c).($i + 2), (string) ($f[$clave] ?? ''), DataType::TYPE_STRING);
            }
        }
        (new Xlsx($libro))->save($this->excel);
    }

    private function correr(array $extra = []): string
    {
        $this->assertSame(0, Artisan::call('votantes:marcar-funcionarios', ['archivo' => $this->excel, '--campaign' => Campaign::DEFAULT_ID, '--out' => $this->dir.DIRECTORY_SEPARATOR.'csv'] + $extra));

        return Artisan::output();
    }

    public function test_the_real_schema_marks_creates_and_reverts(): void
    {
        $a = $this->ficha('Zzxpf Uno Prueba', '910000001');
        $ex = $this->ficha('Zzxpf Dos Tormenta', '910000002', null, ['exfuncionario' => true]);
        $this->excel([
            ['cedula' => '910.000.001', 'nombre' => 'ZZXPF UNO PRUEBA'],
            ['cedula' => '910000002', 'nombre' => 'ZZXPF DOS TORMENTA'],
            ['cedula' => '910000003', 'nombre' => 'ZZXPF TRES NUBES', 'perfil' => 'FISIOTERAPEUTA', 'contacto' => '3001239993', 'municipio' => 'SOCORRO'],
            ['nombre' => 'ZZXPF CUATRO RIO', 'municipio' => 'Narnia'],
        ]);
        $antes = [DB::table('lideres')->count(), DB::table('audit_logs')->count()];

        $this->correr();
        $this->assertSame($antes, [DB::table('lideres')->count(), DB::table('audit_logs')->count()], 'dry run');

        $salida = $this->correr(['--apply' => true]);
        $this->assertTrue((bool) DB::table('lideres')->where('id', $a)->value('funcionario'));
        $this->assertFalse((bool) DB::table('lideres')->where('id', $ex)->value('funcionario'), 'an ex-funcionario is not touched');
        $tres = DB::table('lideres')->where('nombre', 'ZZXPF TRES NUBES')->sole();
        $this->assertTrue((bool) $tres->funcionario);
        $this->assertSame('Socorro', $tres->municipio);
        $this->assertNotNull($tres->geographic_unit_id);
        $this->assertNull($tres->cargo);
        $this->assertSame('excel_funcionarios', $tres->origen);
        $cuatro = DB::table('lideres')->where('nombre', 'ZZXPF CUATRO RIO')->sole();
        $this->assertNull($cuatro->geographic_unit_id);
        $this->assertTrue((bool) json_decode($cuatro->migracion_flags, true)['sin_municipio']);

        $despues = [DB::table('lideres')->count(), DB::table('audit_logs')->count()];
        $this->correr(['--apply' => true]);
        $this->assertSame($despues, [DB::table('lideres')->count(), DB::table('audit_logs')->count()], 'idempotent');

        preg_match('/(funcionarios-excel-\d{8}-\d{6}-[a-z0-9]{4})/', $salida, $m);
        $this->assertSame(0, Artisan::call('votantes:marcar-funcionarios', ['--campaign' => Campaign::DEFAULT_ID, '--revert' => $m[1], '--apply' => true]));
        $this->assertFalse((bool) DB::table('lideres')->where('id', $a)->value('funcionario'));
        $this->assertSame(0, DB::table('lideres')->where('origen', 'excel_funcionarios')->count());
    }

    public function test_the_match_against_129k_fichas_is_one_pass(): void
    {
        DB::statement(<<<'SQL'
            INSERT INTO lideres (id, nombre, cedula, telefono, municipio, tipo, campaign_id, is_active, created_at, updated_at)
            SELECT uuid_generate_v4(), 'Zzperf Nombre' || translate(g::text, '0123456789', 'abcdefghij') || ' Apellido' || translate((g % 997)::text, '0123456789', 'abcdefghij'),
                   '92' || lpad(g::text, 9, '0'), '3' || lpad((g * 7919 % 1000000000)::text, 9, '0'), 'Bucaramanga', 'votante', ?, true, now(), now()
            FROM generate_series(1, 129000) g
            SQL, [Campaign::DEFAULT_ID]);
        $filas = [];
        foreach (range(1, 300) as $i) {
            // The name of the ficha with that cédula (letters instead of digits, as the INSERT builds it).
            $filas[] = ['cedula' => '92'.str_pad((string) $i, 9, '0', STR_PAD_LEFT), 'nombre' => 'Zzperf Nombre'.strtr((string) $i, '0123456789', 'abcdefghij').' Apellido'.strtr((string) ($i % 997), '0123456789', 'abcdefghij')];
            $filas[] = ['nombre' => strtoupper('ZZPERF PERSONA NUEVA'.strtr((string) $i, '0123456789', 'abcdefghij'))];
        }
        $this->excel($filas);

        $t = microtime(true);
        $salida = $this->correr();
        $segundos = microtime(true) - $t;
        fwrite(STDERR, sprintf("\n[funcionarios excel] 129.000 fichas, 600 filas: %.1f s, pico %.0f MB\n", $segundos, memory_get_peak_usage(true) / 1048576));

        $this->assertMatchesRegularExpression('/confirmadas_cedula\s*\|\s*300\b/', $salida);
        $this->assertMatchesRegularExpression('/creadas\s*\|\s*300\b/', $salida);
        $this->assertLessThan(60, $segundos);
    }
}
