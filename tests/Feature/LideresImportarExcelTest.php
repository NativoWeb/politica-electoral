<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Campaign;
use App\Services\Lideres\ImportadorLideresExcel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as FechaExcel;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Concerns\WithCampaignColumns;
use Tests\TestCase;

// lideres:importar-excel (docs/carga-lideres-excel.md) en SQLite con un Excel SINTÉTICO: nombres con prefijo «Zzx»,
// cédulas 9000xxxx y celulares inventados. Nunca datos reales (el repositorio es público).
class LideresImportarExcelTest extends TestCase
{
    use WithCampaignColumns;

    private const OTRO_GRUPO = '9d222222-2222-4222-8222-222222222222';

    private static ?int $fallarEn = null;

    private static int $contador = 0;

    private string $dir;

    private string $excel;

    private string $giron;

    private string $bucaramanga;

    private array $f = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEsquema();
        $this->addCampaignColumns();
        DB::table('campaigns')->insert(['id' => self::OTRO_GRUPO, 'name' => 'Otro', 'slug' => 'otro', 'parent_id' => null, 've_resultados_electorales' => false, 'whatsapp_enabled' => false]);

        $santander = $this->unidad('department', 'Santander');
        $metro = $this->unidad('province', 'Metropolitana', $santander);
        $this->giron = $this->unidad('municipality', 'Girón', $metro);
        $this->bucaramanga = $this->unidad('municipality', 'Bucaramanga', $metro);
        DB::table('barrios')->insert(['id' => (string) Str::uuid(), 'municipio_id' => $this->giron, 'nombre' => 'Centro', 'nombre_normalizado' => 'CENTRO']);

        $this->f['a'] = $this->ficha('Zzxa Perez Gomez', '90000001', ['cargo' => 'Concejal']);
        $this->f['b'] = $this->ficha('Zzxb Ramirez', '90000002', ['telefono' => '3001110002', 'direccion' => 'Calle Vieja 1', 'cargo' => 'Líder', 'barrio' => 'Otro Barrio']);
        $this->f['c'] = $this->ficha('Zzxc Torres', '90000003', ['is_active' => false]);
        $this->f['d'] = $this->ficha('Zzxd Unico Nombre', null);
        $this->f['e1'] = $this->ficha('Zzxe Doble Nombre', null);
        $this->f['e2'] = $this->ficha('Zzxe Doble Nombre', null);
        $this->f['g'] = $this->ficha('Zzxg Otra Cedula', '90000007');
        $this->f['h'] = $this->ficha('Zzxh Completamente Distinto', '90000009');
        $this->f['i'] = $this->ficha('Zzxi Fallecida', '90000010', ['fallecido' => true]);
        $this->f['j'] = $this->ficha('Zzxj Sin Municipio', '90000011', ['cargo' => 'Concejal, Candidato', 'geographic_unit_id' => null, 'municipio' => '']);
        $this->f['k'] = $this->ficha('Zzxk Otro Grupo', '90000012', [], self::OTRO_GRUPO);
        $this->f['l'] = $this->ficha('Zzxl Lejana', '90000013', ['municipio' => 'Bucaramanga', 'geographic_unit_id' => $this->bucaramanga]);

        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'lid_'.Str::random(8);
        mkdir($this->dir);
        $this->excel = $this->dir.DIRECTORY_SEPARATOR.'lideres.xlsx';
        $this->escribirExcel();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.DIRECTORY_SEPARATOR.'*') ?: [] as $archivo) {
            @unlink($archivo);
        }
        @rmdir($this->dir);
        self::$fallarEn = null;
        parent::tearDown();
    }

    private function crearEsquema(): void
    {
        Schema::create('geographic_units', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('type');
            $t->string('canonical_name');
            $t->uuid('parent_id')->nullable();
            $t->timestamps();
        });
        Schema::create('barrios', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('municipio_id');
            $t->string('nombre');
            $t->string('nombre_normalizado');
        });
        Schema::create('lideres', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('geographic_unit_id')->nullable();
            $t->integer('votos')->default(0);
            foreach (['is_active', 'es_lider', 'fallecido', 'funcionario'] as $col) {
                $t->boolean($col)->default($col === 'is_active');
            }
            foreach (['nombre', 'provincia', 'municipio', 'cargo', 'tipo', 'telefono', 'cedula', 'direccion', 'barrio', 'profesion',
                'fecha_nacimiento', 'referente_documento', 'origen'] as $col) {
                $t->string($col)->nullable();
            }
            $t->json('origen_meta')->nullable();
            $t->timestamps();
        });
        Schema::create('lider_contactos', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('lider_id');
            $t->string('tipo')->nullable();
            $t->string('valor')->nullable();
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
    }

    private function unidad(string $type, string $name, ?string $parent = null): string
    {
        $id = (string) Str::uuid();
        DB::table('geographic_units')->insert(['id' => $id, 'type' => $type, 'canonical_name' => $name, 'parent_id' => $parent]);

        return $id;
    }

    private function ficha(string $nombre, ?string $cedula, array $extra = [], string $campaign = Campaign::DEFAULT_ID): string
    {
        $id = (string) Str::uuid();
        DB::table('lideres')->insert(array_merge([
            'id' => $id, 'campaign_id' => $campaign, 'nombre' => $nombre, 'cedula' => $cedula, 'municipio' => 'Girón', 'geographic_unit_id' => $this->giron,
            'is_active' => true, 'tipo' => 'directorio', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00',
        ], $extra));

        return $id;
    }

    private static function serial(string $fecha): float
    {
        return FechaExcel::PHPToExcel(new \DateTime($fecha));
    }

    // Fila de Excel = posición + 3 (título en la 1, encabezados en la 2).
    private function escribirExcel(?array $filas = null): void
    {
        $hoy = new \DateTimeImmutable('today');
        $filas ??= [
            /* 3 */ ['ZZXA PEREZ GOMEZ', '90.000.001', '300 111 0001', 'Calle 1 # 2-3', 'giron centro', self::serial('1985-03-04'), 'Docente'],
            /* 4 */ ['Zzxb Ramirez', '90000002', '3009999999', 'Otra Calle', 'barrio distinto', self::serial('1990-01-02'), 'Abogado'],
            /* 5 */ ['Zzxc Torres', '90000003', '3001110003', 'Calle Inactiva', '', '', ''],
            /* 6 */ ['ZZXD UNICO NOMBRE', '', '3001110004', '', '', '', ''],
            /* 7 */ ['Zzxe Doble Nombre', '', '3001110005', '', '', '', ''],
            /* 8 */ ['Zzxg Otra Cedula', '90000008', '', '', '', '', ''],
            /* 9 */ ['Zzxq Nada Que Ver', '90000009', '', '', '', '', ''],
            /* 10 */ ['ZZXN NUEVA UNO', '90000020', '318 2826785', 'Carrera 5 # 6-7', 'Giron Centro', '21/05/1987', 'Comerciante'],
            /* 11 */ ['zzxo nueva dos de la cruz', '90000021', '31828267', '', 'barrio nuevo x', '15/07.', ''],
            /* 12 */ ['Zzxp Sin Cedula', '', '3001110006', '', '', '', ''],
            /* 13 */ ['Zzxn Nueva Uno', '90000020', '3001110007', '', '', '', ''],
            /* 14 */ ['Zzxr Guion', '90000022', '3001110008', '', '', '-', ''],
            /* 15 */ ['Zzxs Captura', '90000023', '', '', '', self::serial('2024-05-01'), ''],
            /* 16 */ ['Zzxt Menor', '90000024', '', '', '', self::serial($hoy->modify('-10 years')->format('Y-m-d')), ''],
            /* 17 */ ['Zzxk Otro Grupo', '90000012', '3001110009', '', '', '', ''],
            /* 18 */ ['Zzxj Sin Municipio', '90000011', '', '', '', '', ''],
            /* 19 */ ['Zzxi Fallecida', '90000010', '3001110010', '', '', '', ''],
            /* 20 */ ['', '90000030', '3001110011', '', '', '', ''],
            /* 21 */ ['', '', '', '', '', '', ''],
            /* 22 */ ['Zzxl Lejana', '90000013', '3001110012', 'Calle Lejos 9', '', '', ''],
        ];
        $libro = new Spreadsheet;
        $hoja = $libro->getActiveSheet();
        $hoja->setTitle('Hoja 1');
        $hoja->setCellValue('A1', 'EQUIPO LIDERES GIRON');
        foreach (['No.', 'NOMBRE', 'CEDULA', 'CELULAR', 'DIRECCIÓN ', 'BARRIO', 'FECHA DE CUMPLEAÑOS ', 'PROFESIÓN/ACTIVIDAD QUE DESARROLLA'] as $j => $h) {
            $hoja->setCellValue([$j + 1, 2], $h);
        }
        foreach ($filas as $i => $fila) {
            $r = $i + 3;
            $hoja->setCellValue([1, $r], $i + 1);
            foreach ($fila as $j => $v) {
                if ($v === '') {
                    continue;
                }
                if (is_float($v)) {
                    $hoja->setCellValue([$j + 2, $r], $v);
                } elseif ($j === 1 && ctype_digit($v)) {
                    $hoja->setCellValue([$j + 2, $r], (int) $v);
                } else {
                    $hoja->setCellValueExplicit([$j + 2, $r], $v, DataType::TYPE_STRING);
                }
            }
        }
        (new Xlsx($libro))->save($this->excel);
    }

    private function correr(array $opciones = []): int
    {
        return Artisan::call('lideres:importar-excel', ['archivo' => $this->excel] + $opciones);
    }

    private function aplicar(array $opciones = []): int
    {
        return $this->correr(['--aplicar' => true, '--grupo' => 'centro-democratico'] + $opciones);
    }

    private function analizar(array $decisiones = []): array
    {
        return app(ImportadorLideresExcel::class)->analizar($this->excel, Campaign::DEFAULT_ID, 'Girón', null, $decisiones);
    }

    private function fila(string $id): object
    {
        return DB::table('lideres')->where('id', $id)->first();
    }

    private function snapshot(): array
    {
        return [json_encode(DB::table('lideres')->orderBy('id')->get()->all()), DB::table('audit_logs')->count()];
    }

    private function motivoDe(array $a, int $fila, string $tipo = 'bloquea'): array
    {
        return array_values(array_map(fn ($x) => $x['motivo'], array_filter($a['revisar'], fn ($x) => $x['fila'] === $fila && $x['tipo'] === $tipo)));
    }

    private function creada(string $cedula): ?object
    {
        return DB::table('lideres')->where('campaign_id', Campaign::DEFAULT_ID)->where('cedula', $cedula)->first();
    }

    public function test_el_ensayo_no_escribe_nada_ni_imprime_datos_personales(): void
    {
        $antes = $this->snapshot();
        $this->assertSame(0, $this->correr());
        $salida = Artisan::output();
        $this->assertSame($antes, $this->snapshot());
        $this->assertStringContainsString('ENSAYO', $salida);
        $this->assertStringContainsString('se_crearian', $salida);
        $this->assertStringNotContainsString('Zzx', $salida);
        $this->assertStringNotContainsString('ZZX', $salida);
        $this->assertStringNotContainsString('9000', $salida);
        $this->assertStringNotContainsString('3001110', $salida);
    }

    public function test_coincide_por_cedula_y_solo_llena_vacios_sin_pisar(): void
    {
        $this->assertSame(0, $this->aplicar());

        $a = $this->fila($this->f['a']);
        $this->assertSame('3001110001', $a->telefono);
        $this->assertSame('Calle 1 # 2-3', $a->direccion);
        $this->assertSame('Centro', $a->barrio, 'el barrio se vincula al catálogo solo con coincidencia exacta normalizada');
        $this->assertSame('1985-03-04', substr((string) $a->fecha_nacimiento, 0, 10));
        $this->assertSame('Docente', $a->profesion);
        $this->assertSame('Concejal, Líder', $a->cargo, 'conserva el cargo existente y agrega Líder');
        $this->assertSame('Zzxa Perez Gomez', $a->nombre);

        $b = $this->fila($this->f['b']);
        $this->assertSame('3001110002', $b->telefono, 'no pisa el celular');
        $this->assertSame('Calle Vieja 1', $b->direccion, 'no pisa la dirección');
        $this->assertSame('Otro Barrio', $b->barrio, 'no pisa el barrio');
        $this->assertSame('Líder', $b->cargo, 'no duplica el cargo Líder');
        $this->assertSame('1990-01-02', substr((string) $b->fecha_nacimiento, 0, 10), 'lo vacío sí se llena');
        $this->assertSame('Abogado', $b->profesion);
    }

    public function test_las_discrepancias_con_la_ficha_quedan_informadas_y_no_se_cambian(): void
    {
        $a = $this->analizar();
        $motivos = $this->motivoDe($a, 4, 'informa');
        $this->assertContains(ImportadorLideresExcel::I_CELULAR_DISTINTO, $motivos);
        $this->assertContains(ImportadorLideresExcel::I_DIRECCION_DISTINTA, $motivos);
        $this->assertContains(ImportadorLideresExcel::I_BARRIO_DISTINTO, $motivos);
        $this->assertContains(ImportadorLideresExcel::I_MUNICIPIO_DISTINTO, $this->motivoDe($a, 22, 'informa'));
        $b = $this->fila($this->f['l']);
        $this->assertSame('Bucaramanga', $b->municipio);
    }

    public function test_agrega_cargo_a_la_lista_y_completa_el_municipio_que_falta(): void
    {
        $this->aplicar();
        $j = $this->fila($this->f['j']);
        $this->assertSame('Concejal, Candidato, Líder', $j->cargo);
        $this->assertSame($this->giron, $j->geographic_unit_id);
        $this->assertSame('Girón', $j->municipio);
        $this->assertSame('Metropolitana', $j->provincia);
    }

    public function test_un_inactivo_o_fallecido_no_cambia_y_va_a_revisar(): void
    {
        $antesC = $this->fila($this->f['c']);
        $antesI = $this->fila($this->f['i']);
        $a = $this->analizar();
        $this->assertSame([ImportadorLideresExcel::M_INACTIVA], $this->motivoDe($a, 5));
        $this->assertSame([ImportadorLideresExcel::M_INACTIVA], $this->motivoDe($a, 19));

        $this->aplicar();
        $this->assertEquals($antesC, $this->fila($this->f['c']));
        $this->assertEquals($antesI, $this->fila($this->f['i']));
    }

    public function test_los_casos_dudosos_van_a_revisar_con_su_motivo_y_no_se_escriben(): void
    {
        $a = $this->analizar();
        $this->assertSame([ImportadorLideresExcel::M_SIN_CEDULA_NOMBRE], $this->motivoDe($a, 6), 'por nombre sin cédula nunca se aplica solo');
        $this->assertSame([ImportadorLideresExcel::M_NOMBRE_VARIAS], $this->motivoDe($a, 7), 'nombre ambiguo');
        $this->assertSame([ImportadorLideresExcel::M_OTRA_CEDULA], $this->motivoDe($a, 8), 'mismo nombre con cédula distinta');
        $this->assertSame([ImportadorLideresExcel::M_NOMBRE_DISTINTO], $this->motivoDe($a, 9), 'cédula igual, nombre muy distinto');
        $this->assertSame([ImportadorLideresExcel::M_SIN_CEDULA], $this->motivoDe($a, 12));
        $this->assertSame([ImportadorLideresExcel::M_DUPLICADA], $this->motivoDe($a, 13));
        $this->assertSame([ImportadorLideresExcel::M_SIN_NOMBRE], $this->motivoDe($a, 20));
        $this->assertSame(1, $a['vacias'], 'la fila totalmente vacía se ignora');

        $this->aplicar();
        $this->assertNull($this->fila($this->f['d'])->telefono);
        $this->assertNull($this->fila($this->f['g'])->telefono);
        $this->assertNull($this->fila($this->f['h'])->telefono);
        $this->assertSame(0, DB::table('lideres')->where('nombre', 'like', 'Zzxp%')->count(), 'sin cédula no se crea');
        $this->assertSame(0, DB::table('lideres')->where('cedula', '90000008')->count());
    }

    public function test_crea_a_los_nuevos_como_lideres_del_municipio_y_valida_celular_y_cumpleanos(): void
    {
        $this->aplicar();

        $n = $this->creada('90000020');
        $this->assertNotNull($n);
        $this->assertSame('Zzxn Nueva Uno', $n->nombre, 'mayúsculas totales pasan a nombre propio');
        $this->assertSame('3182826785', $n->telefono, '«318 2826785» se normaliza');
        $this->assertSame('Girón', $n->municipio);
        $this->assertSame($this->giron, $n->geographic_unit_id);
        $this->assertSame('Líder', $n->cargo);
        $this->assertSame('directorio', $n->tipo);
        $this->assertSame(1, (int) $n->is_active);
        $this->assertSame('Centro', $n->barrio);
        $this->assertSame('1987-05-21', substr((string) $n->fecha_nacimiento, 0, 10), 'texto dd/mm/aaaa');
        $this->assertSame('excel_lideres', $n->origen);
        $this->assertSame(1, DB::table('lideres')->where('cedula', '90000020')->count(), 'el duplicado del archivo no crea otra');

        $o = $this->creada('90000021');
        $this->assertSame('Zzxo Nueva Dos de la Cruz', $o->nombre);
        $this->assertNull($o->telefono, 'un celular inválido no se guarda y la persona sí se crea');
        $this->assertNull($o->fecha_nacimiento, '«15/07.» sin año se descarta');
        $this->assertSame('Barrio Nuevo X', $o->barrio, 'sin catálogo: texto limpio, sin inventar');

        foreach (['90000022', '90000023', '90000024'] as $cedula) {
            $this->assertNotNull($this->creada($cedula), $cedula);
            $this->assertNull($this->creada($cedula)->fecha_nacimiento, "{$cedula}: «-», año de captura y menor de 14 se descartan");
        }
        $this->assertSame(1, DB::table('lideres')->where('campaign_id', Campaign::DEFAULT_ID)->where('cedula', '90000012')->count(), 'la cédula de otro grupo no bloquea');
        $this->assertSame(1, DB::table('lideres')->where('campaign_id', self::OTRO_GRUPO)->where('cedula', '90000012')->count());

        $a = $this->analizar();
        $this->assertContains(ImportadorLideresExcel::I_CELULAR_INVALIDO, $this->motivoDe($a, 11, 'informa'));
    }

    public function test_la_segunda_corrida_no_cambia_nada(): void
    {
        $this->assertSame(0, $this->aplicar());
        $despues = $this->snapshot();
        $this->assertSame(0, $this->aplicar());
        $this->assertSame($despues, $this->snapshot());

        $r = ImportadorLideresExcel::resumen($this->analizar());
        $this->assertSame(0, $r['se_crearian']);
        $this->assertSame(0, $r['ya_existen: se completarian (personas)']);
        $this->assertSame(0, $r['ya_existen: campos vacios por llenar']);
    }

    public function test_una_falla_deshace_el_lote_completo(): void
    {
        $antes = $this->snapshot();
        self::$contador = 0;
        self::$fallarEn = 3;
        AuditLog::creating(function () {
            if (self::$fallarEn !== null && ++self::$contador === self::$fallarEn) {
                throw new \RuntimeException('falla de prueba');
            }
        });
        $this->assertSame(1, $this->aplicar());
        $this->assertSame($antes, $this->snapshot());
        $this->assertStringNotContainsString('falla de prueba', Artisan::output());
    }

    public function test_la_auditoria_lleva_ids_y_nombres_de_campos_sin_datos_personales(): void
    {
        $this->aplicar();
        $filas = DB::table('audit_logs')->where('action', ImportadorLideresExcel::ACCION)->get();
        $this->assertGreaterThan(5, $filas->count());
        $texto = json_encode($filas->all());
        foreach (['Zzx', 'ZZX', '9000', '3001110', '3182826', 'Calle', 'Docente', '1985', 'Carrera'] as $dato) {
            $this->assertStringNotContainsString($dato, $texto, "la auditoría no debe contener «{$dato}»");
        }
        $a = $filas->first(fn ($x) => $x->entity_id === $this->f['a']);
        $meta = json_decode($a->metadata, true);
        $this->assertEqualsCanonicalizing(['telefono', 'direccion', 'barrio', 'fecha_nacimiento', 'profesion', 'cargo'], $meta['campos']);
        $this->assertStringStartsWith('lideres-excel-', $meta['marca']);
    }

    public function test_revertir_devuelve_lo_llenado_y_borra_lo_creado_solo_si_sigue_intacto(): void
    {
        $inicial = DB::table('lideres')->orderBy('id')->get()->map(fn ($x) => (array) $x)->all();
        $this->aplicar();
        $marca = json_decode((string) DB::table('audit_logs')->where('action', ImportadorLideresExcel::ACCION)->value('metadata'), true)['marca'];

        // Una ficha creada que alguien ya editó se conserva.
        $editada = $this->creada('90000021');
        DB::table('lideres')->where('id', $editada->id)->update(['profesion' => 'Editada a mano', 'updated_at' => '2030-01-01 00:00:00']);

        $this->assertSame(0, Artisan::call('lideres:importar-excel', ['--revertir' => $marca]));
        $this->assertNotNull($this->creada('90000020'), 'sin --aplicar la reversa solo cuenta');

        $this->assertSame(0, Artisan::call('lideres:importar-excel', ['--revertir' => $marca, '--aplicar' => true, '--grupo' => 'centro-democratico']));
        $a = $this->fila($this->f['a']);
        $this->assertNull($a->telefono);
        $this->assertSame('Concejal', $a->cargo);
        $j = $this->fila($this->f['j']);
        $this->assertSame('Concejal, Candidato', $j->cargo);
        $this->assertNull($j->geographic_unit_id);
        $this->assertNull($this->creada('90000020'));
        $this->assertNotNull($this->creada('90000021'), 'la ficha editada no se borra');
        $this->assertSame('Editada a mano', $this->creada('90000021')->profesion);
        $restantes = DB::table('lideres')->whereNotIn('id', array_column($inicial, 'id'))->count();
        $this->assertSame(1, $restantes);
    }

    public function test_las_decisiones_resuelven_filas_de_revisar(): void
    {
        $csv = $this->dir.DIRECTORY_SEPARATOR.'dec.csv';
        file_put_contents($csv, "fila,decision\n6,vincular:{$this->f['d']}\n8,crear\n9,omitir\n");
        $this->assertSame(0, $this->aplicar(['--decisiones' => $csv]));

        $d = $this->fila($this->f['d']);
        $this->assertNull($d->cedula, 'la fila no trae cédula: no se inventa');
        $this->assertSame('3001110004', $d->telefono, 'vincular llena los vacíos de la ficha elegida');
        $this->assertNotNull($this->creada('90000008'), 'crear: nueva ficha aunque el nombre coincida');
        $this->assertNull($this->fila($this->f['h'])->telefono, 'omitir no toca nada');
    }

    public function test_decisiones_invalidas_abortan_sin_escribir(): void
    {
        $antes = $this->snapshot();
        foreach (["3,omitir\n", "6,crear\n", "6,vincular:{$this->f['c']}\n", "6,borrar\n", "99,omitir\n"] as $linea) {
            $csv = $this->dir.DIRECTORY_SEPARATOR.'dec.csv';
            file_put_contents($csv, "fila,decision\n".$linea);
            $this->assertSame(1, $this->aplicar(['--decisiones' => $csv]), $linea);
        }
        $this->assertSame($antes, $this->snapshot());
    }

    public function test_guardas_del_comando(): void
    {
        $antes = $this->snapshot();
        $this->assertSame(1, $this->correr(['--aplicar' => true]), '--aplicar exige --grupo escrito a propósito');
        $this->assertSame(1, $this->correr(['--aplicar' => true, '--ensayo' => true, '--grupo' => 'centro-democratico']));
        $this->assertSame(1, $this->correr(['--municipio' => 'Noexiste']));
        $this->assertStringContainsString('No encontré el municipio', Artisan::output());
        $this->assertSame(1, $this->correr(['--grupo' => 'no-existe']));
        $this->assertSame($antes, $this->snapshot());

        $this->unidad('municipality', 'Girón', $this->unidad('department', 'Atlántico'));
        $this->unidad('municipality', 'Girón', $this->unidad('department', 'Santander'));
        $this->assertSame(1, $this->correr());
        $this->assertStringContainsString('ambiguo', Artisan::output());
    }

    public function test_el_reporte_de_revision_es_un_excel_con_las_hojas_pedidas(): void
    {
        $ruta = $this->dir.DIRECTORY_SEPARATOR.'revision.xlsx';
        $this->assertSame(0, $this->correr(['--revisar' => $ruta]));
        $this->assertStringContainsString('bórralo', Artisan::output());
        $libro = IOFactory::load($ruta);
        $this->assertSame(['Resumen', 'Se crearían', 'Se completarían', 'Revisar'], $libro->getSheetNames());
        $revisar = $libro->getSheetByName('Revisar');
        $this->assertSame(['Fila', 'Nombre', 'Cédula', 'Efecto', 'Motivo', 'Dato del Excel', 'Dato en la plataforma', 'Id(s) de ficha'],
            array_slice($revisar->toArray()[0], 0, 8));
        $this->assertSame('A1:H'.$revisar->getHighestRow(), $revisar->getAutoFilter()->getRange());
        $this->assertGreaterThan(5, $revisar->getHighestRow());
        $this->assertSame(count($this->analizar()['crear']) + 1, $libro->getSheetByName('Se crearían')->getHighestRow());

        $this->assertSame(1, $this->correr(['--revisar' => base_path('revision.xlsx')]), 'dentro del repositorio no se escribe');
        $this->assertFileDoesNotExist(base_path('revision.xlsx'));
    }

    public function test_un_cargo_que_no_cabe_no_agrega_lider_ni_falla_el_lote(): void
    {
        $largo = str_repeat('x', 250);
        $id = $this->ficha('Zzxv Cargo Largo', '90000040', ['cargo' => $largo]);
        $this->escribirExcel([['Zzxv Cargo Largo', '90000040', '3001110040', '', '', '', '']]);
        $a = $this->analizar();
        $this->assertContains(ImportadorLideresExcel::I_CARGO_LARGO, $this->motivoDe($a, 3, 'informa'));

        $this->assertSame(0, $this->aplicar());
        $f = $this->fila($id);
        $this->assertSame($largo, $f->cargo);
        $this->assertSame('3001110040', $f->telefono, 'lo demás sí se llena');
    }

    public function test_el_municipio_solo_se_completa_si_sigue_vacio_al_escribir(): void
    {
        $a = $this->analizar();
        DB::table('lideres')->where('id', $this->f['j'])->update(['municipio' => 'Bucaramanga']);
        app(ImportadorLideresExcel::class)->aplicar($a, Campaign::DEFAULT_ID, 'lideres-excel-prueba', $this->excel);

        $j = $this->fila($this->f['j']);
        $this->assertNull($j->geographic_unit_id, 'cambió entre el análisis y la escritura: no se pisa');
        $this->assertSame('Bucaramanga', $j->municipio);
    }

    public function test_un_celular_que_ya_es_contacto_de_la_ficha_no_va_a_telefono(): void
    {
        $id = $this->ficha('Zzxw Con Contacto', '90000041');
        DB::table('lider_contactos')->insert(['id' => (string) Str::uuid(), 'lider_id' => $id, 'tipo' => 'celular', 'valor' => '300 111 0099']);
        $this->escribirExcel([['Zzxw Con Contacto', '90000041', '3001110099', '', '', '', '']]);

        $this->assertContains(ImportadorLideresExcel::I_CELULAR_CONTACTO, $this->motivoDe($this->analizar(), 3, 'informa'));
        $this->assertSame(0, $this->aplicar());
        $this->assertNull($this->fila($id)->telefono);
    }

    public function test_grupo_vacio_o_con_espacios_cuenta_como_no_escrito(): void
    {
        $antes = $this->snapshot();
        foreach (['', '   '] as $grupo) {
            $this->assertSame(1, $this->correr(['--aplicar' => true, '--grupo' => $grupo]));
            $this->assertStringContainsString('a propósito', Artisan::output());
        }
        $this->assertSame($antes, $this->snapshot());
    }

    public function test_si_falta_una_columna_del_esquema_aborta_y_la_lista_sin_escribir(): void
    {
        Schema::table('lideres', fn (Blueprint $t) => $t->dropColumn('es_lider'));
        $antes = $this->snapshot();
        foreach ([[], ['--aplicar' => true, '--grupo' => 'centro-democratico'], ['--revertir' => 'x']] as $opciones) {
            $this->assertSame(1, $this->correr($opciones));
            $this->assertStringContainsString('lideres.es_lider', Artisan::output());
        }
        $this->assertSame($antes, $this->snapshot());
    }

    public function test_el_ensayo_trae_las_comprobaciones_de_datos_solo_con_conteos(): void
    {
        $this->ficha('Zzxx Cargo Largo', '90000042', ['cargo' => str_repeat('y', 250)]);
        $this->ficha('Zzxy Pasaporte', 'PE123');
        DB::table('campaigns')->insert(['id' => '9d333333-3333-4333-8333-333333333333', 'name' => 'Sub', 'slug' => 'sub', 'parent_id' => Campaign::DEFAULT_ID, 've_resultados_electorales' => false, 'whatsapp_enabled' => false]);
        $this->ficha('Zzxz En Sub', '90000020', [], '9d333333-3333-4333-8333-333333333333');

        $c = $this->analizar()['chequeos'];
        $this->assertSame(250, $c['cargo: longitud maxima en el grupo']);
        $this->assertSame(1, $c['cargo: fichas del grupo con mas de 248 caracteres']);
        $this->assertSame(1, $c['cedulas del grupo que no son solo digitos (no cruzan)']);
        $this->assertSame(2, $c['cedulas del Excel que existen en otras campanas'], 'la del otro grupo y la de la subcampaña');
        $this->assertSame(1, $c['de ellas, en subcampanas del grupo (el grupo las ve)']);
        $this->assertSame('no', $c['indice unico global lideres_cedula_unique']);
        $this->assertSame('si', $c['indice unico (campaign_id, cedula)']);

        $this->assertSame(0, $this->correr());
        $salida = Artisan::output();
        $this->assertStringContainsString('Comprobación (solo conteos)', $salida);
        $this->assertStringNotContainsString('PE123', $salida);
    }

    public function test_la_normalizacion_de_celdas(): void
    {
        $this->assertSame('Juan de la Cruz', ImportadorLideresExcel::nombreLimpio('  JUAN  DE LA CRUZ '));
        $this->assertSame('maria PEREZ', ImportadorLideresExcel::nombreLimpio('maria PEREZ'));
        $this->assertSame('Ana Torres', ImportadorLideresExcel::nombreLimpio("ana\u{00A0}torres"));
        $this->assertSame('Urbanizacion San Rafael II', ImportadorLideresExcel::nombrePropio('URBANIZACION SAN RAFAEL II'));

        $this->assertSame('3182826785', ImportadorLideresExcel::celular('318 2826785')['valor']);
        $this->assertSame('3182826785', ImportadorLideresExcel::celular('+57 318 282 6785')['valor']);
        $this->assertSame('invalido', ImportadorLideresExcel::celular('318282678')['estado']);
        $this->assertSame('invalido', ImportadorLideresExcel::celular('31828267855')['estado']);
        $this->assertSame('invalido', ImportadorLideresExcel::celular('6001234')['estado'], 'un fijo no es celular');
        $this->assertSame('vacio', ImportadorLideresExcel::celular('-')['estado']);
        $this->assertTrue(ImportadorLideresExcel::celular('3001110001 / 3001110002')['varios']);

        $hoy = new \DateTimeImmutable('2026-12-19');
        $c = fn ($v) => ImportadorLideresExcel::cumpleanos($v, $hoy);
        $this->assertSame('1987-05-21', $c('21/05/1987')['valor']);
        $this->assertSame('1987-05-21', $c('21-5-1987')['valor']);
        $this->assertSame('1990-02-03', $c(self::serial('1990-02-03'))['valor']);
        $this->assertNull($c('')['motivo']);
        foreach (['-', '15/07.', '15/07', '21/05/87', '31/02/1990', '01/01/2020', '01/01/1919', '20/12/2012', 'hola'] as $malo) {
            $r = $c($malo);
            $this->assertNull($r['valor'], $malo);
            $this->assertNotNull($r['motivo'], $malo);
        }
        $this->assertSame('2012-12-19', $c('19/12/2012')['valor'], 'exactamente 14 años sí sirve');

        $this->assertSame('Concejal, Líder', ImportadorLideresExcel::agregarCargo('Concejal', 'Líder'));
        $this->assertSame('Líder', ImportadorLideresExcel::agregarCargo(null, 'Líder'));
        $this->assertNull(ImportadorLideresExcel::agregarCargo('Concejal, LIDER colonial', 'Líder'));
        $this->assertSame('Liderazgo, Líder', ImportadorLideresExcel::agregarCargo('Liderazgo', 'Líder'));
    }
}
