<?php

namespace App\Http\Controllers;

use App\Exports\StreamedXlsx;
use App\Models\Campaign;
use App\Models\User;
use App\Services\Reportes\Catalogo\Columna;
use App\Services\Reportes\DescargaGuard;
use App\Services\Reportes\Fuentes\Fuente;
use App\Services\Reportes\ReporteException;
use App\Services\Reportes\ReporteService;
use App\Services\Reportes\ReportSpec;
use App\Support\CurrentCampaign;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

// Módulo Reportes (docs/reportes.md): build a list (people, attendees, compromisos, organizations) with filters, see it,
// open what a row points to and download it.
// view.reportes lets in (routes); each fuente asks its own view permission and export.datos_personales guards the
// personal columns, in the screen and in the file.
class ReportesController extends Controller
{
    public const PDF_MAX_COLUMNAS = 8;

    public const PDF_MUNICIPIOS = 10;

    public const PIE_LEGAL = 'Contiene datos personales: uso exclusivo del grupo político (Ley 1581).';

    public function __construct(private readonly ReporteService $reportes, private readonly DescargaGuard $guard) {}

    public function index(Request $request): Response
    {
        return Inertia::render('Reportes/Index', $this->reportes->props($request->user()));
    }

    public function conteo(Request $request, string $fuente): JsonResponse
    {
        [$f, $spec] = $this->reportes->preparar($fuente, $request->input('spec'), $request->user(), false);

        return response()->json(['success' => true, 'total' => $f->contar($spec, $request->user())]);
    }

    // The cut in files of the Excel with referidos, for the dialog: the same plan the download follows.
    public function planExcelReferidos(Request $request): JsonResponse
    {
        $user = $request->user();
        [$f, $spec] = $this->reportes->preparar('personas', $request->input('spec'), $user, true);
        $this->limitarPlan($request);
        set_time_limit(300);

        $plan = $f->planExcelReferidos($spec, $user, ReporteService::topes()['excel']);

        return response()->json([
            'success' => true,
            'total' => $plan['total'],
            'principales' => $plan['principales'],
            'bloques' => $plan['bloques'],
            'referidos' => $plan['referidos'],
            'partes' => $plan['partes'],
        ]);
    }

    public function lista(Request $request, string $fuente): JsonResponse
    {
        $user = $request->user();
        [$f, $spec] = $this->reportes->preparar($fuente, $request->input('spec'), $user, true);
        $pagina = $request->input('pagina', 1);
        if (! is_int($pagina) && ! (is_string($pagina) && ctype_digit($pagina))) {
            throw ReporteException::invalido('La página pedida no es válida.', ['pagina' => ['Debe ser un número.']]);
        }
        $pagina = max(1, min((int) $pagina, ReporteService::MAX_PAGINA));

        return response()->json([
            'success' => true,
            'total' => $f->contar($spec, $user),
            'pagina' => $pagina,
            'por_pagina' => ReporteService::POR_PAGINA,
            'columnas' => $spec->columnas,
            'filas' => $f->pagina($spec, $user, $pagina, ReporteService::POR_PAGINA),
        ]);
    }

    public function excel(Request $request, string $fuente): HttpResponse
    {
        $user = $request->user();
        [$f, $spec] = $this->reportes->preparar($fuente, $request->input('spec'), $user, true);
        $incluirReferidos = $fuente === 'personas' && $request->boolean('incluir_referidos');

        // A part of the list (docs/reportes.md): checked before the quota, so a part that does not exist spends nothing.
        $tope = ReporteService::topes()['excel'];
        $parte = 1;
        $totalPrevio = null;
        $plan = null;
        if ($incluirReferidos) {
            // The format of the part is checked BEFORE the costly plan; the plan is throttled like the one of the screen.
            if ($request->input('parte') !== null) {
                $parte = self::parteValida($request->input('parte'));
                if ($parte === null) {
                    throw ReporteException::invalido('Esa parte no existe.', ['parte' => ['Parte fuera de la lista.']]);
                }
            }
            $this->limitarPlan($request);
            set_time_limit(300);
            $plan = $f->planExcelReferidos($spec, $user, $tope, true);
            $partes = count($plan['partes']);
            if ($parte > $partes) {
                $f->liberarReferidos();

                throw ReporteException::invalido('Esa parte no existe: la lista tiene '.$partes.($partes === 1 ? ' parte.' : ' partes.'),
                    ['parte' => ['Parte fuera de la lista.']]);
            }
        } elseif ($request->input('parte') !== null) {
            $totalPrevio = $f->contar($spec, $user);
            $partes = self::totalPartes($totalPrevio, $tope);
            $parte = self::parteValida($request->input('parte'));
            if ($parte === null || $parte > $partes) {
                throw ReporteException::invalido('Esa parte no existe: la lista tiene '.$partes.($partes === 1 ? ' parte.' : ' partes.'),
                    ['parte' => ['Parte fuera de la lista.']]);
            }
        }

        try {
            return $this->descargarExcel($request, $fuente, $f, $spec, $user, $tope, $parte, $totalPrevio, $plan);
        } catch (\Throwable $e) {
            // The tables of the plan kept for the stream: nobody will read them.
            if (method_exists($f, 'liberarReferidos')) {
                $f->liberarReferidos();
            }

            throw $e;
        }
    }

    private function descargarExcel(Request $request, string $fuente, Fuente $f, ReportSpec $spec, User $user, int $tope, int $parte, ?int $totalPrevio, ?array $plan): HttpResponse
    {
        return $this->guard->descargar($request, "EXPORT reportes.{$fuente}.excel", function () use ($f, $spec, $user, $tope, $parte, $totalPrevio, $plan) {
            $conReferidos = $plan !== null;
            // With referidos the total is the one of the plan (every row of every file) and the part its own cut.
            $total = $conReferidos ? $plan['total'] : ($totalPrevio ?? $f->contar($spec, $user));
            $totalPartes = $conReferidos ? count($plan['partes']) : self::totalPartes($total, $tope);
            $recortado = $totalPartes > 1;
            $corte = $conReferidos ? $plan['partes'][$parte - 1] : null;
            $desde = $conReferidos ? $corte['desde'] : ($parte - 1) * $tope;
            $filas = $conReferidos ? $corte['filas'] : max(0, min($tope, $total - $desde));
            $partes = $f->describir($spec, $user);
            $ahora = CarbonImmutable::now('America/Bogota');
            $catalogo = $f->columnas($user);
            $unidad = $f->unidad($spec->filtros);

            $nombre = self::nombreArchivo($f->etiqueta(), self::sinBusqueda($partes), $ahora, 'xlsx', $recortado ? [$parte, $totalPartes] : null);
            $encabezado = [
                self::titulo($f->etiqueta(), $partes),
                'Filtros: '.($partes ? implode(' · ', $partes) : 'ninguno ('.$unidad['todos'].')'),
                'Generado por '.$user->name.' el '.$ahora->format('d/m/Y').' a las '.$ahora->format('H:i').' (hora de Bogotá)',
                ...self::atribuciones($f, $spec, $user),
            ];
            $aviso = $conReferidos
                ? self::avisoParteReferidos($total, $filas, $parte, $totalPartes)
                : ($recortado ? self::avisoParte($unidad, $total, $desde, $filas, $parte, $totalPartes) : null);

            return [
                'metadata' => [
                    'fuente' => $f->clave(),
                    'formato' => 'excel',
                    'spec' => $spec->toArray(),
                    'columnas' => $spec->columnas,
                    'filas' => $filas,
                    'total' => $total,
                    'recortado' => $recortado,
                    'parte' => $parte,
                    'partes' => $totalPartes,
                    'con_datos_personales' => $this->reportes->conDatosPersonales($f, $spec, $user),
                    ...($conReferidos ? ['incluir_referidos' => true, 'referidos' => $plan['referidos']] : []),
                ],
                'generar' => function () use ($f, $spec, $user, $filas, $desde, $nombre, $encabezado, $aviso, $catalogo, $total, $recortado, $parte, $totalPartes, $corte) {
                    $rows = (function () use ($f, $spec, $user, $filas, $desde, $corte) {
                        set_time_limit(300);
                        yield from $corte
                            ? $f->filas($spec, $user, $corte['referentes'], $desde, true, $corte['hijos_desde'], $filas)
                            : $f->filas($spec, $user, $filas, $desde);
                    })();

                    return StreamedXlsx::download($rows, $spec->columnas, 'Reporte', $nombre,
                        array_map(fn (Columna $c) => $c->etiqueta, $catalogo), $aviso, $encabezado, [
                            'X-Reporte-Filas' => (string) $filas,
                            'X-Reporte-Total' => (string) $total,
                            'X-Reporte-Recortado' => $recortado ? '1' : '0',
                            'X-Reporte-Parte' => (string) $parte,
                            'X-Reporte-Partes' => (string) $totalPartes,
                        ], self::anchos($spec->columnas, $catalogo), null);
                },
            ];
        });
    }

    // The plan of an Excel with referidos reads the whole list: up to PLAN_POR_MINUTO per user per minute (the
    // screen's plan route has the same limit through the middleware).
    public const PLAN_POR_MINUTO = 20;

    private function limitarPlan(Request $request): void
    {
        $clave = 'reportes-plan|'.($request->user()?->id ?? $request->ip());
        if (RateLimiter::tooManyAttempts($clave, self::PLAN_POR_MINUTO)) {
            ReporteException::lanzar(429, 'Pediste demasiadas veces preparar el Excel. Espera un minuto y vuelve a intentarlo.',
                ['Retry-After' => RateLimiter::availableIn($clave)], ['motivo' => 'seguidas']);
        }
        RateLimiter::hit($clave, 60);
    }

    // How many files the list takes at $tope rows each (1 for an empty or short list).
    private static function totalPartes(int $total, int $tope): int
    {
        return max(1, (int) ceil($total / max(1, $tope)));
    }

    // The part asked: an integer or a string of digits, 1 or more. null = not valid (0, -1, 1.5, "abc", true, []).
    private static function parteValida(mixed $valor): ?int
    {
        if (is_string($valor) && ctype_digit($valor) && strlen($valor) <= 9) {
            $valor = (int) $valor;
        }

        return is_int($valor) && $valor >= 1 ? $valor : null;
    }

    // The red line over the Excel of a list cut in parts.
    private static function avisoParte(array $unidad, int $total, int $desde, int $filas, int $parte, int $partes): string
    {
        $inicio = 'Tu lista tiene '.self::numero($total).' '.$unidad['plural'].'. Este archivo trae ';
        $de = ' (parte '.$parte.' de '.$partes.')';
        if ($parte === 1) {
            $resto = $partes === 2 ? 'la parte 2' : 'las partes 2 a '.$partes;

            return $inicio.self::primeras($unidad).' '.self::numero($filas).$de.'. Descarga también '.$resto.' para tener el resto.';
        }
        $primera = $desde + 1;
        $ultima = $desde + $filas;

        return $inicio.($primera === $ultima ? 'la fila '.self::numero($primera) : 'las filas '.self::numero($primera).' a '.self::numero($ultima)).$de.'.';
    }

    // The red line over the Excel with referidos: how it is organized (and that a person can repeat) and, if the file
    // is cut in parts, which one this is.
    private static function avisoParteReferidos(int $total, int $filas, int $parte, int $partes): string
    {
        $regla = 'Cada referente aparece resaltado con sus referidos debajo. Si un referido también tiene referidos, vuelve a aparecer resaltado '
            .'con su propio grupo a continuación; por eso una persona puede repetirse.';
        if ($partes <= 1) {
            return $regla;
        }

        return $regla.' Este Excel trae '.self::numero($total).' filas en '.$partes.' partes y este archivo trae '.self::numero($filas)
            .' (parte '.$parte.' de '.$partes.'). Cada grupo se mantiene completo en un archivo; si uno no cabe, se reparte en varios y '
            .'la persona se repite al inicio de cada parte. Descarga todas las partes para tener la lista completa.';
    }

    // Up to PDF_MAX_COLUMNAS columns in the order chosen (a wider table does not fit a landscape page); the rest are
    // named in X-Reporte-Columnas-Omitidas. Same guard, quota and errors as the Excel.
    public function pdf(Request $request, string $fuente): HttpResponse
    {
        $user = $request->user();
        [$f, $spec] = $this->reportes->preparar($fuente, $request->input('spec'), $user, true);
        $omitidas = array_slice($spec->columnas, self::PDF_MAX_COLUMNAS);
        $spec = $spec->conColumnas(array_slice($spec->columnas, 0, self::PDF_MAX_COLUMNAS));

        $response = $this->guard->descargar($request, "EXPORT reportes.{$fuente}.pdf", function () use ($f, $spec, $user, $omitidas) {
            $total = $f->contar($spec, $user);
            $tope = ReporteService::topes()['pdf'];
            $filas = min($total, $tope);
            $recortado = $total > $tope;

            return [
                'metadata' => [
                    'fuente' => $f->clave(),
                    'formato' => 'pdf',
                    'spec' => $spec->toArray(),
                    'columnas' => $spec->columnas,
                    'columnas_omitidas' => $omitidas,
                    'filas' => $filas,
                    'total' => $total,
                    'recortado' => $recortado,
                    'con_datos_personales' => $this->reportes->conDatosPersonales($f, $spec, $user),
                ],
                'generar' => fn () => $this->generarPdf($f, $spec, $user, $filas, $total, $recortado),
            ];
        });
        if ($omitidas) {
            $response->headers->set('X-Reporte-Columnas-Omitidas', implode(',', $omitidas));
        }

        return $response;
    }

    // Sources the file must cite (only Personas has them: the comunas found by polling station).
    private static function atribuciones(Fuente $f, ReportSpec $spec, User $user): array
    {
        return method_exists($f, 'atribuciones') ? $f->atribuciones($spec, $user) : [];
    }

    private function generarPdf(Fuente $f, ReportSpec $spec, User $user, int $filas, int $total, bool $recortado): HttpResponse
    {
        // 700 rows with long texts measured 254 MB: give the PDF its own room instead of the shared 256M.
        ini_set('memory_limit', '512M');
        set_time_limit(300);

        $partes = $f->describir($spec, $user);
        $ahora = CarbonImmutable::now('America/Bogota');
        $catalogo = $f->columnas($user);
        $grupo = app(CurrentCampaign::class)->info();
        $unidad = $f->unidad($spec->filtros);

        $pdf = Pdf::loadView('reportes.lista', [
            'titulo' => self::titulo($f->etiqueta(), $partes),
            'grupo' => $grupo['name'] ?? null,
            'logo' => self::logo($grupo['id'] ?? null),
            'generado' => 'Generado por '.$user->name.', '.self::fechaHora($ahora),
            'atribuciones' => self::atribuciones($f, $spec, $user),
            'filtros' => $partes,
            'total' => $total,
            'unidad' => $unidad,
            'desglose' => $f->porMunicipio($spec, $user, self::PDF_MUNICIPIOS),
            'aviso' => $recortado
                ? 'Este PDF muestra '.self::primeras($unidad).' '.self::numero($filas).' de '.self::numero($total).' '.$unidad['plural']
                    .'. Para tener'.($unidad['femenino'] ? 'las todas' : 'los todos').', descarga el Excel.'
                : null,
            'columnas' => array_combine($spec->columnas, array_map(fn ($c) => $catalogo[$c]->etiqueta, $spec->columnas)),
            'filas' => $filas > 0 ? iterator_to_array($f->filas($spec, $user, $filas), false) : [],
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
        $canvas->page_text(34, $y, self::PIE_LEGAL, $letra, 8, $gris);
        $canvas->page_text($canvas->get_width() - 34 - $metrics->getTextWidth('Página 000 de 000', $letra, 8), $y,
            'Página {PAGE_NUM} de {PAGE_COUNT}', $letra, 8, $gris);

        return $pdf->download(self::nombreArchivo($f->etiqueta(), self::sinBusqueda($partes), $ahora, 'pdf'))->withHeaders([
            'X-Reporte-Filas' => (string) $filas,
            'X-Reporte-Total' => (string) $total,
            'X-Reporte-Recortado' => $recortado ? '1' : '0',
        ]);
    }

    // The Centro Democrático logo, embedded (never fetched), only on the files of its grupo and subgrupos.
    public static function logo(?string $grupo): ?string
    {
        $archivo = public_path('img/partidos/centro-democratico.png');
        if ($grupo === null || ! is_file($archivo)
            || ! in_array($grupo, app(CurrentCampaign::class)->withDescendants(Campaign::DEFAULT_ID), true)) {
            return null;
        }

        return 'data:image/png;base64,'.base64_encode((string) file_get_contents($archivo));
    }

    // ?fuente= the fuente open in the screen; without it, the first fuente the user has that knows the filter (B-1 clients).
    public function opciones(Request $request, string $filtro): JsonResponse
    {
        $user = $request->user();
        $q = $request->query('q', '');
        $q = is_string($q) ? $q : '';
        $municipios = $request->query('municipios', []);
        $municipios = is_array($municipios) ? $municipios : [];
        $clave = $request->query('fuente');

        if (is_string($clave) && $clave !== '') {
            $opciones = $this->reportes->fuente($clave, $user)->opciones($filtro, $q, $municipios, $user);
        } else {
            $disponibles = $this->reportes->disponibles($user);
            if (! $disponibles) {
                throw ReporteException::prohibido('No tienes permiso para ver esta información.');
            }
            $opciones = null;
            foreach ($disponibles as $fuente) {
                if (($opciones = $fuente->opciones($filtro, $q, $municipios, $user)) !== null) {
                    break;
                }
            }
        }
        if ($opciones === null) {
            return response()->json(['success' => false, 'message' => 'Ese filtro no tiene opciones para buscar.'], 404);
        }

        return response()->json(['success' => true, 'opciones' => $opciones]);
    }

    // "Reporte_Gran_elector_Bucaramanga_2026-11-20.xlsx": ASCII, no more than three filters.
    // $parte [n, total] adds "_parte_2_de_3" (a list cut in parts).
    public static function nombreArchivo(string $fuente, array $partes, CarbonImmutable $fecha, string $extension = 'xlsx', ?array $parte = null): string
    {
        $base = $partes ? implode(' ', array_slice($partes, 0, 3)) : $fuente;
        $slug = trim(preg_replace('/[^A-Za-z0-9]+/', '_', Str::ascii($base)), '_');
        $sufijo = $parte ? '_'.trim(preg_replace('/[^A-Za-z0-9]+/', '_', Str::ascii("parte {$parte[0]} de {$parte[1]}")), '_') : '';

        return 'Reporte_'.(mb_substr($slug, 0, 80) ?: 'Personas').'_'.$fecha->format('Y-m-d').$sufijo.'.'.$extension;
    }

    // The heading of the Excel and the cover of the PDF: "Reporte de personas — Gran elector · Bucaramanga".
    private static function titulo(string $fuente, array $partes): string
    {
        return 'Reporte de '.mb_strtolower($fuente).($partes ? ' — '.implode(' · ', array_slice($partes, 0, 3)) : '');
    }

    // The searched text never goes into a file name.
    private static function sinBusqueda(array $partes): array
    {
        return array_values(array_filter($partes, fn ($p) => ! str_starts_with($p, 'Búsqueda')));
    }

    // "20/11/2026 3:40 p. m."
    public static function fechaHora(CarbonImmutable $fecha): string
    {
        return $fecha->format('d/m/Y g:i').' '.($fecha->format('A') === 'AM' ? 'a. m.' : 'p. m.');
    }

    // Characters per column: the name wide, lists of contacts and events wider, the rest as their heading (12 to 40).
    private static function anchos(array $columnas, array $catalogo): array
    {
        $fijos = ['nombre' => 35, 'contactos' => 40, 'eventos' => 40, 'direccion' => 35, 'referente' => 30, 'marcas' => 30, 'observacion' => 60,
            'evento' => 35, 'descripcion' => 60, 'responsables' => 35, 'origen_nombre' => 35, 'acta' => 35, 'organizacion' => 35, 'representante' => 30];
        $out = [];
        foreach ($columnas as $c) {
            $out[$c] = $fijos[$c] ?? max(12, min(40, mb_strlen($catalogo[$c]->etiqueta ?? $c) + 4));
        }

        return $out;
    }

    private static function primeras(array $unidad): string
    {
        return $unidad['femenino'] ? 'las primeras' : 'los primeros';
    }

    private static function numero(int $n): string
    {
        return number_format($n, 0, ',', '.');
    }
}
