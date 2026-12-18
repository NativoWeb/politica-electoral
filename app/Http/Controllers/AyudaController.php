<?php

namespace App\Http\Controllers;

use App\Exports\StreamedXlsx;
use App\Http\Controllers\Concerns\ScopesTerritory;
use App\Http\Requests\Ayudas\AyudaRequest;
use App\Models\AuditLog;
use App\Models\Ayuda;
use App\Models\AyudaSeguimiento;
use App\Services\Ayudas\AyudaListing;
use App\Services\Ayudas\AyudaPdf;
use App\Services\Ayudas\AyudaScope;
use App\Services\CachedQueries;
use App\Services\Configuracion\Catalogo;
use App\Services\Reportes\DescargaGuard;
use App\Services\Reportes\ReporteException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

// Ayudas y traslados (docs/ayudas.md): seen with view.ayudas, written with manage.ayudas in the user's own grupo político.
// Campaign (own + subcampaigns, read only in the latter), territory and soft delete are enforced by AyudaScope.
// Every response carries Cache-Control: no-store (NoStoreResponse). The audit trail never gets free text (AuditActivity).
class AyudaController extends Controller
{
    use ScopesTerritory;

    public const DUPLICADO = 'Ya hay una ayuda abierta para esta persona.';

    // More than this is refused: filter to export less (the file is written row by row, but a bigger one is not useful to open).
    public const EXPORT_MAX_FILAS = 20000;

    public function __construct(private AyudaScope $scope, private AyudaListing $listing) {}

    // GET /ayudas
    public function index(Request $request): Response
    {
        return Inertia::render('Ayudas/Index', [
            'catalogos' => [
                'tipos' => self::opciones('ayuda_tipos'),
                'entidades' => self::opciones('ayuda_entidades'),
                'estados' => array_map(fn ($c) => ['codigo' => $c, 'etiqueta' => Ayuda::LABELS[$c]], Ayuda::ESTADOS),
            ],
            'municipios' => $this->municipios(),
            'permisos' => ['gestionar' => AyudaScope::canManage($request->user())],
            'territorio_limitado' => $this->allowedGeoIds() !== null,
            'filtros' => $this->listing->filters($request),
        ]);
    }

    // GET /ayudas/lista
    public function lista(Request $request): JsonResponse
    {
        $filters = $this->listing->filters($request);
        $filtered = $this->listing->filtered($filters);
        $total = (clone $filtered)->count();
        $perPage = AyudaListing::PER_PAGE;
        $page = $filters['page'];
        $rows = $this->listing->rows(clone $filtered)->forPage($page, $perPage)->get();

        return response()->json([
            'success' => true,
            'data' => $rows->map(fn ($r) => $this->listing->resource($r))->values(),
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $perPage))],
            'resumen' => $this->listing->resumen($filtered),
        ]);
    }

    // GET /ayudas/{id}
    public function show(string $id): JsonResponse
    {
        $this->scope->find($id);

        return response()->json(['success' => true, 'data' => $this->detail($id)]);
    }

    // POST /ayudas: 201; the same request_token again answers the record already saved (200), never a second one.
    public function store(AyudaRequest $request): JsonResponse
    {
        $data = $request->datos();
        $token = $request->validated('request_token');
        $campaignId = $this->campaign()->ownId();
        $this->checkLinks($data, true);

        if ($token && ($previous = Ayuda::withTrashed()->where('campaign_id', $campaignId)->where('request_token', $token)->first())) {
            return $this->replay($previous);
        }
        if (! $request->boolean('confirmar_duplicado') && ($id = $this->openDuplicate($data['beneficiario_cedula'] ?? null, $data['tipo'], null))) {
            return $this->duplicate($id);
        }

        $estado = $request->validated('estado') ?: Ayuda::SOLICITADA;
        try {
            $ayuda = DB::transaction(function () use ($data, $estado, $token, $campaignId, $request) {
                $ayuda = new Ayuda;
                $ayuda->forceFill($data + [
                    'campaign_id' => $campaignId,
                    'estado' => $estado,
                    'fecha_cierre' => in_array($estado, Ayuda::CERRADAS, true) ? self::today() : null,
                    'prioritaria' => (bool) ($data['prioritaria'] ?? false),
                    'request_token' => $token,
                    'created_by' => $request->user()->id,
                    'updated_by' => $request->user()->id,
                ])->save();

                return $ayuda;
            });
        } catch (UniqueConstraintViolationException) {
            // Two requests with the same token at once: the other one won.
            $previous = Ayuda::withTrashed()->where('campaign_id', $campaignId)->where('request_token', $token)->first();
            if ($token && $previous) {
                return $this->replay($previous);
            }
            throw ValidationException::withMessages(['request_token' => 'No se pudo guardar. Vuelva a intentarlo.']);
        }
        $this->audit($request, 'AYUDA_CREADA', $ayuda, ['tipo' => $ayuda->tipo, 'estado' => $ayuda->estado]);

        return response()->json(['success' => true, 'message' => 'Ayuda registrada.', 'data' => $this->detail($ayuda->id)], 201);
    }

    // PUT /ayudas/{id}: the fields sent. The estado is changed with PUT /ayudas/{id}/estado.
    public function update(AyudaRequest $request, string $id): JsonResponse
    {
        $ayuda = $this->scope->find($id, true);
        $data = $request->datos();
        $this->checkLinks($data, false, $ayuda);

        $cedula = array_key_exists('beneficiario_cedula', $data) ? $data['beneficiario_cedula'] : $ayuda->beneficiario_cedula;
        $tipo = $data['tipo'] ?? $ayuda->tipo;
        $changed = ($cedula !== $ayuda->beneficiario_cedula) || ($tipo !== $ayuda->tipo);
        if ($changed && $ayuda->esAbierta() && ! $request->boolean('confirmar_duplicado') && ($other = $this->openDuplicate($cedula, $tipo, $ayuda->id))) {
            return $this->duplicate($other);
        }

        if (array_key_exists('prioritaria', $data)) {
            $data['prioritaria'] = (bool) $data['prioritaria'];
        }
        $ayuda->forceFill($data + ['updated_by' => $request->user()->id])->save();

        return response()->json(['success' => true, 'message' => 'Ayuda actualizada.', 'data' => $this->detail($ayuda->id)]);
    }

    // PUT /ayudas/{id}/estado {estado, nota?}: the change is written in the bitácora with the previous and the new estado.
    public function estado(Request $request, string $id): JsonResponse
    {
        $ayuda = $this->scope->find($id, true);
        $data = $request->validate([
            'estado' => ['required', 'string', Rule::in(Ayuda::ESTADOS)],
            'nota' => ['nullable', 'string', 'max:4000'],
        ], ['estado.required' => 'Elija el estado.', 'estado.in' => 'Ese estado no existe.', 'nota.max' => 'La nota no puede pasar de 4000 caracteres.']);
        $nota = isset($data['nota']) && trim($data['nota']) !== '' ? trim($data['nota']) : null;

        $from = DB::transaction(function () use ($ayuda, $data, $nota, $request) {
            // Two people at once: the second one sees the estado the first one left.
            $current = Ayuda::whereKey($ayuda->id)->lockForUpdate()->first();
            abort_unless($current !== null, 404);
            if ($data['estado'] === $current->estado) {
                throw ValidationException::withMessages(['estado' => 'La ayuda ya está en ese estado.']);
            }
            $reopens = in_array($current->estado, Ayuda::CERRADAS, true) && in_array($data['estado'], Ayuda::ABIERTAS, true);
            if ($reopens && $nota === null) {
                throw ValidationException::withMessages(['nota' => 'Para reabrir una ayuda cerrada escriba una nota que explique por qué.']);
            }

            $from = $current->estado;
            (new AyudaSeguimiento)->forceFill([
                'ayuda_id' => $current->id, 'nota' => $nota, 'estado_anterior' => $from,
                'estado_nuevo' => $data['estado'], 'user_id' => $request->user()->id,
            ])->save();
            $current->forceFill([
                'estado' => $data['estado'],
                'fecha_cierre' => in_array($data['estado'], Ayuda::CERRADAS, true) ? self::today() : null,
                'updated_by' => $request->user()->id,
            ])->save();

            return $from;
        });
        // ids and estados only: the nota is free text and never reaches audit_logs.
        $this->audit($request, 'AYUDA_ESTADO', $ayuda, ['de' => $from, 'a' => $data['estado']]);

        return response()->json(['success' => true, 'message' => 'Estado actualizado: '.Ayuda::LABELS[$data['estado']].'.', 'data' => $this->detail($ayuda->id)]);
    }

    // POST /ayudas/{id}/seguimientos {nota}
    public function seguimiento(Request $request, string $id): JsonResponse
    {
        $ayuda = $this->scope->find($id, true);
        $data = $request->validate(['nota' => ['required', 'string', 'max:4000']],
            ['nota.required' => 'Escriba la nota del seguimiento.', 'nota.max' => 'La nota no puede pasar de 4000 caracteres.']);

        DB::transaction(function () use ($ayuda, $data, $request) {
            (new AyudaSeguimiento)->forceFill(['ayuda_id' => $ayuda->id, 'nota' => trim($data['nota']), 'user_id' => $request->user()->id])->save();
            $ayuda->forceFill(['updated_by' => $request->user()->id])->save();
        });

        return response()->json(['success' => true, 'message' => 'Seguimiento registrado.', 'data' => $this->detail($ayuda->id)], 201);
    }

    // DELETE /ayudas/{id}: soft delete.
    public function destroy(Request $request, string $id): JsonResponse
    {
        $ayuda = $this->scope->find($id, true);
        DB::transaction(function () use ($ayuda, $request) {
            $ayuda->forceFill(['updated_by' => $request->user()->id])->save();
            $ayuda->delete();
        });
        $this->audit($request, 'AYUDA_ELIMINADA', $ayuda, []);

        return response()->json(['success' => true, 'message' => 'Ayuda eliminada.']);
    }

    // GET /ayudas/persona/{liderId}: the ayudas where a ficha is the solicitante or the beneficiario. It opens like the ficha
    // does (campaign, territory); a ficha seen only through its alcance político widens nothing: the ayudas stay scoped.
    public function persona(string $liderId): JsonResponse
    {
        abort_unless(Str::isUuid($liderId), 404);
        $lider = $this->visibleLideres()->where('id', $liderId)->first(['id', 'campaign_id', 'geographic_unit_id']);
        abort_unless($lider, 404);
        $this->authorizeLiderView($lider);

        $rows = $this->listing->rows($this->listing->filtered(['lider' => $liderId] + array_fill_keys(AyudaListing::FILTER_KEYS, null)))
            ->limit(200)->get();

        return response()->json(['success' => true, 'data' => $rows->map(fn ($r) => $this->listing->resource($r))->values()]);
    }

    // GET /ayudas/exportar: the same filters, through DescargaGuard (lock, quota, audit before the file). Without
    // export.datos_personales no cédula, phone or free text reaches the file. Written row by row (openspout, like the
    // other big exports) from chunks of the query: memory stays flat. Over EXPORT_MAX_FILAS it is refused (422) before
    // spending the quota.
    public function exportar(Request $request, DescargaGuard $guard, AyudaPdf $pdf): SymfonyResponse
    {
        $formato = $request->query('formato');
        if ($formato === 'pdf') {
            return $this->exportarPdf($request, $guard, $pdf);
        }
        if ($formato !== null && $formato !== 'xlsx') {
            throw ReporteException::invalido('Formato no válido: use xlsx o pdf.', ['formato' => ['Formato no válido: use xlsx o pdf.']]);
        }

        $filters = $this->listing->filters($request);
        $columns = ['fecha_solicitud', 'tipo', 'estado', 'prioritaria', 'solicitante', 'celular', 'beneficiario', 'cedula', 'telefono',
            'descripcion', 'observaciones', 'entidad', 'entidad_detalle', 'provincia', 'municipio', 'fecha_cierre'];
        [$columns, $removed] = DescargaGuard::columnasPermitidas($columns, $request->user());

        $total = $this->listing->filtered($filters)->count();
        if ($total > self::EXPORT_MAX_FILAS) {
            ReporteException::lanzar(422, 'Hay '.number_format($total, 0, ',', '.').' ayudas; filtra para exportar menos de '.number_format(self::EXPORT_MAX_FILAS, 0, ',', '.').'.');
        }

        $response = $guard->descargar($request, 'EXPORT ayudas.excel', function () use ($filters, $columns, $removed, $total) {
            $labels = [
                'fecha_solicitud' => 'FECHA DE SOLICITUD', 'tipo' => 'TIPO', 'estado' => 'ESTADO', 'prioritaria' => 'PRIORITARIA', 'solicitante' => 'SOLICITANTE',
                'celular' => 'CELULAR SOLICITANTE', 'beneficiario' => 'BENEFICIARIO', 'cedula' => 'CÉDULA BENEFICIARIO', 'telefono' => 'TELÉFONO BENEFICIARIO',
                'descripcion' => 'AYUDA SOLICITADA', 'observaciones' => 'DETALLE', 'entidad' => 'ENTIDAD', 'entidad_detalle' => 'DETALLE DE LA ENTIDAD',
                'provincia' => 'PROVINCIA', 'municipio' => 'MUNICIPIO', 'fecha_cierre' => 'FECHA DE CIERRE',
            ];

            return [
                'metadata' => [
                    'fuente' => 'ayudas', 'formato' => 'excel', 'columnas' => $columns, 'columnas_quitadas' => $removed, 'filas' => $total,
                    'filtros' => array_keys(array_filter(array_diff_key($filters, ['page' => 1]))),
                    'con_datos_personales' => (bool) array_intersect($columns, DescargaGuard::COLUMNAS_SENSIBLES),
                ],
                'generar' => fn () => StreamedXlsx::download($this->exportRows($filters), $columns, 'Ayudas', 'ayudas.xlsx', $labels,
                    $removed ? DescargaGuard::AVISO_SIN_DATOS : null, empty: null),
            ];
        });
        if ($removed) {
            $response->headers->set('X-Columnas-Quitadas', implode(',', $removed));
        }

        return $response;
    }

    // ?formato=pdf: the same filters and scope, through the same guard (lock, quota, audit before the file). Only the columns
    // of the screen table (no cédula, phones nor free text, so no export.datos_personales is needed). Over config('ayudas.pdf_max')
    // it is refused (422, before spending the quota). The answers are always JSON: the screen fetches it and reads the message.
    private function exportarPdf(Request $request, DescargaGuard $guard, AyudaPdf $pdf): SymfonyResponse
    {
        $request->headers->set('Accept', 'application/json');
        $filters = $this->listing->filters($request);
        $resumen = $pdf->resumen($filters);
        $max = AyudaPdf::max();
        if ($resumen['total'] > $max) {
            throw ReporteException::invalido('Hay '.number_format($resumen['total'], 0, ',', '.').' ayudas con estos filtros; el PDF admite hasta '
                .number_format($max, 0, ',', '.').'. Filtre más o use Excel.');
        }

        return $guard->descargar($request, 'EXPORT ayudas.pdf', fn () => [
            'metadata' => [
                'fuente' => 'ayudas', 'formato' => 'pdf', 'filas' => $resumen['total'],
                'filtros' => array_keys(array_filter(array_diff_key($filters, ['page' => 1]))),
                'con_datos_personales' => false,
            ],
            'generar' => fn () => $pdf->download($filters, $resumen, $request->user()),
        ]);
    }

    // 'YYYY-MM-DD' as 'DD/MM/YYYY' (a Carbon per cell is slow over thousands of rows).
    private static function dmy(?string $date): ?string
    {
        return $date ? implode('/', array_reverse(explode('-', $date))) : null;
    }

    // The rows of the file, a thousand at a time (the order ends in the id, so the pages never overlap).
    private function exportRows(array $filters): iterable
    {
        $query = $this->listing->rows($this->listing->filtered($filters));
        for ($page = 1; ; $page++) {
            $chunk = (clone $query)->forPage($page, 1000)->get();
            foreach ($chunk as $r) {
                $r = $this->listing->resource($r);

                yield [
                    'fecha_solicitud' => self::dmy($r['fecha_solicitud']),
                    'tipo' => $r['tipo']['etiqueta'],
                    'estado' => $r['estado']['etiqueta'],
                    'prioritaria' => $r['prioritaria'] ? 'Sí' : 'No',
                    'solicitante' => $r['solicitante']['nombre'],
                    'celular' => $r['solicitante']['telefono'],
                    'beneficiario' => $r['beneficiario']['nombre'],
                    'cedula' => $r['beneficiario']['cedula'],
                    'telefono' => $r['beneficiario']['telefono'],
                    'descripcion' => $r['descripcion'],
                    'observaciones' => $r['detalle'],
                    'entidad' => $r['entidad']['etiqueta'] ?? null,
                    'entidad_detalle' => $r['entidad_detalle'],
                    'provincia' => $r['municipio']['provincia'] ?? null,
                    'municipio' => $r['municipio']['nombre'] ?? 'Sin municipio',
                    'fecha_cierre' => self::dmy($r['fecha_cierre']),
                ];
            }
            if ($chunk->count() < 1000) {
                return;
            }
        }
    }

    private function detail(string $id): array
    {
        $detail = $this->listing->detail($id);
        abort_unless($detail !== null, 404);

        return $detail;
    }

    private function replay(Ayuda $previous): JsonResponse
    {
        abort_if($previous->trashed(), 422, 'Esta solicitud ya se envió y la ayuda fue eliminada. Recargue la página.');

        return response()->json(['success' => true, 'message' => 'La ayuda ya estaba registrada.', 'data' => $this->detail($previous->id)]);
    }

    private function duplicate(string $id): JsonResponse
    {
        return response()->json(['success' => false, 'message' => self::DUPLICADO, 'duplicado' => ['id' => $id]], 409);
    }

    // An open ayuda of the same beneficiario (cédula) and tipo in the user's own campaign and territory.
    private function openDuplicate(?string $cedula, string $tipo, ?string $exceptId): ?string
    {
        if ($cedula === null || $cedula === '') {
            return null;
        }

        return $this->scope->query('a')->where('a.campaign_id', $this->campaign()->ownId())
            ->where('a.beneficiario_cedula', $cedula)->where('a.tipo', $tipo)->whereIn('a.estado', Ayuda::ABIERTAS)
            ->when($exceptId, fn ($q) => $q->where('a.id', '!=', $exceptId))->value('a.id');
    }

    // The municipio is a municipio of the user's territory (a user with limited territory must send one on create: an
    // ayuda without it would be invisible to everybody in that territory); a linked ficha is a ficha of the own campaign
    // within it. Only links that are new or change are checked. Never creates fichas.
    private function checkLinks(array $data, bool $create = false, ?Ayuda $current = null): void
    {
        if ($create || array_key_exists('geographic_unit_id', $data)) {
            $geo = $data['geographic_unit_id'] ?? null;
            if ($geo !== null && ! DB::table('geographic_units')->where('id', $geo)->where('type', 'municipality')->exists()) {
                throw ValidationException::withMessages(['municipio_id' => 'Elija un municipio de la lista.']);
            }
            // A missing municipio is a validation error; a municipio outside the territory is a 403.
            if ($geo === null && $this->allowedGeoIds() !== null) {
                throw ValidationException::withMessages(['municipio_id' => 'Elige el municipio de la ayuda.']);
            }
            $this->authorizeDestinationGeo($geo);
        }
        $allowed = $this->allowedGeoIds();
        foreach (['solicitante_lider_id' => 'solicitante', 'beneficiario_lider_id' => 'beneficiario'] as $field => $who) {
            if (! ($data[$field] ?? null) || $data[$field] === $current?->{$field}) {
                continue;
            }
            $lider = $this->ownLideres()->where('id', $data[$field])->first(['id', 'geographic_unit_id']);
            if (! $lider || ($allowed !== null && ! in_array($lider->geographic_unit_id, $allowed, true))) {
                throw ValidationException::withMessages([$field => "La ficha del {$who} no está disponible."]);
            }
        }
    }

    private function municipios(): array
    {
        $allowed = $this->allowedGeoIds();

        return collect(CachedQueries::allMunicipios())
            ->when($allowed !== null, fn ($c) => $c->filter(fn ($m) => in_array($m['id'], $allowed, true)))
            ->map(fn ($m) => ['id' => $m['id'], 'nombre' => $m['name'], 'provincia' => $m['provincia'], 'santander' => (bool) $m['santander']])
            ->values()->all();
    }

    private static function opciones(string $catalogo): array
    {
        return array_map(fn ($o) => ['codigo' => $o['valor'], 'etiqueta' => $o['etiqueta']], Catalogo::opciones($catalogo));
    }

    private static function today(): string
    {
        return Carbon::now(EventoController::TZ)->toDateString();
    }

    private function audit(Request $request, string $action, Ayuda $ayuda, array $metadata): void
    {
        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => $action,
            'entity_type' => 'ayuda',
            'entity_id' => $ayuda->id,
            'metadata' => ['ayuda_id' => $ayuda->id, ...$metadata],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
