<?php

namespace App\Services\CampanasElectorales;

use App\Exceptions\BusinessRuleException;
use App\Models\AuditLog;
use App\Models\ElectoralCampaign;
use App\Models\ElectoralCampaignReference;
use App\Models\ElectoralCampaignReferenceValue;
use App\Models\User;
use App\Services\Geo\PuestoMatcher;
use App\Services\Geo\PuestoNormalizer;
use App\Services\Geo\Trigram;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

// Elecciones de referencia of a campaign (ADR-F6): the header of each one and its figures per territory or per
// puesto de votación, saved all or nothing. A missing key keeps the value, null clears it, a row whose six figures
// end up empty is deleted. hombres + mujeres = habilitados and votaron <= habilitados block. Bottom-up (2026-12-03): a
// comuna with figures in its puestos, and a municipio with figures in its comunas, are their sum (SumasReferencia),
// worked out and saved in the same transaction; writing one of them by hand with another figure is a 422. A puesto the
// team writes that is not in puestos_votacion is added to that common list (fuente config referencias.fuente_puesto),
// never renamed nor moved to another comuna from here.
class ReferenciasService
{
    public const CAMPOS = ElectoralCampaignReferenceValue::CAMPOS;

    public const NO_ES_DE_LA_CAMPANA = 'Ese territorio no es de esta campaña.';

    public const PUESTO_FUERA = 'Ese puesto no es de esta campaña.';

    public const SIEMPRE_PRINCIPAL = 'Siempre hay una referencia principal: marca otra como principal.';

    public const NOMBRE_REPETIDO = 'Ya hay una referencia con ese nombre en esta campaña.';

    // A row with «votaron» needs its habilitados (decision 2026-12-03, QA BUG-02): else a sum mixes votaron of a puesto
    // with habilitados of others.
    public const SIN_HABILITADOS = 'Escribe los habilitados (o hombres y mujeres) para poder escribir los que votaron.';

    private const ETIQUETA = ['mesas' => 'mesas', 'habilitados' => 'habilitados', 'hombres' => 'hombres', 'mujeres' => 'mujeres', 'votaron' => 'que votaron'];

    public function __construct(
        private readonly ElectoralCampaignAccess $access,
        private readonly PuestoMatcher $matcher,
        private readonly ComparativoReferencia $comparativo,
    ) {}

    public static function fuentePuesto(): string
    {
        return (string) config('campanas_electorales.referencias.fuente_puesto');
    }

    // The references of a campaign: the principal one first, then the newest elections.
    public function lista(ElectoralCampaign $c): Collection
    {
        return ElectoralCampaignReference::query()->where('electoral_campaign_id', $c->id)
            ->orderByDesc('es_principal')->orderByDesc('anio')->orderByDesc('fecha')->orderBy('nombre')->orderBy('id')
            ->get();
    }

    // The reference of this campaign, or a 404 (one of another campaign included).
    public function find(ElectoralCampaign $c, mixed $refId): ElectoralCampaignReference
    {
        if (! is_string($refId) || ! Str::isUuid($refId)) {
            abort(404);
        }
        $ref = ElectoralCampaignReference::query()->where('electoral_campaign_id', $c->id)->whereKey($refId)->first();
        abort_if($ref === null, 404);

        return $ref;
    }

    public static function cabecera(ElectoralCampaignReference $r): array
    {
        return [
            'id' => $r->id,
            'nombre' => $r->nombre,
            'anio' => $r->anio,
            'fecha' => $r->fecha?->format('Y-m-d'),
            'fuente' => $r->fuente,
            'es_principal' => (bool) $r->es_principal,
            'updated_at' => $r->updated_at?->toIso8601String(),
        ];
    }

    /** @param array{nombre: string, anio: int, fecha: ?string, fuente: ?string, es_principal?: bool} $data */
    public function crear(ElectoralCampaign $c, array $data, User $user): ElectoralCampaignReference
    {
        return $this->escribir(function () use ($c, $data, $user) {
            $this->bloquear($c);
            $existentes = $this->lista($c);
            $max = (int) config('campanas_electorales.referencias.max');
            if ($existentes->count() >= $max) {
                throw ValidationException::withMessages(['referencia' => "Una campaña puede tener hasta {$max} elecciones de referencia."]);
            }
            $this->nombreLibre($existentes, $data['nombre']);
            $principal = $existentes->isEmpty() || ($data['es_principal'] ?? false);
            if ($principal) {
                $this->quitarPrincipal($c);
            }
            $ref = new ElectoralCampaignReference(array_intersect_key($data, array_flip(['nombre', 'anio', 'fecha', 'fuente'])));
            $ref->forceFill(['electoral_campaign_id' => $c->id, 'es_principal' => $principal, 'created_by' => $user->id, 'updated_by' => $user->id])->save();
            $this->audit($user, 'electoral_campaign.reference.created', $c, $ref, [], null, self::cabecera($ref));

            return $ref;
        });
    }

    public function actualizar(ElectoralCampaign $c, ElectoralCampaignReference $ref, array $data, User $user): ElectoralCampaignReference
    {
        return $this->escribir(function () use ($c, $ref, $data, $user) {
            $this->bloquear($c);
            $this->nombreLibre($this->lista($c)->where('id', '!=', $ref->id), $data['nombre']);
            $antes = self::cabecera($ref);
            if (array_key_exists('es_principal', $data)) {
                if ($data['es_principal'] && ! $ref->es_principal) {
                    $this->quitarPrincipal($c);
                    $ref->es_principal = true;
                } elseif (! $data['es_principal'] && $ref->es_principal) {
                    throw ValidationException::withMessages(['es_principal' => self::SIEMPRE_PRINCIPAL]);
                }
            }
            $ref->fill(array_intersect_key($data, array_flip(['nombre', 'anio', 'fecha', 'fuente'])));
            if (! $ref->isDirty()) {
                return $ref;
            }
            $ref->forceFill(['updated_by' => $user->id])->save();
            $despues = self::cabecera($ref);
            $cambios = [];
            foreach (['nombre', 'anio', 'fecha', 'fuente', 'es_principal'] as $campo) {
                if ($antes[$campo] !== $despues[$campo]) {
                    $cambios[] = ['campo' => $campo, 'antes' => $antes[$campo], 'despues' => $despues[$campo]];
                }
            }
            $this->audit($user, 'electoral_campaign.reference.updated', $c, $ref, ['cambios' => $cambios],
                array_column($cambios, 'antes', 'campo'), array_column($cambios, 'despues', 'campo'));

            return $ref;
        });
    }

    // Deletes the reference and its figures (kept whole in the audit). The newest left becomes the principal one.
    public function borrar(ElectoralCampaign $c, ElectoralCampaignReference $ref, User $user): void
    {
        DB::transaction(function () use ($c, $ref, $user) {
            $this->bloquear($c);
            $valores = $ref->values()->get()->map(fn (ElectoralCampaignReferenceValue $v) => $v->only(['geographic_unit_id', 'puesto_votacion_id', ...self::CAMPOS]))->all();
            $antes = self::cabecera($ref) + ['valores' => $valores];
            $eraPrincipal = $ref->es_principal;
            $ref->delete();
            if ($eraPrincipal) {
                $siguiente = $this->lista($c)->first();
                $siguiente?->forceFill(['es_principal' => true])->save();
            }
            $this->audit($user, 'electoral_campaign.reference.deleted', $c, $ref, ['filas' => count($valores)], $antes, null);
        });
    }

    /**
     * Saves a batch of figures all or nothing. Each item names one target: geographic_unit_id, puesto_votacion_id or
     * puesto_nuevo {nombre, municipio_id, comuna_id?} (a puesto already in the list by that name is used as it is).
     *
     * A territory that ends up a sum takes the sum: an item that names it may only repeat it (key absent is fine). With
     * $sumaPrevia (the Excel) a figure equal to the sum in force before this upload is not a change either.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, array{indice: ?int, campo: ?string, mensaje: string}>  $erroresPrevios  errors found before (Excel cells)
     * @return array{cambiadas: int, recalculadas: int, puestos_creados: array<int, string>}
     *
     * @throws MetasInvalidas
     */
    public function guardarDatos(ElectoralCampaign $c, ElectoralCampaignReference $ref, array $items, User $user, string $accion,
        array $metadata = [], array $erroresPrevios = [], bool $sumaPrevia = false): array
    {
        return DB::transaction(function () use ($c, $ref, $items, $user, $accion, $metadata, $erroresPrevios, $sumaPrevia) {
            $locked = ElectoralCampaign::query()->whereKey($c->id)->lockForUpdate()->first(['id', 'status']);
            if (! $locked || $locked->status !== ElectoralCampaign::ACTIVE) {
                throw new MetasInvalidas([['indice' => null, 'campo' => null, 'mensaje' => ElectoralCampaignAccess::ARCHIVADA]]);
            }
            if (! ElectoralCampaignReference::query()->whereKey($ref->id)->lockForUpdate()->exists()) {
                abort(404);
            }

            $ctx = $this->contexto($c);
            $existentes = [];
            foreach ($ref->values()->get() as $v) {
                $existentes[$v->geographic_unit_id !== null ? 'u:'.$v->geographic_unit_id : 'p:'.$v->puesto_votacion_id] = $v;
            }
            $sumasAntes = $this->sumas($ctx, $existentes);

            $errores = $erroresPrevios;
            $destinos = [];
            $indiceDe = [];
            $finales = [];
            foreach ($items as $i => $item) {
                $destino = $this->destino($item, $ctx);
                if (isset($destino['error'])) {
                    $errores[] = ['indice' => $i, 'campo' => $destino['campo'], 'mensaje' => $destino['error']];

                    continue;
                }
                $clave = $destino['clave'];
                if (isset($indiceDe[$clave])) {
                    $errores[] = ['indice' => $i, 'campo' => $destino['campo'],
                        'mensaje' => $destino['puesto'] ? "El puesto «{$destino['nombre']}» está repetido." : 'Ese territorio está repetido.'];

                    continue;
                }
                $indiceDe[$clave] = $i;
                $destinos[$clave] = $destino;
                $previo = $existentes[$clave] ?? null;
                // A saved sum is not what was typed: a missing key of a territory that was a sum is empty, not the old sum.
                if (! $destino['puesto'] && $sumasAntes[$destino['unidad']]['calculado']) {
                    $previo = null;
                }
                $final = [];
                foreach (self::CAMPOS as $campo) {
                    $final[$campo] = array_key_exists($campo, $item)
                        ? ($item[$campo] === null ? null : (int) $item[$campo])
                        : $previo?->{$campo};
                }
                // Habilitados left empty with hombres and mujeres is their sum (API, Excel and screen say the same).
                if ($final['habilitados'] === null && $final['hombres'] !== null && $final['mujeres'] !== null) {
                    $final['habilitados'] = $final['hombres'] + $final['mujeres'];
                }
                if ($destino['puesto'] && array_key_exists('puestos', $item) && $item['puestos'] !== null) {
                    $errores[] = ['indice' => $i, 'campo' => 'puestos', 'mensaje' => '«Puestos» va solo en el municipio o la comuna, no en un puesto.'];
                }
                // Figures already saved on it may stay or be cleared; only changing them is refused.
                if ($destino['puesto'] && ($destino['suelto'] ?? false) && SumasReferencia::conCifras($final)
                    && $final !== ($previo?->only(self::CAMPOS) ?? [])) {
                    $errores[] = ['indice' => $i, 'campo' => $destino['campo'], 'mensaje' => "El puesto «{$destino['nombre']}» no tiene comuna en la lista común: "
                        .'sus cifras no sumarían en ninguna comuna. Escríbelas en el puesto de su comuna.'];
                }
                if ($destino['puesto']) {
                    foreach (self::cruzadas($final) as [$campo, $mensaje]) {
                        $errores[] = ['indice' => $i, 'campo' => $campo, 'mensaje' => $mensaje];
                    }
                }
                $finales[$clave] = $final;
            }

            // The sums after the batch: a territory that ends up a sum takes it, whatever the item says.
            $sumasDespues = $this->sumas($ctx, $existentes, $finales, $destinos, $sumasAntes);
            foreach ($finales as $clave => $final) {
                $d = $destinos[$clave];
                if ($d['puesto']) {
                    continue;
                }
                $s = $sumasDespues[$d['unidad']];
                if (! $s['calculado']) {
                    foreach (self::cruzadas($final) as [$campo, $mensaje]) {
                        $errores[] = ['indice' => $indiceDe[$clave], 'campo' => $campo, 'mensaje' => $mensaje];
                    }

                    continue;
                }
                $item = $items[$indiceDe[$clave]];
                $previa = $sumasAntes[$d['unidad']];
                foreach (self::CAMPOS as $campo) {
                    if (! array_key_exists($campo, $item)) {
                        continue;
                    }
                    $enviado = $item[$campo] === null ? null : (int) $item[$campo];
                    if ($enviado === $s['valores'][$campo] || ($sumaPrevia && $previa['calculado'] && $enviado === $previa['valores'][$campo])) {
                        continue;
                    }
                    $errores[] = ['indice' => $indiceDe[$clave], 'campo' => $campo, 'mensaje' => self::noSuma($ctx['porId'][$d['unidad']], $s, $campo, $enviado),
                        'suma' => true];
                }
            }
            // Safety net: a sum never says more voted than were enabled.
            if (! $errores) {
                // Comunas first: the municipio only repeats what one of them says.
                $orden = array_merge(array_filter($ctx['filas'], fn ($f) => ! isset($ctx['conComunas'][$f['id']])),
                    array_filter($ctx['filas'], fn ($f) => isset($ctx['conComunas'][$f['id']])));
                foreach ($orden as $f) {
                    $v = $sumasDespues[$f['id']]['valores'];
                    if ($sumasDespues[$f['id']]['calculado'] && $v['votaron'] !== null && $v['habilitados'] !== null && $v['votaron'] > $v['habilitados']) {
                        $errores[] = ['indice' => null, 'campo' => null, 'mensaje' => "{$f['nombre']}: la suma de los que votaron (".TerritorioCampana::miles($v['votaron'])
                            .') pasa la de habilitados ('.TerritorioCampana::miles($v['habilitados']).'). Revisa sus '.($sumasDespues[$f['id']]['suma']['nivel'] === 'comunas' ? 'comunas.' : 'puestos.')];
                    }
                }
            }
            if ($errores) {
                throw new MetasInvalidas($errores);
            }

            $cambios = [];
            $antes = [];
            $despues = [];
            $creados = [];
            $cambiadas = 0;
            $escribir = function (string $clave, array $d, ?ElectoralCampaignReferenceValue $previo, array $final, bool $calculado) use (&$cambios, &$antes, &$despues, $user, $ref): bool {
                $filaCambios = [];
                foreach (self::CAMPOS as $campo) {
                    $v0 = $previo?->{$campo};
                    if ($v0 !== $final[$campo]) {
                        $filaCambios[$campo] = [$v0, $final[$campo]];
                    }
                }
                if ($filaCambios === []) {
                    return false;
                }
                foreach ($filaCambios as $campo => [$v0, $v1]) {
                    $antes[$clave][$campo] = $v0;
                    $despues[$clave][$campo] = $v1;
                    $cambios[] = ['unidad' => $d['unidad'], 'territorio' => $d['territorio'], 'puesto' => $d['puesto'] ? $d['nombre'] : null,
                        'campo' => $campo, 'antes' => $v0, 'despues' => $v1] + ($calculado ? ['calculado' => true] : []);
                }
                if (! SumasReferencia::conCifras($final)) {
                    $previo?->delete();
                } elseif ($previo) {
                    $previo->forceFill($final + ['updated_by' => $user->id])->save();
                } else {
                    (new ElectoralCampaignReferenceValue($final + [
                        'electoral_campaign_reference_id' => $ref->id,
                        'geographic_unit_id' => $d['puesto'] ? null : $d['unidad'],
                        'puesto_votacion_id' => $d['puesto'] ? $d['puesto_id'] : null,
                    ]))->forceFill(['updated_by' => $user->id])->save();
                }

                return true;
            };

            // What was typed: the puestos and the territories that are not a sum.
            foreach ($finales as $clave => $final) {
                $d = $destinos[$clave];
                if (! $d['puesto'] && $sumasDespues[$d['unidad']]['calculado']) {
                    continue;
                }
                if ($d['nuevo']) {
                    if (! SumasReferencia::conCifras($final)) {
                        continue;
                    }
                    $d['puesto_id'] = $this->crearPuesto($c, $ref, $d, $user, $ctx);
                    $creados[] = $d['nombre'];
                }
                if ($escribir($clave, $d, $existentes[$clave] ?? null, $final, false)) {
                    $cambiadas++;
                }
            }

            // The sums: every territory that is one now gets it; one that stopped being a sum (its children were
            // emptied) and was not typed in this batch loses the old sum.
            $recalculadas = 0;
            foreach ($ctx['filas'] as $f) {
                $clave = 'u:'.$f['id'];
                $s = $sumasDespues[$f['id']];
                if ($s['calculado']) {
                    $final = $s['valores'];
                } elseif ($sumasAntes[$f['id']]['calculado'] && ! isset($finales[$clave])) {
                    $final = array_fill_keys(self::CAMPOS, null);
                } else {
                    continue;
                }
                $d = ['unidad' => $f['id'], 'territorio' => $f['nombre'], 'nombre' => $f['nombre'], 'puesto' => false];
                if ($escribir($clave, $d, $existentes[$clave] ?? null, $final, true)) {
                    $recalculadas++;
                }
            }

            if ($cambios) {
                $ref->touch();
                $this->audit($user, $accion, $c, $ref, $metadata + ['filas' => $cambiadas, 'sumas' => $recalculadas, 'puestos_creados' => $creados,
                    'cambios' => $cambios], $antes, $despues);
            }
            if ($creados) {
                $this->matcher->forget();
            }

            return ['cambiadas' => $cambiadas, 'recalculadas' => $recalculadas, 'puestos_creados' => $creados];
        });
    }

    /**
     * SumasReferencia over the campaign rows with the saved figures, or with the batch's final ones on top of them
     * (a new puesto counts in its comuna under its batch key). With $antes, the saved row of a territory that was a sum
     * is not taken as typed: if it stops being a sum, it is empty.
     *
     * @param  array<string, ElectoralCampaignReferenceValue>  $existentes
     */
    private function sumas(array $ctx, array $existentes, array $finales = [], array $destinos = [], array $antes = []): array
    {
        $porUnidad = [];
        $porPuesto = [];
        foreach ($existentes as $clave => $v) {
            if (str_starts_with($clave, 'u:')) {
                if ($antes[substr($clave, 2)]['calculado'] ?? false) {
                    continue;
                }
                $porUnidad[substr($clave, 2)] = $v->only(self::CAMPOS);
            } else {
                $porPuesto[substr($clave, 2)] = $v->only(self::CAMPOS);
            }
        }
        $catalogo = array_map(fn ($p) => ['id' => $p['id'], 'municipio_id' => $p['municipio_id'], 'comuna_id' => $p['comuna_id']], array_values($ctx['puestos']));
        foreach ($finales as $clave => $final) {
            $d = $destinos[$clave];
            if (! $d['puesto']) {
                $porUnidad[$d['unidad']] = $final;
            } elseif ($d['nuevo']) {
                $catalogo[] = ['id' => $clave, 'municipio_id' => $d['municipio_id'], 'comuna_id' => $d['comuna_id']];
                $porPuesto[$clave] = $final;
            } else {
                $porPuesto[$d['puesto_id']] = $final;
            }
        }

        return SumasReferencia::calcular($ctx['filas'], $catalogo, $porUnidad, $porPuesto);
    }

    // «Comuna 1 - Norte suma 22 mesas en sus puestos, no 98. Esa fila se calcula sola: …»
    private static function noSuma(array $f, array $s, string $campo, ?int $enviado): string
    {
        $comunas = $s['suma']['nivel'] === 'comunas';
        $suma = $s['valores'][$campo];
        $nombre = $f['nombre'];
        if ($campo === 'puestos' && $suma === null) {
            return "{$nombre} se calcula de sus comunas y ninguna dice cuántos puestos tiene: deja vacía esa casilla o escribe la cifra en sus comunas.";
        }
        if ($campo === 'puestos') {
            $texto = "{$nombre} tiene ".TerritorioCampana::miles($suma).' '.($suma === 1 ? 'puesto' : 'puestos').' con cifras'.($comunas ? ' en sus comunas' : '');
        } elseif ($suma === null) {
            return "{$nombre} se calcula de sus ".($comunas ? 'comunas y ninguna' : 'puestos y ninguno').' tiene '.self::ETIQUETA[$campo]
                .': deja vacía esa casilla o escribe la cifra en sus '.($comunas ? 'comunas.' : 'puestos.');
        } else {
            $texto = "{$nombre} suma ".TerritorioCampana::miles($suma).' '.self::ETIQUETA[$campo].($comunas ? ' en sus comunas' : ' en sus puestos');
        }

        return $texto.($enviado === null ? ': no se borra a mano.' : ', no '.TerritorioCampana::miles($enviado).'.')
            .' Esa fila se calcula sola: deja vacía la casilla o corrige '.($comunas ? 'las comunas.' : 'los puestos.');
    }

    // [campo, mensaje] of each rule the final figures of one row break.
    public static function cruzadas(array $v): array
    {
        $out = [];
        if ($v['hombres'] !== null && $v['mujeres'] !== null && $v['habilitados'] !== null && $v['habilitados'] !== $v['hombres'] + $v['mujeres']) {
            $out[] = ['habilitados', 'hombres + mujeres ('.TerritorioCampana::miles($v['hombres'] + $v['mujeres']).') no da los habilitados ('
                .TerritorioCampana::miles($v['habilitados']).').'];
        }
        if ($v['votaron'] !== null && $v['habilitados'] === null) {
            $out[] = ['votaron', self::SIN_HABILITADOS];
        }
        if ($v['votaron'] !== null && $v['habilitados'] !== null && $v['votaron'] > $v['habilitados']) {
            $out[] = ['votaron', 'votaron ('.TerritorioCampana::miles($v['votaron']).') es más que habilitados ('
                .TerritorioCampana::miles($v['habilitados']).').'];
        }

        return $out;
    }

    /**
     * What the Detalle gets: the list of references and the chosen one (?referencia=, else the principal) with its
     * figures per visible territory and the comparison with what the campaign has (R3). The puestos come apart
     * (PuestosReferencia, R4).
     */
    public function paraDetalle(ElectoralCampaign $c, array $filas, mixed $refId = null): array
    {
        $refs = $this->lista($c);
        // A ?referencia= of this campaign that was deleted (an old link, F5 after deleting it) shows the principal;
        // one of another campaign is still a 404.
        $borrada = is_string($refId) && Str::isUuid($refId) && ! $refs->contains('id', $refId)
            && ! ElectoralCampaignReference::query()->whereKey($refId)->where('electoral_campaign_id', '<>', $c->id)->exists();
        $sel = $refId !== null && $refId !== '' && ! $borrada ? $this->find($c, $refId) : $refs->first();
        if ($sel === null) {
            return ['referencias' => [], 'referencia' => null];
        }
        $visibles = array_flip(array_column($filas, 'id'));
        $porUnidad = [];
        foreach ($sel->values()->whereNotNull('geographic_unit_id')->get() as $v) {
            if (isset($visibles[$v->geographic_unit_id])) {
                $porUnidad[$v->geographic_unit_id] = $v->only(self::CAMPOS);
            }
        }

        $comparativo = $this->comparativo->calcular($c, $sel, $filas);

        return [
            'referencias' => $refs->map(fn ($r) => self::cabecera($r))->values()->all(),
            'referencia' => self::cabecera($sel) + [
                'filas_por_unidad' => (object) $porUnidad,
                // R3: per visible territory its figures (own or added up, «calculado») and the comparison, and the cards.
                'unidades' => (object) $comparativo['unidades'],
                'tarjetas' => $comparativo['tarjetas'],
            ],
        ];
    }

    // The data of the typing screen: territories (a sum comes worked out, with calculado and what it adds up), the
    // puestos of the campaign's municipios and every saved figure.
    public function pantalla(ElectoralCampaign $c, ElectoralCampaignReference $ref, array $filas): array
    {
        $valores = $ref->values()->get();
        $porUnidad = $valores->whereNotNull('geographic_unit_id')->keyBy('geographic_unit_id');
        $porPuesto = $valores->whereNotNull('puesto_votacion_id')->keyBy('puesto_votacion_id');
        $ctx = $this->contexto($c, $filas);
        $sumas = SumasReferencia::calcular($filas,
            array_map(fn ($p) => ['id' => $p['id'], 'municipio_id' => $p['municipio_id'], 'comuna_id' => $p['comuna_id']], array_values($ctx['puestos'])),
            $porUnidad->map(fn ($v) => $v->only(self::CAMPOS))->all(), $porPuesto->map(fn ($v) => $v->only(self::CAMPOS))->all());
        $comunasCon = [];
        foreach ($filas as $f) {
            if ($f['tipo'] === 'municipality') {
                $comunasCon[$f['id']] = $this->access->territorio()->comunasDe($f['id']) !== [];
            }
        }

        return [
            'referencia' => self::cabecera($ref),
            'filas' => array_map(fn ($f) => [
                'id' => $f['id'], 'nombre' => $f['nombre'], 'tipo' => $f['tipo'], 'codigo' => $f['codigo'], 'padre_id' => $f['padre_id'],
                'municipio_id' => $f['municipio_id'], 'con_comunas' => $f['tipo'] === 'municipality' ? $comunasCon[$f['id']] : false,
                'valores' => $sumas[$f['id']]['valores'],
                'calculado' => $sumas[$f['id']]['calculado'],
                'suma' => $sumas[$f['id']]['suma'],
            ], $filas),
            'puestos' => array_values(array_map(fn ($p) => [
                'id' => $p['id'], 'nombre' => $p['nombre'], 'municipio_id' => $p['municipio_id'], 'comuna_id' => $p['comuna_id'],
                'digitado' => $p['fuente'] === self::fuentePuesto(),
                'valores' => $porPuesto->get($p['id'])?->only(self::CAMPOS),
            ], $ctx['puestos'])),
        ];
    }

    // Territories, municipios and puestos a batch may name.
    private function contexto(ElectoralCampaign $c, ?array $filas = null): array
    {
        $t = $this->access->territorio();
        $filas ??= $t->filas($c->scope_level, $this->access->territoryIds($c));
        $porId = array_column($filas, null, 'id');
        $municipios = array_values(array_unique(array_column($filas, 'municipio_id')));
        // A JAL only reaches the puestos of its comuna; any other campaign every puesto of its municipios.
        $soloComunas = $c->scope_level === ElectoralCampaign::SCOPE_COMUNA ? array_flip(array_column($filas, 'id')) : null;

        $puestos = [];
        $porNombre = [];
        $rows = $municipios === [] ? [] : DB::table('puestos_votacion')->whereIn('municipio_id', $municipios)
            ->orderBy('nombre_normalizado')->orderBy('id')
            ->get(['id', 'nombre', 'nombre_normalizado', 'municipio_id', 'comuna_unit_id', 'alias', 'fuente']);
        foreach ($rows as $r) {
            if ($soloComunas !== null && ($r->comuna_unit_id === null || ! isset($soloComunas[$r->comuna_unit_id]))) {
                continue;
            }
            $alias = array_values(array_filter(array_map(fn ($a) => PuestoNormalizer::normalize((string) $a), json_decode((string) $r->alias, true) ?: [])));
            $puestos[$r->id] = ['id' => $r->id, 'nombre' => $r->nombre, 'norm' => $r->nombre_normalizado, 'municipio_id' => $r->municipio_id,
                'comuna_id' => $r->comuna_unit_id, 'alias' => $alias, 'fuente' => $r->fuente];
            foreach ([$r->nombre_normalizado, ...$alias] as $n) {
                $porNombre[$r->municipio_id.'|'.$n] ??= $r->id;
            }
        }
        // A puesto of a JAL's municipio outside its comuna still blocks a new one with that name (it is the same puesto).
        $todos = [];
        foreach ($rows as $r) {
            $todos[$r->municipio_id][] = ['id' => $r->id, 'nombre' => $r->nombre, 'norm' => $r->nombre_normalizado, 'comuna_id' => $r->comuna_unit_id,
                'alias' => array_values(array_filter(array_map(fn ($a) => PuestoNormalizer::normalize((string) $a), json_decode((string) $r->alias, true) ?: [])))];
        }

        return ['filas' => $filas, 'porId' => $porId, 'municipios' => array_flip($municipios), 'soloComunas' => $soloComunas,
            'puestos' => $puestos, 'porNombre' => $porNombre, 'todos' => $todos,
            'conComunas' => array_flip(array_values(array_filter(array_column($filas, 'padre_id'))))];
    }

    // The row an item names: ['clave', 'puesto' (bool), 'nuevo' (bool), 'unidad', 'territorio', 'nombre', ...] or ['error', 'campo'].
    private function destino(array $item, array &$ctx): array
    {
        $destinos = array_values(array_filter(['geographic_unit_id', 'puesto_votacion_id', 'puesto_nuevo'], fn ($k) => isset($item[$k])));
        if (count($destinos) > 1) {
            return ['error' => 'Elige un solo destino: un territorio, un puesto o un puesto nuevo.', 'campo' => $destinos[0]];
        }
        if (isset($item['geographic_unit_id'])) {
            $f = is_string($item['geographic_unit_id']) ? ($ctx['porId'][$item['geographic_unit_id']] ?? null) : null;
            if ($f === null) {
                return ['error' => self::NO_ES_DE_LA_CAMPANA, 'campo' => 'geographic_unit_id'];
            }

            return ['clave' => 'u:'.$f['id'], 'campo' => 'geographic_unit_id', 'puesto' => false, 'nuevo' => false, 'unidad' => $f['id'],
                'territorio' => $f['nombre'], 'nombre' => $f['nombre']];
        }
        if (isset($item['puesto_votacion_id'])) {
            $p = is_string($item['puesto_votacion_id']) ? ($ctx['puestos'][$item['puesto_votacion_id']] ?? null) : null;
            if ($p === null) {
                return ['error' => self::PUESTO_FUERA, 'campo' => 'puesto_votacion_id'];
            }

            return $this->destinoPuesto($p, $ctx);
        }
        if (isset($item['puesto_nuevo']) && is_array($item['puesto_nuevo'])) {
            return $this->destinoNuevo($item['puesto_nuevo'], $ctx);
        }

        return ['error' => self::NO_ES_DE_LA_CAMPANA, 'campo' => 'geographic_unit_id'];
    }

    private function destinoPuesto(array $p, array $ctx): array
    {
        $unidad = $p['comuna_id'] ?? $p['municipio_id'];

        // A puesto without comuna in a municipio that has comunas belongs to no sum.
        return ['clave' => 'p:'.$p['id'], 'campo' => 'puesto_votacion_id', 'puesto' => true, 'nuevo' => false, 'puesto_id' => $p['id'],
            'unidad' => $unidad, 'territorio' => $ctx['porId'][$unidad]['nombre'] ?? null, 'nombre' => $p['nombre'],
            'suelto' => $p['comuna_id'] === null && isset($ctx['conComunas'][$p['municipio_id']])];
    }

    private function destinoNuevo(array $n, array &$ctx): array
    {
        $campo = 'puesto_nuevo';
        $municipio = is_string($n['municipio_id'] ?? null) ? $n['municipio_id'] : null;
        if ($municipio === null || ! isset($ctx['municipios'][$municipio])) {
            return ['error' => self::NO_ES_DE_LA_CAMPANA, 'campo' => $campo];
        }
        $nombre = trim((string) preg_replace('/\s+/u', ' ', (string) ($n['nombre'] ?? '')));
        $norm = PuestoNormalizer::normalize($nombre);
        if ($norm === '') {
            return ['error' => 'Escribe el nombre del puesto.', 'campo' => $campo];
        }
        // It goes to the list every group shares: a real name (3+ letters, no markup or symbols), not any text.
        if (! preg_match('/^[\pL\pN][\pL\pN .,°º#\-\/()]{2,199}$/u', $nombre) || preg_match_all('/\pL/u', $nombre) < 3) {
            return ['error' => 'Escribe un nombre de puesto válido: letras, números y . , - / ( ) #.', 'campo' => $campo];
        }
        $comuna = is_string($n['comuna_id'] ?? null) && $n['comuna_id'] !== '' ? $n['comuna_id'] : null;
        $comunas = array_column($this->access->territorio()->comunasDe($municipio), null, 'id');

        // The same puesto, by name or alias: it is used as it is, without changing its comuna.
        $existente = $ctx['porNombre'][$municipio.'|'.$norm] ?? null;
        if ($existente === null) {
            foreach ($ctx['todos'][$municipio] ?? [] as $p) {
                if ($p['norm'] === $norm || in_array($norm, $p['alias'], true)) {
                    return ['error' => ($p['nuevo'] ?? false) ? "El puesto «{$p['nombre']}» está repetido." : self::PUESTO_FUERA, 'campo' => $campo];
                }
            }
        }
        if ($existente !== null) {
            $p = $ctx['puestos'][$existente];
            if ($comuna !== null && $p['comuna_id'] !== $comuna) {
                $donde = $p['comuna_id'] !== null ? 'es de '.($comunas[$p['comuna_id']]['nombre'] ?? 'otra comuna') : 'no tiene comuna';

                return ['error' => "El puesto «{$p['nombre']}» {$donde} en la lista común; no se cambia desde aquí.", 'campo' => $campo];
            }

            return $this->destinoPuesto($p, $ctx);
        }

        if ($comunas !== [] && $comuna === null) {
            return ['error' => 'Di la comuna o corregimiento del puesto.', 'campo' => $campo];
        }
        if ($comunas === [] && $comuna !== null) {
            return ['error' => 'Ese municipio no tiene comunas: deja vacía la comuna del puesto.', 'campo' => $campo];
        }
        if ($comuna !== null && (! isset($comunas[$comuna]) || ($ctx['soloComunas'] !== null && ! isset($ctx['soloComunas'][$comuna])))) {
            return ['error' => 'Esa comuna no es de esta campaña.', 'campo' => $campo];
        }
        if (mb_strlen($nombre) > 200) {
            return ['error' => 'El nombre del puesto es muy largo (máximo 200 letras).', 'campo' => $campo];
        }

        // A name close to one in the list is most likely a typo of it.
        $parecido = null;
        $core = PuestoNormalizer::core($norm);
        foreach ($ctx['todos'][$municipio] ?? [] as $p) {
            $nombres = [$p['norm'], ...$p['alias']];
            $score = max(array_map(fn ($x) => $core === PuestoNormalizer::core($x) ? 1.0 : Trigram::similarity($norm, $x), $nombres));
            if ($score >= PuestoMatcher::MIN_SIMILARITY && ($parecido === null || $score > $parecido[1])) {
                $parecido = [$p['nombre'], $score];
            }
        }
        if ($parecido !== null) {
            return ['error' => "¿Es «{$parecido[0]}»? Escribe ese nombre exacto.", 'campo' => $campo];
        }

        $unidad = $comuna ?? $municipio;
        // The next rows of the batch compare against this one too (two typings of the same new puesto).
        $ctx['todos'][$municipio][] = ['id' => null, 'nombre' => Str::upper($nombre), 'norm' => $norm, 'comuna_id' => $comuna, 'alias' => [], 'nuevo' => true];

        return ['clave' => 'n:'.$municipio.'|'.$norm, 'campo' => $campo, 'puesto' => true, 'nuevo' => true, 'puesto_id' => null,
            'municipio_id' => $municipio, 'comuna_id' => $comuna, 'norm' => $norm, 'unidad' => $unidad,
            'territorio' => $ctx['porId'][$unidad]['nombre'] ?? ($comunas[$unidad]['nombre'] ?? null), 'nombre' => Str::upper($nombre)];
    }

    private function crearPuesto(ElectoralCampaign $c, ElectoralCampaignReference $ref, array $d, User $user, array $ctx): string
    {
        $id = (string) Str::uuid();
        $now = now();
        DB::table('puestos_votacion')->insert([
            'id' => $id, 'municipio_id' => $d['municipio_id'], 'nombre' => $d['nombre'], 'nombre_normalizado' => $d['norm'],
            'comuna_unit_id' => $d['comuna_id'], 'comuna_origen' => null, 'direccion' => null, 'fuente' => self::fuentePuesto(),
            'anio' => $ref->anio, 'alias' => null, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $municipio = $ctx['porId'][$d['municipio_id']]['nombre'] ?? null;
        $this->audit($user, 'electoral_campaign.reference.puesto_created', $c, $ref, [
            'puesto_id' => $id, 'puesto' => $d['nombre'], 'municipio_id' => $d['municipio_id'], 'municipio' => $municipio,
            'comuna_id' => $d['comuna_id'], 'fuente' => self::fuentePuesto(),
            'cambios' => [['unidad' => $d['unidad'], 'territorio' => $d['territorio'], 'puesto' => $d['nombre'], 'campo' => 'puesto_votacion',
                'antes' => null, 'despues' => $d['nombre']]],
        ], null, ['puesto_id' => $id, 'nombre' => $d['nombre'], 'comuna_id' => $d['comuna_id']]);

        return $id;
    }

    // Serializes the writes of one campaign and re-reads its status under the lock (archived meanwhile: 422).
    private function bloquear(ElectoralCampaign $c): void
    {
        $locked = ElectoralCampaign::query()->whereKey($c->id)->lockForUpdate()->first(['id', 'status']);
        if (! $locked || $locked->status !== ElectoralCampaign::ACTIVE) {
            throw new BusinessRuleException(ElectoralCampaignAccess::ARCHIVADA, 422);
        }
    }

    private function nombreLibre(Collection $otras, string $nombre): void
    {
        $buscado = mb_strtolower(trim($nombre));
        if ($otras->contains(fn (ElectoralCampaignReference $r) => mb_strtolower($r->nombre) === $buscado)) {
            throw ValidationException::withMessages(['nombre' => self::NOMBRE_REPETIDO]);
        }
    }

    private function quitarPrincipal(ElectoralCampaign $c): void
    {
        ElectoralCampaignReference::query()->where('electoral_campaign_id', $c->id)->where('es_principal', true)
            ->update(['es_principal' => false, 'updated_at' => now()]);
    }

    // A unique index hit by a concurrent write is a 422 on the name, never a 500.
    private function escribir(callable $fn): ElectoralCampaignReference
    {
        try {
            return DB::transaction($fn);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['nombre' => self::NOMBRE_REPETIDO]);
        }
    }

    private function audit(User $user, string $action, ElectoralCampaign $c, ElectoralCampaignReference $ref, array $metadata, ?array $before, ?array $after): void
    {
        AuditLog::create([
            'user_id' => $user->id,
            'action' => $action,
            'entity_type' => 'electoral_campaign',
            'entity_id' => $c->id,
            'metadata' => ['name' => $c->name, 'referencia_id' => $ref->id, 'referencia' => $ref->nombre] + $metadata,
            'before_state' => $before,
            'after_state' => $after,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
