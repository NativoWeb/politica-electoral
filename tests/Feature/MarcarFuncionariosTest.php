<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\Role;
use App\Models\User;
use App\Services\Alcance\TextoExcel;
use App\Services\Funcionarios\MarcadorFuncionarios;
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

// votantes:marcar-funcionarios on SQLite with a SYNTHETIC Excel (names «Zzf…», cédulas 9000000xx, phones 30012300xx): never real data.
class MarcarFuncionariosTest extends TestCase
{
    use WithCampaignColumns;

    private const CAMPANA_Y = '9d111111-1111-4111-8111-111111111111';

    private string $dir;

    private string $excel;

    private string $socorro;

    private array $f = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->createSchema();
        Schema::table('lideres', function (Blueprint $t) {
            $t->string('origen', 20)->nullable();
            $t->json('origen_meta')->nullable();
            $t->json('migracion_flags')->nullable();
            $t->boolean('es_lider')->default(false);
        });
        $this->addCampaignColumns();
        $santander = $this->unidad('department', 'Santander');
        $prov = $this->unidad('province', 'Comunera', $santander);
        $this->socorro = $this->unidad('municipality', 'Socorro', $prov);
        DB::table('campaigns')->insert(['id' => self::CAMPANA_Y, 'name' => 'Independiente', 'slug' => 'independiente', 'parent_id' => null, 've_resultados_electorales' => false, 'whatsapp_enabled' => false]);

        $this->f['a'] = $this->ficha('Zzfa Uno Prueba', '900000001');
        $this->f['b'] = $this->ficha('Zzfb Dos Prueba', '900000002');
        $this->f['c'] = $this->ficha('Zzfc Tres Prueba', null, '3001230003');
        $this->f['d'] = $this->ficha('Zzfd Cuatro Prueba', null, '3001230004');
        $this->f['e'] = $this->ficha('Zzfe Cinco Prueba');
        $this->f['f1'] = $this->ficha('Zzff Seis Prueba', null, '3001230006');
        $this->f['f2'] = $this->ficha('Zzff Seis Prueba', null, '3001230066');
        $this->f['g'] = $this->ficha('Zzfg Siete Prueba', '900000007', null, ['funcionario' => true]);
        $this->f['h'] = $this->ficha('Zzfh Ocho Prueba', '900000008', null, ['exfuncionario' => true]);
        $this->f['i'] = $this->ficha('Zzfi Nueve Prueba', '900000009', null, ['is_active' => false]);
        $this->f['j'] = $this->ficha('Zzfj Diez Prueba', '900000010', null, ['fallecido' => true]);
        $this->f['k'] = $this->ficha('Zzfk Otra Campana', '900000011', null, [], self::CAMPANA_Y);
        $this->f['m'] = $this->ficha('Zzfm Doce Prueba', '900000013', '3001230013');
        $this->f['o'] = $this->ficha('Zzfo Trece Prueba', null, '3001230015');
        $this->f['q'] = $this->ficha('Zzfq Peña Prueba', null, '3001230016');
        $this->f['x'] = $this->ficha('Zzfx Albarracin Mantilla');

        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'func_'.Str::random(8);
        mkdir($this->dir);
        $this->excel = $this->dir.DIRECTORY_SEPARATOR.'funcionarios.xlsx';
        $this->escribirExcel([
            ['cedula' => '900.000.001', 'nombre' => 'ZZFA UNO PRUEBA'],
            ['cedula' => 900000002.0, 'nombre' => 'ZZFB DOS PRUEBA', 'contacto' => '3001230002'],
            ['cedula' => '900000002', 'nombre' => 'ZZFB DOS PRUEBA'],
            ['nombre' => 'ZZFC TRES PRUEBA', 'contacto' => '300 123 0003'],
            ['nombre' => 'ZZFD CUATRO PRUEBA', 'contacto' => '3009990004'],
            ['nombre' => 'ZZFE CINCO PRUEBA'],
            ['nombre' => 'ZZFF SEIS PRUEBA', 'contacto' => '3001230006'],
            ['cedula' => '900000007', 'nombre' => 'ZZFG SIETE PRUEBA'],
            ['cedula' => '900000008', 'nombre' => 'ZZFH OCHO PRUEBA'],
            ['cedula' => '900000009', 'nombre' => 'ZZFI NUEVE PRUEBA'],
            ['cedula' => '900000010', 'nombre' => 'ZZFJ DIEZ PRUEBA'],
            ['cedula' => '900000011', 'nombre' => 'ZZFK OTRA CAMPANA'],
            ['cedula' => '900000098', 'nombre' => 'ZZFM DOCE PRUEBA', 'contacto' => '3001230013'],
            ['nombre' => 'ZZFN NADIE'],
            ['nombre' => 'ZZFP OTRO NOMBRE', 'contacto' => '3001230015'],
            ['nombre' => "ZZFQ PE\u{00C3}\u{2018}A PRUEBA", 'contacto' => '3001230016'],
            ['nombre' => '=ZZFR FORMULA'],
            ['cedula' => '900000020', 'nombre' => 'ZZFS  NUEVA   CON CEDULA', 'contacto' => '3001230020 - 6600177', 'perfil' => 'FISIOTERAPEUTA', 'entidad' => 'ESE ZZF',
                'programa' => 'PROG UNO', 'municipio_laboral' => 'Socorro', 'municipio' => 'SOCORRO', 'provincia' => 'OTRA PROVINCIA', 'barrio' => ' Centro ', 'direccion' => 'CALLE 1 # 2-3'],
            ['nombre' => 'ZZFT NUEVA SIN CEDULA', 'contacto' => '3001230021', 'municipio' => 'Narnia', 'provincia' => 'COMUNERA'],
            ['cedula' => '123', 'nombre' => 'ZZFU CEDULA CORTA'],
            ['cedula' => '900000030', 'nombre' => 'ZZFV PRIMERA'],
            ['cedula' => '900000030', 'nombre' => 'ZZFW OTRA'],
            ['nombre' => 'ZZFX ALBARRACIN'],
            ['nombre' => 'ZZFY CON CARGO', 'perfil' => 'Líder'],
        ]);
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

    private function ficha(string $nombre, ?string $cedula = null, ?string $telefono = null, array $extra = [], string $campaign = Campaign::DEFAULT_ID): string
    {
        $id = (string) Str::uuid();
        DB::table('lideres')->insert(array_merge([
            'id' => $id, 'campaign_id' => $campaign, 'nombre' => $nombre, 'cedula' => $cedula, 'telefono' => $telefono, 'municipio' => 'Zzfmuni',
            'is_active' => true, 'nivel_confianza' => 'sin_llamar', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00',
        ], $extra));

        return $id;
    }

    private function unidad(string $type, string $name, ?string $parent = null): string
    {
        $id = (string) Str::uuid();
        DB::table('geographic_units')->insert(['id' => $id, 'type' => $type, 'canonical_name' => $name, 'parent_id' => $parent]);

        return $id;
    }

    // $filas: assoc rows (cedula, nombre, contacto, perfil, entidad, programa, municipio_laboral, municipio, provincia, barrio, direccion).
    private function escribirExcel(array $filas): void
    {
        $encabezados = ['CEDULA', 'NOMBRE', 'PERFIL', 'CONTACTO', 'PROVINCIA', 'MUNICIPIO POLITICO', 'BARRIO', 'DIRECCION', 'MUNICIPIO LABORAL', 'ENTIDAD', 'PROGRAMA', 'edad'];
        $claves = ['cedula', 'nombre', 'perfil', 'contacto', 'provincia', 'municipio', 'barrio', 'direccion', 'municipio_laboral', 'entidad', 'programa'];
        $libro = new Spreadsheet;
        $otra = $libro->getActiveSheet();
        $otra->setTitle('Retirados');
        $otra->fromArray([['CEDULA', 'NOMBRE'], ['900000011', 'ZZFZ OTRA HOJA']]);
        $hoja = $libro->createSheet();
        $hoja->setTitle('Activos');
        $hoja->fromArray([$encabezados], null, 'A1');
        foreach ($filas as $i => $fila) {
            foreach ($claves as $c => $clave) {
                $valor = $fila[$clave] ?? '';
                $celda = chr(65 + $c).($i + 2);
                is_string($valor) ? $hoja->setCellValueExplicit($celda, $valor, DataType::TYPE_STRING) : $hoja->setCellValue($celda, $valor);
            }
            $hoja->setCellValue('L'.($i + 2), 41);
        }
        (new Xlsx($libro))->save($this->excel);
    }

    private function correr(array $opciones = [], bool $conCampana = true): array
    {
        $args = array_merge(['archivo' => $this->excel, '--out' => $this->dir.DIRECTORY_SEPARATOR.'csv'], $conCampana ? ['--campaign' => Campaign::DEFAULT_ID] : [], $opciones);

        return [Artisan::call('votantes:marcar-funcionarios', $args), Artisan::output()];
    }

    private function es(string $clave): bool
    {
        return (bool) DB::table('lideres')->where('id', $this->f[$clave])->value('funcionario');
    }

    private function csv(string $nombre): array
    {
        $lineas = array_map('str_getcsv', file($this->dir.DIRECTORY_SEPARATOR.'csv'.DIRECTORY_SEPARATOR.$nombre, FILE_IGNORE_NEW_LINES));
        $lineas[0][0] = ltrim($lineas[0][0], "\xEF\xBB\xBF");

        return $lineas;
    }

    private function foto(): array
    {
        return [DB::table('lideres')->orderBy('id')->get()->all(), DB::table('audit_logs')->count()];
    }

    private function marca(string $salida): string
    {
        preg_match('/(funcionarios-excel-\d{8}-\d{6}-[a-z0-9]{4})/', $salida, $m);

        return $m[1];
    }

    public function test_the_default_is_a_dry_run_that_writes_nothing_and_prints_only_counts(): void
    {
        $antes = $this->foto();

        [$codigo, $salida] = $this->correr();

        $this->assertSame(0, $codigo);
        $this->assertEquals($antes, $this->foto());
        $this->assertStringContainsString('ENSAYO', $salida);
        foreach (['Zzf', 'ZZF', '9000000', '3001230'] as $dato) {
            $this->assertStringNotContainsString($dato, $salida, 'the console has only counts');
        }
        foreach ([
            'filas_excel' => 24, 'cedulas_distintas' => 10, 'confirmadas_cedula' => 6, 'confirmadas_nombre_telefono' => 3, 'ya_eran' => 1,
            'por_marcar' => 5, 'omitidas' => 3, 'dudosas' => 7, 'creadas' => 7, 'creadas_sin_municipio' => 6,
        ] as $concepto => $n) {
            $this->assertMatchesRegularExpression('/'.$concepto.'\s*\|\s*'.$n.'\b/', $salida, $concepto);
        }
    }

    public function test_the_reports_classify_every_case(): void
    {
        $this->correr();

        $confirmadas = collect($this->csv('confirmadas.csv'))->skip(1)->keyBy(2);
        $this->assertEqualsCanonicalizing([$this->f['a'], $this->f['b'], $this->f['c'], $this->f['f1'], $this->f['q'], $this->f['g']], $confirmadas->keys()->all());
        $this->assertSame('cedula', $confirmadas[$this->f['a']][1], 'a cédula with dots');
        $this->assertSame('cedula', $confirmadas[$this->f['b']][1], 'a numeric cédula (900000002.0), repeated in two rows: one person');
        $this->assertSame('nombre+teléfono', $confirmadas[$this->f['c']][1]);
        $this->assertSame('nombre+teléfono', $confirmadas[$this->f['f1']][1], 'two fichas with that name: the one that also has the phone');
        $this->assertSame('nombre+teléfono', $confirmadas[$this->f['q']][1], 'mojibake in the name is fixed');
        $this->assertSame('ya era funcionario', $confirmadas[$this->f['g']][3]);
        $this->assertSame('marcar funcionario', $confirmadas[$this->f['a']][3]);

        $omitidas = collect($this->csv('omitidas.csv'))->skip(1)->pluck(2, 1);
        $this->assertSame(['exfuncionario', 'inactiva', 'fallecida'], [$omitidas[$this->f['h']], $omitidas[$this->f['i']], $omitidas[$this->f['j']]]);

        $dudosas = collect($this->csv('dudosas.csv'))->skip(1);
        $razon = fn (string $nombre) => $dudosas->first(fn ($l) => $l[1] === $nombre)[4];
        $this->assertCount(7, $dudosas);
        $this->assertSame('mismo nombre con teléfono distinto o sin teléfono', $razon('ZZFD CUATRO PRUEBA'));
        $this->assertSame('mismo nombre con teléfono distinto o sin teléfono', $razon('ZZFE CINCO PRUEBA'));
        $this->assertSame('mismo nombre y teléfono pero otra cédula', $razon('ZZFM DOCE PRUEBA'));
        $this->assertSame('mismo teléfono con otro nombre', $razon('ZZFP OTRO NOMBRE'));
        $this->assertSame('nombre parecido sin teléfono ni cédula', $razon('ZZFX ALBARRACIN'));
        $this->assertSame('cédula en otra campaña', $razon('ZZFK OTRA CAMPANA'));
        $this->assertSame('misma cédula con otro nombre en el Excel', $razon('ZZFW OTRA'));
        $this->assertStringStartsWith($this->f['d'].' | Zzfd Cuatro Prueba | ', $dudosas->first(fn ($l) => $l[1] === 'ZZFD CUATRO PRUEBA')[5]);

        // What would be created, so it can be seen in the dry run.
        $nuevas = collect($this->csv('nuevas.csv'))->skip(1);
        $this->assertEqualsCanonicalizing(
            ['ZZFN NADIE', "'=ZZFR FORMULA", 'ZZFS NUEVA CON CEDULA', 'ZZFT NUEVA SIN CEDULA', 'ZZFU CEDULA CORTA', 'ZZFV PRIMERA', 'ZZFY CON CARGO'],
            $nuevas->pluck(1)->all(),
            'formulas are neutralized; the doubtful ones (similar name, cédula in another campaign, repeated cédula) are not here',
        );
        $this->assertSame(['900000020', 'Socorro'], [$nuevas->first(fn ($l) => $l[1] === 'ZZFS NUEVA CON CEDULA')[2], $nuevas->first(fn ($l) => $l[1] === 'ZZFS NUEVA CON CEDULA')[3]]);
        $this->assertSame('Sin municipio', $nuevas->first(fn ($l) => $l[1] === 'ZZFT NUEVA SIN CEDULA')[3]);
    }

    public function test_apply_marks_the_confirmed_active_ones_and_creates_only_who_is_nowhere(): void
    {
        $antes = DB::table('lideres')->get()->keyBy('id');
        $total = DB::table('lideres')->count();

        [, $salida] = $this->correr(['--apply' => true]);
        $marca = $this->marca($salida);

        foreach (['a', 'b', 'c', 'f1', 'q'] as $k) {
            $this->assertTrue($this->es($k), $k);
        }
        foreach (['d', 'e', 'f2', 'h', 'i', 'j', 'k', 'm', 'o', 'x'] as $k) {
            $this->assertEquals($antes[$this->f[$k]], DB::table('lideres')->where('id', $this->f[$k])->first(), "{$k} is untouched");
        }
        $this->assertSame($total + 7, DB::table('lideres')->count());
        $this->assertSame(0, DB::table('lideres')->where('nombre', 'like', 'ZZFW%')->count(), 'a doubtful one is never created');
        $this->assertSame(0, DB::table('lideres')->where('nombre', 'like', 'ZZFK%')->where('campaign_id', Campaign::DEFAULT_ID)->count(), 'nor one whose cédula is in another campaign');
        $this->assertSame(12, DB::table('audit_logs')->where('action', 'FUNCIONARIOS_EXCEL')->count(), '5 marked + 7 created; the one that already was funcionario leaves none');

        $log = DB::table('audit_logs')->where('action', 'FUNCIONARIOS_EXCEL')->where('entity_id', $this->f['a'])->sole();
        $this->assertNull($log->user_id);
        $this->assertSame(['funcionario' => false], json_decode($log->before_state, true));
        $this->assertSame(['funcionario' => true], json_decode($log->after_state, true));
        $this->assertSame($marca, json_decode($log->metadata, true)['marca']);
        $this->assertStringNotContainsString('Zzfa', $log->metadata.$log->before_state.$log->after_state);
    }

    public function test_a_new_ficha_has_the_data_of_the_row_normalized_and_the_profile_is_not_a_cargo(): void
    {
        [, $salida] = $this->correr(['--apply' => true]);

        $n = DB::table('lideres')->where('nombre', 'ZZFS NUEVA CON CEDULA')->sole();
        $this->assertSame(Campaign::DEFAULT_ID, $n->campaign_id);
        $this->assertSame('900000020', $n->cedula);
        $this->assertSame('3001230020', $n->telefono);
        $this->assertSame(['6600177'], DB::table('lider_contactos')->where('lider_id', $n->id)->pluck('valor')->all());
        $this->assertSame('Socorro', $n->municipio);
        $this->assertSame($this->socorro, $n->geographic_unit_id);
        $this->assertSame('Comunera', $n->provincia, 'the province comes from the municipio, not from the PROVINCIA column');
        $this->assertSame('Centro', $n->barrio);
        $this->assertSame('CALLE 1 # 2-3', $n->direccion);
        $this->assertNull($n->cargo, 'FISIOTERAPEUTA is a trade, not a cargo');
        $this->assertSame('Funcionario 2.º semestre 2026 · Perfil: FISIOTERAPEUTA · Entidad: ESE ZZF · Programa: PROG UNO · Municipio laboral: Socorro', $n->observacion);
        $this->assertTrue((bool) $n->funcionario);
        $this->assertTrue((bool) $n->is_active);
        $this->assertFalse((bool) $n->es_lider);
        $this->assertSame('directorio', $n->tipo);
        $this->assertSame('excel_funcionarios', $n->origen);
        $meta = json_decode($n->origen_meta, true)['funcionarios_excel'];
        $this->assertSame([$this->marca($salida), 'funcionarios.xlsx', [19]], [$meta['marca'], $meta['archivo'], $meta['filas']]);
        $this->assertNull($n->migracion_flags);
        $this->assertStringNotContainsString('41', (string) $n->observacion, 'the age is not stored');

        // No municipio recognized: the ficha is «Sin municipio»; the Excel's province text stays; a short cédula is none.
        $t = DB::table('lideres')->where('nombre', 'ZZFT NUEVA SIN CEDULA')->sole();
        $this->assertSame('', $t->municipio);
        $this->assertNull($t->geographic_unit_id);
        $this->assertSame(['sin_municipio' => true], json_decode($t->migracion_flags, true));
        $this->assertSame('COMUNERA', $t->provincia);
        $this->assertNull(DB::table('lideres')->where('nombre', 'ZZFU CEDULA CORTA')->value('cedula'));
        $this->assertSame('Funcionario 2.º semestre 2026', $t->observacion);
        // A cargo only when the catalog knows the text.
        $this->assertSame('Líder', DB::table('lideres')->where('nombre', 'ZZFY CON CARGO')->value('cargo'));
        // The repeated cédula with another name: the first row is the ficha.
        $this->assertSame(1, DB::table('lideres')->where('cedula', '900000030')->count());
        $this->assertSame('ZZFV PRIMERA', DB::table('lideres')->where('cedula', '900000030')->value('nombre'));
    }

    public function test_it_is_idempotent_and_never_duplicates_what_it_created(): void
    {
        $this->correr(['--apply' => true]);
        $primera = $this->foto();

        [, $salida] = $this->correr(['--apply' => true]);

        $this->assertEquals($primera, $this->foto());
        $this->assertMatchesRegularExpression('/por_marcar\s*\|\s*0\b/', $salida);
        $this->assertMatchesRegularExpression('/marcadas\s*\|\s*0\b/', $salida);
        $this->assertMatchesRegularExpression('/creadas\s*\|\s*0\b/', $salida, 'the ficha it created is found again, not created twice');
    }

    public function test_the_campaign_is_required_and_the_reports_never_go_to_public(): void
    {
        $antes = $this->foto();
        [$codigo, $salida] = $this->correr(['--apply' => true], false);
        $this->assertSame(1, $codigo);
        $this->assertStringContainsString('--campaign', $salida);
        $this->assertSame(1, Artisan::call('votantes:marcar-funcionarios', ['archivo' => $this->excel, '--campaign' => 'no-existe', '--apply' => true]));
        foreach ([public_path('f'), 'public/x', 'storage/app/private/../../public/x', 'reportes'] as $out) {
            $this->assertSame(1, Artisan::call('votantes:marcar-funcionarios', ['archivo' => $this->excel, '--campaign' => Campaign::DEFAULT_ID, '--out' => $out, '--apply' => true]), $out);
        }
        $this->assertSame(1, Artisan::call('votantes:marcar-funcionarios', ['archivo' => $this->dir.'/no-existe.xlsx', '--campaign' => Campaign::DEFAULT_ID, '--out' => $this->dir]));
        $this->assertSame(1, Artisan::call('votantes:marcar-funcionarios', ['archivo' => $this->excel, '--campaign' => Campaign::DEFAULT_ID, '--hoja' => 'NoExiste', '--out' => $this->dir]));
        $this->assertEquals($antes, $this->foto());
    }

    public function test_another_campaign_is_searched_and_filled_only_in_its_own_fichas(): void
    {
        $enCd = DB::table('lideres')->where('campaign_id', Campaign::DEFAULT_ID)->get()->keyBy('id');

        [, $salida] = $this->correr(['--campaign' => 'independiente', '--apply' => true]);

        $this->assertTrue($this->es('k'), 'its own ficha, by its cédula');
        $this->assertFalse($this->es('a'));
        foreach ($enCd as $id => $antes) {
            $this->assertEquals($antes, DB::table('lideres')->where('id', $id)->first(), 'nothing of the other campaign changes');
        }
        $this->assertSame(0, DB::table('lideres')->where('campaign_id', Campaign::DEFAULT_ID)->where('origen', 'excel_funcionarios')->count());
        $this->assertGreaterThan(0, DB::table('lideres')->where('campaign_id', self::CAMPANA_Y)->where('origen', 'excel_funcionarios')->count());
        // The cédulas that exist in the default campaign are doubts here (the cédula is unique), never new fichas.
        $this->assertSame(0, DB::table('lideres')->where('campaign_id', self::CAMPANA_Y)->where('cedula', '900000001')->count());
        $this->assertMatchesRegularExpression('/confirmadas_cedula\s*\|\s*1\b/', $salida);
    }

    public function test_revert_unmarks_and_deletes_only_what_the_load_did_and_nobody_touched_since(): void
    {
        [, $salida] = $this->correr(['--apply' => true]);
        $marca = $this->marca($salida);
        // Somebody saved an existing ficha and a created one afterwards: both stay.
        DB::table('lideres')->where('id', $this->f['b'])->update(['telefono' => '3001239999', 'updated_at' => now()->addDay()]);
        $editada = DB::table('lideres')->where('nombre', 'ZZFS NUEVA CON CEDULA')->value('id');
        DB::table('lideres')->where('id', $editada)->update(['barrio' => 'Otro', 'updated_at' => now()->addDay()]);
        $conReferidos = DB::table('lideres')->where('nombre', 'ZZFV PRIMERA')->first();
        $this->ficha('Zzfz Referido', null, null, ['referente_documento' => $conReferidos->cedula]);

        [, $ensayo] = $this->correr(['--revert' => $marca]);
        $this->assertStringContainsString('ENSAYO', $ensayo);
        $this->assertTrue($this->es('a'), 'without --apply it only counts');
        Artisan::call('votantes:marcar-funcionarios', ['--campaign' => 'independiente', '--revert' => $marca, '--apply' => true]);
        $this->assertTrue($this->es('a'), 'another campaign cannot revert it');

        [, $salida] = $this->correr(['--revert' => $marca, '--apply' => true]);

        foreach (['a', 'c', 'f1', 'q'] as $k) {
            $this->assertFalse($this->es($k), $k);
        }
        $this->assertTrue($this->es('b'), 'saved after the load: kept');
        $this->assertTrue($this->es('g'), 'it already was funcionario before the load: never touched');
        $this->assertMatchesRegularExpression('/revertidas\s*\|\s*4\b/', $salida);
        $this->assertMatchesRegularExpression('/tocadas_despues_conservadas\s*\|\s*1\b/', $salida);
        $this->assertMatchesRegularExpression('/creadas_borradas\s*\|\s*5\b/', $salida);
        $this->assertMatchesRegularExpression('/creadas_conservadas\s*\|\s*2\b/', $salida);
        $this->assertNotNull(DB::table('lideres')->where('id', $editada)->first(), 'edited: kept');
        $this->assertNotNull(DB::table('lideres')->where('id', $conReferidos->id)->first(), 'with referidos: kept');
        $this->assertSame(0, DB::table('lideres')->where('nombre', 'ZZFN NADIE')->count());
    }

    public function test_a_new_ficha_without_cedula_or_municipio_does_not_break_the_screens(): void
    {
        $this->correr(['--apply' => true]);
        $admin = User::create(['name' => 'admin', 'email' => 'admin@test.local', 'password' => 'secret123',
            'role_id' => Role::create(['code' => 'R03_ADMIN_DATOS', 'name' => 'Admin datos', 'level' => 5])->id, 'permissions' => ['view.votantes', 'view.mapa', 'write.data', 'view.reportes', 'export.datos_personales']]);
        $sin = DB::table('lideres')->where('nombre', 'ZZFN NADIE')->value('id');

        $this->actingAs($admin)->getJson("/votantes/{$sin}")->assertOk()->assertJsonPath('data.funcionario', true)->assertJsonPath('data.municipio', '');
        $this->actingAs($admin)->getJson("/mapa-politico/persona/{$sin}")->assertOk();
        $this->actingAs($admin)->get('/votantes?funcionario=1')->assertOk();
        $this->actingAs($admin)->postJson('/reportes/personas/conteo', ['spec' => ['v' => 1, 'fuente' => 'personas', 'filtros' => ['marcas' => ['funcionario']], 'columnas' => ['nombre', 'municipio'], 'orden' => [], 'busqueda' => '']])
            ->assertOk()->assertJsonPath('total', 13);
    }

    // A second Excel with only these rows, for the cases that need their own fichas.
    private function soloEstasFilas(array $filas): void
    {
        $this->escribirExcel($filas);
    }

    private function dudosa(string $nombre): ?array
    {
        return collect($this->csv('dudosas.csv'))->skip(1)->first(fn ($l) => $l[1] === $nombre);
    }

    public function test_a_cedula_of_one_ficha_does_not_mark_it_when_the_name_is_another_person(): void
    {
        $uno = $this->ficha('Zzqa Uno Perez', '900000040');
        $dos = $this->ficha('Zzqb Dos Gomez', '900000041', null, [], Campaign::DEFAULT_ID);
        $this->soloEstasFilas([
            ['cedula' => '900000040', 'nombre' => 'ZZQX TOTALMENTE OTRA PERSONA'],
            ['cedula' => '900000041', 'nombre' => 'ZZQB DOS'],
        ]);

        $this->correr(['--apply' => true]);

        $this->assertFalse((bool) DB::table('lideres')->where('id', $uno)->value('funcionario'), 'the cédula matches but the name is another person');
        $fila = $this->dudosa('ZZQX TOTALMENTE OTRA PERSONA');
        $this->assertSame('cédula coincide, nombre distinto', $fila[4]);
        $this->assertStringStartsWith($uno.' | Zzqa Uno Perez | 900000040 | Zzfmuni', $fila[5], 'the doubt shows the ficha: id, name, cédula, municipio');
        // A name that is inside the other (a surname missing) is the same person.
        $this->assertTrue((bool) DB::table('lideres')->where('id', $dos)->value('funcionario'));
        $confirmadas = collect($this->csv('confirmadas.csv'));
        $this->assertSame(['nombre_ficha', 'municipio_ficha'], array_slice($confirmadas[0], -2));
        $this->assertSame(['Zzqb Dos Gomez', 'Zzfmuni'], array_slice($confirmadas[1], -2), 'the report shows the ficha so it can be reviewed');
    }

    public function test_the_name_compatibility_rule(): void
    {
        $clave = fn (string $n) => TextoExcel::clave($n);
        $this->assertTrue(MarcadorFuncionarios::nombreCompatible($clave('Ana Maria Perez'), $clave('Perez Ana Maria Gomez')));
        $this->assertTrue(MarcadorFuncionarios::nombreCompatible($clave('Ana Perez Gomez'), $clave('Ana Peres Gomez')), 'a typo with the other words in common');
        $this->assertFalse(MarcadorFuncionarios::nombreCompatible($clave('Ana Perez'), $clave('Luis Gomez')), 'no word in common');
        $this->assertFalse(MarcadorFuncionarios::nombreCompatible($clave('Ana Maria Rojas Diaz'), $clave('Ana Luisa Soto Vega Mora')), 'one word in common and a low similarity');
    }

    public function test_a_document_with_letters_or_a_wrong_length_is_not_a_cedula(): void
    {
        $this->assertSame('', MarcadorFuncionarios::cedulaDigitos('PE1234567'));
        $this->assertSame('', MarcadorFuncionarios::cedulaDigitos('AB 123456'));
        $this->assertSame('', MarcadorFuncionarios::cedulaDigitos('123456789012'));
        $this->assertSame('', MarcadorFuncionarios::cedulaDigitos('1234'));
        $this->assertSame('12345678901', MarcadorFuncionarios::cedulaDigitos('12345678901'));

        // A passport does not cross by «cédula» nor is it stored as one: the row goes on by name and phone.
        $f = $this->ficha('Zzqc Pasaporte Prueba', null, '3001230070');
        $this->soloEstasFilas([['cedula' => 'PE1234567', 'nombre' => 'ZZQC PASAPORTE PRUEBA', 'contacto' => '3001230070'], ['cedula' => '123456789012', 'nombre' => 'ZZQD LARGA PRUEBA']]);
        $this->correr(['--apply' => true]);
        $this->assertTrue((bool) DB::table('lideres')->where('id', $f)->value('funcionario'));
        $creada = DB::table('lideres')->where('nombre', 'ZZQD LARGA PRUEBA')->sole();
        $this->assertNull($creada->cedula, 'an invalid document is not saved as a cédula');
    }

    public function test_the_same_person_twice_in_the_excel_is_created_once(): void
    {
        $this->soloEstasFilas([
            ['nombre' => 'ZZQD REPETIDA UNO'],
            ['cedula' => '900000050', 'nombre' => 'ZZQD REPETIDA UNO', 'contacto' => '3001230071'],
            ['nombre' => 'ZZQE TELEFONO UNO MAS', 'contacto' => '3001230072'],
            ['nombre' => 'ZZQE TELEFONO UNO', 'contacto' => '3001230072'],
        ]);

        [, $salida] = $this->correr(['--apply' => true]);

        $this->assertSame(1, DB::table('lideres')->where('nombre', 'ZZQD REPETIDA UNO')->count());
        $this->assertSame('900000050', DB::table('lideres')->where('nombre', 'ZZQD REPETIDA UNO')->value('cedula'), 'the row WITH cédula is the one created');
        $this->assertSame(1, DB::table('lideres')->where('nombre', 'like', 'ZZQE TELEFONO%')->count(), 'the same phone with compatible names: one person');
        $this->assertMatchesRegularExpression('/creadas\s*\|\s*2\b/', $salida);
        $repetidas = collect($this->csv('dudosas.csv'))->skip(1)->where(4, 'misma persona repetida en el Excel');
        $this->assertCount(2, $repetidas);
    }

    public function test_a_typo_of_a_two_word_name_is_a_doubt_not_a_new_ficha(): void
    {
        $existente = $this->ficha('Zzqp Perez');
        $this->soloEstasFilas([['nombre' => 'ZZQP PERES']]);

        $this->correr(['--apply' => true]);

        $this->assertSame(0, DB::table('lideres')->where('nombre', 'ZZQP PERES')->count());
        $this->assertSame('nombre parecido sin teléfono ni cédula', $this->dudosa('ZZQP PERES')[4]);
        $this->assertStringStartsWith($existente, $this->dudosa('ZZQP PERES')[5]);
    }

    public function test_names_that_are_not_a_person_are_never_created(): void
    {
        $malos = ['VACANTE', 'N/A', 'ZZQW HIJO DE ZZQC', 'ZZQSOLO', "ZZQ MALO \u{FFFD}", 'SIN NOMBRE', 'NO APLICA', 'TBD', 'ZZQ UNO 2'];
        $this->soloEstasFilas([...array_map(fn ($n) => ['nombre' => $n], $malos), ['nombre' => 'ZZQV BUENO PRUEBA']]);
        $total = DB::table('lideres')->count();

        $this->correr(['--apply' => true]);

        $this->assertSame($total + 1, DB::table('lideres')->count(), 'only the good name is created');
        foreach ($malos as $malo) {
            $this->assertSame('nombre no válido para crear', $this->dudosa($malo)[4], $malo);
        }
        $this->assertTrue(MarcadorFuncionarios::nombreValidoParaCrear('Ana Maria Perez'));
        $this->assertFalse(MarcadorFuncionarios::nombreValidoParaCrear('Perez'));
    }

    public function test_new_fichas_show_the_most_alike_existing_one_in_the_report(): void
    {
        $existente = $this->ficha('Zzqh Mora Luna Vega');
        $this->soloEstasFilas([['nombre' => 'ZZQH LUNA DIAZ']]);

        $this->correr();

        $fila = collect($this->csv('nuevas.csv'))->skip(1)->first();
        $this->assertSame(['fila_excel', 'nombre', 'cedula', 'municipio', 'similar_a'], $this->csv('nuevas.csv')[0]);
        $this->assertSame($existente.' | Zzqh Mora Luna Vega', $fila[4], 'alike enough to look at (0.3), not enough to be a doubt');
    }

    public function test_the_origin_value_fits_the_column(): void
    {
        $this->assertLessThanOrEqual(20, strlen(MarcadorFuncionarios::ORIGEN), 'lideres.origen is varchar(20)');
    }

    public function test_the_cedula_helper(): void
    {
        $this->assertSame('90000099', MarcadorFuncionarios::cedulaDigitos('90.000.099'));
        $this->assertSame('90000099', MarcadorFuncionarios::cedulaDigitos(' 90 000 099 '));
        $this->assertSame('90000099', MarcadorFuncionarios::cedulaDigitos('90000099.0'));
        $this->assertSame('', MarcadorFuncionarios::cedulaDigitos('6.35E+7'));
        $this->assertSame('', MarcadorFuncionarios::cedulaDigitos('123'));
        $this->assertSame('', MarcadorFuncionarios::cedulaDigitos(''));
    }
}
