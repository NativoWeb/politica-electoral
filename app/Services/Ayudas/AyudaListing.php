<?php

namespace App\Services\Ayudas;

use App\Http\Controllers\Concerns\ScopesTerritory;
use App\Http\Controllers\EventoController;
use App\Models\Ayuda;
use App\Services\Configuracion\Catalogo;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Reads of Ayudas: the filtered query, its summary (over the whole filtered set, not only the page) and the JSON resource.
// Everything goes through AyudaScope: campaign, territory and soft delete are never optional.
class AyudaListing
{
    use ScopesTerritory;

    public const PER_PAGE = 25;

    public const SIN_MUNICIPIO = 'sin';

    public const FILTER_KEYS = ['municipio', 'estado', 'tipo', 'entidad', 'desde', 'hasta', 'q', 'prioritaria'];

    public function __construct(private AyudaScope $scope) {}

    // Sanitized filters: whatever is invalid is ignored (the screen shows everything for it), like the other listings.
    public function filters(Request $request): array
    {
        $uuid = fn ($v) => is_string($v) && Str::isUuid($v) ? $v : null;
        $date = fn ($v) => is_string($v) && Carbon::hasFormat($v, 'Y-m-d') && strtotime($v) ? $v : null;
        $code = fn ($v) => is_string($v) && preg_match('/^[a-z0-9_]{1,60}$/', $v) ? $v : null;
        $text = fn ($v) => is_string($v) && trim($v) !== '' ? Str::limit(trim($v), 100, '') : null;
        $municipio = $request->query('municipio');

        return [
            'municipio' => $municipio === self::SIN_MUNICIPIO ? self::SIN_MUNICIPIO : $uuid($municipio),
            'estado' => in_array($request->query('estado'), Ayuda::ESTADOS, true) ? $request->query('estado') : null,
            'tipo' => $code($request->query('tipo')),
            'entidad' => $code($request->query('entidad')),
            'desde' => $date($request->query('desde')),
            'hasta' => $date($request->query('hasta')),
            'q' => $text($request->query('q')),
            'prioritaria' => $request->boolean('prioritaria') ? '1' : null,
            'page' => max(1, min((int) $request->query('page', 1), 100000)),
        ];
    }

    public function filtered(array $f): Builder
    {
        $visible = $this->campaign()->visibleIds();
        $allowed = $this->allowedGeoIds();
        // The name of a linked ficha only if the user could open that ficha (visible grupo and its municipio in the territory).
        $lider = fn (string $alias, string $column) => function ($join) use ($alias, $column, $visible, $allowed) {
            $join->on("{$alias}.id", '=', $column);
            if ($visible !== null) {
                $join->whereIn("{$alias}.campaign_id", $visible);
            }
            if ($allowed !== null) {
                $join->whereIn("{$alias}.geographic_unit_id", $allowed);
            }
        };

        return $this->scope->query('a')
            ->leftJoin('geographic_units as m', 'm.id', '=', 'a.geographic_unit_id')
            ->leftJoin('geographic_units as p', 'p.id', '=', 'm.parent_id')
            ->leftJoin('lideres as sl', $lider('sl', 'a.solicitante_lider_id'))
            ->leftJoin('lideres as bl', $lider('bl', 'a.beneficiario_lider_id'))
            ->leftJoin('users as u', 'u.id', '=', 'a.created_by')
            ->when(($f['municipio'] ?? null) === self::SIN_MUNICIPIO, fn ($q) => $q->whereNull('a.geographic_unit_id'))
            ->when(($f['municipio'] ?? null) && $f['municipio'] !== self::SIN_MUNICIPIO, fn ($q) => $q->where('a.geographic_unit_id', $f['municipio']))
            ->when($f['estado'] ?? null, fn ($q, $v) => $q->where('a.estado', $v))
            ->when($f['tipo'] ?? null, fn ($q, $v) => $q->where('a.tipo', $v))
            ->when($f['entidad'] ?? null, fn ($q, $v) => $q->where('a.entidad', $v))
            ->when($f['desde'] ?? null, fn ($q, $v) => $q->where('a.fecha_solicitud', '>=', $v))
            ->when($f['hasta'] ?? null, fn ($q, $v) => $q->where('a.fecha_solicitud', '<=', $v))
            ->when($f['prioritaria'] ?? null, fn ($q) => $q->where('a.prioritaria', true))
            ->when($f['lider'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->where('a.solicitante_lider_id', $v)->orWhere('a.beneficiario_lider_id', $v)))
            ->when($f['q'] ?? null, function ($q, $v) {
                $q->where(function ($w) use ($v) {
                    foreach (['a.solicitante_nombre', 'a.beneficiario_nombre', 'a.beneficiario_cedula', 'a.descripcion'] as $column) {
                        $w->orWhere(fn ($x) => $this->whereContains($x, $column, $v));
                    }
                });
            });
    }

    // Open first, then the prioritarias, then the newest solicitud (those without date after the dated ones).
    public function rows(Builder $query): Builder
    {
        return $query->select(['a.id', 'a.campaign_id', 'a.tipo', 'a.estado', 'a.entidad', 'a.entidad_detalle', 'a.fecha_solicitud', 'a.fecha_cierre',
            'a.prioritaria', 'a.descripcion', 'a.detalle', 'a.solicitante_nombre', 'a.solicitante_telefono', 'a.solicitante_lider_id',
            'a.beneficiario_nombre', 'a.beneficiario_cedula', 'a.beneficiario_telefono', 'a.beneficiario_lider_id', 'a.created_at', 'a.updated_at',
            'a.geographic_unit_id', 'm.canonical_name as municipio', 'p.canonical_name as provincia', 'sl.nombre as solicitante_lider_nombre',
            'bl.nombre as beneficiario_lider_nombre', 'u.name as creada_por'])
            ->orderByRaw("CASE WHEN a.estado IN ('solicitada', 'en_tramite') THEN 0 ELSE 1 END")
            ->orderByDesc('a.prioritaria')
            ->orderByRaw('CASE WHEN a.fecha_solicitud IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('a.fecha_solicitud')->orderByDesc('a.created_at')->orderBy('a.id');
    }

    // {total, por_estado, por_municipio} of the whole filtered set.
    public function resumen(Builder $filtered): array
    {
        $porEstado = array_fill_keys(Ayuda::ESTADOS, 0);
        $municipios = [];
        $groups = (clone $filtered)->groupBy('a.geographic_unit_id', 'm.canonical_name', 'a.estado')
            ->selectRaw('a.geographic_unit_id as municipio_id, m.canonical_name as nombre, a.estado, count(*) as n')->get();
        foreach ($groups as $g) {
            $key = $g->municipio_id ?? '';
            $municipios[$key] ??= ['municipio_id' => $g->municipio_id, 'nombre' => $g->nombre ?? 'Sin municipio', 'total' => 0, 'por_estado' => array_fill_keys(Ayuda::ESTADOS, 0)];
            $municipios[$key]['total'] += (int) $g->n;
            $municipios[$key]['por_estado'][$g->estado] = (int) $g->n;
            $porEstado[$g->estado] = ($porEstado[$g->estado] ?? 0) + (int) $g->n;
        }
        $porMunicipio = array_values($municipios);
        usort($porMunicipio, fn ($x, $y) => [$y['total'], $x['nombre']] <=> [$x['total'], $y['nombre']]);

        return ['total' => array_sum($porEstado), 'por_estado' => $porEstado, 'por_municipio' => $porMunicipio];
    }

    public function resource(object $r): array
    {
        $label = fn (string $catalogo, ?string $codigo) => $codigo === null ? null : ['codigo' => $codigo, 'etiqueta' => Catalogo::etiqueta($catalogo, $codigo)];

        return [
            'id' => $r->id,
            'tipo' => $label('ayuda_tipos', $r->tipo),
            'estado' => ['codigo' => $r->estado, 'etiqueta' => Ayuda::LABELS[$r->estado] ?? $r->estado],
            'entidad' => $label('ayuda_entidades', $r->entidad),
            'entidad_detalle' => $r->entidad_detalle,
            'fecha_solicitud' => $r->fecha_solicitud ? substr((string) $r->fecha_solicitud, 0, 10) : null,
            'fecha_cierre' => $r->fecha_cierre ? substr((string) $r->fecha_cierre, 0, 10) : null,
            'prioritaria' => (bool) $r->prioritaria,
            'descripcion' => $r->descripcion,
            'detalle' => $r->detalle,
            'solicitante' => ['nombre' => $r->solicitante_nombre, 'telefono' => $r->solicitante_telefono,
                'lider_id' => $r->solicitante_lider_id, 'lider_nombre' => $r->solicitante_lider_nombre],
            'beneficiario' => ['nombre' => $r->beneficiario_nombre, 'cedula' => $r->beneficiario_cedula, 'telefono' => $r->beneficiario_telefono,
                'lider_id' => $r->beneficiario_lider_id, 'lider_nombre' => $r->beneficiario_lider_nombre],
            'municipio' => $r->geographic_unit_id ? ['id' => $r->geographic_unit_id, 'nombre' => $r->municipio, 'provincia' => $r->provincia] : null,
            'creada_por' => $r->creada_por,
            'creada_en' => self::iso($r->created_at),
            'actualizada_en' => self::iso($r->updated_at),
            'puede_editar' => $this->scope->editable($r),
        ];
    }

    // The bitácora of one ayuda, oldest first.
    public function seguimientos(string $ayudaId): array
    {
        return DB::table('ayuda_seguimientos as s')->leftJoin('users as u', 'u.id', '=', 's.user_id')
            ->where('s.ayuda_id', $ayudaId)->orderBy('s.created_at')->orderBy('s.id')
            ->get(['s.id', 's.nota', 's.estado_anterior', 's.estado_nuevo', 's.created_at', 'u.name as usuario'])
            ->map(fn ($s) => ['id' => $s->id, 'nota' => $s->nota, 'estado_anterior' => $s->estado_anterior, 'estado_nuevo' => $s->estado_nuevo,
                'usuario' => $s->usuario, 'creada_en' => self::iso($s->created_at)])->all();
    }

    // One ayuda of the user's scope as a resource (null outside it), with its bitácora.
    public function detail(string $id): ?array
    {
        $row = $this->rows($this->filtered(array_fill_keys(self::FILTER_KEYS, null)))->where('a.id', $id)->first();

        return $row ? $this->resource($row) + ['seguimientos' => $this->seguimientos($id)] : null;
    }

    public static function iso(mixed $value): ?string
    {
        return $value ? Carbon::parse($value, 'UTC')->setTimezone(EventoController::TZ)->toIso8601String() : null;
    }

    // The user's text is literal: "!" is the escape character (a backslash would confuse PDO's parser on PostgreSQL).
    private function whereContains($query, string $column, string $value)
    {
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], Str::lower($value)).'%';
        if (DB::connection()->getDriverName() === 'pgsql') {
            return $query->whereRaw("unaccent(LOWER({$column})) LIKE unaccent(?) ESCAPE '!'", [$like]);
        }

        return $query->whereRaw("LOWER({$column}) LIKE ? ESCAPE '!'", [$like]);
    }
}
