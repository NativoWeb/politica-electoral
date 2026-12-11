<?php

namespace App\Actions\Votantes;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Concerns\ScopesTerritory;
use App\Models\Lider;
use App\Services\Import\TextNormalizer;
use App\Support\AlcancePolitico;
use App\Support\Cedula;
use App\Support\GeoTerritory;
use App\Support\MigracionFlags;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpdateVotante
{
    use ScopesTerritory;

    public const AMBIGUOUS_RENAME_WARNING = 'Se renombró solo el votante: hay varias personas electorales con el nombre anterior en el municipio y no se pudo saber cuál es la vinculada.';

    // Set by handle() when a rename could not be propagated to the linked electoral person.
    public ?string $warning = null;

    // Set by handle(): the changed fields with their previous and new values (for the audit's before/after state).
    public array $before = [];

    public array $after = [];

    // Set by handle(): [from, to] ids of the municipio when the ficha was moved to another one (null: it was not).
    public ?array $movido = null;

    // Set by handle(): [from, to] ids of the comuna when the move changed it.
    public ?array $comunaMovida = null;

    // NOT NULL columns of lideres: an emptied form field arrives as null and must not reach the database.
    private const NOT_NULL_DEFAULTS = [
        'cargo' => '', 'votos' => 0, 'nivel_confianza' => 'sin_llamar', 'tipo' => 'directorio',
        'destacado' => false, 'militante' => false, 'autoriza_datos' => false, 'verificado' => false,
        'fallecido' => false, 'empresario' => false, 'reservista' => false, 'funcionario' => false,
        'exfuncionario' => false, 'gran_elector' => false,
    ];

    // es_lider: null means "not sent", never "unmark" (App\Support\EsLider).
    private const NOT_CLEARABLE = ['nombre', 'municipio', 'es_lider'];

    public static function withoutNulls(array $data): array
    {
        foreach ($data as $key => $value) {
            if ($value !== null) {
                continue;
            }
            if (in_array($key, self::NOT_CLEARABLE, true)) {
                unset($data[$key]);
            } elseif (array_key_exists($key, self::NOT_NULL_DEFAULTS)) {
                $data[$key] = self::NOT_NULL_DEFAULTS[$key];
            }
        }

        return $data;
    }

    // $data must already be restricted to the fields the caller may change.
    public function handle(string $id, array $data): Lider
    {
        $this->warning = null;
        $this->before = $this->after = [];
        $this->movido = $this->comunaMovida = null;
        $data = Cedula::normalizeFields(self::withoutNulls($data));

        $lider = Lider::find($id);
        if (! $lider) {
            throw new BusinessRuleException('No encontrado.', 404);
        }
        $this->authorizeLiderRow($lider, true);
        $data = $this->mover($lider, $data);
        $this->ensureReferenteRegistered($data['referente_documento'] ?? null, $lider->referente_documento);

        $cedula = $data['cedula'] ?? null;
        // The form resends the cédula on every save; an unchanged one (even if stored with dots) is left as is.
        if ($cedula !== null && $cedula === Cedula::normalize($lider->cedula)) {
            unset($data['cedula']);
        } elseif ($cedula !== null && $cedula !== '') {
            $existente = DB::table('lideres')->where('campaign_id', $lider->campaign_id)
                ->where('cedula', $cedula)->where('id', '!=', $id)->first();
            if ($existente) {
                // UnifyRecords needs this class: resolved here, not injected.
                $clash = app(UnifyRecords::class)->cedulaClash($id, $existente);

                throw new BusinessRuleException($clash['message'], 422, ['duplicado' => $clash['duplicado']]);
            }
        }

        $nuevoNombre = isset($data['nombre']) && is_string($data['nombre']) ? self::normalizeName($data['nombre']) : null;
        if ($nuevoNombre !== null) {
            $data['nombre'] = $nuevoNombre;
            if ($lider->nombre !== null && $nuevoNombre === self::normalizeName($lider->nombre)) {
                $nuevoNombre = null;
            }
        }

        try {
            DB::transaction(function () use ($lider, $data, $nuevoNombre) {
                $personaARenombrar = null;
                // Electoral persons are shared: only the platform renames them.
                if ($nuevoNombre !== null && $this->campaign()->canEditElectoral()) {
                    $candidatos = $this->linkedPersonIds($lider);
                    if ($candidatos->count() === 1) {
                        $personaARenombrar = $candidatos->first();
                    } elseif ($candidatos->count() > 1) {
                        $this->warning = self::AMBIGUOUS_RENAME_WARNING;
                    }
                }

                $original = $lider->getOriginal();
                $lider->update($data);
                $changed = array_keys(array_diff_key($lider->getChanges(), ['updated_at' => true]));
                $this->before = array_intersect_key($original, array_flip($changed));
                $this->after = $lider->only($changed);

                if ($this->movido) {
                    // A municipio is never both the origin and an alcance político of the same ficha; the rest of its alcance stays.
                    if (AlcancePolitico::disponible()) {
                        SetAlcancePolitico::limpiarOrigen($lider->id, $this->movido[1]);
                    }
                    if (($original['comuna_id'] ?? null) !== $lider->comuna_id) {
                        $this->comunaMovida = [$original['comuna_id'] ?? null, $lider->comuna_id];
                    }
                }

                if ($personaARenombrar) {
                    self::renamePerson($personaARenombrar, $nuevoNombre);
                }
            });
        } catch (UniqueConstraintViolationException) {
            throw new BusinessRuleException("Ya existe un líder con cédula {$cedula}.");
        }
        MigracionFlags::clearCompleted($lider->id);

        return $lider;
    }

    // The ficha's new municipio (Votantes' «Ubicación», same fields as the Mapa Político's updatePersona: geographic_unit_id,
    // municipio and provincia). Returns $data without «municipio_id» and with those fields when the municipio changes.
    // Who edits needs the ficha's origin AND the destination inside their territory (a ficha seen only by alcance político
    // never gets here: authorizeLiderRow(write) refused it). The comuna follows from the Lider model's cascade: the old
    // one belonged to the old municipio, so it is recomputed from the barrio, the address and the polling station.
    private function mover(Lider $lider, array $data): array
    {
        if (! array_key_exists('municipio_id', $data)) {
            return $data;
        }
        $destino = $data['municipio_id'];
        unset($data['municipio_id']);
        if ($destino === null || $destino === $lider->geographic_unit_id) {
            return $data;
        }
        $geo = DB::table('geographic_units as g')->leftJoin('geographic_units as p', 'p.id', '=', 'g.parent_id')
            ->where('g.id', $destino)->where('g.type', 'municipality')
            ->first(['g.id', 'g.canonical_name', 'p.canonical_name as provincia']);
        if (! $geo) {
            throw ValidationException::withMessages(['municipio_id' => 'El municipio no existe o no es un municipio.']);
        }
        $this->authorizeDestinationGeo($geo->id);
        $this->movido = [$lider->geographic_unit_id, $geo->id];

        return $data + ['geographic_unit_id' => $geo->id, 'municipio' => $geo->canonical_name, 'provincia' => $geo->provincia ?? ''];
    }

    public static function normalizeName(string $name): string
    {
        return preg_replace('/\s+/u', ' ', trim($name));
    }

    // Electoral persons linked to a lider by its CURRENT name (case-insensitive) with a candidacy held where the lider
    // is: its municipio, or a contest above it (Cámara, Asamblea, Gobernación) or national. Only while this lider is
    // the campaign's one ficha with that name in the contest's territory: with a namesake, which one it is is unknown.
    public function linkedPersonIds(object $lider): Collection
    {
        if (! $lider->geographic_unit_id || ! $lider->nombre) {
            return collect();
        }

        $matches = DB::table('persons as p')
            ->join('candidacies as c', 'c.person_id', '=', 'p.id')
            ->join('contests as con', 'c.contest_id', '=', 'con.id')
            ->whereRaw('LOWER(TRIM(p.full_name)) = LOWER(TRIM(?))', [$lider->nombre])
            ->distinct()
            ->get(['p.id', 'con.geographic_unit_id as contest_geo_id']);

        return $matches
            ->filter(fn ($m) => GeoTerritory::covers($m->contest_geo_id, $lider->geographic_unit_id)
                && $this->onlyNamesakeIn($lider, $m->contest_geo_id))
            ->pluck('id')
            ->unique()
            ->values();
    }

    private function onlyNamesakeIn(object $lider, ?string $contestGeoId): bool
    {
        return DB::table('lideres')
            ->where(fn ($q) => ($lider->campaign_id ?? null) === null
                ? $q->whereNull('campaign_id')
                : $q->where('campaign_id', $lider->campaign_id))
            ->whereRaw('LOWER(TRIM(nombre)) = LOWER(TRIM(?))', [$lider->nombre])
            ->when($contestGeoId !== null, fn ($q) => $q->whereIn('geographic_unit_id', GeoTerritory::selfAndDescendants($contestGeoId)))
            ->count() === 1;
    }

    public static function renamePerson(string $personId, string $fullName): void
    {
        DB::table('persons')->where('id', $personId)->update([
            ...TextNormalizer::splitName($fullName),
            'full_name' => $fullName,
            'normalized_name' => TextNormalizer::normalizeName($fullName),
            'updated_at' => now(),
        ]);
    }
}
