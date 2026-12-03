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
            $unidades[$f['id']] = $e + ['parcial' => false, 'comparativo' => self::comparar($nombre, $e['valores'], $votantes, $lideres, $meta, $e['pares'], $conMeta, $e['cuenta'])];
        }

        return ['unidades' => $unidades, 'tarjetas' => $this->tarjetas($filas, $unidades)];
    }

    /**
     * The figures of each row (SumasReferencia, the same rules the save uses): the sum of its puestos (a comuna, or a
     * municipio without comunas) or of its comunas (a municipio with comunas) when any of them has figures, each field
     * over the children that have it; else what was typed in it. Since 2026-12-03 the saved row of a sum is that sum.
     *
     * «pares»: votaron and habilitados added up only over what has both, so the participation never mixes a
     * territory with habilitados and no «votaron».
     *
     * @return array<string, array{valores: ?array<string, ?int>, calculado: bool, suma: ?array{con: int, de: int, nivel: string, campos: array<string, int>}, pares: ?array{votaron: int, habilitados: int}}>
     */
    public function efectivas(ElectoralCampaign $c, ElectoralCampaignReference $ref, array $filas): array
    {
        $porUnidad = [];
        $porPuesto = [];
        foreach ($ref->values()->get() as $v) {
            if ($v->geographic_unit_id !== null) {
                $porUnidad[$v->geographic_unit_id] = $v->only(self::CAMPOS);
            } else {
                $porPuesto[$v->puesto_votacion_id] = $v->only(self::CAMPOS);
            }
        }
        $municipios = array_values(array_unique(array_column($filas, 'municipio_id')));
        $puestos = $municipios === [] ? [] : DB::table('puestos_votacion')->whereIn('municipio_id', $municipios)
            ->get(['id', 'municipio_id', 'comuna_unit_id'])
            ->map(fn ($p) => ['id' => $p->id, 'municipio_id' => $p->municipio_id, 'comuna_id' => $p->comuna_unit_id])->all();

        return SumasReferencia::calcular($filas, $puestos, $porUnidad, $porPuesto);
    }

    /**
     * One territory against the reference. Ratios with a null or 0 denominator are null (the screen says «—»).
     * $votantesConMeta: the fichas that count against the goal (those of the comunas with a goal when the goal adds them
     * up); every ficha when null.
     *
     * @return array<string, mixed>
     */
    public static function comparar(string $nombre, ?array $v, int $votantes, int $lideres, ?int $meta, ?array $pares = null, ?int $votantesConMeta = null,
        ?array $cuenta = null): array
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
        $out['participacion_texto'] = self::textoParticipacion($out['participacion'], $pares, $cuenta);
        $out['frase'] = self::frase($nombre, $out);

        return $out;
    }

    /**
     * «participación 65,7 %», or with its denominator when it does not cover every row with habilitados:
     * «participación 65,7 % en 3 de 4 puestos con habilitados y votaron (6.500 de 9.900)». null without participation.
     *
     * @param  array{votaron: int, habilitados: int}|null  $pares
     * @param  array{con: int, de: int, unidad: ?string}|null  $cuenta
     */
    public static function textoParticipacion(?float $participacion, ?array $pares, ?array $cuenta): ?string
    {
        if ($participacion === null || $pares === null) {
            return null;
        }
        $texto = 'participación '.self::porcentaje($participacion);
        if ($cuenta === null || $cuenta['con'] >= $cuenta['de']) {
            return $texto;
        }

        return $texto.' en '.TerritorioCampana::miles($cuenta['con']).' de '.TerritorioCampana::miles($cuenta['de']).' '.($cuenta['unidad'] ?? 'territorios')
            .' con habilitados y votaron ('.TerritorioCampana::miles($pares['votaron']).' de '.TerritorioCampana::miles($pares['habilitados']).')';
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
        $pares = $conAmbos ? ['votaron' => array_sum(array_map(fn ($f) => $unidades[$f['id']]['pares']['votaron'], $conAmbos)),
            'habilitados' => array_sum(array_map(fn ($f) => $unidades[$f['id']]['pares']['habilitados'], $conAmbos))] : null;
        $out['participacion_texto'] = self::textoParticipacion($out['participacion'], $pares,
            SumasReferencia::sumarCuentas(array_map(fn ($f) => $unidades[$f['id']]['cuenta'], $top)));
        $solo = count($conDatos) === 1 && $out['total'] === 1 ? $unidades[$conDatos[0]['id']] : null;
        if ($out['total'] > 1 || $out['con_datos'] < $out['total']) {
            $out['nota'] = 'en '.TerritorioCampana::miles($out['con_datos']).' de '.TerritorioCampana::miles($out['total']).' '.$out['nivel'].' con datos';
        } elseif ($solo !== null && $solo['calculado'] && $solo['suma']['con'] < $solo['suma']['de']) {
            // One territory added up from only part of its comunas or puestos: say it too.
            $out['nota'] = 'en '.TerritorioCampana::miles($solo['suma']['con']).' de '.TerritorioCampana::miles($solo['suma']['de']).' '
                .$solo['suma']['nivel'].' de '.$conDatos[0]['nombre'].' con datos';
        } else {
            $out['nota'] = null;
        }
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
}
