<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignEvent;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\Concerns\BuildsEventosScenario;
use Tests\TestCase;

// Acta loaded from the Excel template (docs/eventos-api.md §14): template download, reading of an event's and an
// organization's acta, Excel and text dates, missing sheets, invalid files and permissions. SQLite, fictitious data.
// Each test in its own process, as EmpresariosTest: PhpSpreadsheet would push the shared process over its memory limit.
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class ActaExcelTest extends TestCase
{
    use BuildsEventosScenario;

    private User $manager;

    private CampaignEvent $event;

    private array $books = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpEventos();
        (require database_path('migrations/2026_11_10_000001_create_event_actas_tables.php'))->up();
        (require database_path('migrations/2026_11_11_000001_add_created_flags_to_event_acta_participantes.php'))->up();
        (require database_path('migrations/2026_11_13_000002_add_organizacion_to_event_actas.php'))->up();
        (require database_path('migrations/2026_11_28_000001_add_municipio_to_event_compromisos.php'))->up();
        Storage::fake('local');
        $this->manager = $this->eventUser(Campaign::DEFAULT_ID, ['manage.eventos', 'view.eventos', 'view.votantes']);
        $this->event = $this->makeEvent(Campaign::DEFAULT_ID, ['nombre' => 'Evento de prueba']);
    }

    protected function tearDown(): void
    {
        foreach ($this->books as $book) {
            $book->disconnectWorksheets();
        }
        $this->books = [];
        parent::tearDown();
        gc_collect_cycles();
    }

    private function book(): Spreadsheet
    {
        return $this->books[] = new Spreadsheet;
    }

    private function templateBook(string $url, ?User $user = null): Spreadsheet
    {
        $response = $this->actingAs($user ?? $this->manager)->get($url)->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $path = tempnam(sys_get_temp_dir(), 'tpl').'.xlsx';
        file_put_contents($path, $response->getContent());

        return $this->books[] = IOFactory::load($path);
    }

    // The template filled as a user would: Excel dates and times as numbers, text dates, multi-line cells.
    private function fill(Spreadsheet $book): void
    {
        $acta = $book->getSheetByName('Acta');
        $values = [
            'Título' => 'REUNIÓN DE PRUEBA VEREDA EJEMPLO',
            'Fecha' => Date::PHPToExcel(new \DateTime('2026-11-08')),
            'Hora de inicio' => 10.75 / 24,
            'Hora de fin' => '12:00 m',
            'Municipio' => 'Girón',
            'Lugar' => 'Salón comunal',
            'Objetivo / tema' => 'Necesidades de la vereda',
            'Orden del día' => "1. Seguridad\n2. Vías",
            'Conclusiones' => 'Se acordó volver a reunirse.',
            'Cierre' => 'Siendo las 12:00 m., se dio por terminada la reunión.',
        ];
        foreach ($acta->toArray() as $i => $row) {
            if (array_key_exists($row[0] ?? '', $values)) {
                $acta->setCellValue('B'.($i + 1), $values[$row[0]]);
            }
        }
        $last = $acta->getHighestRow();
        $acta->fromArray([['Desarrollo', 'Se revisó la estación.'], ['desarrollo', 'Se pidió arreglar la vía.']], null, 'A'.($last + 1));

        $participantes = $book->getSheetByName('Participantes');
        $participantes->fromArray([['Persona Excel Uno', null, null, 'Lebrija', 'PRESIDENTE JAC'], [null, null, null, 'Girón', 'Sin nombre']], null, 'A2');
        $participantes->setCellValueExplicit('B2', '1098765432', DataType::TYPE_STRING);
        $participantes->setCellValue('C2', 3112223344);

        $compromisos = $book->getSheetByName('Compromisos');
        $compromisos->fromArray([
            ['Girón', 'Gestionar cámaras', "Responsable Uno\nResponsable Dos", "3205556677\n3001112233", Date::PHPToExcel(new \DateTime('2026-12-01')), '25/11/2026'],
            [null, 'Arreglar la vía', 'Responsable Uno', null, '31/02/2026', null],
        ], null, 'A2');
    }

    private function upload(Spreadsheet $book, string $extension = 'xlsx'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'acta').'.'.$extension;
        ($extension === 'xls' ? new Xls($book) : new Xlsx($book))->save($path);

        return new UploadedFile($path, "acta.{$extension}", null, null, true);
    }

    public function test_the_template_has_the_three_sheets_with_clear_headers_and_no_fake_rows(): void
    {
        $book = $this->templateBook("/eventos/{$this->event->id}/actas/plantilla.xlsx");

        $this->assertSame(['Acta', 'Participantes', 'Compromisos', 'Instrucciones', 'Municipios'], $book->getSheetNames());
        $this->assertSame(['Campo', 'Valor'], array_slice($book->getSheetByName('Acta')->toArray()[0], 0, 2));
        $this->assertContains('Orden del día', array_column($book->getSheetByName('Acta')->toArray(), 0));
        $this->assertSame(['Nombre', 'Cédula', 'Teléfono', 'Municipio', 'Perfil / cargo'], $book->getSheetByName('Participantes')->toArray()[0]);
        $this->assertSame(['Municipio', 'Descripción', 'Responsable', 'Teléfono del responsable', 'Fecha límite', 'Recordar el'], $book->getSheetByName('Compromisos')->toArray()[0]);
        foreach (['Participantes', 'Compromisos'] as $name) {
            $filled = array_filter($book->getSheetByName($name)->toArray(), fn ($row) => array_filter($row, fn ($v) => $v !== null && $v !== '') !== []);
            $this->assertCount(1, $filled, "{$name} only has the headers");
        }
    }

    public function test_an_event_acta_is_read_from_the_filled_template_and_saved_as_a_borrador(): void
    {
        $book = $this->templateBook("/eventos/{$this->event->id}/actas/plantilla.xlsx");
        $this->fill($book);

        $response = $this->actingAs($this->manager)->post("/eventos/{$this->event->id}/actas/leer", ['archivo' => $this->upload($book)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.tipo', 'excel');
        $acta = $response->json('data.acta');

        $this->assertSame('REUNIÓN DE PRUEBA VEREDA EJEMPLO', $acta['titulo']);
        $this->assertSame('2026-11-08', $acta['fecha']);
        $this->assertSame(['10:45', '12:00'], [$acta['hora_inicio'], $acta['hora_fin']]);
        $this->assertSame(['Girón', 'Salón comunal', 'Necesidades de la vereda'], [$acta['municipio'], $acta['sitio'], $acta['introduccion']]);
        $this->assertSame(['Seguridad', 'Vías'], $acta['orden_dia']);
        $this->assertSame([
            ['titulo' => 'Seguridad', 'texto' => 'Se revisó la estación.'],
            ['titulo' => 'Vías', 'texto' => 'Se pidió arreglar la vía.'],
            ['titulo' => 'Conclusiones', 'texto' => 'Se acordó volver a reunirse.'],
        ], $acta['desarrollo']);
        $this->assertStringStartsWith('Siendo las 12:00', $acta['cierre']);

        $this->assertCount(1, $acta['participantes']);
        $this->assertSame(['nombre' => 'Persona Excel Uno', 'perfil' => 'PRESIDENTE JAC', 'municipio' => 'Lebrija', 'telefono' => '3112223344', 'cedula' => '1098765432'], $acta['participantes'][0]);

        $this->assertCount(2, $acta['compromisos']);
        $this->assertSame('2026-12-01', $acta['compromisos'][0]['fecha_limite']);
        $this->assertSame('2026-11-25', $acta['compromisos'][0]['recordar_el']);
        $this->assertSame([['nombre' => 'Responsable Uno', 'telefono' => '3205556677'], ['nombre' => 'Responsable Dos', 'telefono' => '3001112233']], $acta['compromisos'][0]['responsables']);
        $this->assertSame([$this->giron, 'Girón', null], [$acta['compromisos'][0]['geographic_unit_id'], $acta['compromisos'][0]['municipio'], $acta['compromisos'][0]['municipio_texto']]);
        $this->assertNull($acta['compromisos'][1]['geographic_unit_id']);
        // The invalid date does not lose the compromiso; the row without a name is reported.
        $this->assertNull($acta['compromisos'][1]['fecha_limite']);
        $this->assertContains('Compromisos, fila 3: la fecha límite «31/02/2026» no es válida (use dd/mm/aaaa); quedó vacía.', $acta['avisos']);
        $this->assertContains('Participantes, fila 3: falta el nombre; no se cargó.', $acta['avisos']);
        $this->assertSame(0, DB::table('event_actas')->count());

        // What was read is a valid body for the borrador, and the original Excel is kept as the acta's file.
        unset($acta['avisos']);
        $id = $this->actingAs($this->manager)->postJson("/eventos/{$this->event->id}/actas", $acta)->assertCreated()->json('data.id');
        $this->assertSame(2, DB::table('event_compromisos')->count());
        $this->actingAs($this->manager)->post("/eventos/{$this->event->id}/actas/{$id}/archivo", ['archivo' => $this->upload($book)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.archivo.nombre', 'acta.xlsx');
        $this->actingAs($this->manager)->get("/eventos/{$this->event->id}/actas/{$id}/archivo")->assertOk();
    }

    public function test_the_compromisos_municipio_column_is_a_list_of_the_users_municipios(): void
    {
        $book = $this->templateBook("/eventos/{$this->event->id}/actas/plantilla.xlsx");
        $list = $book->getSheetByName('Municipios');
        $this->assertSame('hidden', $list->getSheetState());
        $this->assertSame(['Girón', 'Lebrija', 'Vélez'], array_column($list->toArray(), 0));
        $validation = $book->getSheetByName('Compromisos')->getCell('A2')->getDataValidation();
        $this->assertSame('list', $validation->getType());
        $this->assertSame("'Municipios'!\$A\$1:\$A\$3", $validation->getFormula1());
        $this->assertTrue($validation->getAllowBlank());
        $this->assertNull($book->getSheetByName('Compromisos')->getCell('A2')->getValue(), 'Empty by default');
        $this->assertStringContainsString('Columna «Municipio» de «Compromisos»', implode("\n", array_column($book->getSheetByName('Instrucciones')->toArray(), 0)));

        // A user with a territory only gets the municipios of it.
        $local = $this->eventUser(Campaign::DEFAULT_ID, ['manage.eventos', 'view.eventos'], 'R02_ADMIN_FUNCIONAL', [$this->giron]);
        $book = $this->templateBook("/eventos/{$this->event->id}/actas/plantilla.xlsx", $local);
        $this->assertSame(['Girón'], array_column($book->getSheetByName('Municipios')->toArray(), 0));
    }

    // A meeting of several municipios: each compromiso keeps its own; names are matched without accents, case or a
    // leading «Municipio de»; an unknown name is an aviso and stays empty, with what was written.
    public function test_each_compromiso_keeps_its_municipio_and_an_unknown_one_is_an_aviso(): void
    {
        $book = $this->templateBook("/eventos/{$this->event->id}/actas/plantilla.xlsx");
        $book->getSheetByName('Acta')->setCellValue('B2', 'REUNIÓN DE VARIOS MUNICIPIOS');
        $book->getSheetByName('Compromisos')->fromArray([
            ['lebrija', 'Arreglar la vía'],
            ['MUNICIPIO DE GIRON', 'Gestionar cámaras'],
            ['Girón', 'Visitar la vereda'],
            ['Narnia', 'Compromiso de un lugar que no existe'],
            ['   ', 'Compromiso sin municipio'],
        ], null, 'A2');

        $acta = $this->actingAs($this->manager)->post("/eventos/{$this->event->id}/actas/leer", ['archivo' => $this->upload($book)], ['Accept' => 'application/json'])
            ->assertOk()->json('data.acta');
        $this->assertSame([$this->lebrija, $this->giron, $this->giron, null, null], array_column($acta['compromisos'], 'geographic_unit_id'));
        $this->assertSame(['Lebrija', 'Girón', 'Girón', null, null], array_column($acta['compromisos'], 'municipio'));
        $this->assertSame([null, null, null, 'Narnia', null], array_column($acta['compromisos'], 'municipio_texto'));
        $this->assertContains('Compromisos, fila 5: el municipio «Narnia» no se reconoció; quedó vacío. Elíjalo en el formulario.', $acta['avisos']);
        $this->assertCount(1, array_filter($acta['avisos'], fn ($a) => str_contains($a, 'municipio')));

        unset($acta['avisos']);
        $id = $this->actingAs($this->manager)->postJson("/eventos/{$this->event->id}/actas", $acta)->assertCreated()
            ->assertJsonPath('data.compromisos.0.municipio', 'Lebrija')->assertJsonPath('data.compromisos.3.municipio', null)->json('data.id');
        $this->assertSame([$this->lebrija, $this->giron, $this->giron, null, null],
            DB::table('event_compromisos')->where('acta_id', $id)->orderBy('orden')->pluck('geographic_unit_id')->all());
    }

    // A template downloaded before the column existed (Descripción first) is read exactly as before.
    public function test_an_old_template_without_the_municipio_column_still_works(): void
    {
        $book = $this->book();
        $book->getActiveSheet()->setTitle('Acta')->fromArray([['Campo', 'Valor'], ['Título', 'Plantilla vieja']]);
        $book->createSheet()->setTitle('Compromisos')->fromArray([
            ['Descripción', 'Responsable', 'Teléfono del responsable', 'Fecha límite', 'Recordar el'],
            ['MUNICIPIO DE SIMACOTA: arreglar el puente', 'Responsable Uno', '3001234567', '30/11/2026', null],
        ]);

        $acta = $this->actingAs($this->manager)->post("/eventos/{$this->event->id}/actas/leer", ['archivo' => $this->upload($book)], ['Accept' => 'application/json'])
            ->assertOk()->json('data.acta');
        $this->assertSame('MUNICIPIO DE SIMACOTA: arreglar el puente', $acta['compromisos'][0]['descripcion']);
        $this->assertSame('2026-11-30', $acta['compromisos'][0]['fecha_limite']);
        $this->assertSame([['nombre' => 'Responsable Uno', 'telefono' => '3001234567']], $acta['compromisos'][0]['responsables']);
        $this->assertNull($acta['compromisos'][0]['geographic_unit_id']);
        $this->assertSame([], array_values(array_filter($acta['avisos'], fn ($a) => str_contains($a, 'municipio'))));

        unset($acta['avisos']);
        $this->actingAs($this->manager)->postJson("/eventos/{$this->event->id}/actas", $acta)->assertCreated();
        $this->assertNull(DB::table('event_compromisos')->value('geographic_unit_id'));
    }

    // Territory: a municipio outside it is an aviso when reading and a 422 when saving; one that does not exist too.
    public function test_a_compromisos_municipio_outside_the_users_territory_is_not_taken(): void
    {
        $local = $this->eventUser(Campaign::DEFAULT_ID, ['manage.eventos', 'view.eventos'], 'R02_ADMIN_FUNCIONAL', [$this->giron]);
        $book = $this->book();
        $book->getActiveSheet()->setTitle('Compromisos')->fromArray([['Municipio', 'Descripción'], ['Lebrija', 'Fuera del territorio'], ['Girón', 'Dentro']]);

        $acta = $this->actingAs($local)->post("/eventos/{$this->event->id}/actas/leer", ['archivo' => $this->upload($book)], ['Accept' => 'application/json'])
            ->assertOk()->json('data.acta');
        $this->assertSame([null, $this->giron], array_column($acta['compromisos'], 'geographic_unit_id'));
        $this->assertContains('Compromisos, fila 2: el municipio «Lebrija» está fuera de su territorio; quedó vacío. Elíjalo en el formulario.', $acta['avisos']);

        $body = fn (string $geo) => ['titulo' => 'Acta', 'compromisos' => [['descripcion' => 'X', 'geographic_unit_id' => $geo]]];
        $this->actingAs($local)->postJson("/eventos/{$this->event->id}/actas", $body($this->lebrija))
            ->assertUnprocessable()->assertJsonValidationErrors('compromisos.0.geographic_unit_id');
        $this->actingAs($this->manager)->postJson("/eventos/{$this->event->id}/actas", $body((string) Str::uuid()))
            ->assertUnprocessable()->assertJsonValidationErrors('compromisos.0.geographic_unit_id');
        $this->actingAs($this->manager)->postJson("/eventos/{$this->event->id}/actas", $body($this->soto))
            ->assertUnprocessable()->assertJsonValidationErrors('compromisos.0.geographic_unit_id');
        $this->assertSame(0, DB::table('event_actas')->count());
        $this->actingAs($local)->postJson("/eventos/{$this->event->id}/actas", $body($this->giron))->assertCreated();
    }

    // Datos incompletos (§14): only the título, the participants' names and the compromisos' descriptions are needed to
    // read, save and confirm; everything else may come empty.
    public function test_an_excel_with_only_the_minimum_is_read_saved_and_confirmed(): void
    {
        $book = $this->templateBook("/eventos/{$this->event->id}/actas/plantilla.xlsx");
        $acta = $book->getSheetByName('Acta');
        foreach ($acta->toArray() as $i => $row) {
            if (($row[0] ?? '') === 'Título') {
                $acta->setCellValue('B'.($i + 1), 'REUNIÓN MÍNIMA');
            }
        }
        $book->getSheetByName('Participantes')->fromArray([['Persona Solo Nombre'], ['Otra Solo Nombre']], null, 'A2');
        $book->getSheetByName('Compromisos')->fromArray([[null, 'Compromiso sin fecha ni responsable']], null, 'A2');

        $read = $this->actingAs($this->manager)->post("/eventos/{$this->event->id}/actas/leer", ['archivo' => $this->upload($book)], ['Accept' => 'application/json'])
            ->assertOk()->json('data.acta');
        $this->assertSame([['nombre' => 'Persona Solo Nombre', 'perfil' => null, 'municipio' => null, 'telefono' => null, 'cedula' => null],
            ['nombre' => 'Otra Solo Nombre', 'perfil' => null, 'municipio' => null, 'telefono' => null, 'cedula' => null]], $read['participantes']);
        $this->assertSame([], $read['compromisos'][0]['responsables']);
        $this->assertNull($read['fecha']);

        unset($read['avisos']);
        $id = $this->actingAs($this->manager)->postJson("/eventos/{$this->event->id}/actas", $read)->assertCreated()
            ->assertJsonPath('data.indicadores', ['participantes_por_completar' => 2, 'compromisos_incompletos' => 1])->json('data.id');
        $this->actingAs($this->manager)->postJson("/eventos/{$this->event->id}/actas/{$id}/confirmar")->assertOk()
            ->assertJsonPath('resumen.fichas_creadas', 2)->assertJsonPath('resumen.compromisos', 1);
        $this->assertSame(2, DB::table('lideres')->whereIn('nombre', ['Persona Solo Nombre', 'Otra Solo Nombre'])->whereNull('cedula')->count());
    }

    public function test_an_organization_acta_is_read_from_an_old_xls(): void
    {
        $manager = $this->eventUser(Campaign::DEFAULT_ID, ['manage.empresarios', 'view.empresarios', 'view.votantes']);
        $org = (string) Str::uuid();
        DB::table('organizaciones')->insert([
            'id' => $org, 'campaign_id' => Campaign::DEFAULT_ID, 'tipo' => 'gremio', 'nombre' => 'Gremio de prueba', 'municipio_id' => $this->giron,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $book = $this->templateBook("/empresarios/{$org}/actas/plantilla.xlsx", $manager);
        $this->fill($book);

        $acta = $this->actingAs($manager)->post("/empresarios/{$org}/actas/leer", ['archivo' => $this->upload($book, 'xls')], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.tipo', 'excel')->json('data.acta');
        $this->assertSame('2026-11-08', $acta['fecha']);
        $this->assertSame('Persona Excel Uno', $acta['participantes'][0]['nombre']);
        $this->assertSame('2026-12-01', $acta['compromisos'][0]['fecha_limite']);

        unset($acta['avisos']);
        $this->actingAs($manager)->postJson("/empresarios/{$org}/actas", $acta)->assertCreated();
        $this->assertDatabaseHas('event_actas', ['organizacion_id' => $org, 'estado' => 'borrador', 'titulo' => 'REUNIÓN DE PRUEBA VEREDA EJEMPLO']);

        // Without manage.empresarios: no template and no reading.
        $viewer = $this->eventUser(Campaign::DEFAULT_ID, ['view.empresarios']);
        $this->actingAs($viewer)->get("/empresarios/{$org}/actas/plantilla.xlsx")->assertRedirect('/');
        $this->actingAs($viewer)->post("/empresarios/{$org}/actas/leer", ['archivo' => $this->upload($book)], ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_missing_sheets_are_avisos_and_a_book_without_any_is_refused(): void
    {
        $book = $this->book();
        $book->getActiveSheet()->setTitle('ACTA')->fromArray([['CAMPO', 'VALOR'], ['TITULO', 'Solo encabezado'], ['FECHA', '8/11/2026']]);
        $acta = $this->actingAs($this->manager)->post("/eventos/{$this->event->id}/actas/leer", ['archivo' => $this->upload($book)], ['Accept' => 'application/json'])
            ->assertOk()->json('data.acta');
        $this->assertSame(['Solo encabezado', '2026-11-08'], [$acta['titulo'], $acta['fecha']]);
        $this->assertSame([
            'No se encontró la hoja «Participantes»: llene esa parte a mano.',
            'No se encontró la hoja «Compromisos»: llene esa parte a mano.',
        ], $acta['avisos']);

        $other = $this->book();
        $other->getActiveSheet()->setTitle('Hoja1')->fromArray([['Nombre'], ['Alguien']]);
        $this->actingAs($this->manager)->post("/eventos/{$this->event->id}/actas/leer", ['archivo' => $this->upload($other)], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('archivo');
    }

    public function test_an_invalid_date_in_the_acta_sheet_and_a_fake_excel(): void
    {
        $book = $this->book();
        $book->getActiveSheet()->setTitle('Acta')->fromArray([['Campo', 'Valor'], ['Título', 'Con fecha mala'], ['Fecha', 'el lunes']]);
        $acta = $this->actingAs($this->manager)->post("/eventos/{$this->event->id}/actas/leer", ['archivo' => $this->upload($book)], ['Accept' => 'application/json'])
            ->assertOk()->json('data.acta');
        $this->assertNull($acta['fecha']);
        $this->assertContains('Acta, fila 3: la fecha «el lunes» no es válida (use dd/mm/aaaa); escríbala a mano.', $acta['avisos']);

        // A zip that says .xlsx but is not a workbook, and a text file named .xls.
        $zip = tempnam(sys_get_temp_dir(), 'zip');
        $z = new \ZipArchive;
        $z->open($zip, \ZipArchive::OVERWRITE);
        $z->addFromString('otra/cosa.xml', '<a/>');
        $z->close();
        $this->actingAs($this->manager)->post("/eventos/{$this->event->id}/actas/leer", ['archivo' => new UploadedFile($zip, 'acta.xlsx', null, null, true)], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('archivo');
        $txt = tempnam(sys_get_temp_dir(), 'txt');
        file_put_contents($txt, 'no es un excel');
        $this->actingAs($this->manager)->post("/eventos/{$this->event->id}/actas/leer", ['archivo' => new UploadedFile($txt, 'acta.xls', null, null, true)], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('archivo');
    }

    public function test_hours_as_whole_numbers_dates_out_of_range_and_the_template_formats(): void
    {
        $read = function (array $rows) {
            $book = $this->book();
            $book->getActiveSheet()->setTitle('Acta')->fromArray([['Campo', 'Valor'], ['Título', 'Horas'], ...$rows]);

            return $this->actingAs($this->manager)->post("/eventos/{$this->event->id}/actas/leer", ['archivo' => $this->upload($book)], ['Accept' => 'application/json'])
                ->assertOk()->json('data.acta');
        };

        $acta = $read([['Hora de inicio', 10], ['Hora de fin', 45000.5]]);
        $this->assertSame(['10:00', '12:00'], [$acta['hora_inicio'], $acta['hora_fin']]);

        // 30 is not an hour and a date without time in an hour cell is not 00:00: both are avisos.
        $acta = $read([['Hora de inicio', 30], ['Hora de fin', 46334]]);
        $this->assertSame([null, null], [$acta['hora_inicio'], $acta['hora_fin']]);
        $this->assertContains('Acta, fila 3: la hora «30» no es válida (use HH:MM); escríbala a mano.', $acta['avisos']);
        $this->assertContains('Acta, fila 4: la hora «46334» no es válida (use HH:MM); escríbala a mano.', $acta['avisos']);

        // An Excel date number outside 2000–2100 (1900 here) is an aviso, not a date.
        $acta = $read([['Fecha', 100]]);
        $this->assertNull($acta['fecha']);
        $this->assertContains('Acta, fila 3: la fecha «100» no es válida (use dd/mm/aaaa); escríbala a mano.', $acta['avisos']);

        $book = $this->templateBook("/eventos/{$this->event->id}/actas/plantilla.xlsx");
        $this->assertSame('dd/mm/yyyy', $book->getSheetByName('Acta')->getStyle('B3')->getNumberFormat()->getFormatCode());
        $this->assertSame('Fecha', $book->getSheetByName('Acta')->getCell('A3')->getValue());
        $this->assertSame('@', $book->getSheetByName('Compromisos')->getStyle('D2')->getNumberFormat()->getFormatCode());
        $this->assertSame('dd/mm/yyyy', $book->getSheetByName('Compromisos')->getStyle('E2')->getNumberFormat()->getFormatCode());
        $this->assertSame('dd/mm/yyyy', $book->getSheetByName('Compromisos')->getStyle('F2')->getNumberFormat()->getFormatCode());
    }

    public function test_permissions_and_isolation_of_the_event_template_and_reading(): void
    {
        $book = $this->book();
        $book->getActiveSheet()->setTitle('Acta')->fromArray([['Campo', 'Valor'], ['Título', 'X']]);

        $viewer = $this->eventUser(Campaign::DEFAULT_ID, ['view.eventos']);
        $this->actingAs($viewer)->get("/eventos/{$this->event->id}/actas/plantilla.xlsx")->assertRedirect('/');
        $this->actingAs($viewer)->post("/eventos/{$this->event->id}/actas/leer", ['archivo' => $this->upload($book)], ['Accept' => 'application/json'])->assertForbidden();

        $other = $this->eventUser($this->campY, ['manage.eventos', 'view.eventos']);
        $this->actingAs($other)->get("/eventos/{$this->event->id}/actas/plantilla.xlsx")->assertNotFound();
        $this->actingAs($other)->post("/eventos/{$this->event->id}/actas/leer", ['archivo' => $this->upload($book)], ['Accept' => 'application/json'])->assertNotFound();

        $outside = $this->eventUser(Campaign::DEFAULT_ID, ['manage.eventos', 'view.eventos'], 'R02_ADMIN_FUNCIONAL', [$this->velez]);
        $this->actingAs($outside)->get("/eventos/{$this->event->id}/actas/plantilla.xlsx")->assertForbidden();
    }
}
