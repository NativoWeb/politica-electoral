<?php

namespace Tests\Feature;

use App\Models\Campaign;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

// Opt-in: alcance:importar-excel on the real schema, with SYNTHETIC fichas (prefix «Zzxpg»), and the time of the match
// against 129.000 fichas. RUN_PGSQL_TESTS=1 DB_CONNECTION=pgsql DB_DATABASE=politica_electoral php artisan test --filter=AlcanceImportarExcelPostgresTest
// Everything is rolled back by DatabaseTransactions.
class AlcanceImportarExcelPostgresTest extends TestCase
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
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'alcpg_'.Str::random(8);
        mkdir($this->dir);
        $this->excel = $this->dir.DIRECTORY_SEPARATOR.'comunera.xlsx';
    }

    private function ficha(string $nombre, ?string $tel, string $municipio, string $campaign = Campaign::DEFAULT_ID): string
    {
        $id = (string) Str::uuid();
        DB::table('lideres')->insert([
            'id' => $id, 'campaign_id' => $campaign, 'nombre' => $nombre, 'telefono' => $tel, 'municipio' => $municipio,
            'geographic_unit_id' => DB::table('geographic_units')->where('type', 'municipality')->where('canonical_name', $municipio)->value('id'),
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function excel(array $filas): void
    {
        $libro = new Spreadsheet;
        $hoja = $libro->getActiveSheet();
        $hoja->setTitle('COMUNERA');
        $hoja->fromArray([['PROVINCIA', 'MUNICIPIO', 'NOMBRE', 'CARGO', 'CONTACTO', 'VOTOS', 'PARTIDO', 'OBSERVACION'], ...$filas]);
        (new Xlsx($libro))->save($this->excel);
    }

    private function correr(array $extra = []): string
    {
        $this->assertSame(0, Artisan::call('alcance:importar-excel', ['archivo' => $this->excel, '--campaign' => Campaign::DEFAULT_ID, '--out' => $this->dir.DIRECTORY_SEPARATOR.'csv'] + $extra));

        return Artisan::output();
    }

    private function alcance(string $id): array
    {
        return DB::table('lider_municipios_influencia')->where('lider_id', $id)->where('alcance_politico', true)->pluck('municipio_name')->sort()->values()->all();
    }

    public function test_the_real_schema_matches_creates_and_reverts(): void
    {
        $a = $this->ficha('Zzxpg Perez Gomez', '3001119991', 'Bucaramanga');
        $b = $this->ficha('Gomez Zzxpg Ramirez', null, 'Bucaramanga');
        $c = $this->ficha('Zzxpg Otro Grupo', '3001119993', 'Bucaramanga', DB::table('campaigns')->where('id', '!=', Campaign::DEFAULT_ID)->value('id') ?? Campaign::DEFAULT_ID);
        $this->excel([
            ['SANTANDER', 'SOCORRO', 'ZZXPG PEREZ GOMEZ', 'LIDER', '300 111 9991', '', '', ''],
            ['SANTANDER', 'Suaita', 'ZZXPG RAMIREZ GOMEZ', 'LIDER', '', '', '', ''],
            ['SANTANDER', 'CONTRATACIÓN', 'ZZXPG NUEVO', 'CONCEJAL', '3001119994 - 6001234', '10', 'PARTIDO', ''],
            ['SANTANDER', 'GUADALUPE', 'ZZXPG NUEVO', 'CONCEJAL', '', '', '', ''],
            ['SANTANDER', 'SUAITA-BUCARAMANGA', 'ZZXPG SUCIO', 'LIDER', '', '', '', ''],
        ]);

        $antes = [DB::table('lideres')->count(), DB::table('lider_municipios_influencia')->count()];
        $this->correr();
        $this->assertSame($antes, [DB::table('lideres')->count(), DB::table('lider_municipios_influencia')->count()], 'dry run');

        $salida = $this->correr(['--apply' => true]);
        $this->assertSame(['Socorro'], $this->alcance($a));
        $this->assertSame(['Suaita'], $this->alcance($b));
        $this->assertSame([], $this->alcance($c));
        $nueva = DB::table('lideres')->where('origen', 'excel_alcance')->where('nombre', 'Zzxpg Nuevo')->sole();
        $this->assertSame('', $nueva->municipio);
        $this->assertNull($nueva->geographic_unit_id);
        $this->assertSame(['Contratación', 'Guadalupe'], $this->alcance($nueva->id));
        $this->assertTrue((bool) json_decode($nueva->migracion_flags, true)['sin_municipio']);

        $despues = [DB::table('lideres')->count(), DB::table('lider_municipios_influencia')->count()];
        $this->correr(['--apply' => true]);
        $this->assertSame($despues, [DB::table('lideres')->count(), DB::table('lider_municipios_influencia')->count()], 'idempotent');

        preg_match('/(alcance-excel-\d{8}-\d{6}-[a-z0-9]{4})/', $salida, $m);
        $this->assertSame(0, Artisan::call('alcance:importar-excel', ['--campaign' => Campaign::DEFAULT_ID, '--revert' => $m[1], '--apply' => true]));
        $this->assertSame([], $this->alcance($a));
        $this->assertSame(0, DB::table('lideres')->where('origen', 'excel_alcance')->count());
        $this->assertSame($antes, [DB::table('lideres')->count(), DB::table('lider_municipios_influencia')->count()]);
    }

    public function test_the_match_against_129k_fichas_is_one_pass(): void
    {
        DB::statement(<<<'SQL'
            INSERT INTO lideres (id, nombre, telefono, municipio, tipo, campaign_id, geographic_unit_id, is_active, created_at, updated_at)
            SELECT uuid_generate_v4(), 'Zzperf Nombre' || translate(g::text, '0123456789', 'abcdefghij') || ' Apellido' || translate((g % 997)::text, '0123456789', 'abcdefghij'), '3' || lpad((g * 7919 % 1000000000)::text, 9, '0'),
                   m.canonical_name, 'votante', ?, m.id, true, now(), now()
            FROM generate_series(1, 129000) g
            JOIN (SELECT id, canonical_name, row_number() OVER (ORDER BY id) AS n FROM geographic_units WHERE type = 'municipality') m ON m.n = (g % 87) + 1
            SQL, [Campaign::DEFAULT_ID]);
        $filas = [];
        foreach (range(1, 300) as $i) {
            $filas[] = ['SANTANDER', 'SOCORRO', strtoupper('ZZPERF NOMBRE'.strtr((string) $i, '0123456789', 'abcdefghij').' APELLIDO'.strtr((string) ($i % 997), '0123456789', 'abcdefghij')), 'LIDER', '', '', '', ''];
            $filas[] = ['SANTANDER', 'SUAITA', strtoupper('ZZPERF PERSONA NUEVA'.strtr((string) $i, '0123456789', 'abcdefghij')), 'LIDER', '3009'.str_pad((string) $i, 6, '0', STR_PAD_LEFT), '', '', ''];
        }
        $this->excel($filas);

        $t = microtime(true);
        $salida = $this->correr();
        $segundos = microtime(true) - $t;
        fwrite(STDERR, sprintf("\n[alcance excel] 129.000 fichas, 600 filas: %.1f s, pico %.0f MB\n", $segundos, memory_get_peak_usage(true) / 1048576));

        // 4 of the 300 live in Socorro already (their origin): «ya viven allí», not an alcance to add.
        $this->assertMatchesRegularExpression('/alcances_por_agregar\s*\|\s*296/', $salida);
        $this->assertMatchesRegularExpression('/ya_viven_alli\s*\|\s*4/', $salida);
        $this->assertMatchesRegularExpression('/nuevas\s*\|\s*300/', $salida);
        $this->assertLessThan(60, $segundos);
    }
}
