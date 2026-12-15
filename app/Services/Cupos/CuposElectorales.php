<?php

namespace App\Services\Cupos;

use Illuminate\Support\Facades\DB;

// WHERE THE «CUPOS» OF THE 2027 CARD COME FROM: the only class that knows. Today they are PROVISIONAL: the seats of the most recent
// territorial election with data (contests.seats of «Elecciones territoriales 2023»). When Marly's official document arrives, change
// this class to read it (docs/alcance-politico.md, «Cupos 2027: cómo reemplazar la fuente»): nothing else has to change.
class CuposElectorales
{
    // [
    //   'fuente'   => text shown on the card,
    //   'concejo'  => [municipio id => cupos] (only municipios with data),
    //   'alcaldia' => [municipio id => cupos] (one per municipio that has an Alcaldía contest),
    //   'asamblea' => cupos of the departmental Asamblea, or null without data,
    // ]
    public function cupos(): array
    {
        $out = ['fuente' => 'Cupos provisionales según el último evento electoral territorial con datos', 'concejo' => [], 'alcaldia' => [], 'asamblea' => null];

        // Among the two most recent elections with these contests, the one with MORE contests: a partial event loaded later (a few
        // municipios) must not replace the complete one. A tie goes to the most recent.
        $evento = $this->base()
            ->groupBy('e.id', 'e.name', 'e.election_date')
            ->orderByRaw('e.election_date IS NULL')->orderByDesc('e.election_date')->orderByDesc('e.id')
            ->limit(2)
            ->get(['e.id', 'e.name', DB::raw('count(*) as total')])
            ->reduce(fn ($mejor, $e) => $mejor === null || $e->total > $mejor->total ? $e : $mejor);
        if (! $evento) {
            return $out;
        }
        $out['fuente'] = 'Cupos provisionales según '.$evento->name;

        foreach ($this->base()->where('e.id', $evento->id)->get(['k.name as corporacion', 'o.name as oficina', 'c.geographic_unit_id', 'c.seats']) as $c) {
            $seats = (int) $c->seats;
            if ($c->oficina === 'Alcaldía' && $c->geographic_unit_id) {
                $out['alcaldia'][$c->geographic_unit_id] = ($out['alcaldia'][$c->geographic_unit_id] ?? 0) + max(0, $seats);
            } elseif ($c->corporacion === 'Concejo' && $c->geographic_unit_id && $seats > 0) {
                $out['concejo'][$c->geographic_unit_id] = ($out['concejo'][$c->geographic_unit_id] ?? 0) + $seats;
            } elseif ($c->corporacion === 'Asamblea' && $seats > 0) {
                $out['asamblea'] = ($out['asamblea'] ?? 0) + $seats;
            }
        }

        return $out;
    }

    private function base()
    {
        return DB::table('contests as c')
            ->join('electoral_events as e', 'e.id', '=', 'c.electoral_event_id')
            ->leftJoin('offices as o', 'o.id', '=', 'c.office_id')
            ->leftJoin('corporations as k', 'k.id', '=', 'c.corporation_id')
            ->where(fn ($q) => $q->whereIn('k.name', ['Concejo', 'Asamblea'])->orWhere('o.name', 'Alcaldía'));
    }
}
