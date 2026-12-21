<?php

namespace Tests\Feature;

use App\Services\Cupos\CuposElectorales;
use App\Services\Cupos\ImportadorCuposOficiales;
use App\Services\Cupos\Resumen2027;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

// cupos:importar-excel + CuposElectorales with the table cupos_oficiales (docs/alcance-politico.md, «Cupos 2027») on SQLite, with SYNTHETIC
// municipios (prefix «Zzco») and a fixture Excel generated here. The real schema is in CuposOficialesPostgresTest.
class CuposOficialesTest extends TestCase
{
    private string $dir;

    private array $m = [];

    private string $evento;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'zzco_'.Str::random(8);
        mkdir($this->dir);

        Schema::create('geographic_units', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('type');
            $t->string('canonical_name');
            $t->uuid('parent_id')->nullable();
            $t->timestamps();
        });
        foreach (['electoral_events' => fn (Blueprint $t) => [$t->string('name'), $t->date('election_date')->nullable()],
            'offices' => fn (Blueprint $t) => [$t->string('name')], 'corporations' => fn (Blueprint $t) => [$t->string('name')]] as $tabla => $columnas) {
            Schema::create($tabla, function (Blueprint $t) use ($columnas) {
                $t->uuid('id')->primary();
                $columnas($t);
            });
        }
        Schema::create('contests', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('electoral_event_id');
            $t->uuid('office_id')->nullable();
            $t->uuid('corporation_id')->nullable();
            $t->uuid('geographic_unit_id')->nullable();
            $t->integer('seats')->default(1);
        });
        Schema::create('audit_logs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id')->nullable();
            $t->string('action', 80);
            $t->string('entity_type', 80)->nullable();
            $t->uuid('entity_id')->nullable();
            $t->json('metadata')->nullable();
            $t->json('before_state')->nullable();
            $t->json('after_state')->nullable();
            $t->string('ip_address', 45)->nullable();
            $t->text('user_agent')->nullable();
            $t->string('correlation_id', 50)->nullable();
            $t->timestamp('created_at')->useCurrent();
        });
        $this->migracion()->up();

        $santander = $this->unidad('department', 'Santander');
        $prov = $this->unidad('province', 'Zzco Provincia', $santander);
        foreach (['Zzco Alfa', 'Zzco Beta', 'Zzco Gamma', 'Zzco Ñandú'] as $n) {
            $this->m[$n] = $this->unidad('municipality', $n, $prov);
        }
        // Same name in another department: it must not make «Zzco Alfa» ambiguous.
        $otro = $this->unidad('department', 'Zzco Otro Depto');
        $this->unidad('municipality', 'Zzco Alfa', $this->unidad('province', 'Zzco Otra Provincia', $otro));

        // contests.seats of 2023 (the provisional source): Alfa 18 (official 19), Beta 11 (same), Gamma without concejo contest.
        $this->evento = (string) Str::uuid();
        DB::table('electoral_events')->insert(['id' => $this->evento, 'name' => 'Zzco Elecciones territoriales 2023', 'election_date' => '2023-10-29']);
        $this->contest('concejo', $this->m['Zzco Alfa'], 18);
        $this->contest('concejo', $this->m['Zzco Beta'], 11);
        $this->contest('alcaldia', $this->m['Zzco Alfa'], 1);
        $this->contest('alcaldia', $this->m['Zzco Beta'], 1);
        $this->contest('asamblea', null, 16);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.DIRECTORY_SEPARATOR.'*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function migracion(): object
    {
        return require database_path('migrations/2026_12_21_000001_create_cupos_oficiales_table.php');
    }

    private function unidad(string $type, string $name, ?string $parent = null): string
    {
        $id = (string) Str::uuid();
        DB::table('geographic_units')->insert(['id' => $id, 'type' => $type, 'canonical_name' => $name, 'parent_id' => $parent]);

        return $id;
    }

    private function contest(string $tipo, ?string $mun, int $seats): void
    {
        $nombre = fn (string $tabla, string $n) => DB::table($tabla)->where('name', $n)->value('id') ?? tap((string) Str::uuid(), fn ($id) => DB::table($tabla)->insert(['id' => $id, 'name' => $n]));
        DB::table('contests')->insert(['id' => (string) Str::uuid(), 'electoral_event_id' => $this->evento,
            'office_id' => $tipo === 'alcaldia' ? $nombre('offices', 'Alcaldía') : null,
            'corporation_id' => $tipo === 'concejo' ? $nombre('corporations', 'Concejo') : ($tipo === 'asamblea' ? $nombre('corporations', 'Asamblea') : null),
            'geographic_unit_id' => $mun, 'seats' => $seats]);
    }

    // The official layout: two title rows, the headers, one row per municipio (curules as TEXT) and «TOTAL DE CURULES».
    private function excel(array $filas, ?int $total = null, string $hoja = 'Concejales Santander 2023', string $nombre = 'zzco.xlsx', ?array $cabecera = ['Departamento', 'Municipio', 'Curules']): string
    {
        $libro = new Spreadsheet;
        $sheet = $libro->getActiveSheet()->setTitle($hoja);
        $sheet->setCellValue('A1', 'ELECCIONES TERRITORIALES 2023 – SANTANDER');
        $sheet->setCellValue('A2', 'Curules para concejo municipal por municipio – periodo constitucional 2024-2027');
        $fila = 3;
        if ($cabecera) {
            foreach ($cabecera as $c => $v) {
                $sheet->setCellValue([$c + 1, $fila], $v);
            }
            $fila++;
        }
        foreach ($filas as [$dep, $mun, $cur]) {
            $sheet->setCellValueExplicit([1, $fila], (string) $dep, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([2, $fila], (string) $mun, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([3, $fila], (string) $cur, DataType::TYPE_STRING);
            $fila++;
        }
        if ($total !== null) {
            $sheet->setCellValueExplicit([2, $fila], 'TOTAL DE CURULES', DataType::TYPE_STRING);
            $sheet->setCellValueExplicit([3, $fila], (string) $total, DataType::TYPE_STRING);
        }
        $ruta = $this->dir.DIRECTORY_SEPARATOR.$nombre;
        (new Xlsx($libro))->save($ruta);

        return $ruta;
    }

    private function valido(array $cambios = []): array
    {
        return array_replace([['Santander', 'Zzco Alfa', 19], ['Santander', 'Zzco Beta', 11], ['Santander', 'Zzco Gamma', 7], ['Santander', 'Zzco Ñandú', 9]], $cambios);
    }

    private function comando(string $archivo, array $extra = []): array
    {
        $codigo = Artisan::call('cupos:importar-excel', ['archivo' => $archivo] + $extra);

        return [$codigo, Artisan::output()];
    }

    private function filas(): int
    {
        return DB::table('cupos_oficiales')->count();
    }

    public function test_apply_creates_the_rows_and_audits_without_the_path(): void
    {
        $archivo = $this->excel($this->valido(), 46);

        [$codigo, $salida] = $this->comando($archivo, ['--aplicar' => true]);

        $this->assertSame(0, $codigo, $salida);
        $this->assertSame(4, $this->filas());
        $this->assertSame(19, (int) DB::table('cupos_oficiales')->where('geographic_unit_id', $this->m['Zzco Alfa'])->value('cupos'));
        $this->assertSame(9, (int) DB::table('cupos_oficiales')->where('geographic_unit_id', $this->m['Zzco Ñandú'])->value('cupos'));
        $fila = DB::table('cupos_oficiales')->first();
        $this->assertSame('concejo', $fila->corporacion);
        $this->assertSame('2024-2027', $fila->periodo);
        $this->assertSame(ImportadorCuposOficiales::FUENTE, $fila->fuente);

        $audit = DB::table('audit_logs')->where('action', 'CUPOS_OFICIALES_IMPORTADOS')->get();
        $this->assertCount(1, $audit);
        $meta = json_decode($audit[0]->metadata, true);
        $this->assertSame('zzco.xlsx', $meta['archivo']);
        $this->assertSame(4, $meta['creadas']);
        $this->assertSame(46, $meta['total']);
        $this->assertStringNotContainsString($this->dir, $audit[0]->metadata);
    }

    public function test_the_dry_run_writes_nothing_and_reports_counts_and_differences(): void
    {
        [$codigo, $salida] = $this->comando($this->excel($this->valido(), 46));

        $this->assertSame(0, $codigo, $salida);
        $this->assertSame(0, $this->filas());
        $this->assertSame(0, DB::table('audit_logs')->count());
        $this->assertStringContainsString('ENSAYO', $salida);
        $this->assertMatchesRegularExpression('/Suma de curules\s*\|\s*46/', $salida);
        $this->assertMatchesRegularExpression('/suma del concejo\s*\|\s*29/', $salida);
        $this->assertMatchesRegularExpression('/Coinciden con contests.seats\s*\|\s*1\b/', $salida);
        $this->assertMatchesRegularExpression('/Difieren de contests.seats\s*\|\s*1\b/', $salida);
        $this->assertMatchesRegularExpression('/Sin dato en contests.seats\s*\|\s*2\b/', $salida);
        $this->assertStringContainsString('Zzco Alfa: 19 / 18', $salida);
        $this->assertStringContainsString('Zzco Gamma: 7 / sin dato', $salida);
        $this->assertSame(18, (int) DB::table('contests')->where('geographic_unit_id', $this->m['Zzco Alfa'])->whereNotNull('corporation_id')->value('seats'), 'contests.seats untouched');
    }

    public function test_it_is_idempotent_and_a_file_with_other_numbers_updates_only_those_rows(): void
    {
        $this->comando($this->excel($this->valido(), 46), ['--aplicar' => true]);
        $antes = DB::table('cupos_oficiales')->pluck('id', 'geographic_unit_id')->all();

        [, $salida] = $this->comando($this->excel($this->valido(), 46), ['--aplicar' => true]);
        $this->assertMatchesRegularExpression('/creadas\s*\|\s*0/', $salida);
        $this->assertMatchesRegularExpression('/actualizadas\s*\|\s*0/', $salida);
        $this->assertMatchesRegularExpression('/sin_cambio\s*\|\s*4/', $salida);
        $this->assertSame(1, DB::table('audit_logs')->count(), 'a run without changes is not audited');

        $nuevo = $this->valido([2 => ['Santander', 'Zzco Gamma', 9]]);
        [, $ensayo] = $this->comando($this->excel($nuevo, 48));
        $this->assertStringContainsString('actualiza Zzco Gamma: 7 -> 9', $ensayo);
        $this->assertSame(7, (int) DB::table('cupos_oficiales')->where('geographic_unit_id', $this->m['Zzco Gamma'])->value('cupos'), 'the dry run did not update');

        [, $salida] = $this->comando($this->excel($nuevo, 48), ['--aplicar' => true]);
        $this->assertMatchesRegularExpression('/actualizadas\s*\|\s*1/', $salida);
        $this->assertSame(9, (int) DB::table('cupos_oficiales')->where('geographic_unit_id', $this->m['Zzco Gamma'])->value('cupos'));
        $this->assertSame(4, $this->filas());
        $this->assertSame($antes, DB::table('cupos_oficiales')->pluck('id', 'geographic_unit_id')->all(), 'same rows, no duplicates');
        $this->assertSame(2, DB::table('audit_logs')->count());
    }

    public function test_names_are_matched_without_accents_or_case(): void
    {
        $a = app(ImportadorCuposOficiales::class)->analizar($this->excel([['Santander', '  ZZCO   alfa ', 19], ['santander', 'zzco ñandú', 9]]), '2024-2027');

        $this->assertSame([], $a['errores']);
        $this->assertSame([$this->m['Zzco Alfa'], $this->m['Zzco Ñandú']], array_column($a['filas'], 'id'));
    }

    public function test_it_aborts_without_writing_anything_on_each_kind_of_bad_file(): void
    {
        $this->unidad('municipality', 'Zzco Repetido', $this->unidad('province', 'Zzco P2', DB::table('geographic_units')->where('canonical_name', 'Santander')->value('id')));
        $this->unidad('municipality', 'ZZCO REPETIDO', $this->unidad('province', 'Zzco P3', DB::table('geographic_units')->where('canonical_name', 'Santander')->value('id')));

        $casos = [
            'municipio inexistente' => [$this->valido([3 => ['Santander', 'Zzco Fantasma', 5]]), 42, '/no existe entre los municipios de Santander/'],
            'municipio ambiguo' => [$this->valido([3 => ['Santander', 'Zzco Repetido', 5]]), 42, '/es ambiguo \(2 coincidencias/'],
            'total que no cuadra' => [$this->valido(), 47, '/dice 47 y la suma de los municipios es 46/'],
            'municipio duplicado' => [$this->valido([3 => ['Santander', 'zzco alfa', 9]]), 46, '/está repetido \(ya estaba en la fila 4\)/'],
            'curules 0' => [$this->valido([2 => ['Santander', 'Zzco Gamma', 0]]), 39, '/deben ser un entero entre 1 y 99/'],
            'curules texto' => [$this->valido([2 => ['Santander', 'Zzco Gamma', 'siete']]), 39, '/«siete»/'],
            'curules 100' => [$this->valido([2 => ['Santander', 'Zzco Gamma', 100]]), 39, '/«100»/'],
            'curules decimales' => [$this->valido([2 => ['Santander', 'Zzco Gamma', '7.5']]), 39, '/«7.5»/'],
            'curules vacías' => [$this->valido([2 => ['Santander', 'Zzco Gamma', '']]), 39, '/«»/'],
            'municipio vacío' => [$this->valido([2 => ['Santander', '', 7]]), 39, '/el municipio está vacío/'],
            'otro departamento' => [$this->valido([2 => ['Antioquia', 'Zzco Gamma', 7]]), 46, '/no es Santander/'],
        ];
        foreach ($casos as $nombre => [$filas, $total, $patron]) {
            [$codigo, $salida] = $this->comando($this->excel($filas, $total), ['--aplicar' => true]);
            $this->assertSame(1, $codigo, $nombre);
            $this->assertMatchesRegularExpression($patron, $salida, $nombre);
            $this->assertSame(0, $this->filas(), "{$nombre}: valid rows must not be written either");
            $this->assertSame(0, DB::table('audit_logs')->count(), $nombre);
        }
    }

    public function test_it_aborts_on_a_wrong_sheet_missing_headers_bad_period_or_missing_file(): void
    {
        [$c1, $s1] = $this->comando($this->excel($this->valido(), 46, 'Otra hoja'), ['--aplicar' => true]);
        [$c2, $s2] = $this->comando($this->excel($this->valido(), 46, 'Concejales Santander 2023', 'sin_cab.xlsx', null), ['--aplicar' => true]);
        [$c3, $s3] = $this->comando($this->excel($this->valido(), 46), ['--aplicar' => true, '--periodo' => '2027']);
        [$c4, $s4] = $this->comando($this->dir.DIRECTORY_SEPARATOR.'no_existe.xlsx', ['--aplicar' => true]);

        $this->assertSame([1, 1, 1, 1], [$c1, $c2, $c3, $c4]);
        $this->assertStringContainsString('No hay una hoja', $s1);
        $this->assertStringContainsString('encabezados', $s2);
        $this->assertStringContainsString('AAAA-AAAA', $s3);
        $this->assertStringContainsString('No existe el archivo', $s4);
        $this->assertSame(0, $this->filas());
    }

    public function test_a_file_without_a_total_row_is_accepted(): void
    {
        [$codigo, $salida] = $this->comando($this->excel($this->valido()), ['--aplicar' => true]);

        $this->assertSame(0, $codigo, $salida);
        $this->assertStringContainsString('sin fila de total', $salida);
        $this->assertSame(4, $this->filas());
    }

    public function test_aplicar_refuses_an_analysis_with_errors_and_the_table_must_exist(): void
    {
        $importador = app(ImportadorCuposOficiales::class);
        $malo = $importador->analizar($this->excel($this->valido(), 1), '2024-2027');
        try {
            $importador->aplicar($malo);
            $this->fail('should refuse');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('errores', $e->getMessage());
        }

        $bueno = $importador->analizar($this->excel($this->valido(), 46), '2024-2027');
        $this->migracion()->down();
        $this->expectExceptionMessage('Falta la tabla cupos_oficiales');
        $importador->aplicar($bueno);
    }

    public function test_the_database_refuses_a_duplicate_municipio_and_period(): void
    {
        $fila = ['corporacion' => 'concejo', 'geographic_unit_id' => $this->m['Zzco Alfa'], 'cupos' => 5, 'periodo' => '2024-2027', 'fuente' => 'x'];
        DB::table('cupos_oficiales')->insert(['id' => (string) Str::uuid()] + $fila);

        $this->expectException(QueryException::class);
        DB::table('cupos_oficiales')->insert(['id' => (string) Str::uuid()] + $fila);
    }

    public function test_cuposelectorales_uses_the_table_for_the_concejo_and_never_mixes_it_with_contests(): void
    {
        // Official: Alfa 19 and Gamma 7; Beta has a concejo contest (11) but no official row: it must have NO data.
        $this->comando($this->excel([['Santander', 'Zzco Alfa', 19], ['Santander', 'Zzco Gamma', 7]], 26), ['--aplicar' => true]);

        $c = app(CuposElectorales::class)->cupos();

        $this->assertEquals([$this->m['Zzco Alfa'] => 19, $this->m['Zzco Gamma'] => 7], $c['concejo']);
        $this->assertFalse($c['provisional']);
        $this->assertSame('2024-2027', $c['periodo']);
        $this->assertSame('Cupos de concejo: oficiales (periodo 2024-2027). Alcaldías y Asamblea: según Zzco Elecciones territoriales 2023', $c['fuente']);
        $this->assertEquals([$this->m['Zzco Alfa'] => 1, $this->m['Zzco Beta'] => 1], $c['alcaldia'], 'Alcaldía untouched');
        $this->assertSame(16, $c['asamblea'], 'Asamblea untouched');
        $this->assertArrayNotHasKey('fuente_resto', $c);
    }

    public function test_without_official_rows_the_provisional_source_is_intact(): void
    {
        $c = app(CuposElectorales::class)->cupos();
        $this->assertEquals([$this->m['Zzco Alfa'] => 18, $this->m['Zzco Beta'] => 11], $c['concejo']);
        $this->assertTrue($c['provisional']);
        $this->assertNull($c['periodo']);
        $this->assertSame('Cupos provisionales según Zzco Elecciones territoriales 2023', $c['fuente']);

        // Another corporación or an empty table is the same as no table; so is a missing table.
        DB::table('cupos_oficiales')->insert(['id' => (string) Str::uuid(), 'corporacion' => 'asamblea', 'geographic_unit_id' => $this->m['Zzco Alfa'], 'cupos' => 3, 'periodo' => '2024-2027', 'fuente' => 'x']);
        $this->assertTrue(app(CuposElectorales::class)->cupos()['provisional']);
        $this->migracion()->down();
        $c = app(CuposElectorales::class)->cupos();
        $this->assertTrue($c['provisional']);
        $this->assertSame(18, $c['concejo'][$this->m['Zzco Alfa']]);
    }

    public function test_the_latest_periodo_wins_and_no_cache_keeps_old_cupos(): void
    {
        $this->comando($this->excel($this->valido(), 46), ['--aplicar' => true, '--periodo' => '2020-2023']);
        $this->assertSame(19, app(CuposElectorales::class)->cupos()['concejo'][$this->m['Zzco Alfa']]);

        $nuevo = $this->valido([0 => ['Santander', 'Zzco Alfa', 21]]);
        $this->comando($this->excel($nuevo, 48), ['--aplicar' => true, '--periodo' => '2028-2031']);
        $c = app(CuposElectorales::class)->cupos();
        $this->assertSame(21, $c['concejo'][$this->m['Zzco Alfa']], 'the most recent periodo');
        $this->assertSame('2028-2031', $c['periodo']);

        // Changing a figure shows on the very next read, even with a warm cache: nothing here is cached.
        Cache::put('all_municipios', ['viejo'], 3600);
        $this->comando($this->excel($this->valido([0 => ['Santander', 'Zzco Alfa', 22]]), 49), ['--aplicar' => true, '--periodo' => '2028-2031']);
        $this->assertSame(22, app(CuposElectorales::class)->cupos()['concejo'][$this->m['Zzco Alfa']]);
    }

    public function test_resumen2027_with_official_cupos_by_municipio_total_and_limited_territory(): void
    {
        $this->comando($this->excel($this->valido(), 46), ['--aplicar' => true]);
        $ids = array_values($this->m);
        $conteos = ['concejo' => [$this->m['Zzco Alfa'] => 5, $this->m['Zzco Gamma'] => 2], 'alcaldia' => [], 'asamblea' => [$this->m['Zzco Alfa'] => 3]];
        $alcance = ['tipo' => 'departamento', 'nombre' => 'Santander'];
        $linea = fn (array $r, string $k) => collect($r['lineas'])->firstWhere('clave', $k);

        // By municipio: Alfa had 18 in contests, now 19.
        $r = app(Resumen2027::class)->construir($conteos, [$this->m['Zzco Alfa']], ['tipo' => 'municipio', 'nombre' => 'Zzco Alfa'], $ids, false);
        $this->assertSame(['cupos' => 19, 'tenemos' => 5, 'faltan' => 14], array_intersect_key($linea($r, 'concejo'), array_flip(['cupos', 'tenemos', 'faltan'])));
        $this->assertFalse($r['provisional']);
        $this->assertSame(0, $r['incompletos']);

        // The whole department: 19 + 11 + 7 + 9 = 46, no municipio without data.
        $r = app(Resumen2027::class)->construir($conteos, $ids, $alcance, $ids, false);
        $this->assertSame(['cupos' => 46, 'tenemos' => 7, 'faltan' => 39, 'sin_dato' => false], array_intersect_key($linea($r, 'concejo'), array_flip(['cupos', 'tenemos', 'faltan', 'sin_dato'])));
        $this->assertSame(0, $r['incompletos']);
        $this->assertSame(16, $linea($r, 'asamblea')['cupos']);
        $this->assertSame(2, $linea($r, 'alcaldia')['cupos']);
        $this->assertSame('Cupos de concejo: oficiales (periodo 2024-2027). Alcaldías y Asamblea: según Zzco Elecciones territoriales 2023', $r['fuente']);

        // Limited territory (sees only Alfa): concejo by its municipio, Asamblea partial.
        $r = app(Resumen2027::class)->construir($conteos, [$this->m['Zzco Alfa']], $alcance, [$this->m['Zzco Alfa']], true);
        $this->assertSame(19, $linea($r, 'concejo')['cupos']);
        $this->assertTrue($linea($r, 'asamblea')['parcial']);
        $this->assertNull($linea($r, 'asamblea')['faltan']);
    }

    public function test_resumen2027_marks_provisional_and_counts_the_municipios_without_cupos_before_the_import(): void
    {
        $ids = array_values($this->m);

        $r = app(Resumen2027::class)->construir(['concejo' => [$this->m['Zzco Alfa'] => 1]], $ids, ['tipo' => 'departamento', 'nombre' => 'Santander'], $ids, false);

        $this->assertTrue($r['provisional']);
        $this->assertSame(2, $r['incompletos'], 'Gamma and Ñandú have no concejo contest');
    }

    public function test_the_migration_is_idempotent_and_rolls_back_cleanly(): void
    {
        $migracion = $this->migracion();
        $migracion->up();
        $this->assertTrue(Schema::hasTable('cupos_oficiales'));
        $this->assertSame(['id', 'corporacion', 'geographic_unit_id', 'cupos', 'periodo', 'fuente', 'created_at', 'updated_at'], Schema::getColumnListing('cupos_oficiales'));

        $contests = DB::table('contests')->count();
        $migracion->down();
        $this->assertFalse(Schema::hasTable('cupos_oficiales'));
        $migracion->down();
        $this->assertSame($contests, DB::table('contests')->count(), 'contests untouched');
        $migracion->up();
        $this->assertTrue(Schema::hasTable('cupos_oficiales'));
    }
}
