<?php

namespace App\Services\CampanasElectorales;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\MapaPoliticoController;
use App\Http\Middleware\EnsureCanWrite;
use App\Models\AuditLog;
use App\Models\ElectoralCampaign;
use App\Models\User;
use App\Support\EsLider;
use App\Support\NombreSinTildes;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// Confirmations per electoral campaign (docs/campanas-electorales.md, ADR-F7): the people of each territory of the
// board, listed to who has view.votantes, and the «Confirmado» / «Descripción» an operator marks one by one while
// calling. The universe is the one of the board: fichas of the owner group (never its subgroups), active and alive,
// inside the campaign's territory and the user's. Events never write here.
class ConfirmacionesCampana
{
    public const TABLA = 'electoral_campaign_confirmaciones';

    public const ACCION = 'electoral_campaign.confirmacion.updated';

    public const CONFLICTO = 'Otra persona cambió esta fila hace un momento: revisa antes de guardar.';

    public const POR_PAGINA = 25;

    public const HISTORIAL_MAX = 10;

    public const DESCRIPCION_MAX = 280;

    public function __construct(private readonly ElectoralCampaignAccess $access) {}

    // Fichas of the campaign's group that count on the board, with the user's territory.
    public function universo(ElectoralCampaign $c, string $alias = 'l'): Builder
    {
        $q = DB::table("lideres as {$alias}")
            ->where("{$alias}.campaign_id", $c->campaign_id)
            ->where("{$alias}.is_active", true)
            ->where(fn ($w) => $w->where("{$alias}.fallecido", false)->orWhereNull("{$alias}.fallecido"));
        $allowed = $this->access->allowedMunicipios();
        if ($allowed !== null) {
            $q->whereIn("{$alias}.geographic_unit_id", $allowed);
        }
        if ($c->scope_level === ElectoralCampaign::SCOPE_COMUNA) {
            $q->whereIn("{$alias}.comuna_id", $this->access->territoryIds($c));
        } elseif ($c->scope_level !== ElectoralCampaign::SCOPE_DEPARTMENT) {
            $q->whereIn("{$alias}.geographic_unit_id", $this->access->territorio()->municipiosDe($c->scope_level, $this->access->territoryIds($c)));
        }

        return $q;
    }

    // The row of the board the user sees for $unitId, or null.
    public function fila(ElectoralCampaign $c, string $unitId): ?array
    {
        $filas = $this->access->visibleFilas($this->access->territorio()->filas($c->scope_level, $this->access->territoryIds($c)));

        return collect($filas)->firstWhere('id', $unitId);
    }

    // A writing role (can.write), write.data, view.votantes, own group and active campaign: may mark.
    public function puedeConfirmar(ElectoralCampaign $c, ?User $user): bool
    {
        return $user !== null && in_array($user->role?->code, EnsureCanWrite::WRITE_ROLES, true)
            && $user->hasPermission('write.data') && $user->hasPermission('view.votantes')
            && $this->access->campaign()->isOwn($c->campaign_id) && $c->isActive();
    }

    public function autorizarEscritura(ElectoralCampaign $c): void
    {
        if (! $this->access->campaign()->isOwn($c->campaign_id)) {
            abort(403, ElectoralCampaignAccess::OTRO_GRUPO);
        }
        $this->access->ensureActive($c);
    }

    /**
     * One page of the people of a territory with their confirmation.
     *
     * @param  array{tipo?: ?string, estado?: ?string, sin_comuna?: bool, q?: ?string, page?: int}  $f
     */
    public function personas(ElectoralCampaign $c, array $fila, array $f): array
    {
        $q = $this->universo($c)->leftJoin(self::TABLA.' as ec', fn ($j) => $j->on('ec.lider_id', '=', 'l.id')->where('ec.electoral_campaign_id', '=', $c->id));
        if (in_array($fila['tipo'], ['comuna', 'corregimiento'], true)) {
            $q->where('l.comuna_id', $fila['id']);
        } else {
            $q->where('l.geographic_unit_id', $fila['id']);
            if (! empty($f['sin_comuna'])) {
                $q->whereNull('l.comuna_id');
            }
        }
        [$esLider, $bindings] = EsLider::sql('l');
        match ($f['tipo'] ?? null) {
            'lideres' => $q->whereRaw($esLider, $bindings),
            'votantes' => $q->whereRaw("NOT COALESCE({$esLider}, FALSE)", $bindings),
            default => null,
        };
        match ($f['estado'] ?? null) {
            'confirmados' => $q->where('ec.confirmado', true),
            'sin_confirmar' => $q->where(fn ($w) => $w->whereNull('ec.confirmado')->orWhere('ec.confirmado', false)),
            default => null,
        };
        $texto = trim((string) ($f['q'] ?? ''));
        if ($texto !== '') {
            $cedula = MapaPoliticoController::searchedCedula($texto);
            if ($cedula !== null) {
                strlen($cedula) >= MapaPoliticoController::CEDULA_PREFIX_MIN
                    ? $q->where('l.cedula', 'like', $cedula.'%')
                    : $q->where('l.cedula', $cedula);
            } else {
                NombreSinTildes::where($q, 'l.nombre', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $texto).'%');
            }
        }

        $total = (clone $q)->count();
        // A page past the end (an old URL, or fewer people after a filter) shows the last one.
        $page = min(max(1, (int) ($f['page'] ?? 1)), max(1, (int) ceil($total / self::POR_PAGINA)));
        // The columns of the Mapa Político table: municipio (the ficha's text, else its unit), tipo, cargo, partido and
        // the star. Who reaches this list already has view.votantes; an event attendee reads as a lider without
        // view.eventos, as in the Mapa Político.
        $rows = $q->leftJoin('users as u', 'u.id', '=', 'ec.confirmado_por')
            ->leftJoin('geographic_units as gu', 'gu.id', '=', 'l.geographic_unit_id')
            ->orderBy('l.nombre')->orderBy('l.id')
            ->offset(($page - 1) * self::POR_PAGINA)->limit(self::POR_PAGINA)
            ->selectRaw("l.id, l.nombre, l.cedula, l.telefono, l.barrio, l.puesto_votacion, l.geographic_unit_id, l.comuna_id, {$esLider} AS es_lider", $bindings)
            ->addSelect(['l.tipo', 'l.cargo', 'l.partido', 'l.destacado', 'l.municipio', 'gu.canonical_name as unidad_nombre'])
            ->addSelect(['ec.confirmado', 'ec.descripcion', 'ec.confirmado_at', 'ec.version', 'u.name as confirmado_por_nombre'])
            ->get();
        $veEventos = MapaPoliticoController::seesEventos();

        return [
            'data' => $rows->map(fn ($r) => self::persona($r, $veEventos))->all(),
            'meta' => ['total' => $total, 'page' => $page, 'per_page' => self::POR_PAGINA],
        ];
    }

    // A ficha the user may confirm in this campaign (universe + territory), or 404.
    public function ficha(ElectoralCampaign $c, string $liderId): object
    {
        $ficha = Str::isUuid($liderId)
            ? $this->universo($c)->where('l.id', $liderId)->first(['l.id', 'l.nombre', 'l.geographic_unit_id', 'l.comuna_id'])
            : null;
        abort_if($ficha === null, 404);

        return $ficha;
    }

    /**
     * Saves confirmado and/or descripcion (a missing key = no change). Same values as stored = nothing written (a
     * double click); a $version different from the stored one = 409 without changes.
     *
     * @param  array{confirmado?: bool, descripcion?: ?string}  $cambios
     */
    public function guardar(ElectoralCampaign $c, object $ficha, array $cambios, ?int $version, User $user): array
    {
        if (array_key_exists('descripcion', $cambios)) {
            $d = trim(preg_replace('/\s+/u', ' ', (string) $cambios['descripcion']));
            $cambios['descripcion'] = $d === '' ? null : $d;
        }

        return DB::transaction(function () use ($c, $ficha, $cambios, $version, $user) {
            $now = now();
            // No row yet and nothing but the defaults asked for (not confirmed, no description): nothing to write.
            $existe = DB::table(self::TABLA)->where('electoral_campaign_id', $c->id)->where('lider_id', $ficha->id)->exists();
            if (! $existe && ! ($cambios['confirmado'] ?? false) && ($cambios['descripcion'] ?? null) === null) {
                return ['cambio' => false, 'fila' => $this->filaGuardada($c, $ficha->id)];
            }
            DB::table(self::TABLA)->insertOrIgnore([
                'id' => (string) Str::uuid(), 'electoral_campaign_id' => $c->id, 'lider_id' => $ficha->id,
                'confirmado' => false, 'version' => 0, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $row = DB::table(self::TABLA)->where('electoral_campaign_id', $c->id)->where('lider_id', $ficha->id)->lockForUpdate()->first();

            $antes = ['confirmado' => (bool) $row->confirmado, 'descripcion' => $row->descripcion];
            $despues = array_merge($antes, array_intersect_key($cambios, $antes));
            if (array_key_exists('confirmado', $cambios)) {
                $despues['confirmado'] = (bool) $cambios['confirmado'];
            }
            if ($despues === $antes) {
                return ['cambio' => false, 'fila' => $this->filaGuardada($c, $ficha->id)];
            }
            if ($version !== null && $version !== (int) $row->version) {
                throw new BusinessRuleException(self::CONFLICTO, 409);
            }

            $upd = ['descripcion' => $despues['descripcion'], 'confirmado' => $despues['confirmado'], 'version' => (int) $row->version + 1,
                'updated_by' => $user->id, 'updated_at' => $now];
            if ($despues['confirmado'] !== $antes['confirmado']) {
                $upd['confirmado_por'] = $despues['confirmado'] ? $user->id : null;
                $upd['confirmado_at'] = $despues['confirmado'] ? self::instante($now) : null;
            }
            DB::table(self::TABLA)->where('id', $row->id)->update($upd);

            AuditLog::create([
                'user_id' => $user->id,
                'action' => self::ACCION,
                'entity_type' => 'electoral_campaign',
                'entity_id' => $c->id,
                'metadata' => ['name' => $c->name, 'lider_id' => $ficha->id, 'unidad' => $ficha->comuna_id ?? $ficha->geographic_unit_id],
                'before_state' => $antes,
                'after_state' => $despues,
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            return ['cambio' => true, 'fila' => $this->filaGuardada($c, $ficha->id)];
        });
    }

    private function filaGuardada(ElectoralCampaign $c, string $liderId): array
    {
        $r = DB::table(self::TABLA.' as ec')->leftJoin('users as u', 'u.id', '=', 'ec.confirmado_por')
            ->where('ec.electoral_campaign_id', $c->id)->where('ec.lider_id', $liderId)
            ->first(['ec.lider_id', 'ec.confirmado', 'ec.descripcion', 'ec.confirmado_at', 'ec.version', 'u.name as confirmado_por_nombre']);

        return [
            'id' => $liderId,
            'confirmado' => (bool) ($r->confirmado ?? false),
            'descripcion' => $r->descripcion ?? null,
            'confirmado_por_nombre' => ($r->confirmado ?? false) ? $r->confirmado_por_nombre : null,
            'confirmado_at' => ($r->confirmado ?? false) ? self::iso($r->confirmado_at) : null,
            'version' => (int) ($r->version ?? 0),
        ];
    }

    // Confirmed people per unit of $filas (municipio by geographic_unit_id, comuna by comuna_id): id => {total, lideres}.
    public function conteos(ElectoralCampaign $c, array $filas): array
    {
        $out = [];
        foreach ($filas as $f) {
            $out[$f['id']] = ['total' => 0, 'lideres' => 0];
        }
        $municipios = array_values(array_unique(array_column($filas, 'municipio_id')));
        if (! $municipios || ! Schema::hasTable(self::TABLA)) {
            return $out;
        }
        [$esLider, $bindings] = EsLider::sql('l');
        $rows = $this->universo($c)
            ->join(self::TABLA.' as ec', 'ec.lider_id', '=', 'l.id')
            ->where('ec.electoral_campaign_id', $c->id)->where('ec.confirmado', true)
            ->whereIn('l.geographic_unit_id', $municipios)
            ->groupBy('l.geographic_unit_id', 'l.comuna_id')
            ->selectRaw("l.geographic_unit_id, l.comuna_id, COUNT(*) AS total, SUM(CASE WHEN {$esLider} THEN 1 ELSE 0 END) AS lideres", $bindings)
            ->get();
        foreach ($rows as $r) {
            foreach (array_unique([$r->geographic_unit_id, $r->comuna_id]) as $unidad) {
                if ($unidad !== null && isset($out[$unidad])) {
                    $out[$unidad]['total'] += (int) $r->total;
                    $out[$unidad]['lideres'] += (int) $r->lideres;
                }
            }
        }

        return $out;
    }

    // Confirmations in force per Bogotá day of confirmado_at, for the municipios or comunas given: 'Y-m-d' => n.
    public function porDia(ElectoralCampaign $c, array $municipios, array $comunas, string $zona): array
    {
        if ((! $municipios && ! $comunas) || ! Schema::hasTable(self::TABLA)) {
            return [];
        }
        $dia = DB::connection()->getDriverName() === 'pgsql'
            ? "(ec.confirmado_at AT TIME ZONE '{$zona}')::date"
            : "date(ec.confirmado_at, '-5 hours')";
        $q = $this->universo($c)->join(self::TABLA.' as ec', 'ec.lider_id', '=', 'l.id')
            ->where('ec.electoral_campaign_id', $c->id)->where('ec.confirmado', true)->whereNotNull('ec.confirmado_at');
        $municipios ? $q->whereIn('l.geographic_unit_id', $municipios) : $q->whereIn('l.comuna_id', $comunas);

        return $q->groupByRaw($dia)->selectRaw("{$dia} AS dia, COUNT(*) AS n")->get()
            ->mapWithKeys(fn ($r) => [substr((string) $r->dia, 0, 10) => (int) $r->n])->all();
    }

    // What changes the board's numbers: every real change bumps a version, every new or removed row the count.
    public function huella(ElectoralCampaign $c): array
    {
        if (! Schema::hasTable(self::TABLA)) {
            return [0, 0];
        }
        $r = DB::table(self::TABLA)->where('electoral_campaign_id', $c->id)->selectRaw('COUNT(*) AS n, COALESCE(SUM(version), 0) AS v')->first();

        return [(int) $r->n, (int) $r->v];
    }

    // What stands today for one person in this campaign (Marly, 2026-12-04: the history shows only what is current): who
    // confirmed and when, and the description with who wrote it. What was written and later changed or deleted is never
    // shown here; audit_logs keeps it for the audit.
    public function historial(ElectoralCampaign $c, string $liderId): array
    {
        $fila = DB::table(self::TABLA.' as f')->leftJoin('users as u', 'u.id', '=', 'f.confirmado_por')
            ->where('f.electoral_campaign_id', $c->id)->where('f.lider_id', $liderId)
            ->first(['f.confirmado', 'f.confirmado_at', 'f.descripcion', 'u.name as confirmado_por']);
        $out = ['confirmado' => false, 'confirmado_por' => null, 'confirmado_at' => null, 'descripcion' => null, 'descripcion_por' => null, 'descripcion_at' => null];
        if (! $fila) {
            return $out;
        }
        $out['confirmado'] = (bool) $fila->confirmado;
        $out['confirmado_por'] = $fila->confirmado ? $fila->confirmado_por : null;
        $out['confirmado_at'] = $fila->confirmado ? self::iso($fila->confirmado_at) : null;
        $out['descripcion'] = $fila->descripcion !== null && $fila->descripcion !== '' ? $fila->descripcion : null;
        if ($out['descripcion'] !== null) {
            // The last change that touched the description is the one that wrote the current text.
            $filas = DB::table('audit_logs as a')->leftJoin('users as u', 'u.id', '=', 'a.user_id')
                ->where('a.entity_type', 'electoral_campaign')->where('a.entity_id', $c->id)->where('a.action', self::ACCION)
                ->where('a.metadata->lider_id', $liderId)
                ->orderByDesc('a.created_at')->orderByDesc('a.id')->limit(50)
                ->get(['a.created_at', 'a.before_state', 'a.after_state', 'u.name as usuario']);
            foreach ($filas as $r) {
                $antes = is_string($r->before_state) ? json_decode($r->before_state, true) : (array) $r->before_state;
                $despues = is_string($r->after_state) ? json_decode($r->after_state, true) : (array) $r->after_state;
                if (($antes['descripcion'] ?? null) !== ($despues['descripcion'] ?? null)) {
                    $out['descripcion_por'] = $r->usuario;
                    $out['descripcion_at'] = self::iso($r->created_at);

                    break;
                }
            }
        }

        return $out;
    }

    // Unifying two fichas (MergeLideres): the confirmations of the one that goes pass to the one that stays. Both with a
    // row in the same campaign: confirmed if either was (the oldest confirmation wins) and the descriptions joined.
    public static function unificar(string $dropId, string $keepId): void
    {
        if (! Schema::hasTable(self::TABLA)) {
            return;
        }
        $now = now();
        foreach (DB::table(self::TABLA)->where('lider_id', $dropId)->lockForUpdate()->get() as $drop) {
            $keep = DB::table(self::TABLA)->where('lider_id', $keepId)->where('electoral_campaign_id', $drop->electoral_campaign_id)->lockForUpdate()->first();
            if (! $keep) {
                DB::table(self::TABLA)->where('id', $drop->id)->update(['lider_id' => $keepId, 'version' => (int) $drop->version + 1, 'updated_at' => $now]);

                continue;
            }
            $confirmados = array_values(array_filter([$keep, $drop], fn ($r) => (bool) $r->confirmado));
            $cuando = fn ($r) => $r->confirmado_at === null ? PHP_INT_MAX : Carbon::parse($r->confirmado_at)->getTimestamp();
            usort($confirmados, fn ($a, $b) => $cuando($a) <=> $cuando($b));
            $primero = $confirmados[0] ?? null;
            $descripciones = array_values(array_unique(array_filter([$keep->descripcion, $drop->descripcion], fn ($d) => $d !== null && $d !== '')));
            DB::table(self::TABLA)->where('id', $keep->id)->update([
                'confirmado' => $primero !== null,
                'confirmado_por' => $primero?->confirmado_por,
                'confirmado_at' => $primero?->confirmado_at,
                'descripcion' => $descripciones ? mb_substr(implode(' · ', $descripciones), 0, self::DESCRIPCION_MAX) : null,
                'version' => max((int) $keep->version, (int) $drop->version) + 1,
                'updated_at' => $now,
            ]);
            DB::table(self::TABLA)->where('id', $drop->id)->delete();
        }
    }

    private static function persona(object $r, bool $veEventos): array
    {
        $confirmado = (bool) ($r->confirmado ?? false);
        $municipio = trim((string) ($r->municipio ?? ''));

        return [
            'id' => $r->id, 'nombre' => $r->nombre, 'cedula' => $r->cedula, 'celular' => $r->telefono, 'barrio' => $r->barrio,
            'puesto_votacion' => $r->puesto_votacion, 'es_lider' => (bool) $r->es_lider,
            'municipio' => $municipio !== '' ? $municipio : $r->unidad_nombre,
            'tipo' => MapaPoliticoController::liderTipoLabel($r->tipo, $veEventos),
            'cargo' => $r->cargo, 'partido' => $r->partido, 'destacado' => (bool) $r->destacado,
            'confirmado' => $confirmado, 'descripcion' => $r->descripcion,
            'confirmado_por_nombre' => $confirmado ? $r->confirmado_por_nombre : null,
            'confirmado_at' => $confirmado ? self::iso($r->confirmado_at) : null,
            'version' => (int) ($r->version ?? 0),
        ];
    }

    // UTC with its offset, so PostgreSQL (timestamptz) and SQLite read the same instant whatever the session zone.
    private static function instante(Carbon $t): string
    {
        return $t->copy()->utc()->format('Y-m-d H:i:sP');
    }

    private static function iso(mixed $v): ?string
    {
        return $v === null || $v === '' ? null : Carbon::parse($v)->utc()->toIso8601String();
    }
}
