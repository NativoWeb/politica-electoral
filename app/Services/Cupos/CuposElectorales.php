<?php

namespace App\Services\Cupos;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// WHERE THE «CUPOS» OF THE 2027 CARD COME FROM: the only class that knows (docs/alcance-politico.md, «Cupos 2027: cómo reemplazar la fuente»).
// CONCEJO: the official cupos of the table `cupos_oficiales` (latest periodo) when it has any; else PROVISIONAL, the seats of the most recent
// territorial election with data (contests.seats of «Elecciones territoriales 2023»). ALCALDÍA and ASAMBLEA: always from those contests.
class CuposElectorales
{
    public const CORPORACION_CONCEJO = 'concejo';

    // [
    //   'fuente'      => text shown on the card (no final period: the card adds it),
    //   'provisional' => true while the concejo cupos are not official (the table is missing or empty),
    //   'periodo'     => periodo of the official concejo cupos, or null,
    //   'concejo'     => [municipio id => cupos] (only municipios with data),
    //   'alcaldia'    => [municipio id => cupos] (one per municipio that has an Alcaldía contest),
    //   'asamblea'    => cupos of the departmental Asamblea, or null without data,
    // ]
    // With official concejo cupos NOTHING of the concejo comes from contests: a municipio without a row has no data, as before. Alcaldía
    // (1 per municipio) and Asamblea are not provisional in practice (one seat each / 16 by constitutional mandate) although they are still
    // read from the event, so `provisional` depends only on the concejo.
    public function cupos(): array
    {
        $out = $this->desdeContests();
        $oficial = $this->oficiales();
        $resto = $out['fuente_resto'];
        unset($out['fuente_resto']);
        if ($oficial === null) {
            $out['provisional'] = true;
            $out['periodo'] = null;

            return $out;
        }
        $out['concejo'] = $oficial['concejo'];
        $out['provisional'] = false;
        $out['periodo'] = $oficial['periodo'];
        $out['fuente'] = "Cupos de concejo: oficiales (periodo {$oficial['periodo']}). ".($resto ?? 'Alcaldías y Asamblea: sin dato de cupos');

        return $out;
    }

    // The latest periodo of cupos_oficiales for the concejo: ['periodo' => ..., 'concejo' => [municipio id => cupos]], or null when the
    // table does not exist or has no concejo rows (then the provisional source applies).
    private function oficiales(): ?array
    {
        if (! Schema::hasTable('cupos_oficiales')) {
            return null;
        }
        $periodo = DB::table('cupos_oficiales')->where('corporacion', self::CORPORACION_CONCEJO)->max('periodo');
        if ($periodo === null) {
            return null;
        }

        return ['periodo' => $periodo, 'concejo' => DB::table('cupos_oficiales')->where('corporacion', self::CORPORACION_CONCEJO)->where('periodo', $periodo)
            ->where('cupos', '>', 0)->pluck('cupos', 'geographic_unit_id')->map(fn ($c) => (int) $c)->all()];
    }

    // The provisional source: contests.seats of the most recent territorial event with data (also used by the importer to compare).
    // 'fuente_resto' is only for cupos(): the sentence about Alcaldías and Asamblea once the concejo is official.
    public function desdeContests(): array
    {
        $out = ['fuente' => 'Cupos provisionales según el último evento electoral territorial con datos', 'fuente_resto' => null, 'concejo' => [], 'alcaldia' => [], 'asamblea' => null];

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
        $out['fuente_resto'] = "Alcaldías y Asamblea: según {$evento->name}";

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
