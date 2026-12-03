<?php

namespace App\Http\Controllers;

use App\Http\Requests\CampanasElectorales\ReferenciaDatosRequest;
use App\Http\Requests\CampanasElectorales\ReferenciaRequest;
use App\Models\AuditLog;
use App\Models\ElectoralCampaign;
use App\Services\CampanasElectorales\DetalleCampana;
use App\Services\CampanasElectorales\ElectoralCampaignAccess;
use App\Services\CampanasElectorales\MetasInvalidas;
use App\Services\CampanasElectorales\PlantillaReferencia;
use App\Services\CampanasElectorales\PuestosReferencia;
use App\Services\CampanasElectorales\ReferenciasService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

// Elecciones de referencia of an electoral campaign (docs/campanas-electorales.md, ADR-F6). Every route here but
// `puestos` writes or prepares a write: manage.campanas on the route, own group, no territory and an active campaign in
// ElectoralCampaignAccess; a {refId} of another campaign is a 404. `puestos` only reads (view|manage, the campaign
// visible and the territory inside the user's).
class ElectoralCampaignReferenceController extends Controller
{
    private const CONCURRENTE = 'Otra persona guardó un puesto con ese nombre al mismo tiempo. Intenta de nuevo.';

    public function __construct(
        private readonly ElectoralCampaignAccess $access,
        private readonly ReferenciasService $referencias,
        private readonly DetalleCampana $detalle,
    ) {}

    // POST /campanas-electorales/{id}/referencias
    public function store(ReferenciaRequest $request): JsonResponse
    {
        $c = $request->campana;
        $ref = $this->referencias->crear($c, $request->datos(), $request->user());

        return response()->json(['success' => true, 'message' => 'Elección de referencia creada.',
            'data' => $this->resumen($c, $ref->id)], 201);
    }

    // PUT /campanas-electorales/{id}/referencias/{refId}
    public function update(ReferenciaRequest $request): JsonResponse
    {
        $c = $request->campana;
        $ref = $this->referencias->actualizar($c, $request->referencia, $request->datos(), $request->user());

        return response()->json(['success' => true, 'message' => 'Cambios guardados.', 'data' => $this->resumen($c, $ref->id)]);
    }

    // DELETE /campanas-electorales/{id}/referencias/{refId}
    public function destroy(Request $request, string $id, string $refId): JsonResponse
    {
        $c = $this->access->find($id, true);
        $ref = $this->referencias->find($c, $refId);
        $this->access->ensureActive($c);
        $this->referencias->borrar($c, $ref, $request->user());

        return response()->json(['success' => true, 'message' => 'Elección de referencia borrada.', 'data' => $this->resumen($c)]);
    }

    // GET /campanas-electorales/{id}/referencias/{refId}/editar
    public function edit(string $id, string $refId): Response|RedirectResponse
    {
        $c = $this->access->find($id, true);
        $ref = $this->referencias->find($c, $refId);
        if (! $c->isActive()) {
            return redirect()->route('campanas-electorales.show', $c->id)->with('error', ElectoralCampaignAccess::ARCHIVADA);
        }

        return Inertia::render('CampanasElectorales/Referencia', [
            'campana' => $this->detalle->tarjeta($c),
            ...$this->referencias->pantalla($c, $ref, $this->detalle->filas($c)),
            'referencias' => $this->referencias->lista($c)->map(fn ($r) => ReferenciasService::cabecera($r))->values()->all(),
            'limites' => ['lote' => (int) config('campanas_electorales.lote_max'), 'maximo' => (int) config('campanas_electorales.meta_max')],
        ]);
    }

    // PUT /campanas-electorales/{id}/referencias/{refId}/datos
    public function updateData(ReferenciaDatosRequest $request): JsonResponse
    {
        $c = $request->campana;
        $ref = $request->referencia;
        try {
            $r = $this->referencias->guardarDatos($c, $ref, $request->items(), $request->user(), 'electoral_campaign.reference.data.updated');
        } catch (MetasInvalidas $e) {
            $errores = [];
            foreach ($e->errores as $err) {
                $key = $err['indice'] === null ? 'datos' : ($err['campo'] ? "datos.{$err['indice']}.{$err['campo']}" : "datos.{$err['indice']}");
                $errores[$key][] = $err['mensaje'];
            }
            throw ValidationException::withMessages($errores);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['datos' => self::CONCURRENTE]);
        }

        return response()->json(['success' => true, 'message' => self::mensaje($r['cambiadas'], $r['puestos_creados'], 'Cifras guardadas', false, $r['recalculadas']),
            'data' => $r + $this->referencias->pantalla($c, $ref->fresh(), $this->detalle->filas($c))]);
    }

    // GET /campanas-electorales/{id}/referencias/{refId}/plantilla
    public function template(string $id, string $refId, PlantillaReferencia $plantilla): StreamedResponse
    {
        $c = $this->access->find($id, true);
        $ref = $this->referencias->find($c, $refId);
        AuditLog::create([
            'user_id' => request()->user()?->id, 'action' => 'electoral_campaign.reference.template_downloaded',
            'entity_type' => 'electoral_campaign', 'entity_id' => $c->id,
            'metadata' => ['name' => $c->name, 'referencia_id' => $ref->id, 'referencia' => $ref->nombre],
            'ip_address' => request()->ip(), 'user_agent' => request()->userAgent(),
        ]);

        return $plantilla->descargar($c, $ref, $this->referencias->pantalla($c, $ref, $this->detalle->filas($c)));
    }

    // POST /campanas-electorales/{id}/referencias/{refId}/importar
    public function import(Request $request, string $id, string $refId, PlantillaReferencia $plantilla): JsonResponse
    {
        $c = $this->access->find($id, true);
        $ref = $this->referencias->find($c, $refId);
        $this->access->ensureActive($c);
        $maxKb = (int) config('campanas_electorales.importacion.max_kb');
        $request->validate(['archivo' => ['required', 'file', "max:{$maxKb}", 'extensions:xlsx']], [
            'archivo.uploaded' => 'El archivo pesa más de '.intdiv($maxKb, 1024).' MB.',
            'archivo.required' => 'Elige el archivo de Excel.',
            'archivo.file' => 'Elige el archivo de Excel.',
            'archivo.max' => 'El archivo pesa más de '.intdiv($maxKb, 1024).' MB.',
            'archivo.extensions' => 'Sube el archivo .xlsx de la plantilla.',
        ], ['archivo' => 'archivo de Excel']);
        $filas = $this->detalle->filas($c);

        try {
            $leido = $plantilla->leer($request->file('archivo')->getRealPath(), $filas);
            if ($leido['items'] === [] && $leido['errores'] === []) {
                throw new MetasInvalidas([['indice' => null, 'campo' => null, 'mensaje' => 'El archivo no trae cifras para cargar: escríbelas en las columnas de cifras.']]);
            }
            $previos = array_map(fn ($m) => ['indice' => null, 'campo' => null, 'mensaje' => $m], $leido['errores']);
            // A sum row may repeat the sum in force before this upload (what a template downloaded earlier carries).
            $r = $this->referencias->guardarDatos($c, $ref, $leido['items'], $request->user(), 'electoral_campaign.reference.data.imported',
                ['filas_archivo' => count($leido['items'])], $previos, true);
        } catch (MetasInvalidas $e) {
            $filaDe = $leido['filas'] ?? [];
            // Sum rows that do not match: one message (the template is older than the figures), not one per row.
            $sumas = array_values(array_filter($e->errores, fn ($err) => $err['suma'] ?? false));
            $resto = array_values(array_filter($e->errores, fn ($err) => ! ($err['suma'] ?? false)));
            $mensajes = array_values(array_unique(array_map(
                fn ($err) => $err['indice'] !== null && isset($filaDe[$err['indice']]) ? "Fila {$filaDe[$err['indice']]}: {$err['mensaje']}" : $err['mensaje'],
                $resto)));
            usort($mensajes, fn ($a, $b) => self::numeroFila($a) <=> self::numeroFila($b));
            if ($sumas) {
                $filas = array_values(array_unique(array_filter(array_map(fn ($err) => $filaDe[$err['indice']] ?? null, $sumas))));
                sort($filas);
                $lista = count($filas) === 1 ? 'La fila '.$filas[0].' es una suma' : 'Las filas '.implode(', ', array_slice($filas, 0, -1)).' y '.end($filas).' son sumas';
                // Either the figures were typed by hand in a sum row or the template is older than the saved figures.
                array_unshift($mensajes, "{$lista} que se calcula".(count($filas) === 1 ? '' : 'n')
                    .' sola'.(count($filas) === 1 ? '' : 's').' y no coincide'.(count($filas) === 1 ? '' : 'n').' con sus puestos o comunas: escribe solo en los puestos o deja esas filas vacías. Si no las cambiaste, la plantilla está desactualizada: descárgala de nuevo.');
            }

            return response()->json(['success' => false, 'message' => 'No se cargó nada. Corrige estas filas:', 'errors' => ['archivo' => $mensajes]], 422);
        } catch (UniqueConstraintViolationException) {
            return response()->json(['success' => false, 'message' => self::CONCURRENTE, 'errors' => ['archivo' => [self::CONCURRENTE]]], 422);
        }

        return response()->json(['success' => true, 'message' => self::mensaje($r['cambiadas'], $r['puestos_creados'], 'El archivo no traía cifras nuevas', true, $r['recalculadas']),
            'data' => $r + $this->referencias->pantalla($c, $ref->fresh(), $filas)]);
    }

    // GET /campanas-electorales/{id}/referencias/{refId}/puestos?unidad={uuid} (R4): the puestos of a comuna, or of a
    // municipio, with the reference figures and, for who has view.votantes, what the campaign has in each one. A unit
    // the user does not see in this campaign is a 404.
    public function puestos(Request $request, PuestosReferencia $puestos, string $id, string $refId): JsonResponse
    {
        $c = $this->access->find($id);
        $ref = $this->referencias->find($c, $refId);
        $unidad = $request->query('unidad');
        $filas = $this->detalle->filas($c);
        $fila = is_string($unidad) && Str::isUuid($unidad) ? collect($filas)->firstWhere('id', $unidad) : null;
        abort_if($fila === null, 404);
        $conComunas = collect($filas)->contains(fn ($f) => $f['padre_id'] === $fila['id']);

        // Our figures per puesto only for who already sees those people (view.votantes), exact.
        $nuestro = (bool) $request->user()?->hasPermission('view.votantes');

        return response()->json(['success' => true, 'data' => $puestos->unidad($c, $ref, $fila, $conComunas, $nuestro)]);
    }

    // The list and the chosen reference, as the Detalle shows them.
    private function resumen(ElectoralCampaign $c, ?string $refId = null): array
    {
        return $this->referencias->paraDetalle($c, $this->detalle->filas($c), $refId);
    }

    // «Se cargaron 37 filas (3 puestos nuevos: A, B, C). Se actualizaron 2 sumas.»
    private static function mensaje(int $cambiadas, array $creados, string $sinCambios, bool $carga = false, int $sumas = 0): string
    {
        $cola = $sumas === 0 ? '' : ($sumas === 1 ? ' Se actualizó 1 suma.' : ' Se actualizaron '.number_format($sumas, 0, ',', '.').' sumas.');
        if ($cambiadas === 0) {
            return $sinCambios.'.'.$cola;
        }
        [$uno, $varios] = $carga ? ['cargó', 'cargaron'] : ['guardó', 'guardaron'];
        $texto = $cambiadas === 1 ? "Se {$uno} 1 fila" : "Se {$varios} ".number_format($cambiadas, 0, ',', '.').' filas';
        if ($creados) {
            $texto .= ' ('.(count($creados) === 1 ? '1 puesto nuevo: ' : count($creados).' puestos nuevos: ').implode(', ', $creados).')';
        }

        return $texto.'.'.$cola;
    }

    private static function numeroFila(string $mensaje): int
    {
        return preg_match('/^Fila (\d+):/', $mensaje, $m) ? (int) $m[1] : 0;
    }
}
