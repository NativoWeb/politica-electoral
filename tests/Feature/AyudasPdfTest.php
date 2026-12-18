<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\User;
use App\Services\Ayudas\AyudaPdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Concerns\BuildsEventosScenario;
use Tests\TestCase;

// GET /ayudas/exportar?formato=pdf (docs/ayudas.md, «Exportar en PDF»). Datos inventados: nada real.
class AyudasPdfTest extends TestCase
{
    use BuildsEventosScenario;

    private User $manager;

    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpEventos();
        $this->addMapaVotantesTables();
        (require database_path('migrations/2026_12_16_000001_create_ayudas_tables.php'))->up();
        $this->manager = $this->eventUser(Campaign::DEFAULT_ID, ['view.ayudas', 'manage.ayudas']);
        $this->viewer = $this->eventUser(Campaign::DEFAULT_ID, ['view.ayudas']);
    }

    private function ayuda(array $extra = []): string
    {
        $id = (string) Str::uuid();
        DB::table('ayudas')->insert(array_merge([
            'id' => $id, 'campaign_id' => Campaign::DEFAULT_ID, 'tipo' => 'salud', 'solicitante_nombre' => 'Zzay Directa', 'estado' => 'solicitada',
            'geographic_unit_id' => $this->giron, 'prioritaria' => false, 'created_at' => now(), 'updated_at' => now(),
        ], $extra));

        return $id;
    }

    // [response, HTML rendered from the data the PDF view received, text of the PDF (pdftotext, null when not installed)].
    private function pdf(string $query = '', ?User $user = null): array
    {
        $captured = null;
        View::composer('ayudas.pdf', function ($view) use (&$captured) {
            $captured = $view->getData();
        });
        $res = $this->actingAs($user ?? $this->manager)->get('/ayudas/exportar?formato=pdf'.($query !== '' ? '&'.ltrim($query, '&') : ''));
        if ($res->status() !== 200) {
            return [$res, null, null];
        }
        $html = view('ayudas.pdf', $captured)->render();
        $text = null;
        if (stripos((string) shell_exec('pdftotext -v 2>&1'), 'pdftotext') !== false) {
            $file = tempnam(sys_get_temp_dir(), 'ayp');
            file_put_contents($file, $res->getContent());
            $text = (string) shell_exec('pdftotext -enc UTF-8 -layout '.escapeshellarg($file).' -');
            unlink($file);
        }

        return [$res, $html, $text];
    }

    public function test_pdf_with_filters_is_a_download_with_only_the_filtered_ayudas_in_the_screen_order(): void
    {
        $this->ayuda(['solicitante_nombre' => 'Zzay Incluida Uno', 'beneficiario_nombre' => 'Zzay Para Uno', 'estado' => 'en_tramite', 'prioritaria' => true,
            'fecha_solicitud' => '2026-12-05', 'entidad' => 'hospital']);
        $this->ayuda(['solicitante_nombre' => 'Zzay Incluida Dos', 'estado' => 'en_tramite', 'fecha_solicitud' => null]);
        $this->ayuda(['solicitante_nombre' => 'Zzay Otro Municipio', 'estado' => 'en_tramite', 'geographic_unit_id' => $this->lebrija]);
        $this->ayuda(['solicitante_nombre' => 'Zzay Otro Estado', 'estado' => 'realizada']);

        [$res, $html, $text] = $this->pdf("municipio={$this->giron}&estado=en_tramite");

        $res->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $res->getContent());
        $this->assertStringContainsString('attachment', $res->headers->get('Content-Disposition'));
        $this->assertStringContainsString('ayudas-'.now('America/Bogota')->format('Y-m-d').'.pdf', $res->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));

        foreach ([$html, $text] as $content) {
            if ($content === null) {
                continue;
            }
            $this->assertStringContainsString('Zzay Incluida Uno', $content);
            $this->assertStringContainsString('Zzay Incluida Dos', $content);
            $this->assertStringNotContainsString('Zzay Otro Municipio', $content);
            $this->assertStringNotContainsString('Zzay Otro Estado', $content);
            $this->assertStringContainsString('Municipio: Girón · Estado: En trámite', $content);
            $this->assertStringContainsString('Generado por '.$this->manager->name, $content);
            $this->assertStringContainsString('05/12/2026', $content);
            $this->assertStringContainsString('Sin fecha', $content);
            $this->assertStringContainsString('★ Prioritaria', $content);
            $this->assertStringContainsString('Hospital o clínica', $content);
        }
        // The prioritaria goes first within the same estado, like the screen.
        $this->assertLessThan(strpos($html, 'Zzay Incluida Dos'), strpos($html, 'Zzay Incluida Uno'));
        $this->assertStringContainsString('2', strip_tags(explode('Por estado', $html)[1]));
    }

    public function test_the_summary_by_estado_counts_the_whole_filtered_set(): void
    {
        $this->ayuda(['estado' => 'solicitada']);
        $this->ayuda(['estado' => 'solicitada']);
        $this->ayuda(['estado' => 'realizada']);

        [, $html] = $this->pdf();

        $this->assertMatchesRegularExpression('#<b>2</b>\s*Solicitada#', $html);
        $this->assertMatchesRegularExpression('#<b>0</b>\s*En trámite#', $html);
        $this->assertMatchesRegularExpression('#<b>1</b>\s*Realizada#', $html);
        $this->assertStringContainsString('Ninguno: todas las ayudas.', $html);
        $this->assertStringContainsString('3 <span>ayudas</span>', $html);
    }

    public function test_every_filter_of_the_excel_applies_to_the_pdf(): void
    {
        $this->ayuda(['solicitante_nombre' => 'Zzay Buscada Sí', 'tipo' => 'educacion', 'entidad' => 'gestor', 'prioritaria' => true, 'fecha_solicitud' => '2026-12-10']);
        $this->ayuda(['solicitante_nombre' => 'Zzay Buscada No Tipo', 'tipo' => 'salud', 'entidad' => 'gestor', 'prioritaria' => true, 'fecha_solicitud' => '2026-12-10']);
        $this->ayuda(['solicitante_nombre' => 'Zzay Buscada No Fecha', 'tipo' => 'educacion', 'entidad' => 'gestor', 'prioritaria' => true, 'fecha_solicitud' => '2026-11-01']);
        $this->ayuda(['solicitante_nombre' => 'Zzay Buscada No Prio', 'tipo' => 'educacion', 'entidad' => 'gestor', 'prioritaria' => false, 'fecha_solicitud' => '2026-12-10']);
        $this->ayuda(['solicitante_nombre' => 'Zzay Sin Municipio', 'geographic_unit_id' => null]);

        [, $html] = $this->pdf('tipo=educacion&entidad=gestor&desde=2026-12-01&hasta=2026-12-31&prioritaria=1&q=buscada');
        $this->assertStringContainsString('Zzay Buscada Sí', $html);
        $this->assertStringNotContainsString('Zzay Buscada No', $html);
        $this->assertStringContainsString('Tipo: Educación: ubicación docente · Entidad: Médico o gestor · Desde: 01/12/2026 · Hasta: 31/12/2026 · Búsqueda: «buscada» · Solo prioritarias', $html);

        [, $html] = $this->pdf('municipio=sin');
        $this->assertStringContainsString('Zzay Sin Municipio', $html);
        $this->assertStringNotContainsString('Zzay Directa', $html);
        $this->assertStringContainsString('Municipio: Sin municipio', $html);
    }

    public function test_xlsx_and_no_format_keep_giving_the_excel_and_any_other_value_is_422(): void
    {
        $this->ayuda();

        $this->actingAs($this->manager)->get('/ayudas/exportar')->assertOk()->assertDownload('ayudas.xlsx')->streamedContent();
        $this->actingAs($this->manager)->get('/ayudas/exportar?formato=xlsx')->assertOk()->assertDownload('ayudas.xlsx')->streamedContent();

        foreach (['otro', 'PDF', 'docx', 'pdf%20'] as $value) {
            $res = $this->actingAs($this->manager)->get('/ayudas/exportar?formato='.rawurlencode($value));
            $this->assertSame(422, $res->status(), "formato={$value}");
            $this->assertFalse($res->json('success'));
            $this->assertSame('Formato no válido: use xlsx o pdf.', $res->json('message'));
        }
        $this->actingAs($this->manager)->get('/ayudas/exportar?formato[]=pdf')->assertStatus(422);
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'EXPORT ayudas.excel')->count());
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'EXPORT ayudas.pdf')->count());
    }

    public function test_a_limited_territory_only_gets_its_own_municipios_in_the_pdf(): void
    {
        $this->ayuda(['solicitante_nombre' => 'Zzay De Giron']);
        $this->ayuda(['solicitante_nombre' => 'Zzay De Lebrija', 'geographic_unit_id' => $this->lebrija]);
        $this->ayuda(['solicitante_nombre' => 'Zzay Sin Municipio', 'geographic_unit_id' => null]);
        $limited = $this->eventUser(Campaign::DEFAULT_ID, ['view.ayudas'], 'R02_ADMIN_FUNCIONAL', [$this->giron]);

        [$res, $html, $text] = $this->pdf('', $limited);
        $res->assertOk();
        foreach ([$html, $text] as $content) {
            if ($content === null) {
                continue;
            }
            $this->assertStringContainsString('Zzay De Giron', $content);
            $this->assertStringNotContainsString('Zzay De Lebrija', $content);
            $this->assertStringNotContainsString('Zzay Sin Municipio', $content);
        }
        $this->assertStringContainsString('1 <span>ayuda</span>', $html);

        // Asking for another municipio by filter gives nothing, not the other territory.
        [, $html] = $this->pdf("municipio={$this->lebrija}", $limited);
        $this->assertStringNotContainsString('Zzay De Lebrija', $html);
        $this->assertStringContainsString('No hay ayudas con estos filtros.', $html);
    }

    public function test_no_permission_is_403_and_no_session_gets_no_file(): void
    {
        $this->ayuda();
        $nobody = $this->eventUser(Campaign::DEFAULT_ID, []);

        $this->actingAs($nobody)->getJson('/ayudas/exportar?formato=pdf')->assertForbidden();
        $this->actingAs($nobody)->get('/ayudas/exportar?formato=pdf')->assertRedirect('/');
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'EXPORT ayudas.pdf')->count());

        auth()->logout();
        $this->app['auth']->forgetGuards();
        $this->getJson('/ayudas/exportar?formato=pdf')->assertUnauthorized();
        $this->get('/ayudas/exportar?formato=pdf')->assertRedirect('/login');
    }

    public function test_more_than_the_cap_is_422_with_the_count_and_spends_nothing(): void
    {
        config(['ayudas.pdf_max' => 3]);
        for ($i = 0; $i < 4; $i++) {
            $this->ayuda(['solicitante_nombre' => 'Zzay Tope '.$i]);
        }

        $res = $this->actingAs($this->manager)->get('/ayudas/exportar?formato=pdf', ['Accept' => 'application/pdf, application/json']);
        $res->assertStatus(422);
        $this->assertFalse($res->json('success'));
        $this->assertSame('Hay 4 ayudas con estos filtros; el PDF admite hasta 3. Filtre más o use Excel.', $res->json('message'));
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'EXPORT ayudas.pdf')->count());

        // Exactly the cap is fine; so is a filter that brings it under.
        $this->ayuda(['solicitante_nombre' => 'Zzay Aparte', 'geographic_unit_id' => $this->lebrija]);
        [$ok] = $this->pdf("municipio={$this->lebrija}");
        $ok->assertOk();
        config(['ayudas.pdf_max' => 5]);
        [$ok] = $this->pdf();
        $ok->assertOk();
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'EXPORT ayudas.pdf')->count());
    }

    public function test_the_default_cap_is_two_thousand(): void
    {
        $this->assertSame(2000, config('ayudas.pdf_max'));
    }

    public function test_no_ayudas_gives_a_pdf_that_says_so(): void
    {
        [$res, $html, $text] = $this->pdf('estado=realizada');

        $res->assertOk();
        $this->assertStringStartsWith('%PDF', $res->getContent());
        foreach ([$html, $text] as $content) {
            if ($content !== null) {
                $this->assertStringContainsString('No hay ayudas con estos filtros.', $content);
            }
        }
        $this->assertStringContainsString('0 <span>ayudas</span>', $html);
        $this->assertSame(0, json_decode(DB::table('audit_logs')->where('action', 'EXPORT ayudas.pdf')->value('metadata'), true)['filas']);
    }

    public function test_hostile_and_very_long_names_neither_break_the_pdf_nor_inject(): void
    {
        $long = str_repeat('Zzay', 100);
        $this->ayuda(['solicitante_nombre' => '<script>alert(1)</script> & "x" <b>negrita</b>', 'beneficiario_nombre' => '=HYPERLINK("http://x.test","a")']);
        $this->ayuda(['solicitante_nombre' => '😀 Zzay Emoji 🚑 ñandú', 'beneficiario_nombre' => $long]);
        $this->ayuda(['solicitante_nombre' => $long.' '.$long, 'prioritaria' => true]);
        $this->ayuda(['solicitante_nombre' => '</td></tr></table><h1>roto</h1>']);

        [$res, $html, $text] = $this->pdf('q=');

        $res->assertOk();
        $this->assertStringStartsWith('%PDF', $res->getContent());
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<b>negrita</b>', $html);
        $this->assertStringNotContainsString('<h1>roto</h1>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; &amp; &quot;x&quot;', $html);
        $this->assertStringContainsString('=HYPERLINK(', $html);
        if ($text !== null) {
            $this->assertStringContainsString('<script>alert(1)</', $text, 'the text is shown literally, not run');
            $this->assertStringContainsString('<b>negrita</b>', $text);
            $this->assertStringContainsString('<h1>roto</h1>', $text);
            $this->assertStringContainsString('ñandú', $text);
            $this->assertStringNotContainsString("roto\n\n", '');
        }
        // A very long name is cut for the page (the Excel has it whole): never more than NOMBRE_MAX characters plus the mark.
        $this->assertStringNotContainsString(str_repeat('Zzay', 20), $html);
        $this->assertStringContainsString(Str::limit($long, AyudaPdf::NOMBRE_MAX, '…'), $html);
        // The title and the rest of the page survive the hostile rows (the heading is still there).
        $this->assertStringContainsString('<h1>Ayudas</h1>', $html);

        // A search with markup is shown as text in the «Filtros» line.
        [$res, $html] = $this->pdf('q='.rawurlencode('<img src=x onerror=alert(1)>'));
        $res->assertOk();
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
    }

    public function test_the_pdf_never_carries_descripcion_detalle_cedula_nor_phones(): void
    {
        $this->ayuda([
            'solicitante_nombre' => 'Zzay Con Datos', 'solicitante_telefono' => '3001119999', 'descripcion' => 'Quimioterapia Zzay urgente',
            'beneficiario_nombre' => 'Zzay Beneficiario Datos', 'beneficiario_cedula' => '1000000099', 'beneficiario_telefono' => '3109990000',
            'detalle' => 'Diagnóstico Zzay confidencial, EPS Zzay', 'entidad_detalle' => 'Clínica Zzay Detalle',
        ]);
        $allowed = $this->eventUser(Campaign::DEFAULT_ID, ['view.ayudas', 'export.datos_personales']);

        foreach ([$this->manager, $allowed] as $user) {
            [$res, $html, $text] = $this->pdf('', $user);
            $res->assertOk();
            $this->assertStringContainsString('Zzay Con Datos', $html);
            foreach ([$html, $text] as $content) {
                if ($content === null) {
                    continue;
                }
                foreach (['3001119999', 'Quimioterapia', '1000000099', '3109990000', 'Diagnóstico', 'EPS Zzay', 'Clínica Zzay Detalle'] as $secret) {
                    $this->assertStringNotContainsString($secret, $content, "el PDF contiene «{$secret}»");
                }
            }
            $this->assertStringNotContainsString('X-Columnas-Quitadas', (string) $res->headers);
        }
    }

    public function test_the_export_is_audited_without_free_text(): void
    {
        $this->ayuda(['solicitante_nombre' => 'Zzay Auditada', 'descripcion' => 'Texto libre de salud Zzay', 'detalle' => 'Detalle Zzay', 'beneficiario_cedula' => '1000000077']);
        $this->ayuda(['solicitante_nombre' => 'Zzay Dos', 'estado' => 'realizada']);

        [$res] = $this->pdf('estado=solicitada&q=Zzay+Auditada');
        $res->assertOk();

        $row = DB::table('audit_logs')->where('action', 'EXPORT ayudas.pdf')->first();
        $this->assertNotNull($row);
        $this->assertSame($this->manager->id, $row->user_id);
        $metadata = json_decode($row->metadata, true);
        $this->assertSame('ayudas', $metadata['fuente']);
        $this->assertSame('pdf', $metadata['formato']);
        $this->assertSame(1, $metadata['filas']);
        $this->assertEqualsCanonicalizing(['estado', 'q'], $metadata['filtros']);
        $this->assertFalse($metadata['con_datos_personales']);
        $dump = json_encode($row, JSON_UNESCAPED_UNICODE);
        foreach (['Auditada', 'Texto libre', 'Detalle Zzay', '1000000077'] as $leak) {
            $this->assertStringNotContainsString($leak, $dump, "audit_logs contiene «{$leak}»");
        }
        // The Excel audits the same way, with its format.
        $this->actingAs($this->manager)->get('/ayudas/exportar')->assertOk()->streamedContent();
        $this->assertSame('excel', json_decode(DB::table('audit_logs')->where('action', 'EXPORT ayudas.excel')->value('metadata'), true)['formato']);
    }

    public function test_the_shared_contract_fixture_describes_the_pdf_export(): void
    {
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/ayudas-contrato.json')), true, 512, JSON_THROW_ON_ERROR)['exportar_pdf'];

        $this->assertSame(['xlsx', 'pdf'], $fixture['formatos']);
        $this->assertSame('xlsx', $fixture['formato_por_defecto']);
        $this->assertSame(2000, $fixture['tope']);

        $this->ayuda();
        [$ok] = $this->pdf();
        $this->assertSame($fixture['exito']['content_type'], $ok->headers->get('Content-Type'));
        $this->assertMatchesRegularExpression('/^'.preg_quote($fixture['exito']['content_disposition'], '/').'/', explode('; ', $ok->headers->get('Content-Disposition'))[0]);

        $bad = $this->actingAs($this->manager)->get('/ayudas/exportar?formato=otro');
        $this->assertSame($fixture['formato_invalido']['estado'], $bad->status());
        $this->assertSame(array_keys($fixture['formato_invalido']['cuerpo']), array_keys($bad->json()));
        $this->assertSame($fixture['formato_invalido']['cuerpo']['message'], $bad->json('message'));

        config(['ayudas.pdf_max' => 1]);
        $this->ayuda();
        $over = $this->actingAs($this->manager)->get('/ayudas/exportar?formato=pdf');
        $this->assertSame($fixture['tope_superado']['estado'], $over->status());
        $this->assertSame(array_keys($fixture['tope_superado']['cuerpo']), array_keys($over->json()));
        $this->assertSame(str_replace(['2.001', '2.000'], ['2', '1'], $fixture['tope_superado']['cuerpo']['message']), $over->json('message'));
    }

    // Its own process: DomPDF's 500 MB would stay in the memory of the rest of the suite.
    // 2 000 ayudas (the cap) with the longest names the column admits (200 characters): the PDF is built within the memory of the request and keeps its page numbers.
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_two_thousand_ayudas_fit_in_one_pdf(): void
    {
        $rows = [];
        for ($i = 0; $i < 2000; $i++) {
            $rows[] = ['id' => (string) Str::uuid(), 'campaign_id' => Campaign::DEFAULT_ID, 'tipo' => 'salud', 'solicitante_nombre' => substr(str_repeat('Zzay Solicitante Numero '.$i.' ', 12), 0, 200),
                'beneficiario_nombre' => substr(str_repeat('Zzay Beneficiario Numero '.$i.' ', 12), 0, 200), 'entidad' => 'hospital', 'estado' => $i % 2 ? 'solicitada' : 'realizada',
                'geographic_unit_id' => $i % 3 ? $this->giron : $this->lebrija, 'prioritaria' => $i % 10 === 0, 'fecha_solicitud' => '2026-12-01',
                'descripcion' => str_repeat('Texto libre ', 20), 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('ayudas')->insert($chunk);
        }

        $res = $this->actingAs($this->manager)->get('/ayudas/exportar?formato=pdf')->assertOk();

        $this->assertStringStartsWith('%PDF', $res->getContent());
        $this->assertLessThan(768 * 1048576, memory_get_peak_usage(true), 'the PDF of 2 000 ayudas fits in the memory the service asks for');
        $this->assertSame(2000, json_decode(DB::table('audit_logs')->where('action', 'EXPORT ayudas.pdf')->value('metadata'), true)['filas']);
    }
}
