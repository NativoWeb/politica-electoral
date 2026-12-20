<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\User;
use App\Services\Configuracion\Ajuste;
use App\Services\Reportes\Fuentes\AsistenciasFuente;
use App\Services\Reportes\Fuentes\CompromisosFuente;
use App\Services\Reportes\Fuentes\Fuente;
use App\Services\Reportes\Fuentes\OrganizacionesFuente;
use App\Services\Reportes\Fuentes\PersonasFuente;
use App\Services\Reportes\ReporteService;
use App\Services\Reportes\ReportSpec;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use OpenSpout\Reader\XLSX\Reader;
use ReflectionMethod;
use Tests\Concerns\BuildsReportesB3Scenario;
use Tests\TestCase;

// Excel por partes (docs/reportes.md): a list bigger than the tope downloads in files of at most `tope` rows. The parts
// must add up to the list, in its order, with nothing repeated or missing. SQLite. The ajuste cannot go under 1.000
// rows, so the HTTP tests use thousands of synthetic people; the 120-row cases go through the fuentes (filas(limite, desde)).
class ReportesPartesTest extends TestCase
{
    use BuildsReportesB3Scenario;

    private const TOPE = 1000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReportesB3();
        Schema::create('ajustes', function (Blueprint $t) {
            $t->string('clave')->primary();
            $t->text('valor');
            $t->string('tipo')->default('int');
            $t->timestamps();
        });
    }

    private function tope(int $filas): void
    {
        DB::table('ajustes')->updateOrInsert(['clave' => 'reportes.excel_max_filas'],
            ['valor' => json_encode($filas), 'tipo' => 'int', 'created_at' => now(), 'updated_at' => now()]);
        Ajuste::olvidar();
    }

    // $n people called "Empate Prueba" (every one ties on the name), each with its own cédula "P0001".
    private function empates(int $n, array $extra = [], string $prefijo = 'P'): void
    {
        foreach (array_chunk(range(1, $n), 400) as $chunk) {
            DB::table('lideres')->insert(array_map(fn ($i) => array_merge([
                'id' => (string) Str::uuid(), 'campaign_id' => Campaign::DEFAULT_ID, 'geographic_unit_id' => $this->giron,
                'nombre' => 'Empate Prueba', 'cedula' => sprintf('%s%04d', $prefijo, $i), 'municipio' => 'Girón', 'tipo' => 'votante',
                'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ], $extra), $chunk));
        }
    }

    private function descargar(User $user, string $fuente, array $spec, array $body = []): TestResponse
    {
        return $this->actingAs($user)->postJson("/reportes/{$fuente}/excel", ['spec' => $spec] + $body);
    }

    // [heading..., header, data...] of the response's file.
    private function filasDe(TestResponse $response): array
    {
        $path = tempnam(sys_get_temp_dir(), 'part').'.xlsx';
        file_put_contents($path, $response->streamedContent());
        $reader = new Reader;
        $reader->open($path);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
            break;
        }
        $reader->close();
        @unlink($path);

        return $rows;
    }

    private function columna(array $rows, int $desdeFila, int $indice = 0): array
    {
        return array_column(array_slice($rows, $desdeFila), $indice);
    }

    public function test_three_parts_add_up_to_the_list_in_its_order_with_nothing_repeated_or_missing(): void
    {
        $this->tope(self::TOPE);
        $this->empates(2500);
        $spec = $this->spec('personas', [], ['cedula', 'nombre']);
        [$f, $s] = $this->preparado('personas', $spec, $this->cdDatos);
        $esperado = array_column(iterator_to_array($f->filas($s, $this->cdDatos, 5000), false), 'cedula');
        $this->assertCount(2502, $esperado);

        $union = [];
        $casos = [[1, 1000, 'las primeras 1.000 (parte 1 de 3)'], [2, 1000, 'las filas 1.001 a 2.000 (parte 2 de 3)'], [3, 502, 'las filas 2.001 a 2.502 (parte 3 de 3)']];
        foreach ($casos as [$parte, $filas, $texto]) {
            $r = $this->descargar($this->cdDatos, 'personas', $spec, ['parte' => $parte])->assertOk();
            $r->assertHeader('X-Reporte-Parte', (string) $parte)->assertHeader('X-Reporte-Partes', '3')
                ->assertHeader('X-Reporte-Filas', (string) $filas)->assertHeader('X-Reporte-Total', '2502')->assertHeader('X-Reporte-Recortado', '1');
            $this->assertStringContainsString("_parte_{$parte}_de_3.xlsx", $r->headers->get('Content-Disposition'));
            $rows = $this->filasDe($r);
            $this->assertStringContainsString('Tu lista tiene 2.502 personas. Este archivo trae '.$texto.'.', $rows[3][0]);
            $this->assertSame(['Nombre', 'Cédula'], $rows[4]);
            $this->assertCount($filas, array_slice($rows, 5));
            $union = [...$union, ...$this->columna($rows, 5, 1)];
        }
        $this->assertSame($esperado, $union, 'the three parts are the list, in order');
        $this->assertCount(2502, array_unique($union));

        $primera = $this->filasDe($this->descargar($this->cdDatos, 'personas', $spec, ['parte' => 1]));
        $this->assertStringContainsString('Descarga también las partes 2 a 3 para tener el resto.', $primera[3][0]);
    }

    public function test_two_parts_say_so_and_the_audit_row_has_the_part(): void
    {
        $this->tope(self::TOPE);
        $this->empates(1100);
        $spec = $this->spec('personas', [], ['nombre']);

        $uno = $this->descargar($this->cd, 'personas', $spec, ['parte' => 1])->assertOk();
        $this->assertStringContainsString('Este archivo trae las primeras 1.000 (parte 1 de 2). Descarga también la parte 2 para tener el resto.', $this->filasDe($uno)[3][0]);
        $dos = $this->descargar($this->cd, 'personas', $spec, ['parte' => 2])->assertOk()->assertHeader('X-Reporte-Filas', '102');
        $this->assertStringContainsString('Este archivo trae las filas 1.001 a 1.102 (parte 2 de 2).', $this->filasDe($dos)[3][0]);

        $logs = AuditLog::where('action', 'EXPORT reportes.personas.excel')->get();
        $this->assertCount(2, $logs);
        $this->assertEqualsCanonicalizing([[1, 2, 1000], [2, 2, 102]], $logs->map(fn ($l) => [$l->metadata['parte'], $l->metadata['partes'], $l->metadata['filas']])->all());
        $this->assertTrue($logs->every(fn ($l) => $l->metadata['recortado'] === true && $l->metadata['total'] === 1102));
        $this->assertStringNotContainsString('Empate', json_encode($logs->pluck('metadata')));
    }

    public function test_without_parte_or_with_part_one_the_file_is_the_one_of_today(): void
    {
        $this->tope(self::TOPE);
        $this->empates(1500);
        $spec = $this->spec('personas', [], ['cedula', 'nombre']);

        // The file is read before the next request: the user's lock is released when the stream ends.
        $archivos = [];
        foreach ([[], ['parte' => '1'], ['parte' => null]] as $body) {
            $r = $this->descargar($this->cdDatos, 'personas', $spec, $body)->assertOk();
            $r->assertHeader('X-Reporte-Parte', '1')->assertHeader('X-Reporte-Partes', '2')->assertHeader('X-Reporte-Filas', '1000');
            $archivos[] = $this->columna($this->filasDe($r), 5, 1);
        }
        $this->assertCount(1000, $archivos[0]);
        $this->assertSame($archivos[0], $archivos[1]);
        $this->assertSame($archivos[0], $archivos[2]);
    }

    public function test_a_list_that_fits_has_one_part_no_suffix_and_no_notice(): void
    {
        $r = $this->descargar($this->cd, 'personas', $this->spec('personas'))->assertOk();
        $r->assertHeader('X-Reporte-Parte', '1')->assertHeader('X-Reporte-Partes', '1')->assertHeader('X-Reporte-Recortado', '0')->assertHeader('X-Reporte-Filas', '2');
        $this->assertStringNotContainsString('parte', $r->headers->get('Content-Disposition'));
        $this->assertSame(['Nombre'], $this->filasDe($r)[3]);

        $p = $this->descargar($this->cd, 'personas', $this->spec('personas'), ['parte' => 1])->assertOk();
        $this->assertSame(['Nombre'], $this->filasDe($p)[3]);
        $log = AuditLog::where('action', 'EXPORT reportes.personas.excel')->get()->last();
        $this->assertSame(1, $log->metadata['parte']);
        $this->assertSame(1, $log->metadata['partes']);
        $this->assertFalse($log->metadata['recortado']);
    }

    public function test_a_part_that_does_not_exist_is_422_and_spends_neither_quota_nor_audit(): void
    {
        $this->tope(self::TOPE);
        $this->empates(1500);
        $spec = $this->spec('personas');

        // More refusals in a row than the 5 per minute the quota allows.
        foreach ([3, 0, -1, 'abc', 1.5, '2.5', true, [2], 99999999999999999999, '-1'] as $parte) {
            $this->descargar($this->cd, 'personas', $spec, ['parte' => $parte])->assertStatus(422)
                ->assertJson(['success' => false, 'message' => 'Esa parte no existe: la lista tiene 2 partes.'])->assertJsonStructure(['errors' => ['parte']]);
        }
        $this->assertSame(0, AuditLog::count());
        $r = $this->descargar($this->cd, 'personas', $spec, ['parte' => 2])->assertOk()->assertHeader('X-Reporte-Filas', '502');
        $this->assertCount(502, $this->columna($this->filasDe($r), 5));
        $this->assertSame(1, AuditLog::count());
    }

    public function test_a_list_of_one_part_says_so_in_singular(): void
    {
        $this->descargar($this->cd, 'personas', $this->spec('personas'), ['parte' => 2])->assertStatus(422)
            ->assertJson(['message' => 'Esa parte no existe: la lista tiene 1 parte.']);
    }

    public function test_each_part_keeps_the_territory_and_the_personal_data_rule(): void
    {
        $this->tope(self::TOPE);
        $this->empates(1500);
        $this->empates(30, ['geographic_unit_id' => $this->lebrija, 'municipio' => 'Lebrija', 'nombre' => 'Zeta Lebrija'], 'L');
        $deGiron = $this->eventUser(Campaign::DEFAULT_ID, ['view.reportes', 'view.votantes'], 'R02_ADMIN_FUNCIONAL', [$this->giron]);

        // Without export.datos_personales a personal column is refused whatever the part.
        $this->descargar($deGiron, 'personas', $this->spec('personas', [], ['nombre', 'cedula']), ['parte' => 2])->assertForbidden();
        $this->assertSame(0, AuditLog::count());

        $spec = $this->spec('personas', [], ['nombre']);
        $r = $this->descargar($deGiron, 'personas', $spec, ['parte' => 2])->assertOk()->assertHeader('X-Reporte-Total', '1501')->assertHeader('X-Reporte-Partes', '2');
        $rows = $this->filasDe($r);
        $this->assertSame(['Nombre'], $rows[4]);
        $this->assertCount(501, array_slice($rows, 5));
        $this->assertNotContains('Zeta Lebrija', array_column($rows, 0));
        $this->descargar($deGiron, 'personas', $spec, ['parte' => 3])->assertStatus(422)->assertJson(['message' => 'Esa parte no existe: la lista tiene 2 partes.']);

        // Another group never reaches the CD's people, whatever the part.
        $otro = $this->eventUser($this->campY, ['view.reportes', 'view.votantes']);
        $this->descargar($otro, 'personas', $spec, ['parte' => 2])->assertStatus(422)->assertJson(['message' => 'Esa parte no existe: la lista tiene 1 parte.']);
    }

    // The frontend reads tests/Fixtures/reportes-partes.json: its headers and its 422 are the real ones.
    public function test_the_shared_fixture_matches_the_real_answers(): void
    {
        $fixture = json_decode((string) file_get_contents(base_path('tests/Fixtures/reportes-partes.json')), true);
        $this->tope(self::TOPE);
        $this->empates(1100);
        $r = $this->descargar($this->cd, 'personas', $this->spec('personas'), ['parte' => 2])->assertOk();
        foreach (array_keys($fixture['respuesta_parte_2']['cabeceras']) as $cabecera) {
            $this->assertTrue($r->headers->has($cabecera), $cabecera);
        }
        $r->streamedContent();
        $malo = $this->descargar($this->cd, 'personas', $this->spec('personas'), ['parte' => 3])->assertStatus(422);
        $this->assertSame(array_keys($fixture['parte_inexistente']['cuerpo']), array_keys($malo->json()));
        $this->assertSame(array_keys($fixture['parte_inexistente']['cuerpo']['errors']), array_keys($malo->json('errors')));
        $this->assertSame($fixture['parte_inexistente']['cuerpo']['message'], $malo->json('message'));
        $this->assertSame($fixture['parte_inexistente']['cuerpo']['errors'], $malo->json('errors'));
    }

    public function test_guests_and_users_without_permission_get_nothing(): void
    {
        $this->postJson('/reportes/personas/excel', ['spec' => $this->spec('personas'), 'parte' => 1])->assertUnauthorized();
        $sin = $this->eventUser(Campaign::DEFAULT_ID, ['view.votantes']);
        $this->descargar($sin, 'personas', $this->spec('personas'), ['parte' => 1])->assertForbidden();
        $soloVotantes = $this->eventUser(Campaign::DEFAULT_ID, ['view.reportes', 'view.votantes']);
        $this->descargar($soloVotantes, 'asistencias', $this->spec('asistencias'), ['parte' => 1])->assertForbidden();
        $this->assertSame(0, AuditLog::count());
    }

    // Parts of 50 over 120+ rows that all tie on the order key, in each fuente.
    public function test_parts_of_tied_rows_are_the_list_for_every_fuente(): void
    {
        $evento = $this->evCd;
        request()->setUserResolver(fn () => $this->cdDatos); // Compromisos reads the user of the request
        foreach (range(1, 120) as $i) {
            DB::table('event_attendees')->insert([
                'id' => (string) Str::uuid(), 'event_id' => $evento->id, 'campaign_id' => $evento->campaign_id, 'lider_id' => null,
                'nombres' => 'Zzz', 'apellidos' => 'Empate', 'cedula' => sprintf('A%04d', $i), 'celular' => '300', 'barrio' => 'Centro',
                'barrio_normalizado' => 'centro', 'autoriza_datos' => false, 'source' => 'qr', 'link_status' => 'pendiente',
                'client_uuid' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->empates(120);
        foreach (range(1, 120) as $i) {
            $this->org(Campaign::DEFAULT_ID, 'Empresa Empate', ['nit' => sprintf('N%04d', $i)]);
        }
        $this->acta($this->evCd, null, Campaign::DEFAULT_ID, array_map(fn ($i) => [sprintf('Compromiso %03d', $i), '2026-12-31', 'pendiente', 'Resp'], range(1, 120)));

        $casos = [
            ['personas', ['cedula'], 'cedula', [], ['campo' => 'nombre', 'dir' => 'asc']],
            ['asistencias', ['nombre', 'cedula'], 'cedula', [], ['campo' => 'nombre', 'dir' => 'asc']],
            ['compromisos', ['descripcion'], 'descripcion', [], ['campo' => 'fecha_limite', 'dir' => 'asc']],
            ['empresarios', ['nombre', 'nit'], 'nit', ['vista' => 'organizaciones'], ['campo' => 'nombre', 'dir' => 'asc']],
        ];
        foreach ($casos as [$clave, $columnas, $unica, $filtros, $orden]) {
            [$f, $s] = $this->preparado($clave, $this->spec($clave, $filtros, $columnas, ['orden' => $orden]), $this->cdDatos);
            $completa = array_column(iterator_to_array($f->filas($s, $this->cdDatos, 5000), false), $unica);
            $this->assertGreaterThanOrEqual(120, count($completa), $clave);

            $union = [];
            for ($desde = 0; $desde < count($completa); $desde += 50) {
                $parte = array_column(iterator_to_array($f->filas($s, $this->cdDatos, 50, $desde), false), $unica);
                $this->assertLessThanOrEqual(50, count($parte), $clave);
                $union = [...$union, ...$parte];
            }
            $this->assertSame($completa, $union, "{$clave}: the parts are the list, in order");
            $this->assertSame(array_values(array_unique($completa)), $completa, "{$clave}: nothing repeated");
        }
    }

    // Every order the user can pick ends in the row's id: that is what keeps the parts apart when the key ties.
    public function test_every_order_of_every_fuente_ends_in_the_row_id(): void
    {
        $ids = ['personas' => ['lideres.id'], 'asistencias' => ['ea.id'], 'compromisos' => ['c.id'], 'empresarios' => ['o.id', 'om.id']];
        foreach ($ids as $clave => $validos) {
            foreach ($this->fuenteClase($clave)->ordenes() as $orden) {
                foreach ($clave === 'empresarios' ? ['organizaciones', 'miembros'] : [null] as $vista) {
                    $spec = $this->spec($clave, $vista ? ['vista' => $vista] : [], [], ['orden' => ['campo' => $orden['clave'], 'dir' => $orden['dir']]]);
                    [$f, $s] = $this->preparado($clave, $spec, $this->cdDatos);
                    $m = new ReflectionMethod($f, 'filasQuery');
                    $q = $m->getNumberOfParameters() === 2 ? $m->invoke($f, $s, $this->cdDatos) : $m->invoke($f, $s);
                    $ultima = collect(($q instanceof Builder ? $q->getQuery() : $q)->orders)->last();
                    $this->assertContains($ultima['column'] ?? null, $validos, "{$clave} ordered by {$orden['clave']} {$orden['dir']} must end in its id");
                }
            }
        }
    }

    private function fuenteClase(string $clave): Fuente
    {
        return app(match ($clave) {
            'personas' => PersonasFuente::class,
            'asistencias' => AsistenciasFuente::class,
            'compromisos' => CompromisosFuente::class,
            default => OrganizacionesFuente::class,
        });
    }

    /** @return array{0: Fuente, 1: ReportSpec} */
    private function preparado(string $fuente, array $spec, User $user): array
    {
        return app(ReporteService::class)->preparar($fuente, $spec, $user, true);
    }
}
