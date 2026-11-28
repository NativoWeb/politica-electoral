<?php

namespace App\Http\Controllers;

use App\Actions\Eventos\DeleteConfirmedActa;
use App\Actions\Eventos\EditConfirmedActa;
use App\Http\Controllers\Concerns\ScopesTerritory;
use App\Http\Requests\Eventos\ActaCorreccionRequest;
use App\Http\Requests\Eventos\ActaFileRequest;
use App\Http\Requests\Eventos\ActaRequest;
use App\Http\Requests\Eventos\ActaSuggestRequest;
use App\Models\AuditLog;
use App\Models\CampaignEvent;
use App\Models\EventActa;
use App\Models\EventAttendee;
use App\Models\EventCompromiso;
use App\Services\Eventos\Actas\ActaDocxReader;
use App\Services\Eventos\Actas\ActaDocxWriter;
use App\Services\Eventos\Actas\ActaFileException;
use App\Services\Eventos\Actas\ActaFiles;
use App\Services\Eventos\Actas\ActaFormat;
use App\Services\Eventos\Actas\ActaPresenter;
use App\Services\Eventos\Actas\ActaService;
use App\Services\Eventos\Actas\ActaSheetReader;
use App\Services\Eventos\Actas\ActaTemplate;
use App\Services\Eventos\Actas\CompromisoMunicipios;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

// "Acta de reunión" of an event (docs/eventos-api.md §14): seen with view.eventos, written with manage.eventos in the
// own campaign and territory (route middleware + findEvent/AuthorizesEventActa).
class EventoActaController extends Controller
{
    use ScopesTerritory;

    public const ASISTENTES_LIMIT = 3000;

    public function __construct(private ActaService $service) {}

    // GET /eventos/{id}/actas
    public function index(string $id): JsonResponse
    {
        $event = $this->findEvent($id);
        $actas = EventActa::where('event_id', $event->id)->with('creator:id,name')
            ->withCount(['compromisos', 'compromisos as abiertos_count' => fn ($q) => $q->whereIn('estado', EventCompromiso::ABIERTOS)])
            ->orderByDesc('created_at')->get()
            ->map(fn (EventActa $a) => [
                'id' => $a->id,
                'titulo' => $a->titulo,
                'fecha' => $a->fecha?->toDateString(),
                'compromisos' => (int) $a->compromisos_count,
                'abiertos' => (int) $a->abiertos_count,
                'archivo' => $a->archivo_path !== null,
                'estado' => $a->estado,
                'created_by' => $a->creator?->name,
            ]);

        return response()->json(['success' => true, 'data' => $actas]);
    }

    // GET /eventos/{id}/actas/nueva
    public function create(string $id): Response
    {
        $event = $this->findEvent($id, true);

        return $this->page($event, null);
    }

    // GET /eventos/{id}/actas/{acta}
    public function show(string $id, string $acta): Response
    {
        $event = $this->findEvent($id);

        return $this->page($event, $this->findActa($event, $acta));
    }

    // POST /eventos/{id}/actas/leer: prefill from a .docx or the Excel template; a PDF or a photo is only attached later (formulario a mano).
    public function read(ActaFileRequest $request, string $id, ActaDocxReader $reader, ActaSheetReader $sheet): JsonResponse
    {
        $file = $request->file('archivo');
        try {
            $mime = ActaFiles::mime($file);
            if ($mime === ActaFiles::XLSX || $mime === ActaFiles::XLS) {
                EventoImportController::raiseMemoryLimit();

                return self::excelRead($sheet->read((string) $file->getRealPath(), ActaFiles::EXTENSIONS[$mime]));
            }
            if ($mime !== ActaFiles::DOCX) {
                return response()->json(['success' => true, 'data' => ['tipo' => 'adjunto', 'acta' => null,
                    'message' => 'Se guardará como archivo adjunto del acta. Llene el formulario a mano.']]);
            }
            $acta = $reader->read((string) $file->getRealPath());
        } catch (ActaFileException $e) {
            throw ValidationException::withMessages(['archivo' => $e->getMessage()]);
        }

        return response()->json(['success' => true, 'data' => ['tipo' => 'docx', 'acta' => $acta,
            'message' => 'Revise lo que se leyó del documento antes de guardar.']]);
    }

    // GET /eventos/{id}/actas/plantilla.xlsx: the Excel template that "Cargar Word o Excel" reads (ActaSheetReader).
    public function template(string $id): HttpResponse
    {
        $this->findEvent($id, true);

        return self::templateResponse();
    }

    public static function templateResponse(): HttpResponse
    {
        EventoImportController::raiseMemoryLimit();

        $municipios = array_column(app(CompromisoMunicipios::class)->options(), 'nombre');

        return response((new ActaTemplate)->build($municipios), 200, [
            'Content-Type' => ActaFiles::XLSX,
            'Content-Disposition' => 'attachment; filename="plantilla-acta.xlsx"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public static function excelRead(array $acta): JsonResponse
    {
        return response()->json(['success' => true, 'data' => ['tipo' => 'excel', 'acta' => $acta,
            'message' => 'Revise lo que se leyó del Excel antes de guardar.']]);
    }

    // POST /eventos/{id}/actas/sugerencias
    public function suggest(ActaSuggestRequest $request, string $id): JsonResponse
    {
        $event = $this->findEvent($id, true);
        $data = $request->validated();

        return response()->json(['success' => true, 'data' => $this->service->suggest(
            $event, $data['participantes'] ?? [], $data['responsables'] ?? [], $data['municipio'] ?? null,
        )]);
    }

    // POST /eventos/{id}/actas
    public function store(ActaRequest $request, string $id): JsonResponse
    {
        $event = $this->writableEvent($id);
        $acta = $this->service->save($event, null, $request->validated(), $request->user());
        $this->audit($request, 'EVENTO_ACTA_CREADA', $acta, $this->sizes($acta));

        return response()->json(['success' => true, 'message' => 'Borrador guardado.', 'data' => ActaPresenter::forPage($acta)], 201);
    }

    // PUT /eventos/{id}/actas/{acta}
    public function update(ActaRequest $request, string $id, string $acta): JsonResponse
    {
        $event = $this->writableEvent($id);
        $model = $this->findActa($event, $acta);
        $model = $this->service->save($event, $model, $request->validated(), $request->user());
        $this->audit($request, 'EVENTO_ACTA_ACTUALIZADA', $model, $this->sizes($model));

        return response()->json(['success' => true, 'message' => 'Borrador guardado.', 'data' => ActaPresenter::forPage($model)]);
    }

    // POST /eventos/{id}/actas/{acta}/confirmar: writes Votantes and the attendees; the acta becomes read-only.
    public function confirm(Request $request, string $id, string $acta): JsonResponse
    {
        $event = $this->writableEvent($id);
        $model = $this->findActa($event, $acta);
        $counts = $this->service->confirm($event, $model, $request->user());
        $model->refresh();
        $this->audit($request, 'EVENTO_ACTA_CONFIRMADA', $model, $counts);
        Cache::forget(EventoCompromisoController::alertsKey($request));

        return response()->json(['success' => true, 'message' => self::summary($counts), 'data' => ActaPresenter::forPage($model), 'resumen' => $counts]);
    }

    // PUT /eventos/{id}/actas/{acta}/correccion: corrects a CONFIRMED acta (manage.eventos + edit.actas, EditConfirmedActa).
    public function correct(ActaCorreccionRequest $request, string $id, string $acta, EditConfirmedActa $edit): JsonResponse
    {
        abort_unless($request->user()->hasPermission('edit.actas'), 403, 'No tiene permiso para corregir actas confirmadas.');
        $event = $this->writableEvent($id);
        [$model, $resumen] = $edit->handle($event, $this->findActa($event, $acta), $request->validated(), $request->user());
        Cache::forget(EventoCompromisoController::alertsKey($request));

        return response()->json(['success' => true, 'message' => self::correctedSummary($resumen, 'asistentes'), 'data' => ActaPresenter::forPage($model->fresh()), 'resumen' => $resumen]);
    }

    // DELETE /eventos/{id}/actas/{acta}: a borrador (nothing of it reached Votantes or the attendees) with manage.eventos;
    // a confirmed acta also needs delete.actas and undoes what its confirmation created (DeleteConfirmedActa).
    public function destroy(Request $request, string $id, string $acta, DeleteConfirmedActa $undo): JsonResponse
    {
        $event = $this->findEvent($id, true);
        $model = $this->findActa($event, $acta);
        if (! $model->isDraft()) {
            abort_unless($request->user()->hasPermission('delete.actas'), 403, 'No tiene permiso para eliminar actas confirmadas.');
            $counts = $undo->handle($model, $request->user());
            Cache::forget(EventoCompromisoController::alertsKey($request));

            return response()->json(['success' => true, 'message' => self::deletedSummary($counts), 'data' => $counts]);
        }
        $this->service->delete($model);
        $this->audit($request, 'EVENTO_ACTA_BORRADA', $model, []);

        return response()->json(['success' => true, 'message' => 'Borrador del acta borrado.']);
    }

    // GET /eventos/{id}/actas/{acta}/eliminar: what deleting a confirmed acta would undo (manage.eventos + delete.actas).
    public function deletePreview(string $id, string $acta, DeleteConfirmedActa $undo): JsonResponse
    {
        $event = $this->findEvent($id, true);
        $model = $this->findActa($event, $acta);
        if ($model->isDraft()) {
            throw ValidationException::withMessages(['acta' => 'El acta no está confirmada: se borra como borrador.']);
        }

        return response()->json(['success' => true, 'data' => collect($undo->plan($model))->except(['attendee_ids', 'lider_ids', 'miembro_ids'])->all()]);
    }

    // POST /eventos/{id}/actas/{acta}/archivo: the original (.docx, PDF or photo), replacing the previous one.
    public function attach(ActaFileRequest $request, string $id, string $acta): JsonResponse
    {
        $event = $this->writableEvent($id);
        $model = $this->findActa($event, $acta);
        $confirmada = self::assertAttachable($model, $request);
        try {
            [$path, $mime, $name] = ActaFiles::store($request->file('archivo'), "eventos/actas/{$event->id}");
        } catch (ActaFileException $e) {
            throw ValidationException::withMessages(['archivo' => $e->getMessage()]);
        }
        $old = $model->archivo_path;
        $model->forceFill(['archivo_path' => $path, 'archivo_mime' => $mime, 'archivo_nombre' => $name, 'updated_by' => $request->user()->id])->save();
        // A confirmed acta's previous original stays on disk; the audit keeps where.
        if (! $confirmada) {
            ActaFiles::delete($old);
        }
        $this->audit($request, 'EVENTO_ACTA_ARCHIVO', $model, ['tipo' => ActaFiles::EXTENSIONS[$mime], 'reemplazo' => $old !== null,
            ...($confirmada ? ['confirmada' => true, 'archivo_anterior' => $old] : [])]);

        return response()->json(['success' => true, 'message' => 'Archivo del acta guardado.', 'data' => ActaPresenter::forPage($model)]);
    }

    // A borrador's original can always be replaced; a confirmed acta's only with edit.actas (otherwise 422, as before).
    // Returns whether the acta is confirmed.
    public static function assertAttachable(EventActa $acta, Request $request): bool
    {
        if ($acta->isDraft()) {
            return false;
        }
        if (! $request->user()->hasPermission('edit.actas')) {
            ActaService::assertDraft($acta);
        }

        return true;
    }

    // GET /eventos/{id}/actas/{acta}/archivo
    public function file(Request $request, string $id, string $acta): StreamedResponse
    {
        $event = $this->findEvent($id);
        $model = $this->findActa($event, $acta);
        abort_unless($model->archivo_path && Storage::disk(ActaFiles::DISK)->exists($model->archivo_path), 404);
        $this->audit($request, 'EVENTO_ACTA_DESCARGADA', $model, ['formato' => 'original']);

        return Storage::disk(ActaFiles::DISK)->download($model->archivo_path, ActaFiles::downloadName($model->archivo_nombre, $model->archivo_mime),
            ['Content-Type' => $model->archivo_mime, 'X-Content-Type-Options' => 'nosniff']);
    }

    // GET /eventos/{id}/actas/{acta}/acta.docx
    public function word(Request $request, string $id, string $acta, ActaDocxWriter $writer): BinaryFileResponse
    {
        $event = $this->findEvent($id);
        $model = $this->findActa($event, $acta);
        $path = $writer->build($this->payload($model));
        $this->audit($request, 'EVENTO_ACTA_DESCARGADA', $model, ['formato' => 'docx']);

        return response()->download($path, $this->filename($model, 'docx'), ['Content-Type' => ActaFiles::DOCX])->deleteFileAfterSend();
    }

    // GET /eventos/{id}/actas/{acta}/acta.pdf
    public function pdf(Request $request, string $id, string $acta): HttpResponse
    {
        $event = $this->findEvent($id);
        $model = $this->findActa($event, $acta);
        $this->audit($request, 'EVENTO_ACTA_DESCARGADA', $model, ['formato' => 'pdf']);

        return Pdf::loadView('eventos.acta', ['acta' => $this->payload($model)])->setPaper('letter')
            ->download($this->filename($model, 'pdf'));
    }

    public function payload(EventActa $acta): array
    {
        return ActaPresenter::payload($acta);
    }

    private function page(CampaignEvent $event, ?EventActa $acta): Response
    {
        $editable = (bool) request()->user()?->hasPermission('manage.eventos') && $this->campaign()->isOwn($event->campaign_id);
        $editConfirmed = $editable && $event->status !== 'cancelado' && $acta !== null && ! $acta->isDraft() && request()->user()->hasPermission('edit.actas');

        return Inertia::render('Eventos/Acta', [
            'evento' => [
                'id' => $event->id,
                'nombre' => $event->nombre,
                'status' => $event->status,
                'campaign' => $event->campaign ? ['id' => $event->campaign->id, 'nombre' => $event->campaign->name] : null,
                'municipio' => $event->municipio?->canonical_name,
            ],
            'acta' => $acta ? ActaPresenter::forPage($acta) : null,
            'historial' => $acta ? ActaPresenter::historial($acta) : [],
            'defaults' => $acta ? null : $this->defaults($event),
            'asistentes' => ($editable && (! $acta || $acta->isDraft())) || $editConfirmed ? $this->attendees($event) : [],
            'municipios' => app(CompromisoMunicipios::class)->options(),
            'can' => [
                'edit' => $editable && $event->status !== 'cancelado' && (! $acta || $acta->isDraft()),
                'delete' => $editable && $acta !== null && $acta->isDraft(),
                'delete_confirmed' => $editable && $acta !== null && ! $acta->isDraft() && request()->user()->hasPermission('delete.actas'),
                'edit_confirmed' => $editConfirmed,
            ],
        ]);
    }

    // What the form starts with: the event's data.
    private function defaults(CampaignEvent $event): array
    {
        $start = Carbon::parse($event->starts_at)->setTimezone(EventoController::TZ);
        $end = $event->ends_at ? Carbon::parse($event->ends_at)->setTimezone(EventoController::TZ) : null;
        $municipio = $event->municipio?->canonical_name;

        return [
            'titulo' => Str::limit(Str::upper('Acta reunión '.$event->nombre), 255, ''),
            'fecha' => $start->toDateString(),
            'municipio' => $municipio ? Str::upper($municipio) : null,
            'sitio' => $event->sitio_encuentro,
            'hora_inicio' => $start->format('H:i'),
            'hora_fin' => $end?->format('H:i'),
            'cierre' => $end ? 'Siendo las '.ActaFormat::hour($end->format('H:i')).', se dio por terminada la reunión.' : null,
        ];
    }

    // The event's attendees, to add them as participants with one click.
    private function attendees(CampaignEvent $event): array
    {
        return EventAttendee::where('event_id', $event->id)->orderBy('nombres')->orderBy('apellidos')
            ->limit(self::ASISTENTES_LIMIT)->get(['id', 'nombres', 'apellidos', 'cedula', 'celular', 'lider_id'])
            ->map(fn ($a) => [
                'id' => $a->id,
                'nombre' => trim($a->nombres.' '.$a->apellidos),
                'cedula' => $a->cedula,
                'telefono' => $a->celular,
                'lider_id' => $a->lider_id,
            ])->all();
    }

    public function findEvent(string $id, bool $write = false): CampaignEvent
    {
        abort_unless(Str::isUuid($id), 404);
        $event = CampaignEvent::with(['municipio', 'campaign'])->findOrFail($id);
        $this->authorizeCampaign($event->campaign_id, $write);
        $this->authorizeGeo($event->municipio_id);

        return $event;
    }

    private function writableEvent(string $id): CampaignEvent
    {
        $event = $this->findEvent($id, true);
        if ($event->status === 'cancelado') {
            throw ValidationException::withMessages(['evento' => 'El evento está cancelado: sus actas ya no se pueden cambiar.']);
        }

        return $event;
    }

    public function findActa(CampaignEvent $event, string $acta): EventActa
    {
        abort_unless(Str::isUuid($acta), 404);

        return EventActa::where('event_id', $event->id)->findOrFail($acta);
    }

    private function filename(EventActa $acta, string $extension): string
    {
        return 'acta-'.(Str::slug(Str::limit($acta->titulo, 60, '')) ?: 'reunion').'.'.$extension;
    }

    private function sizes(EventActa $acta): array
    {
        return ['participantes' => $acta->participantes()->count(), 'compromisos' => $acta->compromisos()->count()];
    }

    public static function summary(array $counts): string
    {
        $parts = ['Acta confirmada.'];
        if ($counts['participantes'] > 0) {
            $parts[] = "{$counts['participantes']} participantes: {$counts['vinculados']} ya estaban en Votantes, {$counts['fichas_creadas']} fichas nuevas, {$counts['asistentes_nuevos']} agregados como asistentes del evento.";
        }
        if ($counts['compromisos'] > 0) {
            $parts[] = "{$counts['compromisos']} compromisos.";
        }

        return implode(' ', $parts);
    }

    // $quien: 'asistentes' (event) or 'miembros' (organization).
    public static function correctedSummary(array $r, string $quien): string
    {
        if (! empty($r['sin_cambios'])) {
            return 'No había cambios: el acta queda igual.';
        }
        $parts = ['Acta corregida.'];
        if ($r['participantes_agregados'] || $r['participantes_quitados']) {
            $parts[] = "{$r['participantes_agregados']} participantes agregados ({$r['fichas_creadas']} fichas nuevas, {$r['vinculados']} ya estaban en Votantes) y {$r['participantes_quitados']} quitados.";
        }
        if ($r[$quien.'_quitados']) {
            $parts[] = 'Se quitaron '.$r[$quien.'_quitados']." {$quien} que había agregado esta acta; sus fichas en Votantes se conservan.";
        }
        if ($r['compromisos_agregados'] || $r['compromisos_editados'] || $r['compromisos_quitados']) {
            $parts[] = "Compromisos: {$r['compromisos_agregados']} nuevos, {$r['compromisos_editados']} editados, {$r['compromisos_quitados']} quitados.";
        }

        return implode(' ', $parts);
    }

    public static function deletedSummary(array $counts): string
    {
        return "Acta eliminada. Se quitaron {$counts['asistentes']} asistentes y se borraron {$counts['fichas_borrar']} fichas creadas al confirmarla."
            .($counts['fichas_conservar'] ? " Se conservaron {$counts['fichas_conservar']} fichas que ya tienen otra información." : '')
            .($counts['compromisos'] ? " Se eliminaron {$counts['compromisos']} compromisos y {$counts['avances']} avances." : '');
    }

    // Counts and ids only: never names, phones or what the acta says.
    private function audit(Request $request, string $action, EventActa $acta, array $metadata): void
    {
        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => $action,
            'entity_type' => 'evento',
            'entity_id' => $acta->event_id,
            'metadata' => ['acta_id' => $acta->id, ...$metadata],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
