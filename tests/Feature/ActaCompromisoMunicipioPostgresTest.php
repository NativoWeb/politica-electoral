<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignEvent;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

// Opt-in: the municipio of each compromiso of an acta on the real PostgreSQL schema (event_compromisos.geographic_unit_id):
// the template's list of Santander's municipios, names and geographic_aliases resolved when reading, the COALESCE of the
// follow-up screen and of Reportes, and a correction. Uses the municipios already loaded (Simacota, Socorro); the rest is
// fictitious and rolled back by DatabaseTransactions.
// RUN_PGSQL_TESTS=1 DB_CONNECTION=pgsql DB_DATABASE=politica_electoral DB_URL= php artisan test --filter=ActaCompromisoMunicipioPostgresTest
class ActaCompromisoMunicipioPostgresTest extends TestCase
{
    use DatabaseTransactions;

    private string $simacota;

    private string $socorro;

    private User $editor;

    private CampaignEvent $event;

    protected function setUp(): void
    {
        parent::setUp();

        if (! env('RUN_PGSQL_TESTS') || DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Opt-in: set RUN_PGSQL_TESTS=1 and DB_CONNECTION=pgsql against a local database.');
        }
        $this->simacota = (string) DB::table('geographic_units')->where('type', 'municipality')->where('canonical_name', 'Simacota')->value('id');
        $this->socorro = (string) DB::table('geographic_units')->where('type', 'municipality')->where('canonical_name', 'Socorro')->value('id');
        if ($this->simacota === '' || $this->socorro === '') {
            $this->markTestSkipped('Needs the municipios of Santander loaded (Simacota, Socorro).');
        }

        $this->withoutVite();
        $this->editor = User::create([
            'name' => 'Compromisos PG', 'email' => 'compromisos-pg-'.Str::random(8).'@test.local', 'password' => 'secret123',
            'role_id' => Role::where('code', 'R02_ADMIN_FUNCIONAL')->value('id'),
            'permissions' => ['manage.eventos', 'view.eventos', 'edit.actas', 'view.reportes'],
        ]);
        $this->editor->forceFill(['campaign_id' => Campaign::DEFAULT_ID])->save();

        $this->event = new CampaignEvent([
            'event_type_id' => DB::table('event_types')->whereNull('campaign_id')->where('nombre', 'Gira')->value('id'),
            'nombre' => 'Reunión Compromisos PG', 'starts_at' => now()->subHour(), 'sitio_encuentro' => 'Parque', 'municipio_id' => $this->simacota,
        ]);
        $this->event->forceFill(['campaign_id' => Campaign::DEFAULT_ID, 'status' => 'abierto', 'public_token' => Str::random(43)])->save();
    }

    public function test_compromisos_of_two_municipios_from_the_template_to_the_follow_up_and_reportes(): void
    {
        DB::table('geographic_aliases')->insert(['id' => (string) Str::uuid(), 'geographic_unit_id' => $this->socorro,
            'raw_alias' => 'Villa Prueba Alias', 'normalized_alias' => 'VILLA PRUEBA ALIAS', 'created_at' => now(), 'updated_at' => now()]);

        $response = $this->actingAs($this->editor)->get("/eventos/{$this->event->id}/actas/plantilla.xlsx")->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'tpl').'.xlsx';
        file_put_contents($path, $response->getContent());
        $book = IOFactory::load($path);
        $names = array_column($book->getSheetByName('Municipios')->toArray(), 0);
        $this->assertSame(DB::table('geographic_units')->where('type', 'municipality')->where('official_code', 'like', '68%')->count(), count($names));
        $this->assertContains('Simacota', $names);
        $book->getSheetByName('Acta')->setCellValue('B2', 'REUNIÓN PG');
        $book->getSheetByName('Compromisos')->fromArray([
            ['simacota', 'Arreglar el puente'],
            ['MUNICIPIO DE SOCORRO', 'Gestionar cámaras'],
            ['villa prueba alias', 'Visitar la vereda'],
            ['Narnia', 'Lugar que no existe'],
        ], null, 'A2');
        $upload = tempnam(sys_get_temp_dir(), 'acta').'.xlsx';
        (new Xlsx($book))->save($upload);
        $book->disconnectWorksheets();

        $acta = $this->actingAs($this->editor)->post("/eventos/{$this->event->id}/actas/leer", ['archivo' => new UploadedFile($upload, 'acta.xlsx', null, null, true)], ['Accept' => 'application/json'])
            ->assertOk()->json('data.acta');
        $this->assertSame([$this->simacota, $this->socorro, $this->socorro, null], array_column($acta['compromisos'], 'geographic_unit_id'));
        $this->assertContains('Compromisos, fila 5: el municipio «Narnia» no se reconoció; quedó vacío. Elíjalo en el formulario.', $acta['avisos']);

        unset($acta['avisos']);
        $id = $this->actingAs($this->editor)->postJson("/eventos/{$this->event->id}/actas", $acta)->assertCreated()->json('data.id');
        $this->actingAs($this->editor)->postJson("/eventos/{$this->event->id}/actas/{$id}/confirmar")->assertOk();

        $rows = fn (string $query) => collect($this->actingAs($this->editor)->get("/eventos/compromisos?evento={$this->event->id}{$query}")
            ->assertOk()->viewData('page')['props']['compromisos']['data'])->pluck('descripcion')->sort()->values()->all();
        $this->assertSame(['Gestionar cámaras', 'Visitar la vereda'], $rows("&municipio={$this->socorro}"));
        // Without its own municipio, the event's (Simacota).
        $this->assertSame(['Arreglar el puente', 'Lugar que no existe'], $rows("&municipio={$this->simacota}"));

        $spec = fn (array $filtros) => ['spec' => ['v' => 1, 'fuente' => 'compromisos', 'filtros' => $filtros, 'columnas' => ['descripcion', 'municipio'],
            'orden' => ['campo' => 'municipio', 'dir' => 'asc'], 'busqueda' => '']];
        $filas = $this->actingAs($this->editor)->postJson('/reportes/compromisos/lista', $spec(['municipio' => [$this->socorro]]))->assertOk()->json('filas');
        $this->assertSame(['Socorro', 'Socorro'], array_column(array_column($filas, 'celdas'), 'municipio'));

        // Correcting the acta moves one compromiso to Simacota; it is audited.
        $page = $this->actingAs($this->editor)->get("/eventos/{$this->event->id}/actas/{$id}")->assertOk()->viewData('page')['props']['acta'];
        $body = ['version' => $page['version'], 'titulo' => $page['titulo'], 'compromisos' => array_map(fn ($c) => [
            'id' => $c['id'], 'descripcion' => $c['descripcion'], 'geographic_unit_id' => $c['geographic_unit_id'], 'responsables' => [],
        ], $page['compromisos'])];
        $body['compromisos'][2]['geographic_unit_id'] = $this->simacota;
        $this->actingAs($this->editor)->putJson("/eventos/{$this->event->id}/actas/{$id}/correccion", $body)->assertOk()
            ->assertJsonPath('resumen.compromisos_editados', 1)->assertJsonPath('data.compromisos.2.municipio', 'Simacota');
        $log = DB::table('audit_logs')->where('action', 'EVENTO_ACTA_CORREGIDA')->where('metadata->acta_id', $id)->first();
        $this->assertSame($this->simacota, json_decode($log->after_state, true)['compromisos'][$page['compromisos'][2]['id']]['geographic_unit_id']);
        $this->assertSame(['Gestionar cámaras'], $rows("&municipio={$this->socorro}"));
    }
}
