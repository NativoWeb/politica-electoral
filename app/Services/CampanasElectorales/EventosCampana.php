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
// Attendee counts by territory are hidden from 1 to k-1 (null); events and compromisos are activities, without k.
class EventosCampana
{
    public const NOTA = 'Asistentes de los eventos realizados asociados a la campaña (sin los descartados). «Nuevos» son las fichas creadas desde el evento. Por territorio, las cifras de asistentes de 1 a 4 se muestran como «menos de 5».';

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
                $porTerritorio[(string) $r->unidad]['asistentes'] = TableroCampana::ocultar((int) $r->asistentes);
                $porTerritorio[(string) $r->unidad]['nuevos'] = TableroCampana::ocultar((int) $r->nuevos);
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

        return [
            'hay_eventos' => $realizadosN + $proximos > 0,
            'realizados' => $realizadosN,
            'proximos' => $proximos,
            'asistentes' => (int) ($totales->asistentes ?? 0),
            'personas' => (int) ($totales->personas ?? 0),
            'nuevos' => (int) ($totales->nuevos ?? 0),
            'por_aprobar' => (int) ($totales->por_aprobar ?? 0),
            'compromisos' => $porEstado + ['total' => array_sum($porEstado)],
            'por_territorio' => $porTerritorio,
            'lista' => $verEventos ? $this->lista($c) : null,
            'lista_max' => self::LISTA_MAX,
            'ver_eventos' => $verEventos,
            'k' => (int) config('campanas_electorales.tablero.k'),
            'nota' => self::NOTA,
        ];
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
