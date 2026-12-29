<?php

namespace App\Http\Middleware;

use App\Models\AuditLog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class AuditActivity
{
    private const ENTITY_MAP = [
        'lider' => 'lider',
        'persona' => 'persona',
        'votantes' => 'votante',
        'users' => 'usuario',
        'usuarios' => 'usuario',
        'partidos' => 'partido',
        'territorio' => 'territorio',
        'catalogos' => 'catalogo',
        'elecciones' => 'eleccion',
        'nexo' => 'nexo',
        'referido' => 'referido',
        'contactos' => 'contacto',
        'whatsapp' => 'whatsapp',
        'cargos' => 'cargo',
        'seguimientos' => 'seguimiento',
        'campaigns' => 'campana',
        'campanas' => 'campana',
        'eventos' => 'evento',
        'asistentes' => 'evento_asistente',
        'importar' => 'evento_importacion',
        'empresarios' => 'organizacion',
        'ayudas' => 'ayuda',
        'configuracion' => 'configuracion',
    ];

    // Request attributes a controller may set with the changed fields (previous / new values); masked by AuditLog.
    public const BEFORE_STATE = 'audit.before_state';

    public const AFTER_STATE = 'audit.after_state';

    // Excel imports of attendees: the corrected cells (names included) never reach the log, only which fields changed.
    private const IMPORT_KEYS = ['columnas', 'decision', 'declaracion'];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        try {
            if (! in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'])) {
                return $response;
            }

            $user = $request->user();
            if (! $user) {
                return $response;
            }

            if (! $response->isSuccessful() && ! $response->isRedirection()) {
                return $response;
            }

            $routeName = $request->route()?->getName();
            // Reportes: downloads write their own row (DescargaGuard); counting, listing and the plan of a split Excel are reads (one per chip tapped).
            if (str_starts_with((string) $routeName, 'reportes.descargar.') || in_array($routeName, ['reportes.conteo', 'reportes.lista', 'reportes.personas.plan-excel-referidos'], true)) {
                return $response;
            }
            $action = $request->method().' '.($routeName ?: $request->path());

            $entityType = $this->resolveEntityType($routeName, $request->path());
            $entityId = $this->resolveEntityId($request);

            AuditLog::create([
                'user_id' => $user->id,
                'action' => Str::limit($action, 80, ''),
                'entity_type' => Str::limit($entityType, 80, ''),
                'entity_id' => $entityId,
                'metadata' => $this->metadata($request),
                'before_state' => $request->attributes->get(self::BEFORE_STATE) ?: null,
                'after_state' => $request->attributes->get(self::AFTER_STATE) ?: null,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'correlation_id' => $this->correlationId($request),
            ]);
        } catch (\Throwable) {
            // Never interrupt the response
        }

        return $response;
    }

    private function metadata(Request $request): array
    {
        $data = $request->except([
            'password', 'password_confirmation', '_token', '_method',
            'current_password', 'new_password', 'new_password_confirmation',
        ]);

        // WhatsApp linking: the one-time code is a credential and is never stored.
        if ($request->is('perfil/whatsapp*', 'api/agent/*/link')) {
            unset($data['code']);
        }

        if (str_starts_with((string) $request->route()?->getName(), 'eventos.importar.')) {
            $kept = array_intersect_key($data, array_flip(self::IMPORT_KEYS));
            $fields = array_values(array_diff(array_keys($data), self::IMPORT_KEYS));

            return $fields === [] ? $kept : $kept + ['campos' => $fields];
        }

        // Empresarios y gremios: only which fields were sent (names of representatives, members and actas never reach the log).
        if (str_starts_with((string) $request->route()?->getName(), 'empresarios.')) {
            return ['campos' => array_keys($data)];
        }

        // Ayudas y traslados: only which fields were sent; names, cédula, phones, descripción, detalle and notas never reach the log.
        if (str_starts_with((string) $request->route()?->getName(), 'ayudas.')) {
            return ['campos' => array_keys($data)];
        }

        // Actas of events (participants' names, what the acta says) and attendee correction: only which fields were sent,
        // never the names, phones, address or texts. The actas of organizations are covered by empresarios.* above.
        if (str_starts_with((string) $request->route()?->getName(), 'eventos.actas.') || $request->route()?->getName() === 'eventos.asistentes.update') {
            return ['campos' => array_keys($data)];
        }

        // Personal data (cedula, phones, email, address...) is masked by AuditLog on insert, see config/audit.php.
        return $data;
    }

    // Only a well-formed UUID is stored, so callers cannot write arbitrary text into the audit trail.
    private function correlationId(Request $request): ?string
    {
        $value = $request->header('X-Correlation-Id');

        return is_string($value) && Str::isUuid($value) ? strtolower($value) : null;
    }

    private function resolveEntityType(?string $routeName, string $path): string
    {
        if ($routeName) {
            $segments = explode('.', $routeName);
            foreach (array_reverse($segments) as $segment) {
                if (isset(self::ENTITY_MAP[$segment])) {
                    return self::ENTITY_MAP[$segment];
                }
            }
            // Second pass: check if any segment contains a map key
            foreach ($segments as $segment) {
                foreach (self::ENTITY_MAP as $key => $value) {
                    if (str_contains($segment, $key)) {
                        return $value;
                    }
                }
            }
        }

        // Fallback: extract from URI path segments
        $parts = array_filter(explode('/', $path));
        foreach ($parts as $part) {
            if (isset(self::ENTITY_MAP[$part])) {
                return self::ENTITY_MAP[$part];
            }
        }

        return 'system';
    }

    private function resolveEntityId(Request $request): ?string
    {
        $params = $request->route()?->parameters() ?? [];

        foreach ($params as $value) {
            if (is_string($value) && Str::isUuid($value)) {
                return $value;
            }
        }

        return null;
    }
}
