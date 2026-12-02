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
// People by territory (attendees, nuevos) only for who sees Eventos (view.eventos or manage.eventos), exact: they
// already see those attendees there. Anybody else gets only the totals of people, with k (1 to 4 → null), and by
// territory only activities (events realised and to come, compromisos): a single total cannot be subtracted from.
class EventosCampana
{
    public const NOTA = 'Asistentes de los eventos realizados asociados a la campaña (sin los descartados). «Nuevos» son las fichas creadas desde el evento.';

    public const NOTA_SIN_EVENTOS = 'Las cifras de personas por territorio se ven con el permiso de Eventos; aquí solo van los totales, y de 1 a 4 se muestran como «menos de 5».';

    public const LISTA_MAX = 50;

    public function __construct(private readonly ElectoralCampaignAccess $access) {}

    public function datos(ElectoralCampaign $c): array
    {
        $verEventos = $this->veEventos();
        $personas = fn (int $n): ?int => $verEventos ? $n : TableroCampana::ocultar($n);
        $realizados = $this->eventos($c)->where('e.starts_at', '<=', now());
        $proximos = $this->eventos($c)->where('e.starts_at', '>', now());

        $porMunicipio = fn (Builder $q) => (clone $q)->groupBy('e.municipio_id')->selectRaw('e.municipio_id as unidad, COUNT(*) as n')->pluck('n', 'unidad');
        $realizadosPor = $porMunicipio($realizados);
        $proximosPor = $porMunicipio($proximos);

        $asistentes = $this->asistentes($realizados);
        $totales = (clone $asistentes)->selectRaw(
            "COUNT(*) as asistentes,
            COUNT(DISTINCT COALESCE(CAST(a.lider_id AS TEXT), a.cedula, CAST(a.id AS TEXT))) as personas,
            SUM(CASE WHEN a.link_status = 'aprobado' THEN 1 ELSE 0 END) as nuevos,
            SUM(CASE WHEN a.link_status = 'pendiente' THEN 1 ELSE 0 END) as por_aprobar"
        )->first();
        $asistentesPor = collect();
        if ($verEventos) {
            $sumas = "COUNT(*) as asistentes, SUM(CASE WHEN a.link_status = 'aprobado' THEN 1 ELSE 0 END) as nuevos";
            $asistentesPor = (clone $asistentes)->groupBy('ev.municipio_id')->selectRaw("ev.municipio_id as unidad, {$sumas}")->get()
                ->concat((clone $asistentes)->whereNotNull('a.comuna_id')->groupBy('a.comuna_id')->selectRaw("a.comuna_id as unidad, {$sumas}")->get());
        }

        $compromisos = DB::table('event_compromisos as k')
            ->joinSub((clone $realizados)->select('e.id', 'e.municipio_id'), 'ev', 'ev.id', '=', 'k.event_id')
            ->groupByRaw('COALESCE(k.geographic_unit_id, ev.municipio_id), k.estado')
            ->selectRaw('COALESCE(k.geographic_unit_id, ev.municipio_id) as unidad, k.estado, COUNT(*) as n')
            ->get();

        $ids = collect([...$realizadosPor->keys(), ...$proximosPor->keys(), ...$asistentesPor->pluck('unidad'), ...$compromisos->pluck('unidad')])
            ->filter()->map(fn ($id) => (string) $id)->unique()->values()->all();
        $unidades = $ids === [] ? collect() : DB::table('geographic_units')->whereIn('id', $ids)->get(['id', 'canonical_name', 'type', 'parent_id'])->keyBy('id');

        $porTerritorio = [];
        $fila = function (string $id) use (&$porTerritorio, $unidades, $verEventos): ?string {
            $u = $unidades->get($id);
            if (! $u || ! $this->enTerritorio($u)) {
                return null;
            }
            $esComuna = in_array($u->type, ['comuna', 'corregimiento'], true);
            $porTerritorio[$id] ??= [
                'id' => $id, 'nombre' => $u->canonical_name, 'tipo' => $u->type, 'municipio_id' => $esComuna ? $u->parent_id : $id,
                'eventos' => $esComuna ? null : 0, 'proximos' => $esComuna ? null : 0, 'compromisos' => 0,
            ] + ($verEventos ? ['asistentes' => 0, 'nuevos' => 0] : []);

            return $id;
        };
        foreach (['eventos' => $realizadosPor, 'proximos' => $proximosPor] as $campo => $conteos) {
            foreach ($conteos as $id => $n) {
                if ($id && $fila((string) $id)) {
                    $porTerritorio[(string) $id][$campo] = (int) $n;
                }
            }
        }
        foreach ($asistentesPor as $r) {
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

        $realizadosN = (int) $realizadosPor->sum();
        $proximosN = (int) $proximosPor->sum();

        return [
            'hay_eventos' => $realizadosN + $proximosN > 0,
            'realizados' => $realizadosN,
            'proximos' => $proximosN,
            'asistentes' => $personas((int) ($totales->asistentes ?? 0)),
            'personas' => $personas((int) ($totales->personas ?? 0)),
            'nuevos' => $personas((int) ($totales->nuevos ?? 0)),
            'por_aprobar' => $personas((int) ($totales->por_aprobar ?? 0)),
            'compromisos' => $porEstado + ['total' => array_sum($porEstado)],
            'por_territorio' => $porTerritorio,
            'desglose_personas' => $verEventos,
            'lista' => $verEventos ? $this->lista($c) : null,
            'lista_max' => self::LISTA_MAX,
            'ver_eventos' => $verEventos,
            'k' => (int) config('campanas_electorales.tablero.k'),
            'nota' => $verEventos ? self::NOTA : self::NOTA.' '.self::NOTA_SIN_EVENTOS,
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
