<?php

namespace App\Services\Reportes\Fuentes;

use App\Actions\Eventos\ApproveAttendees;
use App\Http\Controllers\Concerns\ScopesTerritory;
use App\Http\Middleware\EnsureCanWrite;
use App\Models\Lider;
use App\Models\User;
use App\Services\CachedQueries;
use App\Services\Configuracion\Catalogo;
use App\Services\Eventos\EventScope;
use App\Services\Geo\ComunaCatalog;
use App\Services\Reportes\Catalogo\Columna;
use App\Services\Reportes\Catalogo\Filtro;
use App\Services\Reportes\ReporteException;
use App\Services\Reportes\ReporteService;
use App\Services\Reportes\ReportSpec;
use App\Support\AlcancePolitico;
use App\Support\EsLider;
use App\Support\MigracionFlags;
use App\Support\NombreFicha;
use App\Support\Provincias;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// Every ficha (lideres): votantes, líderes, directorio, asistentes... The grupo político comes from Lider's global
// scope, the territory from the user's territory_scope; inactive and deceased people are left out by default.
// Filters: "O" inside one filter, "Y" between filters. Same rules as the Votantes screen where both have a filter
// (tests/Feature/ReportesPostgresTest: parity).
class PersonasFuente implements Fuente
{
    use ScopesTerritory;

    public const CLAVE = 'personas';

    public const TIPOS = [
        Lider::TIPO_VOTANTE => 'Votante',
        'directorio' => 'Líder',
        'concejo' => 'Concejo',
        'veeduria' => 'Veeduría',
        'nuevo_lider' => 'Nuevo líder',
        'candidato' => 'Candidato',
        ApproveAttendees::TIPO => 'Asistente a evento',
    ];

    public const MARCAS = [
        'gran_elector' => 'Gran elector',
        'militante' => 'Militante',
        'destacado' => 'Destacado',
        'verificado' => 'Verificado',
        'empresario' => 'Empresario',
        'funcionario' => 'Funcionario',
        'exfuncionario' => 'Exfuncionario',
        'reservista' => 'Reservista',
    ];

    private const ZONAS = ['urbana' => 'Urbana', 'rural' => 'Rural'];

    private const SIN_COMUNA = 'sin_comuna:';

    private const EDADES = [
        ['desde' => 18, 'hasta' => 25, 'etiqueta' => '18 a 25'],
        ['desde' => 26, 'hasta' => 40, 'etiqueta' => '26 a 40'],
        ['desde' => 41, 'hasta' => 60, 'etiqueta' => '41 a 60'],
        ['desde' => 61, 'hasta' => null, 'etiqueta' => 'Más de 60'],
    ];

    private const POR_COMPLETAR_EXTRA = ['cualquiera' => 'Cualquier dato', 'diferencias' => 'Diferencias con Electo'];

    private const ORIGENES = ['electo' => 'Vinieron de Electo', 'aqui' => 'Registradas aquí', 'evento' => 'Llegaron de un evento'];

    private const EVENTOS_MIN = [1 => 'A cualquier evento', 2 => 'A 2 o más', 3 => 'A 3 o más'];

    private const ESTADOS = ['activas' => 'Activas', 'inactivas' => 'Inactivas', 'todas' => 'Todas'];

    // Alcance político (docs/alcance-politico.md): «origen» (the default, as before) lists the fichas of the
    // municipio/territory; «ambos» also those with alcance there; «solo» only those that show by alcance.
    private const ALCANCES = [AlcancePolitico::ORIGEN => 'De este municipio', AlcancePolitico::AMBOS => 'Incluir alcance político', AlcancePolitico::SOLO => 'Solo alcance político'];

    // Free-text filters (barrio, partido, profesión...): at most this many values, each this long.
    private const MAX_VALORES = 50;

    private const MAX_TEXTO = 120;

    public const OPCIONES_MAX = 50;

    // Downloads read the rows in blocks of this size (memory stays flat; docs/reportes.md, rendimiento).
    public const BLOQUE = 2000;

    private static array $columnasBd = [];

    // Per user (the instance is scoped to the request, but tests and queue workers reuse the container).
    private array $memo = [];

    public function clave(): string
    {
        return self::CLAVE;
    }

    public function etiqueta(): string
    {
        return 'Personas';
    }

    public function descripcion(): string
    {
        return 'Votantes, líderes, directorio y todos los que tienen ficha';
    }

    public function unidad(array $filtros): array
    {
        return ['singular' => 'persona', 'plural' => 'personas', 'todos' => 'todas las personas activas', 'femenino' => true];
    }

    // Nobody sees more people here than in the screens they already have.
    public function disponible(User $user): bool
    {
        return $user->hasPermission('view.votantes') || $user->hasPermission('view.mapa');
    }

    // ---------------------------------------------------------------- catalog

    public function filtros(User $user): array
    {
        $eventos = EventScope::canSeeAttendees($user);
        $municipios = array_values($this->municipiosVisibles());
        $grupos = [];

        $grupos[] = $this->grupo('donde', '¿Dónde viven?', [
            new Filtro('provincia', 'Provincia', 'chips', $this->opcionesProvincia()),
            new Filtro('municipio', 'Municipio', 'buscar', array_map(fn ($m) => [
                'valor' => $m['id'], 'etiqueta' => $m['name'], 'provincia' => $m['provincia'],
            ], $municipios), placeholder: 'Buscar municipio…'),
            ...($this->comunasVisibles() ? [new Filtro('comuna', 'Comuna', 'chips', array_map(fn ($c) => [
                'valor' => $c['id'], 'etiqueta' => $c['nombre'], 'municipio' => $c['municipio_id'],
            ], array_values($this->opcionesComuna())), ayuda: 'Solo para los municipios que tienen comunas.')] : []),
            new Filtro('barrio', 'Barrio', 'buscar', opcionesDe: 'barrios', placeholder: 'Buscar barrio…'),
            new Filtro('zona', 'Zona', 'chips', self::lista(self::ZONAS)),
            ...(AlcancePolitico::disponible() ? [new Filtro('alcance', 'Alcance político', 'chips', self::lista(self::ALCANCES), multiple: false, porDefecto: AlcancePolitico::ORIGEN,
                ayuda: 'Personas de otros municipios que también aparecen en el que elijas. No cambia ningún conteo de otras pantallas.')] : []),
        ], abierto: true);

        $tipos = $eventos ? self::TIPOS : array_diff_key(self::TIPOS, [ApproveAttendees::TIPO => true]);
        $grupos[] = $this->grupo('que_son', '¿Qué son?', [
            new Filtro('tipo', 'Tipo', 'chips', self::lista($tipos)),
            new Filtro('marcas', 'Marcas', 'chips', self::lista(self::marcasDisponibles())),
            new Filtro('nivel_confianza', 'Nivel de confianza', 'chips', $this->opcionesCatalogo('nivel_confianza')),
            new Filtro('partido', 'Partido', 'buscar', opcionesDe: 'partidos', placeholder: 'Buscar partido…'),
        ]);

        $grupos[] = $this->grupo('quien_los_trajo', '¿Quién los trajo?', [
            new Filtro('referente', 'Referente', 'buscar', opcionesDe: 'referentes', placeholder: 'Buscar por nombre…'),
            new Filtro('tiene_referidos', 'Tienen personas referidas', 'casilla', multiple: false),
            new Filtro('referidos', 'Cantidad de personas referidas', 'rango', multiple: false,
                ayuda: 'Pon 10 para ver a quienes refirieron 10 personas o más.', unidad: 'personas referidas', maximo: self::MAX_REFERIDOS),
        ]);

        $grupos[] = $this->grupo('edad_y_datos', 'Edad y datos personales', [
            new Filtro('edad', 'Edad', 'rango', array_map(fn ($e) => [
                'valor' => ['desde' => $e['desde'], 'hasta' => $e['hasta']], 'etiqueta' => $e['etiqueta'],
            ], self::EDADES), multiple: false, ayuda: 'Solo cuenta a quienes tienen fecha de nacimiento.'),
            new Filtro('genero', 'Género', 'chips', $this->opcionesCatalogo('genero')),
            new Filtro('profesion', 'Profesión', 'buscar', opcionesDe: 'profesiones', placeholder: 'Buscar profesión…'),
            new Filtro('escolaridad', 'Escolaridad', 'chips', $this->opcionesCatalogo('escolaridad')),
            new Filtro('estado_civil', 'Estado civil', 'chips', $this->opcionesCatalogo('estado_civil')),
        ]);

        $grupos[] = $this->grupo('autorizacion_estado', 'Autorización y estado', [
            new Filtro('autoriza', 'Autorizó sus datos', 'chips', self::lista(['si' => 'Sí', 'no' => 'No']), multiple: false,
                ayuda: 'Sin elegir, aparecen todos.'),
            new Filtro('estado', 'Estado', 'chips', self::lista(self::ESTADOS), multiple: false, porDefecto: 'activas'),
            new Filtro('incluir_fallecidos', 'Incluir fallecidos', 'casilla', multiple: false),
        ]);

        $completar = [];
        if (self::tieneColumna('migracion_flags')) {
            $completar[] = new Filtro('por_completar', 'Datos por completar', 'chips', self::lista(self::porCompletar()));
        }
        if (self::tieneColumna('origen')) {
            $completar[] = new Filtro('origen', 'Origen', 'chips', self::lista($eventos ? self::ORIGENES : array_diff_key(self::ORIGENES, ['evento' => true])));
        }
        $completar[] = new Filtro('nombre_con_numeros', 'Nombre con números', 'casilla', multiple: false,
            ayuda: 'Fichas con una cédula, un teléfono u otro número escrito en el nombre.');
        if ($completar) {
            $grupos[] = $this->grupo('por_completar', 'Datos por completar', $completar);
        }

        if ($eventos) {
            $grupos[] = $this->grupo('eventos', 'Eventos', [
                new Filtro('evento', 'Asistieron a', 'buscar', opcionesDe: 'eventos', placeholder: 'Elegir evento…'),
                new Filtro('eventos_min', '¿A cuántos eventos?', 'chips', self::lista(self::EVENTOS_MIN), multiple: false),
            ]);
        }

        $campanas = $this->campaign()->visibleCampaigns();
        if (count($campanas) > 1) {
            $grupos[] = $this->grupo('grupo_politico', 'Grupo político', [
                new Filtro('grupo', 'Grupo político', 'chips', array_map(fn ($c) => ['valor' => $c['id'], 'etiqueta' => $c['name']], $campanas)),
            ]);
        }

        return $grupos;
    }

    private function grupo(string $clave, string $etiqueta, array $filtros, bool $abierto = false): array
    {
        return [
            'clave' => $clave,
            'etiqueta' => $etiqueta,
            'abierto' => $abierto,
            'filtros' => array_map(fn (Filtro $f) => $f->paraFrontend(), $filtros),
        ];
    }

    public function columnas(User $user): array
    {
        $c = [
            new Columna('nombre', 'Nombre', 'Identificación', siempre: true, ordenable: true),
            new Columna('tipo_documento', 'Tipo de documento', 'Identificación'),
            new Columna('cedula', 'Cédula', 'Identificación', sensible: true),
            new Columna('fecha_expedicion', 'Fecha de expedición', 'Identificación', sensible: true),
            new Columna('telefono', 'Teléfono', 'Contacto', sensible: true),
            new Columna('email', 'Email', 'Contacto', sensible: true),
            new Columna('direccion', 'Dirección', 'Contacto', sensible: true),
            new Columna('contactos', 'Todos los teléfonos y correos', 'Contacto', sensible: true),
            new Columna('redes', 'Redes sociales', 'Contacto', sensible: true),
            new Columna('municipio', 'Municipio', 'Ubicación', ordenable: true),
            new Columna('provincia', 'Provincia', 'Ubicación'),
            ...(self::tieneColumna('comuna_id') ? [new Columna('comuna', 'Comuna', 'Ubicación')] : []),
            ...(self::tieneColumna('comuna_source') ? [new Columna('comuna_origen', 'Origen de la comuna', 'Ubicación')] : []),
            new Columna('barrio', 'Barrio', 'Ubicación', ordenable: true),
            new Columna('zona', 'Zona', 'Ubicación'),
            new Columna('puesto_votacion', 'Puesto de votación', 'Votación'),
            new Columna('mesa_votacion', 'Mesa', 'Votación'),
            new Columna('municipio_votacion', 'Municipio de votación', 'Votación'),
            new Columna('genero', 'Género', 'Perfil'),
            new Columna('edad', 'Edad', 'Perfil', numero: true),
            new Columna('fecha_nacimiento', 'Fecha de nacimiento', 'Perfil', sensible: true),
            new Columna('profesion', 'Profesión', 'Perfil'),
            new Columna('escolaridad', 'Escolaridad', 'Perfil'),
            new Columna('estado_civil', 'Estado civil', 'Perfil'),
            new Columna('tipo', 'Tipo', 'En la campaña', ordenable: true),
            new Columna('cargo', 'Cargo', 'En la campaña'),
            new Columna('partido', 'Partido', 'En la campaña'),
            new Columna('nivel_confianza', 'Nivel de confianza', 'En la campaña'),
            new Columna('marcas', 'Marcas', 'En la campaña'),
            new Columna('votos', 'Votos', 'En la campaña', numero: true),
            new Columna('referente', 'Quién lo trajo', 'Referente'),
            new Columna('referente_documento', 'Cédula del referente', 'Referente', sensible: true),
            new Columna('referidos', 'Personas que ha traído', 'Referente', numero: true, ordenable: true),
        ];
        if (EventScope::canSeeAttendees($user)) {
            $c[] = new Columna('eventos', 'Eventos a los que asistió', 'Eventos');
            $c[] = new Columna('ultimo_evento', 'Último evento', 'Eventos');
        }
        $c[] = new Columna('autoriza_datos', 'Autorizó datos', 'Sistema');
        if (self::tieneColumna('origen')) {
            $c[] = new Columna('origen', 'Origen', 'Sistema');
        }
        if (self::tieneColumna('migracion_flags')) {
            $c[] = new Columna('por_completar', 'Datos por completar', 'Sistema');
        }
        $c[] = new Columna('grupo', 'Grupo político', 'Sistema');
        if (AlcancePolitico::disponible()) {
            $c[] = new Columna('municipios_alcance', 'Municipios de alcance', 'Ubicación');
            $c[] = new Columna('por_alcance', 'Por alcance político', 'Ubicación');
        }
        $c[] = new Columna('observacion', 'Observación', 'Sistema', sensible: true);

        return collect($c)->keyBy('clave')->all();
    }

    public function columnasPara(array $filtros, User $user): array
    {
        return $this->columnas($user);
    }

    public function presets(User $user): array
    {
        $permitidas = array_keys(array_filter($this->columnas($user), fn (Columna $c) => ! $c->sensible || ReporteService::puedeDatosPersonales($user)));
        $solo = fn (array $cols) => array_values(array_intersect($cols, $permitidas));
        $conDatos = ReporteService::puedeDatosPersonales($user);

        // A contact preset only with export.datos_personales: without it, it would promise columns it cannot have.
        return array_values(array_filter([
            $conDatos ? ['clave' => 'contacto_basico', 'etiqueta' => 'Contacto básico', 'por_defecto' => true,
                'columnas' => $solo(['nombre', 'cedula', 'telefono', 'municipio', 'barrio', 'referente'])] : null,
            ['clave' => 'nombre_lugar', 'etiqueta' => 'Solo nombre y lugar', 'por_defecto' => ! $conDatos,
                'columnas' => $solo(['nombre', 'municipio', 'barrio', 'tipo', 'nivel_confianza'])],
            ['clave' => 'completo', 'etiqueta' => 'Completo', 'por_defecto' => false, 'columnas' => $permitidas],
        ]));
    }

    public function columnasPorDefecto(User $user, array $filtros = []): array
    {
        return collect($this->presets($user))->firstWhere('por_defecto', true)['columnas'];
    }

    public function atajos(User $user): array
    {
        $atajo = fn (string $clave, string $etiqueta, array $filtros) => [
            'clave' => $clave, 'etiqueta' => $etiqueta,
            'spec' => ['v' => ReportSpec::VERSION, 'fuente' => self::CLAVE, 'filtros' => $filtros,
                'columnas' => $this->columnasPorDefecto($user), 'orden' => ['campo' => 'nombre', 'dir' => 'asc'], 'busqueda' => ''],
        ];

        return array_values(array_filter([
            $atajo('gran_elector', 'Grandes electores', ['marcas' => ['gran_elector']]),
            $atajo('militante', 'Militantes', ['marcas' => ['militante']]),
            $atajo('destacado', 'Destacados', ['marcas' => ['destacado']]),
            self::tieneColumna('migracion_flags') ? $atajo('por_completar', 'Datos por completar', ['por_completar' => ['cualquiera']]) : null,
            EventScope::canSeeAttendees($user) ? $atajo('asistentes', 'Asistentes a eventos', ['eventos_min' => 1]) : null,
        ]));
    }

    public function ordenes(): array
    {
        return [
            ['clave' => 'nombre', 'dir' => 'asc', 'etiqueta' => 'Nombre A–Z'],
            ['clave' => 'nombre', 'dir' => 'desc', 'etiqueta' => 'Nombre Z–A'],
            ['clave' => 'municipio', 'dir' => 'asc', 'etiqueta' => 'Municipio'],
            ['clave' => 'barrio', 'dir' => 'asc', 'etiqueta' => 'Barrio'],
            ['clave' => 'tipo', 'dir' => 'asc', 'etiqueta' => 'Tipo'],
            ['clave' => 'recientes', 'dir' => 'desc', 'etiqueta' => 'Más recientes'],
            ['clave' => 'referidos', 'dir' => 'desc', 'etiqueta' => 'Más personas referidas'],
        ];
    }

    // ---------------------------------------------------------------- filters

    public function normalizarFiltros(array $filtros, User $user): array
    {
        $eventos = EventScope::canSeeAttendees($user);
        $out = [];

        $municipios = $this->municipiosVisibles();
        $provincias = array_flip(array_column($this->opcionesProvincia(), 'valor'));
        $comunas = $this->opcionesComuna();
        $tipos = $eventos ? self::TIPOS : array_diff_key(self::TIPOS, [ApproveAttendees::TIPO => true]);

        $out['provincia'] = self::enLista($filtros['provincia'] ?? null, $provincias);
        $out['municipio'] = self::enLista($filtros['municipio'] ?? null, $municipios);
        $out['comuna'] = self::enLista($filtros['comuna'] ?? null, $comunas);
        $out['barrio'] = self::textos($filtros['barrio'] ?? null);
        $out['zona'] = self::enLista($filtros['zona'] ?? null, self::ZONAS);
        $out['alcance'] = AlcancePolitico::disponible() && in_array($filtros['alcance'] ?? null, [AlcancePolitico::AMBOS, AlcancePolitico::SOLO], true) ? $filtros['alcance'] : null;
        $out['tipo'] = self::enLista($filtros['tipo'] ?? null, $tipos);
        $out['marcas'] = self::enLista($filtros['marcas'] ?? null, self::marcasDisponibles());
        $out['nivel_confianza'] = self::enLista($filtros['nivel_confianza'] ?? null, array_flip(Catalogo::valores('nivel_confianza', true)));
        $out['partido'] = self::textos($filtros['partido'] ?? null);
        $referentes = $this->referentesVisibles(self::textos($filtros['referente'] ?? null));
        $out['referente'] = $referentes ? array_column($referentes, 'id') : null;
        $out['tiene_referidos'] = ($filtros['tiene_referidos'] ?? null) === true ? true : null;
        $out['referidos'] = self::cantidadReferidos($filtros['referidos'] ?? null);
        $out['edad'] = self::edad($filtros['edad'] ?? null);
        $out['genero'] = self::enLista($filtros['genero'] ?? null, array_flip(Catalogo::valores('genero', true)));
        $out['profesion'] = self::textos($filtros['profesion'] ?? null);
        $out['escolaridad'] = self::enLista($filtros['escolaridad'] ?? null, array_flip(Catalogo::valores('escolaridad', true)));
        $out['estado_civil'] = self::enLista($filtros['estado_civil'] ?? null, array_flip(Catalogo::valores('estado_civil', true)));
        $out['autoriza'] = in_array($filtros['autoriza'] ?? null, ['si', 'no'], true) ? $filtros['autoriza'] : null;
        $out['estado'] = in_array($filtros['estado'] ?? null, ['inactivas', 'todas'], true) ? $filtros['estado'] : null;
        $out['incluir_fallecidos'] = ($filtros['incluir_fallecidos'] ?? null) === true ? true : null;
        if (self::tieneColumna('migracion_flags')) {
            $out['por_completar'] = self::enLista($filtros['por_completar'] ?? null, self::porCompletar());
        }
        $out['nombre_con_numeros'] = ($filtros['nombre_con_numeros'] ?? null) === true ? true : null;
        if (self::tieneColumna('origen')) {
            $out['origen'] = self::enLista($filtros['origen'] ?? null, $eventos ? self::ORIGENES : array_diff_key(self::ORIGENES, ['evento' => true]));
        }
        if ($eventos) {
            $out['evento'] = $this->eventosVisibles(self::textos($filtros['evento'] ?? null));
            $min = $filtros['eventos_min'] ?? null;
            $out['eventos_min'] = is_int($min) && isset(self::EVENTOS_MIN[$min]) ? $min : null;
        }
        $visibles = $this->campaign()->visibleCampaigns();
        if (count($visibles) > 1) {
            $out['grupo'] = self::enLista($filtros['grupo'] ?? null, array_flip(array_column($visibles, 'id')));
        }

        return array_filter($out, fn ($v) => $v !== null && $v !== []);
    }

    // Lider query with the user's scope and the (normalized) filters. Global scope = visible grupos políticos.
    private function consulta(array $f, string $busqueda, ?string $alcance = null): Builder
    {
        $q = Lider::query();
        $arm = $this->alcance($f, $alcance);
        // With an alcance arm the territory, provincia and municipio filters are the «origin» arm (below).
        if (! $arm['activo']) {
            $this->scopeToTerritory($q, 'lideres.geographic_unit_id');
        }

        match ($f['estado'] ?? 'activas') {
            'inactivas' => $q->where('lideres.is_active', false),
            'todas' => null,
            default => $q->where('lideres.is_active', true),
        };
        if (empty($f['incluir_fallecidos'])) {
            $q->where('lideres.fallecido', false);
        }

        if (! $arm['activo']) {
            $this->geoOrigen($q, $f);
        }
        if ($arm['activo']) {
            $origen = fn ($w) => $this->geoOrigen($w, $f, true);
            $porAlcance = AlcancePolitico::liderIdsEn($arm['conjunto']);
            if ($arm['modo'] === AlcancePolitico::SOLO) {
                $q->whereIn('lideres.id', $porAlcance)->where(fn ($w) => $w->whereNull('lideres.geographic_unit_id')->orWhereNot($origen));
            } else {
                $q->where(fn ($w) => $w->where($origen)->orWhereIn('lideres.id', $porAlcance));
            }
        } elseif ($arm['modo'] === AlcancePolitico::SOLO) {
            // Nobody has alcance where this list looks: there is nothing «only by alcance».
            $q->whereRaw('1 = 0');
        }
        if (isset($f['comuna'])) {
            // «Sin comuna» of a municipio: its fichas without comuna. "O" with the comunas chosen next to it.
            $sin = array_values(array_filter($f['comuna'], fn ($v) => str_starts_with($v, self::SIN_COMUNA)));
            $ids = array_values(array_diff($f['comuna'], $sin));
            $municipiosSin = array_map(fn ($v) => substr($v, strlen(self::SIN_COMUNA)), $sin);
            $q->where(function ($w) use ($ids, $municipiosSin) {
                if ($ids) {
                    $w->orWhereIn('lideres.comuna_id', $ids);
                }
                if ($municipiosSin) {
                    $w->orWhere(fn ($n) => $n->whereNull('lideres.comuna_id')->whereIn('lideres.geographic_unit_id', $municipiosSin));
                }
            });
        }
        if (isset($f['barrio'])) {
            $q->whereIn('lideres.barrio', $f['barrio']);
        }
        if (isset($f['zona'])) {
            $q->whereIn('lideres.zona', $f['zona']);
        }
        if (isset($f['tipo'])) {
            $tipos = $f['tipo'];
            // Without view.eventos an attendee's ficha is shown as a Líder (EventScope::visibleTipo): it is filtered as one.
            if (in_array('directorio', $tipos, true) && ! EventScope::canSeeAttendees($this->user())) {
                $tipos[] = ApproveAttendees::TIPO;
            }
            $q->whereIn('lideres.tipo', $tipos);
        }
        if (isset($f['marcas'])) {
            $q->where(function ($w) use ($f) {
                foreach ($f['marcas'] as $marca) {
                    if ($marca === EsLider::CAMPO) {
                        [$sql, $bindings] = EsLider::sql();
                        $w->orWhereRaw($sql, $bindings);
                    } else {
                        $w->orWhere("lideres.{$marca}", true);
                    }
                }
            });
        }
        if (isset($f['nivel_confianza'])) {
            $q->whereIn('lideres.nivel_confianza', $f['nivel_confianza']);
        }
        if (isset($f['partido'])) {
            $q->whereIn('lideres.partido', $f['partido']);
        }
        if (isset($f['referente'])) {
            $referentes = $this->referentesVisibles($f['referente']) ?? [['cedula' => '', 'campaign_id' => '00000000-0000-0000-0000-000000000000']];
            $q->where(function ($w) use ($referentes) {
                foreach ($referentes as $ref) {
                    $w->orWhere(fn ($x) => $x->where('lideres.referente_documento', $ref['cedula'])->where('lideres.campaign_id', $ref['campaign_id']));
                }
            });
        }
        if (isset($f['tiene_referidos'])) {
            $q->whereExists(fn ($r) => $this->referidosDe($r->from('lideres as r')->selectRaw('1')));
        }
        if (isset($f['referidos'])) {
            $this->filtrarPorReferidos($q, $f['referidos']);
        }
        if (isset($f['edad'])) {
            $hoy = CarbonImmutable::now('America/Bogota')->startOfDay();
            $q->whereNotNull('lideres.fecha_nacimiento');
            if ($f['edad']['desde'] !== null) {
                $q->where('lideres.fecha_nacimiento', '<=', $hoy->subYears($f['edad']['desde'])->toDateString());
            }
            if ($f['edad']['hasta'] !== null) {
                $q->where('lideres.fecha_nacimiento', '>', $hoy->subYears($f['edad']['hasta'] + 1)->toDateString());
            }
        }
        foreach (['genero', 'profesion', 'escolaridad', 'estado_civil'] as $campo) {
            if (isset($f[$campo])) {
                $q->whereIn("lideres.{$campo}", $f[$campo]);
            }
        }
        if (isset($f['autoriza'])) {
            $q->where('lideres.autoriza_datos', $f['autoriza'] === 'si');
        }
        if (isset($f['por_completar'])) {
            // Each value with the very same clause as the Votantes filter, joined with O.
            $q->where(function ($w) use ($f) {
                foreach ($f['por_completar'] as $valor) {
                    $w->orWhere(fn ($x) => MigracionFlags::applyFilters($x, $valor === 'diferencias' ? ['diferencias' => true] : ['por_completar' => $valor]));
                }
            });
        }
        if (isset($f['nombre_con_numeros'])) {
            // The very same clause as the Votantes filter.
            NombreFicha::whereConNumeros($q, 'lideres.nombre');
        }
        if (isset($f['origen'])) {
            $q->where(function ($w) use ($f) {
                foreach ($f['origen'] as $origen) {
                    match ($origen) {
                        'electo' => $w->orWhere('lideres.origen', 'electo'),
                        'evento' => $w->orWhere('lideres.tipo', ApproveAttendees::TIPO),
                        default => $w->orWhere(fn ($x) => $x->where(fn ($o) => $o->whereNull('lideres.origen')->orWhere('lideres.origen', '!=', 'electo'))
                            ->when(EventScope::canSeeAttendees($this->user()), fn ($t) => $t->where('lideres.tipo', '!=', ApproveAttendees::TIPO))),
                    };
                }
            });
        }
        if (isset($f['evento'])) {
            $q->whereExists(fn ($e) => app(EventScope::class)->attendanceOf($e, 'lideres.id')->whereIn('ea.event_id', $f['evento']));
        }
        if (isset($f['eventos_min'])) {
            if ($f['eventos_min'] === 1) {
                $q->whereExists(fn ($e) => app(EventScope::class)->attendanceOf($e, 'lideres.id'));
            } else {
                $q->whereIn('lideres.id', app(EventScope::class)->scopeEvents(DB::table('event_attendees as ea')
                    ->join('events as ev', 'ev.id', '=', 'ea.event_id')
                    ->whereNotNull('ea.lider_id')
                    ->groupBy('ea.lider_id')
                    ->havingRaw('count(distinct ea.event_id) >= ?', [$f['eventos_min']])
                    ->select('ea.lider_id')));
            }
        }
        if (isset($f['grupo'])) {
            $q->whereIn('lideres.campaign_id', $f['grupo']);
        }

        if ($busqueda !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $busqueda);
            // The cédula is personal data: only searched with export.datos_personales.
            $user = $this->user();
            $porCedula = $user !== null && ReporteService::puedeDatosPersonales($user);
            $q->where(fn ($w) => self::contiene($w, 'lideres.nombre', $busqueda)
                ->when($porCedula, fn ($x) => $x->orWhere('lideres.cedula', 'like', "%{$escaped}%")));
        }

        return $q;
    }

    // The origin of the fichas: the user's territory, the provincia and the municipio chosen. $conTerritorio = false
    // when the territory was already applied (it is the first condition of every list).
    private function geoOrigen($q, array $f, bool $conTerritorio = false): void
    {
        if ($conTerritorio) {
            $this->scopeToTerritory($q, 'lideres.geographic_unit_id');
        }
        if (isset($f['provincia'])) {
            $ids = array_keys(array_filter($this->municipiosVisibles(), fn ($m) => in_array($m['provincia_valor'], $f['provincia'], true)));
            $q->whereIn('lideres.geographic_unit_id', $ids ?: ['00000000-0000-0000-0000-000000000000']);
        }
        if (isset($f['municipio'])) {
            $q->whereIn('lideres.geographic_unit_id', $f['municipio']);
        }
    }

    // The alcance político of a list: [modo, conjunto (municipios the list is restricted to), activo]. «activo» only
    // when somebody has alcance there; a comuna belongs to the origin, so with a comuna filter there is none.
    private function alcance(array $f, ?string $forzado = null): array
    {
        $modo = $forzado ?? ($f['alcance'] ?? AlcancePolitico::ORIGEN);
        $conjunto = null;
        if ($modo !== AlcancePolitico::ORIGEN && ! isset($f['comuna'])) {
            $porProvincia = isset($f['provincia'])
                ? array_keys(array_filter($this->municipiosVisibles(), fn ($m) => in_array($m['provincia_valor'], $f['provincia'], true)))
                : null;
            $buscados = isset($f['municipio'])
                ? ($porProvincia === null ? $f['municipio'] : array_values(array_intersect($f['municipio'], $porProvincia)))
                : $porProvincia;
            $conjunto = AlcancePolitico::conjunto($buscados, $this->allowedGeoIds());
        }

        return ['modo' => $modo, 'conjunto' => $conjunto, 'activo' => $conjunto !== null && $conjunto !== [] && AlcancePolitico::hayEn($conjunto)];
    }

    // How many people each referente brought: ONE aggregation (campaign, cédula of the referente) -> n. The column
    // «Personas que ha traído», the order «Más personas referidas» and the filter «Cantidad de personas referidas» all
    // read this very query: active referidos (deceased ones count), in the user's territory, of the same grupo político.
    private function referidosPorReferente(): QueryBuilder
    {
        return $this->scopeToTerritory(DB::table('lideres as r'), 'r.geographic_unit_id')
            ->where('r.is_active', true)->whereNotNull('r.referente_documento')->where('r.referente_documento', '!=', '')
            ->groupBy('r.campaign_id', 'r.referente_documento')
            ->select('r.campaign_id', 'r.referente_documento', DB::raw('count(*) as n'));
    }

    // «desde» = minimum, «hasta» = maximum of referidos (either may be missing). Who has none counts 0, so «hasta 0» is
    // «sin referidos». An inner join when a minimum above 0 is asked (nobody without referidos can pass).
    private function filtrarPorReferidos($q, array $rango): void
    {
        $desde = $rango['desde'];
        $hasta = $rango['hasta'];
        $alias = 'rfc';
        $on = fn ($j) => $j->on("{$alias}.campaign_id", '=', 'lideres.campaign_id')->on("{$alias}.referente_documento", '=', 'lideres.cedula');
        $desde !== null ? $q->joinSub($this->referidosPorReferente(), $alias, $on) : $q->leftJoinSub($this->referidosPorReferente(), $alias, $on);
        $q->select('lideres.*');
        if ($desde !== null) {
            $q->where("{$alias}.n", '>=', $desde);
        }
        if ($hasta !== null) {
            $q->whereRaw("coalesce({$alias}.n, 0) <= ?", [$hasta]);
        }
    }

    // Who a ficha brought: active, same grupo político, inside the user's territory (as Votantes counts them).
    private function referidosDe($query)
    {
        $this->scopeToTerritory($query, 'r.geographic_unit_id');

        return $query->whereColumn('r.referente_documento', 'lideres.cedula')
            ->whereColumn('r.campaign_id', 'lideres.campaign_id')
            ->whereNotNull('r.referente_documento')
            ->where('r.referente_documento', '!=', '')
            ->where('r.is_active', true);
    }

    public function contar(ReportSpec $spec, User $user): int
    {
        return $this->consulta($spec->filtros, $spec->busqueda)->toBase()->count();
    }

    // ---------------------------------------------------------------- Excel with referidos
    //
    // «Incluir referidos» (docs/reportes.md): every referente comes out highlighted with the people it brought below it.
    // The file is a sequence of BLOCKS in depth-first order; block(R) = the row of R (highlighted) + ALL the rows of
    // the referidos of R. Right after the block of X come, in the order they appear in X's block, the blocks of each
    // referido of X that has referidos of its own, and recursively theirs. X(50: Y with 20, Z with 5) comes out as
    // [X]+50, [Y]+20, [Z]+5. A person can therefore be in the file more than once (as a row in its referente's block and
    // as the head of its own block): that is intended, so no group is ever mixed with another.
    // The rules, one place:
    //  - P is the list (the filters and the search of the spec, the user's territory and grupos). C are the candidates
    //    for referidos: the SAME query as the list (consulta(), so grupo político, territory, active, not deceased and
    //    every other filter apply to them too) without the filters that describe the referente and not the referido:
    //    the search text, «tiene referidos» and «cantidad». Nothing about autoriza_datos is added.
    //  - The referente of a ficha of C is the ficha of C with cedula = its referente_documento in the same campaign
    //    (the smallest id if several share it). A ficha that names itself has no referente. Each ficha has one referente,
    //    so the relations are a forest (plus cycles).
    //  - ROOTS = fichas of P whose referente is not in P (or that have none), in the order of the spec. A referente that
    //    is itself a referido of a ficha of P no longer comes out as a loose row: it is in its referente's block and its
    //    own block follows. The search, «tiene referidos» and «cantidad» describe the roots only: a sub-block exists
    //    whatever the number of referidos of its head (it only needs one).
    //  - CYCLES (A <-> B, A -> B -> C -> A): a block is not expanded for a ficha that is already on the current path
    //    (its row does come out inside its referente's block, so no row is lost), and a cycle made only of fichas of P,
    //    which would have no root, is opened by the one with the smallest id acting as root.
    //  - DEPTH: the walk is iterative (an explicit stack, no recursion), so a chain of any depth costs memory in
    //    proportion to the people that have referidos, not stack: there is no depth cap and so nothing is left out. The
    //    only repetition is the one described (a person is repeated once per block of its referente that is expanded).
    //  - PARTS: the tope limits the rows of a file. A part is filled with COMPLETE blocks in order; a block is only cut
    //    when it alone exceeds the tope: then each file has its head (repeated) and up to tope - 1 of its referidos.
    //    Blocks of one tree can fall in different parts (each carries its own highlighted head). The plan counts exactly
    //    the rows filas() delivers (repeated rows included).
    //
    // Cost: everything is materialized ONCE per request in four temporary tables with uuid columns (the ficha's own
    // type, so its primary key is used; never a CAST on lideres.id) and indexes:
    //   {t}    (hid, pid, pp)     edges: ficha -> its referente (pp = the referente is in P);
    //   {t}_o  (ord, id, n)       the roots in the order of the spec, n = rows of their block;
    //   {t}_s  (rord, seq, id, n) the sub-blocks of each root, in depth-first order (walked ONCE in PHP over the few
    //                             fichas that have referidos: ~8.000 in production, so a few MB);
    //   {t}_k  (ord, id, n)       every block of the file in order (roots + sub-blocks), ord = 1, 2, 3...
    // The plan is ONE pass over {t}_k; a part is the range of `ord` the plan gives it (no OFFSET per block) and the
    // referidos are read by range of blocks / keyset (id > last): no time grows with the number of the part.

    // Smallest tope the cut can work with (one head + one referido).
    private const TOPE_MINIMO_REFERIDOS = 2;

    // Rows read together when several small blocks are read at once; and the chunk of a big block.
    private const HIJOS_POR_LOTE = 2000;

    // Rows of a sub-block inserted at once.
    private const SUBBLOQUES_POR_INSERT = 500;

    // The columns the blocks need of a ficha of P or C.
    private const COLUMNAS_GRUPO = ['lideres.id', 'lideres.campaign_id', 'lideres.cedula', 'lideres.referente_documento'];

    private const TABLAS_REFERIDOS = ['k', 's', 'o', 'g'];

    // Tables of the request's plan kept for the download that follows it (see planExcelReferidos).
    private ?array $referidosListos = null;

    // The plan: ['total' => rows of all the files, 'principales' => roots, 'bloques' => blocks (heads) of the file,
    // 'referidos' => rows of referidos (every row that is not the head of a block; a head repeated because its block
    // was cut is not one), 'partes' => [['desde' (index of the first block), 'referentes' (blocks of the part),
    // 'filas', 'hijos_desde']]]. $conservar: the download keeps the tables for filas() instead of building them twice.
    public function planExcelReferidos(ReportSpec $spec, User $user, int $tope, bool $conservar = false): array
    {
        $tope = max(self::TOPE_MINIMO_REFERIDOS, $tope);
        $this->liberarReferidos();
        $tablas = $this->prepararReferidos($spec, $user);
        try {
            $partes = [];
            $actual = ['desde' => 0, 'referentes' => 0, 'filas' => 0, 'hijos_desde' => 0];
            $bloques = 0;
            $filasBloques = 0;
            $cerrar = function () use (&$partes, &$actual) {
                if ($actual['filas'] > 0) {
                    $partes[] = $actual;
                }
                $actual = ['desde' => 0, 'referentes' => 0, 'filas' => 0, 'hijos_desde' => 0];
            };

            foreach (DB::table($tablas['k'])->orderBy('ord')->select('n')->cursor() as $fila) {
                $i = $bloques++;
                $grupo = (int) $fila->n;
                $filasBloques += $grupo;
                if ($grupo > $tope) {
                    $cerrar();
                    $porParte = $tope - 1;
                    $hijos = $grupo - 1;
                    for ($k = 0; $hijos - $k > $porParte; $k += $porParte) {
                        $partes[] = ['desde' => $i, 'referentes' => 1, 'filas' => $tope, 'hijos_desde' => $k];
                    }
                    $actual = ['desde' => $i, 'referentes' => 1, 'filas' => 1 + $hijos - $k, 'hijos_desde' => $k];

                    continue;
                }
                if ($actual['filas'] > 0 && $tope < $actual['filas'] + $grupo) {
                    $cerrar();
                }
                if ($actual['filas'] === 0) {
                    $actual['desde'] = $i;
                }
                $actual['referentes']++;
                $actual['filas'] += $grupo;
            }
            $cerrar();
            $principales = (int) DB::table($tablas['o'])->count();
        } catch (\Throwable $e) {
            $this->soltarReferidos($tablas);

            throw $e;
        }

        if ($conservar) {
            $this->referidosListos = $tablas + ['clave' => $this->claveReferidos($spec, $user)];
        } else {
            $this->soltarReferidos($tablas);
        }

        if ($partes === []) {
            $partes = [['desde' => 0, 'referentes' => 0, 'filas' => 0, 'hijos_desde' => 0]];
        }

        return [
            'total' => array_sum(array_column($partes, 'filas')),
            'principales' => $principales,
            'bloques' => $bloques,
            'referidos' => $filasBloques - $bloques,
            'partes' => $partes,
        ];
    }

    // Drops the tables a plan kept that no download used (a refused part, a failed quota).
    public function liberarReferidos(): void
    {
        if ($this->referidosListos !== null) {
            $this->soltarReferidos($this->referidosListos);
            $this->referidosListos = null;
        }
    }

    private function claveReferidos(ReportSpec $spec, User $user): string
    {
        return md5(json_encode($spec->toArray()).'|'.$user->getKey());
    }

    // The tables of this spec: the ones the plan kept, or new ones.
    private function tomarReferidos(ReportSpec $spec, User $user): array
    {
        $kept = $this->referidosListos;
        $this->referidosListos = null;
        if ($kept !== null && $kept['clave'] === $this->claveReferidos($spec, $user)) {
            return array_intersect_key($kept, array_flip(self::TABLAS_REFERIDOS));
        }
        if ($kept !== null) {
            $this->soltarReferidos($kept);
        }

        return $this->prepararReferidos($spec, $user);
    }

    // Builds the temporary tables (see the rules above): ['g' => edges, 'o' => roots, 's' => sub-blocks, 'k' => blocks].
    private function prepararReferidos(ReportSpec $spec, User $user): array
    {
        $pg = self::esPg();
        $g = 'tmp_ref_'.bin2hex(random_bytes(6));
        $tablas = ['g' => $g, 'o' => $g.'_o', 's' => $g.'_s', 'k' => $g.'_k'];
        $lista = $this->consulta($spec->filtros, $spec->busqueda)->toBase()->select(self::COLUMNAS_GRUPO);
        $candidatas = $this->consulta(array_diff_key($spec->filtros, ['tiene_referidos' => true, 'referidos' => true]), '')->toBase()->select(self::COLUMNAS_GRUPO);
        // uuid in Postgres (no min(uuid) there: through text); the plain text column in SQLite.
        $menor = $pg ? 'CAST(MIN(CAST(r.id AS VARCHAR(36))) AS uuid)' : 'MIN(r.id)';
        $uuid = $pg ? 'uuid' : 'VARCHAR(36)';

        $sql = "WITH lp AS ({$lista->toSql()}), cx AS ({$candidatas->toSql()}),
            par AS (SELECT r.campaign_id, r.cedula, {$menor} AS pid FROM cx r
                WHERE r.cedula IS NOT NULL AND r.cedula <> '' GROUP BY r.campaign_id, r.cedula)
            SELECT x.id, par.pid, CASE WHEN lq.id IS NULL THEN 0 ELSE 1 END
            FROM cx x JOIN par ON par.campaign_id = x.campaign_id AND par.cedula = x.referente_documento AND par.pid <> x.id
            LEFT JOIN lp lq ON lq.id = par.pid";

        $db = DB::connection();
        try {
            $db->statement("CREATE TEMPORARY TABLE {$g} (hid {$uuid} NOT NULL, pid {$uuid} NOT NULL, pp INTEGER NOT NULL)");
            $db->insert("INSERT INTO {$g} (hid, pid, pp) {$sql}", [...$lista->getBindings(), ...$candidatas->getBindings()]);
            $db->statement("CREATE INDEX {$g}_pid ON {$g} (pid, hid)");
            $db->statement("CREATE INDEX {$g}_hid ON {$g} (hid)");
            if ($pg) {
                $db->statement("ANALYZE {$g}");
            }

            // The fichas with referidos (a few thousands): the edges between them and how many referidos each has.
            $conHijos = DB::table("{$g} as e")->join(DB::raw("(SELECT pid, count(*) AS n FROM {$g} GROUP BY pid) k"), 'k.pid', '=', 'e.hid')
                ->orderBy('e.pid')->orderBy('e.hid')->select('e.pid', 'e.hid', 'e.pp', 'k.n')->get();
            $this->abrirCiclos($g, $conHijos);

            // The roots in the order of the spec, numbered by the order they are inserted in.
            $o = $tablas['o'];
            $db->statement($pg
                ? "CREATE TEMPORARY TABLE {$o} (ord BIGSERIAL PRIMARY KEY, id uuid NOT NULL, n INTEGER NOT NULL)"
                : "CREATE TEMPORARY TABLE {$o} (ord INTEGER PRIMARY KEY AUTOINCREMENT, id VARCHAR(36) NOT NULL, n INTEGER NOT NULL)");
            $principales = $this->principalesQuery($spec->conColumnas([]), $user, $g);
            $db->insert("INSERT INTO {$o} (id, n) SELECT t.id, t.n FROM ({$principales->toSql()}) t", $principales->getBindings());

            // The sub-blocks of every root that has referidos, walked once, and then every block in order.
            $s = $tablas['s'];
            $db->statement("CREATE TEMPORARY TABLE {$s} (rord BIGINT NOT NULL, seq INTEGER NOT NULL, id {$uuid} NOT NULL, n INTEGER NOT NULL)");
            $this->recorrerBloques($o, $s, $conHijos);
            unset($conHijos);

            $k = $tablas['k'];
            $db->statement("CREATE TEMPORARY TABLE {$k} (ord BIGINT PRIMARY KEY, id {$uuid} NOT NULL, n INTEGER NOT NULL)");
            $db->statement("INSERT INTO {$k} (ord, id, n) SELECT ROW_NUMBER() OVER (ORDER BY u.a, u.b), u.id, u.n
                FROM (SELECT ord AS a, 0 AS b, id, n FROM {$o} UNION ALL SELECT rord, seq, id, n FROM {$s}) u");
            if ($pg) {
                $db->statement("ANALYZE {$k}");
            }
        } catch (\Throwable $e) {
            $this->soltarReferidos($tablas);

            throw $e;
        }

        return $tablas;
    }

    // A cycle made only of fichas of P (every one has its referente in P) has no root: the one with the smallest id
    // gets its edge marked as «referente outside P», so it is a root. Walks the functional graph (ficha -> referente)
    // once, over the fichas that have referidos (every member of a cycle has one: the next one of the cycle).
    private function abrirCiclos(string $g, $conHijos): void
    {
        $padre = [];
        foreach ($conHijos as $e) {
            if ((int) $e->pp === 1) {
                $padre[$e->hid] = $e->pid;
            }
        }
        $estado = [];
        $rompen = [];
        foreach (array_keys($padre) as $inicio) {
            if (isset($estado[$inicio])) {
                continue;
            }
            $ruta = [];
            $x = $inicio;
            while ($x !== null && ! isset($estado[$x])) {
                $estado[$x] = 1;
                $ruta[] = $x;
                $x = $padre[$x] ?? null;
            }
            if ($x !== null && $estado[$x] === 1) {
                $miembros = array_slice($ruta, (int) array_search($x, $ruta, true));
                $menor = $miembros[0];
                foreach ($miembros as $m) {
                    if (strcmp($m, $menor) < 0) {
                        $menor = $m;
                    }
                }
                $rompen[] = $menor;
            }
            foreach ($ruta as $r) {
                $estado[$r] = 2;
            }
        }
        foreach (array_chunk($rompen, 500) as $ids) {
            DB::table($g)->whereIn('hid', $ids)->update(['pp' => 0]);
        }
    }

    // Depth-first walk (iterative) of the fichas that have referidos below each root that has some. For each root it
    // writes its sub-blocks in order: (rord, seq, id, n) where n = rows of the block. Only the referidos that have
    // referidos of their own are needed here: the leaf ones are read from the table when the file is written.
    private function recorrerBloques(string $o, string $s, $conHijos): void
    {
        $hijos = [];
        foreach ($conHijos as $e) {
            $hijos[$e->pid][] = [$e->hid, 1 + (int) $e->n];
        }
        if ($hijos === []) {
            return;
        }

        $lote = [];
        $volcar = function () use (&$lote, $s) {
            if ($lote !== []) {
                DB::table($s)->insert($lote);
                $lote = [];
            }
        };
        foreach (DB::table($o)->where('n', '>', 1)->orderBy('ord')->select('ord', 'id')->cursor() as $raiz) {
            if (! isset($hijos[$raiz->id])) {
                continue;
            }
            $seq = 0;
            $ruta = [$raiz->id => true];
            $pila = [[$raiz->id, 0]];
            while ($pila) {
                $cima = count($pila) - 1;
                [$nodo, $i] = $pila[$cima];
                if (! isset($hijos[$nodo][$i])) {
                    unset($ruta[$nodo]);
                    array_pop($pila);

                    continue;
                }
                $pila[$cima][1]++;
                [$hijo, $filas] = $hijos[$nodo][$i];
                if (isset($ruta[$hijo])) {
                    continue;
                }
                $lote[] = ['rord' => $raiz->ord, 'seq' => ++$seq, 'id' => $hijo, 'n' => $filas];
                if (count($lote) >= self::SUBBLOQUES_POR_INSERT) {
                    $volcar();
                }
                $ruta[$hijo] = true;
                $pila[] = [$hijo, 0];
            }
        }
        $volcar();
    }

    private function soltarReferidos(array $tablas): void
    {
        foreach (self::TABLAS_REFERIDOS as $k) {
            if (isset($tablas[$k])) {
                DB::connection()->statement("DROP TABLE IF EXISTS {$tablas[$k]}");
            }
        }
    }

    // The roots (ficha of P whose referente is not in P) in the order of the spec, each with `n` = rows of its block
    // (itself + its referidos).
    private function principalesQuery(ReportSpec $spec, User $user, string $grupos)
    {
        $n = DB::table($grupos)->selectRaw('pid, count(*) as n')->groupBy('pid');

        return $this->filasQuery($spec, $user)
            ->whereNotExists(fn ($e) => $e->from("{$grupos} as pe")->selectRaw('1')->whereColumn('pe.hid', 'lideres.id')->where('pe.pp', 1))
            ->leftJoinSub($n, 'k', fn ($j) => $j->on('k.pid', '=', 'lideres.id'))
            ->addSelect(DB::raw('1 + coalesce(k.n, 0) as n'));
    }

    // The referidos (the fichas whose referente is in the edges table), by referente and then by id.
    private function hijosQuery(ReportSpec $spec, User $user, string $grupos)
    {
        $base = Lider::query()->join("{$grupos} as e", 'e.hid', '=', 'lideres.id');

        return $this->filasSobre($base, $spec, $user)->reorder()->orderBy('e.pid')->orderBy('lideres.id');
    }

    // Rows of the referidos of ONE referente: from the $salto-th, at most $tomar, in chunks by keyset (id).
    private function hijosDe(ReportSpec $spec, User $user, string $grupos, string $padre, int $salto, int $tomar): iterable
    {
        $desde = null;
        if ($salto > 0) {
            $desde = DB::table($grupos)->where('pid', $padre)->orderBy('hid')->offset($salto)->limit(1)->value('hid');
            if ($desde === null) {
                return;
            }
        }
        $query = $this->hijosQuery($spec, $user, $grupos)->where('e.pid', $padre);
        $ultimo = null;
        while ($tomar > 0) {
            $q = clone $query;
            if ($ultimo !== null) {
                $q->where('lideres.id', '>', $ultimo);
            } elseif ($desde !== null) {
                $q->where('lideres.id', '>=', $desde);
            }
            $pedidos = min(self::HIJOS_POR_LOTE, $tomar);
            $bloque = $q->limit($pedidos)->get();
            foreach ($bloque as $row) {
                yield $row;
            }
            if ($bloque->count() < $pedidos) {
                return;
            }
            $tomar -= $bloque->count();
            $ultimo = $bloque->last()->id;
        }
    }

    // The rows of one part of the Excel with referidos: $limite blocks from the $desde-th (the first one from its
    // $hijosDesde-th referido on), at most $maxFilas rows in all, every head (highlighted) followed by its referidos.
    // Memory stays flat: blocks by range of `ord`, and the rows of the small ones read together (about HIJOS_POR_LOTE
    // rows per pair of queries).
    private function filasConReferidos(ReportSpec $spec, User $user, int $limite, int $desde, int $hijosDesde, ?int $maxFilas): iterable
    {
        $maxFilas ??= PHP_INT_MAX;
        $tablas = $this->tomarReferidos($spec, $user);
        $grupos = $tablas['g'];
        $bloquesT = $tablas['k'];
        try {
            $emitidas = 0;
            $despues = $desde;
            $hasta = $desde + $limite;
            $primero = true;
            $lote = [];
            $enLote = 0;

            // The small blocks waiting (consecutive in `ord`): heads and referidos in two queries, then in order.
            $vaciar = function () use (&$lote, &$enLote, $spec, $user, $grupos, $bloquesT) {
                if ($lote === []) {
                    return [];
                }
                $rango = [$lote[0]->ord, $lote[count($lote) - 1]->ord];
                $conHijos = $enLote > count($lote);
                $cabezas = $this->filasSobre(Lider::query()->join("{$bloquesT} as b", 'b.id', '=', 'lideres.id'), $spec, $user)
                    ->addSelect('b.ord as bloque_ord')->whereBetween('b.ord', $rango)->reorder()->orderBy('b.ord')->get();
                $hijos = [];
                if ($conHijos) {
                    $base = Lider::query()->join("{$grupos} as e", 'e.hid', '=', 'lideres.id')->join("{$bloquesT} as b", 'b.id', '=', 'e.pid');
                    foreach ($this->filasSobre($base, $spec, $user)->addSelect('b.ord as bloque_ord')->whereBetween('b.ord', $rango)
                        ->reorder()->orderBy('b.ord')->orderBy('lideres.id')->get() as $h) {
                        $hijos[$h->bloque_ord][] = $h;
                    }
                }
                $filas = [];
                foreach ($cabezas as $p) {
                    $celdas = $this->celdas($p, $spec->columnas, $user);
                    $celdas['_resaltar_referente'] = true;
                    $filas[] = $celdas;
                    foreach ($hijos[$p->bloque_ord] ?? [] as $h) {
                        $filas[] = $this->celdas($h, $spec->columnas, $user);
                    }
                }
                $lote = [];
                $enLote = 0;

                return $filas;
            };

            while ($despues < $hasta && $emitidas < $maxFilas) {
                $bloques = DB::table($bloquesT)->where('ord', '>', $despues)->where('ord', '<=', $hasta)
                    ->orderBy('ord')->limit(self::BLOQUE)->select('ord', 'id', 'n')->get();
                if ($bloques->isEmpty()) {
                    break;
                }
                $despues = (int) $bloques->last()->ord;

                foreach ($bloques as $b) {
                    $salto = $primero ? $hijosDesde : 0;
                    $primero = false;
                    $hijos = (int) $b->n - 1;
                    $reservadas = $emitidas + $enLote;
                    $individual = $salto > 0 || $hijos > self::HIJOS_POR_LOTE / 4 || $reservadas + $hijos + 1 > $maxFilas;

                    if (! $individual) {
                        $lote[] = $b;
                        $enLote += $hijos + 1;
                        if ($enLote >= self::HIJOS_POR_LOTE) {
                            foreach ($vaciar() as $fila) {
                                yield $fila;
                                $emitidas++;
                            }
                        }

                        continue;
                    }

                    foreach ($vaciar() as $fila) {
                        yield $fila;
                        $emitidas++;
                    }
                    if ($emitidas >= $maxFilas) {
                        return;
                    }
                    $cabeza = $this->filasSobre(Lider::query()->where('lideres.id', $b->id), $spec, $user)->first();
                    if ($cabeza === null) {
                        continue;
                    }
                    $celdas = $this->celdas($cabeza, $spec->columnas, $user);
                    $celdas['_resaltar_referente'] = true;
                    yield $celdas;
                    $emitidas++;
                    foreach ($this->hijosDe($spec, $user, $grupos, (string) $b->id, $salto, max(0, min($hijos - $salto, $maxFilas - $emitidas))) as $h) {
                        yield $this->celdas($h, $spec->columnas, $user);
                        $emitidas++;
                    }
                    if ($emitidas >= $maxFilas) {
                        return;
                    }
                }
            }
            foreach ($vaciar() as $fila) {
                if ($emitidas >= $maxFilas) {
                    return;
                }
                yield $fila;
                $emitidas++;
            }
        } finally {
            $this->soltarReferidos($tablas);
        }
    }

    // Citations the file must carry: the source of the comunas found by polling station, when the list shows the
    // comuna (or its origin) and one of its rows got it that way.
    public function atribuciones(ReportSpec $spec, User $user): array
    {
        if (! array_intersect(['comuna', 'comuna_origen'], $spec->columnas) || ! self::tieneColumna('comuna_source')) {
            return [];
        }

        return $this->consulta($spec->filtros, $spec->busqueda)->toBase()->where('lideres.comuna_source', 'puesto')->exists()
            ? [ComunaCatalog::ATRIBUCION_PUESTOS] : [];
    }

    public function porMunicipio(ReportSpec $spec, User $user, int $primeros): array
    {
        $nombre = 'coalesce(gm.canonical_name, lideres.municipio)';
        // By origin, whatever the alcance: the fichas that show by alcance are told apart in por_alcance.
        $grupos = $this->consulta($spec->filtros, $spec->busqueda, AlcancePolitico::ORIGEN)->toBase()
            ->leftJoin('geographic_units as gm', 'gm.id', '=', 'lideres.geographic_unit_id')
            ->selectRaw("{$nombre} as nombre, count(*) as total")
            ->groupBy(DB::raw($nombre))
            ->orderByDesc('total')->orderBy('nombre')
            ->limit($primeros)
            ->get();

        $municipios = $grupos->map(fn ($g) => ['nombre' => self::texto($g->nombre) ?? 'Sin municipio', 'total' => (int) $g->total])->all();

        $porOrigen = $this->consulta($spec->filtros, $spec->busqueda, AlcancePolitico::ORIGEN)->toBase()->count();
        $porAlcance = isset($spec->filtros['alcance']) ? $this->consulta($spec->filtros, $spec->busqueda, AlcancePolitico::SOLO)->toBase()->count() : 0;

        return ['municipios' => $municipios, 'otros' => max(0, $porOrigen - array_sum(array_column($municipios, 'total')))]
            + ($porAlcance > 0 ? ['por_alcance' => $porAlcance] : []);
    }

    // ---------------------------------------------------------------- rows

    public function pagina(ReportSpec $spec, User $user, int $pagina, int $porPagina): array
    {
        $own = $this->campaign()->ownId();
        $puedeEscribir = in_array($user->role?->code, EnsureCanWrite::WRITE_ROLES, true) && $user->hasPermission('write.data');

        return $this->filasQuery($spec, $user)
            ->offset(($pagina - 1) * $porPagina)
            ->limit($porPagina)
            ->get()
            ->map(function ($row) use ($puedeEscribir, $own, $spec, $user) {
                // A subgrupo's ficha is read-only (ScopesTerritory::authorizeCampaign), and so is any ficha without write rights.
                $editable = $puedeEscribir && ($own === null || $row->campaign_id === $own);

                return [
                    'id' => $row->id,
                    'editable' => $editable,
                    'accion' => ['tipo' => 'ficha', 'id' => $row->id, 'editable' => $editable],
                    'celdas' => $this->celdas($row, $spec->columnas, $user),
                ];
            })->all();
    }

    // $incluirReferidos (Excel only): $limite referentes from the $desde-th, each with its referidos (see
    // planExcelReferidos); $hijosDesde and $maxFilas are the cut of a group bigger than the tope.
    public function filas(ReportSpec $spec, User $user, int $limite, int $desde = 0, bool $incluirReferidos = false, int $hijosDesde = 0, ?int $maxFilas = null): iterable
    {
        if ($incluirReferidos) {
            yield from $this->filasConReferidos($spec, $user, $limite, $desde, $hijosDesde, $maxFilas);

            return;
        }

        $query = $this->filasQuery($spec, $user);
        $hasta = $desde + $limite;
        for ($offset = $desde; $offset < $hasta; $offset += self::BLOQUE) {
            $bloque = (clone $query)->offset($offset)->limit(min(self::BLOQUE, $hasta - $offset))->get();
            foreach ($bloque as $row) {
                yield $this->celdas($row, $spec->columnas, $user);
            }
            if ($bloque->count() < self::BLOQUE) {
                return;
            }
        }
    }

    private function filasQuery(ReportSpec $spec, User $user)
    {
        return $this->filasSobre($this->consulta($spec->filtros, $spec->busqueda), $spec, $user);
    }

    // The rows of a list: $base says WHICH fichas (the list itself, or the referidos of the Excel with referidos),
    // the spec says what to read of each and in what order.
    private function filasSobre(Builder $base, ReportSpec $spec, User $user)
    {
        $q = $base->toBase();
        $cols = array_flip($spec->columnas);
        $select = ['lideres.id', 'lideres.campaign_id', 'lideres.nombre'];

        $directas = [
            'tipo_documento' => ['tipo_documento'], 'cedula' => ['cedula'], 'fecha_expedicion' => ['fecha_expedicion_doc'],
            'telefono' => ['telefono'], 'email' => ['email'], 'direccion' => ['direccion'], 'redes' => ['facebook', 'twitter', 'instagram'],
            'barrio' => ['barrio'], 'zona' => ['zona'],
            'puesto_votacion' => ['puesto_votacion'], 'mesa_votacion' => ['mesa_votacion'], 'municipio_votacion' => ['municipio_votacion'],
            'genero' => ['genero'], 'edad' => ['fecha_nacimiento'], 'fecha_nacimiento' => ['fecha_nacimiento'], 'profesion' => ['profesion'],
            'escolaridad' => ['escolaridad'], 'estado_civil' => ['estado_civil'], 'tipo' => ['tipo'], 'cargo' => ['cargo'],
            'partido' => ['partido'], 'nivel_confianza' => ['nivel_confianza'], 'marcas' => array_keys(self::MARCAS), 'votos' => ['votos'],
            'referente' => ['referente_nombre', 'referente_apellido', 'referente_documento'], 'referente_documento' => ['referente_documento'],
            'autoriza_datos' => ['autoriza_datos'], 'origen' => ['origen', 'tipo'], 'por_completar' => ['migracion_flags'],
            'comuna_origen' => ['comuna_source'],
            'observacion' => ['observacion'],
        ];
        foreach ($directas as $clave => $campos) {
            if (isset($cols[$clave])) {
                foreach ($campos as $campo) {
                    $select[] = "lideres.{$campo}";
                }
            }
        }
        $q->select(array_values(array_unique($select)));
        // «Es líder» in Marcas is the rule (cargo, tipo or the box), not the box alone.
        if (isset($cols['marcas']) && isset(self::marcasDisponibles()[EsLider::CAMPO])) {
            [$sql, $bindings] = EsLider::sql();
            $q->selectRaw("CASE WHEN {$sql} THEN 1 ELSE 0 END AS ".EsLider::CAMPO, $bindings);
        }

        // Municipio and provincia from the ficha's geographic unit («Giron» and «Girón» typed by hand are one municipio);
        // the stored text only when the ficha has no unit.
        if (isset($cols['municipio']) || isset($cols['provincia']) || $spec->ordenCampo === 'municipio') {
            $q->leftJoin('geographic_units as gm', 'gm.id', '=', 'lideres.geographic_unit_id')
                ->addSelect(DB::raw('coalesce(gm.canonical_name, lideres.municipio) as municipio_nombre'));
        }
        if (isset($cols['provincia'])) {
            $q->leftJoin('geographic_units as gp', fn ($j) => $j->on('gp.id', '=', 'gm.parent_id')->where('gp.type', '=', 'province'))
                ->addSelect(DB::raw('coalesce(gp.canonical_name, lideres.provincia) as provincia_nombre'));
        }
        if (isset($cols['comuna'])) {
            $q->leftJoin('geographic_units as gc', 'gc.id', '=', 'lideres.comuna_id')->addSelect('gc.canonical_name as comuna_nombre');
        }
        if (isset($cols['grupo'])) {
            $q->leftJoin('campaigns as cg', 'cg.id', '=', 'lideres.campaign_id')->addSelect('cg.name as grupo_nombre');
        }
        if (isset($cols['municipios_alcance']) && AlcancePolitico::disponible()) {
            // Only the alcance inside the territory of who asks: the rest is never named (as in the ficha).
            $permitidos = $user->allowedGeoIds();
            $q->selectSub(DB::table('lider_municipios_influencia as lm')->whereColumn('lm.lider_id', 'lideres.id')->where('lm.alcance_politico', true)
                ->when($permitidos !== null, fn ($x) => $x->whereIn('lm.geographic_unit_id', $permitidos))
                ->selectRaw(self::agregar('lm.municipio_name')), 'alcance_raw');
        }
        if (isset($cols['por_alcance']) && AlcancePolitico::disponible()) {
            $arm = $this->alcance($spec->filtros);
            $arm['activo']
                ? $q->selectRaw('CASE WHEN lideres.geographic_unit_id IN ('.implode(',', array_fill(0, count($arm['conjunto']), '?')).') THEN 0 ELSE 1 END AS por_alcance', $arm['conjunto'])
                : $q->selectRaw('0 AS por_alcance');
        }
        if (isset($cols['referente'])) {
            $q->selectSub(DB::table('lideres as rn')->select('rn.nombre')
                ->whereColumn('rn.campaign_id', 'lideres.campaign_id')->whereColumn('rn.cedula', 'lideres.referente_documento')
                ->limit(1), 'referente_ficha');
        }
        if (isset($cols['referidos']) || $spec->ordenCampo === 'referidos') {
            $q->leftJoinSub($this->referidosPorReferente(), 'rc', fn ($j) => $j->on('rc.campaign_id', '=', 'lideres.campaign_id')->on('rc.referente_documento', '=', 'lideres.cedula'))
                ->addSelect(DB::raw('coalesce(rc.n, 0) as referidos'));
        }
        if (isset($cols['contactos'])) {
            $q->selectSub(DB::table('lider_contactos as lc')->whereColumn('lc.lider_id', 'lideres.id')
                ->selectRaw(self::agregar("lc.tipo || ':' || lc.valor")), 'contactos_raw');
        }
        if (isset($cols['eventos'])) {
            $q->selectSub(app(EventScope::class)->scopeEvents(DB::table('event_attendees as ea')->join('events as ev', 'ev.id', '=', 'ea.event_id')
                ->whereColumn('ea.lider_id', 'lideres.id')->selectRaw(self::agregar('ev.nombre'))), 'eventos_raw');
        }
        if (isset($cols['ultimo_evento'])) {
            $ultimo = fn (string $campo) => app(EventScope::class)->scopeEvents(DB::table('event_attendees as ea')->join('events as ev', 'ev.id', '=', 'ea.event_id')
                ->whereColumn('ea.lider_id', 'lideres.id')->orderByDesc('ev.starts_at')->limit(1)->select($campo));
            $q->selectSub($ultimo('ev.nombre'), 'ultimo_evento_nombre')->selectSub($ultimo('ev.starts_at'), 'ultimo_evento_fecha');
        }

        $dir = $spec->ordenDir;
        match ($spec->ordenCampo) {
            'municipio' => $q->orderBy('municipio_nombre', $dir)->orderBy('lideres.nombre'),
            'barrio', 'tipo' => $q->orderByRaw("lideres.{$spec->ordenCampo} ".($dir === 'desc' ? 'desc' : 'asc').(self::esPg() ? ' nulls last' : ''))->orderBy('lideres.nombre'),
            'recientes' => $q->orderByRaw('lideres.created_at '.($dir === 'asc' ? 'asc' : 'desc').(self::esPg() ? ' nulls last' : '')),
            'referidos' => $q->orderBy('referidos', $dir === 'asc' ? 'asc' : 'desc')->orderBy('lideres.nombre'),
            default => $q->orderBy('lideres.nombre', $dir),
        };

        return $q->orderBy('lideres.id');
    }

    // The cells of one row, ready to show (labels, dd/mm/aaaa dates, "Sí"/"No"); null = no data.
    public function celdas(object $row, array $columnas, User $user): array
    {
        $out = [];
        foreach ($columnas as $col) {
            $out[$col] = match ($col) {
                'nombre' => $row->nombre,
                'fecha_expedicion' => self::fecha($row->fecha_expedicion_doc ?? null),
                'redes' => self::redes($row),
                'contactos' => $this->contactos($row->contactos_raw ?? null),
                'municipio' => $row->municipio_nombre ?? null,
                'provincia' => Provincias::display($row->provincia_nombre ?? null),
                'comuna' => $row->comuna_nombre ?? null,
                'comuna_origen' => ComunaCatalog::ORIGENES[$row->comuna_source ?? ''] ?? null,
                'zona' => self::ZONAS[$row->zona ?? ''] ?? ($row->zona ?? null),
                'genero' => Catalogo::etiqueta('genero', $row->genero ?? null),
                'edad' => self::edadDe($row->fecha_nacimiento ?? null),
                'fecha_nacimiento' => self::fecha($row->fecha_nacimiento ?? null),
                'escolaridad' => Catalogo::etiqueta('escolaridad', $row->escolaridad ?? null),
                'estado_civil' => Catalogo::etiqueta('estado_civil', $row->estado_civil ?? null),
                'tipo' => self::tipoEtiqueta(EventScope::visibleTipo($row->tipo ?? null, $user)),
                'nivel_confianza' => Catalogo::etiqueta('nivel_confianza', $row->nivel_confianza ?? null),
                'marcas' => self::marcas($row),
                'votos' => isset($row->votos) ? (int) $row->votos : null,
                'referente' => self::referente($row),
                'referidos' => (int) ($row->referidos ?? 0),
                'eventos' => self::nombres($row->eventos_raw ?? null),
                'ultimo_evento' => ($row->ultimo_evento_nombre ?? null)
                    ? $row->ultimo_evento_nombre.' ('.self::fecha(EventScope::iso($row->ultimo_evento_fecha)).')' : null,
                'autoriza_datos' => self::si($row->autoriza_datos ?? null) ? 'Sí' : 'No',
                'origen' => $this->origenEtiqueta($row, $user),
                'por_completar' => self::porCompletarDe($row->migracion_flags ?? null),
                'grupo' => $row->grupo_nombre ?? null,
                'municipios_alcance' => self::nombres($row->alcance_raw ?? null),
                'por_alcance' => self::si($row->por_alcance ?? 0) ? 'Sí' : 'No',
                default => self::texto($row->{$col} ?? null),
            };
        }

        return $out;
    }

    // ---------------------------------------------------------------- words

    public function describir(ReportSpec $spec, User $user): array
    {
        $f = $spec->filtros;
        $partes = [];
        $nombres = fn (array $valores, array $mapa) => implode(' o ', array_map(fn ($v) => $mapa[$v] ?? $v, $valores));

        if (isset($f['tipo'])) {
            $partes[] = $nombres($f['tipo'], self::TIPOS);
        }
        if (isset($f['marcas'])) {
            $partes[] = $nombres($f['marcas'], self::marcasDisponibles());
        }
        if (isset($f['provincia'])) {
            $partes[] = $nombres($f['provincia'], array_column($this->opcionesProvincia(), 'etiqueta', 'valor'));
        }
        if (isset($f['municipio'])) {
            $partes[] = $nombres($f['municipio'], array_column($this->municipiosVisibles(), 'name', 'id'));
        }
        if (isset($f['comuna'])) {
            $partes[] = $nombres($f['comuna'], array_map(fn ($c) => $c['descripcion'] ?? $c['nombre'], $this->opcionesComuna()));
        }
        if (isset($f['barrio'])) {
            $partes[] = 'Barrio '.implode(' o ', $f['barrio']);
        }
        if (isset($f['zona'])) {
            $partes[] = 'Zona '.mb_strtolower($nombres($f['zona'], self::ZONAS));
        }
        if (isset($f['nivel_confianza'])) {
            $partes[] = 'Confianza: '.$nombres($f['nivel_confianza'], Catalogo::mapa('nivel_confianza'));
        }
        if (isset($f['partido'])) {
            $partes[] = 'Partido '.implode(' o ', $f['partido']);
        }
        if (isset($f['referente'])) {
            $partes[] = 'Traídos por '.implode(' o ', array_column($this->referentesVisibles($f['referente']) ?? [], 'nombre'));
        }
        if (isset($f['tiene_referidos'])) {
            $partes[] = 'Tienen personas referidas';
        }
        if (isset($f['referidos'])) {
            ['desde' => $d, 'hasta' => $h] = $f['referidos'];
            $plural = fn (int $n) => $n === 1 ? '1 persona referida' : "{$n} personas referidas";
            $partes[] = match (true) {
                $d === null && $h === 0 => 'Sin personas referidas',
                $h === null => "{$d} o más personas referidas",
                $d === null => 'Hasta '.$plural($h),
                $d === $h => 'Exactamente '.$plural($d),
                default => "De {$d} a {$h} personas referidas",
            };
        }
        if (isset($f['edad'])) {
            $e = $f['edad'];
            $partes[] = match (true) {
                $e['hasta'] === null => "Desde {$e['desde']} años",
                $e['desde'] === null => "Hasta {$e['hasta']} años",
                default => "De {$e['desde']} a {$e['hasta']} años",
            };
        }
        if (isset($f['genero'])) {
            $partes[] = $nombres($f['genero'], Catalogo::mapa('genero'));
        }
        if (isset($f['profesion'])) {
            $partes[] = 'Profesión '.implode(' o ', $f['profesion']);
        }
        if (isset($f['escolaridad'])) {
            $partes[] = $nombres($f['escolaridad'], Catalogo::mapa('escolaridad'));
        }
        if (isset($f['estado_civil'])) {
            $partes[] = $nombres($f['estado_civil'], Catalogo::mapa('estado_civil'));
        }
        if (isset($f['autoriza'])) {
            $partes[] = $f['autoriza'] === 'si' ? 'Autorizaron sus datos' : 'No autorizaron sus datos';
        }
        if (isset($f['estado'])) {
            $partes[] = $f['estado'] === 'inactivas' ? 'Inactivas' : 'Activas e inactivas';
        }
        if (isset($f['incluir_fallecidos'])) {
            $partes[] = 'Con fallecidos';
        }
        if (isset($f['por_completar'])) {
            $partes[] = 'Por completar: '.mb_strtolower($nombres($f['por_completar'], self::porCompletar()));
        }
        if (isset($f['nombre_con_numeros'])) {
            $partes[] = 'Nombre con números';
        }
        if (isset($f['origen'])) {
            $partes[] = $nombres($f['origen'], self::ORIGENES);
        }
        if (isset($f['evento'])) {
            $partes[] = 'Asistieron a '.implode(' o ', app(EventScope::class)->events()->whereIn('ev.id', $f['evento'])->pluck('ev.nombre')->all());
        }
        if (isset($f['eventos_min'])) {
            $partes[] = $f['eventos_min'] === 1 ? 'Asistieron a eventos' : "Asistieron a {$f['eventos_min']} o más eventos";
        }
        if (isset($f['grupo'])) {
            $partes[] = $nombres($f['grupo'], array_column($this->campaign()->visibleCampaigns(), 'name', 'id'));
        }
        if (isset($f['alcance'])) {
            $partes[] = $f['alcance'] === AlcancePolitico::SOLO ? 'Solo por alcance político' : 'Incluye alcance político';
        }
        if ($spec->busqueda !== '') {
            $partes[] = self::busquedaEnPalabras($spec->busqueda);
        }

        return $partes;
    }

    // A search that looks like a document (5 or more digits) is never printed whole: file, cover and title.
    public static function busquedaEnPalabras(string $busqueda): string
    {
        $digitos = preg_replace('/\D/', '', $busqueda);
        if (strlen($digitos) >= 5) {
            return 'Búsqueda por documento terminado en '.substr($digitos, -4);
        }

        return "Búsqueda «{$busqueda}»";
    }

    // ---------------------------------------------------------------- options

    public function opciones(string $filtro, string $q, array $municipios, User $user): ?array
    {
        $q = mb_substr(trim($q), 0, 60);
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
        $visibles = $this->municipiosVisibles();
        $municipios = array_values(array_filter($municipios, fn ($m) => is_string($m) && isset($visibles[$m])));

        $distintos = function (string $campo) use ($q, $escaped, $municipios) {
            $query = $this->scopeToTerritory(Lider::query()->toBase(), 'lideres.geographic_unit_id')
                ->whereNotNull("lideres.{$campo}")->where("lideres.{$campo}", '!=', '')
                ->when($municipios, fn ($x) => $x->whereIn('lideres.geographic_unit_id', $municipios))
                ->when($escaped !== '', fn ($x) => self::contiene($x, "lideres.{$campo}", $q))
                ->distinct()->orderBy("lideres.{$campo}")->limit(self::OPCIONES_MAX);

            return $query->pluck("lideres.{$campo}")->map(fn ($v) => ['valor' => $v, 'etiqueta' => $v])->all();
        };

        return match ($filtro) {
            'barrios' => $distintos('barrio'),
            'partidos' => $distintos('partido'),
            'profesiones' => $distintos('profesion'),
            'referentes' => mb_strlen($q) < 2 ? [] : $this->scopeToTerritory(Lider::query()->toBase(), 'lideres.geographic_unit_id')
                ->whereNotNull('lideres.cedula')->where('lideres.cedula', '!=', '')->where('lideres.is_active', true)
                ->where(fn ($x) => self::contiene($x, 'lideres.nombre', $q))
                ->when($municipios, fn ($x) => $x->whereIn('lideres.geographic_unit_id', $municipios))
                ->orderBy('lideres.nombre')->orderBy('lideres.id')->limit(self::OPCIONES_MAX)
                ->get(['lideres.id', 'lideres.nombre', 'lideres.municipio'])
                ->map(fn ($r) => ['valor' => $r->id, 'etiqueta' => $r->nombre.($r->municipio ? ' · '.$r->municipio : '')])->all(),
            'eventos' => ! EventScope::canSeeAttendees($user) ? null : app(EventScope::class)->events()
                ->leftJoin('geographic_units as m', 'm.id', '=', 'ev.municipio_id')
                ->when($escaped !== '', fn ($x) => self::contiene($x, 'ev.nombre', $q))
                ->orderByDesc('ev.starts_at')->limit(self::OPCIONES_MAX)
                ->get(['ev.id', 'ev.nombre', 'ev.starts_at', 'm.canonical_name as municipio'])
                ->map(fn ($e) => ['valor' => $e->id, 'etiqueta' => $e->nombre.' · '.self::fecha(EventScope::iso($e->starts_at)).($e->municipio ? ' · '.$e->municipio : '')])->all(),
            default => null,
        };
    }

    // ---------------------------------------------------------------- helpers

    // [id => {id, name, provincia (shown), provincia_valor}] the user may filter by: visible grupos and territory.
    private function municipiosVisibles(): array
    {
        $key = $this->memoKey('municipios');
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }
        $allowed = $this->allowedGeoIds();
        $out = [];
        foreach (CachedQueries::filterMunicipios($this->campaign()->visibleIds()) as $m) {
            if ($allowed !== null && ! in_array($m['id'], $allowed, true)) {
                continue;
            }
            $prov = $m['provincia'] ?? 'Sin provincia';
            $out[$m['id']] = ['id' => $m['id'], 'name' => $m['name'], 'provincia' => Provincias::display($prov), 'provincia_valor' => $prov];
        }

        return $this->memo[$key] = $out;
    }

    private function opcionesProvincia(): array
    {
        $out = [];
        foreach ($this->municipiosVisibles() as $m) {
            $out[$m['provincia_valor']] = ['valor' => $m['provincia_valor'], 'etiqueta' => $m['provincia']];
        }
        uasort($out, fn ($a, $b) => strcmp($a['etiqueta'], $b['etiqueta']));

        return array_values($out);
    }

    // [id => {id, nombre, municipio_id}] comunas and corregimientos of the visible municipios.
    private function comunasVisibles(): array
    {
        $key = $this->memoKey('comunas');
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }
        if (! self::tieneColumna('comuna_id')) {
            return $this->memo[$key] = [];
        }

        // Comunas before corregimientos, in natural order: «Comuna 2» before «Comuna 13».
        return $this->memo[$key] = DB::table('geographic_units')
            ->whereIn('type', ['comuna', 'corregimiento'])
            ->whereIn('parent_id', array_keys($this->municipiosVisibles()) ?: ['00000000-0000-0000-0000-000000000000'])
            ->get(['id', 'canonical_name', 'parent_id', 'type'])
            ->sort(fn ($a, $b) => ($a->type === 'comuna' ? 0 : 1) <=> ($b->type === 'comuna' ? 0 : 1)
                ?: strnatcasecmp($a->canonical_name, $b->canonical_name))
            ->mapWithKeys(fn ($c) => [$c->id => ['id' => $c->id, 'nombre' => $c->canonical_name, 'municipio_id' => $c->parent_id]])
            ->all();
    }

    // The comunas plus one «Sin comuna» per municipio with comunas (value sin_comuna:{municipio id}), last. With more
    // than one such municipio visible, each «Sin comuna» says which.
    private function opcionesComuna(): array
    {
        $comunas = $this->comunasVisibles();
        $municipios = array_values(array_unique(array_column($comunas, 'municipio_id')));
        $nombres = array_column($this->municipiosVisibles(), 'name', 'id');
        foreach ($municipios as $id) {
            $nombre = $nombres[$id] ?? '';
            $comunas[self::SIN_COMUNA.$id] = [
                'id' => self::SIN_COMUNA.$id,
                'nombre' => count($municipios) > 1 ? "Sin comuna ({$nombre})" : 'Sin comuna',
                'municipio_id' => $id,
                'descripcion' => trim("Sin comuna en {$nombre}"),
            ];
        }

        return $comunas;
    }

    // Referente filter: ids of fichas the user can see (grupo and territory); the server resolves their cédula.
    private function referentesVisibles(?array $ids): ?array
    {
        $ids = array_values(array_filter($ids ?? [], fn ($id) => Str::isUuid($id)));
        if (! $ids) {
            return null;
        }
        $key = $this->memoKey('referentes:'.implode(',', $ids));

        return $this->memo[$key] ??= $this->scopeToTerritory(Lider::query()->toBase(), 'lideres.geographic_unit_id')
            ->whereIn('lideres.id', $ids)->whereNotNull('lideres.cedula')->where('lideres.cedula', '!=', '')
            ->get(['lideres.id', 'lideres.cedula', 'lideres.campaign_id', 'lideres.nombre'])
            ->map(fn ($r) => ['id' => $r->id, 'cedula' => $r->cedula, 'campaign_id' => $r->campaign_id, 'nombre' => $r->nombre])
            ->values()->all() ?: null;
    }

    private function eventosVisibles(?array $ids): ?array
    {
        $ids = array_values(array_filter($ids ?? [], fn ($id) => Str::isUuid($id)));
        if (! $ids) {
            return null;
        }

        return app(EventScope::class)->events()->whereIn('ev.id', $ids)->pluck('ev.id')->all() ?: null;
    }

    private function opcionesCatalogo(string $catalogo): array
    {
        return array_map(fn ($o) => ['valor' => $o['valor'], 'etiqueta' => $o['etiqueta']], Catalogo::opciones($catalogo));
    }

    private static function porCompletar(): array
    {
        return ['cualquiera' => self::POR_COMPLETAR_EXTRA['cualquiera']] + MigracionFlags::POR_COMPLETAR + ['diferencias' => self::POR_COMPLETAR_EXTRA['diferencias']];
    }

    private static function lista(array $mapa): array
    {
        return array_map(fn ($valor, $etiqueta) => ['valor' => $valor, 'etiqueta' => $etiqueta], array_keys($mapa), $mapa);
    }

    // Values of a list filter that are keys of $permitidos; anything else is dropped. null when nothing is left.
    private static function enLista(mixed $valores, array $permitidos): ?array
    {
        if (! is_array($valores)) {
            return null;
        }
        $out = [];
        foreach ($valores as $v) {
            if ((is_string($v) || is_int($v)) && array_key_exists($v, $permitidos)) {
                $out[] = (string) $v;
            }
        }

        return $out ? array_values(array_unique($out)) : null;
    }

    private static function textos(mixed $valores): ?array
    {
        if (! is_array($valores)) {
            return null;
        }
        $out = [];
        foreach (array_slice($valores, 0, self::MAX_VALORES) as $v) {
            if (is_string($v) && trim($v) !== '') {
                $out[] = mb_substr(trim($v), 0, self::MAX_TEXTO);
            }
        }

        return $out ? array_values(array_unique($out)) : null;
    }

    private static function edad(mixed $valor): ?array
    {
        if (! is_array($valor)) {
            return null;
        }
        $num = fn ($v) => is_int($v) && $v >= 0 && $v <= 120 ? $v : null;
        $desde = $num($valor['desde'] ?? null);
        $hasta = $num($valor['hasta'] ?? null);
        if ($desde === null && $hasta === null) {
            return null;
        }
        if ($desde !== null && $hasta !== null && $desde > $hasta) {
            [$desde, $hasta] = [$hasta, $desde];
        }

        return ['desde' => $desde, 'hasta' => $hasta];
    }

    // «Cantidad de personas referidas»: whole numbers 0..MAX_REFERIDOS, «desde» <= «hasta». Anything else is a 422 (a
    // wrong number is told, not guessed). «desde» 0 is no minimum (everybody has 0 or more), so it is dropped;
    // «hasta» 0 keeps only who has no referidos. Both empty = no filter.
    private const MAX_REFERIDOS = 100000;

    private static function cantidadReferidos(mixed $valor): ?array
    {
        if ($valor === null || $valor === [] || $valor === '') {
            return null;
        }
        $error = fn (string $m) => ReporteException::invalido($m, ['spec.filtros.referidos' => [$m]]);
        if (! is_array($valor) || array_is_list($valor)) {
            throw $error('La cantidad de personas referidas no es válida.');
        }
        $num = function (mixed $v, string $nombre) use ($error): ?int {
            if ($v === null || $v === '') {
                return null;
            }
            if (is_string($v) && preg_match('/^\d{1,9}$/', trim($v))) {
                $v = (int) trim($v);
            }
            if (! is_int($v) || $v < 0) {
                throw $error("«{$nombre}» debe ser un número entero, 0 o mayor.");
            }
            if ($v > self::MAX_REFERIDOS) {
                throw $error("«{$nombre}» no puede pasar de ".self::MAX_REFERIDOS.'.');
            }

            return $v;
        };
        $desde = $num($valor['desde'] ?? null, 'Desde');
        $hasta = $num($valor['hasta'] ?? null, 'Hasta');
        if ($desde !== null && $hasta !== null && $desde > $hasta) {
            throw $error('«Desde» no puede ser mayor que «Hasta».');
        }
        $desde = $desde === 0 ? null : $desde;
        if ($desde === null && $hasta === null) {
            return null;
        }

        return ['desde' => $desde, 'hasta' => $hasta];
    }

    private static function tieneColumna(string $columna): bool
    {
        return self::$columnasBd[$columna] ??= Schema::hasColumn('lideres', $columna);
    }

    // Forget the cached schema checks (tests build their own tables).
    public static function olvidarEsquema(): void
    {
        self::$columnasBd = [];
    }

    private static function esPg(): bool
    {
        return DB::connection()->getDriverName() === 'pgsql';
    }

    // "Contains" without caring about case or accents: unaccent(lower()) on PostgreSQL, lower() elsewhere (SQLite tests).
    private static function contiene($query, string $expresion, string $valor)
    {
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($valor)).'%';

        return self::esPg()
            ? $query->whereRaw("unaccent(lower({$expresion})) like unaccent(?)", [$like])
            : $query->whereRaw("lower({$expresion}) like ?", [$like]);
    }

    // Values of a subquery joined by the unit separator (parsed back in PHP).
    private static function agregar(string $expresion): string
    {
        return self::esPg() ? "string_agg({$expresion}, chr(31))" : "group_concat({$expresion}, char(31))";
    }

    private static function si(mixed $v): bool
    {
        return in_array($v, [true, 1, '1', 't', 'true'], true);
    }

    private static function texto(mixed $v): ?string
    {
        return $v === null || $v === '' ? null : (string) $v;
    }

    private static function fecha(mixed $v): ?string
    {
        if (! $v) {
            return null;
        }
        try {
            return CarbonImmutable::parse((string) $v)->format('d/m/Y');
        } catch (\Throwable) {
            return null;
        }
    }

    private static function edadDe(mixed $v): ?int
    {
        if (! $v) {
            return null;
        }
        try {
            $nacimiento = CarbonImmutable::parse(substr((string) $v, 0, 10), 'America/Bogota')->startOfDay();
        } catch (\Throwable) {
            return null;
        }
        $hoy = CarbonImmutable::now('America/Bogota')->startOfDay();

        return $nacimiento > $hoy ? null : $nacimiento->diff($hoy)->y;
    }

    public static function tipoEtiqueta(?string $tipo): ?string
    {
        return $tipo === null ? null : (self::TIPOS[$tipo] ?? Str::ucfirst(str_replace('_', ' ', $tipo)));
    }

    // The marks of the catalog: "Líderes" (App\Support\EsLider) only while Campañas electorales is on for the user.
    private static function marcasDisponibles(): array
    {
        return EsLider::activo() && self::tieneColumna(EsLider::CAMPO)
            ? self::MARCAS + [EsLider::CAMPO => EsLider::ETIQUETA]
            : self::MARCAS;
    }

    private static function marcas(object $row): ?string
    {
        $out = [];
        foreach (self::marcasDisponibles() as $campo => $etiqueta) {
            if (self::si($row->{$campo} ?? null)) {
                $out[] = $campo === EsLider::CAMPO ? EsLider::ETIQUETA_FICHA : $etiqueta;
            }
        }

        return $out ? implode(', ', $out) : null;
    }

    private static function redes(object $row): ?string
    {
        $out = [];
        foreach (['facebook' => 'Facebook', 'twitter' => 'X', 'instagram' => 'Instagram'] as $campo => $etiqueta) {
            if (($row->{$campo} ?? '') !== '' && $row->{$campo} !== null) {
                $out[] = "{$etiqueta}: {$row->{$campo}}";
            }
        }

        return $out ? implode(' · ', $out) : null;
    }

    private function contactos(?string $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $out = [];
        foreach (explode(chr(31), $raw) as $par) {
            [$tipo, $valor] = array_pad(explode(':', $par, 2), 2, '');
            if ($valor !== '') {
                $out[] = Catalogo::etiqueta('tipo_contacto', $tipo).': '.$valor;
            }
        }

        return $out ? implode(', ', array_unique($out)) : null;
    }

    private static function nombres(?string $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $nombres = array_unique(explode(chr(31), $raw));
        sort($nombres);

        return implode(', ', $nombres);
    }

    private static function referente(object $row): ?string
    {
        if (! empty($row->referente_ficha)) {
            return $row->referente_ficha;
        }
        $nombre = trim(($row->referente_nombre ?? '').' '.($row->referente_apellido ?? ''));

        return $nombre !== '' ? $nombre : null;
    }

    private function origenEtiqueta(object $row, User $user): string
    {
        return match (true) {
            ($row->origen ?? null) === 'electo' => 'Electo',
            ($row->tipo ?? null) === ApproveAttendees::TIPO && EventScope::canSeeAttendees($user) => 'Evento',
            default => 'Registrada aquí',
        };
    }

    private static function porCompletarDe(mixed $raw): ?string
    {
        $flags = MigracionFlags::decode($raw);
        $out = [];
        foreach ($flags['por_completar'] ?? [] as $campo) {
            $out[] = MigracionFlags::POR_COMPLETAR[$campo] ?? $campo;
        }
        if (! empty($flags['sin_municipio'])) {
            $out[] = 'Municipio';
        }
        if (in_array('fecha_nacimiento', (array) ($flags['fecha_invalida'] ?? []), true)) {
            $out[] = 'Fecha de nacimiento';
        }
        if (! empty($flags['contradicciones'])) {
            $out[] = 'Diferencias con Electo';
        }

        return $out ? implode(', ', array_unique($out)) : null;
    }

    private function memoKey(string $what): string
    {
        return ($this->user()?->id ?? '-').'|'.$what;
    }

    private function user(): ?User
    {
        return $this->campaign()->user();
    }
}
