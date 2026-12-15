<?php

namespace App\Http\Controllers;

use App\Actions\Eventos\ApproveAttendees;
use App\Actions\Votantes\AddNexo;
use App\Actions\Votantes\AddReferido;
use App\Actions\Votantes\FindPossibleDuplicates;
use App\Actions\Votantes\LinkCandidateToLider;
use App\Actions\Votantes\MergeLideres;
use App\Actions\Votantes\SetAlcancePolitico;
use App\Actions\Votantes\UnifyRecords;
use App\Actions\Votantes\UpdateVotante;
use App\Http\Controllers\Concerns\FiltersByCargo;
use App\Http\Controllers\Concerns\ScopesTerritory;
use App\Http\Middleware\AuditActivity;
use App\Models\Campaign;
use App\Models\Lider;
use App\Models\Person;
use App\Models\PoliticalOrganization;
use App\Rules\NombreSinNumeros;
use App\Rules\OpcionDeCatalogo;
use App\Services\CachedQueries;
use App\Services\Configuracion\Ajuste;
use App\Services\Cupos\Resumen2027;
use App\Services\Eventos\EventScope;
use App\Services\FichaCatalogos;
use App\Services\Geo\ComunaAssigner;
use App\Services\Geo\ComunaCatalog;
use App\Support\AlcancePolitico;
use App\Support\Cargos2027;
use App\Support\Cedula;
use App\Support\EsLider;
use App\Support\GeoTerritory;
use App\Support\MigracionFlags;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class MapaPoliticoController extends Controller
{
    use FiltersByCargo, ScopesTerritory;

    // Digits from which a cédula search also matches the cédulas starting with them.
    public const CEDULA_PREFIX_MIN = 6;

    // Fichas of a cédula search whose candidates are looked up (a prefix may match several).
    private const CEDULA_LINK_MAX = 50;

    // #3: Escape LIKE wildcards to prevent wildcard injection
    private function escapeLike(string $value): string
    {
        // The backslash first: escaping it after % and _ would double the escapes just added.
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    // #7/#8: Cache static IDs that never change
    private function officeId(string $name): ?string
    {
        return Cache::remember("office_id:{$name}", 3600, fn () => DB::table('offices')->where('name', $name)->value('id'));
    }

    // Fichas created by approving event attendees (lideres.tipo = asistente_evento) are their own section, off by
    // default: only ?tipo=...asistentes_evento lists them, so the default counts stay as before. Only for who may see
    // event attendees (view.eventos or manage.eventos): anyone else sees those fichas as ordinary lideres, with no
    // mention of events anywhere (sections, labels, filters, exports, offline).
    public const ASISTENTES_EVENTO = 'asistentes_evento';

    public const ASISTENTES_EVENTO_LABEL = 'Asistentes a eventos';

    public const AREA_METROPOLITANA = 'Área Metropolitana';

    // Voters (Electo migration, lideres.tipo = votante): their own section, counted by SQL and loaded by pages.
    public const VOTANTES = 'votantes';

    public const VOTANTES_LABEL = 'Votantes';

    // Sections listed from the lideres table, in the order the listing merges them: key => label (tipo_registro).
    public const PERSON_SECTIONS = [
        'lideres' => 'Líderes',
        'nuevos_lideres' => 'Nuevos Líderes',
        'directorio' => 'Directorio Municipal',
        self::ASISTENTES_EVENTO => self::ASISTENTES_EVENTO_LABEL,
        self::VOTANTES => self::VOTANTES_LABEL,
    ];

    // Rows of each person section in the listing and of each "Ver más" page: defaults of the ajuste mapa.tamano_pagina.
    public const SECTION_LIMIT = 200;

    // Rows of each person section in an export (Excel) or for the agent: a city has tens of thousands of voters.
    // Default of the ajuste mapa.export_max_filas.
    public const EXPORT_MAX_ROWS = 10000;

    public const AREA_METROPOLITANA_MUNICIPIOS = ['Bucaramanga', 'Floridablanca', 'Piedecuesta', 'Girón', 'Rionegro', 'Lebrija'];

    // Cámara candidates endorsed by a party that ran inside a coalition list; votes are reported under the list name.
    private const CAMARA_LIST_BY_PARTY = [
        'ALIANZA VERDE' => 'VERDE / EN MARCHA',
        'NUEVO LIBERALISMO' => 'MIRA / NUEVO LIBERAL',
    ];

    private function renamePerson(string $personId, string $fullName): void
    {
        UpdateVotante::renamePerson($personId, $fullName);
    }

    private function linkedLiderId(object $person): ?string
    {
        return app(LinkCandidateToLider::class)->linkedLiderId($person);
    }

    private function candidatePartido(string $personId): ?string
    {
        return DB::table('candidacies as c')
            ->join('candidacy_endorsements as ce', fn ($j) => $j->on('ce.candidacy_id', '=', 'c.id')->where('ce.is_primary', true))
            ->join('political_organizations as po', 'ce.organization_id', '=', 'po.id')
            ->where('c.person_id', $personId)
            ->value('po.canonical_name');
    }

    private function candidateVotos(string $personId): int
    {
        return (int) DB::table('electoral_results as er')
            ->join('candidacies as c', 'er.candidacy_id', '=', 'c.id')
            ->where('c.person_id', $personId)
            ->where('er.metric_type', 'votes')
            ->sum('er.value');
    }

    private function corporationId(string $name): ?string
    {
        return Cache::remember("corp_id:{$name}", 3600, fn () => DB::table('corporations')->where('name', $name)->value('id'));
    }

    // #8: Reusable votes subquery
    private function votesSubQuery(?string $munId = null, ?array $provinciaIds = null)
    {
        $q = DB::table('electoral_results')
            ->whereIn('metric_type', ['votes', 'nominal_votes'])
            ->select('candidacy_id', DB::raw('SUM(value) as votos'))
            ->groupBy('candidacy_id');

        if ($munId) {
            $q->where('geographic_unit_id', $munId);
        } elseif ($provinciaIds) {
            $q->whereIn('geographic_unit_id', $provinciaIds);
        }

        return $q;
    }

    public function index(Request $request)
    {
        [
            'data' => $data, 'municipios' => $municipios, 'provincias' => $provincias, 'municipioInfo' => $municipioInfo,
            'munId' => $munId, 'provinciaIds' => $provinciaIds, 'partido' => $partido, 'campana' => $campana,
            'applyEstado' => $applyEstado, 'sectionPaging' => $sectionPaging, 'alcancePorSeccion' => $alcancePorSeccion,
        ] = $this->rows($request);

        $cargosDisponibles = collect($data)->pluck('cargo')->filter()->flatMap(fn ($c) => array_map('trim', explode(',', $c)))->unique()->filter()->sort()->values()->toArray();

        $barriosQuery = $this->visibleLideres();
        $applyEstado($barriosQuery);
        $barriosQuery->select('barrio')->distinct()->whereNotNull('barrio')->where('barrio', '!=', '');
        if (self::seesEventos() && ! in_array(self::ASISTENTES_EVENTO, self::effectiveTipos($request), true)) {
            $barriosQuery->where(fn ($q) => $q->where('tipo', '!=', ApproveAttendees::TIPO)->orWhereNull('tipo'));
        }
        if ($munId) {
            $barriosQuery->where('geographic_unit_id', $munId);
        } else {
            $this->scopeToTerritory($barriosQuery);
        }
        $barrios = $barriosQuery->pluck('barrio')->sort()->values()->toArray();

        $sectionCounts = self::sectionCounts($data);

        $partyTotals = $this->campaign()->seesElectoralResults() ? $this->partyTotalsWithLista($munId, $provinciaIds) : [];
        if ($partido) {
            $partyTotals = array_map(fn ($list) => array_values(array_filter($list, fn ($p) => mb_strtoupper($p['partido'] ?? '') === mb_strtoupper($partido))), $partyTotals);
        }

        return Inertia::render('MapaPolitico', [
            // The «cupos 2027» card: only when the cargo filter is made of 2027 cargos alone, else null.
            'resumen2027' => Cargos2027::esVista($this->parseCargos($request->input('cargo')))
                ? $this->resumen2027($request)
                : null,
            'data' => array_values($data),
            'municipios' => $municipios,
            'provincias' => $provincias,
            'municipioInfo' => $municipioInfo,
            'cargosDisponibles' => $cargosDisponibles,
            'cargosPorTipo' => app(FichaCatalogos::class)->cargosPorTipo(),
            'cargoCategorias' => app(FichaCatalogos::class)->cargoCategorias(),
            'barrios' => $barrios,
            'sectionCounts' => $sectionCounts,
            'sectionPaging' => $sectionPaging,
            // label => how many fichas of that section show only by alcance político (they are inside sectionCounts and
            // sectionPaging.total: subtract them for the count by origin). Empty when nobody has alcance in the listing.
            'sectionAlcance' => $alcancePorSeccion,
            'partyTotals' => $partyTotals,
            'filters' => array_merge(
                $request->only(['municipio', 'cargo', 'search', 'provincia', 'partido', 'barrio', 'destacado', 'profesion', 'estado']),
                AlcancePolitico::modoDe($request) !== AlcancePolitico::AMBOS ? ['alcance' => AlcancePolitico::modoDe($request)] : [],
                $request->has('tipo') ? ['tipo' => implode(',', self::effectiveTipos($request))] : [],
                $campana ? ['campana' => $campana] : [],
            ),
        ]);
    }

    // The cupos of the 2027 card (App\Services\Cupos\Resumen2027). The scope is what the page filters by (a municipio, a provincia) or every
    // municipio of Santander the user sees. It never depends on the search, the party or the estado: it counts the ACTIVE fichas of the
    // grupo (and its subgrupos, as the table does) whose origin is in the user's territory; fichas seen only by alcance político are not «ours».
    // One query: the fichas with a 2027 cargo are few, so they are read and counted here (the cargo text is split and compared in PHP:
    // the same on SQLite and PostgreSQL).
    public function resumen2027(Request $request): ?array
    {
        $fichas = $this->visibleLideres()
            ->where('lideres.is_active', true)
            ->where(fn ($q) => $q->where('lideres.fallecido', false)->orWhereNull('lideres.fallecido'))
            ->where('lideres.cargo', 'like', '%2027%');
        $this->scopeToTerritory($fichas, 'lideres.geographic_unit_id');
        if ($campana = $this->campaign()->filterId($request->input('campana'))) {
            $fichas->where('lideres.campaign_id', $campana);
        }

        $conteos = [];
        foreach ($fichas->get(['lideres.id', 'lideres.cargo', 'lideres.geographic_unit_id']) as $ficha) {
            $claves = array_unique(array_filter(array_map(fn ($c) => Cargos2027::clave($c), explode(',', (string) $ficha->cargo))));
            foreach ($claves as $clave) {
                $conteos[$clave][$ficha->geographic_unit_id ?? ''] = ($conteos[$clave][$ficha->geographic_unit_id ?? ''] ?? 0) + 1;
            }
        }

        // The scope with the same rules as rows(): a municipio id (outside the user's territory = no filter), else a provincia, else all.
        $user = $request->user();
        $allowed = $user?->allowedGeoIds();
        $visibles = array_values(array_filter(CachedQueries::filterMunicipios($this->campaign()->visibleIds()),
            fn ($m) => ! $allowed || in_array($m['id'], $allowed)));
        $municipios = array_values(array_filter($visibles, fn ($m) => CachedQueries::isSantander($m)));
        $porId = array_column($municipios, null, 'id');
        $munId = $request->input('municipio');
        $provincia = $request->input('provincia');
        // The card is Santander's: a municipio or provincia of «Fuera de Santander» gets no card.
        $fuera = array_values(array_filter($visibles, fn ($m) => ! CachedQueries::isSantander($m)));
        if (is_string($munId) && in_array($munId, array_column($fuera, 'id'), true)) {
            return null;
        }
        if (is_string($munId) && Str::isUuid($munId) && isset($porId[$munId])) {
            $alcance = ['tipo' => 'municipio', 'nombre' => $porId[$munId]['name']];
            $ids = [$munId];
        } elseif (is_string($provincia) && $provincia !== '' && ($ids = $this->idsDeProvincia($municipios, $provincia)) !== []) {
            $alcance = ['tipo' => 'provincia', 'nombre' => $provincia];
        } elseif (is_string($provincia) && $provincia !== '' && $this->idsDeProvincia($fuera, $provincia) !== []) {
            return null;
        } elseif ($allowed && count($municipios) === 1) {
            $alcance = ['tipo' => 'municipio', 'nombre' => $municipios[0]['name']];
            $ids = [$municipios[0]['id']];
        } elseif ($allowed) {
            $provincias = array_values(array_unique(array_column($municipios, 'provincia')));
            $alcance = ['tipo' => 'provincia', 'nombre' => count($provincias) === 1 ? (string) $provincias[0] : 'Tu territorio'];
            $ids = array_keys($porId);
        } else {
            $alcance = ['tipo' => 'departamento', 'nombre' => 'Santander'];
            $ids = array_keys($porId);
        }

        return app(Resumen2027::class)->construir($conteos, $ids, $alcance, array_keys($porId), (bool) $allowed);
    }

    private function idsDeProvincia(array $municipios, string $provincia): array
    {
        $coincide = $provincia === self::AREA_METROPOLITANA
            ? fn ($m) => in_array($m['name'], self::AREA_METROPOLITANA_MUNICIPIOS)
            : fn ($m) => ($m['provincia'] ?? '') === $provincia;

        return array_values(array_map(fn ($m) => $m['id'], array_filter($municipios, $coincide)));
    }

    // The ?tipo= list; without view.eventos the attendee tipo is ignored as if it had not been sent.
    public static function effectiveTipos(Request $request): array
    {
        $raw = $request->input('tipo', 'todos');
        $tipos = array_values(array_filter(explode(',', is_string($raw) && $raw !== '' ? $raw : 'todos'), fn ($t) => $t !== ''));
        if (! EventScope::canSeeAttendees($request->user())) {
            $tipos = array_values(array_diff($tipos, [self::ASISTENTES_EVENTO]));
        }

        return $tipos ?: ['todos'];
    }

    // Whether the current user may see who attended events (and so the attendee tipo).
    public static function seesEventos(): bool
    {
        return EventScope::canSeeAttendees(request()->user());
    }

    // Without view.eventos an attendee ficha reads as an ordinary lider.
    public static function liderTipoLabel(?string $tipo, bool $seesEventos = true): string
    {
        return match (true) {
            $tipo === 'nuevo_lider' => 'Nuevos Líderes',
            $tipo === ApproveAttendees::TIPO && $seesEventos => self::ASISTENTES_EVENTO_LABEL,
            $tipo === Lider::TIPO_VOTANTE => self::VOTANTES_LABEL,
            default => 'Líderes',
        };
    }

    // The ficha's tipo from the checked labels: an event attendee stays one until "Líderes" (or "Nuevos Líderes") is checked.
    public static function liderTipoFromLabels(array $labels): string
    {
        if (in_array('Nuevos Líderes', $labels, true)) {
            return 'nuevo_lider';
        }
        if (in_array(self::ASISTENTES_EVENTO_LABEL, $labels, true) && ! in_array('Líderes', $labels, true)) {
            return ApproveAttendees::TIPO;
        }
        if (in_array(self::VOTANTES_LABEL, $labels, true) && ! in_array('Líderes', $labels, true)) {
            return Lider::TIPO_VOTANTE;
        }

        return 'directorio';
    }

    // A row with several tipos counts once in each of its sections, as the page groups them.
    public static function sectionCounts(array $rows): array
    {
        return collect($rows)->flatMap(fn ($row) => self::tipoLabels($row['tipo_registro'] ?? ''))->countBy()->toArray();
    }

    // sectionCounts() with the SQL total of each section the listing cut (rows() sectionPaging).
    public static function sectionCountsWithPaging(array $rows, array $sectionPaging): array
    {
        $counts = self::sectionCounts($rows);
        foreach ($sectionPaging as $label => $paging) {
            $counts[$label] = max($counts[$label] ?? 0, $paging['total']);
        }

        return $counts;
    }

    // Lowercase spellings of names for a LOWER(TRIM(nombre)) IN (...) lookup: PostgreSQL lowers accents too, SQLite
    // only ASCII. Always strings: a numeric key would be bound as an integer.
    public static function nameVariants(array $names): array
    {
        $out = [];
        foreach ($names as $name) {
            $name = trim((string) $name);
            if ($name !== '') {
                $out[mb_strtolower($name)] = true;
                $out[strtolower($name)] = true;
            }
        }

        return array_map('strval', array_keys($out));
    }

    private static function tipoLabels(string $tipos): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode(',', $tipos)), fn ($t) => $t !== '')));
    }

    private static function mergeTipos(string ...$tipos): string
    {
        return implode(', ', self::tipoLabels(implode(',', $tipos)));
    }

    // Municipality id => true, plus normalized name => id: what municipioKey() resolves against.
    public static function municipioIndex(): array
    {
        $index = [];
        foreach (CachedQueries::allMunicipios() as $m) {
            $index[$m['id']] = true;
            $name = Str::lower(Str::ascii(trim($m['name'])));
            // A name repeated in another departamento resolves to Santander's municipio.
            if (! isset($index[$name]) || CachedQueries::isSantander($m)) {
                $index[$name] = $m['id'];
            }
        }

        return $index;
    }

    // The municipio of an exact name, Santander's first when another departamento has one with the same name.
    public static function municipioIdByName(string $name): ?string
    {
        $matches = array_filter(CachedQueries::allMunicipios(), fn ($m) => $m['name'] === $name);
        $santander = array_filter($matches, fn ($m) => CachedQueries::isSantander($m));

        return (reset($santander) ?: reset($matches) ?: [])['id'] ?? null;
    }

    // Same uppercase name in the same municipio: how an electoral row and a lider are taken for one person.
    public static function personKey(array $row, array $municipios): string
    {
        return mb_strtoupper(trim((string) ($row['nombre'] ?? ''))).'|'.self::municipioKey($row, $municipios);
    }

    // The municipio a row belongs to: its municipality id, or its name (without accents) resolved to one.
    // Electoral rows and lideres of the same municipio match even when the lider wrote "Malaga" for "Málaga";
    // rows of no municipality (Senado/Cámara/Asamblea as "Santander") fall back to the plain name.
    // $municipios: municipality id => true, plus normalized name => id.
    private static function municipioKey(array $row, array $municipios): string
    {
        if (isset($row['_mun_key'])) {
            return $row['_mun_key'];
        }
        $geoId = $row['geographic_unit_id'] ?? null;
        if ($geoId && ($municipios[$geoId] ?? null) === true) {
            return $geoId;
        }
        $name = Str::lower(Str::ascii(trim((string) ($row['municipio'] ?? ''))));
        $id = $municipios[$name] ?? null;

        return is_string($id) ? $id : 'name:'.$name;
    }

    // A Senado/Cámara/Asamblea row has no municipio of its own: it is taken for the own campaign's lider of the exact
    // same name when that lider is the campaign's only one in the contest's territory, and inside the user's territory.
    private function withDepartmentalLinks(array $data, array $municipios): array
    {
        $pending = array_filter($data, fn ($row) => array_key_exists('_contest_geo_id', $row) && ! empty($row['nombre']));
        if ($pending === []) {
            return $data;
        }

        $nameKey = fn ($nombre) => mb_strtolower(trim((string) $nombre));
        $lideres = $this->ownLideres()
            ->whereIn(DB::raw('LOWER(TRIM(nombre))'), array_values(array_unique(array_map(fn ($r) => $nameKey($r['nombre']), $pending))))
            ->get(['nombre', 'municipio', 'geographic_unit_id'])
            ->groupBy(fn ($l) => $nameKey($l->nombre));
        $allowed = $this->allowedGeoIds();

        foreach ($pending as $i => $row) {
            $namesakes = ($lideres[$nameKey($row['nombre'])] ?? collect())
                ->filter(fn ($l) => GeoTerritory::covers($row['_contest_geo_id'], $l->geographic_unit_id));
            $lider = $namesakes->count() === 1 ? $namesakes->first() : null;
            if ($lider && ($allowed === null || in_array($lider->geographic_unit_id, $allowed, true))) {
                $data[$i]['_mun_key'] = self::municipioKey((array) $lider, $municipios);
                $data[$i]['_lider_geo_id'] = $lider->geographic_unit_id;
            }
        }

        return $data;
    }

    // The unified rows of the Mapa Político listing. The Excel/PDF export uses the same rows with $forExport, which
    // drops the elected-only default without filters and raises the cap of each person section from SECTION_LIMIT to
    // EXPORT_MAX_ROWS ($sectionLimit overrides both). A cut section is in sectionPaging: label => [key, loaded, total].
    // $page = ['section' => key, 'offset' => n] returns only that page of one person section ("Ver más").
    public function rows(Request $request, bool $forExport = false, ?int $sectionLimit = null, ?array $page = null): array
    {
        $munId = $request->input('municipio');
        // A municipio that is not an id (old link, typo) is no filter, not a database error.
        if (! is_string($munId) || ! Str::isUuid($munId)) {
            $munId = null;
        }
        $tipos = self::effectiveTipos($request);
        $tipoRaw = implode(',', $tipos);
        $tipo = $tipoRaw; // keep for backward compat
        $tipoMatch = fn ($key) => in_array('todos', $tipos) || in_array($key, $tipos);
        $cargoRaw = $request->input('cargo');
        $cargoRaw = is_string($cargoRaw) ? $cargoRaw : null;
        $cargos = $this->parseCargos($cargoRaw);
        $cargo = $cargoRaw;
        $search = $request->input('search');
        $partido = $request->input('partido');
        $barrioRaw = $request->input('barrio');
        $barrios_filter = $barrioRaw ? explode(',', $barrioRaw) : [];
        $barrio = $barrioRaw;
        $destacado = $request->input('destacado');
        $profesion = $request->input('profesion');
        $estado = $request->input('estado', 'activos');
        // Filtering by campaign shows only that campaign's lideres: shared electoral rows belong to no campaign.
        $campana = $this->campaign()->filterId($request->input('campana'));
        // Without the electoral results (CurrentCampaign::seesElectoralResults) the Alcaldía, Concejo, Senado, Cámara and
        // Asamblea sections list only the group's own fichas whose cargo is of that office (ownElectoralFichas).
        $seesResults = $this->campaign()->seesElectoralResults();
        $electoral = $campana === null && $seesResults;

        // #3: Escape search for ILIKE
        $searchEscaped = $search ? $this->escapeLike($search) : null;
        $cedulaSearch = self::searchedCedula($search);
        $barrioEscaped = $barrio ? $this->escapeLike($barrio) : null;

        // Santander plus the municipios of other departamentos with fichas of the visible campaigns.
        $municipios = CachedQueries::filterMunicipios($this->campaign()->visibleIds());

        // Territory scope: restrict municipios for users with territory_scope
        $user = $request->user();
        $seesEventos = EventScope::canSeeAttendees($user);
        $allowedGeoIds = $user?->allowedGeoIds();
        if ($allowedGeoIds) {
            $municipios = array_values(array_filter($municipios, fn ($m) => in_array($m['id'], $allowedGeoIds)));
            if ($munId && ! in_array($munId, $allowedGeoIds)) {
                $munId = null;
            }
        }

        // Only the provinces of the municipios the user can see ("Area Metropolitana" is a real province now).
        $provincias = collect($municipios)->pluck('provincia')->unique()->filter()
            ->sortBy(fn ($p) => [$p === CachedQueries::FUERA_DE_SANTANDER ? 1 : 0, $p])->values()->toArray();

        $provincia = $request->input('provincia');
        $provinciaIds = null;
        if ($provincia && ! $munId) {
            if ($provincia === self::AREA_METROPOLITANA) {
                $provinciaIds = collect($municipios)->filter(fn ($m) => CachedQueries::isSantander($m) && in_array($m['name'], self::AREA_METROPOLITANA_MUNICIPIOS))->pluck('id')->toArray();
            } else {
                $provinciaIds = collect($municipios)->filter(fn ($m) => ($m['provincia'] ?? '') === $provincia)->pluck('id')->toArray();
            }
        }

        // Whether the USER chose a place or a search: a territory restriction is not a filter, so a user with a territory
        // also gets only the elected candidates when nothing is filtered, like everybody else.
        $noGeoFilter = ! $munId && ! $provinciaIds && ! $searchEscaped && ! $barrioEscaped;

        // If user has territory restriction and no geo filter set, force filter by allowed IDs
        if ($allowedGeoIds && ! $munId && ! $provinciaIds) {
            $provinciaIds = $allowedGeoIds;
        }

        $municipioInfo = null;
        if ($munId) {
            $municipioInfo = DB::table('geographic_units as g')
                ->leftJoin('geographic_units as prov', 'g.parent_id', '=', 'prov.id')
                ->where('g.id', $munId)
                ->select('g.id', 'g.canonical_name as name', 'prov.canonical_name as provincia')
                ->first();
        }

        $data = [];

        $applyEstado = function ($query) use ($estado) {
            if ($estado === 'inactivos') {
                $query->where('is_active', false);
            } elseif ($estado !== 'todos') {
                $query->where('is_active', true);
            }

            return $query;
        };
        $sectionFilters = compact('tipos', 'seesEventos', 'campana', 'munId', 'provinciaIds', 'searchEscaped', 'cedulaSearch',
            'cargos', 'barrios_filter', 'partido', 'destacado', 'profesion', 'applyEstado');
        // Alcance político (docs/alcance-politico.md): the person sections also list the fichas that have alcance in the
        // municipios the listing is restricted to. The electoral sections and the candidates never do.
        $modoAlcance = AlcancePolitico::modoDe($request);
        $conjuntoAlcance = $munId ? [$munId] : ($provinciaIds ?: null);
        $alcanceActivo = $modoAlcance !== AlcancePolitico::ORIGEN && $conjuntoAlcance !== null && AlcancePolitico::hayEn($conjuntoAlcance);
        $sectionFilters['alcance'] = $modoAlcance === AlcancePolitico::ORIGEN ? null
            : ['modo' => $modoAlcance, 'conjunto' => $conjuntoAlcance, 'activo' => $alcanceActivo];
        // Only the fichas that show by alcance carry por_alcance and their municipio_origen.
        $marcarAlcance = fn (array $rows) => $alcanceActivo
            ? array_map(fn ($r) => AlcancePolitico::esPorAlcance($conjuntoAlcance, null, $r) ? $r + ['por_alcance' => true, 'municipio_origen' => $r['municipio'] ?? null] : $r, $rows)
            : $rows;
        // A candidate has no cédula: a cédula search reaches it through the own ficha of the same name and municipio,
        // the one its row unifies with below.
        $cedulaFichas = $cedulaSearch !== null && $electoral && $page === null
            ? $this->fichasWithCedula($cedulaSearch, $applyEstado, $munId, $provinciaIds)
            : null;

        if ($page !== null) {
            $query = $this->personSectionQuery($page['section'], $sectionFilters);
            $pageSize = Ajuste::int('mapa.tamano_pagina');
            $rows = $query
                ? $marcarAlcance($query->orderBy('nombre')->orderBy('id')->offset($page['offset'])->limit($pageSize + 1)->get()->map(fn ($r) => (array) $r)->toArray())
                : [];

            $hasMore = count($rows) > $pageSize;
            $rows = array_slice($rows, 0, $pageSize);
            // The next page starts after every row READ, also the ones left out below: counting only the returned
            // ones would read some fichas twice.
            $nextOffset = $page['offset'] + count($rows);
            // A ficha already shown merged into its Alcaldía/Concejo row on the page is not listed again.
            if ($electoral && $rows !== []) {
                // The fichas of a cédula search are already the searched ones: their namesake candidates need no name match.
                $merged = $this->candidateKeys($rows, $tipoMatch, $cargos, $noGeoFilter, $cedulaSearch !== null ? null : $searchEscaped);
                $own = $this->campaign()->ownId() ?? '';
                $index = self::municipioIndex();
                $rows = array_values(array_filter($rows, fn ($row) => ($row['campaign_id'] ?? null) !== $own
                    || ! isset($merged[self::personKey($row, $index)])));
            }

            return ['data' => $rows, 'hasMore' => $hasMore, 'nextOffset' => $nextOffset, 'available' => $query !== null];
        }

        // === ALCALDIA ===
        if ($electoral && $tipoMatch('alcaldia')) {
            $alcaldiaOffice = $this->officeId('Alcaldía');
            $query = DB::table('candidacies as c')
                ->join('contests as con', 'c.contest_id', '=', 'con.id')
                ->join('persons as p', 'c.person_id', '=', 'p.id')
                ->where('con.office_id', $alcaldiaOffice)
                ->leftJoin('candidacy_endorsements as ce', fn ($j) => $j->on('ce.candidacy_id', '=', 'c.id')->where('ce.is_primary', true))
                ->leftJoin('political_organizations as po', 'ce.organization_id', '=', 'po.id')
                ->leftJoin('geographic_units as g', 'con.geographic_unit_id', '=', 'g.id')
                ->leftJoin('geographic_units as prov', 'g.parent_id', '=', 'prov.id')
                ->leftJoinSub($this->votesSubQuery($munId, $provinciaIds), 'res', 'res.candidacy_id', '=', 'c.id')
                ->select(
                    'p.id', 'p.full_name as nombre', 'g.canonical_name as municipio', 'con.geographic_unit_id',
                    'prov.canonical_name as provincia', 'po.canonical_name as partido',
                    'c.outcome', 'ce.endorsement_type as tipo_aval',
                    DB::raw('COALESCE(res.votos, 0) as votos'),
                    DB::raw("'Alcaldía' as tipo_registro"),
                    DB::raw("CASE WHEN c.outcome = 'elected' THEN 'Alcalde Electo' ELSE 'Candidato Alcaldía' END as cargo")
                );

            if ($munId) {
                $query->where('con.geographic_unit_id', $munId);
            } elseif ($provinciaIds) {
                $query->whereIn('con.geographic_unit_id', $provinciaIds);
            }
            $this->wherePersonSearched($query, $searchEscaped, $cedulaFichas, 'con.geographic_unit_id');
            if (! empty($cargos)) {
                $query->whereIn(DB::raw("CASE WHEN c.outcome = 'elected' THEN 'Alcalde Electo' ELSE 'Candidato Alcaldía' END"), $cargos);
            }
            if ($noGeoFilter && empty($cargos) && ! $forExport) {
                $query->where('c.outcome', 'elected');
            }

            $data = array_merge($data, $query->orderByDesc('res.votos')->get()->map(fn ($r) => (array) $r)->toArray());
        }

        // === CONCEJO ===
        $showConcejo = $electoral && ($tipoMatch('concejo')
            || (in_array('lideres', $tipos) && $cargo && stripos($cargo, 'CONCEJAL') !== false));
        if ($showConcejo) {
            $concejoCorp = $this->corporationId('Concejo');
            $query = DB::table('candidacies as c')
                ->join('contests as con', 'c.contest_id', '=', 'con.id')
                ->join('persons as p', 'c.person_id', '=', 'p.id')
                ->where('con.corporation_id', $concejoCorp)
                ->leftJoin('candidacy_endorsements as ce', fn ($j) => $j->on('ce.candidacy_id', '=', 'c.id')->where('ce.is_primary', true))
                ->leftJoin('political_organizations as po', 'ce.organization_id', '=', 'po.id')
                ->leftJoin('geographic_units as g', 'con.geographic_unit_id', '=', 'g.id')
                ->leftJoin('geographic_units as prov', 'g.parent_id', '=', 'prov.id')
                ->leftJoinSub($this->votesSubQuery($munId, $provinciaIds), 'res', 'res.candidacy_id', '=', 'c.id')
                ->select(
                    'p.id', 'p.full_name as nombre', 'g.canonical_name as municipio', 'con.geographic_unit_id',
                    'prov.canonical_name as provincia', 'po.canonical_name as partido',
                    'c.outcome', 'ce.endorsement_type as tipo_aval',
                    DB::raw('COALESCE(res.votos, 0) as votos'),
                    DB::raw("'Concejo' as tipo_registro"),
                    DB::raw("CASE WHEN c.outcome = 'elected' THEN 'Concejal' ELSE 'Candidato Concejo' END as cargo")
                );

            if ($munId) {
                $query->where('con.geographic_unit_id', $munId);
            } elseif ($provinciaIds) {
                $query->whereIn('con.geographic_unit_id', $provinciaIds);
            }
            $this->wherePersonSearched($query, $searchEscaped, $cedulaFichas, 'con.geographic_unit_id');
            if (! empty($cargos)) {
                $query->whereIn(DB::raw("CASE WHEN c.outcome = 'elected' THEN 'Concejal' ELSE 'Candidato Concejo' END"), $cargos);
            }
            if ($noGeoFilter && empty($cargos) && ! $forExport) {
                $query->where('c.outcome', 'elected');
            }

            $data = array_merge($data, $query->orderByDesc('res.votos')->get()->map(fn ($r) => (array) $r)->toArray());
        }

        // === PERSON SECTIONS (Líderes, Nuevos Líderes, Directorio, Asistentes, Votantes) ===
        // Each one up to its cap; a cut section is counted in SQL and its next pages come from seccion().
        // Voters are only counted until the page filters for them or their section is opened.
        $limit = $sectionLimit ?? Ajuste::int($forExport ? 'mapa.export_max_filas' : 'mapa.tamano_pagina');
        $votantesDeferred = ! $forExport && ! in_array(self::VOTANTES, $tipos, true) && ! $searchEscaped && empty($cargos)
            && empty($barrios_filter) && ! $partido && ! $destacado && ! $profesion;
        $sectionPaging = [];
        $alcancePorSeccion = [];
        foreach (self::PERSON_SECTIONS as $key => $label) {
            $query = $this->personSectionQuery($key, $sectionFilters);
            if (! $query) {
                continue;
            }
            if ($alcanceActivo) {
                $solo = $this->personSectionQuery($key, ['alcance' => ['modo' => AlcancePolitico::SOLO] + $sectionFilters['alcance']] + $sectionFilters);
                $alcancePorSeccion[$label] = $solo ? $solo->count() : 0;
            }
            $take = $key === self::VOTANTES && $votantesDeferred ? 0 : $limit;
            $rows = $take > 0
                ? $marcarAlcance((clone $query)->orderBy('nombre')->orderBy('id')->limit($take + 1)->get()->map(fn ($r) => (array) $r)->toArray())
                : [];
            if (count($rows) > $take || $take === 0) {
                $rows = array_slice($rows, 0, $take);
                $total = (clone $query)->count();
                if ($total > count($rows)) {
                    $sectionPaging[$label] = ['key' => $key, 'loaded' => count($rows), 'total' => $total];
                }
            }
            $data = array_merge($data, $rows);
        }

        // === SENADO / CAMARA / ASAMBLEA ===
        // #1/#2: Use safe label map instead of interpolation in DB::raw
        $corpMap = [
            'senado' => ['corp' => 'Senado', 'label' => 'Senado'],
            'camara' => ['corp' => 'Cámara de Representantes', 'label' => 'Cámara'],
            'asamblea' => ['corp' => 'Asamblea', 'label' => 'Asamblea'],
        ];
        foreach ($corpMap as $tipoKey => $info) {
            if ($electoral && $tipoMatch($tipoKey)) {
                $corpId = $this->corporationId($info['corp']);
                if (! $corpId) {
                    continue;
                }

                $resSubQuery = DB::table('electoral_results')
                    ->whereIn('metric_type', ['votes', 'nominal_votes'])->where('value', '>', 0);
                if ($munId) {
                    $resSubQuery->where('geographic_unit_id', $munId);
                } elseif ($provinciaIds) {
                    $resSubQuery->whereIn('geographic_unit_id', $provinciaIds);
                }

                $label = $info['label']; // Safe: from hardcoded map, never user input

                $query = DB::table('candidacies as c')
                    ->join('persons as p', 'c.person_id', '=', 'p.id')
                    ->join('contests as con', 'c.contest_id', '=', 'con.id')
                    ->where('con.corporation_id', $corpId)
                    ->leftJoin('candidacy_endorsements as ce', fn ($j) => $j->on('ce.candidacy_id', '=', 'c.id')->where('ce.is_primary', true))
                    ->leftJoin('political_organizations as po', 'ce.organization_id', '=', 'po.id')
                    ->joinSub(
                        $resSubQuery->select('candidacy_id', DB::raw('SUM(value) as votos'))->groupBy('candidacy_id'),
                        'res', 'res.candidacy_id', '=', 'c.id'
                    )
                    ->select(
                        'p.id', 'p.full_name as nombre', DB::raw("'Santander' as municipio"),
                        'con.geographic_unit_id as _contest_geo_id',
                        DB::raw('NULL as provincia'), 'po.canonical_name as partido',
                        'c.outcome', DB::raw('NULL as tipo_aval'),
                        DB::raw('res.votos')
                    )
                    ->selectRaw('? as tipo_registro', [$label])
                    ->selectRaw("CASE WHEN c.outcome = 'elected' THEN ? ELSE ? END as cargo", array_values(self::CORP_CARGOS[$info['corp']]));

                // Departmental: the candidate unifies with the namesake ficha wherever it lives.
                $this->wherePersonSearched($query, $searchEscaped, $cedulaFichas, null);
                [$electo, $candidato] = array_values(self::CORP_CARGOS[$info['corp']]);
                $this->whereOutcomeCargoIn($query, $electo, $candidato, $cargos);

                $rows = $query->orderByDesc('res.votos')->limit(30)->get()->map(fn ($r) => (array) $r)->toArray();
                if ($tipoKey === 'camara') {
                    foreach ($rows as &$row) {
                        $row['partido'] = self::CAMARA_LIST_BY_PARTY[mb_strtoupper($row['partido'] ?? '')] ?? $row['partido'];
                    }
                    unset($row);
                }
                $data = array_merge($data, $rows);
            }
        }

        if (! $seesResults && $page === null) {
            $data = array_merge($data, $this->ownElectoralFichas($tipoMatch, $sectionFilters, $limit));
        }

        // === FILTRO POR PARTIDO ===
        if ($partido) {
            $data = array_values(array_filter($data, fn ($row) => mb_strtoupper($row['partido'] ?? '') === mb_strtoupper($partido)));
        }

        // #6: Enrich non-líder rows — only load líderes for relevant municipios. Only the own campaign's lideres:
        // the electoral row unifies under the own campaign, a subcampaign's lider keeps its own row.
        $municipioIds = self::municipioIndex();
        $data = $this->withDepartmentalLinks($data, $municipioIds);
        $relevantMunicipios = array_unique(array_filter(array_column($data, 'municipio')));
        $relevantGeoIds = array_unique(array_filter(array_merge(
            array_column($data, 'geographic_unit_id'),
            array_column($data, '_lider_geo_id'),
        )));
        $lideresLookup = [];
        // Only the namesakes of the electoral rows: a whole city of fichas would not fit in memory.
        $electoralNames = self::nameVariants(array_column(array_filter($data, fn ($row) => ! array_key_exists('campaign_id', $row)), 'nombre'));
        if (! empty($relevantMunicipios) && $electoralNames !== []) {
            foreach (array_chunk($electoralNames, 1000) as $names) {
                $lideresAllQuery = $this->ownLideres();
                $applyEstado($lideresAllQuery);
                $lideresAll = $lideresAllQuery
                    ->select('nombre', 'municipio', 'geographic_unit_id', 'telefono', 'email', 'barrio', 'direccion', 'zona', 'destacado', 'profesion', 'cedula', 'cargo as lider_cargo', 'campaign_id')
                    ->where(fn ($q) => $q->whereIn('municipio', $relevantMunicipios)->orWhereIn('geographic_unit_id', $relevantGeoIds))
                    ->whereIn(DB::raw('LOWER(TRIM(nombre))'), $names)
                    ->get();
                foreach ($lideresAll as $l) {
                    $lideresLookup[self::personKey((array) $l, $municipioIds)] ??= $l;
                }
            }
        }

        foreach ($data as &$row) {
            if (! isset($row['barrio'])) {
                $row['barrio'] = null;
            }
            if (! isset($row['direccion'])) {
                $row['direccion'] = null;
            }
            if (! isset($row['zona'])) {
                $row['zona'] = null;
            }
            // A lider row (Líderes, Nuevos Líderes, Directorio Municipal) would only find itself in the lookup.
            if (array_key_exists('campaign_id', $row)) {
                continue;
            }

            $key = self::personKey($row, $municipioIds);
            $lider = $lideresLookup[$key] ?? null;
            if ($lider) {
                if (empty($row['telefono'])) {
                    $row['telefono'] = $lider->telefono;
                }
                if (empty($row['email'])) {
                    $row['email'] = $lider->email;
                }
                if (empty($row['barrio'])) {
                    $row['barrio'] = $lider->barrio ?? null;
                }
                if (empty($row['direccion'])) {
                    $row['direccion'] = $lider->direccion ?? null;
                }
                if (empty($row['zona'])) {
                    $row['zona'] = $lider->zona ?? null;
                }
                $row['destacado'] = (bool) ($lider->destacado ?? false);
                if (empty($row['profesion'])) {
                    $row['profesion'] = $lider->profesion ?? null;
                }
                if (empty($row['cedula'])) {
                    $row['cedula'] = $lider->cedula ?? null;
                }
                // Unify: if líder has a cargo, add it to tipo_registro
                $liderCargo = $lider->lider_cargo ?? null;
                if ($liderCargo && $liderCargo !== 'Líder') {
                    $row['tipo_registro'] = self::mergeTipos($row['tipo_registro'] ?? '', 'Líderes');
                }
            }
        }
        unset($row);

        // === FILTRO POR DESTACADO ===
        if ($destacado) {
            $data = array_values(array_filter($data, fn ($row) => ! empty($row['destacado'])));
        }

        // === FILTRO POR PROFESION ===
        if ($profesion) {
            $data = array_values(array_filter($data, fn ($row) => ($row['profesion'] ?? '') === $profesion));
        }

        // Unify duplicates. Lideres of different campaigns never merge; a shared electoral row (no campaign)
        // merges with the own campaign's lider of the same name and municipio.
        $unified = [];
        $ownCampaignId = $this->campaign()->ownId() ?? '';
        // Two lider records with different cédulas are different people, even with the same name and municipio.
        $liderOfKey = [];
        $fichasOfKey = [];
        foreach ($data as $row) {
            $key = self::personKey($row, $municipioIds).'|'.($row['campaign_id'] ?? $ownCampaignId);
            if (array_key_exists('campaign_id', $row) && ! empty($row['id'])) {
                $cedula = trim((string) ($row['cedula'] ?? ''));
                $first = $liderOfKey[$key] ?? null;
                if ($first && $first['id'] !== $row['id'] && $cedula !== '' && $first['cedula'] !== '' && $first['cedula'] !== $cedula) {
                    $key .= '|'.$row['id'];
                }
                $liderOfKey[$key] ??= ['id' => $row['id'], 'cedula' => $cedula];
                $fichasOfKey[$key][$row['id']] = true;
            }
            if (isset($unified[$key])) {
                $unified[$key]['tipo_registro'] = self::mergeTipos($unified[$key]['tipo_registro'] ?? '', $row['tipo_registro'] ?? '');
                $existingCargo = $unified[$key]['cargo'] ?? '';
                $newCargo = $row['cargo'] ?? '';
                if ($newCargo && ! str_contains($existingCargo, $newCargo)) {
                    $unified[$key]['cargo'] = $existingCargo ? $existingCargo.', '.$newCargo : $newCargo;
                }
                if (($row['votos'] ?? 0) > ($unified[$key]['votos'] ?? 0)) {
                    $unified[$key]['votos'] = $row['votos'];
                }
                if (! empty($row['telefono']) && empty($unified[$key]['telefono'])) {
                    $unified[$key]['telefono'] = $row['telefono'];
                }
                if (! empty($row['email']) && empty($unified[$key]['email'])) {
                    $unified[$key]['email'] = $row['email'];
                }
                if (! empty($row['partido']) && empty($unified[$key]['partido'])) {
                    $unified[$key]['partido'] = $row['partido'];
                }
                if (($row['outcome'] ?? '') === 'elected') {
                    $unified[$key]['outcome'] = 'elected';
                }
                if (! empty($row['barrio']) && empty($unified[$key]['barrio'])) {
                    $unified[$key]['barrio'] = $row['barrio'];
                }
                if (! empty($row['direccion']) && empty($unified[$key]['direccion'])) {
                    $unified[$key]['direccion'] = $row['direccion'];
                }
                if (! empty($row['zona']) && empty($unified[$key]['zona'])) {
                    $unified[$key]['zona'] = $row['zona'];
                }
                if (! empty($row['campaign_id']) && empty($unified[$key]['campaign_id'])) {
                    $unified[$key]['campaign_id'] = $row['campaign_id'];
                }
            } else {
                $unified[$key] = $row;
            }
        }
        // Ids of the rows merged from more than one lider ficha, apart from the rows: the page never receives them.
        $multiFicha = array_values(array_map(
            fn ($key) => $unified[$key]['id'],
            array_keys(array_filter($fichasOfKey, fn ($ids) => count($ids) > 1)),
        ));
        $data = array_map(
            fn ($row) => array_diff_key($row, ['_contest_geo_id' => true, '_mun_key' => true, '_lider_geo_id' => true]),
            array_values($unified),
        );

        // Filtrar por barrio (post-unificación)
        if (! empty($barrios_filter)) {
            $data = array_values(array_filter($data, function ($row) use ($barrios_filter) {
                if (empty($row['barrio'])) {
                    return false;
                }
                foreach ($barrios_filter as $b) {
                    if (stripos($row['barrio'], trim($b)) !== false) {
                        return true;
                    }
                }

                return false;
            }));
        }

        $approxTotal = count($data) + array_sum(array_map(fn ($p) => $p['total'] - $p['loaded'], $sectionPaging));

        return compact('data', 'municipios', 'provincias', 'municipioInfo', 'munId', 'provinciaIds', 'partido', 'campana', 'applyEstado', 'multiFicha', 'sectionPaging', 'approxTotal', 'alcancePorSeccion');
    }

    // Section => cargo patterns of the own fichas listed there for a group without the electoral results
    // ("Candidato Alcaldía 2027" and "Alcalde" go to Alcaldía, "Concejal" to Concejo...).
    private const OWN_ELECTORAL_SECTIONS = [
        'alcaldia' => ['Alcaldía', ['%alcald%']],
        'concejo' => ['Concejo', ['%concej%']],
        'senado' => ['Senado', ['%senad%']],
        'camara' => ['Cámara', ['%cámara%', '%camara%', '%representante%']],
        'asamblea' => ['Asamblea', ['%asamblea%', '%diputad%']],
    ];

    // The group's own fichas of Líderes and Nuevos Líderes (never voters) in the electoral sections chosen, with
    // every filter of the page: what a group without the electoral results sees in Alcaldía, Concejo, Senado, Cámara
    // and Asamblea. A ficha in Líderes too merges with its row here by id in rows().
    private function ownElectoralFichas(Closure $tipoMatch, array $f, int $limit): array
    {
        $rows = [];
        foreach (self::OWN_ELECTORAL_SECTIONS as $key => [$label, $patterns]) {
            if (! $tipoMatch($key)) {
                continue;
            }
            foreach (['lideres', 'nuevos_lideres'] as $section) {
                $query = $this->personSectionQuery($section, ['tipos' => [$section], 'alcance' => null] + $f);
                $query->where(fn ($q) => collect($patterns)->each(fn ($p) => $q->orWhereRaw('LOWER(cargo) LIKE ?', [$p])));
                foreach ($query->orderBy('nombre')->orderBy('id')->limit($limit)->get() as $row) {
                    $rows[] = ['tipo_registro' => $label] + (array) $row;
                }
            }
        }

        return $rows;
    }

    // The search box holds a cédula when only digits remain without dots, spaces and dashes ("1.098.639.719"):
    // those digits, or null for a name.
    public static function searchedCedula(?string $search): ?string
    {
        $cedula = Cedula::normalize($search);

        return $cedula !== null && $cedula !== '' && ctype_digit($cedula) ? $cedula : null;
    }

    // The exact cédula, and the cédulas starting with it from CEDULA_PREFIX_MIN digits on: fewer digits would match a
    // whole city. Equality uses lideres_cedula_idx, the prefix lideres_cedula_trgm.
    private function whereCedulaSearched(Builder $query, string $cedula, string $column = 'cedula'): void
    {
        if (strlen($cedula) >= self::CEDULA_PREFIX_MIN) {
            $query->where($column, 'like', $cedula.'%');
        } else {
            $query->where($column, $cedula);
        }
    }

    // Name and municipio of the own fichas with the searched cédula (the ones an electoral row unifies with), with
    // the page's estado and territory.
    private function fichasWithCedula(string $cedula, Closure $applyEstado, ?string $munId, ?array $provinciaIds): array
    {
        $query = $this->ownLideres();
        $applyEstado($query);
        $this->whereCedulaSearched($query, $cedula);
        if ($munId) {
            $query->where('geographic_unit_id', $munId);
        } elseif ($provinciaIds) {
            $query->whereIn('geographic_unit_id', $provinciaIds);
        }

        return $query->orderBy('nombre')->limit(self::CEDULA_LINK_MAX)->get(['nombre', 'geographic_unit_id'])->all();
    }

    // The search of an electoral (persons) query: the name typed, or for a cédula the candidates named like one of
    // $cedulaFichas, in its municipio when $geoColumn is given.
    private function wherePersonSearched(Builder $query, ?string $searchEscaped, ?array $cedulaFichas, ?string $geoColumn): void
    {
        if ($cedulaFichas === null) {
            if ($searchEscaped) {
                $query->where('p.full_name', 'ilike', "%{$searchEscaped}%");
            }

            return;
        }
        if ($cedulaFichas === []) {
            $query->whereRaw('1 = 0');

            return;
        }
        $query->where(function ($q) use ($cedulaFichas, $geoColumn) {
            foreach ($cedulaFichas as $ficha) {
                $q->orWhere(function ($w) use ($ficha, $geoColumn) {
                    $w->whereIn(DB::raw('LOWER(TRIM(p.full_name))'), self::nameVariants([$ficha->nombre]));
                    if ($geoColumn !== null) {
                        $w->where($geoColumn, $ficha->geographic_unit_id);
                    }
                });
            }
        });
    }

    // personKey => true of the Alcaldía and Concejo candidates that the listing shows with the same filters and that
    // share name and municipio with these fichas: rows() merges those fichas into the candidate's row.
    private function candidateKeys(array $rows, Closure $tipoMatch, array $cargos, bool $noGeoFilter, ?string $searchEscaped): array
    {
        $offices = array_filter([
            'alcaldia' => $tipoMatch('alcaldia') ? ['con.office_id', $this->officeId('Alcaldía'), 'Alcalde Electo', 'Candidato Alcaldía'] : null,
            'concejo' => $tipoMatch('concejo') ? ['con.corporation_id', $this->corporationId('Concejo'), 'Concejal', 'Candidato Concejo'] : null,
        ]);
        $geoIds = array_values(array_unique(array_filter(array_column($rows, 'geographic_unit_id'))));
        if ($offices === [] || $geoIds === []) {
            return [];
        }

        $index = self::municipioIndex();
        $keys = [];
        foreach ($offices as [$column, $id, $electo, $candidato]) {
            if (! $id || ($cargos !== [] && ! in_array($electo, $cargos, true) && ! in_array($candidato, $cargos, true))) {
                continue;
            }
            $candidates = DB::table('candidacies as c')
                ->join('contests as con', 'c.contest_id', '=', 'con.id')
                ->join('persons as p', 'c.person_id', '=', 'p.id')
                ->where($column, $id)
                ->whereIn('con.geographic_unit_id', $geoIds)
                ->whereIn(DB::raw('LOWER(TRIM(p.full_name))'), self::nameVariants(array_column($rows, 'nombre')))
                ->when($searchEscaped, fn ($q) => $q->where('p.full_name', 'ilike', "%{$searchEscaped}%"))
                ->get(['p.full_name', 'con.geographic_unit_id', 'c.outcome']);
            foreach ($candidates as $c) {
                $cargo = $c->outcome === 'elected' ? $electo : $candidato;
                if (($noGeoFilter && $cargos === [] && $c->outcome !== 'elected') || ($cargos !== [] && ! in_array($cargo, $cargos, true))) {
                    continue;
                }
                $keys[self::personKey(['nombre' => $c->full_name, 'geographic_unit_id' => $c->geographic_unit_id], $index)] = true;
            }
        }

        return $keys;
    }

    // GET /mapa-politico/seccion?seccion=&offset=&<the page's filters>: the next page of one person section.
    public function seccion(Request $request): JsonResponse
    {
        $data = $request->validate([
            'seccion' => ['required', 'string', Rule::in(array_keys(self::PERSON_SECTIONS))],
            'offset' => ['required', 'integer', 'min:0', 'max:1000000'],
        ]);

        $result = $this->rows($request, page: ['section' => $data['seccion'], 'offset' => (int) $data['offset']]);
        if (! $result['available']) {
            return response()->json(['success' => false, 'message' => 'Esa sección no está en los filtros elegidos.'], 422);
        }

        return response()->json(['success' => true, 'data' => $result['data'], 'has_more' => $result['hasMore'], 'next_offset' => $result['nextOffset']]);
    }

    // One person section of the listing (lideres table) with every filter of the page, or null when the section is
    // not among the chosen tipos. partido, destacado and profesion are filtered here too, so the cap counts only fichas
    // that the page shows.
    private function personSectionQuery(string $key, array $f): ?Builder
    {
        $label = self::PERSON_SECTIONS[$key] ?? null;
        $chosen = in_array('todos', $f['tipos'], true) || in_array($key, $f['tipos'], true);
        if ($label === null || ($key === self::ASISTENTES_EVENTO ? ! ($f['seesEventos'] && in_array($key, $f['tipos'], true)) : ! $chosen)) {
            return null;
        }

        $query = $this->visibleLideres();
        ($f['applyEstado'])($query);
        if ($f['campana']) {
            $query->where('campaign_id', $f['campana']);
        }
        $notVotante = fn ($q) => $q->where('tipo', '!=', Lider::TIPO_VOTANTE)->orWhereNull('tipo');
        match ($key) {
            'lideres' => $query->where(fn ($q) => $q
                ->whereNotIn('tipo', $f['seesEventos'] ? ['nuevo_lider', ApproveAttendees::TIPO, Lider::TIPO_VOTANTE] : ['nuevo_lider', Lider::TIPO_VOTANTE])
                ->orWhereNull('tipo')),
            'nuevos_lideres' => $query->where('tipo', 'nuevo_lider'),
            'directorio' => $this->whereCargoIn($query->where($notVotante)
                ->when($f['seesEventos'], fn ($q) => $q->where(fn ($w) => $w->where('tipo', '!=', ApproveAttendees::TIPO)->orWhereNull('tipo'))), ['Directorio Municipal']),
            self::ASISTENTES_EVENTO => $query->where('tipo', ApproveAttendees::TIPO),
            self::VOTANTES => $query->where('tipo', Lider::TIPO_VOTANTE),
        };

        $columns = ['cargo', 'telefono', 'email', 'observacion', 'barrio', 'direccion', 'zona', 'destacado', 'profesion', 'cedula', 'campaign_id'];
        $base = ['id', 'nombre', 'municipio', 'geographic_unit_id', 'provincia', 'partido', DB::raw('NULL as outcome'), DB::raw('NULL as tipo_aval'), 'votos'];
        // The attendee label goes last, as it always did; the others right after votos.
        if ($key === self::ASISTENTES_EVENTO) {
            $query->select([...$base, ...$columns])->selectRaw('? as tipo_registro', [$label]);
        } else {
            $query->select([...$base, DB::raw("'{$label}' as tipo_registro"), ...$columns]);
        }

        $origen = function ($q) use ($f) {
            if ($f['munId']) {
                $q->where('geographic_unit_id', $f['munId']);
            } elseif ($f['provinciaIds']) {
                $q->whereIn('geographic_unit_id', $f['provinciaIds']);
            }
        };
        $alcance = $f['alcance'] ?? null;
        if ($alcance && $alcance['modo'] === AlcancePolitico::SOLO && ! ($alcance['activo'] ?? false)) {
            $query->whereRaw('1 = 0');
        } elseif ($alcance && ($alcance['activo'] ?? false)) {
            $porAlcance = AlcancePolitico::liderIdsEn($alcance['conjunto']);
            $alcance['modo'] === AlcancePolitico::SOLO
                ? $query->whereIn('id', $porAlcance)->where(fn ($q) => $q->whereNull('geographic_unit_id')->orWhereNot($origen))
                : $query->where(fn ($q) => $q->where($origen)->orWhereIn('id', $porAlcance));
        } else {
            $origen($query);
        }
        if ($f['cedulaSearch'] ?? null) {
            $this->whereCedulaSearched($query, $f['cedulaSearch']);
        } elseif ($f['searchEscaped']) {
            $search = $f['searchEscaped'];
            $query->where(fn ($q) => $q->where('nombre', 'ilike', "%{$search}%")->orWhere('cedula', 'like', "%{$search}%"));
        }
        if (! empty($f['cargos'])) {
            $this->whereCargoIn($query, $f['cargos']);
        }
        if (! empty($f['barrios_filter'])) {
            $query->where(function ($q) use ($f) {
                foreach ($f['barrios_filter'] as $b) {
                    $q->orWhere('barrio', 'ilike', '%'.$this->escapeLike(trim($b)).'%');
                }
            });
        }
        if ($f['partido']) {
            $query->where(fn ($q) => $q->whereRaw('UPPER(partido) = ?', [mb_strtoupper($f['partido'])])->orWhere('partido', $f['partido']));
        }
        if ($f['destacado']) {
            $query->where('destacado', true);
        }
        if ($f['profesion']) {
            $query->where('profesion', $f['profesion']);
        }

        return $query;
    }

    public function storeLider(Request $request)
    {
        $data = $request->validate(OpcionDeCatalogo::enReglas([
            'nombre' => ['required', 'string', 'max:255', new NombreSinNumeros],
            'municipio_id' => 'required|uuid|exists:geographic_units,id',
            'cargo' => 'nullable|string|max:255',
            'tipos' => 'nullable|array',
            'provincia' => 'nullable|string|max:255',
            'telefono' => 'nullable|string|max:20',
            'email' => 'nullable|email|max:255',
            'cedula' => 'nullable|string|max:20',
            'profesion' => 'nullable|string|max:255',
            'direccion' => 'nullable|string|max:255',
            'barrio' => 'nullable|string|max:100',
            'zona' => 'nullable|in:rural,urbana',
            'observacion' => 'nullable|string|max:1000',
            'partido' => 'nullable|string|max:255',
            // Extended fields
            'tipo_documento' => 'nullable|string|max:20',
            'fecha_expedicion_doc' => 'nullable|date',
            'genero' => 'nullable|string|max:20',
            'fecha_nacimiento' => 'nullable|date',
            'estado_civil' => 'nullable|string|max:30',
            'referente_documento' => 'nullable|string|max:20',
            'referente_nombre' => 'nullable|string|max:150',
            'referente_apellido' => 'nullable|string|max:150',
            'departamento_votacion' => 'nullable|string|max:100',
            'municipio_votacion' => 'nullable|string|max:100',
            'puesto_votacion' => 'nullable|string|max:200',
            'direccion_puesto' => 'nullable|string|max:300',
            'mesa_votacion' => 'nullable|string|max:20',
            'militante' => 'nullable|boolean',
            'autoriza_datos' => 'nullable|boolean',
            'verificado' => 'nullable|boolean',
            'fallecido' => 'nullable|boolean',
            'empresario' => 'nullable|boolean',
            'reservista' => 'nullable|boolean',
            'funcionario' => 'nullable|boolean',
            'exfuncionario' => 'nullable|boolean',
            'gran_elector' => 'nullable|boolean',
            'es_lider' => 'nullable|boolean',
            'nivel_confianza' => 'nullable|string|max:30',
            'convenio' => 'nullable|string|max:200',
            'escolaridad' => 'nullable|string|max:50',
            'tipo_hoja_vida' => 'nullable|string|max:50',
            'fecha_registro_hv' => 'nullable|date',
            'facebook' => 'nullable|string|max:255',
            'twitter' => 'nullable|string|max:255',
            'instagram' => 'nullable|string|max:255',
            // Reusing an electoral person's id would make authorizePersonOrLider treat it as this lider.
            'client_id' => 'nullable|uuid|unique:persons,id',
        ]));
        $data = EsLider::filtrar(Cedula::normalizeFields($data));
        $this->authorizeGeo($data['municipio_id']);

        // Offline creates carry the id generated on the device: a repeated send must not create a second lider.
        $clientId = $data['client_id'] ?? null;
        $respond = function (string $message) use ($request, $data) {
            if ($request->wantsJson()) {
                return response()->json(['success' => true, 'message' => $message]);
            }

            return redirect()->route('mapa-politico', [
                'municipio' => $data['municipio_id'],
                'tipo' => 'lideres',
                'search' => $data['nombre'],
            ])->with('success', $message);
        };
        $alreadyCreated = fn () => $clientId && $this->ownLideres()->where('id', $clientId)->exists();
        if ($alreadyCreated()) {
            return $respond('Este líder ya estaba registrado.');
        }
        $this->ensureReferenteRegistered($data['referente_documento'] ?? null);

        // The lider goes to the user's own campaign, where its cédula has to be unique.
        $cedula = $data['cedula'] ?? null;
        if ($cedula !== null && $cedula !== '') {
            $existente = $this->ownLideres()->where('cedula', $cedula)->first();
            if ($existente) {
                $message = $this->duplicateCedulaMessage($cedula, $existente);

                return response()->json(['success' => false, 'message' => $message, 'errors' => ['cedula' => [$message]]], 422);
            }
        }

        $mun = DB::table('geographic_units as g')
            ->leftJoin('geographic_units as prov', 'g.parent_id', '=', 'prov.id')
            ->where('g.id', $data['municipio_id'])
            ->select('g.canonical_name', 'prov.canonical_name as provincia')
            ->first();

        $insertData = [
            'id' => $clientId ?? (string) Str::uuid(),
            'campaign_id' => $this->campaign()->ownId() ?? Campaign::DEFAULT_ID,
            'nombre' => $data['nombre'],
            'municipio' => $mun->canonical_name ?? '',
            'provincia' => $mun->provincia ?? '',
            'cargo' => $data['cargo'] ?? '',
            'tipo' => in_array('Nuevos Líderes', $data['tipos'] ?? []) ? 'nuevo_lider' : 'directorio',
            'telefono' => $data['telefono'] ?? null,
            'email' => $data['email'] ?? null,
            'cedula' => $data['cedula'] ?? null,
            'profesion' => $data['profesion'] ?? null,
            'direccion' => $data['direccion'] ?? null,
            'barrio' => $data['barrio'] ?? null,
            'zona' => $data['zona'] ?? null,
            'observacion' => $data['observacion'] ?? null,
            'partido' => filled($data['partido'] ?? null) ? PoliticalOrganization::upperName($data['partido']) : null,
            'geographic_unit_id' => $data['municipio_id'],
            'created_at' => now(),
            'updated_at' => now(),
        ];

        // Extended fields
        $extendedFields = [
            'tipo_documento', 'fecha_expedicion_doc', 'genero', 'fecha_nacimiento',
            'estado_civil', 'referente_documento', 'referente_nombre', 'referente_apellido',
            'departamento_votacion', 'municipio_votacion', 'puesto_votacion', 'direccion_puesto', 'mesa_votacion',
            'nivel_confianza', 'convenio', 'escolaridad', 'tipo_hoja_vida', 'fecha_registro_hv',
            'facebook', 'twitter', 'instagram',
        ];
        foreach ($extendedFields as $field) {
            if ($field === 'nivel_confianza') {
                $insertData[$field] = $data[$field] ?? 'sin_llamar';
            } else {
                $insertData[$field] = $data[$field] ?? null;
            }
        }
        $booleanFields = ['militante', 'autoriza_datos', 'verificado', 'fallecido', 'empresario', 'reservista', 'funcionario', 'exfuncionario', 'gran_elector'];
        foreach ($booleanFields as $field) {
            $insertData[$field] = $data[$field] ?? false;
        }
        if (array_key_exists('es_lider', $data)) {
            $insertData['es_lider'] = $data['es_lider'];
        }

        try {
            DB::table('lideres')->insert($insertData);
            app(ComunaAssigner::class)->refreshRow('lideres', $insertData['id']);
        } catch (UniqueConstraintViolationException $e) {
            // Two tabs sent the same offline create at once: the other request already stored it.
            if ($alreadyCreated()) {
                return $respond('Este líder ya estaba registrado.');
            }
            $existente = $cedula ? $this->ownLideres()->where('cedula', $cedula)->first() : null;
            if ($existente) {
                return response()->json(['success' => false, 'message' => $this->duplicateCedulaMessage($cedula, $existente)], 422);
            }
            throw $e;
        }

        Cache::forget('cargos_por_tipo');

        return $respond("Líder «{$data['nombre']}» creado.");
    }

    public function persona(string $id)
    {
        // #5: Validate UUID format
        if (! Str::isUuid($id)) {
            abort(404);
        }
        // Read-only: a ficha of another municipio also opens through its alcance político in the user's territory.
        $viaAlcance = $this->authorizePersonOrLiderView($id);

        $person = DB::table('persons')->where('id', $id)->first();
        $source = 'persona';
        $liderModel = null;

        // A candidate who already has a lider record in their municipio opens as that lider, so the
        // panel shows and saves the lider fields (historial politico, contactos, datos personales).
        if ($person && ($linkedLiderId = $this->linkedLiderId($person))) {
            return $this->persona($linkedLiderId);
        }

        if (! $person) {
            $liderModel = Lider::with(['contactos', 'infoPolitica'])->find($id);
            $person = $liderModel;
            $source = 'lider';
        }

        abort_if(! $person, 404);

        $nexoOwners = [$id];
        $candidatePersonId = null;
        // A namesake candidacy (its party and votes) only for a group that sees the electoral results.
        if ($source === 'lider' && $this->campaign()->seesElectoralResults()) {
            $linkedPersons = app(UpdateVotante::class)->linkedPersonIds($person);
            $nexoOwners = array_merge($nexoOwners, $linkedPersons->all());
            $candidatePersonId = $linkedPersons->count() === 1 ? $linkedPersons->first() : null;
        }
        $nexos = $this->campaign()->scope(DB::table('nexos_familiares'))
            ->whereIn('person_id', $nexoOwners)
            ->orderBy('nombre')
            ->get()
            ->map(fn ($n) => [
                'id' => $n->id, 'nombre' => $n->nombre, 'parentesco' => $n->parentesco,
                'cargo' => $n->cargo, 'edad' => $n->edad, 'gustos' => $n->gustos,
                'observaciones' => $n->observaciones,
                'cedula' => $n->cedula ?? null, 'telefono' => $n->telefono ?? null,
            ])->toArray();

        $liderRows = collect();
        $personMunicipio = null;
        if ($source === 'persona') {
            $personMunicipio = $this->scopeToTerritory(DB::table('candidacies as c'), 'con.geographic_unit_id')
                ->join('contests as con', 'c.contest_id', '=', 'con.id')
                ->join('geographic_units as g', 'con.geographic_unit_id', '=', 'g.id')
                ->where('c.person_id', $id)
                ->value('g.canonical_name');

            $lideres = fn () => $this->ownFirst($this->scopeToTerritory($this->visibleLideres()));
            if ($personMunicipio) {
                $liderRows = $lideres()
                    ->where('nombre', 'ilike', $person->full_name)
                    ->where('municipio', 'ilike', $personMunicipio)
                    ->get();
            }
            if ($liderRows->isEmpty()) {
                $liderRows = $lideres()->where('nombre', 'ilike', $person->full_name)->get();
            }
            if ($liderRows->isEmpty() && $personMunicipio) {
                $nameParts = explode(' ', $person->full_name);
                $query = $lideres()->where('municipio', 'ilike', $personMunicipio);
                foreach ($nameParts as $part) {
                    if (mb_strlen($part) >= 3) {
                        $query->where('nombre', 'ilike', '%'.$this->escapeLike($part).'%');
                    }
                }
                $liderRows = $query->get();
            }
        }

        $bestLider = $source === 'lider' ? $person : $liderRows->first();

        $partido = null;
        if ($source === 'persona') {
            $partido = $this->candidatePartido($id);
        } elseif ($source === 'lider') {
            $partido = $person->partido ?? null;
        }

        $partidos = Cache::remember('all_partidos', 3600, fn () => DB::table('political_organizations')->orderBy('canonical_name')->pluck('canonical_name')->toArray()
        );

        $response = [
            'id' => $id,
            'source' => $source,
            // Only a lider belongs to a campaign; shared electoral persons have none.
            'campaign_id' => $source === 'lider' ? $person->campaign_id : null,
            'nombre' => $source === 'persona' ? $person->full_name : $person->nombre,
            'telefono' => $bestLider->telefono ?? null,
            'email' => $bestLider->email ?? null,
            'municipio' => $source === 'lider' ? ($person->municipio ?? null) : ($personMunicipio ?? $bestLider->municipio ?? null),
            'cargo' => $bestLider->cargo ?? null,
            'observacion' => $bestLider->observacion ?? null,
            'partido' => $partido,
            'partidos' => $partidos,
            // Never [null]: a ficha without cargo (e.g. created from an event attendee) has no cargos.
            'cargos' => $source === 'lider'
                ? array_values(array_filter([$person->cargo], fn ($c) => is_string($c) && trim($c) !== ''))
                : $liderRows->pluck('cargo')->filter(fn ($c) => is_string($c) && trim($c) !== '')->unique()->values()->toArray(),
            'direccion' => $bestLider->direccion ?? null,
            'barrio' => $bestLider->barrio ?? null,
            'zona' => $bestLider->zona ?? null,
            'destacado' => (bool) ($bestLider->destacado ?? false),
            'profesion' => $bestLider->profesion ?? null,
            'cedula' => $bestLider->cedula ?? $person->cedula ?? null,
            'tipo_registro' => $source === 'lider' ? self::liderTipoLabel($person->tipo ?? null, self::seesEventos()) : null,
            'votos' => $source === 'lider'
                ? (int) ($bestLider->votos ?? 0)
                : $this->candidateVotos($id),
            'nexos' => $nexos,
            // Read-only: the candidacy this lider is linked to. Never copied into the editable partido/votos.
            'partido_candidatura' => $candidatePersonId ? $this->candidatePartido($candidatePersonId) : null,
            'votos_candidatura' => $candidatePersonId ? $this->candidateVotos($candidatePersonId) : null,
            'via_alcance' => $viaAlcance,
            'alcance_disponible' => AlcancePolitico::disponible(),
        ];

        $liderId = $source === 'lider' ? $id : ($bestLider->id ?? null);
        if ($liderId) {
            // Who has a limited territory sees only the rows inside it; the rest is only counted (alcance_fuera_de_territorio).
            $territorio = $this->allowedGeoIds();
            $response['municipios_influencia'] = DB::table('lider_municipios_influencia')
                ->where('lider_id', $liderId)
                ->when($territorio !== null, fn ($q) => $q->whereIn('geographic_unit_id', $territorio))
                ->orderBy('municipio_name')
                ->get()
                ->map(fn ($r) => [
                    'id' => $r->id,
                    'geographic_unit_id' => $r->geographic_unit_id,
                    'municipio_name' => $r->municipio_name,
                    'provincia_name' => $r->provincia_name,
                    'nota' => $r->nota,
                    'alcance_politico' => (bool) ($r->alcance_politico ?? false),
                ])->toArray();
            $response += AlcancePolitico::fichaPayload($liderId, $this->allowedGeoIds());
        } else {
            $response['municipios_influencia'] = [];
        }

        // Include extended lider fields when source is lider
        if ($source === 'lider' && $liderModel) {
            $response['is_active'] = $liderModel->is_active ?? true;
            $response['tipo_documento'] = $liderModel->tipo_documento;
            $response['fecha_expedicion_doc'] = $liderModel->fecha_expedicion_doc;
            $response['genero'] = $liderModel->genero;
            $response['fecha_nacimiento'] = $liderModel->fecha_nacimiento;
            $response['foto'] = $liderModel->foto;
            $response['estado_civil'] = $liderModel->estado_civil;
            $response['referente_documento'] = $liderModel->referente_documento;
            $response['referente_nombre'] = $liderModel->referente_nombre;
            $response['referente_apellido'] = $liderModel->referente_apellido;
            $response['departamento_votacion'] = $liderModel->departamento_votacion;
            $response['municipio_votacion'] = $liderModel->municipio_votacion;
            $response['puesto_votacion'] = $liderModel->puesto_votacion;
            $response['direccion_puesto'] = $liderModel->direccion_puesto;
            $response['mesa_votacion'] = $liderModel->mesa_votacion;
            $response['militante'] = $liderModel->militante;
            $response['autoriza_datos'] = $liderModel->autoriza_datos;
            $response['verificado'] = $liderModel->verificado;
            $response['fallecido'] = $liderModel->fallecido;
            $response['empresario'] = $liderModel->empresario;
            $response['reservista'] = $liderModel->reservista;
            $response['funcionario'] = $liderModel->funcionario;
            $response['exfuncionario'] = $liderModel->exfuncionario;
            $response['gran_elector'] = $liderModel->gran_elector;
            if (EsLider::activo()) {
                $response['es_lider'] = (bool) $liderModel->es_lider;
                $response[EsLider::CAMPO_POR_CARGO] = ! $liderModel->fallecido && EsLider::porCargo($liderModel->tipo, $liderModel->cargo);
            }
            $response['nivel_confianza'] = $liderModel->nivel_confianza;
            $response['convenio'] = $liderModel->convenio;
            $response['escolaridad'] = $liderModel->escolaridad;
            $response['tipo_hoja_vida'] = $liderModel->tipo_hoja_vida;
            $response['fecha_registro_hv'] = $liderModel->fecha_registro_hv;
            $response['facebook'] = $liderModel->facebook;
            $response['twitter'] = $liderModel->twitter;
            $response['instagram'] = $liderModel->instagram;
            $response['contactos'] = $liderModel->contactos;
            $response['info_politica'] = $liderModel->infoPolitica;
            $response['municipio_id'] = $liderModel->geographic_unit_id;
            $response['migracion'] = MigracionFlags::forFicha($liderModel);
            $response += app(ComunaCatalog::class)->fichaPayload($liderModel->geographic_unit_id, $liderModel->comuna_id, $liderModel->comuna_source);

            if ($liderModel->cedula) {
                $referidosQuery = $this->scopeToTerritory(Lider::where('referente_documento', $liderModel->cedula))
                    ->where('campaign_id', $liderModel->campaign_id)
                    ->where('is_active', true);
                $referidos = (clone $referidosQuery)
                    ->select('id', 'nombre', 'cedula', 'municipio', 'telefono')
                    ->orderBy('nombre')
                    ->limit(VotanteController::REFERIDOS_LIMIT)
                    ->get()
                    ->toArray();
                $response['referidos'] = $referidos;
                $response['referidos_count'] = count($referidos) < VotanteController::REFERIDOS_LIMIT ? count($referidos) : $referidosQuery->count();
            } else {
                $response['referidos'] = [];
                $response['referidos_count'] = 0;
            }
        }

        return response()->json($response);
    }

    public function updatePersona(Request $request, string $id)
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $this->authorizePersonOrLider($id, true);
        // Electoral persons and their endorsements are shared by every campaign: only the platform edits
        // them. Any other campaign only updates (or creates) its own lider for that person.
        $canEditElectoral = $this->campaign()->canEditElectoral();

        $data = $request->validate(OpcionDeCatalogo::enReglas([
            'nombre' => ['sometimes', 'required', 'string', 'max:255', new NombreSinNumeros(
                DB::table('lideres')->where('id', $id)->value('nombre') ?? DB::table('persons')->where('id', $id)->value('full_name'))],
            'telefono' => 'nullable|string|max:20',
            'email' => 'nullable|string|max:255',
            'cargo' => 'nullable|string|max:100',
            'tipos' => 'nullable|array',
            'partido' => 'nullable|string|max:255',
            'observacion' => 'nullable|string|max:1000',
            'municipio' => 'nullable|string|max:100',
            'municipio_id' => 'nullable|uuid|exists:geographic_units,id',
            'direccion' => 'nullable|string|max:255',
            'barrio' => 'nullable|string|max:100',
            'zona' => 'nullable|in:rural,urbana',
            'destacado' => 'nullable|boolean',
            'profesion' => 'nullable|string|max:255',
            'cedula' => 'nullable|string|max:20',
            'votos' => 'nullable|integer|min:0',
            // Extended fields
            'tipo_documento' => 'nullable|string|max:20',
            'fecha_expedicion_doc' => 'nullable|date',
            'genero' => 'nullable|string|max:20',
            'fecha_nacimiento' => 'nullable|date',
            'foto' => 'nullable|string|max:500',
            'estado_civil' => 'nullable|string|max:30',
            'referente_documento' => 'nullable|string|max:20',
            'referente_nombre' => 'nullable|string|max:150',
            'referente_apellido' => 'nullable|string|max:150',
            'departamento_votacion' => 'nullable|string|max:100',
            'municipio_votacion' => 'nullable|string|max:100',
            'puesto_votacion' => 'nullable|string|max:200',
            'direccion_puesto' => 'nullable|string|max:300',
            'mesa_votacion' => 'nullable|string|max:20',
            'militante' => 'nullable|boolean',
            'autoriza_datos' => 'nullable|boolean',
            'verificado' => 'nullable|boolean',
            'fallecido' => 'nullable|boolean',
            'empresario' => 'nullable|boolean',
            'reservista' => 'nullable|boolean',
            'funcionario' => 'nullable|boolean',
            'exfuncionario' => 'nullable|boolean',
            'gran_elector' => 'nullable|boolean',
            'es_lider' => 'nullable|boolean',
            'nivel_confianza' => 'nullable|string|max:30',
            'convenio' => 'nullable|string|max:200',
            'escolaridad' => 'nullable|string|max:50',
            'tipo_hoja_vida' => 'nullable|string|max:50',
            'fecha_registro_hv' => 'nullable|date',
            'facebook' => 'nullable|string|max:255',
            'twitter' => 'nullable|string|max:255',
            'instagram' => 'nullable|string|max:255',
        ], $this->storedFichas($id)));
        $data = EsLider::filtrar(Cedula::normalizeFields(UpdateVotante::withoutNulls($data)));

        $cedula = $data['cedula'] ?? null;
        if ($cedula !== null && $cedula !== '') {
            $currentLider = DB::table('lideres')->where('id', $id)->first();
            $currentCedula = $currentLider?->cedula;

            if (! $currentLider) {
                $person = DB::table('persons')->where('id', $id)->first();
                if ($person) {
                    $linkedLider = $this->scopeToTerritory($this->ownLideres())
                        ->whereRaw('LOWER(nombre) = LOWER(?)', [$person->full_name])
                        ->first();
                    $currentCedula = $linkedLider?->cedula;
                    $currentLider = $linkedLider;
                }
            }

            // The form resends the cédula on every save; an unchanged one (even if stored with dots) is left as is.
            if ($cedula === Cedula::normalize($currentCedula ?? '')) {
                unset($data['cedula']);
            } else {
                $excludeIds = [$id];
                if ($currentLider && $currentLider->id !== $id) {
                    $excludeIds[] = $currentLider->id;
                }
                $existente = $this->ownLideres()
                    ->where('cedula', $cedula)
                    ->whereNotIn('id', $excludeIds)
                    ->first();
                if ($existente) {
                    // Same person entered twice: the panel offers "Unificar" (UnifyRecords) with that record when the
                    // user may join both; one outside the user's reach only says where it is.
                    $clash = app(UnifyRecords::class)->cedulaClash($id, $existente);

                    return response()->json(['success' => false] + $clash, 422);
                }
            }
        }

        if (! empty($data['referente_documento'])) {
            $actual = DB::table('lideres')->where('id', $id)->value('referente_documento');
            if ($actual === null && ($fullName = DB::table('persons')->where('id', $id)->value('full_name'))) {
                $actual = $this->scopeToTerritory($this->ownLideres())
                    ->whereRaw('LOWER(nombre) = LOWER(?)', [$fullName])
                    ->value('referente_documento');
            }
            $this->ensureReferenteRegistered($data['referente_documento'], $actual);
        }

        // #15: Wrap in transaction to prevent race conditions
        $nuevoNombre = isset($data['nombre']) ? UpdateVotante::normalizeName($data['nombre']) : null;
        if ($nuevoNombre !== null) {
            $actual = DB::table('lideres')->where('id', $id)->value('nombre')
                ?? DB::table('persons')->where('id', $id)->value('full_name');
            if ($actual !== null && $nuevoNombre === UpdateVotante::normalizeName($actual)) {
                $nuevoNombre = null;
            }
        }

        DB::transaction(function () use ($id, $data, $nuevoNombre, $canEditElectoral) {
            $lider = DB::table('lideres')->where('id', $id)->first();
            // A namesake found only by the global fallback may be another person: never rename it.
            $liderVinculado = (bool) $lider;
            $personaARenombrar = null;

            if ($lider && $nuevoNombre && $lider->geographic_unit_id && $canEditElectoral) {
                // Merged rows keep the lider id: rename the electoral person of the same municipio too.
                $candidatos = app(UpdateVotante::class)->linkedPersonIds($lider);
                if ($candidatos->count() === 1) {
                    $personaARenombrar = $candidatos->first();
                }
            }

            if (! $lider) {
                $person = DB::table('persons')->where('id', $id)->first();
                if ($person) {
                    $personaARenombrar = $canEditElectoral ? $person->id : null;
                    $personMunicipio = $this->scopeToTerritory(DB::table('candidacies as c'), 'con.geographic_unit_id')
                        ->join('contests as con', 'c.contest_id', '=', 'con.id')
                        ->join('geographic_units as g', 'con.geographic_unit_id', '=', 'g.id')
                        ->where('c.person_id', $id)
                        ->select('g.canonical_name', 'g.id as geo_id')
                        ->first();

                    $munName = $personMunicipio->canonical_name ?? '';
                    $geoId = $personMunicipio->geo_id ?? null;

                    if ($munName) {
                        $lider = $this->scopeToTerritory($this->ownLideres())
                            ->where('nombre', 'ilike', $person->full_name)
                            ->where('municipio', 'ilike', $munName)
                            ->first();
                        $liderVinculado = (bool) $lider;
                    }
                    if (! $lider) {
                        $lider = $this->scopeToTerritory($this->ownLideres())->where('nombre', 'ilike', $person->full_name)->first();
                    }

                    // #14: Create lider only when user explicitly edits — with correct municipio
                    if (! $lider) {
                        $geoId = $this->newFichaGeoId($data, $geoId);
                        $munName = $geoId ? (string) DB::table('geographic_units')->where('id', $geoId)->value('canonical_name') : '';
                        $provName = $geoId ? DB::table('geographic_units as g')
                            ->join('geographic_units as prov', 'g.parent_id', '=', 'prov.id')
                            ->where('g.id', $geoId)->value('prov.canonical_name') : '';

                        $this->campaign()->abortIfCreateBlocked();
                        $newLiderId = (string) Str::uuid();
                        DB::table('lideres')->insert([
                            'id' => $newLiderId,
                            'campaign_id' => $this->campaign()->ownId() ?? Campaign::DEFAULT_ID,
                            'nombre' => $nuevoNombre ?? $person->full_name,
                            'municipio' => $munName,
                            'provincia' => $provName ?? '',
                            'geographic_unit_id' => $geoId,
                            'cargo' => $data['cargo'] ?? '',
                            'partido' => PoliticalOrganization::upperName($data['partido'] ?? null),
                            'tipo' => in_array('Nuevos Líderes', $data['tipos'] ?? []) ? 'nuevo_lider' : 'directorio',
                            'telefono' => $data['telefono'] ?? null,
                            'email' => $data['email'] ?? null,
                            'direccion' => $data['direccion'] ?? null,
                            'barrio' => $data['barrio'] ?? null,
                            'zona' => $data['zona'] ?? null,
                            'observacion' => $data['observacion'] ?? null,
                            'cedula' => $data['cedula'] ?? null,
                            'profesion' => $data['profesion'] ?? null,
                            'destacado' => $data['destacado'] ?? false,
                            'votos' => $data['votos'] ?? 0,
                            'nivel_confianza' => $data['nivel_confianza'] ?? 'sin_llamar',
                            'created_at' => now(),
                            'updated_at' => now(),
                        ] + (array_key_exists('es_lider', $data) ? ['es_lider' => $data['es_lider']] : []));
                        app(ComunaAssigner::class)->refreshRow('lideres', $newLiderId);
                        // The rest of the form (extended fields) is applied below as on any later save.
                        $lider = DB::table('lideres')->where('id', $newLiderId)->first();
                    }
                }
            }

            // partido: use array_key_exists to distinguish "not sent" from "sent as empty/null"
            $partidoSent = array_key_exists('partido', $data);
            $partidoValue = PoliticalOrganization::upperName($data['partido'] ?? null);

            if ($lider) {
                $updateData = [
                    'telefono' => array_key_exists('telefono', $data) ? $data['telefono'] : $lider->telefono,
                    'email' => array_key_exists('email', $data) ? $data['email'] : $lider->email,
                    'cargo' => array_key_exists('cargo', $data) ? $data['cargo'] : $lider->cargo,
                    'observacion' => array_key_exists('observacion', $data) ? $data['observacion'] : $lider->observacion,
                    'direccion' => array_key_exists('direccion', $data) ? $data['direccion'] : $lider->direccion,
                    'barrio' => array_key_exists('barrio', $data) ? $data['barrio'] : $lider->barrio,
                    'zona' => array_key_exists('zona', $data) ? $data['zona'] : $lider->zona,
                    'municipio' => array_key_exists('municipio', $data) ? $data['municipio'] : $lider->municipio,
                    'destacado' => array_key_exists('destacado', $data) ? (bool) $data['destacado'] : ($lider->destacado ?? false),
                    'profesion' => array_key_exists('profesion', $data) ? $data['profesion'] : $lider->profesion,
                    'cedula' => array_key_exists('cedula', $data) ? $data['cedula'] : $lider->cedula,
                    'votos' => array_key_exists('votos', $data) ? (int) ($data['votos'] ?? 0) : ($lider->votos ?? 0),
                    'updated_at' => now(),
                ];
                if ($partidoSent) {
                    $updateData['partido'] = $partidoValue;
                }
                if ($nuevoNombre && $liderVinculado) {
                    $updateData['nombre'] = $nuevoNombre;
                }
                // By id (the national catalog repeats names: Barbosa, Rionegro, La Paz...); a name alone (offline
                // queue, older clients) is taken for Santander's municipio of that name first.
                $geo = null;
                if (! empty($data['municipio_id'])) {
                    $geo = DB::table('geographic_units')->where('type', 'municipality')->where('id', $data['municipio_id'])->first();
                } elseif (array_key_exists('municipio', $data) && $data['municipio'] && $data['municipio'] !== ($lider->municipio ?? '')) {
                    $geoId = self::municipioIdByName($data['municipio']);
                    $geo = $geoId ? DB::table('geographic_units')->where('id', $geoId)->first() : null;
                }
                if ($geo && $geo->id !== $lider->geographic_unit_id) {
                    $this->authorizeDestinationGeo($geo->id);
                    $updateData['geographic_unit_id'] = $geo->id;
                    $updateData['municipio'] = $geo->canonical_name;
                    $provName = DB::table('geographic_units')->where('id', $geo->parent_id)->value('canonical_name');
                    $updateData['provincia'] = $provName ?? '';
                }
                if (array_key_exists('tipos', $data)) {
                    // Who cannot see events saw the attendee as a lider: saving keeps it an attendee (unless Nuevos Líderes).
                    $keepsAttendee = ($lider->tipo ?? null) === ApproveAttendees::TIPO && ! self::seesEventos()
                        && ! in_array('Nuevos Líderes', $data['tipos'] ?? [], true);
                    $updateData['tipo'] = $keepsAttendee ? ApproveAttendees::TIPO : self::liderTipoFromLabels($data['tipos'] ?? []);
                }

                // Extended fields — only update when explicitly sent
                $extendedFields = [
                    'tipo_documento', 'fecha_expedicion_doc', 'genero', 'fecha_nacimiento', 'foto',
                    'estado_civil', 'referente_documento', 'referente_nombre', 'referente_apellido',
                    'departamento_votacion', 'municipio_votacion', 'puesto_votacion', 'direccion_puesto', 'mesa_votacion',
                    'militante', 'autoriza_datos', 'verificado', 'fallecido', 'empresario', 'reservista',
                    'funcionario', 'exfuncionario', 'gran_elector', 'nivel_confianza', 'convenio',
                    'escolaridad', 'tipo_hoja_vida', 'fecha_registro_hv',
                    'facebook', 'twitter', 'instagram', 'es_lider',
                ];
                foreach ($extendedFields as $field) {
                    if (array_key_exists($field, $data)) {
                        $value = $data[$field];
                        if ($field === 'nivel_confianza' && ($value === null || $value === '')) {
                            $value = 'sin_llamar';
                        }
                        $updateData[$field] = $value;
                    }
                }

                $this->authorizeGeo($lider->geographic_unit_id);
                DB::table('lideres')->where('id', $lider->id)->update($updateData);
                app(ComunaAssigner::class)->refreshRow('lideres', $lider->id);
                // A municipio is never both the origin and an alcance político of the same ficha.
                if (isset($updateData['geographic_unit_id']) && AlcancePolitico::disponible()) {
                    SetAlcancePolitico::limpiarOrigen($lider->id, $updateData['geographic_unit_id']);
                }
            }

            if ($nuevoNombre && $personaARenombrar) {
                $this->renamePerson($personaARenombrar, $nuevoNombre);
            }

            // Update partido via candidacy endorsement
            // Only when editing the electoral person itself: from a lider, partido is the current affiliation
            // (lideres.partido) and must never rewrite the party a past candidacy ran with.
            $candidacyId = $canEditElectoral ? DB::table('candidacies')->where('person_id', $id)->value('id') : null;
            if ($candidacyId && $partidoSent) {
                if ($partidoValue) {
                    // Assign party
                    $orgId = DB::table('political_organizations')->whereRaw('UPPER(canonical_name) = UPPER(?)', [$partidoValue])->value('id');
                    if ($orgId) {
                        $existing = DB::table('candidacy_endorsements')
                            ->where('candidacy_id', $candidacyId)
                            ->where('is_primary', true)
                            ->first();

                        if ($existing) {
                            DB::table('candidacy_endorsements')
                                ->where('id', $existing->id)
                                ->update(['organization_id' => $orgId, 'updated_at' => now()]);
                        } else {
                            DB::table('candidacy_endorsements')->insert([
                                'id' => Str::uuid(),
                                'candidacy_id' => $candidacyId,
                                'organization_id' => $orgId,
                                'is_primary' => true,
                                'endorsement_type' => 'endorsement',
                                'created_at' => now(),
                                'updated_at' => now(),
                            ]);
                        }
                    }
                } else {
                    // Remove party (user selected "Sin partido")
                    DB::table('candidacy_endorsements')
                        ->where('candidacy_id', $candidacyId)
                        ->where('is_primary', true)
                        ->delete();
                }
            }

            // From a lider that is also a candidate in its municipio: a candidacy that never had a party
            // takes this one, so it stops showing under "Sin partido". A party already recorded is never changed.
            if (! $candidacyId && $lider && $canEditElectoral && $partidoSent && $partidoValue) {
                $orgId = DB::table('political_organizations')->whereRaw('UPPER(canonical_name) = UPPER(?)', [$partidoValue])->value('id');
                $personIds = $orgId ? app(UpdateVotante::class)->linkedPersonIds($lider) : collect();
                // Two namesakes ran there: which one this lider is cannot be told, so neither is touched.
                $personIds = $personIds->count() === 1 ? $personIds : collect();
                $sinPartido = $personIds->isEmpty() ? collect() : DB::table('candidacies as c')
                    ->join('contests as con', 'con.id', '=', 'c.contest_id')
                    ->whereIn('c.person_id', $personIds)
                    ->where('con.geographic_unit_id', $lider->geographic_unit_id)
                    ->whereNotExists(fn ($q) => $q->from('candidacy_endorsements as ce')->whereColumn('ce.candidacy_id', 'c.id'))
                    ->pluck('c.id');
                foreach ($sinPartido as $cid) {
                    DB::table('candidacy_endorsements')->insert([
                        'id' => Str::uuid(), 'candidacy_id' => $cid, 'organization_id' => $orgId, 'is_primary' => true,
                        'endorsement_type' => 'endorsement', 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
        });
        MigracionFlags::clearCompleted($id);

        if ($request->wantsJson() || $request->header('Accept') === 'application/json') {
            return response()->json(['success' => true, 'message' => 'Datos actualizados.']);
        }

        return back()->with('success', 'Datos actualizados.');
    }

    // The municipio of the lider created for an electoral person: the one chosen in the form, else where the person ran
    // ($contestGeoId). A user with a territory needs a municipio of it: a departmental contest (Asamblea) gives none.
    private function newFichaGeoId(array $data, ?string $contestGeoId): ?string
    {
        $chosen = null;
        if (! empty($data['municipio_id'])) {
            $chosen = DB::table('geographic_units')->where('type', 'municipality')->where('id', $data['municipio_id'])->value('id');
        } elseif (! empty($data['municipio'])) {
            $chosen = self::municipioIdByName($data['municipio']);
        }
        $geoId = $chosen ?? $contestGeoId;
        if ($this->allowedGeoIds() === null) {
            return $geoId;
        }
        if (! $geoId) {
            throw ValidationException::withMessages(['municipio_id' => 'Elige el municipio de la ficha (uno de tu territorio).']);
        }
        $this->authorizeDestinationGeo($geoId);

        return $geoId;
    }

    // The lideres row(s) of a ficha (a lider id, or an electoral person, merged ones by their survivor, and its own lider
    // by name): the list values they already have stay valid when the panel saves them again.
    private function storedFichas(string $id): Collection
    {
        $rows = DB::table('lideres')->where('id', $id)->get();
        if ($rows->isEmpty() && ($fullName = DB::table('persons')->where('id', Person::resolveId($id))->value('full_name'))) {
            $rows = $this->ownLideres()->whereRaw('LOWER(nombre) = LOWER(?)', [$fullName])->get();
        }

        return $rows;
    }

    public function storeNexo(Request $request, string $personId, AddNexo $addNexo)
    {
        if (! Str::isUuid($personId)) {
            abort(404);
        }

        $addNexo->authorizeFor($personId);

        $data = $request->validate([
            'nombre' => 'required|string|max:255',
            'parentesco' => ['nullable', 'string', 'max:50', new OpcionDeCatalogo('parentesco')],
            'cargo' => 'nullable|string|max:100',
            'edad' => 'nullable|integer|min:0|max:120',
            'gustos' => 'nullable|string|max:500',
            'observaciones' => 'nullable|string|max:500',
            'cedula' => 'nullable|string|max:20',
            'telefono' => 'nullable|string|max:20',
            'client_id' => 'nullable|uuid',
        ]);

        $addNexo->handle($personId, $data);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => 'Nexo familiar agregado.']);
        }

        return back()->with('success', 'Nexo familiar agregado.');
    }

    public function updateNexo(Request $request, string $id)
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $this->authorizeNexoWrite($id);

        $data = $request->validate([
            'nombre' => 'required|string|max:255',
            'parentesco' => ['nullable', 'string', 'max:50', new OpcionDeCatalogo('parentesco', [DB::table('nexos_familiares')->where('id', $id)->value('parentesco')])],
            'cargo' => 'nullable|string|max:100',
            'edad' => 'nullable|integer|min:0|max:120',
            'gustos' => 'nullable|string|max:500',
            'observaciones' => 'nullable|string|max:500',
            'cedula' => 'nullable|string|max:20',
            'telefono' => 'nullable|string|max:20',
        ]);

        DB::table('nexos_familiares')->where('id', $id)->update([...$data, 'updated_at' => now()]);

        return response()->json(['success' => true, 'message' => 'Nexo actualizado.']);
    }

    public function destroyNexo(Request $request, string $id)
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $this->authorizeNexoWrite($id);

        DB::table('nexos_familiares')->where('id', $id)->delete();

        return response()->json(['success' => true, 'message' => 'Nexo eliminado.']);
    }

    // A nexo belongs to the campaign that wrote it, even when its owner is a shared electoral person.
    private function authorizeNexoWrite(string $id): void
    {
        $nexo = DB::table('nexos_familiares')->where('id', $id)->first(['person_id', 'campaign_id']);
        abort_if(! $nexo, 404);
        $this->authorizeCampaign($nexo->campaign_id, true);
        $this->authorizePersonOrLider($nexo->person_id);
    }

    public function destroyLider(Request $request, string $id)
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $this->authorizePersonOrLider($id, true);

        $affected = DB::table('lideres')->where('id', $id)->update(['is_active' => false, 'updated_at' => now()]);

        if ($affected === 0) {
            $person = DB::table('persons')->where('id', $id)->first();
            if ($person) {
                $this->scopeToTerritory($this->ownLideres()->where('nombre', 'ilike', $this->escapeLike($person->full_name)))
                    ->update(['is_active' => false, 'updated_at' => now()]);
            }
        }

        return response()->json(['success' => true, 'message' => 'Persona desactivada.']);
    }

    public function toggleLider(string $id)
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }

        $lider = DB::table('lideres')->where('id', $id)->first();
        if (! $lider) {
            abort(404);
        }
        $this->authorizeLiderRow($lider, true);

        $newState = ! $lider->is_active;
        DB::table('lideres')->where('id', $id)->update(['is_active' => $newState, 'updated_at' => now()]);

        return response()->json([
            'success' => true,
            'is_active' => $newState,
            'message' => $newState ? 'Persona activada.' : 'Persona desactivada.',
        ]);
    }

    public function searchLideres(Request $request)
    {
        $q = trim($request->input('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json(['data' => []]);
        }

        $excludeId = $request->input('exclude_id');

        // Picks referidos and the referente of a form: both must belong to the user's own campaign.
        $qe = $this->escapeLike(Str::lower($q));
        $qc = $this->escapeLike((string) Cedula::normalize($q));
        $query = $this->scopeToTerritory($this->ownLideres())
            ->where('is_active', true)
            ->where(function ($qb) use ($qe, $qc) {
                $qb->whereRaw('LOWER(nombre) LIKE ?', ["%{$qe}%"])
                    ->orWhere('cedula', 'like', "%{$qc}%");
            })
            ->select('id', 'nombre', 'cedula', 'municipio', 'telefono', 'cargo')
            ->orderBy('nombre')
            ->limit(10);

        if ($excludeId && Str::isUuid($excludeId)) {
            $query->where('id', '!=', $excludeId);
        }

        return response()->json(['data' => $query->get()]);
    }

    public function posiblesDuplicados(string $id, FindPossibleDuplicates $find)
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }

        return response()->json(['data' => $find->handle($id)]);
    }

    // Folds a duplicate lider (same person entered twice) into the one being edited.
    public function mergeLider(Request $request, string $id, MergeLideres $merge)
    {
        $data = $request->validate([
            'duplicado_id' => 'required|uuid',
            // The cédula typed in the form; it may correct the one the edited record had.
            'cedula' => 'nullable|string|max:20',
        ]);
        if (! Str::isUuid($id)) {
            abort(404);
        }

        if (! DB::table('lideres')->where('id', $id)->exists()) {
            return $this->linkCandidateToLider($id, $data['duplicado_id']);
        }

        $lider = $merge->handle($id, $data['duplicado_id'], Cedula::normalize($data['cedula'] ?? null));

        return response()->json(['success' => true, 'message' => 'Registros unificados.', 'lider' => $lider]);
    }

    // A candidate (person) and a lider of the same campaign are one individual: the candidate takes the lider's
    // name, which is how the panel links them, and keeps the old name as an alias. Nothing else changes.
    private function linkCandidateToLider(string $personId, string $liderId)
    {
        // Renaming a person changes shared electoral data: only who may edit it.
        abort_unless($this->campaign()->canEditElectoral(), 403, 'Solo el grupo político principal puede modificar datos electorales.');
        $person = DB::table('persons')->where('id', $personId)->whereNull('deleted_at')->first();
        $lider = $this->ownLideres()->where('id', $liderId)->first();
        if (! $person || ! $lider) {
            abort(404);
        }
        $this->authorizePersonOrLider($personId, true);
        $this->authorizeLiderRow($lider, true);
        if ($problem = app(LinkCandidateToLider::class)->territoryProblem($personId, $lider)) {
            return response()->json(['success' => false, 'message' => $problem], 422);
        }

        DB::transaction(fn () => app(LinkCandidateToLider::class)->link($person, $lider));

        return response()->json(['success' => true, 'message' => 'Registros unificados.', 'lider' => ['id' => $lider->id]]);
    }

    public function addReferido(Request $request, string $id, AddReferido $addReferido)
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }

        $data = $request->validate([
            'lider_id' => 'required|uuid',
        ]);

        $addReferido->handle($id, $data['lider_id']);

        return response()->json(['success' => true, 'message' => 'Referido agregado.']);
    }

    public function removeReferido(Request $request, string $id, string $referidoId)
    {
        if (! Str::isUuid($id) || ! Str::isUuid($referidoId)) {
            abort(404);
        }
        $referente = DB::table('lideres')->where('id', $id)->first(['cedula', 'geographic_unit_id', 'campaign_id']);
        $referido = DB::table('lideres')->where('id', $referidoId)->first(['referente_documento', 'geographic_unit_id', 'campaign_id']);
        abort_if(! $referente || ! $referido, 404);
        $this->authorizeLiderRow($referente, true);
        $this->authorizeLiderRow($referido, true);
        abort_if(! $referente->cedula || $referido->referente_documento !== $referente->cedula
            || $referido->campaign_id !== $referente->campaign_id, 404);

        DB::table('lideres')->where('id', $referidoId)->update([
            'referente_documento' => null,
            'referente_nombre' => null,
            'referente_apellido' => null,
            'updated_at' => now(),
        ]);

        return response()->json(['success' => true, 'message' => 'Referido eliminado.']);
    }

    // «Municipio de influencia» of the old panel = alcance político (docs/alcance-politico.md): same rules as
    // PUT /votantes/{id}/alcance (a municipality, not the origin, inside the user's territory when limited).
    public function storeMunicipioInfluencia(Request $request, string $id, SetAlcancePolitico $set)
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }

        $lider = DB::table('lideres')->where('id', $id)->first();
        abort_if(! $lider, 404);
        $this->authorizeLiderRow($lider, true);

        $data = $request->validate([
            'geographic_unit_id' => 'required|uuid|exists:geographic_units,id',
            'nota' => 'nullable|string|max:500',
        ]);

        $existing = DB::table('lider_municipios_influencia')
            ->where('lider_id', $id)
            ->where('geographic_unit_id', $data['geographic_unit_id'])
            ->exists();

        if ($existing) {
            return response()->json(['success' => false, 'message' => 'Este municipio ya está agregado.'], 422);
        }

        if (AlcancePolitico::disponible()) {
            $set->agregar($id, $data['geographic_unit_id'], $request->user()?->id, $data['nota'] ?? null);
            $request->attributes->set(AuditActivity::BEFORE_STATE, ['alcance_politico' => $set->antes]);
            $request->attributes->set(AuditActivity::AFTER_STATE, ['alcance_politico' => $set->despues]);
        } else {
            // Without the alcance político column (migration not applied, or the switch off): as before, an
            // informative assignment that gives no visibility.
            $geo = DB::table('geographic_units')->where('id', $data['geographic_unit_id'])->first();
            $provName = $geo->parent_id ? DB::table('geographic_units')->where('id', $geo->parent_id)->value('canonical_name') : null;
            DB::table('lider_municipios_influencia')->insert([
                'id' => Str::uuid(), 'lider_id' => $id, 'geographic_unit_id' => $data['geographic_unit_id'],
                'municipio_name' => $geo->canonical_name, 'provincia_name' => $provName, 'nota' => $data['nota'] ?? null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $influencia = DB::table('lider_municipios_influencia')
            ->where('lider_id', $id)
            ->orderBy('municipio_name')
            ->get()
            ->map(fn ($r) => [
                'id' => $r->id,
                'geographic_unit_id' => $r->geographic_unit_id,
                'municipio_name' => $r->municipio_name,
                'provincia_name' => $r->provincia_name,
                'nota' => $r->nota,
                'alcance_politico' => (bool) ($r->alcance_politico ?? false),
            ])->toArray();

        return response()->json(['success' => true, 'message' => 'Municipio de influencia agregado.', 'municipios_influencia' => $influencia]);
    }

    public function destroyMunicipioInfluencia(Request $request, string $id, string $influenciaId)
    {
        if (! Str::isUuid($id) || ! Str::isUuid($influenciaId)) {
            abort(404);
        }
        $this->authorizeLiderWrite($id);

        $row = DB::table('lider_municipios_influencia')->where('id', $influenciaId)->where('lider_id', $id)->first();
        abort_if(! $row, 404);
        // Who has a limited territory neither sees nor removes the alcance outside it.
        if (($row->alcance_politico ?? false) && $this->allowedGeoIds() !== null) {
            $this->authorizeDestinationGeo($row->geographic_unit_id);
        }
        DB::table('lider_municipios_influencia')->where('id', $influenciaId)->delete();
        if ($row->alcance_politico ?? false) {
            $request->attributes->set(AuditActivity::BEFORE_STATE, ['alcance_politico' => [$row->geographic_unit_id]]);
            $request->attributes->set(AuditActivity::AFTER_STATE, ['alcance_politico' => []]);
        }

        return response()->json(['success' => true, 'message' => 'Municipio de influencia eliminado.']);
    }

    // Asamblea party rows are list-only votes; Senado/Cámara party rows are "TOTAL PARTIDO" (list + candidates).
    // Senado only has some candidates imported per municipio, so its list share cannot be derived.
    private function partyTotalsWithLista(?string $munId, ?array $provinciaIds): array
    {
        $partyRowIsTotal = ['Senado' => true, 'Cámara de Representantes' => true, 'Asamblea' => false];
        $listaDerivable = ['Senado' => false, 'Cámara de Representantes' => true, 'Asamblea' => true];
        $corps = array_keys($partyRowIsTotal);

        $scope = function ($q) use ($munId, $provinciaIds) {
            if ($munId) {
                $q->where('er.geographic_unit_id', $munId);
            } elseif ($provinciaIds) {
                $q->whereIn('er.geographic_unit_id', $provinciaIds);
            }

            return $q;
        };

        $partyRows = $scope(DB::table('electoral_results as er')
            ->join('contests as con', 'er.contest_id', '=', 'con.id')
            ->join('corporations as corp', 'con.corporation_id', '=', 'corp.id')
            ->join('political_organizations as po', 'er.organization_id', '=', 'po.id')
            ->whereNull('er.candidacy_id')
            ->whereIn('corp.name', $corps))
            ->groupBy('corp.name', 'po.canonical_name')
            ->select('corp.name as corp', 'po.canonical_name as partido', DB::raw('SUM(er.value) as votos'))
            ->get();

        $candidateRows = $scope(DB::table('electoral_results as er')
            ->join('candidacies as ca', 'er.candidacy_id', '=', 'ca.id')
            ->join('contests as con', 'ca.contest_id', '=', 'con.id')
            ->join('corporations as corp', 'con.corporation_id', '=', 'corp.id')
            ->join('candidacy_endorsements as ce', fn ($j) => $j->on('ce.candidacy_id', '=', 'ca.id')->where('ce.is_primary', true))
            ->join('political_organizations as po', 'ce.organization_id', '=', 'po.id')
            ->whereIn('er.metric_type', ['votes', 'nominal_votes'])
            ->whereIn('corp.name', $corps))
            ->groupBy('corp.name', 'po.canonical_name')
            ->select('corp.name as corp', 'po.canonical_name as partido', DB::raw('SUM(er.value) as votos'))
            ->get();

        $acc = [];
        foreach ($partyRows as $r) {
            $acc[$r->corp][$r->partido]['party'] = (int) $r->votos;
        }
        foreach ($candidateRows as $r) {
            $partido = $r->corp === 'Cámara de Representantes' ? (self::CAMARA_LIST_BY_PARTY[mb_strtoupper((string) $r->partido)] ?? $r->partido) : $r->partido;
            $acc[$r->corp][$partido]['cand'] = ($acc[$r->corp][$partido]['cand'] ?? 0) + (int) $r->votos;
        }

        $result = [];
        foreach ($acc as $corp => $parties) {
            $list = [];
            foreach ($parties as $partido => $v) {
                $party = $v['party'] ?? 0;
                $cand = $v['cand'] ?? 0;
                if ($partyRowIsTotal[$corp]) {
                    // A party row below its candidates' votes is bad source data; trust the candidates then.
                    $total = max($party, $cand);
                    $lista = ($listaDerivable[$corp] && $cand > 0 && $party >= $cand) ? $party - $cand : 0;
                } else {
                    $total = $party + $cand;
                    $lista = $party;
                }
                if ($total <= 0) {
                    continue;
                }
                $list[] = ['partido' => $partido, 'votos' => $total, 'lista' => $lista, 'candidatos' => $cand];
            }
            usort($list, fn ($a, $b) => $b['votos'] <=> $a['votos']);
            $result[$corp] = $list;
        }

        return $result;
    }
}
