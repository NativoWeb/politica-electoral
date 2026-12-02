<?php

namespace App\Services\CampanasElectorales;

use App\Models\ElectoralCampaign;
use App\Models\ElectoralCampaignReference;
use App\Models\ElectoralCampaignReferenceValue;
use Illuminate\Support\Facades\DB;

// A reference election against what the campaign has (ADR-F6, phase R3): the figures of every visible territory (its
// own, or the sum of its comunas or puestos marked as calculated when it has none) and «votaron 23.000; tenemos 2.000
// votantes → 8,7 %; la meta es 10.000 → vamos en 20 %». Tenemos = the fichas of the territory (AvanceCampana, exact like
// the progress); meta = the effective votantes goal of the Tablero. The cards add up only the top territories with that
// figure: compare what is comparable.
class ComparativoReferencia
{
    public const CAMPOS = ElectoralCampaignReferenceValue::CAMPOS;

    public function __construct(private readonly AvanceCampana $avance) {}

    /**
     * @param  array<int, array<string, mixed>>  $filas  the visible rows (TerritorioCampana::filas + territory filter)
     * @param  array|null  $avance  AvanceCampana::calcular of the same rows, when the caller already has it
     * @param  array|null  $metasEfectivas  TableroCampana::metasEfectivas() of the same rows ([metas, desdeComunas]), when the caller already has it
     * @return array{unidades: array<string, array<string, mixed>>, tarjetas: array<string, mixed>}
     */
    public function calcular(ElectoralCampaign $c, ElectoralCampaignReference $ref, array $filas, ?array $avance = null, ?array $metasEfectivas = null): array
    {
        $avance ??= $this->avance->calcular($c, $filas);
        [$metas, $desdeComunas] = $metasEfectivas ?? TableroCampana::metasEfectivas($c, $filas, $c->goals()->get()->keyBy('geographic_unit_id'));
        $efectivas = $this->efectivas($c, $ref, $filas);

        $hijas = TableroCampana::hijasDe($filas);
        $tenemos = fn (string $id) => $avance['unidades'][$id] ?? ['votantes' => 0, 'lideres' => 0];
        $unidades = [];
        foreach ($filas as $f) {
            $e = $efectivas[$f['id']];
            $u = $tenemos($f['id']);
            $votantes = (int) $u['votantes'];
            $lideres = (int) $u['lideres'];
            $meta = $metas[$f['id']]['votantes'][0] ?? null;
            // A municipio whose goal adds up its comunas' goals: only the fichas of those comunas count against it,
            // like registrados_con_meta of the board. «Tenemos» and «% de los que votaron» keep every ficha.
            $conMeta = isset($desdeComunas[$f['id']])
                ? array_sum(array_map(fn ($id) => (int) $tenemos($id)['votantes'], array_filter($hijas[$f['id']], fn ($id) => ($metas[$id]['votantes'][0] ?? null) !== null)))
                : $votantes;
            $nombre = $f['nombre'];
            // A municipio whose figures add up only some of its comunas is compared with those comunas alone.
            $con = $e['calculado'] && $e['suma']['nivel'] === 'comunas'
                ? array_values(array_filter($hijas[$f['id']], fn ($id) => ($efectivas[$id]['valores']['votaron'] ?? null) !== null))
                : null;
            if ($con !== null && count($con) < count($hijas[$f['id']])) {
                $votantes = array_sum(array_map(fn ($id) => (int) $tenemos($id)['votantes'], $con));
                $lideres = array_sum(array_map(fn ($id) => (int) $tenemos($id)['lideres'], $con));
                $metasHijas = array_map(fn ($id) => $metas[$id]['votantes'][0] ?? null, $con);
                $meta = $con !== [] && ! in_array(null, $metasHijas, true) ? array_sum($metasHijas) : null;
                $conMeta = $votantes;
                $nombre .= ' (comunas con dato: '.count($con).' de '.$e['suma']['de'].')';
                $e['parcial'] = true;
            }
            $unidades[$f['id']] = $e + ['parcial' => false, 'comparativo' => self::comparar($nombre, $e['valores'], $votantes, $lideres, $meta, $e['pares'], $conMeta)];
        }

        return ['unidades' => $unidades, 'tarjetas' => $this->tarjetas($filas, $unidades)];
    }

    /**
     * The figures of each row: its own row of values, or else the sum of its comunas (a municipio with comunas) or of
     * its puestos (a comuna, or a municipio without comunas), each field over the children that have it.
     *
     * «pares»: votaron and habilitados added up only over what has both, so the participation never mixes a
     * territory with habilitados and no «votaron».
     *
     * @return array<string, array{valores: ?array<string, ?int>, calculado: bool, suma: ?array{con: int, de: int, nivel: string}, pares: ?array{votaron: int, habilitados: int}}>
     */
    public function efectivas(ElectoralCampaign $c, ElectoralCampaignReference $ref, array $filas): array
    {
        $valores = $ref->values()->get();
        $porUnidad = [];
        $porPuesto = [];
        foreach ($valores as $v) {
            $fila = $v->only(self::CAMPOS);
            if ($v->geographic_unit_id !== null) {
                $porUnidad[$v->geographic_unit_id] = $fila;
            } else {
                $porPuesto[$v->puesto_votacion_id] = $fila;
            }
        }

        $hijas = TableroCampana::hijasDe($filas);
        $ids = array_flip(array_column($filas, 'id'));
        $municipios = array_values(array_unique(array_column($filas, 'municipio_id')));
        $puestosDe = [];
        if ($municipios !== []) {
            foreach (DB::table('puestos_votacion')->whereIn('municipio_id', $municipios)->get(['id', 'municipio_id', 'comuna_unit_id']) as $p) {
                // A puesto counts for its comuna, or for its municipio when it has none and the municipio has no comunas.
                $dueno = $p->comuna_unit_id ?? (isset($hijas[$p->municipio_id]) ? null : $p->municipio_id);
                if ($dueno !== null && isset($ids[$dueno])) {
                    $puestosDe[$dueno][] = $p->id;
                }
            }
        }

        $out = [];
        // Comunas first, so a municipio adds up what its comunas end up with.
        $orden = array_merge(array_filter($filas, fn ($f) => ! isset($hijas[$f['id']])), array_filter($filas, fn ($f) => isset($hijas[$f['id']])));
        foreach ($orden as $f) {
            $propios = $porUnidad[$f['id']] ?? null;
            if ($propios !== null && array_filter($propios, fn ($v) => $v !== null) !== []) {
                $v = self::enteros($propios);
                $out[$f['id']] = ['valores' => $v, 'calculado' => false, 'suma' => null, 'pares' => self::par($v)];

                continue;
            }
            if (isset($hijas[$f['id']])) {
                $hijos = array_map(fn ($id) => $out[$id]['valores'] ?? null, $hijas[$f['id']]);
                $pares = array_map(fn ($id) => $out[$id]['pares'] ?? null, $hijas[$f['id']]);
                $nivel = 'comunas';
            } else {
                $hijos = array_map(fn ($id) => $porPuesto[$id] ?? null, $puestosDe[$f['id']] ?? []);
                $pares = array_map(fn ($h) => $h === null ? null : self::par(self::enteros($h)), $hijos);
                $nivel = 'puestos';
            }
            $con = array_values(array_filter($hijos, fn ($h) => $h !== null && array_filter($h, fn ($v) => $v !== null) !== []));
            if ($con === []) {
                $out[$f['id']] = ['valores' => null, 'calculado' => false, 'suma' => null, 'pares' => null];

                continue;
            }
            $suma = [];
            foreach (self::CAMPOS as $campo) {
                $vals = array_values(array_filter(array_map(fn ($h) => $h[$campo] ?? null, $con), fn ($v) => $v !== null));
                $suma[$campo] = $vals === [] ? null : array_sum(array_map('intval', $vals));
            }
            if ($nivel === 'puestos' && $suma['puestos'] === null) {
                $suma['puestos'] = count($con);
            }
            $pares = array_values(array_filter($pares));
            $out[$f['id']] = ['valores' => $suma, 'calculado' => true, 'suma' => ['con' => count($con), 'de' => count($hijos), 'nivel' => $nivel],
                'pares' => $pares === [] ? null : ['votaron' => array_sum(array_column($pares, 'votaron')), 'habilitados' => array_sum(array_column($pares, 'habilitados'))]];
        }

        return $out;
    }

    /**
     * One territory against the reference. Ratios with a null or 0 denominator are null (the screen says «—»).
     * $votantesConMeta: the fichas that count against the goal (those of the comunas with a goal when the goal adds them
     * up); every ficha when null.
     *
     * @return array<string, mixed>
     */
    public static function comparar(string $nombre, ?array $v, int $votantes, int $lideres, ?int $meta, ?array $pares = null, ?int $votantesConMeta = null): array
    {
        $votaron = $v['votaron'] ?? null;
        $habilitados = $v['habilitados'] ?? null;
        $votantesConMeta ??= $votantes;
        $out = [
            'votaron' => $votaron,
            'habilitados' => $habilitados,
            'votantes' => $votantes,
            'votantes_con_meta' => $votantesConMeta,
            'lideres' => $lideres,
            'meta' => $meta,
            'pct_votaron' => self::razon($votantes, $votaron),
            'meta_pct_votaron' => $meta === null ? null : self::razon($meta, $votaron),
            'avance' => $meta === null ? null : self::razon($votantesConMeta, $meta),
            'participacion' => $pares === null ? null : self::razon($pares['votaron'], $pares['habilitados']),
        ];
        $out['frase'] = self::frase($nombre, $out);

        return $out;
    }

    // «En Comuna 5 votaron 23.000; tenemos 2.000 votantes → 8,7 %; la meta es 10.000 → vamos en 20 %.»
    public static function frase(string $nombre, array $x): string
    {
        if ($x['votaron'] === null) {
            return "En {$nombre} aún no hay dato de cuántos votaron.";
        }
        $texto = "En {$nombre} votaron ".TerritorioCampana::miles($x['votaron']).'; tenemos '.TerritorioCampana::miles($x['votantes'])
            .($x['votantes'] === 1 ? ' votante' : ' votantes').' → '.self::porcentaje($x['pct_votaron']);
        if ($x['meta'] !== null) {
            $texto .= '; la meta es '.TerritorioCampana::miles($x['meta']).' → vamos en '.self::porcentaje($x['avance'])
                .self::cuentaConMeta($x, 'las comunas');
        }

        return $texto.'.';
    }

    // « (cuenta 42 fichas de las comunas con meta)» when the goal is measured with only part of «tenemos».
    private static function cuentaConMeta(array $x, string $donde): string
    {
        $conMeta = $x['votantes_con_meta'] ?? $x['votantes'];

        return $conMeta === $x['votantes'] ? ''
            : ' (cuenta '.TerritorioCampana::miles($conMeta).($conMeta === 1 ? ' ficha' : ' fichas')." de {$donde} con meta)";
    }

    // 0.0869 → «8,7 %», 0.2 → «20 %», 0.0003 → «menos de 0,1 %» (never «0 %» when there is something), null → «—».
    public static function porcentaje(?float $razon): string
    {
        if ($razon === null) {
            return '—';
        }
        if ($razon > 0 && $razon * 100 < 0.05) {
            return 'menos de 0,1 %';
        }
        $s = number_format($razon * 100, 1, ',', '.');

        return (str_ends_with($s, ',0') ? substr($s, 0, -2) : $s).' %';
    }

    // Four decimals; a positive ratio too small for them keeps its own value instead of becoming 0.
    public static function razon(?int $a, ?int $b): ?float
    {
        if ($a === null || $b === null || $b === 0) {
            return null;
        }
        $r = round($a / $b, 4);

        return $r === 0.0 && $a !== 0 ? $a / $b : $r;
    }

    /**
     * Totals of the top rows (municipios, or the comuna of a JAL) with a figure of the reference: each sum only over
     * the territories that have that figure, and tenemos and the goal only over those with «votaron».
     *
     * @return array<string, mixed>
     */
    private function tarjetas(array $filas, array $unidades): array
    {
        $top = array_values(array_filter($filas, fn ($f) => $f['padre_id'] === null));
        $sum = fn (array $lista, string $campo) => array_sum(array_map(fn ($f) => $unidades[$f['id']]['valores'][$campo] ?? 0, $lista));
        $con = fn (string $campo) => array_values(array_filter($top, fn ($f) => ($unidades[$f['id']]['valores'][$campo] ?? null) !== null));

        $conDatos = array_values(array_filter($top, fn ($f) => $unidades[$f['id']]['valores'] !== null));
        $conVotaron = $con('votaron');
        $conHabilitados = $con('habilitados');
        $conAmbos = array_values(array_filter($top, fn ($f) => $unidades[$f['id']]['pares'] !== null));
        $conHm = array_values(array_filter($top, fn ($f) => ($unidades[$f['id']]['valores']['hombres'] ?? null) !== null
            && ($unidades[$f['id']]['valores']['mujeres'] ?? null) !== null));
        $conMeta = array_values(array_filter($conVotaron, fn ($f) => $unidades[$f['id']]['comparativo']['meta'] !== null));

        $votaron = $conVotaron ? $sum($conVotaron, 'votaron') : null;
        $votantes = array_sum(array_map(fn ($f) => $unidades[$f['id']]['comparativo']['votantes'], $conVotaron));
        $lideres = array_sum(array_map(fn ($f) => $unidades[$f['id']]['comparativo']['lideres'], $conVotaron));
        $meta = $conMeta ? array_sum(array_map(fn ($f) => $unidades[$f['id']]['comparativo']['meta'], $conMeta)) : null;
        $votaronConMeta = $conMeta ? $sum($conMeta, 'votaron') : null;
        $votantesConMeta = array_sum(array_map(fn ($f) => $unidades[$f['id']]['comparativo']['votantes_con_meta'], $conMeta));
        $hombres = $conHm ? $sum($conHm, 'hombres') : null;
        $mujeres = $conHm ? $sum($conHm, 'mujeres') : null;

        $out = [
            'con_datos' => count($conDatos),
            'total' => count($top),
            'nivel' => self::nivel($top),
            'mesas' => ($m = $con('mesas')) ? $sum($m, 'mesas') : null,
            'habilitados' => $conHabilitados ? $sum($conHabilitados, 'habilitados') : null,
            'hombres' => $hombres,
            'mujeres' => $mujeres,
            'pct_hombres' => $hombres === null ? null : self::razon($hombres, $hombres + $mujeres),
            'pct_mujeres' => $mujeres === null ? null : self::razon($mujeres, $hombres + $mujeres),
            'votaron' => $votaron,
            'participacion' => $conAmbos ? self::razon(array_sum(array_map(fn ($f) => $unidades[$f['id']]['pares']['votaron'], $conAmbos)),
                array_sum(array_map(fn ($f) => $unidades[$f['id']]['pares']['habilitados'], $conAmbos))) : null,
            'votantes' => $votantes,
            'lideres' => $lideres,
            'pct_votaron' => self::razon($votantes, $votaron),
            'meta' => $meta,
            'votantes_con_meta' => $votantesConMeta,
            'meta_pct_votaron' => self::razon($meta, $votaronConMeta),
            'avance' => self::razon($votantesConMeta, $meta),
        ];
        $out['nota'] = $out['total'] > 1 || $out['con_datos'] < $out['total']
            ? 'en '.TerritorioCampana::miles($out['con_datos']).' de '.TerritorioCampana::miles($out['total']).' '.$out['nivel'].' con datos'
            : null;
        $out['frase'] = $votaron === null ? null
            : 'Votaron '.TerritorioCampana::miles($votaron).' · tenemos '.TerritorioCampana::miles($votantes).' → '.self::porcentaje($out['pct_votaron'])
                .($meta === null ? '' : ' · meta '.TerritorioCampana::miles($meta).' → '.self::porcentaje($out['avance']).self::cuentaConMeta($out, 'los territorios'));

        return $out;
    }

    private static function nivel(array $top): string
    {
        $tipos = array_unique(array_column($top, 'tipo'));
        if ($tipos === ['municipality']) {
            return 'municipios';
        }
        if ($tipos === ['comuna']) {
            return 'comunas';
        }

        return 'territorios';
    }

    private static function par(array $v): ?array
    {
        return $v['votaron'] !== null && $v['habilitados'] !== null ? ['votaron' => $v['votaron'], 'habilitados' => $v['habilitados']] : null;
    }

    private static function enteros(array $v): array
    {
        return array_map(fn ($x) => $x === null ? null : (int) $x, $v);
    }
}
