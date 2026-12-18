<?php

namespace App\Services\Ayudas;

use App\Http\Controllers\ReportesController;
use App\Models\Ayuda;
use App\Models\User;
use App\Services\Configuracion\Catalogo;
use App\Support\CurrentCampaign;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

// The PDF of the Ayudas list (docs/ayudas.md, «Exportar en PDF»): same filters, scope and order as the screen, same look as the
// PDF of Reportes (resources/views/reportes/lista.blade.php). It carries ONLY what the screen table shows: municipio,
// solicitante, para quién, tipo, entidad, fecha, estado and prioridad. Never descripción, detalle, cédula nor phones: the
// PDF is made to be printed and passed around, so those columns are not even read from the database.
class AyudaPdf
{
    // Rows per table (DomPDF takes about 1.6 times the memory when a single table is split across pages) and per query.
    public const BLOQUE = 50;

    private const CHUNK = 500;

    // Longest name a cell shows (the Excel has it whole): 2 000 rows of 200-character names would not fit in DomPDF's memory.
    public const NOMBRE_MAX = 60;

    public function __construct(private AyudaListing $listing) {}

    public static function max(): int
    {
        return max(1, (int) config('ayudas.pdf_max'));
    }

    // {total, por_estado} of the whole filtered set, in one query.
    public function resumen(array $filters): array
    {
        $porEstado = array_fill_keys(Ayuda::ESTADOS, 0);
        $grupos = $this->listing->filtered($filters)->groupBy('a.estado')->selectRaw('a.estado, count(*) as n')->get();
        foreach ($grupos as $g) {
            $porEstado[$g->estado] = ($porEstado[$g->estado] ?? 0) + (int) $g->n;
        }

        return ['total' => array_sum($porEstado), 'por_estado' => $porEstado];
    }

    // «Municipio: Girón · Estado: Solicitada»: only the filters in use, in the order of the screen.
    public function describir(array $f): array
    {
        $partes = [];
        if (($f['municipio'] ?? null) === AyudaListing::SIN_MUNICIPIO) {
            $partes[] = 'Municipio: Sin municipio';
        } elseif ($f['municipio'] ?? null) {
            $partes[] = 'Municipio: '.(DB::table('geographic_units')->where('id', $f['municipio'])->value('canonical_name') ?? 'desconocido');
        }
        if ($f['estado'] ?? null) {
            $partes[] = 'Estado: '.(Ayuda::LABELS[$f['estado']] ?? $f['estado']);
        }
        if ($f['tipo'] ?? null) {
            $partes[] = 'Tipo: '.Catalogo::etiqueta('ayuda_tipos', $f['tipo']);
        }
        if ($f['entidad'] ?? null) {
            $partes[] = 'Entidad: '.Catalogo::etiqueta('ayuda_entidades', $f['entidad']);
        }
        if ($f['desde'] ?? null) {
            $partes[] = 'Desde: '.self::dmy($f['desde']);
        }
        if ($f['hasta'] ?? null) {
            $partes[] = 'Hasta: '.self::dmy($f['hasta']);
        }
        if ($f['q'] ?? null) {
            $partes[] = 'Búsqueda: «'.$f['q'].'»';
        }
        if ($f['prioritaria'] ?? null) {
            $partes[] = 'Solo prioritarias';
        }

        return $partes;
    }

    public function download(array $filters, array $resumen, User $user): Response
    {
        // Up to 2 000 rows: DomPDF is the heaviest thing the app does. Its own room and time, like the PDF of Reportes.
        ini_set('memory_limit', '768M');
        set_time_limit(300);

        $ahora = CarbonImmutable::now('America/Bogota');
        $grupo = app(CurrentCampaign::class)->info();

        $pdf = Pdf::loadView('ayudas.pdf', [
            'titulo' => 'Ayudas',
            'grupo' => $grupo['name'] ?? null,
            'logo' => ReportesController::logo($grupo['id'] ?? null),
            'generado' => 'Generado por '.$user->name.', '.ReportesController::fechaHora($ahora),
            'filtros' => $this->describir($filters),
            'total' => $resumen['total'],
            'porEstado' => array_map(fn ($codigo) => ['etiqueta' => Ayuda::LABELS[$codigo], 'n' => $resumen['por_estado'][$codigo]], Ayuda::ESTADOS),
            'bloques' => $this->bloques($filters),
        ])->setPaper('a4', 'landscape')
            ->setOption('isRemoteEnabled', false)
            ->setOption('isPhpEnabled', false)
            ->setOption('isJavascriptEnabled', false)
            ->setOption('defaultFont', 'DejaVu Sans');

        // Page numbers with the canvas, after the layout (no PHP inside the template).
        $pdf->render();
        $dompdf = $pdf->getDomPDF();
        $canvas = $dompdf->getCanvas();
        $metrics = $dompdf->getFontMetrics();
        $letra = $metrics->getFont('DejaVu Sans');
        $y = $canvas->get_height() - 30;
        $gris = [0.33, 0.36, 0.41];
        $canvas->page_text(34, $y, ReportesController::PIE_LEGAL, $letra, 8, $gris);
        $canvas->page_text($canvas->get_width() - 34 - $metrics->getTextWidth('Página 000 de 000', $letra, 8), $y,
            'Página {PAGE_NUM} de {PAGE_COUNT}', $letra, 8, $gris);

        $response = $pdf->download('ayudas-'.$ahora->format('Y-m-d').'.pdf');
        // The layout is no longer needed: give its memory back to the worker (DomPDF's tree is full of cycles).
        unset($pdf, $dompdf, $canvas, $metrics);
        gc_collect_cycles();

        return $response;
    }

    // The rows in tables of BLOQUE, numbered from 1 across the whole file. Read CHUNK at a time with only the columns of the
    // screen table (no relations: the joins of the listing give the municipio name).
    public function bloques(array $filters): array
    {
        $query = $this->listing->rows($this->listing->filtered($filters))
            ->select(['a.id', 'a.tipo', 'a.estado', 'a.entidad', 'a.fecha_solicitud', 'a.prioritaria', 'a.solicitante_nombre',
                'a.beneficiario_nombre', 'm.canonical_name as municipio']);
        $filas = [];
        for ($page = 1; ; $page++) {
            $chunk = (clone $query)->forPage($page, self::CHUNK)->get();
            foreach ($chunk as $r) {
                $filas[] = [
                    'municipio' => $r->municipio ?? 'Sin municipio',
                    'solicitante' => Str::limit((string) $r->solicitante_nombre, self::NOMBRE_MAX, '…'),
                    'para' => $r->beneficiario_nombre ? Str::limit($r->beneficiario_nombre, self::NOMBRE_MAX, '…') : '—',
                    'tipo' => Catalogo::etiqueta('ayuda_tipos', $r->tipo),
                    'entidad' => $r->entidad ? Catalogo::etiqueta('ayuda_entidades', $r->entidad) : '—',
                    'fecha' => $r->fecha_solicitud ? self::dmy(substr((string) $r->fecha_solicitud, 0, 10)) : 'Sin fecha',
                    'estado' => Ayuda::LABELS[$r->estado] ?? $r->estado,
                    'prioritaria' => (bool) $r->prioritaria,
                ];
            }
            if ($chunk->count() < self::CHUNK) {
                break;
            }
        }

        return array_chunk($filas, self::BLOQUE, true);
    }

    private static function dmy(string $date): string
    {
        return implode('/', array_reverse(explode('-', $date)));
    }
}
