<?php

namespace App\Services\Lideres;

use App\Actions\Votantes\MergeLideres;
use App\Models\AuditLog;
use App\Services\Alcance\ImportadorAlcanceExcel;
use App\Services\Alcance\TextoExcel;
use App\Services\Funcionarios\MarcadorFuncionarios;
use App\Services\Geo\BarrioNormalizer;
use App\Support\Cedula;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as FechaExcel;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

// Carga de líderes de UN municipio desde un Excel («Equipo base Girón»), docs/carga-lideres-excel.md. Reglas de Marly:
// llenar solo vacíos, todo al grupo político indicado, lo inactivo no se reactiva, nada se crea sin cédula.
// Reutiliza la normalización de cédula (MarcadorFuncionarios::cedulaDigitos, Cedula), de nombre y teléfono (TextoExcel)
// y la resolución del municipio (ImportadorAlcanceExcel::municipios). Analizar no escribe nada; aplicar escribe por lotes.
class ImportadorLideresExcel
{
    public const ACCION = 'LIDERES_EXCEL';

    public const ACCION_REVERSA = 'LIDERES_EXCEL_REVERSA';

    public const ORIGEN = 'excel_lideres';

    // Motivos que BLOQUEAN la fila (no se escribe nada de ella).
    public const M_SIN_NOMBRE = 'sin nombre';

    public const M_SIN_CEDULA = 'sin cédula: no se crea';

    public const M_CEDULA_INVALIDA = 'cédula no válida: no se crea';

    public const M_SIN_CEDULA_NOMBRE = 'sin cédula; el nombre coincide con una ficha (no se aplica solo)';

    public const M_NOMBRE_VARIAS = 'el nombre coincide con varias fichas';

    public const M_DUPLICADA = 'cédula repetida en el archivo';

    public const M_CEDULA_VARIAS = 'la cédula está en varias fichas';

    public const M_INACTIVA = 'ficha inactiva o fallecida: no se tocó';

    public const M_NOMBRE_DISTINTO = 'la cédula coincide pero el nombre es muy distinto';

    public const M_OTRA_CEDULA = 'mismo nombre con otra cédula en la ficha';

    public const M_FICHA_SIN_CEDULA = 'mismo nombre; la ficha no tiene cédula';

    // Motivos informativos: la fila se aplicó (o se aplicaría) sin ese dato.
    public const I_CELULAR_INVALIDO = 'celular inválido: no se guardó';

    public const I_CELULAR_VARIOS = 'celular con varios números: se usó el primero';

    public const I_CUMPLE = 'cumpleaños descartado';

    public const I_CELULAR_DISTINTO = 'celular distinto al de la ficha (no se cambió)';

    public const I_DIRECCION_DISTINTA = 'dirección distinta a la de la ficha (no se cambió)';

    public const I_BARRIO_DISTINTO = 'barrio distinto al de la ficha (no se cambió)';

    public const I_CUMPLE_DISTINTO = 'cumpleaños distinto al de la ficha (no se cambió)';

    public const I_CARGO_LARGO = 'cargo demasiado largo: no se agregó Líder';

    public const I_CELULAR_CONTACTO = 'celular ya está como contacto';

    public const MAX_CARGO = 255;

    public const I_MUNICIPIO_DISTINTO = 'municipio de la ficha distinto (no se cambió)';

    private const COLUMNAS = ['id', 'nombre', 'cedula', 'telefono', 'direccion', 'barrio', 'fecha_nacimiento', 'profesion', 'cargo',
        'municipio', 'provincia', 'geographic_unit_id', 'is_active', 'fallecido'];

    // Los campos de texto que se llenan solo si la ficha los tiene vacíos.
    private const LLENABLES = ['telefono', 'direccion', 'barrio', 'fecha_nacimiento', 'profesion'];

    private array $fichas = [];

    private array $porCedula = [];

    private array $porNombre = [];

    private array $barrios = [];

    private array $mun = [];

    private array $decisiones = [];

    private array $usadas = [];

    private array $erroresDecision = [];

    private array $r = [];

    private string $campaignId = '';

    public function __construct(private readonly ImportadorAlcanceExcel $alcance) {}

    public static function nota(string $marca): string
    {
        return 'Carga líderes Excel '.$marca;
    }

    // Columnas que el importador lee o escribe: si falta alguna en este esquema, aborta antes de tocar nada.
    private const ESQUEMA = [
        'lideres' => ['id', 'campaign_id', 'nombre', 'cedula', 'telefono', 'direccion', 'barrio', 'profesion', 'fecha_nacimiento', 'cargo', 'municipio',
            'provincia', 'geographic_unit_id', 'is_active', 'fallecido', 'tipo', 'es_lider', 'votos', 'origen', 'origen_meta', 'referente_documento',
            'created_at', 'updated_at'],
        'audit_logs' => ['id', 'action', 'entity_type', 'entity_id', 'metadata'],
        'geographic_units' => ['id', 'type', 'canonical_name', 'parent_id'],
        'campaigns' => ['id', 'parent_id'],
    ];

    public function comprobarEsquema(): void
    {
        $faltan = [];
        foreach (self::ESQUEMA as $tabla => $columnas) {
            if (! Schema::hasTable($tabla)) {
                $faltan[] = $tabla.' (tabla)';

                continue;
            }
            foreach ($columnas as $columna) {
                if (! Schema::hasColumn($tabla, $columna)) {
                    $faltan[] = $tabla.'.'.$columna;
                }
            }
        }
        if ($faltan) {
            throw new RuntimeException('El esquema de esta base no tiene lo que la carga necesita; no se hizo nada. Faltan: '.implode(', ', $faltan).'.');
        }
    }

    // El cargo con «Líder» no cabe en la columna (255): no se agrega.
    public static function cargoLargo(?string $nuevoCargo): bool
    {
        return $nuevoCargo !== null && mb_strlen($nuevoCargo) > self::MAX_CARGO;
    }

    // El celular ya es el teléfono de algún contacto (lider_contactos) de esa ficha.
    private function esContacto(string $liderId, string $telefono): bool
    {
        if (! Schema::hasTable('lider_contactos')) {
            return false;
        }
        foreach (DB::table('lider_contactos')->where('lider_id', $liderId)->pluck('valor') as $valor) {
            if (! str_contains((string) $valor, '@') && in_array($telefono, TextoExcel::telefonos((string) $valor), true)) {
                return true;
            }
        }

        return false;
    }

    // ---------------------------------------------------------------- celdas y normalización (funciones puras)

    public static function celda(mixed $valor): string
    {
        if ($valor === null) {
            return '';
        }
        if (is_float($valor)) {
            $valor = floor($valor) === $valor && abs($valor) < 1e15 ? sprintf('%.0f', $valor) : (string) $valor;
        }

        return trim((string) preg_replace('/\s+/u', ' ', TextoExcel::arreglar(str_replace("\u{00A0}", ' ', (string) $valor))));
    }

    // «JUAN DE LA CRUZ» y «juan de la cruz» pasan a «Juan de la Cruz»; «Juan Pérez» o «JUAN pérez» se conservan.
    public static function nombreLimpio(string $nombre): string
    {
        $nombre = self::celda($nombre);
        if ($nombre !== '' && (mb_strtoupper($nombre) === $nombre || mb_strtolower($nombre) === $nombre)) {
            return self::nombrePropio($nombre);
        }

        return $nombre;
    }

    public static function nombrePropio(string $texto): string
    {
        $romanos = ['Ii', 'Iii', 'Iv', 'Vi', 'Vii', 'Viii', 'Ix', 'Xi', 'Xii'];
        $partes = [];
        foreach (explode(' ', mb_strtolower(self::celda($texto))) as $i => $palabra) {
            if ($palabra === '') {
                continue;
            }
            $titulo = mb_convert_case($palabra, MB_CASE_TITLE);
            if ($i > 0 && in_array($palabra, ['de', 'del', 'la', 'las', 'los', 'y', 'e', 'el', 'en'], true)) {
                $titulo = $palabra;
            } elseif (in_array($titulo, $romanos, true)) {
                $titulo = mb_strtoupper($titulo);
            }
            $partes[] = $titulo;
        }

        return implode(' ', $partes);
    }

    // @return array{valor: ?string, estado: string, varios: bool} estado: vacio|ok|invalido
    public static function celular(string $celda): array
    {
        if (! preg_match('/\d/', $celda)) {
            return ['valor' => null, 'estado' => 'vacio', 'varios' => false];
        }
        $validos = array_values(array_filter(TextoExcel::telefonos($celda), fn ($t) => preg_match('/^3\d{9}$/', $t) === 1));

        return $validos
            ? ['valor' => $validos[0], 'estado' => 'ok', 'varios' => count($validos) > 1]
            : ['valor' => null, 'estado' => 'invalido', 'varios' => false];
    }

    // Una fecha de nacimiento creíble o el motivo por el que se descarta.
    // @return array{valor: ?string, motivo: ?string} valor «Y-m-d»; motivo null cuando la celda estaba vacía o la fecha sirve
    public static function cumpleanos(mixed $crudo, ?DateTimeImmutable $hoy = null): array
    {
        $hoy ??= new DateTimeImmutable('today');
        $vacio = ['valor' => null, 'motivo' => null];
        if ($crudo === null || (is_string($crudo) && trim($crudo) === '')) {
            return $vacio;
        }
        if (is_int($crudo) || is_float($crudo)) {
            $fecha = DateTimeImmutable::createFromMutable(FechaExcel::excelToDateTimeObject($crudo));
            [$d, $m, $a] = [(int) $fecha->format('j'), (int) $fecha->format('n'), (int) $fecha->format('Y')];
        } else {
            $texto = self::celda((string) $crudo);
            if (preg_match('#^(\d{1,2})[/\-.](\d{1,2})[/\-.](\d{4})\.?$#', $texto, $x)) {
                [$d, $m, $a] = [(int) $x[1], (int) $x[2], (int) $x[3]];
            } elseif (preg_match('#^(\d{4})[/\-.](\d{1,2})[/\-.](\d{1,2})$#', $texto, $x)) {
                [$a, $m, $d] = [(int) $x[1], (int) $x[2], (int) $x[3]];
            } elseif (preg_match('#^\d{1,2}[/\-.]\d{1,2}[/\-.]\d{2}\.?$#', $texto)) {
                return ['valor' => null, 'motivo' => 'año de 2 dígitos'];
            } elseif (preg_match('#^\d{1,2}[/\-.]\d{1,2}\.?$#', $texto)) {
                return ['valor' => null, 'motivo' => 'sin año'];
            } else {
                return ['valor' => null, 'motivo' => 'no es una fecha'];
            }
        }
        if (! checkdate($m, $d, $a)) {
            return ['valor' => null, 'motivo' => 'fecha inexistente'];
        }
        if ($a >= (int) config('lideres_excel.anio_captura')) {
            return ['valor' => null, 'motivo' => 'año '.config('lideres_excel.anio_captura').' o posterior (parece fecha de captura)'];
        }
        if ($a < (int) config('lideres_excel.anio_minimo')) {
            return ['valor' => null, 'motivo' => 'año anterior a '.config('lideres_excel.anio_minimo')];
        }
        $nacimiento = new DateTimeImmutable(sprintf('%04d-%02d-%02d', $a, $m, $d));
        if ($nacimiento->diff($hoy)->y < (int) config('lideres_excel.edad_minima') || $nacimiento > $hoy) {
            return ['valor' => null, 'motivo' => 'menor de '.config('lideres_excel.edad_minima').' años'];
        }

        return ['valor' => $nacimiento->format('Y-m-d'), 'motivo' => null];
    }

    // La lista de cargos con «Líder» agregado; null cuando ya tiene una palabra «líder» (la regla de App\Support\EsLider).
    public static function agregarCargo(?string $cargo, string $nuevo): ?string
    {
        $tokens = array_values(array_filter(array_map('trim', explode(',', (string) $cargo)), fn ($t) => $t !== ''));
        foreach ($tokens as $t) {
            if (in_array(TextoExcel::mayusculas($nuevo), explode(' ', TextoExcel::mayusculas($t)), true)) {
                return null;
            }
        }

        return implode(', ', [...$tokens, $nuevo]);
    }

    private static function vacio(mixed $valor): bool
    {
        return $valor === null || trim((string) $valor) === '';
    }

    private static function recortar(?string $texto): ?string
    {
        $texto = self::celda((string) $texto);

        return $texto === '' ? null : Str::limit($texto, 250, '');
    }

    // ---------------------------------------------------------------- lectura

    // [['fila', 'nombre', 'cedula_cruda', 'celular', 'direccion', 'barrio', 'cumple' (tipado), 'profesion']] y las filas vacías.
    // @return array{filas: list<array>, vacias: int}
    public function leer(string $archivo, ?string $hoja = null): array
    {
        if (! is_file($archivo)) {
            throw new RuntimeException('No existe el archivo.');
        }
        $reader = IOFactory::createReaderForFile($archivo);
        $reader->setReadDataOnly(true);
        $libro = $reader->load($archivo);
        $sheet = $libro->getActiveSheet();
        if ($hoja) {
            $sheet = null;
            foreach ($libro->getSheetNames() as $nombre) {
                if (TextoExcel::mayusculas($nombre) === TextoExcel::mayusculas($hoja)) {
                    $sheet = $libro->getSheetByName($nombre);
                }
            }
            if (! $sheet) {
                throw new RuntimeException("No hay una hoja {$hoja} en el archivo.");
            }
        }
        $matriz = $sheet->toArray(null, true, false, false);

        $mapa = null;
        $inicio = 0;
        foreach (array_slice($matriz, 0, 15, true) as $i => $row) {
            $claves = [];
            foreach ($row as $c => $valor) {
                $clave = TextoExcel::mayusculas((string) $valor);
                if ($clave !== '') {
                    $claves[$clave] ??= $c;
                }
            }
            if (isset($claves['NOMBRE'], $claves['CEDULA'])) {
                $mapa = ['nombre' => $claves['NOMBRE'], 'cedula' => $claves['CEDULA']];
                foreach ($claves as $clave => $c) {
                    if ($clave === 'CELULAR') {
                        $mapa['celular'] = $c;
                    } elseif ($clave === 'DIRECCION') {
                        $mapa['direccion'] = $c;
                    } elseif ($clave === 'BARRIO') {
                        $mapa['barrio'] = $c;
                    } elseif (str_starts_with($clave, 'FECHA') && str_contains($clave, 'CUMPLE')) {
                        $mapa['cumple'] = $c;
                    } elseif (str_starts_with($clave, 'PROFESION')) {
                        $mapa['profesion'] = $c;
                    }
                }
                $inicio = $i + 1;

                break;
            }
        }
        if ($mapa === null) {
            throw new RuntimeException('No encontré la fila de encabezados con las columnas NOMBRE y CEDULA.');
        }

        $filas = [];
        $vacias = 0;
        foreach (array_slice($matriz, $inicio, null, true) as $i => $row) {
            $valor = fn (string $campo) => isset($mapa[$campo]) ? ($row[$mapa[$campo]] ?? null) : null;
            $f = [
                'fila' => $i + 1, 'nombre' => self::celda($valor('nombre')), 'cedula_cruda' => self::celda($valor('cedula')),
                'celular' => self::celda($valor('celular')), 'direccion' => self::celda($valor('direccion')), 'barrio' => self::celda($valor('barrio')),
                'cumple' => $valor('cumple'), 'profesion' => self::celda($valor('profesion')),
            ];
            $datos = array_filter([$f['nombre'], $f['cedula_cruda'], $f['celular'], $f['direccion'], $f['barrio'], self::celda($f['cumple']), $f['profesion']], fn ($v) => $v !== '');
            if (! $datos) {
                $vacias++;

                continue;
            }
            $filas[] = $f;
        }

        return ['filas' => $filas, 'vacias' => $vacias];
    }

    // El municipio por nombre (sin tildes ni mayúsculas); aborta si no existe o es ambiguo.
    // @return array{id: string, nombre: string, provincia: ?string}
    public function municipio(string $nombre): array
    {
        $mapa = $this->alcance->municipios();
        $clave = TextoExcel::municipio($nombre);
        if (isset($mapa[$clave])) {
            return $mapa[$clave];
        }
        $cuantos = DB::table('geographic_units')->where('type', 'municipality')->get(['canonical_name'])
            ->filter(fn ($u) => TextoExcel::municipio($u->canonical_name) === $clave)->count();

        throw new RuntimeException($cuantos > 1
            ? "El municipio «{$nombre}» es ambiguo ({$cuantos} unidades con ese nombre y ninguna única en Santander)."
            : "No encontré el municipio «{$nombre}» en las unidades geográficas.");
    }

    // ---------------------------------------------------------------- decisiones

    // CSV fila,decision (crear | vincular:<id> | omitir). @return array<int, array{accion: string, id: ?string}>
    public function leerDecisiones(string $ruta): array
    {
        if (! is_file($ruta)) {
            throw new RuntimeException('No existe el CSV de decisiones.');
        }
        $manija = fopen($ruta, 'r');
        $encabezado = fgetcsv($manija, 0, ',', '"', '');
        $encabezado = array_map(fn ($c) => TextoExcel::mayusculas(ltrim((string) $c, "\u{FEFF}")), $encabezado ?: []);
        $iFila = array_search('FILA', $encabezado, true);
        $iDec = array_search('DECISION', $encabezado, true);
        if ($iFila === false || $iDec === false) {
            fclose($manija);
            throw new RuntimeException('El CSV de decisiones necesita las columnas fila y decision.');
        }
        $out = [];
        $malas = [];
        while (($linea = fgetcsv($manija, 0, ',', '"', '')) !== false) {
            if ($linea === [null] || ! array_filter($linea, fn ($c) => trim((string) $c) !== '')) {
                continue;
            }
            $fila = trim((string) ($linea[$iFila] ?? ''));
            $dec = trim((string) ($linea[$iDec] ?? ''));
            if (! ctype_digit($fila)) {
                $malas[] = $fila === '' ? '(vacía)' : $fila;

                continue;
            }
            if (isset($out[(int) $fila])) {
                $malas[] = $fila.' (repetida)';
            } elseif (strtolower($dec) === 'crear' || strtolower($dec) === 'omitir') {
                $out[(int) $fila] = ['accion' => strtolower($dec), 'id' => null];
            } elseif (preg_match('/^vincular:([0-9a-fA-F-]{36})$/', $dec, $x)) {
                $out[(int) $fila] = ['accion' => 'vincular', 'id' => strtolower($x[1])];
            } else {
                $malas[] = $fila;
            }
        }
        fclose($manija);
        if ($malas) {
            throw new RuntimeException('Decisiones no válidas en las filas: '.implode(', ', array_slice($malas, 0, 20)).'. Usa crear, vincular:<id> u omitir.');
        }

        return $out;
    }

    // ---------------------------------------------------------------- análisis (solo lectura)

    // @return array{filas: int, vacias: int, existentes: list, crear: list, revisar: list, municipio: array, archivo: string}
    public function analizar(string $archivo, string $campaignId, string $municipio, ?string $hoja = null, array $decisiones = []): array
    {
        $this->comprobarEsquema();
        ['filas' => $filas, 'vacias' => $vacias] = $this->leer($archivo, $hoja);
        $this->mun = $this->municipio($municipio);
        $this->campaignId = $campaignId;
        $this->decisiones = $decisiones;
        $this->usadas = $this->erroresDecision = [];
        $this->r = ['filas' => count($filas), 'vacias' => $vacias, 'existentes' => [], 'crear' => [], 'revisar' => [], 'municipio' => $this->mun];

        $hoy = new DateTimeImmutable('today');
        $preparadas = array_map(fn ($f) => $this->preparar($f, $hoy), $filas);
        $this->indexar($campaignId, array_values(array_filter(array_column($preparadas, 'cedula'))));

        $vistas = [];
        foreach ($preparadas as $p) {
            if ($p['cedula'] !== '' && isset($vistas[$p['cedula']])) {
                $this->resolver($p, self::M_DUPLICADA, [], [], 'misma cédula que la fila '.$vistas[$p['cedula']]);

                continue;
            }
            if ($p['cedula'] !== '') {
                $vistas[$p['cedula']] = $p['fila'];
            }
            $this->procesar($p, $campaignId);
        }
        foreach (array_diff_key($decisiones, $this->usadas) as $fila => $d) {
            $this->erroresDecision[] = "fila {$fila}: no está entre las filas por revisar";
        }
        if ($this->erroresDecision) {
            throw new RuntimeException('Decisiones que no se pueden aplicar ('.count($this->erroresDecision).'): '.implode('; ', array_slice($this->erroresDecision, 0, 20)));
        }
        $this->r['chequeos'] = $this->chequeos($campaignId, array_values(array_unique(array_filter(array_column($preparadas, 'cedula')))));
        $resultado = $this->r;
        $this->fichas = $this->porCedula = $this->porNombre = $this->r = [];

        return $resultado;
    }

    // Comprobaciones de esquema y datos para mirar antes de aplicar (solo conteos, sin datos personales).
    // @return array<string, string|int>
    private function chequeos(string $campaignId, array $cedulas): array
    {
        $grupo = DB::table('lideres')->where('campaign_id', $campaignId);
        $noDigitos = 0;
        (clone $grupo)->whereNotNull('cedula')->where('cedula', '<>', '')->select('id', 'cedula')->orderBy('id')->chunkById(5000, function ($bloque) use (&$noDigitos) {
            foreach ($bloque as $f) {
                $noDigitos += ctype_digit((string) $f->cedula) ? 0 : 1;
            }
        }, 'id');

        $hijos = [$campaignId];
        $pendientes = [$campaignId];
        $padres = DB::table('campaigns')->pluck('parent_id', 'id')->all();
        while ($pendientes) {
            $actual = array_shift($pendientes);
            foreach ($padres as $id => $padre) {
                if ($padre === $actual && ! in_array($id, $hijos, true)) {
                    $hijos[] = $id;
                    $pendientes[] = $id;
                }
            }
        }
        $enOtras = [];
        $enSub = [];
        foreach (array_chunk($cedulas, 500) as $bloque) {
            foreach (DB::table('lideres')->where('campaign_id', '<>', $campaignId)->whereIn('cedula', $bloque)->get(['cedula', 'campaign_id']) as $f) {
                $enOtras[$f->cedula] = true;
                if (in_array($f->campaign_id, $hijos, true)) {
                    $enSub[$f->cedula] = true;
                }
            }
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            $indices = DB::table('pg_indexes')->where('tablename', 'lideres')->pluck('indexname')->all();
        } else {
            $indices = DB::table('sqlite_master')->where('type', 'index')->where('tbl_name', 'lideres')->pluck('name')->all();
        }

        return [
            'cargo: longitud maxima en el grupo' => (int) (clone $grupo)->max(DB::raw('length(cargo)')),
            'cargo: fichas del grupo con mas de 248 caracteres' => (clone $grupo)->whereRaw('length(cargo) > 248')->count(),
            'cedulas del grupo que no son solo digitos (no cruzan)' => $noDigitos,
            'cedulas del Excel que existen en otras campanas' => count($enOtras),
            'de ellas, en subcampanas del grupo (el grupo las ve)' => count($enSub),
            'indice unico global lideres_cedula_unique' => in_array('lideres_cedula_unique', $indices, true) ? 'SI (una cedula de otra campana bloquearia crear)' : 'no',
            'indice unico (campaign_id, cedula)' => in_array('lideres_campaign_id_cedula_unique', $indices, true) ? 'si' : 'NO',
        ];
    }

    private function preparar(array $f, DateTimeImmutable $hoy): array
    {
        $cedula = MarcadorFuncionarios::cedulaDigitos($f['cedula_cruda']);
        $barrio = self::recortar($f['barrio']);
        if ($barrio !== null) {
            $norm = BarrioNormalizer::normalize($barrio, [BarrioNormalizer::plain($this->mun['nombre'])]);
            $barrio = $norm !== '' && isset($this->barrioCatalogo()[$norm]) ? $this->barrioCatalogo()[$norm] : self::nombrePropio($barrio);
        }

        return [
            'fila' => $f['fila'], 'nombre' => self::nombreLimpio($f['nombre']), 'cedula' => $cedula, 'cedula_cruda' => $f['cedula_cruda'],
            'celular' => self::celular($f['celular']), 'celular_crudo' => $f['celular'], 'direccion' => self::recortar($f['direccion']),
            'barrio' => $barrio, 'profesion' => self::recortar($f['profesion']),
            'cumple' => self::cumpleanos($f['cumple'], $hoy), 'cumple_crudo' => self::celda($f['cumple']),
        ];
    }

    // nombre_normalizado => nombre del catálogo de barrios del municipio (vacío si el proyecto no tiene el catálogo).
    private function barrioCatalogo(): array
    {
        if (! isset($this->barrios[$this->mun['id']])) {
            $this->barrios[$this->mun['id']] = Schema::hasTable('barrios')
                ? DB::table('barrios')->where('municipio_id', $this->mun['id'])->pluck('nombre', 'nombre_normalizado')->all()
                : [];
        }

        return $this->barrios[$this->mun['id']];
    }

    private function indexar(string $campaignId, array $cedulas): void
    {
        $this->fichas = $this->porCedula = $this->porNombre = [];
        foreach (array_chunk($cedulas, 500) as $bloque) {
            foreach (DB::table('lideres')->where('campaign_id', $campaignId)->whereIn('cedula', $bloque)->get(self::COLUMNAS) as $f) {
                $this->registrar($f);
            }
        }
        DB::table('lideres')->where('campaign_id', $campaignId)
            ->where(fn ($q) => $q->where('geographic_unit_id', $this->mun['id'])->orWhere('municipio', $this->mun['nombre']))
            ->select(self::COLUMNAS)->orderBy('id')->chunkById(5000, function ($bloque) {
                foreach ($bloque as $f) {
                    $this->registrar($f);
                    $this->porNombre[TextoExcel::mayusculas($f->nombre)][$f->id] = $f->id;
                }
            }, 'id');
    }

    private function registrar(object $f): void
    {
        $this->fichas[$f->id] = $f;
        $cedula = Cedula::normalize($f->cedula);
        if ($cedula !== null && $cedula !== '' && ctype_digit($cedula)) {
            $this->porCedula[$cedula][$f->id] = $f->id;
        }
    }

    private function inactiva(object $f): bool
    {
        return ! $f->is_active || ! empty($f->fallecido);
    }

    private function procesar(array $p, string $campaignId): void
    {
        if ($p['nombre'] === '') {
            $this->resolver($p, self::M_SIN_NOMBRE, [], []);

            return;
        }
        $mismoNombre = array_values($this->porNombre[TextoExcel::mayusculas($p['nombre'])] ?? []);

        if ($p['cedula'] !== '') {
            $ids = array_values($this->porCedula[$p['cedula']] ?? []);
            if (count($ids) > 1) {
                $this->resolver($p, self::M_CEDULA_VARIAS, [], $ids);

                return;
            }
            if (count($ids) === 1) {
                $f = $this->fichas[$ids[0]];
                if ($this->inactiva($f)) {
                    $this->resolver($p, self::M_INACTIVA, [], $ids);
                } elseif (! $this->nombreCompatible($p['nombre'], $f->nombre)) {
                    $this->resolver($p, self::M_NOMBRE_DISTINTO, ['vincular'], $ids);
                } else {
                    $this->vincular($p, $f, 'cédula');
                }

                return;
            }
            if (! $mismoNombre) {
                $this->crear($p);

                return;
            }
            $motivo = count($mismoNombre) > 1 ? self::M_NOMBRE_VARIAS
                : (self::vacio($this->fichas[$mismoNombre[0]]->cedula) ? self::M_FICHA_SIN_CEDULA : self::M_OTRA_CEDULA);
            $this->resolver($p, $motivo, ['crear', 'vincular'], $mismoNombre);

            return;
        }

        $motivoSin = $p['cedula_cruda'] !== '' ? self::M_CEDULA_INVALIDA : self::M_SIN_CEDULA;
        if (! $mismoNombre) {
            $this->resolver($p, $motivoSin, [], []);
        } elseif (count($mismoNombre) > 1) {
            $this->resolver($p, self::M_NOMBRE_VARIAS, ['vincular'], $mismoNombre);
        } else {
            $this->resolver($p, self::M_SIN_CEDULA_NOMBRE, ['vincular'], $mismoNombre);
        }
    }

    // La cédula es de una persona: el nombre del Excel debe parecerse al de la ficha (misma cadena, dos palabras en común o parecido).
    private function nombreCompatible(string $excel, string $ficha): bool
    {
        if (TextoExcel::clave($excel) === TextoExcel::clave($ficha)) {
            return true;
        }

        return count(array_intersect(TextoExcel::palabras($excel), TextoExcel::palabras($ficha))) >= 2
            || TextoExcel::similitud(TextoExcel::clave($excel), TextoExcel::clave($ficha)) >= 0.5;
    }

    // La fila queda en «revisar» salvo que una decisión la resuelva.
    private function resolver(array $p, string $motivo, array $permitidas, array $candidatas, string $detalle = ''): void
    {
        $d = $this->decisiones[$p['fila']] ?? null;
        if ($d) {
            $this->usadas[$p['fila']] = true;
            if ($d['accion'] === 'omitir') {
                $this->bloquear($p, $motivo, $candidatas, trim($detalle.' (decisión: omitir)'));

                return;
            }
            if (! in_array($d['accion'], $permitidas, true)) {
                $this->erroresDecision[] = "fila {$p['fila']}: «{$d['accion']}» no se permite con el motivo «{$motivo}»";

                return;
            }
            if ($d['accion'] === 'crear') {
                $this->crear($p);

                return;
            }
            $f = $this->fichas[$d['id']] ?? DB::table('lideres')->where('campaign_id', $this->campaignId)->where('id', $d['id'])->first(self::COLUMNAS);
            if (! $f) {
                $this->erroresDecision[] = "fila {$p['fila']}: la ficha de la decisión no existe";

                return;
            }
            $this->fichas[$f->id] = $f;
            $otras = array_diff(array_values($this->porCedula[$p['cedula']] ?? []), [$f->id]);
            if ($this->inactiva($f) || $otras || ($p['cedula'] !== '' && ! self::vacio($f->cedula) && Cedula::normalize($f->cedula) !== $p['cedula'])) {
                $this->erroresDecision[] = "fila {$p['fila']}: no se puede vincular a esa ficha (inactiva o con otra cédula)";

                return;
            }
            $this->vincular($p, $f, 'decisión', true);

            return;
        }
        $this->bloquear($p, $motivo, $candidatas, $detalle);
    }

    private function bloquear(array $p, string $motivo, array $candidatas, string $detalle): void
    {
        $this->r['revisar'][] = [
            'fila' => $p['fila'], 'nombre' => $p['nombre'], 'cedula' => $p['cedula'] !== '' ? $p['cedula'] : $p['cedula_cruda'],
            'tipo' => 'bloquea', 'motivo' => $motivo, 'excel' => $detalle, 'ficha' => '', 'candidatas' => implode(', ', $candidatas),
        ];
    }

    private function informar(array $p, string $motivo, string $excel = '', string $ficha = '', string $id = ''): void
    {
        $this->r['revisar'][] = [
            'fila' => $p['fila'], 'nombre' => $p['nombre'], 'cedula' => $p['cedula'] !== '' ? $p['cedula'] : $p['cedula_cruda'],
            'tipo' => 'informa', 'motivo' => $motivo, 'excel' => $excel, 'ficha' => $ficha, 'candidatas' => $id,
        ];
    }

    // Lo que no se pudo usar del Excel en una fila que sí se aplica.
    private function notasDeFila(array $p): void
    {
        if ($p['celular']['estado'] === 'invalido') {
            $this->informar($p, self::I_CELULAR_INVALIDO, $p['celular_crudo']);
        } elseif ($p['celular']['varios']) {
            $this->informar($p, self::I_CELULAR_VARIOS, $p['celular_crudo']);
        }
        if ($p['cumple']['motivo'] !== null) {
            $this->informar($p, self::I_CUMPLE.': '.$p['cumple']['motivo'], $p['cumple_crudo']);
        }
    }

    private function vincular(array $p, object $f, string $criterio, bool $conCedula = false): void
    {
        $campos = [];
        $texto = fn ($v) => self::vacio($v) ? '' : (string) $v;

        if ($p['celular']['valor'] !== null) {
            if (self::vacio($f->telefono)) {
                if ($this->esContacto($f->id, $p['celular']['valor'])) {
                    $this->informar($p, self::I_CELULAR_CONTACTO, $p['celular']['valor'], '', $f->id);
                } else {
                    $campos['telefono'] = $p['celular']['valor'];
                }
            } elseif (TextoExcel::telefono($f->telefono) !== $p['celular']['valor']) {
                $this->informar($p, self::I_CELULAR_DISTINTO, $p['celular']['valor'], $texto($f->telefono), $f->id);
            }
        }
        foreach (['direccion' => self::I_DIRECCION_DISTINTA, 'barrio' => self::I_BARRIO_DISTINTO] as $campo => $motivo) {
            if ($p[$campo] === null) {
                continue;
            }
            if (self::vacio($f->$campo)) {
                $campos[$campo] = $p[$campo];
            } elseif ($this->distinto($campo, $p[$campo], (string) $f->$campo)) {
                $this->informar($p, $motivo, $p[$campo], $texto($f->$campo), $f->id);
            }
        }
        if ($p['cumple']['valor'] !== null) {
            if (self::vacio($f->fecha_nacimiento)) {
                $campos['fecha_nacimiento'] = $p['cumple']['valor'];
            } elseif (substr((string) $f->fecha_nacimiento, 0, 10) !== $p['cumple']['valor']) {
                $this->informar($p, self::I_CUMPLE_DISTINTO, $p['cumple']['valor'], substr((string) $f->fecha_nacimiento, 0, 10), $f->id);
            }
        }
        if ($p['profesion'] !== null && self::vacio($f->profesion)) {
            $campos['profesion'] = $p['profesion'];
        }
        if ($conCedula && $p['cedula'] !== '' && self::vacio($f->cedula)) {
            $campos['cedula'] = $p['cedula'];
        }

        $municipio = false;
        $textoMun = TextoExcel::mayusculas((string) $f->municipio);
        if (self::vacio($f->geographic_unit_id) && ($textoMun === '' || $textoMun === TextoExcel::mayusculas($this->mun['nombre']))) {
            $municipio = true;
        } elseif ($f->geographic_unit_id !== $this->mun['id']) {
            $this->informar($p, self::I_MUNICIPIO_DISTINTO, $this->mun['nombre'], $texto($f->municipio), $f->id);
        }

        $cargo = self::agregarCargo($f->cargo, (string) config('lideres_excel.cargo'));
        if (self::cargoLargo($cargo)) {
            $this->informar($p, self::I_CARGO_LARGO, '', (string) $f->cargo, $f->id);
            $cargo = null;
        }
        $this->r['existentes'][] = [
            'fila' => $p['fila'], 'ficha' => $f->id, 'criterio' => $criterio, 'nombre' => $p['nombre'], 'cedula' => $p['cedula'],
            'campos' => $campos, 'cargo' => $cargo,
            'cargo_actual' => (string) $f->cargo, 'municipio' => $municipio,
        ];
        $this->notasDeFila($p);
    }

    private function distinto(string $campo, string $excel, string $ficha): bool
    {
        if ($campo === 'barrio') {
            $strip = [BarrioNormalizer::plain($this->mun['nombre'])];

            return BarrioNormalizer::normalize($excel, $strip) !== BarrioNormalizer::normalize($ficha, $strip);
        }

        return TextoExcel::mayusculas($excel) !== TextoExcel::mayusculas($ficha);
    }

    private function crear(array $p): void
    {
        $this->r['crear'][] = ['fila' => $p['fila'], 'datos' => [
            'nombre' => $p['nombre'], 'cedula' => $p['cedula'], 'telefono' => $p['celular']['valor'], 'direccion' => $p['direccion'],
            'barrio' => $p['barrio'], 'profesion' => $p['profesion'], 'fecha_nacimiento' => $p['cumple']['valor'],
            'cargo' => (string) config('lideres_excel.cargo'), 'municipio' => $this->mun['nombre'],
            'geographic_unit_id' => $this->mun['id'], 'provincia' => $this->mun['provincia'],
        ]];
        $this->notasDeFila($p);
    }

    // ---------------------------------------------------------------- resúmenes (solo conteos)

    public static function resumen(array $a): array
    {
        $completan = array_filter($a['existentes'], fn ($e) => $e['campos'] || $e['cargo'] !== null || $e['municipio']);
        $bloquean = array_filter($a['revisar'], fn ($x) => $x['tipo'] === 'bloquea');
        $informan = array_filter($a['revisar'], fn ($x) => $x['tipo'] === 'informa');

        return [
            'filas_leidas' => $a['filas'],
            'filas_vacias_ignoradas' => $a['vacias'],
            'ya_existen (personas)' => count($a['existentes']),
            'ya_existen: se completarian (personas)' => count($completan),
            'ya_existen: campos vacios por llenar' => array_sum(array_map(fn ($e) => count($e['campos']) + ($e['municipio'] ? 1 : 0), $a['existentes'])),
            'ya_existen: se les agregaria el cargo Lider' => count(array_filter($a['existentes'], fn ($e) => $e['cargo'] !== null)),
            'se_crearian' => count($a['crear']),
            'van_a_revisar: filas bloqueadas (no se escribe)' => count(array_unique(array_column($bloquean, 'fila'))),
            'van_a_revisar: filas con nota informativa' => count(array_unique(array_column($informan, 'fila'))),
        ];
    }

    // [motivo => [tipo, total]] ordenado de más a menos.
    public static function motivos(array $a): array
    {
        $out = [];
        foreach ($a['revisar'] as $x) {
            $out[$x['motivo']] ??= [$x['tipo'] === 'bloquea' ? 'bloquea' : 'informa', 0];
            $out[$x['motivo']][1]++;
        }
        uasort($out, fn ($x, $y) => $y[1] <=> $x[1]);

        return $out;
    }

    // ---------------------------------------------------------------- Excel de revisión (datos personales)

    public function escribirRevision(array $a, string $ruta): void
    {
        $libro = new Spreadsheet;
        $hoja = $libro->getActiveSheet();
        $hoja->setTitle('Resumen');
        $filas = [['Concepto', 'Total']];
        foreach (self::resumen($a) as $k => $n) {
            $filas[] = [$k, $n];
        }
        foreach ($a['chequeos'] ?? [] as $k => $n) {
            $filas[] = ['Comprobación: '.$k, $n];
        }
        $filas[] = ['', ''];
        $filas[] = ['Motivo de revisión', 'Total'];
        foreach (self::motivos($a) as $motivo => [$tipo, $n]) {
            $filas[] = [($tipo === 'bloquea' ? 'BLOQUEA · ' : 'Informativa · ').$motivo, $n];
        }
        $filas[] = ['', ''];
        $filas[] = ['Este archivo contiene datos personales: bórralo cuando termines de revisarlo.', ''];
        $this->hoja($hoja, $filas, [60, 14], false);

        $crear = [['Fila', 'Nombre', 'Cédula', 'Celular', 'Dirección', 'Barrio', 'Cumpleaños', 'Profesión / actividad', 'Municipio', 'Cargo']];
        foreach ($a['crear'] as $c) {
            $d = $c['datos'];
            $crear[] = [$c['fila'], $d['nombre'], $d['cedula'], $d['telefono'], $d['direccion'], $d['barrio'], $d['fecha_nacimiento'], $d['profesion'], $d['municipio'], $d['cargo']];
        }
        $this->hoja($libro->createSheet(), $crear, [7, 34, 14, 14, 30, 24, 13, 34, 12, 10], true, 'Se crearían');

        $completar = [['Fila', 'Nombre', 'Cédula', 'Cómo se encontró', 'Campos que se llenarían', 'Cargo actual', 'Cargo nuevo', 'Municipio', 'Id de la ficha']];
        foreach ($a['existentes'] as $e) {
            $completar[] = [$e['fila'], $e['nombre'], $e['cedula'], $e['criterio'], implode(', ', array_keys($e['campos'])), $e['cargo_actual'],
                $e['cargo'] ?? '(ya lo tiene)', $e['municipio'] ? 'se completaría' : '', $e['ficha']];
        }
        $this->hoja($libro->createSheet(), $completar, [7, 34, 14, 14, 36, 24, 24, 16, 38], true, 'Se completarían');

        $revisar = [['Fila', 'Nombre', 'Cédula', 'Efecto', 'Motivo', 'Dato del Excel', 'Dato en la plataforma', 'Id(s) de ficha']];
        foreach ($a['revisar'] as $x) {
            $revisar[] = [$x['fila'], $x['nombre'], $x['cedula'], $x['tipo'] === 'bloquea' ? 'No se escribe' : 'Informativa (el resto se aplica)',
                $x['motivo'], $x['excel'], $x['ficha'], $x['candidatas']];
        }
        $this->hoja($libro->createSheet(), $revisar, [7, 34, 14, 28, 52, 30, 30, 38], true, 'Revisar');

        $libro->setActiveSheetIndex(0);
        (new Xlsx($libro))->save($ruta);
    }

    private function hoja(object $hoja, array $filas, array $anchos, bool $filtro, ?string $titulo = null): void
    {
        if ($titulo) {
            $hoja->setTitle($titulo);
        }
        foreach ($filas as $i => $fila) {
            foreach (array_values($fila) as $j => $v) {
                // Siempre texto: una celda que empieza por «=», «+», «-» o «@» no debe ejecutarse como fórmula.
                $hoja->setCellValueExplicit([$j + 1, $i + 1], (string) ($v ?? ''), DataType::TYPE_STRING);
            }
        }
        foreach ($anchos as $j => $ancho) {
            $hoja->getColumnDimensionByColumn($j + 1)->setWidth($ancho);
        }
        $ultima = $hoja->getHighestColumn();
        $estilo = $hoja->getStyle("A1:{$ultima}1");
        $estilo->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $estilo->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('003B71');
        $estilo->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
        $hoja->freezePane('A2');
        if ($filtro && count($filas) > 1) {
            $hoja->setAutoFilter("A1:{$ultima}".count($filas));
        }
    }

    // ---------------------------------------------------------------- aplicar

    // Escribe por lotes (una transacción por lote; una falla la deshace y se propaga). Idempotente: lo que ya está lleno no se toca.
    public function aplicar(array $a, string $campaignId, string $marca, string $archivo): array
    {
        $cuenta = $this->cuentaVacia();
        $operaciones = [];
        foreach ($a['existentes'] as $e) {
            if ($e['campos'] || $e['cargo'] !== null || $e['municipio']) {
                $operaciones[] = ['completar', $e];
            }
        }
        foreach ($a['crear'] as $c) {
            $operaciones[] = ['crear', $c];
        }

        $mun = $a['municipio'];
        foreach (array_chunk($operaciones, max(1, (int) config('lideres_excel.lote'))) as $lote) {
            $parcial = DB::transaction(function () use ($lote, $campaignId, $marca, $archivo, $mun) {
                $c = $this->cuentaVacia();
                foreach ($lote as [$tipo, $op]) {
                    $ahora = now()->toDateTimeString();
                    $r = $tipo === 'completar'
                        ? $this->completar($op, $campaignId, $marca, $mun, $ahora)
                        : $this->insertar($op, $campaignId, $marca, $archivo, $ahora);
                    foreach ($r as $k => $n) {
                        $c[$k] += $n;
                    }
                }

                return $c;
            });
            foreach ($parcial as $k => $n) {
                $cuenta[$k] += $n;
            }
        }

        return $cuenta;
    }

    private function cuentaVacia(): array
    {
        return ['personas_completadas' => 0, 'campos_llenados' => 0, 'cargos_agregados' => 0, 'municipios_completados' => 0, 'creadas' => 0, 'cambiaron_mientras_tanto' => 0];
    }

    private function completar(array $e, string $campaignId, string $marca, array $mun, string $ahora): array
    {
        $c = $this->cuentaVacia();
        $f = DB::table('lideres')->where('id', $e['ficha'])->where('campaign_id', $campaignId)->lockForUpdate()->first();
        // Se vuelve a mirar con la fila bloqueada: alguien pudo cambiarla o desactivarla desde el análisis.
        if (! $f || $this->inactiva($f)) {
            $c['cambiaron_mientras_tanto']++;

            return $c;
        }
        $upd = [];
        $nulos = [];
        $vacios = [];
        foreach ($e['campos'] as $campo => $valor) {
            if (! self::vacio($f->$campo)) {
                continue;
            }
            if ($campo === 'telefono' && $this->esContacto($f->id, (string) $valor)) {
                continue;
            }
            if ($campo === 'cedula' && DB::table('lideres')->where('campaign_id', $campaignId)->where('cedula', $valor)->where('id', '!=', $f->id)->exists()) {
                continue;
            }
            $upd[$campo] = $valor;
            if ($f->$campo === null) {
                $nulos[] = $campo;
            } else {
                $vacios[] = $campo;
            }
        }
        $meta = ['marca' => $marca, 'marcado_en' => $ahora, 'creada' => false];
        $textoMun = TextoExcel::mayusculas((string) $f->municipio);
        if ($e['municipio'] && self::vacio($f->geographic_unit_id) && ($textoMun === '' || $textoMun === TextoExcel::mayusculas($mun['nombre']))) {
            $upd['geographic_unit_id'] = $mun['id'];
            $meta['municipio_previo'] = $f->municipio;
            $meta['provincia_previo'] = $f->provincia;
            if (self::vacio($f->municipio)) {
                $upd['municipio'] = $mun['nombre'];
            }
            if (self::vacio($f->provincia) && $mun['provincia']) {
                $upd['provincia'] = $mun['provincia'];
            }
            $c['municipios_completados']++;
        }
        $cargo = self::agregarCargo($f->cargo, (string) config('lideres_excel.cargo'));
        if ($cargo !== null && ! self::cargoLargo($cargo)) {
            $upd['cargo'] = $cargo;
            $meta['cargo_previo'] = $f->cargo;
            $c['cargos_agregados']++;
        }
        if (! $upd) {
            return $this->cuentaVacia();
        }
        DB::table('lideres')->where('id', $f->id)->update($upd + ['updated_at' => $ahora]);
        AuditLog::create([
            'user_id' => null, 'action' => self::ACCION, 'entity_type' => 'votante', 'entity_id' => $f->id,
            'metadata' => $meta + ['campos' => array_values(array_diff(array_keys($upd), ['updated_at'])), 'previo_nulos' => $nulos, 'previo_vacios' => $vacios],
        ]);
        $c['personas_completadas'] = 1;
        $c['campos_llenados'] = count($nulos) + count($vacios);

        return $c;
    }

    private function insertar(array $n, string $campaignId, string $marca, string $archivo, string $ahora): array
    {
        $c = $this->cuentaVacia();
        $d = $n['datos'];
        if (DB::table('lideres')->where('campaign_id', $campaignId)->where('cedula', $d['cedula'])->exists()) {
            $c['cambiaron_mientras_tanto']++;

            return $c;
        }
        $id = (string) Str::uuid();
        $meta = ['lideres_excel' => ['marca' => $marca, 'archivo' => basename($archivo), 'fecha' => substr($ahora, 0, 10), 'fila' => $n['fila']]];
        DB::table('lideres')->insert($d + [
            'id' => $id, 'campaign_id' => $campaignId, 'tipo' => 'directorio', 'is_active' => true, 'es_lider' => false, 'votos' => 0,
            'origen' => self::ORIGEN, 'origen_meta' => json_encode($meta), 'created_at' => $ahora, 'updated_at' => $ahora,
        ]);
        AuditLog::create([
            'user_id' => null, 'action' => self::ACCION, 'entity_type' => 'votante', 'entity_id' => $id,
            'metadata' => ['marca' => $marca, 'marcado_en' => $ahora, 'creada' => true, 'campos' => array_keys(array_filter($d, fn ($v) => $v !== null))],
        ]);
        $c['creadas'] = 1;

        return $c;
    }

    // ---------------------------------------------------------------- reversa

    // Deshace una carga por su marca: borra las fichas que creó (solo si siguen intactas y sin referencias) y devuelve a
    // vacío lo que llenó en las demás (solo si nadie las guardó desde entonces). $apply false solo cuenta.
    public function revertir(string $marca, bool $apply, string $campaignId): array
    {
        $cuenta = ['completadas_revertidas' => 0, 'tocadas_despues_conservadas' => 0, 'creadas_borradas' => 0, 'creadas_conservadas' => 0,
            'ya_no_existen' => 0, 'de_otra_campana_omitidas' => 0];
        $this->comprobarEsquema();
        $filas = DB::table('audit_logs')->where('action', self::ACCION)->get()
            ->filter(fn ($x) => (json_decode((string) $x->metadata, true)['marca'] ?? null) === $marca);

        foreach ($filas as $fila) {
            $meta = json_decode((string) $fila->metadata, true);
            $f = DB::table('lideres')->where('id', $fila->entity_id)->first();
            if (! $f) {
                $cuenta['ya_no_existen']++;
            } elseif ($f->campaign_id !== $campaignId) {
                $cuenta['de_otra_campana_omitidas']++;
            } elseif ($meta['creada'] ?? false) {
                $this->creadaSinCambios($f, $marca, $apply) ? $cuenta['creadas_borradas']++ : $cuenta['creadas_conservadas']++;
            } elseif ((string) $f->updated_at !== (string) ($meta['marcado_en'] ?? null)) {
                $cuenta['tocadas_despues_conservadas']++;
            } else {
                $cuenta['completadas_revertidas']++;
                if ($apply) {
                    DB::transaction(function () use ($f, $meta, $marca) {
                        $upd = [];
                        foreach ($meta['previo_nulos'] ?? [] as $campo) {
                            $upd[$campo] = null;
                        }
                        foreach ($meta['previo_vacios'] ?? [] as $campo) {
                            $upd[$campo] = '';
                        }
                        if (array_key_exists('cargo_previo', $meta)) {
                            $upd['cargo'] = $meta['cargo_previo'];
                        }
                        if (array_key_exists('municipio_previo', $meta)) {
                            $upd += ['geographic_unit_id' => null, 'municipio' => (string) $meta['municipio_previo'], 'provincia' => $meta['provincia_previo']];
                        }
                        DB::table('lideres')->where('id', $f->id)->update($upd + ['updated_at' => now()->toDateTimeString()]);
                        AuditLog::create(['user_id' => null, 'action' => self::ACCION_REVERSA, 'entity_type' => 'votante', 'entity_id' => $f->id,
                            'metadata' => ['marca' => $marca, 'campos' => array_keys($upd)]]);
                    });
                }
            }
        }

        return $cuenta;
    }

    private function creadaSinCambios(object $f, string $marca, bool $borrar): bool
    {
        $meta = json_decode((string) ($f->origen_meta ?? ''), true)['lideres_excel'] ?? [];
        if (($f->origen ?? null) !== self::ORIGEN || ($meta['marca'] ?? null) !== $marca || (string) $f->updated_at !== (string) $f->created_at) {
            return false;
        }
        foreach (MergeLideres::references() as [$tabla, $columna]) {
            if ($tabla !== 'lider_contactos' && Schema::hasTable($tabla) && DB::table($tabla)->where($columna, $f->id)->exists()) {
                return false;
            }
        }
        if ($f->cedula && DB::table('lideres')->where('referente_documento', $f->cedula)->where('campaign_id', $f->campaign_id)->exists()) {
            return false;
        }
        if (Schema::hasTable('lider_contactos') && DB::table('lider_contactos')->where('lider_id', $f->id)->exists()) {
            return false;
        }
        if ($borrar) {
            DB::table('lideres')->where('id', $f->id)->delete();
        }

        return true;
    }
}
