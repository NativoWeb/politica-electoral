<?php

namespace App\Services\CampanasElectorales;

// The bottom-up sums of an elección de referencia (ADR-F6, 2026-12-03). A comuna (or a municipio without comunas) with
// figures in at least one of its puestos IS the sum of its puestos; a municipio with comunas with figures IS the sum of
// its comunas. Each field adds up the children that have it (null when none has it); «puestos» counts the puestos with
// some figure (a municipio adds up its comunas' «puestos»). A territory without children with figures keeps what was
// typed in it. A puesto without comuna in a municipio that has comunas belongs to no sum (ReferenciasService blocks it).
// The same rules live in resources/js/lib/referencias.js (sumasPantalla) for the live screen.
class SumasReferencia
{
    public const CIFRAS = ['mesas', 'habilitados', 'hombres', 'mujeres', 'votaron'];

    /**
     * @param  array<int, array<string, mixed>>  $filas  the campaign rows (TerritorioCampana::filas)
     * @param  iterable<array{id: string, municipio_id: string, comuna_id: ?string}>  $puestos  the puestos of their municipios
     * @param  array<string, array<string, ?int>>  $porUnidad  unit id => its typed figures
     * @param  array<string, array<string, ?int>>  $porPuesto  puesto id => its figures
     * @return array<string, array{valores: ?array<string, ?int>, calculado: bool, suma: ?array{con: int, de: int, nivel: string, campos: array<string, int>}, pares: ?array{votaron: int, habilitados: int}, cuenta: array{con: int, de: int, unidad: ?string}}>
     */
    public static function calcular(array $filas, iterable $puestos, array $porUnidad, array $porPuesto): array
    {
        $hijas = [];
        foreach ($filas as $f) {
            if ($f['padre_id'] !== null) {
                $hijas[$f['padre_id']][] = $f['id'];
            }
        }
        $ids = array_flip(array_column($filas, 'id'));
        $puestosDe = [];
        foreach ($puestos as $p) {
            $dueno = $p['comuna_id'] ?? (isset($hijas[$p['municipio_id']]) ? null : $p['municipio_id']);
            if ($dueno !== null && isset($ids[$dueno])) {
                $puestosDe[$dueno][] = $p['id'];
            }
        }

        $out = [];
        // Comunas first, so a municipio adds up what its comunas end up with.
        $orden = array_merge(array_filter($filas, fn ($f) => ! isset($hijas[$f['id']])), array_filter($filas, fn ($f) => isset($hijas[$f['id']])));
        foreach ($orden as $f) {
            if (isset($hijas[$f['id']])) {
                $nivel = 'comunas';
                $hijos = array_map(fn ($id) => $out[$id], $hijas[$f['id']]);
            } else {
                $nivel = 'puestos';
                $hijos = array_map(function ($id) use ($porPuesto) {
                    $v = self::enteros($porPuesto[$id] ?? null);

                    return ['valores' => $v, 'pares' => $v === null ? null : self::par($v), 'cuenta' => self::cuenta($v, 'puestos')];
                }, $puestosDe[$f['id']] ?? []);
            }
            $con = array_values(array_filter($hijos, fn ($h) => self::conCifras($h['valores'])));
            if ($con === []) {
                $v = self::enteros($porUnidad[$f['id']] ?? null);
                $v = self::conCifras($v) ? $v : null;
                $out[$f['id']] = ['valores' => $v, 'calculado' => false, 'suma' => null, 'pares' => $v === null ? null : self::par($v),
                    'cuenta' => self::cuenta($v, $f['tipo'] === 'municipality' ? 'municipios' : 'comunas')];

                continue;
            }
            $suma = [];
            $campos = [];
            foreach (self::CIFRAS as $campo) {
                $vals = array_values(array_filter(array_map(fn ($h) => $h['valores'][$campo] ?? null, $con), fn ($x) => $x !== null));
                $suma[$campo] = $vals === [] ? null : array_sum($vals);
                $campos[$campo] = count($vals);
            }
            if ($nivel === 'puestos') {
                $suma['puestos'] = count($con);
            } else {
                $vals = array_values(array_filter(array_map(fn ($h) => $h['valores']['puestos'] ?? null, $con), fn ($x) => $x !== null));
                $suma['puestos'] = $vals === [] ? null : array_sum($vals);
            }
            $campos['puestos'] = $nivel === 'puestos' ? count($con) : count(array_filter($con, fn ($h) => ($h['valores']['puestos'] ?? null) !== null));
            $pares = array_values(array_filter(array_column($hijos, 'pares')));
            $out[$f['id']] = [
                'valores' => self::ordenar($suma),
                'calculado' => true,
                'suma' => ['con' => count($con), 'de' => count($hijos), 'nivel' => $nivel, 'campos' => $campos],
                'pares' => $pares === [] ? null : ['votaron' => array_sum(array_column($pares, 'votaron')), 'habilitados' => array_sum(array_column($pares, 'habilitados'))],
                'cuenta' => self::sumarCuentas(array_column($hijos, 'cuenta')),
            ];
        }

        return $out;
    }

    /**
     * Over how many rows the participation is measured: con = rows with habilitados and votaron, de = rows with
     * habilitados, unidad = what those rows are (puestos, comunas, municipios, or territorios when mixed).
     *
     * @param  array<int, array{con: int, de: int, unidad: ?string}>  $cuentas
     * @return array{con: int, de: int, unidad: ?string}
     */
    public static function sumarCuentas(array $cuentas): array
    {
        $conDe = array_values(array_filter($cuentas, fn ($c) => $c['de'] > 0));
        $unidades = array_values(array_unique(array_column($conDe, 'unidad')));

        return ['con' => array_sum(array_column($cuentas, 'con')), 'de' => array_sum(array_column($cuentas, 'de')),
            'unidad' => $unidades === [] ? null : (count($unidades) === 1 ? $unidades[0] : 'territorios')];
    }

    private static function cuenta(?array $v, string $unidad): array
    {
        $hab = ($v['habilitados'] ?? null) !== null;

        return ['con' => $hab && ($v['votaron'] ?? null) !== null ? 1 : 0, 'de' => $hab ? 1 : 0, 'unidad' => $hab ? $unidad : null];
    }

    public static function conCifras(?array $v): bool
    {
        return $v !== null && array_filter($v, fn ($x) => $x !== null) !== [];
    }

    private static function ordenar(array $v): array
    {
        $out = [];
        foreach (ComparativoReferencia::CAMPOS as $campo) {
            $out[$campo] = $v[$campo] ?? null;
        }

        return $out;
    }

    private static function enteros(?array $v): ?array
    {
        if ($v === null) {
            return null;
        }
        $out = [];
        foreach (ComparativoReferencia::CAMPOS as $campo) {
            $out[$campo] = isset($v[$campo]) ? (int) $v[$campo] : null;
        }
        // Read like the screen and the save do: habilitados = hombres + mujeres when it is empty (rows saved before
        // that rule), so the sums, the safety net and the screen agree.
        if ($out['habilitados'] === null && $out['hombres'] !== null && $out['mujeres'] !== null) {
            $out['habilitados'] = $out['hombres'] + $out['mujeres'];
        }

        return $out;
    }

    private static function par(array $v): ?array
    {
        return $v['votaron'] !== null && $v['habilitados'] !== null ? ['votaron' => $v['votaron'], 'habilitados' => $v['habilitados']] : null;
    }
}
