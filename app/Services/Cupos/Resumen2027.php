<?php

namespace App\Services\Cupos;

// The «cupos 2027» card of the Mapa Político (docs/alcance-politico.md, «Cupos 2027»): for each cargo of 2027, how many places there are
// and how many the group already has. Pure arithmetic over what the controller counted and what CuposElectorales says.
class Resumen2027
{
    public function __construct(private readonly CuposElectorales $fuente) {}

    // $conteos: clave (alcaldia, concejo, asamblea, edil, directorio) => [municipio id ('' = without) => number of active fichas with that
    //   cargo 2027, each ficha once]; they are the fichas the user can see (territory and grupo).
    // $municipios: ids of the municipios of the scope (the filter of the page, or every one the user sees).
    // $santander: ids of every Santander municipio the user sees (the Asamblea counts only those).
    // $limitado: the user has a territory: what they see of the Asamblea is only part of the group's (parcial).
    // $alcance: ['tipo' => departamento|provincia|municipio, 'nombre' => ...].
    // A line without data (no contest to take the cupos from) has cupos, faltan and excedido null and sin_dato true: never a 0 that reads as data.
    public function construir(array $conteos, array $municipios, array $alcance, array $santander, bool $limitado): array
    {
        $cupos = $this->fuente->cupos();
        $enAlcance = array_flip($municipios);
        $suma = fn (string $clave) => array_sum(array_intersect_key($conteos[$clave] ?? [], $enAlcance));
        $linea = fn (string $clave, string $etiqueta, string $unidad, ?int $total, int $tenemos, bool $parcial = false, array $extra = []) => [
            'clave' => $clave, 'etiqueta' => $etiqueta, 'unidad' => $unidad,
            'cupos' => $total, 'tenemos' => $tenemos,
            'faltan' => $total === null || $parcial ? null : max(0, $total - $tenemos),
            'excedido' => $total === null || $parcial ? null : max(0, $tenemos - $total),
            'sin_dato' => $total === null, 'parcial' => $parcial,
        ] + $extra;

        $conContestConcejo = array_intersect_key($cupos['concejo'], $enAlcance);
        $conContestAlcaldia = array_intersect_key($cupos['alcaldia'], $enAlcance);
        $asamblea = array_sum(array_intersect_key($conteos['asamblea'] ?? [], array_flip($santander)));

        // Numerator and denominator over the same municipios: the ones that have a contest. The candidates of the others are apart
        // (sin_cupo_candidatos). If NONE has a contest the line is sin_dato and tenemos is everything the scope has.
        $sumaEn = fn (string $clave, array $ids) => array_sum(array_intersect_key($conteos[$clave] ?? [], array_flip($ids)));
        $idsConcejo = array_keys($conContestConcejo);
        $idsAlcaldia = array_keys($conContestAlcaldia);
        $cuposConcejo = $conContestConcejo === [] ? null : array_sum($conContestConcejo);
        $cuposAlcaldia = $conContestAlcaldia === [] ? null : count($conContestAlcaldia);
        $tenemosConcejo = $cuposConcejo === null ? $suma('concejo') : $sumaEn('concejo', $idsConcejo);
        $sinCupoConcejo = $cuposConcejo === null ? 0 : $suma('concejo') - $tenemosConcejo;
        $cubiertos = count(array_filter($cuposAlcaldia === null ? $municipios : $idsAlcaldia, fn ($m) => ($conteos['alcaldia'][$m] ?? 0) > 0));
        // «candidatos» of the Alcaldías is the fichas of the whole scope; sin_cupo_candidatos = those in municipios without a contest.
        $sinCupoAlcaldia = $cuposAlcaldia === null ? 0 : $suma('alcaldia') - $sumaEn('alcaldia', $idsAlcaldia);

        $lineas = [
            $linea('alcaldia', 'Alcaldías', 'municipios', $cuposAlcaldia, $cubiertos, false, ['candidatos' => $suma('alcaldia'), 'sin_cupo_candidatos' => $sinCupoAlcaldia]),
            $linea('concejo', 'Concejo', 'candidatos', $cuposConcejo, $tenemosConcejo, false, ['sin_cupo_candidatos' => $sinCupoConcejo]),
            // Always the whole department: the Asamblea is elected by all of it. A limited user sees only part of the group's candidates.
            $linea('asamblea', 'Asamblea', 'candidatos', $cupos['asamblea'], $asamblea, $limitado, ['ambito' => 'departamento']),
            $linea('edil', 'Edil', 'candidatos', null, $suma('edil')),
            $linea('directorio', 'Directorio', 'candidatos', null, $suma('directorio')),
        ];
        // Edil and Directorio never have cupos by design: it is not a missing data.
        foreach ([3, 4] as $i) {
            $lineas[$i]['sin_dato'] = false;
        }

        return [
            'alcance' => $alcance,
            'fuente' => $cupos['fuente'],
            'provisional' => $cupos['provisional'],
            'incompletos' => count(array_diff($municipios, array_keys($cupos['concejo']))),
            'lineas' => $lineas,
        ];
    }
}
