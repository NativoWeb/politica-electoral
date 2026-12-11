<?php

namespace Tests\Feature;

use App\Console\Commands\ImportarAlcanceExcel;
use App\Models\Campaign;
use App\Services\Alcance\ImportadorAlcanceExcel;
use App\Services\Alcance\TextoExcel;
use App\Support\AlcancePolitico;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Concerns\WithCampaignColumns;
use Tests\TestCase;

// alcance:importar-excel (docs/alcance-politico.md, «Carga desde Excel») on SQLite with a SYNTHETIC Excel: names with the
// prefix «Zzx», fake phones. Never real data (the repository is public).
class AlcanceImportarExcelTest extends TestCase
{
    use WithCampaignColumns;

    private const CAMPANA_Y = '9d111111-1111-4111-8111-111111111111';

    private const MOJIBAKE = "CONTRATACI\u{00C3}\u{0093}N";

    // UTF-8 read as Windows-1252: «Ó» is Ã + “, «Ñ» is Ã + ‘
    private const MOJIBAKE_1252 = "CONTRATACI\u{00C3}\u{201C}N";

    private string $dir;

    private string $excel;

    private array $geo = [];

    private array $f = [];

    protected function setUp(): void
    {
        parent::setUp();
        AlcancePolitico::olvidar();
        $this->createSchema();
        Schema::table('lideres', function (Blueprint $t) {
            $t->string('origen', 20)->nullable();
            $t->json('origen_meta')->nullable();
            $t->json('migracion_flags')->nullable();
            $t->boolean('es_lider')->default(false);
        });
        $this->addCampaignColumns();
        DB::table('campaigns')->insert(['id' => self::CAMPANA_Y, 'name' => 'Independiente', 'slug' => 'independiente', 'parent_id' => null, 've_resultados_electorales' => false, 'whatsapp_enabled' => false]);

        Schema::table('political_organizations', fn (Blueprint $t) => $t->string('acronym')->nullable());
        DB::table('political_organizations')->insert(['id' => (string) Str::uuid(), 'canonical_name' => 'Centro Democrático', 'acronym' => 'CD']);

        $santander = $this->unidad('department', 'Santander');
        $prov = $this->unidad('province', 'Comunera', $santander);
        foreach (['Bucaramanga', 'Socorro', 'Suaita', 'Contratación', 'Guadalupe'] as $m) {
            $this->geo[$m] = $this->unidad('municipality', $m, $prov);
        }
        // The same name in another department must not confuse it.
        $otro = $this->unidad('department', 'Atlántico');
        $this->unidad('municipality', 'Socorro', $otro);

        $this->f['telefono'] = $this->ficha('Zzxa Perez Gomez', '3001110001', 'Bucaramanga');
        $this->f['orden'] = $this->ficha('Gomez Zzxb Ramirez', null, 'Bucaramanga');
        $this->f['homonimo1'] = $this->ficha('Zzxc Lopez', '3001110003', 'Bucaramanga');
        $this->f['homonimo2'] = $this->ficha('Zzxc Lopez', '3001110004', 'Bucaramanga');
        $this->f['telajeno'] = $this->ficha('Otra Persona Zzxd', '3001110005', 'Bucaramanga');
        $this->f['vive'] = $this->ficha('Zzxf Martinez', '3001110006', 'Socorro');
        $this->f['inactiva'] = $this->ficha('Zzxg Torres', '3001110007', 'Bucaramanga', ['is_active' => false]);
        $this->f['parecida'] = $this->ficha('Zzxj Albarracin Mantilla', null, 'Bucaramanga');
        $this->f['hermana'] = $this->ficha('Maria Zzxn Gomez', '3001110012', 'Bucaramanga');
        $this->f['homonimo_tel'] = $this->ficha('Zzxo Lopez Ruiz', '3001110013', 'Bucaramanga');
        $this->f['dos_palabras'] = $this->ficha('Zzxp Lopez', null, 'Bucaramanga');
        $this->f['tres_sin_tel'] = $this->ficha('Zzxq Lopez Ruiz', null, 'Bucaramanga');
        $this->f['tres_con_tel'] = $this->ficha('Zzxr Lopez Ruiz', '3001110014', 'Bucaramanga');
        $this->f['libre'] = $this->ficha('Nelson Zzxs', '3001110020', 'Bucaramanga');
        $this->f['fallecida'] = $this->ficha('Zzxt Vega Rojas', '3001110021', 'Bucaramanga', ['fallecido' => true]);
        $this->f['doble'] = $this->ficha('Zzxaa Doble Telefono', '3001234567', 'Bucaramanga');
        $this->f['ilegible'] = $this->ficha('Zzxac Con Ficha', null, 'Bucaramanga');
        $this->f['junior'] = $this->ficha('Zzxae Lopez Ruiz', '3001110030', 'Bucaramanga');
        // Incomplete names that share the phone (the Excel lacks a name or a surname) and the cases that look alike but are not.
        $this->f['cont1'] = $this->ficha('Zzxba Milena Salas Corzo', '3001110041', 'Bucaramanga');
        $this->f['cont2'] = $this->ficha('Zzxbb Reyes Silva', '3001110042', 'Bucaramanga');
        $this->f['cont3a'] = $this->ficha('Zzxbc Perez Mora', '3001110043', 'Bucaramanga');
        $this->f['cont3b'] = $this->ficha('Zzxbc Perez Mora Diaz', '3001110043', 'Bucaramanga');
        $this->f['hermano'] = $this->ficha('Zzxbd Ana Gomez', '3001110044', 'Bucaramanga');
        $this->f['padre'] = $this->ficha('Zzxbf Mora Luna Jr', '3001110046', 'Bucaramanga');
        $this->f['cont_sin_tel'] = $this->ficha('Zzxbg Milena Salas Corzo', null, 'Bucaramanga');
        // Incomplete names that look contained but are not safe (family on the phone, double first names, another ficha with that name).
        $this->f['ca1'] = $this->ficha('Zzxca Juan Perez Gomez', '3001110051', 'Bucaramanga');
        $this->f['ca2'] = $this->ficha('Zzxca Juan Perez', '3001110052', 'Bucaramanga');
        $this->f['cb1'] = $this->ficha('Zzxcb Maria Jose Rodriguez', '3001110053', 'Bucaramanga');
        $this->f['cb2'] = $this->ficha('Zzxcb Pedro Rodriguez', '3001110053', 'Bucaramanga');
        $this->f['cc1'] = $this->ficha('Zzxcc Luis Figueroa Moreno', '3001110054', 'Bucaramanga');
        $this->f['cc2'] = $this->ficha('Zzxcc Ana Figueroa Moreno', '3001110054', 'Bucaramanga');
        $this->f['cd1'] = $this->ficha('Zzxcd Carlos Alberto Gomez Perez', '3001110055', 'Bucaramanga');
        $this->f['cd2'] = $this->ficha('Zzxcd Ana Gomez', '3001110055', 'Bucaramanga');
        $this->f['cf'] = $this->ficha('Zzxcf Abelardo Quintero Barrera Mora', '3001110056', 'Bucaramanga');
        $this->f['otrogrupo'] = $this->ficha('Zzxi Otro Grupo', '3001110009', 'Bucaramanga', [], self::CAMPANA_Y);

        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'alc_'.Str::random(8);
        mkdir($this->dir);
        $this->excel = $this->dir.DIRECTORY_SEPARATOR.'comunera.xlsx';
        $this->escribirExcel([
            ['SANTANDER', 'SOCORRO', 'ZZXA PEREZ GOMEZ', 'CONCEJAL', '300 111 0001', '50', 'CD', ''],
            ['SANTANDER', 'SUAITA', 'ZZXB RAMIREZ GOMEZ', 'LIDER', '', '', '', ''],
            ['SANTANDER', 'SOCORRO', 'ZZXC LOPEZ', 'LIDER', '', '', '', ''],
            ['SANTANDER', 'SOCORRO', 'ZZXE DISTINTO NOMBRE', 'LIDER', '3001110005', '', '', ''],
            ['SANTANDER', 'SOCORRO', 'ZZXF MARTINEZ', 'LIDER', '3001110006', '', '', ''],
            ['SANTANDER', 'GUADALUPE', 'ZZXG TORRES', 'LIDER', '3001110007', '', '', ''],
            ['SANTANDER', self::MOJIBAKE, 'ZZXH NUEVO LIDER', 'CONCEJAL', '3001110008 - 6001234', '120', 'PARTIDO X', 'Nota'],
            ['SANTANDER', 'GUADALUPE', 'Zzxh Nuevo Líder', 'CONCEJAL', '', '', '', ''],
            ['SANTANDER', 'SUAITA-BUCARAMANGA', 'ZZXK SUCIO', 'LIDER', '', '', '', ''],
            ['SANTANDER', '', 'ZZXL SIN MUNICIPIO', 'LIDER', '', '', '', ''],
            ['SANTANDER', 'SUAITA', 'ZZXI OTRO GRUPO', 'LIDER', '3001110009', '', '', ''],
            ['SANTANDER', 'SUAITA', 'ZZXJ ALBARRACIN', 'LIDER', '', '', '', ''],
            ['SANTANDER', 'SOCORRO', 'JUAN ZZXN GOMEZ', 'LIDER', '3001110012', '', '', ''],
            ['SANTANDER', 'SOCORRO', 'ZZXO LOPEZ RUIZ', 'LIDER', '3009990000', '', '', ''],
            ['SANTANDER', 'SOCORRO', 'ZZXP LOPEZ', 'LIDER', '', '', '', ''],
            ['SANTANDER', 'SOCORRO', 'ZZXQ LOPEZ RUIZ', 'LIDER', '3009990001', '', '', ''],
            ['SANTANDER', 'SOCORRO', 'ZZXR LOPEZ RUIZ', 'LIDER', '', '', '', ''],
            ['SANTANDER', 'SOCORRO', 'NELSON ZZXS, amigo marcela', 'LIDER', '3001110020', '', '', ''],
            ['SANTANDER', 'SOCORRO', 'ZZXV RAMOS SERDAS HIJO DE JAIME ZZXW', 'LIDER', '', '', '', ''],
            ['SANTANDER', 'SOCORRO', 'ZZXX esposo de Ana', 'LIDER', '', '', '', ''],
            ['SANTANDER', 'SOCORRO', 'ZZXY 2 PEREZ', 'LIDER', '', '', '', ''],
            ['SANTANDER', 'SOCORRO', "ZZXZ PE\u{FFFD}A", 'LIDER', '', '', '', ''],
            ['SANTANDER', 'SOCORRO', 'ZZXT VEGA ROJAS', 'LIDER', '3001110021', '', '', ''],
            ['SANTANDER', 'SOCORRO', 'ZZXAA DOBLE TELEFONO', 'LIDER', '3009990001-3001234567', '', '', ''],
            ['SANTANDER', 'SOCORRO', 'ZZXAB SIN NUMERO VALIDO', 'LIDER', '300888000000', '', '', ''],
            ['SANTANDER', 'SOCORRO', 'ZZXAC CON FICHA', 'LIDER', '300888000000', '', '', ''],
            ['SANTANDER', 'SOCORRO', 'ZZXAD CIENTIFICO UNO', 'LIDER', '3.00999E+9', '', '', ''],
            ['SANTANDER', 'SOCORRO', 'ZZXAE LOPEZ RUIZ JR', 'LIDER', '3001110030', '', '', ''],
            ['SANTANDER', 'SOCORRO', 'ZZXBA MILENA SALAS', 'LIDER', '3001110041', '', '', ''],
            ['SANTANDER', 'SUAITA', 'ZZXBB ALIRIO REYES SILVA', 'LIDER', '3001110042', '', '', ''],
            ['SANTANDER', 'SOCORRO', 'ZZXBC PEREZ', 'LIDER', '3001110043', '', '', ''],
            ['SANTANDER', 'SOCORRO', 'ZZXBD LUIS GOMEZ', 'LIDER', '3001110044', '', '', ''],
            ['SANTANDER', 'SOCORRO', 'ZZXBF MORA LUNA', 'LIDER', '3001110046', '', '', ''],
            ['SANTANDER', 'SOCORRO', 'ZZXBG MILENA SALAS', 'LIDER', '', '', '', ''],
            ['SANTANDER', 'SOCORRO', 'ZZXCA JUAN PEREZ', 'LIDER', '3001110051', '', '', ''],
            ['SANTANDER', 'SOCORRO', 'ZZXCB MARIA JOSE', 'LIDER', '3001110053', '', '', ''],
            ['SANTANDER', 'SOCORRO', 'ZZXCC LUIS FIGUEROA', 'LIDER', '3001110054', '', '', ''],
            ['SANTANDER', 'SOCORRO', 'ZZXCD CARLOS GOMEZ', 'LIDER', '3001110055', '', '', ''],
            ['SANTANDER', 'SOCORRO', 'QUINTERO BARRERA', 'LIDER', '3001110056', '', '', ''],
            ['SANTANDER', self::MOJIBAKE_1252, 'ZZXU NUEVA PARTIDO', 'LIDER', '', '', 'CD', ''],
            ['SANTANDER', 'GUADALUPE', 'ZZXUB OTRA NUEVA', 'ALCALDE LOCAL', '300-999-0001', '', 'PARTIDO RARO', 'Obs'],
        ]);
    }

    protected function tearDown(): void
    {
        AlcancePolitico::olvidar();
        parent::tearDown();
    }

    private function createSchema(): void
    {
        Schema::create('roles', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('code');
            $t->string('name');
            $t->string('description')->nullable();
            $t->integer('level')->default(1);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('users', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('email');
            $t->string('password');
            $t->uuid('role_id')->nullable();
            $t->boolean('is_active')->default(true);
            $t->boolean('must_change_password')->default(false);
            $t->json('permissions')->nullable();
            $t->json('territory_scope')->nullable();
            $t->string('preferred_density')->nullable();
            $t->boolean('executive_mode')->default(false);
            $t->rememberToken();
            $t->timestamps();
        });

        Schema::create('geographic_units', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('type');
            $t->string('canonical_name');
            $t->uuid('parent_id')->nullable();
            $t->timestamps();
        });

        $booleans = ['is_active', 'destacado', 'militante', 'autoriza_datos', 'verificado', 'fallecido',
            'empresario', 'reservista', 'funcionario', 'exfuncionario', 'gran_elector'];
        Schema::create('lideres', function (Blueprint $t) use ($booleans) {
            $t->uuid('id')->primary();
            $t->uuid('geographic_unit_id')->nullable();
            $t->integer('votos')->default(0);
            foreach ($booleans as $col) {
                $t->boolean($col)->default($col === 'is_active');
            }
            foreach (['nombre', 'provincia', 'municipio', 'cargo', 'tipo', 'telefono', 'cedula', 'email',
                'observacion', 'partido', 'direccion', 'barrio', 'zona', 'profesion', 'tipo_documento',
                'fecha_expedicion_doc', 'genero', 'fecha_nacimiento', 'foto', 'estado_civil',
                'referente_documento', 'referente_nombre', 'referente_apellido', 'departamento_votacion',
                'municipio_votacion', 'puesto_votacion', 'direccion_puesto', 'mesa_votacion',
                'nivel_confianza', 'convenio', 'escolaridad', 'tipo_hoja_vida', 'fecha_registro_hv',
                'facebook', 'twitter', 'instagram'] as $col) {
                $t->string($col)->nullable();
            }
            $t->timestamps();
        });

        Schema::create('lider_contactos', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('lider_id');
            $t->string('tipo')->nullable();
            $t->string('valor')->nullable();
            $t->boolean('principal')->default(false);
            $t->string('estado')->nullable();
            $t->timestamps();
        });

        Schema::create('lider_info_politica', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('lider_id');
            foreach (['cargo_politico', 'departamento', 'municipio', 'partido', 'aliado', 'observacion', 'estado'] as $col) {
                $t->string($col)->nullable();
            }
            $t->integer('votos')->nullable();
            $t->timestamps();
        });

        Schema::create('nexos_familiares', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('person_id');
            foreach (['nombre', 'parentesco', 'cargo', 'gustos', 'observaciones', 'cedula', 'telefono'] as $col) {
                $t->string($col)->nullable();
            }
            $t->integer('edad')->nullable();
            $t->timestamps();
        });

        Schema::create('lider_municipios_influencia', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('lider_id');
            $t->uuid('geographic_unit_id');
            $t->boolean('alcance_politico')->default(false);
            $t->uuid('created_by')->nullable();
            $t->string('origen', 20)->nullable();
            $t->string('municipio_name')->nullable();
            $t->string('provincia_name')->nullable();
            $t->string('nota')->nullable();
            $t->timestamps();
        });

        Schema::create('political_organizations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('canonical_name');
        });

        Schema::create('persons', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('full_name');
            $t->string('cedula')->nullable();
            $t->uuid('merged_into_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('contests', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('geographic_unit_id')->nullable();
            $t->uuid('office_id')->nullable();
            $t->uuid('corporation_id')->nullable();
        });

        Schema::create('candidacies', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('person_id');
            $t->uuid('contest_id');
            $t->string('outcome')->nullable();
        });

        Schema::create('electoral_results', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('candidacy_id')->nullable();
            $t->uuid('geographic_unit_id')->nullable();
            $t->string('metric_type');
            $t->integer('value')->nullable();
        });
        // Every download writes its audit row (DescargaGuard).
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

    private function ficha(string $nombre, ?string $tel, string $municipio, array $extra = [], string $campaign = Campaign::DEFAULT_ID): string
    {
        $id = (string) Str::uuid();
        $geo = DB::table('geographic_units')->where('canonical_name', $municipio)->where('type', 'municipality')->value('id');
        DB::table('lideres')->insert(array_merge([
            'id' => $id, 'campaign_id' => $campaign, 'nombre' => $nombre, 'telefono' => $tel, 'municipio' => $municipio, 'geographic_unit_id' => $geo,
            'is_active' => true, 'nivel_confianza' => 'sin_llamar', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00',
        ], $extra));

        return $id;
    }

    private function escribirExcel(array $filas): void
    {
        $libro = new Spreadsheet;
        $otra = $libro->getActiveSheet();
        $otra->setTitle('OTRA');
        $otra->fromArray([['NOMBRE', 'MUNICIPIO'], ['ZZXZ HOJA EQUIVOCADA', 'SOCORRO']]);
        $hoja = $libro->createSheet();
        $hoja->setTitle('COMUNERA');
        $hoja->fromArray([['PROVINCIA', 'MUNICIPIO', 'NOMBRE', 'CARGO', 'CONTACTO', 'VOTOS', 'PARTIDO', 'OBSERVACION']], null, 'A1');
        $hoja->fromArray($filas, null, 'A2', true);
        // The contact is text, as the cell of the real Excel: scientific notation must not become a number on the way.
        foreach ($filas as $i => $fila) {
            $hoja->setCellValueExplicit('E'.($i + 2), (string) $fila[4], DataType::TYPE_STRING);
        }
        (new Xlsx($libro))->save($this->excel);
    }

    private function correr(array $opciones = [], bool $conCampana = true): array
    {
        $args = array_merge(['archivo' => $this->excel, '--out' => $this->dir.DIRECTORY_SEPARATOR.'csv'], $conCampana ? ['--campaign' => Campaign::DEFAULT_ID] : [], $opciones);
        $codigo = Artisan::call('alcance:importar-excel', $args);

        return [$codigo, Artisan::output()];
    }

    private function alcance(string $liderId): array
    {
        return DB::table('lider_municipios_influencia')->where('lider_id', $liderId)->where('alcance_politico', true)->pluck('municipio_name')->sort()->values()->all();
    }

    private function csv(string $nombre): array
    {
        $lineas = array_map('str_getcsv', file($this->dir.DIRECTORY_SEPARATOR.'csv'.DIRECTORY_SEPARATOR.$nombre, FILE_IGNORE_NEW_LINES));
        $lineas[0][0] = ltrim($lineas[0][0], "\xEF\xBB\xBF");

        return $lineas;
    }

    private function foto(): array
    {
        return [DB::table('lideres')->count(), DB::table('lider_municipios_influencia')->count(), DB::table('audit_logs')->count(), DB::table('lider_contactos')->count()];
    }

    private function marca(string $salida): string
    {
        preg_match('/(alcance-excel-\d{8}-\d{6}-[a-z0-9]{4})/', $salida, $m);

        return $m[1];
    }

    public function test_the_default_is_a_dry_run_that_writes_nothing_and_prints_no_personal_data(): void
    {
        $antes = $this->foto();
        $lideres = DB::table('lideres')->get()->all();

        [$codigo, $salida] = $this->correr();

        $this->assertSame(0, $codigo);
        $this->assertSame($antes, $this->foto());
        $this->assertEquals($lideres, DB::table('lideres')->get()->all());
        $this->assertStringContainsString('ENSAYO', $salida);
        foreach (['Zzx', 'ZZX', '3001110', 'Perez'] as $dato) {
            $this->assertStringNotContainsString($dato, $salida, 'the printed summary has only counts');
        }
        foreach (['confirmadas', 'ya_viven_alli', 'ambiguas', 'nuevas', 'sin_resolver'] as $archivo) {
            $this->assertFileExists($this->dir.DIRECTORY_SEPARATOR.'csv'.DIRECTORY_SEPARATOR.$archivo.'.csv');
        }
    }

    public function test_the_reports_classify_every_case(): void
    {
        $this->correr();

        $confirmadas = collect($this->csv('confirmadas.csv'))->skip(1);
        $this->assertEqualsCanonicalizing(
            [
                [$this->f['telefono'], 'Socorro', 'agregar alcance'], [$this->f['orden'], 'Suaita', 'agregar alcance'],
                [$this->f['inactiva'], 'Guadalupe', 'omitida: ficha inactiva'], [$this->f['tres_sin_tel'], 'Socorro', 'agregar alcance'],
                [$this->f['tres_con_tel'], 'Socorro', 'agregar alcance'], [$this->f['fallecida'], 'Socorro', 'omitida: ficha inactiva'],
                [$this->f['doble'], 'Socorro', 'agregar alcance'], [$this->f['cont1'], 'Socorro', 'agregar alcance'], [$this->f['cont2'], 'Suaita', 'agregar alcance'],
            ],
            $confirmadas->map(fn ($l) => [$l[2], $l[1], $l[5]])->values()->all(),
        );
        $this->assertSame('teléfono y nombre', $confirmadas->first(fn ($l) => $l[2] === $this->f['telefono'])[4]);
        $this->assertSame('nombre', $confirmadas->first(fn ($l) => $l[2] === $this->f['orden'])[4]);
        // The Excel lacks a name or a surname and the phone is of ONE ficha: the Excel's words inside the ficha's, or the ficha's inside the Excel's.
        $this->assertSame('telefono+nombre_contenido', $confirmadas->first(fn ($l) => $l[2] === $this->f['cont1'])[4]);
        $this->assertSame('telefono+nombre_contenido', $confirmadas->first(fn ($l) => $l[2] === $this->f['cont2'])[4]);
        $this->assertSame('teléfono y nombre', $confirmadas->first(fn ($l) => $l[2] === $this->f['doble'])[4], '3009990001-3001234567 are two phones: the second is hers');
        $this->assertSame('nombre', $confirmadas->first(fn ($l) => $l[2] === $this->f['tres_sin_tel'])[4], 'the ficha has no phone at all');
        $this->assertSame('nombre', $confirmadas->first(fn ($l) => $l[2] === $this->f['tres_con_tel'])[4], 'the Excel row has no phone');

        $this->assertSame([$this->f['vive']], collect($this->csv('ya_viven_alli.csv'))->skip(1)->pluck(2)->all());

        $ambiguas = collect($this->csv('ambiguas.csv'))->skip(1);
        // By the name in the Excel (the candidates also list the other fichas that look like it).
        $razon = fn (string $excel) => $ambiguas->first(fn ($l) => $l[2] === $excel)[4];
        $this->assertEqualsCanonicalizing(
            ['ZZXC LOPEZ', 'ZZXE DISTINTO NOMBRE', 'ZZXJ ALBARRACIN', 'JUAN ZZXN GOMEZ', 'ZZXO LOPEZ RUIZ', 'ZZXP LOPEZ', 'ZZXAC CON FICHA', 'ZZXAE LOPEZ RUIZ JR', 'ZZXBC PEREZ', 'ZZXBD LUIS GOMEZ', 'ZZXBF MORA LUNA', 'ZZXBG MILENA SALAS',
                'ZZXCA JUAN PEREZ', 'ZZXCB MARIA JOSE', 'ZZXCC LUIS FIGUEROA', 'ZZXCD CARLOS GOMEZ', 'QUINTERO BARRERA'],
            $ambiguas->pluck(2)->unique()->values()->all(),
        );
        $this->assertSame('varias fichas posibles', $razon('ZZXC LOPEZ'));
        $this->assertSame('mismo teléfono con otro nombre', $razon('ZZXE DISTINTO NOMBRE'));
        $this->assertSame('nombre parecido sin teléfono', $razon('ZZXJ ALBARRACIN'));
        // A relative who shares the phone (MARIA / JUAN ZZXN GOMEZ) is not the same person.
        $this->assertSame('mismo teléfono con otro nombre', $razon('JUAN ZZXN GOMEZ'));
        $this->assertContains($this->f['hermana'], $ambiguas->where(2, 'JUAN ZZXN GOMEZ')->pluck(5)->all());
        // Same name, both with a phone, and the phones differ: two people.
        $this->assertSame('mismo nombre con otro teléfono', $razon('ZZXO LOPEZ RUIZ'));
        $this->assertContains($this->f['homonimo_tel'], $ambiguas->where(2, 'ZZXO LOPEZ RUIZ')->pluck(5)->all());
        $this->assertStringStartsWith('nombre de solo 2 palabras', $razon('ZZXP LOPEZ'));
        // The incomplete name is NEVER confirmed when something else could be the person:
        // another ficha with that very name and another phone («Juan Perez» / «Juan Perez Gomez»)...
        $this->assertSame('varias fichas posibles', $razon('ZZXCA JUAN PEREZ'));
        $this->assertContains($this->f['ca2'], $ambiguas->where(2, 'ZZXCA JUAN PEREZ')->pluck(5)->all());
        // ...a double first name with a family on the phone («Maria Jose Rodriguez» / «Pedro Rodriguez»)...
        $this->assertSame('varias fichas posibles', $razon('ZZXCB MARIA JOSE'));
        // ...a relative in the same phone («Luis Figueroa Moreno» / «Ana Figueroa Moreno», «Carlos Alberto Gomez Perez» / «Ana Gomez»)...
        $this->assertSame('varias fichas posibles', $razon('ZZXCC LUIS FIGUEROA'));
        $this->assertSame('varias fichas posibles', $razon('ZZXCD CARLOS GOMEZ'));
        // ...or a name that is only the middle of the longer one (no shared first or last word).
        $this->assertSame('nombre incompleto sin respaldo suficiente', $razon('QUINTERO BARRERA'));
        // Two fichas with that phone contain the name: ambiguous, not the first one.
        $this->assertSame('varias fichas posibles', $razon('ZZXBC PEREZ'));
        // A sibling who shares the phone is not contained; a «Jr» is never contained; without phone the contained name never confirms.
        $this->assertSame('mismo teléfono con otro nombre', $razon('ZZXBD LUIS GOMEZ'));
        $this->assertSame('mismo teléfono con otro nombre', $razon('ZZXBF MORA LUNA'));
        $this->assertSame('nombre parecido sin teléfono', $razon('ZZXBG MILENA SALAS'));
        // A phone that cannot be read never confirms by name alone.
        $this->assertSame('teléfono que no se pudo interpretar', $razon('ZZXAC CON FICHA'));
        // «… RUIZ» and «… RUIZ JR» share the phone and are father and son.
        $this->assertSame('mismo teléfono con otro nombre', $razon('ZZXAE LOPEZ RUIZ JR'));
        $this->assertContains($this->f['junior'], $ambiguas->where(2, 'ZZXAE LOPEZ RUIZ JR')->pluck(5)->all());

        $nuevas = collect($this->csv('nuevas.csv'))->skip(1);
        $this->assertCount(4, $nuevas, 'Zzxh (two rows of the Excel, one person), Zzxi (another grupo), Zzxu and Zzxub');
        $zzxh = $nuevas->first(fn ($l) => str_contains($l[2], 'ZZXH'));
        $this->assertStringContainsString('Contratación', $zzxh[1]);
        $this->assertStringContainsString('Guadalupe', $zzxh[1]);
        $zzxu = $nuevas->first(fn ($l) => str_contains($l[2], 'ZZXU NUEVA'));
        $this->assertSame('Contratación', $zzxu[1], 'Windows-1252 mojibake in the municipio');
        $this->assertSame('', $zzxu[3], 'no phone in the Excel row');

        // Free text and broken encoding: never crossed, never created; a person decides.
        $revisar = collect($this->csv('revisar_manual.csv'))->skip(1);
        $this->assertEqualsCanonicalizing(
            ['NELSON ZZXS, amigo marcela', 'ZZXV RAMOS SERDAS HIJO DE JAIME ZZXW', 'ZZXX esposo de Ana', 'ZZXY 2 PEREZ', "ZZXZ PE\u{FFFD}A", 'ZZXAB SIN NUMERO VALIDO', 'ZZXAD CIENTIFICO UNO'],
            $revisar->pluck(2)->all(),
        );
        $this->assertSame(['fila_excel', 'municipio', 'nombre_original', 'telefono', 'motivo'], $this->csv('revisar_manual.csv')[0]);
        // An unreadable contact keeps its raw text and the new ficha is NOT created (it may be someone already registered).
        $sinNumero = $revisar->first(fn ($l) => $l[2] === 'ZZXAB SIN NUMERO VALIDO');
        $this->assertSame('300888000000', $sinNumero[3]);
        $this->assertSame('teléfono que no se pudo interpretar', $sinNumero[4]);
        $this->assertSame('3.00999E+9', $revisar->first(fn ($l) => $l[2] === 'ZZXAD CIENTIFICO UNO')[3]);
        $this->assertEqualsCanonicalizing(['SUAITA-BUCARAMANGA', ''], collect($this->csv('sin_resolver.csv'))->skip(1)->pluck(1)->all());
    }

    public function test_the_summary_counts_the_manual_review_apart(): void
    {
        [, $salida] = $this->correr();

        $this->assertMatchesRegularExpression('/revisar_manual\s*\|\s*7/', $salida);
        $this->assertMatchesRegularExpression('/sin_resolver\s*\|\s*2/', $salida);
        $this->assertMatchesRegularExpression('/cargos_fuera_de_catalogo\s*\|\s*1/', $salida);
        $this->assertStringNotContainsString('ALCALDE LOCAL', strtoupper($salida), 'the printed summary has only counts');
    }

    public function test_free_text_names_are_never_crossed_nor_created(): void
    {
        $antes = DB::table('lideres')->count();
        $this->correr(['--apply' => true]);

        $this->assertSame([], $this->alcance($this->f['libre']), 'Nelson Zzxs has the same words and phone, but the Excel cell is free text');
        $this->assertSame(0, DB::table('lideres')->where('nombre', 'like', '%Esposo%')->orWhere('nombre', 'like', '%Hijo%')->orWhere('nombre', 'like', '%amigo%')->count());
        $this->assertSame($antes + 4, DB::table('lideres')->count(), 'only the 4 new people');
    }

    public function test_a_deceased_ficha_is_skipped_like_an_inactive_one(): void
    {
        $this->correr(['--apply' => true]);

        $this->assertSame([], $this->alcance($this->f['fallecida']));
    }

    public function test_by_name_alone_it_confirms_only_without_a_phone_on_one_side_and_three_words(): void
    {
        $this->correr(['--apply' => true]);

        $this->assertSame(['Socorro'], $this->alcance($this->f['tres_sin_tel']));
        $this->assertSame(['Socorro'], $this->alcance($this->f['tres_con_tel']));
        foreach (['homonimo_tel', 'dos_palabras', 'hermana'] as $k) {
            $this->assertSame([], $this->alcance($this->f[$k]), "{$k} is ambiguous: not applied");
        }
    }

    public function test_the_new_ficha_gets_the_catalog_cargo_and_party_or_keeps_the_text_in_the_observation(): void
    {
        $this->correr(['--apply' => true]);

        $a = DB::table('lideres')->where('origen', 'excel_alcance')->where('nombre', 'Zzxu Nueva Partido')->sole();
        $this->assertSame('Líder', $a->cargo, 'LIDER -> Líder');
        $this->assertNull($a->observacion, 'nothing to keep: cargo and party were fully normalized');
        $this->assertSame('Centro Democrático', $a->partido, 'CD -> the party of the catalog');
        $this->assertNull($a->telefono, 'an invalid phone is not stored');
        $b = DB::table('lideres')->where('origen', 'excel_alcance')->where('nombre', 'Zzxub Otra Nueva')->sole();
        $this->assertNull($b->cargo, 'not a catalog cargo: none, the text goes to the observation');
        $this->assertNull($b->partido);
        $this->assertSame('Obs | Cargo (Excel): ALCALDE LOCAL | Partido (Excel): PARTIDO RARO', $b->observacion);
        $this->assertSame('3009990001', $b->telefono, '300-999-0001 is one phone');
        // The «Líder» cargo already counts as leader by the existing rule (EsLider): the box is not touched.
        $this->assertFalse((bool) DB::table('lideres')->where('id', $a->id)->value('es_lider'));
    }

    public function test_the_out_folder_guard_resolves_relative_paths_and_dots(): void
    {
        foreach (['reportes_alcance', 'public/x', 'storage/app/private/../../public/x', 'docs/../app/x', public_path('x'), base_path('storage/app/private/../../public/y'), base_path('reportes')] as $out) {
            $this->assertSame(1, Artisan::call('alcance:importar-excel', ['archivo' => $this->excel, '--campaign' => Campaign::DEFAULT_ID, '--out' => $out, '--apply' => true]), $out);
        }
        $this->assertFileDoesNotExist(public_path('x'));
        $this->assertDirectoryDoesNotExist(base_path('reportes_alcance'));
        $this->assertSame(0, DB::table('lideres')->where('origen', 'excel_alcance')->count());

        // Outside the repository, even with dots, it is allowed.
        $fuera = $this->dir.DIRECTORY_SEPARATOR.'a'.DIRECTORY_SEPARATOR.'..'.DIRECTORY_SEPARATOR.'salida';
        $this->assertSame(0, Artisan::call('alcance:importar-excel', ['archivo' => $this->excel, '--campaign' => Campaign::DEFAULT_ID, '--out' => $fuera]));
        $this->assertFileExists($this->dir.DIRECTORY_SEPARATOR.'salida'.DIRECTORY_SEPARATOR.'confirmadas.csv');
        $this->assertSame(
            ImportarAlcanceExcel::resolver(storage_path('app/private/alcance-excel/x')),
            ImportarAlcanceExcel::resolver('storage/app/private/./alcance-excel/../alcance-excel/x'),
        );
    }

    public function test_revert_only_touches_the_campaign_it_was_told_counts_what_no_longer_exists_and_audits_only_changes(): void
    {
        [, $salida] = $this->correr(['--apply' => true]);
        $marca = $this->marca($salida);

        Artisan::call('alcance:importar-excel', ['--campaign' => 'independiente', '--revert' => $marca, '--apply' => true]);
        $cuenta = Artisan::output();
        $this->assertSame(['Socorro'], $this->alcance($this->f['telefono']), 'another campaign cannot revert it');
        $this->assertSame(4, DB::table('lideres')->where('origen', 'excel_alcance')->count());
        $this->assertMatchesRegularExpression('/de_otra_campana_omitidas\s*\|\s*[1-9]/', $cuenta);
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'ALCANCE_EXCEL_REVERSA')->count(), 'no change, no audit row');

        // A ficha deleted by hand since the load is counted apart.
        $borrada = DB::table('lideres')->where('origen', 'excel_alcance')->value('id');
        DB::table('lideres')->where('id', $borrada)->delete();
        Artisan::call('alcance:importar-excel', ['--campaign' => Campaign::DEFAULT_ID, '--revert' => $marca, '--apply' => true]);
        $this->assertMatchesRegularExpression('/ya_no_existen\s*\|\s*1/', Artisan::output());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'ALCANCE_EXCEL_REVERSA')->count());

        // Reverting again changes nothing and leaves no new audit row.
        Artisan::call('alcance:importar-excel', ['--campaign' => Campaign::DEFAULT_ID, '--revert' => $marca, '--apply' => true]);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'ALCANCE_EXCEL_REVERSA')->count());
    }

    public function test_apply_adds_the_alcance_creates_the_new_ficha_and_never_touches_existing_data(): void
    {
        $antes = DB::table('lideres')->get()->keyBy('id');

        [$codigo, $salida] = $this->correr(['--apply' => true]);

        $this->assertSame(0, $codigo);
        $this->assertSame(['Socorro'], $this->alcance($this->f['telefono']));
        $this->assertSame(['Suaita'], $this->alcance($this->f['orden']));
        foreach (['homonimo1', 'homonimo2', 'telajeno', 'parecida', 'vive', 'inactiva', 'otrogrupo'] as $k) {
            $this->assertSame([], $this->alcance($this->f[$k]), "{$k}: nothing is applied");
        }
        foreach ($antes as $id => $a) {
            $this->assertEquals($a, DB::table('lideres')->where('id', $id)->first(), 'existing fichas are exactly as they were');
        }

        $nueva = DB::table('lideres')->where('origen', 'excel_alcance')->where('nombre', 'Zzxh Nuevo Lider')->sole();
        $this->assertSame(Campaign::DEFAULT_ID, $nueva->campaign_id);
        $this->assertSame('', $nueva->municipio);
        $this->assertNull($nueva->geographic_unit_id);
        $this->assertTrue((bool) $nueva->is_active);
        $this->assertSame('3001110008', $nueva->telefono);
        $this->assertSame('Concejal', $nueva->cargo);
        $this->assertNull($nueva->partido);
        $this->assertSame('Nota | Partido (Excel): PARTIDO X', $nueva->observacion);
        $this->assertSame(120, (int) $nueva->votos);
        $meta = json_decode($nueva->origen_meta, true)['alcance_excel'];
        $this->assertSame($this->marca($salida), $meta['marca']);
        $this->assertSame('comunera.xlsx', $meta['archivo']);
        $this->assertSame(['Contratación', 'Guadalupe'], $this->alcance($nueva->id));
        $this->assertSame(['6001234'], DB::table('lider_contactos')->where('lider_id', $nueva->id)->pluck('valor')->all());

        // The other grupo's ficha is not used: a new one is created in this grupo.
        $this->assertSame(4, DB::table('lideres')->where('origen', 'excel_alcance')->count());
        $this->assertSame(Campaign::DEFAULT_ID, DB::table('lideres')->where('origen', 'excel_alcance')->where('nombre', 'Zzxi Otro Grupo')->value('campaign_id'));
        $this->assertSame([], $this->alcance($this->f['otrogrupo']));

        // The audit trail: system actor, ids and counts, no personal data.
        $log = DB::table('audit_logs')->where('action', 'ALCANCE_EXCEL')->where('entity_id', $this->f['telefono'])->sole();
        $this->assertNull($log->user_id);
        $this->assertStringNotContainsString('Zzxa', $log->metadata.$log->before_state.$log->after_state);
        $this->assertSame($this->marca($salida), json_decode($log->metadata, true)['marca']);
        $this->assertNull(DB::table('lider_municipios_influencia')->where('lider_id', $this->f['telefono'])->value('created_by'));
    }

    public function test_it_is_idempotent_and_keeps_what_the_ficha_already_had(): void
    {
        DB::table('lider_municipios_influencia')->insert(['id' => (string) Str::uuid(), 'lider_id' => $this->f['telefono'], 'geographic_unit_id' => $this->geo['Guadalupe'],
            'municipio_name' => 'Guadalupe', 'alcance_politico' => true, 'created_at' => now(), 'updated_at' => now()]);

        $this->correr(['--apply' => true]);
        $primera = $this->foto();
        $alcance = DB::table('lider_municipios_influencia')->orderBy('id')->get()->all();
        $this->assertSame(['Guadalupe', 'Socorro'], $this->alcance($this->f['telefono']), 'adds without removing what it had');

        [, $salida] = $this->correr(['--apply' => true]);

        $this->assertSame($primera, $this->foto());
        $this->assertEquals($alcance, DB::table('lider_municipios_influencia')->orderBy('id')->get()->all());
        $this->assertSame(1, DB::table('lideres')->where('nombre', 'Zzxh Nuevo Lider')->count(), 'the ficha it created is found again, not duplicated');
        $this->assertMatchesRegularExpression('/alcances_agregados\s*\|\s*0/', $salida);
    }

    public function test_an_electo_assignment_is_taken_as_alcance_and_a_municipio_equal_to_origin_is_skipped(): void
    {
        DB::table('lider_municipios_influencia')->insert(['id' => (string) Str::uuid(), 'lider_id' => $this->f['orden'], 'geographic_unit_id' => $this->geo['Suaita'],
            'municipio_name' => 'Suaita', 'alcance_politico' => false, 'origen' => 'electo', 'created_at' => now(), 'updated_at' => now()]);

        $this->correr(['--apply' => true]);

        $this->assertSame(['Suaita'], $this->alcance($this->f['orden']));
        $this->assertSame(1, DB::table('lider_municipios_influencia')->where('lider_id', $this->f['orden'])->count(), 'the Electo row was taken, not duplicated');
        $this->assertSame([], $this->alcance($this->f['vive']), 'it already lives there');
    }

    public function test_it_never_crosses_the_campaign(): void
    {
        $codigo = Artisan::call('alcance:importar-excel', ['archivo' => $this->excel, '--out' => $this->dir.DIRECTORY_SEPARATOR.'csv', '--campaign' => 'independiente', '--apply' => true]);

        $this->assertSame(0, $codigo);
        $this->assertSame(['Suaita'], $this->alcance($this->f['otrogrupo']), 'in the other grupo only its own ficha matches');
        $this->assertSame([], $this->alcance($this->f['telefono']));
        $this->assertSame(0, DB::table('lideres')->where('campaign_id', Campaign::DEFAULT_ID)->where('origen', 'excel_alcance')->count());
        $this->assertGreaterThan(0, DB::table('lideres')->where('campaign_id', self::CAMPANA_Y)->where('origen', 'excel_alcance')->count());
    }

    public function test_the_campaign_is_required_and_must_exist_and_the_reports_never_go_to_public(): void
    {
        $antes = $this->foto();
        [$codigo, $salida] = $this->correr(['--apply' => true], false);
        $this->assertSame(1, $codigo);
        $this->assertStringContainsString('--campaign', $salida);

        $this->assertSame(1, Artisan::call('alcance:importar-excel', ['archivo' => $this->excel, '--campaign' => 'no-existe', '--apply' => true]));
        $this->assertSame(1, Artisan::call('alcance:importar-excel', ['archivo' => $this->excel, '--campaign' => Campaign::DEFAULT_ID, '--out' => public_path('alcance'), '--apply' => true]));
        $this->assertSame(1, Artisan::call('alcance:importar-excel', ['archivo' => $this->excel, '--campaign' => Campaign::DEFAULT_ID, '--out' => base_path('docs/alcance'), '--apply' => true]));
        $this->assertSame(1, Artisan::call('alcance:importar-excel', ['archivo' => $this->dir.'/no-existe.xlsx', '--campaign' => Campaign::DEFAULT_ID, '--out' => $this->dir]));
        $this->assertSame($antes, $this->foto(), 'a refused run writes nothing');
    }

    public function test_revert_removes_its_alcance_and_the_fichas_it_created_only_while_unchanged(): void
    {
        $electo = (string) Str::uuid();
        DB::table('lider_municipios_influencia')->insert(['id' => $electo, 'lider_id' => $this->f['orden'], 'geographic_unit_id' => $this->geo['Suaita'],
            'municipio_name' => 'Suaita', 'alcance_politico' => false, 'origen' => 'electo', 'created_at' => now(), 'updated_at' => now()]);
        [, $salida] = $this->correr(['--apply' => true]);
        $marca = $this->marca($salida);
        $zzxi = DB::table('lideres')->where('nombre', 'Zzxi Otro Grupo')->where('origen', 'excel_alcance')->value('id');
        // Somebody edited this one afterwards: it stays.
        DB::table('lideres')->where('id', $zzxi)->update(['telefono' => '3009998888', 'updated_at' => now()->addDay()]);

        [, $ensayo] = $this->correr(['--revert' => $marca]);
        $this->assertSame(['Socorro'], $this->alcance($this->f['telefono']), 'without --apply it only counts');
        $this->assertStringContainsString('ENSAYO', $ensayo);

        $this->correr(['--revert' => $marca, '--apply' => true]);

        $this->assertSame([], $this->alcance($this->f['telefono']));
        $this->assertSame([], $this->alcance($this->f['orden']));
        $this->assertDatabaseHas('lider_municipios_influencia', ['id' => $electo, 'alcance_politico' => false, 'origen' => 'electo']);
        $this->assertSame(0, DB::table('lideres')->where('nombre', 'Zzxh Nuevo Lider')->count());
        $this->assertSame(0, DB::table('lider_contactos')->count());
        $this->assertNotNull(DB::table('lideres')->where('id', $zzxi)->first(), 'an edited ficha is kept');
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'ALCANCE_EXCEL_REVERSA')->count());
    }

    private function filaRevisar(string $nombreExcel): array
    {
        return collect($this->csv('ambiguas_revisar.csv'))->skip(1)->first(fn ($l) => $l[2] === $nombreExcel);
    }

    // The revised copy of ambiguas_revisar.csv: [name in the Excel => decision].
    private function escribirDecisiones(array $decisiones, array $extra = []): string
    {
        $lineas = $this->csv('ambiguas_revisar.csv');
        $ruta = $this->dir.DIRECTORY_SEPARATOR.'decisiones.csv';
        $f = fopen($ruta, 'w');
        fputcsv($f, $lineas[0]);
        foreach (array_slice($lineas, 1) as $l) {
            $l[10] = $decisiones[$l[2]] ?? '';
            fputcsv($f, $l);
        }
        foreach ($extra as $l) {
            fputcsv($f, $l);
        }
        fclose($f);

        return $ruta;
    }

    public function test_the_review_file_has_one_line_per_person_with_up_to_five_candidates_best_first(): void
    {
        $this->correr();

        $lineas = collect($this->csv('ambiguas_revisar.csv'));
        $this->assertSame(['fila_excel', 'municipio', 'nombre_excel', 'telefono_excel', 'razon', 'candidata_1', 'candidata_2', 'candidata_3', 'candidata_4', 'candidata_5', 'decision'], $lineas[0]);
        $filas = $lineas->skip(1);
        $this->assertSame($filas->pluck(2)->unique()->count(), $filas->count(), 'one line per row of the Excel, not per candidate');
        $this->assertCount(17, $filas);
        $this->assertSame('', $filas->first()[10], 'the decision column is empty');

        $mismoTelefono = $this->filaRevisar('ZZXBC PEREZ');
        $this->assertSame('3001110043', $mismoTelefono[3]);
        // Both have the phone; the one whose name is closer to the Excel's comes first.
        $this->assertStringStartsWith($this->f['cont3a'].' | Zzxbc Perez Mora | 3001110043 | Bucaramanga', $mismoTelefono[5]);
        $this->assertStringStartsWith($this->f['cont3b'].' | Zzxbc Perez Mora Diaz | 3001110043 | Bucaramanga', $mismoTelefono[6]);
        // The candidate with the same phone comes before the one that only looks alike.
        $this->assertStringStartsWith($this->f['ilegible'], $this->filaRevisar('ZZXAC CON FICHA')[5]);
    }

    public function test_decisions_apply_only_the_valid_ones_and_a_dry_run_only_counts(): void
    {
        $this->correr();
        $ruta = $this->escribirDecisiones([
            'ZZXC LOPEZ' => $this->f['homonimo1'],
            'ZZXE DISTINTO NOMBRE' => 'nueva',
            'ZZXJ ALBARRACIN' => 'omitir',
            'JUAN ZZXN GOMEZ' => $this->f['inactiva'],
            'ZZXO LOPEZ RUIZ' => $this->f['otrogrupo'],
            'ZZXAC CON FICHA' => 'no-es-un-id',
        ], [['999', 'SOCORRO', 'ZZXQQ NO ESTA', '', 'x', '', '', '', '', '', $this->f['telefono']]]);

        $antes = $this->foto();
        [$codigo, $salida] = $this->correr(['--decisiones' => $ruta]);
        $this->assertSame(0, $codigo);
        $this->assertSame($antes, $this->foto(), 'a dry run writes nothing');
        $this->assertStringContainsString('ENSAYO de las decisiones', $salida);
        $this->assertMatchesRegularExpression('/a_ficha\s*\|\s*1\b/', $salida);
        $this->assertMatchesRegularExpression('/nueva\s*\|\s*1\b/', $salida);
        $this->assertMatchesRegularExpression('/invalidas_ficha\s*\|\s*3\b/', $salida);
        $this->assertMatchesRegularExpression('/invalidas_no_coincide\s*\|\s*1\b/', $salida);
        $this->assertStringNotContainsString('Zzx', $salida);

        [, $salida] = $this->correr(['--decisiones' => $ruta, '--apply' => true]);
        $marca = $this->marca($salida);
        $this->assertSame(['Socorro'], $this->alcance($this->f['homonimo1']), 'the id Marly chose gets the alcance');
        $this->assertSame([], $this->alcance($this->f['homonimo2']));
        $this->assertSame([], $this->alcance($this->f['inactiva']), 'inactive: refused');
        $this->assertSame([], $this->alcance($this->f['otrogrupo']), 'another campaign: refused');
        $this->assertSame([], $this->alcance($this->f['telefono'] ?? ''), 'a line that is not an ambiguous one of this Excel is not applied');
        $nueva = DB::table('lideres')->where('origen', 'excel_alcance')->where('nombre', 'Zzxe Distinto Nombre')->sole();
        $this->assertSame(['Socorro'], $this->alcance($nueva->id));
        $this->assertSame($marca, json_decode($nueva->origen_meta, true)['alcance_excel']['marca']);
        $this->assertSame(0, DB::table('lideres')->where('origen', 'excel_alcance')->where('nombre', 'Zzxj Albarracin')->count(), 'omitir: nothing');
        $log = DB::table('audit_logs')->where('action', 'ALCANCE_EXCEL')->where('entity_id', $this->f['homonimo1'])->sole();
        $this->assertNull($log->user_id);

        // Idempotent: the same decisions again change nothing (the new ficha is found again, not duplicated).
        $despues = $this->foto();
        $this->correr(['--decisiones' => $ruta, '--apply' => true]);
        $this->assertSame($despues, $this->foto());

        // And the same revert undoes them.
        Artisan::call('alcance:importar-excel', ['--campaign' => Campaign::DEFAULT_ID, '--revert' => $marca, '--apply' => true]);
        $this->assertSame([], $this->alcance($this->f['homonimo1']));
        $this->assertSame(0, DB::table('lideres')->where('nombre', 'Zzxe Distinto Nombre')->count());
    }

    public function test_the_decisions_file_reads_what_excel_saves(): void
    {
        $importador = app(ImportadorAlcanceExcel::class);
        $esperado = ['12' => ['ZZXÑ NOMBRE UNO', 'omitir', 'Socorro; Oiba'], '13,40' => ['ZZXA NOMBRE DOS', 'nueva', '']];
        $comas = "fila_excel,nombre_excel,decision,municipios\n12,ZZXÑ NOMBRE UNO,omitir,\"Socorro; Oiba\"\n\"13,40\",\"ZZXA NOMBRE DOS\",nueva,\n";
        $puntoYComa = "fila_excel;nombre_excel;decision;municipios\r\n12;ZZXÑ NOMBRE UNO;omitir;\"Socorro; Oiba\"\r\n\"13,40\";\"ZZXA\nNOMBRE DOS\";nueva;\r\n";
        $variantes = [
            'comas utf8' => $comas,
            'bom y comas' => "\xEF\xBB\xBF".$comas,
            'punto y coma con bom' => "\xEF\xBB\xBF".str_replace("ZZXA\nNOMBRE DOS", 'ZZXA NOMBRE DOS', $puntoYComa),
            'windows-1252' => mb_convert_encoding(str_replace("ZZXA\nNOMBRE DOS", 'ZZXA NOMBRE DOS', $puntoYComa), 'Windows-1252', 'UTF-8'),
        ];
        foreach ($variantes as $nombre => $contenido) {
            file_put_contents($this->dir.DIRECTORY_SEPARATOR.'d.csv', $contenido);
            $this->assertSame($esperado, $importador->leerDecisiones($this->dir.DIRECTORY_SEPARATOR.'d.csv'), $nombre);
        }

        // A line break inside quotes stays inside its cell.
        file_put_contents($this->dir.DIRECTORY_SEPARATOR.'d.csv', $puntoYComa);
        $leido = $importador->leerDecisiones($this->dir.DIRECTORY_SEPARATOR.'d.csv');
        $this->assertSame("ZZXA\nNOMBRE DOS", $leido['13,40'][0]);
        $this->assertSame('nueva', $leido['13,40'][1]);

        // The «municipios» column is optional.
        file_put_contents($this->dir.DIRECTORY_SEPARATOR.'d.csv', "fila_excel,nombre_excel,decision\n12,ZZXA UNO,omitir\n");
        $this->assertSame(['12' => ['ZZXA UNO', 'omitir', '']], $importador->leerDecisiones($this->dir.DIRECTORY_SEPARATOR.'d.csv'));
    }

    // A decisions CSV in the simple format: fila_excel, nombre_excel, decision, municipios.
    private function decisionesConMunicipios(array $filas): string
    {
        $ruta = $this->dir.DIRECTORY_SEPARATOR.'decisiones_municipios.csv';
        $f = fopen($ruta, 'w');
        fputcsv($f, ['fila_excel', 'nombre_excel', 'decision', 'municipios']);
        foreach ($filas as $nombre => [$decision, $municipios]) {
            fputcsv($f, [$this->filaRevisar($nombre)[0], $nombre, $decision, $municipios]);
        }
        fclose($f);

        return $ruta;
    }

    public function test_a_decision_can_give_the_person_alcance_in_several_municipios(): void
    {
        $this->correr();
        $ruta = $this->decisionesConMunicipios([
            // Several municipios (without accents); Bucaramanga is the origin of the ficha; «Narnia» is not a municipio.
            'ZZXC LOPEZ' => [$this->f['homonimo1'], 'Socorro; Suaita; Contratacion; Bucaramanga; Narnia'],
            // A new ficha with alcance in every municipio of the list (a comma-separated list).
            'ZZXE DISTINTO NOMBRE' => ['nueva', 'Guadalupe, Socorro'],
            // Only unknown names: the Excel row's municipio is NOT used; nothing is applied.
            'ZZXJ ALBARRACIN' => [$this->f['parecida'], 'Narnia'],
            // Empty: the municipio of the Excel row (Socorro), as before.
            'ZZXP LOPEZ' => [$this->f['dos_palabras'], ''],
        ]);

        $antes = $this->foto();
        [, $salida] = $this->correr(['--decisiones' => $ruta]);
        $this->assertSame($antes, $this->foto(), 'a dry run writes nothing');
        foreach (['a_ficha' => 2, 'nueva' => 1, 'municipios_invalidos' => 2, 'sin_municipios_validos' => 1, 'alcances_por_agregar' => 6, 'ya_viven_alli' => 1] as $concepto => $n) {
            $this->assertMatchesRegularExpression('/'.$concepto.'\s*\|\s*'.$n.'\b/', $salida, $concepto);
        }
        $this->assertStringNotContainsString('Zzx', $salida);

        [, $salida] = $this->correr(['--decisiones' => $ruta, '--apply' => true]);
        $marca = $this->marca($salida);
        $this->assertSame(['Contratación', 'Socorro', 'Suaita'], $this->alcance($this->f['homonimo1']), 'every municipio of the list but its origin');
        $this->assertSame(['Socorro'], $this->alcance($this->f['dos_palabras']), 'empty list: the row\'s municipio');
        $this->assertSame([], $this->alcance($this->f['parecida']));
        $nueva = DB::table('lideres')->where('origen', 'excel_alcance')->where('nombre', 'Zzxe Distinto Nombre')->sole();
        $this->assertSame(['Guadalupe', 'Socorro'], $this->alcance($nueva->id));
        $this->assertMatchesRegularExpression('/alcances_agregados\s*\|\s*6\b/', $salida);

        // One audit row per ficha, with the ids of the municipios (no personal data).
        $log = DB::table('audit_logs')->where('action', 'ALCANCE_EXCEL')->where('entity_id', $this->f['homonimo1'])->sole();
        $this->assertCount(3, json_decode($log->metadata, true)['agregadas']);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'ALCANCE_EXCEL')->where('entity_id', $nueva->id)->count());

        // Idempotent.
        $despues = $this->foto();
        $this->correr(['--decisiones' => $ruta, '--apply' => true]);
        $this->assertSame($despues, $this->foto());

        // Same revert.
        Artisan::call('alcance:importar-excel', ['--campaign' => Campaign::DEFAULT_ID, '--revert' => $marca, '--apply' => true]);
        $this->assertSame([], $this->alcance($this->f['homonimo1']));
        $this->assertSame([], $this->alcance($this->f['dos_palabras']));
        $this->assertSame(0, DB::table('lideres')->where('nombre', 'Zzxe Distinto Nombre')->count());
    }

    public function test_the_municipios_of_a_decision_keep_every_previous_validation(): void
    {
        $this->correr();
        $ruta = $this->decisionesConMunicipios([
            'ZZXC LOPEZ' => [$this->f['inactiva'], 'Socorro; Suaita'],
            'ZZXO LOPEZ RUIZ' => [$this->f['otrogrupo'], 'Socorro'],
            'ZZXP LOPEZ' => ['no-es-un-id', 'Socorro'],
        ]);
        $lineas = file($ruta, FILE_IGNORE_NEW_LINES);
        file_put_contents($ruta, implode("\n", $lineas)."\n999,ZZXQQ NO ESTA,".$this->f['telefono'].",Socorro\n");

        [, $salida] = $this->correr(['--decisiones' => $ruta, '--apply' => true]);

        $this->assertMatchesRegularExpression('/invalidas_ficha\s*\|\s*3\b/', $salida);
        $this->assertMatchesRegularExpression('/invalidas_no_coincide\s*\|\s*1\b/', $salida);
        $this->assertSame([], $this->alcance($this->f['inactiva']));
        $this->assertSame([], $this->alcance($this->f['otrogrupo']));
        $this->assertSame([], $this->alcance($this->f['telefono']));
    }

    public function test_the_decisions_file_needs_its_columns(): void
    {
        file_put_contents($this->dir.DIRECTORY_SEPARATOR.'malo.csv', "a,b\n1,2\n");

        [$codigo, $salida] = $this->correr(['--decisiones' => $this->dir.DIRECTORY_SEPARATOR.'malo.csv']);

        $this->assertSame(1, $codigo);
        $this->assertStringContainsString('fila_excel', $salida);
        $this->assertSame(1, $this->correr(['--decisiones' => $this->dir.DIRECTORY_SEPARATOR.'no-existe.csv'])[0]);
    }

    public function test_the_text_helpers(): void
    {
        $this->assertSame('CONTRATACION', TextoExcel::municipio(self::MOJIBAKE));
        $this->assertSame('CONTRATACION', TextoExcel::municipio('Contratación'));
        $this->assertSame('EL GUACAMAYO', TextoExcel::municipio(' el  Guacamayo '));
        $this->assertSame(TextoExcel::clave('María de los Ángeles PEÑA'), TextoExcel::clave('PENA Maria Angeles'));
        $this->assertSame(['3009990001', '6001234'], TextoExcel::telefonos('3009990001 - 6001234'));
        $this->assertSame(['3009990001'], TextoExcel::telefonos('300 999 0001'));
        $this->assertSame(['3009990001', '3124455667'], TextoExcel::telefonos('3009990001 3124455667'));
        $this->assertSame(['3009990001'], TextoExcel::telefonos('+57 300 9990001'));
        $this->assertSame(['3009990001', '3001234567'], TextoExcel::telefonos('3009990001-3001234567'));
        $this->assertSame(['3009990001'], TextoExcel::telefonos('300-999-0001'));
        $this->assertSame([], TextoExcel::telefonos('300888000000'));
        $this->assertTrue(TextoExcel::leerContacto('300888000000')['ilegible']);
        $this->assertTrue(TextoExcel::leerContacto('3.00999E+9')['ilegible']);
        $this->assertTrue(TextoExcel::leerContacto('3009990001.5')['ilegible']);
        $this->assertFalse(TextoExcel::leerContacto('3.009.990.001')['ilegible']);
        $this->assertFalse(TextoExcel::leerContacto('no tiene')['ilegible'], 'text without digits is no phone, not a damaged one');
        $this->assertFalse(TextoExcel::leerContacto('')['ilegible']);
        foreach (['Ana Perez (esposa)', 'Ana Perez - Socorro', 'Luis y esposa', 'ESPOSA Luis', 'Ana: Perez', 'Ana/Luis', 'Ana; Luis'] as $libre) {
            $this->assertTrue(TextoExcel::nombreLibre($libre), $libre);
        }
        $this->assertFalse(TextoExcel::nombreLibre('EDWIN ALBEIRO LOPEZ DE LA TORRE'));
        $this->assertFalse(TextoExcel::nombreLibre('MARIA DE LOS ANGELES PEREZ GOMEZ'));
        $this->assertTrue(TextoExcel::diferenciaDePersona('LOPEZ PEREZ RUIZ', 'JR LOPEZ PEREZ RUIZ'));
        $this->assertTrue(TextoExcel::diferenciaDePersona('LOPEZ PEREZ RUIZ', 'LOPEZ PEREZ RUIZ AL'), 'one short word more');
        $this->assertFalse(TextoExcel::diferenciaDePersona('LOPEZ PEREZ RUIZ', 'LOPEZ PEREZ GOMEZ ARIAS'));
        $this->assertFalse(TextoExcel::diferenciaDePersona('LOPEZ PEREZ RUIZ', 'LOPEZ PEREZ RUIZ'));
        $this->assertSame([], TextoExcel::telefonos('no tiene'));
        $this->assertGreaterThanOrEqual(0.5, TextoExcel::similitud(TextoExcel::clave('Juan Perez'), TextoExcel::clave('Juan Perezz')));
        $this->assertLessThan(0.5, TextoExcel::similitud(TextoExcel::clave('Juan Perez'), TextoExcel::clave('Maria Lopez')));
    }
}
