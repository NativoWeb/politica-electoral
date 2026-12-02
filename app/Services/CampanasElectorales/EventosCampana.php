<?php

namespace App\Services\CampanasElectorales;

use App\Actions\Eventos\SyncElectoralCampaigns;
use App\Models\ElectoralCampaign;
use App\Models\EventCompromiso;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// Figures of the events associated with an electoral campaign (docs/campanas-electorales.md, fase D), for the
// campaign's board. Only events of the campaign's own group, not deleted nor cancelled, inside the user's territory.
// Realizados: started already; próximos: still to come. Attendees never count as confirmed nor as registered fichas:
// «nuevos» are the fichas created from the event (link_status aprobado), «por aprobar» the pendiente ones.
// Person counts (attendees, nuevos, por aprobar, personas) are hidden from 1 to k-1 (null), in the totals too, with
// secondary suppression so that no hidden figure can be worked out by subtraction (suprimir). Events and compromisos
// are activities: always exact.
class EventosCampana
{
    public const NOTA = 'Asistentes de los eventos realizados asociados a la campaña (sin los descartados). «Nuevos» son las fichas creadas desde el evento. Las cifras de personas de 1 a 4, y las que permitirían deducirlas, se muestran como «menos de 5».';

    public const LISTA_MAX = 50;

    public function __construct(private readonly ElectoralCampaignAccess $access) {}

    public function datos(ElectoralCampaign $c): array
    {
        $realizados = $this->eventos($c)->where('e.starts_at', '<=', now());
        $proximos = $this->eventos($c)->where('e.starts_at', '>', now())->count();

        $eventosPorMunicipio = (clone $realizados)->groupBy('e.municipio_id')
            ->selectRaw('e.municipio_id as unidad, COUNT(*) as n')->pluck('n', 'unidad');

        $asistentes = $this->asistentes($realizados);
        $totales = (clone $asistentes)->selectRaw(
            "COUNT(*) as asistentes,
            COUNT(DISTINCT COALESCE(CAST(a.lider_id AS TEXT), a.cedula, CAST(a.id AS TEXT))) as personas,
            SUM(CASE WHEN a.link_status = 'aprobado' THEN 1 ELSE 0 END) as nuevos,
            SUM(CASE WHEN a.link_status = 'pendiente' THEN 1 ELSE 0 END) as por_aprobar"
        )->first();
        $sumas = "COUNT(*) as asistentes, SUM(CASE WHEN a.link_status = 'aprobado' THEN 1 ELSE 0 END) as nuevos";
        $porMunicipio = (clone $asistentes)->groupBy('ev.municipio_id')->selectRaw("ev.municipio_id as unidad, {$sumas}")->get();
        $porComuna = (clone $asistentes)->whereNotNull('a.comuna_id')->groupBy('a.comuna_id')->selectRaw("a.comuna_id as unidad, {$sumas}")->get();

        $compromisos = DB::table('event_compromisos as k')
            ->joinSub((clone $realizados)->select('e.id', 'e.municipio_id'), 'ev', 'ev.id', '=', 'k.event_id')
            ->groupByRaw('COALESCE(k.geographic_unit_id, ev.municipio_id), k.estado')
            ->selectRaw('COALESCE(k.geographic_unit_id, ev.municipio_id) as unidad, k.estado, COUNT(*) as n')
            ->get();

        $ids = collect([...$eventosPorMunicipio->keys(), ...$porMunicipio->pluck('unidad'), ...$porComuna->pluck('unidad'), ...$compromisos->pluck('unidad')])
            ->filter()->map(fn ($id) => (string) $id)->unique()->values()->all();
        $unidades = $ids === [] ? collect() : DB::table('geographic_units')->whereIn('id', $ids)->get(['id', 'canonical_name', 'type', 'parent_id'])->keyBy('id');

        $porTerritorio = [];
        $fila = function (string $id) use (&$porTerritorio, $unidades): ?string {
            $u = $unidades->get($id);
            if (! $u || ! $this->enTerritorio($u)) {
                return null;
            }
            $esComuna = in_array($u->type, ['comuna', 'corregimiento'], true);
            $porTerritorio[$id] ??= [
                'id' => $id, 'nombre' => $u->canonical_name, 'tipo' => $u->type, 'municipio_id' => $esComuna ? $u->parent_id : $id,
                'eventos' => $esComuna ? null : 0, 'asistentes' => 0, 'nuevos' => 0, 'compromisos' => 0,
                'asistentes_reservado' => false, 'nuevos_reservado' => false,
            ];

            return $id;
        };
        foreach ($eventosPorMunicipio as $id => $n) {
            if ($id && $fila((string) $id)) {
                $porTerritorio[(string) $id]['eventos'] = (int) $n;
            }
        }
        foreach ([...$porMunicipio, ...$porComuna] as $r) {
            if ($r->unidad && $fila((string) $r->unidad)) {
                $porTerritorio[(string) $r->unidad]['asistentes'] = (int) $r->asistentes;
                $porTerritorio[(string) $r->unidad]['nuevos'] = (int) $r->nuevos;
            }
        }
        $porEstado = array_fill_keys(EventCompromiso::ESTADOS, 0);
        foreach ($compromisos as $r) {
            if ($r->unidad && $fila((string) $r->unidad)) {
                $porTerritorio[(string) $r->unidad]['compromisos'] += (int) $r->n;
                $porEstado[$r->estado] = ($porEstado[$r->estado] ?? 0) + (int) $r->n;
            }
        }

        $verEventos = $this->veEventos();
        $realizadosN = (int) $eventosPorMunicipio->sum();
        // null with «reservado» = hidden by the secondary suppression (the figure is 5 or more); null alone = 1 to 4.
        $k = (int) config('campanas_electorales.tablero.k');
        $total = [];
        $reservados = [];
        foreach (['asistentes', 'nuevos'] as $campo) {
            $exacto = (int) ($totales->{$campo} ?? 0);
            [$visibles, $total[$campo]] = self::suprimir($porTerritorio, $campo, $exacto);
            $reservados[$campo] = $total[$campo] === null && $exacto >= $k;
            foreach ($visibles as $id => $v) {
                $porTerritorio[$id]["{$campo}_reservado"] = $v === null && $porTerritorio[$id][$campo] >= $k;
                $porTerritorio[$id][$campo] = $v;
            }
        }

        return [
            'hay_eventos' => $realizadosN + $proximos > 0,
            'realizados' => $realizadosN,
            'proximos' => $proximos,
            'asistentes' => $total['asistentes'],
            'personas' => TableroCampana::ocultar((int) ($totales->personas ?? 0)),
            'nuevos' => $total['nuevos'],
            'por_aprobar' => TableroCampana::ocultar((int) ($totales->por_aprobar ?? 0)),
            'reservados' => $reservados,
            'compromisos' => $porEstado + ['total' => array_sum($porEstado)],
            'por_territorio' => $porTerritorio,
            'lista' => $verEventos ? $this->lista($c) : null,
            'lista_max' => self::LISTA_MAX,
            'ver_eventos' => $verEventos,
            'k' => $k,
            'nota' => self::NOTA,
        ];
    }

    // What may be shown of $campo: [id => int|null, total int|null]. Primary: 1 to k-1 hidden. Secondary, level by level
    // (the comunas of each municipio under the municipio, then the municipios under the total): when exactly one cell of
    // a level is hidden, the smallest visible non-zero one is hidden too; with none left to hide, the level's total is
    // hidden instead. The comunas go first, so a municipio hidden there is a hidden cell of the municipios' level.
    public static function suprimir(array $filas, string $campo, int $total): array
    {
        $exactos = array_map(fn ($f) => (int) $f[$campo], $filas);
        $visibles = array_map(fn ($n) => TableroCampana::ocultar($n), $exactos);
        $totalVisible = TableroCampana::ocultar($total);
        $municipios = array_keys(array_filter($filas, fn ($f) => $f['municipio_id'] === $f['id']));

        foreach ($municipios as $m) {
            $comunas = array_keys(array_filter($filas, fn ($f) => $f['municipio_id'] === $m && $f['id'] !== $m));
            if ($comunas !== []) {
                $padre = $visibles[$m];
                self::nivel($visibles, $exactos, $comunas, $padre);
                $visibles[$m] = $padre;
            }
        }
        // Comunas whose municipio has no row of its own (not expected): their own level under the total.
        $sueltas = array_keys(array_filter($filas, fn ($f) => $f['municipio_id'] !== $f['id'] && ! isset($filas[$f['municipio_id']])));
        self::nivel($visibles, $exactos, [...$municipios, ...$sueltas], $totalVisible);

        return [$visibles, $totalVisible];
    }

    private static function nivel(array &$visibles, array $exactos, array $ids, ?int &$padre): void
    {
        $ocultas = array_filter($ids, fn ($id) => $visibles[$id] === null && $exactos[$id] > 0);
        if (count($ocultas) !== 1) {
            return;
        }
        $candidatas = array_filter($ids, fn ($id) => $visibles[$id] !== null && $exactos[$id] > 0);
        if ($candidatas === []) {
            $padre = null;

            return;
        }
        usort($candidatas, fn ($a, $b) => $exactos[$a] <=> $exactos[$b] ?: strcmp($a, $b));
        $visibles[$candidatas[0]] = null;
    }

    // The associated events the user sees: own group of the campaign, not deleted, not cancelled, in their territory.
    private function eventos(ElectoralCampaign $c): Builder
    {
        $allowed = $this->access->allowedMunicipios();

        return DB::table(SyncElectoralCampaigns::TABLE.' as ece')
            ->join('events as e', 'e.id', '=', 'ece.event_id')
            ->where('ece.electoral_campaign_id', $c->id)
            ->where('e.campaign_id', $c->campaign_id)
            ->whereNull('e.deleted_at')
            ->where('e.status', '<>', 'cancelado')
            ->when($allowed !== null, fn ($q) => $q->whereIn('e.municipio_id', $allowed));
    }

    private function asistentes(Builder $eventos): Builder
    {
        return DB::table('event_attendees as a')
            ->joinSub((clone $eventos)->select('e.id', 'e.municipio_id'), 'ev', 'ev.id', '=', 'a.event_id')
            ->where('a.link_status', '<>', 'descartado');
    }

    // A municipio of the user's territory, or a comuna below one.
    private function enTerritorio(object $unidad): bool
    {
        $allowed = $this->access->allowedMunicipios();

        return $allowed === null || in_array($unidad->id, $allowed, true) || in_array($unidad->parent_id, $allowed, true);
    }

    private function veEventos(): bool
    {
        $user = $this->access->user();

        return $user !== null && ($user->hasPermission('view.eventos') || $user->hasPermission('manage.eventos'));
    }

    // The latest associated events (realizados and próximos) with their attendees, only for who sees Eventos.
    private function lista(ElectoralCampaign $c): array
    {
        $rows = $this->eventos($c)
            ->leftJoin('geographic_units as m', 'm.id', '=', 'e.municipio_id')
            ->orderByDesc('e.starts_at')->orderBy('e.id')->limit(self::LISTA_MAX)
            ->get(['e.id', 'e.nombre', 'e.starts_at', 'e.status', 'm.canonical_name as municipio']);
        $asistentes = $rows->isEmpty() ? collect() : DB::table('event_attendees')->whereIn('event_id', $rows->pluck('id'))
            ->where('link_status', '<>', 'descartado')->groupBy('event_id')->selectRaw('event_id, COUNT(*) as n')->pluck('n', 'event_id');
        $now = now();

        return $rows->map(fn ($e) => [
            'id' => $e->id,
            'nombre' => $e->nombre,
            'fecha' => $e->starts_at ? Carbon::parse($e->starts_at, 'UTC')->toIso8601String() : null,
            'municipio' => $e->municipio,
            'realizado' => $e->starts_at !== null && Carbon::parse($e->starts_at, 'UTC')->lte($now),
            'asistentes' => (int) ($asistentes[$e->id] ?? 0),
        ])->all();
    }
}
