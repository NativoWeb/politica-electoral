<?php

namespace App\Http\Controllers;

use App\Http\Requests\CampanasElectorales\ConfirmacionRequest;
use App\Models\ElectoralCampaign;
use App\Services\CampanasElectorales\ConfirmacionesCampana;
use App\Services\CampanasElectorales\DetalleCampana;
use App\Services\CampanasElectorales\ElectoralCampaignAccess;
use App\Services\CampanasElectorales\TableroCampana;
use App\Services\Reportes\DescargaGuard;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

// Tablero de la campaña (docs/campanas-electorales.md, Fase 5), behind `feature:campanas` and view/manage.campanas.
// ElectoralCampaignAccess::find decides who sees the campaign before anything is read from the cache.
class CampanaTableroController extends Controller
{
    public const ACTUALIZAR_SEGUIDAS = 'Actualizaste el tablero varias veces seguidas. Espera un minuto y vuelve a intentarlo.';

    private const ESTADOS = ['ok' => 'Con meta', 'sin_meta' => 'Sin meta', 'insuficiente' => 'Pocas fichas con comuna'];

    private const FUENTE = 'Fuente: fichas activas del grupo político registradas en la plataforma, metas y confirmaciones de la campaña.';

    // Only the weeks of the evolution hide small counts; territories and totals are exact.
    private const NOTA_SEMANAS = 'Las semanas con 1 a 4 confirmados se muestran como «menos de 5».';

    public function __construct(
        private readonly TableroCampana $tablero,
        private readonly DetalleCampana $detalle,
        private readonly ElectoralCampaignAccess $access,
        private readonly ConfirmacionesCampana $confirmaciones,
    ) {}

    // GET /campanas-electorales/{id}/tablero[?actualizar=1]
    public function show(Request $request, string $id): Response|JsonResponse
    {
        $c = $this->access->find($id);
        $fresh = $request->boolean('actualizar');
        if ($fresh) {
            $key = 'campanas-tablero-actualizar:'.$request->user()->id;
            if (! RateLimiter::attempt($key, (int) config('campanas_electorales.tablero.actualizar_por_minuto'), fn () => true, 60)) {
                $headers = ['Retry-After' => RateLimiter::availableIn($key)];
                if (self::wantsData($request)) {
                    return response()->json(['success' => false, 'message' => self::ACTUALIZAR_SEGUIDAS], 429, $headers);
                }
                abort(429, self::ACTUALIZAR_SEGUIDAS, $headers);
            }
        }
        $data = $this->data($c, $fresh);

        return self::wantsData($request)
            ? response()->json(['success' => true, 'data' => $data])
            : Inertia::render('CampanasElectorales/Tablero', $data);
    }

    // GET /campanas-electorales/{id}/tablero/territorio/{unitId}
    public function territorio(string $id, string $unitId): JsonResponse
    {
        $c = $this->access->find($id);
        $data = Str::isUuid($unitId) ? $this->tablero->territorio($c, $unitId) : null;
        abort_if($data === null, 404);

        return response()->json(['success' => true, 'data' => $data]);
    }

    // GET /campanas-electorales/{id}/tablero/territorio/{unitId}/personas?tipo=&estado=&sin_comuna=1&q=&page=
    // The people of one territory with their confirmation (view.votantes, ADR-F7). The board's totals stay anonymous.
    public function personas(Request $request, string $id, string $unitId): JsonResponse
    {
        $c = $this->access->find($id);
        $fila = Str::isUuid($unitId) ? $this->confirmaciones->fila($c, $unitId) : null;
        abort_if($fila === null, 404);
        $f = $request->validate([
            'tipo' => ['nullable', 'in:lideres,votantes'],
            'estado' => ['nullable', 'in:confirmados,sin_confirmar'],
            'sin_comuna' => ['nullable', 'boolean'],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);

        return response()->json(['success' => true] + $this->confirmaciones->personas($c, $fila, $f)
            + ['can' => ['confirmar' => $this->confirmaciones->puedeConfirmar($c, $request->user())]]);
    }

    // PUT /campanas-electorales/{id}/confirmaciones/{liderId}: one operator marks one person while calling.
    public function confirmar(ConfirmacionRequest $request, string $id, string $liderId): JsonResponse
    {
        $c = $request->campana;
        $ficha = $this->confirmaciones->ficha($c, $liderId);
        $r = $this->confirmaciones->guardar($c, $ficha, $request->cambios(), $request->version(), $request->user());
        $unidades = array_values(array_filter([$ficha->geographic_unit_id, $ficha->comuna_id]));
        $filas = array_values(array_filter(array_map(fn ($u) => $this->confirmaciones->fila($c, $u), $unidades)));

        return response()->json(['success' => true, 'data' => $r['fila'], 'cambio' => $r['cambio'],
            'conteos' => $this->confirmaciones->conteos($c, $filas)]);
    }

    // GET /campanas-electorales/{id}/confirmaciones/{liderId}/historial: the last changes of one person.
    public function historialPersona(string $id, string $liderId): JsonResponse
    {
        $c = $this->access->find($id);
        $ficha = $this->confirmaciones->ficha($c, $liderId);

        return response()->json(['success' => true, 'data' => $this->confirmaciones->historial($c, $ficha->id)]);
    }

    // GET /campanas-electorales/{id}/tablero/exportar.xlsx
    public function excel(Request $request, DescargaGuard $guard, string $id): SymfonyResponse
    {
        $c = $this->access->find($id);

        return $guard->descargar($request, 'campanas.tablero.excel', function () use ($c) {
            $data = $this->data($c);

            return [
                'metadata' => $this->metadata($c, 'excel', $data),
                'generar' => fn () => $this->xlsx($c, $data),
            ];
        });
    }

    // GET /campanas-electorales/{id}/tablero/exportar.pdf
    public function pdf(Request $request, DescargaGuard $guard, string $id): SymfonyResponse
    {
        $c = $this->access->find($id);

        return $guard->descargar($request, 'campanas.tablero.pdf', function () use ($c) {
            $data = $this->data($c);
            $porId = array_column($data['territorios'], null, 'id');

            return [
                'metadata' => $this->metadata($c, 'pdf', $data),
                'generar' => fn () => Pdf::loadView('exports.tablero-campana', [
                    'data' => $data,
                    'c' => $c,
                    'fecha' => now('America/Bogota')->format('d/m/Y H:i'),
                    'mejores' => array_map(fn ($tid) => $porId[$tid], $data['ranking']['mejores']),
                    'porApoyar' => array_map(fn ($tid) => $porId[$tid], $data['ranking']['por_apoyar']),
                    'nombres' => array_column($data['territorios'], 'nombre', 'id'),
                    'estados' => self::ESTADOS,
                    'fuente' => self::FUENTE,
                ])->setPaper('a4', 'landscape')->setOption('isRemoteEnabled', false)->setOption('isPhpEnabled', false)
                    ->download(self::archivo($c, 'pdf')),
            ];
        });
    }

    private function data(ElectoralCampaign $c, bool $fresh = false): array
    {
        $readOnly = $this->access->readOnly($c);

        return [
            'campana' => $this->detalle->tarjeta($c),
            'soloLectura' => $readOnly,
            'can' => [
                'edit' => $readOnly === null,
                // ADR-F7: the people of each territory, for who already sees them in Votantes; marking them, for who edits them.
                'ver_personas' => (bool) request()->user()?->hasPermission('view.votantes'),
                'confirmar' => $this->confirmaciones->puedeConfirmar($c, request()->user()),
            ],
        ] + $this->tablero->datos($c, $fresh);
    }

    private function metadata(ElectoralCampaign $c, string $formato, array $data): array
    {
        return [
            'fuente' => 'campanas.tablero', 'formato' => $formato, 'electoral_campaign_id' => $c->id, 'name' => $c->name,
            'filas' => count($data['territorios']), 'con_datos_personales' => false,
            'territorio_usuario' => $this->access->allowedMunicipios() !== null,
        ];
    }

    private static function wantsData(Request $request): bool
    {
        return $request->wantsJson() && ! $request->header('X-Inertia');
    }

    private static function archivo(ElectoralCampaign $c, string $ext): string
    {
        return 'tablero-'.(Str::slug($c->name) ?: 'campana').'.'.$ext;
    }

    // Excel: Resumen, Territorios and Evolución with the same figures as the JSON.
    private function xlsx(ElectoralCampaign $c, array $data): StreamedResponse
    {
        return new StreamedResponse(function () use ($c, $data) {
            $header = (new Style)->setFontBold()->setFontColor(Color::WHITE)->setBackgroundColor('003B71');
            $bold = (new Style)->setFontBold();
            $pct = (new Style)->setFormat('0.0%');
            $writer = new Writer;
            $writer->openToFile('php://output');

            $t = $data['totales'];
            $writer->getCurrentSheet()->setName('Resumen');
            $writer->addRow(Row::fromValues(['Tablero de la campaña', self::texto($c->name)], $bold));
            foreach ([
                ['Cargo', $c->cargoLabel()],
                ['Partidos', self::texto(implode(' · ', array_column($data['campana']['partidos'], 'nombre')) ?: 'Sin partido')],
                ['Territorio', $data['campana']['territorio']['resumen']],
                ['Generado (hora de Bogotá)', now('America/Bogota')->format('d/m/Y H:i')],
                ['Estado', $c->isActive() ? 'Activa' : 'Archivada'],
                [],
                ['Votantes registrados', $t['votantes']['registrados']],
                ['Votantes registrados en territorios con meta', $t['votantes']['registrados_con_meta']],
                ['Meta de votantes', $t['votantes']['meta']],
                ['Avance votantes', $t['votantes']['pct']],
                ['Faltan votantes', $t['votantes']['falta']],
                ['Líderes registrados', $t['lideres']['registrados']],
                ['Líderes registrados en territorios con meta', $t['lideres']['registrados_con_meta']],
                ['Meta de líderes', $t['lideres']['meta']],
                ['Avance líderes', $t['lideres']['pct']],
                ['Faltan líderes', $t['lideres']['falta']],
                ['Confirmados', $t['confirmados']['total']],
                ['Fichas', $t['confirmados']['fichas']],
                ['Líderes confirmados', $t['confirmados']['lideres']],
                ['Índice (0 a 100)', $t['indice']],
                ['Territorios', $t['territorios']['total']],
                ['Territorios con meta', $t['territorios']['con_meta']],
                ...self::resumenReferencia($data['referencia'] ?? null),
                [],
                ['Cómo se calcula', $data['formula']['texto']],
                [],
                [self::FUENTE],
            ] as $fila) {
                $esPct = in_array($fila[0] ?? null, ['Avance votantes', 'Avance líderes', ...self::FILAS_PCT_REFERENCIA], true);
                $writer->addRow(Row::fromValues($fila, $esPct ? $pct : null));
            }

            $writer->addNewSheetAndMakeItCurrent()->setName('Territorios');
            $conReferencia = ($data['referencia'] ?? null) !== null;
            $writer->addRow(Row::fromValues(['Municipio', 'Comuna', 'Meta votantes', 'Registrados', '%', 'Faltan', 'Meta líderes', 'Líderes', '%',
                'Faltan', 'Confirmados', 'Líderes confirmados', 'Índice', 'Estado', 'Meta calculada',
                ...($conReferencia ? ['Habilitados (referencia)', 'Votaron (referencia)', 'Fichas', '% de los que votaron', 'Referencia sumada'] : [])], $header));
            $nombres = array_column($data['territorios'], 'nombre', 'id');
            $comunas = $this->access->territorio()->comunas();
            foreach ($data['territorios'] as $f) {
                $esComuna = in_array($f['tipo'], ['comuna', 'corregimiento'], true);
                $municipio = $esComuna ? ($f['padre_id'] ? $nombres[$f['padre_id']] ?? '' : $comunas[$f['id']]['municipio'] ?? '') : $f['nombre'];
                $v = $f['votantes'];
                $l = $f['lideres'];
                $writer->addRow(Row::fromValuesWithStyles([
                    self::texto($municipio), $esComuna ? self::texto($f['nombre']) : '',
                    $v['meta'], $v['registrados'], $v['pct'], $v['falta'],
                    $l['meta'], $l['registrados'], $l['pct'], $l['falta'],
                    $f['confirmados']['total'], $f['confirmados']['lideres'],
                    $f['indice'], self::ESTADOS[$f['estado']] ?? $f['estado'],
                    $v['meta_calculada'] || $l['meta_calculada'] ? 'Sí' : 'No',
                    ...($conReferencia ? [
                        $f['referencia']['valores']['habilitados'] ?? null, $f['referencia']['valores']['votaron'] ?? null, $f['fichas'],
                        $f['referencia']['comparativo']['pct_votaron'] ?? null, ($f['referencia']['calculado'] ?? false) ? 'Sí' : 'No',
                    ] : []),
                ], null, [4 => $pct, 8 => $pct] + ($conReferencia ? [18 => $pct] : [])));
            }
            $writer->addRow(Row::fromValues([]));
            $writer->addRow(Row::fromValues([self::FUENTE]));

            $writer->addNewSheetAndMakeItCurrent()->setName('Evolución');
            $writer->addRow(Row::fromValues(['Semana (desde el lunes)', 'Confirmados'], $header));
            $e = $data['evolucion'];
            foreach ($e['semanas'] as $s) {
                $writer->addRow(Row::fromValues([$s['inicio'], $s['confirmados'] ?? 'menos de 5']));
            }
            $writer->addRow(Row::fromValues([]));
            $writer->addRow(Row::fromValues([$e['vigentes_texto']]));
            $writer->addRow(Row::fromValues([self::FUENTE.' '.self::NOTA_SEMANAS]));
            $writer->close();
        }, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.self::archivo($c, 'xlsx').'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    private const FILAS_PCT_REFERENCIA = ['Participación', 'Registrados / votaron', 'Meta / votaron', 'Avance contra la meta (territorios con votaron)'];

    // The reference rows of the Resumen sheet (R3): the same cards as the screen, only aggregated figures.
    private static function resumenReferencia(?array $r): array
    {
        if ($r === null) {
            return [];
        }
        $t = $r['tarjetas'];

        return [
            [],
            ['Elección de referencia', self::texto($r['nombre'].' ('.$r['anio'].')')],
            ['Territorios con datos de referencia', $t['con_datos'].' de '.$t['total']],
            ['Mesas', $t['mesas']],
            ['Habilitados', $t['habilitados']],
            ['Hombres', $t['hombres']],
            ['Mujeres', $t['mujeres']],
            ['Votaron', $t['votaron']],
            ['Participación', $t['participacion']],
            ['Fichas en territorios con votaron', $t['votantes']],
            ['Registrados / votaron', $t['pct_votaron']],
            ['Meta de votantes en territorios con votaron', $t['meta']],
            ['Meta / votaron', $t['meta_pct_votaron']],
            ['Avance contra la meta (territorios con votaron)', $t['avance']],
        ];
    }

    // A cell never starts with a formula sign.
    private static function texto(string $v): string
    {
        return preg_match('/^[=+\-@\t\r]/u', $v) ? "'".$v : $v;
    }
}
