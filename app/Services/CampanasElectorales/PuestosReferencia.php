<?php

namespace App\Services\CampanasElectorales;

use App\Models\ElectoralCampaign;
use App\Models\ElectoralCampaignReference;
use App\Services\Geo\ComunaAssigner;
use App\Services\Geo\PuestoMatcher;
use App\Services\Geo\PuestoNormalizer;
use App\Services\Geo\Trigram;
use App\Support\EsLider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

// The puestos de votación of one territory with the reference figures and what the campaign has in each one (ADR-F6,
// phase R4). «Tenemos» per puesto is worked out on the fly: the fichas of the owner group (active, alive) of the
// municipio are grouped by their written puesto and municipio de votación in SQL; each distinct text goes once through
// PuestoMatcher (memoized) and the rule of ComunaAssigner::votaEn, so the puesto and the comuna say the same. It counts
// for a puesto when the matcher gives a puesto_id (assigned, or a puesto without comuna). What does not cross goes into
// four buckets. Cached per group, municipio and catalog of puestos. Our figures per puesto only go to who has
// view.votantes, exact (no k): they already see those people in Votantes and in the board's list.
class PuestosReferencia
{
    public const BALDES = [
        'sin_puesto' => 'Sin puesto de votación',
        'otro_municipio' => 'Vota en otro municipio o no lo dice',
        'ambiguo' => 'Puesto ambiguo (se parece a varios)',
        'no_reconocido' => 'Puesto no reconocido',
    ];

    public const SIN_VOTANTES = 'Las fichas por puesto las ve quien tiene acceso a Votantes.';

    public const NOTA = 'Tenemos = fichas cuyo puesto de votación escrito coincide con el de la lista y que votan en este municipio. Una comuna cuenta dónde vive la persona; un puesto, dónde vota: no tienen por qué sumar igual.';

    public function __construct(
        private readonly PuestoMatcher $matcher,
        private readonly ComunaAssigner $assigner,
    ) {}

    /**
     * The puestos of a visible row: those of its comuna, those of a municipio without comunas, or (a municipio with
     * comunas) its puestos without comuna and the buckets of what does not cross.
     *
     * $nuestro (the user has view.votantes): our figures per puesto, the buckets and the coverage, exact. Without it,
     * only the reference figures and SIN_VOTANTES: a k per cell would be undone by subtracting
     * (fichas − con puesto, total − puestos − buckets).
     *
     * @return array<string, mixed>
     */
    public function unidad(ElectoralCampaign $c, ElectoralCampaignReference $ref, array $fila, bool $conComunas, bool $nuestro): array
    {
        $municipio = $fila['municipio_id'];
        $esMunicipio = $fila['tipo'] === 'municipality';
        $q = DB::table('puestos_votacion')->where('municipio_id', $municipio);
        if (! $esMunicipio) {
            $q->where('comuna_unit_id', $fila['id']);
        } elseif ($conComunas) {
            $q->whereNull('comuna_unit_id');
        }
        $puestos = $q->orderBy('nombre')->orderBy('id')->get(['id', 'nombre', 'fuente']);
        $valores = $puestos->isEmpty() ? collect() : DB::table('electoral_campaign_reference_values')
            ->where('electoral_campaign_reference_id', $ref->id)->whereIn('puesto_votacion_id', $puestos->pluck('id')->all())
            ->get(['puesto_votacion_id', ...ComparativoReferencia::CAMPOS])->keyBy('puesto_votacion_id');
        $tenemos = $nuestro ? $this->tenemos((string) $c->campaign_id, $municipio) : null;

        $filas = [];
        foreach ($puestos as $p) {
            $v = $valores->get($p->id);
            $cifras = [];
            foreach (ComparativoReferencia::CAMPOS as $campo) {
                if ($campo !== 'puestos') {
                    $cifras[$campo] = $v && $v->{$campo} !== null ? (int) $v->{$campo} : null;
                }
            }
            $puesto = [
                'id' => $p->id,
                'nombre' => $p->nombre,
                'digitado' => $p->fuente === ReferenciasService::fuentePuesto(),
                // Under a municipio with comunas these are the puestos without comuna: they are in no sum.
                'sin_suma' => $esMunicipio && $conComunas,
                'valores' => $cifras,
                'participacion' => ComparativoReferencia::razon($cifras['votaron'], $cifras['habilitados']),
            ];
            if ($tenemos !== null) {
                $n = $tenemos['puestos'][$p->id] ?? ['votantes' => 0, 'lideres' => 0];
                $puesto['tenemos'] = $n;
                $puesto['pct_votaron'] = ComparativoReferencia::razon($n['votantes'], $cifras['votaron']);
            }
            $filas[] = $puesto;
        }

        $out = [
            'unidad' => ['id' => $fila['id'], 'nombre' => $fila['nombre'], 'tipo' => $fila['tipo']],
            'nuestro' => $tenemos !== null,
            'puestos' => $filas,
            'no_cruza' => null,
            'cobertura' => null,
            'nota' => $tenemos !== null ? self::NOTA : self::SIN_VOTANTES,
        ];
        if ($tenemos !== null && $esMunicipio) {
            $out['no_cruza'] = array_map(fn ($clave, $etiqueta) => ['clave' => $clave, 'etiqueta' => $etiqueta] + $tenemos['baldes'][$clave],
                array_keys(self::BALDES), self::BALDES);
        }
        // The coverage speaks of the whole municipio: a JAL (a campaign of one comuna) does not get it.
        if ($tenemos !== null && $c->scope_level !== ElectoralCampaign::SCOPE_COMUNA) {
            $conPuesto = $tenemos['total']['votantes'] - $tenemos['baldes']['sin_puesto']['votantes'];
            $out['cobertura'] = ['con_puesto' => $conPuesto, 'fichas' => $tenemos['total']['votantes'],
                'pct' => ComparativoReferencia::razon($conPuesto, $tenemos['total']['votantes'])];
        }

        return $out;
    }

    /**
     * Our fichas of a municipio by puesto (exact) and the buckets of what does not cross.
     *
     * @return array{puestos: array<string, array{votantes: int, lideres: int}>, baldes: array<string, array{votantes: int, lideres: int}>, total: array{votantes: int, lideres: int}}
     */
    public function tenemos(string $grupo, string $municipio): array
    {
        $catalogo = DB::table('puestos_votacion')->where('municipio_id', $municipio)
            ->selectRaw('COUNT(*) AS n, MAX(updated_at) AS u')->first();
        $key = 'campanas:puestos:v1:'.$grupo.':'.$municipio.':'.sha1(($catalogo->n ?? 0).'|'.($catalogo->u ?? ''));

        return Cache::remember($key, 60 * (int) config('campanas_electorales.tablero.cache_minutos'), function () use ($grupo, $municipio) {
            try {
                return $this->calcular($grupo, $municipio);
            } finally {
                // Thousands of written puestos went through the memos: give that memory back.
                Trigram::olvidar();
                PuestoNormalizer::olvidar();
            }
        });
    }

    private function calcular(string $grupo, string $municipio): array
    {
        [$esLider, $bindings] = EsLider::sql();
        $rows = DB::table('lideres')
            ->where('campaign_id', $grupo)
            ->where('is_active', true)
            ->where(fn ($q) => $q->where('fallecido', false)->orWhereNull('fallecido'))
            ->where('geographic_unit_id', $municipio)
            ->groupBy('puesto_votacion', 'municipio_votacion')
            ->selectRaw("puesto_votacion AS p, municipio_votacion AS m, COUNT(*) AS n, SUM(CASE WHEN {$esLider} THEN 1 ELSE 0 END) AS l", $bindings)
            ->get();

        $cero = ['votantes' => 0, 'lideres' => 0];
        $out = ['puestos' => [], 'baldes' => array_fill_keys(array_keys(self::BALDES), $cero), 'total' => $cero];
        $normas = [];
        $votaAqui = [];
        foreach ($rows as $r) {
            $n = (int) $r->n;
            $l = (int) $r->l;
            $out['total']['votantes'] += $n;
            $out['total']['lideres'] += $l;
            $texto = (string) $r->p;
            $norm = $normas[$texto] ??= PuestoNormalizer::normalize($texto);
            if ($norm === '') {
                $balde = 'sin_puesto';
            } elseif (! ($votaAqui[(string) $r->m] ??= $this->assigner->votaEn($municipio, $r->m))) {
                $balde = 'otro_municipio';
            } else {
                $match = $this->matcher->match($municipio, $texto);
                if ($match['puesto_id'] !== null) {
                    $out['puestos'][$match['puesto_id']] ??= $cero;
                    $out['puestos'][$match['puesto_id']]['votantes'] += $n;
                    $out['puestos'][$match['puesto_id']]['lideres'] += $l;

                    continue;
                }
                $balde = $match['status'] === PuestoMatcher::AMBIGUO ? 'ambiguo' : 'no_reconocido';
            }
            $out['baldes'][$balde]['votantes'] += $n;
            $out['baldes'][$balde]['lideres'] += $l;
        }

        return $out;
    }
}
