<?php

namespace App\Services\Funcionarios;

use App\Actions\Votantes\MergeLideres;
use App\Models\AuditLog;
use App\Services\Alcance\ImportadorAlcanceExcel;
use App\Services\Alcance\TextoExcel;
use App\Support\Cedula;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;

// votantes:marcar-funcionarios: marks as «Funcionario» (lideres.funcionario) the people of an Excel who are fichas of the
// campaign, and creates the ficha of those who are nowhere. By cédula first (digits only); by name AND phone only for rows
// without a cédula or whose cédula is not registered; anything that looks like somebody (alike name, same phone, same name,
// another cédula) is reported, never applied and never created. Ex-funcionarios, inactive and deceased fichas are left as they
// are. The match is one pass over the campaign's fichas (hash lookups).
class MarcadorFuncionarios
{
    public const ACCION = 'FUNCIONARIOS_EXCEL';

    public const ACCION_REVERSA = 'FUNCIONARIOS_EXCEL_REVERSA';

    public const ORIGEN = 'excel_funcionarios';

    public const MAX_CANDIDATAS = 3;

    public const SIMILITUD_MIN = 0.5;

    // id => cédula digits ('' when it has none)
    private array $cedulaDe = [];

    private array $porCedula = [];

    private array $porClave = [];

    private array $porTelefono = [];

    private array $porPalabra = [];

    private array $claveDe = [];

    private array $columnas = [];

    public function __construct(private readonly ImportadorAlcanceExcel $alcance) {}

    private function col(string $columna): bool
    {
        return $this->columnas[$columna] ??= Schema::hasColumn('lideres', $columna);
    }

    // ---------------------------------------------------------------- reading

    // [['fila', 'cedula' (digits or ''), 'nombre', 'contacto', 'perfil', 'entidad', 'programa', 'municipio_laboral', 'municipio',
    //   'provincia', 'barrio', 'direccion']] of the sheet.
    public function leer(string $archivo, string $hoja = 'Activos'): array
    {
        if (! is_file($archivo)) {
            throw new RuntimeException('No existe el archivo.');
        }
        $reader = IOFactory::createReaderForFile($archivo);
        $reader->setReadDataOnly(true);
        $libro = $reader->load($archivo);
        $sheet = null;
        foreach ($libro->getSheetNames() as $nombre) {
            if (TextoExcel::mayusculas($nombre) === TextoExcel::mayusculas($hoja)) {
                $sheet = $libro->getSheetByName($nombre);
            }
        }
        if (! $sheet) {
            throw new RuntimeException("No hay una hoja {$hoja} en el archivo.");
        }

        $columnas = null;
        $filas = [];
        foreach ($sheet->toArray(null, true, true, false) as $i => $row) {
            if ($columnas === null) {
                $mapa = [];
                foreach ($row as $c => $valor) {
                    $mapa[TextoExcel::mayusculas((string) $valor)] = $c;
                }
                if (isset($mapa['CEDULA'], $mapa['NOMBRE'])) {
                    $columnas = $mapa;
                }

                continue;
            }
            $celda = fn (string $col) => isset($columnas[$col]) ? TextoExcel::arreglar((string) ($row[$columnas[$col]] ?? '')) : '';
            $nombre = $celda('NOMBRE');
            $cedula = self::cedulaDigitos($celda('CEDULA'));
            if ($nombre === '' && $cedula === '') {
                continue;
            }
            $filas[] = [
                'fila' => $i + 1, 'cedula' => $cedula, 'nombre' => $nombre, 'contacto' => $celda('CONTACTO'), 'perfil' => $celda('PERFIL'),
                'entidad' => $celda('ENTIDAD'), 'programa' => $celda('PROGRAMA'), 'municipio_laboral' => $celda('MUNICIPIO LABORAL'),
                'municipio' => $celda('MUNICIPIO POLITICO'), 'provincia' => $celda('PROVINCIA'), 'barrio' => $celda('BARRIO'), 'direccion' => $celda('DIRECCION'),
            ];
        }
        if ($columnas === null) {
            throw new RuntimeException('La hoja no tiene las columnas CEDULA y NOMBRE.');
        }

        return $filas;
    }

    // «90.000.099», «90000099», «90000099.0», « 90 000 099 » -> «90000099». Not a cédula (empty): letters («PE1234567», a
    // passport), scientific notation, fewer than 5 or more than 11 digits.
    public static function cedulaDigitos(string $valor): string
    {
        $valor = trim(TextoExcel::arreglar($valor));
        if (preg_match('/^\d+\.0+$/', $valor)) {
            $valor = explode('.', $valor)[0];
        }
        if (preg_match('/[A-Za-z]/', $valor)) {
            return '';
        }
        $digitos = preg_replace('/\D/', '', $valor);

        return strlen($digitos) >= 5 && strlen($digitos) <= 11 ? $digitos : '';
    }

    // ---------------------------------------------------------------- the campaign's fichas

    private function indexar(string $campaignId): void
    {
        $this->cedulaDe = $this->porCedula = $this->porClave = $this->porTelefono = $this->porPalabra = $this->claveDe = [];
        DB::table('lideres')->where('campaign_id', $campaignId)->select('id', 'nombre', 'cedula', 'telefono')->orderBy('id')
            ->chunkById(5000, function ($bloque) {
                foreach ($bloque as $f) {
                    $cedula = Cedula::normalize($f->cedula);
                    $cedula = $cedula !== null && ctype_digit($cedula) ? $cedula : '';
                    $this->cedulaDe[$f->id] = $cedula;
                    if ($cedula !== '') {
                        $this->porCedula[$cedula][] = $f->id;
                    }
                    $clave = TextoExcel::clave($f->nombre);
                    $this->claveDe[$f->id] = $clave;
                    $this->porClave[$clave][] = $f->id;
                    foreach (explode(' ', $clave) as $palabra) {
                        if ($palabra !== '') {
                            $this->porPalabra[$palabra][] = $f->id;
                        }
                    }
                    foreach (TextoExcel::telefonos($f->telefono) as $tel) {
                        $this->porTelefono[$tel][] = $f->id;
                    }
                }
            }, 'id');
        if (Schema::hasTable('lider_contactos')) {
            DB::table('lider_contactos as c')->join('lideres as l', 'l.id', '=', 'c.lider_id')->where('l.campaign_id', $campaignId)
                ->select('c.id', 'c.lider_id', 'c.valor')->orderBy('c.id')->chunkById(5000, function ($bloque) {
                    foreach ($bloque as $c) {
                        if (! str_contains((string) $c->valor, '@')) {
                            foreach (TextoExcel::telefonos($c->valor) as $tel) {
                                $this->porTelefono[$tel][] = $c->lider_id;
                            }
                        }
                    }
                }, 'c.id', 'id');
        }
    }

    // ---------------------------------------------------------------- analysis (read only)

    public function analizar(string $archivo, string $campaignId, string $hoja = 'Activos'): array
    {
        $filas = $this->leer($archivo, $hoja);

        // The same cédula in two rows is one person (the first row's data); with ANOTHER name it is a doubt, not a second ficha.
        // Rows without cédula are one person when name and phones are the same.
        $personas = [];
        $dudosasExcel = [];
        foreach ($filas as $fila) {
            $telefonos = TextoExcel::telefonos($fila['contacto']);
            $clave = TextoExcel::clave($fila['nombre']);
            $llave = $fila['cedula'] !== '' ? 'c:'.$fila['cedula'] : 'n:'.$clave.'|'.implode(',', array_slice($telefonos, 0, 5));
            $persona = $fila + ['clave' => $clave, 'telefonos' => $telefonos, 'filas' => [$fila['fila']]];
            if (isset($personas[$llave])) {
                if ($fila['cedula'] !== '' && $clave !== $personas[$llave]['clave']) {
                    $dudosasExcel[] = ['persona' => $persona, 'razon' => 'misma cédula con otro nombre en el Excel', 'candidatas' => []];

                    continue;
                }
                $personas[$llave]['filas'][] = $fila['fila'];
                $personas[$llave]['telefonos'] = array_values(array_unique([...$personas[$llave]['telefonos'], ...$telefonos]));

                continue;
            }
            $personas[$llave] = $persona;
        }

        $this->indexar($campaignId);
        $r = ['filas' => count($filas), 'cedulas' => count(array_unique(array_filter(array_column($filas, 'cedula')))),
            'confirmadas' => [], 'dudosas' => $dudosasExcel, 'nuevas' => []];
        $porFicha = [];
        foreach ($personas as $p) {
            $c = $this->clasificar($p);
            if ($c['tipo'] === 'confirmada') {
                if (isset($porFicha[$c['ficha']])) {
                    $porFicha[$c['ficha']]['personas'][] = $p;

                    continue;
                }
                $porFicha[$c['ficha']] = ['ficha' => $c['ficha'], 'criterio' => $c['criterio'], 'personas' => [$p]];
            } elseif ($c['tipo'] === 'dudosa') {
                $r['dudosas'][] = ['persona' => $p, 'razon' => $c['razon'], 'candidatas' => $c['candidatas']];
            } else {
                $r['nuevas'][] = ['persona' => $p];
            }
        }
        $this->detallar($porFicha, $r);
        $this->prepararNuevas($r, $campaignId);
        $r['dudosas_datos'] = $this->datosCandidatas($r['dudosas']);
        $this->cedulaDe = $this->porCedula = $this->porClave = $this->porTelefono = $this->porPalabra = $this->claveDe = [];

        return $r;
    }

    private function clasificar(array $p): array
    {
        if ($p['cedula'] !== '') {
            $ids = $this->porCedula[$p['cedula']] ?? [];
            if (count($ids) === 1) {
                // The cédula is of ONE ficha: but it is that person only if the name is not another one.
                if ($p['clave'] !== '' && ! self::nombreCompatible($p['clave'], $this->claveDe[$ids[0]])) {
                    return ['tipo' => 'dudosa', 'razon' => 'cédula coincide, nombre distinto', 'candidatas' => $ids];
                }

                return ['tipo' => 'confirmada', 'ficha' => $ids[0], 'criterio' => 'cedula'];
            }
            if (count($ids) > 1) {
                return ['tipo' => 'dudosa', 'razon' => 'varias fichas con esa cédula', 'candidatas' => array_slice($ids, 0, self::MAX_CANDIDATAS)];
            }
        }

        // Not by cédula: the same words in the name AND the same phone, in ONE ficha.
        $exactas = $p['clave'] === '' ? [] : ($this->porClave[$p['clave']] ?? []);
        $porTelefono = [];
        foreach ($p['telefonos'] as $tel) {
            foreach ($this->porTelefono[$tel] ?? [] as $id) {
                $porTelefono[$id] = true;
            }
        }
        $porTelefono = array_keys($porTelefono);
        $ambas = array_values(array_intersect($exactas, $porTelefono));

        if (count($ambas) === 1) {
            $cedulaFicha = $this->cedulaDe[$ambas[0]] ?? '';
            // The ficha has ANOTHER cédula than the Excel's: not the same person until someone says so.
            if ($p['cedula'] !== '' && $cedulaFicha !== '' && $cedulaFicha !== $p['cedula']) {
                return ['tipo' => 'dudosa', 'razon' => 'mismo nombre y teléfono pero otra cédula', 'candidatas' => $ambas];
            }

            return ['tipo' => 'confirmada', 'ficha' => $ambas[0], 'criterio' => 'nombre+teléfono'];
        }
        $parecidas = $this->parecidas($p['clave']);
        $todas = array_values(array_unique([...$ambas, ...$exactas, ...$porTelefono, ...$parecidas]));
        if (! $todas) {
            // Nowhere: a new ficha, if there is a name to give it.
            return $p['clave'] === ''
                ? ['tipo' => 'dudosa', 'razon' => 'fila sin nombre', 'candidatas' => []]
                : ['tipo' => 'nueva'];
        }
        $razon = match (true) {
            count($ambas) > 1 => 'varias fichas posibles',
            $exactas && ! $porTelefono => 'mismo nombre con teléfono distinto o sin teléfono',
            $porTelefono && ! $exactas && ! $parecidas => 'mismo teléfono con otro nombre',
            ! $exactas && ! $porTelefono => 'nombre parecido sin teléfono ni cédula',
            default => 'varias fichas posibles',
        };

        return ['tipo' => 'dudosa', 'razon' => $razon, 'candidatas' => array_slice($todas, 0, self::MAX_CANDIDATAS)];
    }

    // Two names (keys: their words sorted) that can be the same person: at least one significant word in common AND a similarity of 0.4
    // (pg_trgm's measure) or the words of one inside the other.
    public static function nombreCompatible(string $a, string $b): bool
    {
        $pa = $a === '' ? [] : explode(' ', $a);
        $pb = $b === '' ? [] : explode(' ', $b);
        if (! array_intersect($pa, $pb)) {
            return false;
        }

        return ! array_diff($pa, $pb) || ! array_diff($pb, $pa) || TextoExcel::similitud($a, $b) >= 0.4;
    }

    // The fichas that share one of the rarest words of a name: the postings of the two rarest words THAT HAVE ONE (a misspelled word has
    // none: the next one is used), skipping the very common ones (20.000 fichas or more) unless nothing else is left.
    private function candidatas(array $palabras): array
    {
        usort($palabras, fn ($a, $b) => count($this->porPalabra[$a] ?? []) <=> count($this->porPalabra[$b] ?? []));
        $candidatas = [];
        $usadas = 0;
        foreach ($palabras as $palabra) {
            $lista = $this->porPalabra[$palabra] ?? [];
            if (! $lista || count($lista) >= 20000) {
                continue;
            }
            foreach ($lista as $id) {
                $candidatas[$id] = true;
            }
            if (++$usadas === 2) {
                break;
            }
        }
        if (! $candidatas) {
            // Only very common words: the least common one, so that a doubt is not missed.
            foreach ($palabras as $palabra) {
                if (! empty($this->porPalabra[$palabra]) && count($this->porPalabra[$palabra]) < 60000) {
                    return array_flip($this->porPalabra[$palabra]);
                }
            }
        }

        return $candidatas;
    }

    // Fichas whose name looks like this one without being it: similarity >= 0.5 (pg_trgm's measure) or the words of one inside the other
    // (at least two). Looked up through the postings of the rarest words, never by scanning every ficha.
    private function parecidas(string $clave): array
    {
        $palabras = $clave === '' ? [] : explode(' ', $clave);
        if (! $palabras) {
            return [];
        }
        usort($palabras, fn ($a, $b) => count($this->porPalabra[$a] ?? []) <=> count($this->porPalabra[$b] ?? []));
        $candidatas = $this->candidatas($palabras);
        // Two words (or one): ONE word in common and a similarity of 0.5 is already a doubt (a typo is a duplicate).
        $minimo = count($palabras) <= 2 ? 1 : 2;
        $out = [];
        foreach (array_keys($candidatas) as $id) {
            $otra = explode(' ', $this->claveDe[$id]);
            $comunes = count(array_intersect($palabras, $otra));
            if ($comunes < $minimo) {
                continue;
            }
            $contenido = $comunes >= 2 && ($comunes === count($palabras) || $comunes === count($otra));
            if ($contenido || TextoExcel::similitud($clave, $this->claveDe[$id]) >= self::SIMILITUD_MIN) {
                $out[$id] = true;
            }
        }

        return array_keys($out);
    }

    // The state of each confirmed ficha: omitted (ex-funcionario, inactive, deceased), already funcionario, or to mark.
    private function detallar(array $porFicha, array &$r): void
    {
        $fichas = [];
        $cols = array_values(array_filter(['funcionario', 'exfuncionario', 'fallecido'], fn ($c) => $this->col($c)));
        foreach (array_chunk(array_keys($porFicha), 500) as $bloque) {
            foreach (DB::table('lideres')->whereIn('id', $bloque)->get(['id', 'is_active', 'nombre', 'municipio', ...$cols]) as $f) {
                $fichas[$f->id] = $f;
            }
        }
        foreach ($porFicha as $id => $c) {
            $f = $fichas[$id] ?? null;
            if (! $f) {
                continue;
            }
            $motivo = match (true) {
                (bool) ($f->fallecido ?? false) => 'fallecida',
                (bool) ($f->exfuncionario ?? false) => 'exfuncionario',
                ! $f->is_active => 'inactiva',
                default => null,
            };
            $estado = $motivo ? 'omitida' : (($f->funcionario ?? false) ? 'ya era' : 'por marcar');
            $r['confirmadas'][] = ['ficha' => $id, 'criterio' => $c['criterio'], 'personas' => $c['personas'], 'estado' => $estado, 'motivo' => $motivo,
                'nombre_ficha' => $f->nombre, 'municipio_ficha' => $f->municipio];
        }
    }

    // What each new ficha will have: the data of the Excel normalized, the municipio resolved. A cédula that is already in another
    // campaign (the cédula is unique) is a doubt, not a new ficha.
    private function prepararNuevas(array &$r, string $campaignId): void
    {
        if (! $r['nuevas']) {
            return;
        }
        $municipios = $this->alcance->municipios();

        // A name that is not a person's (a vacancy, «N/A», one word, free text, broken encoding) is never a ficha.
        $validas = [];
        foreach ($r['nuevas'] as $n) {
            if (self::nombreValidoParaCrear($n['persona']['nombre'])) {
                $validas[] = $n;
            } else {
                $r['dudosas'][] = ['persona' => $n['persona'], 'razon' => 'nombre no válido para crear', 'candidatas' => []];
            }
        }

        // The same person in several rows of the Excel (same words in the name, or the same phone with compatible names) is ONE ficha:
        // the row with cédula (or the first) is created, the others are doubts.
        $grupos = [];
        foreach ($validas as $n) {
            $p = $n['persona'];
            $destino = null;
            foreach ($grupos as $g => $miembros) {
                foreach ($miembros as $m) {
                    $q = $m['persona'];
                    if ($q['clave'] === $p['clave'] || (array_intersect($q['telefonos'], $p['telefonos']) && self::nombreCompatible($q['clave'], $p['clave']))) {
                        $destino = $g;
                        break 2;
                    }
                }
            }
            $destino === null ? $grupos[] = [$n] : $grupos[$destino][] = $n;
        }
        $unicas = [];
        foreach ($grupos as $miembros) {
            usort($miembros, fn ($a, $b) => ($b['persona']['cedula'] !== '') <=> ($a['persona']['cedula'] !== ''));
            $unicas[] = $miembros[0];
            foreach (array_slice($miembros, 1) as $repetida) {
                $r['dudosas'][] = ['persona' => $repetida['persona'], 'razon' => 'misma persona repetida en el Excel', 'candidatas' => []];
            }
        }

        $cedulas = array_values(array_filter(array_map(fn ($n) => self::cedulaValida($n['persona']['cedula']), $unicas)));
        $ocupadas = [];
        foreach (array_chunk($cedulas, 500) as $bloque) {
            foreach (DB::table('lideres')->whereIn('cedula', $bloque)->pluck('cedula') as $c) {
                $ocupadas[$c] = true;
            }
        }
        $nuevas = [];
        foreach ($unicas as $n) {
            $p = $n['persona'];
            $cedula = self::cedulaValida($p['cedula']);
            if ($cedula !== null && isset($ocupadas[$cedula])) {
                $r['dudosas'][] = ['persona' => $p, 'razon' => 'cédula en otra campaña', 'candidatas' => []];

                continue;
            }
            $mun = $p['municipio'] === '' || TextoExcel::sospechoso($p['municipio']) ? null : ($municipios[TextoExcel::municipio($p['municipio'])] ?? null);
            $nuevas[] = ['persona' => $p, 'cedula' => $cedula, 'municipio' => $mun, 'ficha' => $this->datosFicha($p, $cedula, $mun), 'similar' => $this->masParecida($p['clave'])];
        }
        $r['nuevas'] = $nuevas;
    }

    // At least two words (one word is not a name), no free text, no digits, no broken encoding, not a placeholder.
    public static function nombreValidoParaCrear(string $nombre): bool
    {
        if (TextoExcel::nombreLibre($nombre) || TextoExcel::sospechoso($nombre) || preg_match('/\d|\x{FFFD}/u', $nombre)) {
            return false;
        }
        $palabras = TextoExcel::palabras($nombre);
        $texto = implode(' ', TextoExcel::palabras($nombre));
        $vacios = ['VACANTE', 'N A', 'NA', 'N', 'SIN NOMBRE', 'NO APLICA', 'TBD', 'NO REGISTRA', 'NINGUNO', 'NINGUNA', 'POR DEFINIR', 'PENDIENTE'];

        return count($palabras) >= 2 && ! in_array(TextoExcel::mayusculas($nombre), $vacios, true) && ! in_array($texto, $vacios, true)
            && ! array_intersect($palabras, ['VACANTE', 'TBD']);
    }

    // The existing ficha (id | nombre) most alike to a new name, when the similarity is 0.3 or more: so it can be seen if it duplicates.
    private function masParecida(string $clave): ?string
    {
        $palabras = $clave === '' ? [] : explode(' ', $clave);
        $candidatas = $this->candidatas($palabras);
        $mejor = null;
        $max = 0.3;
        foreach (array_keys($candidatas) as $id) {
            $sim = TextoExcel::similitud($clave, $this->claveDe[$id]);
            if ($sim >= $max) {
                [$mejor, $max] = [$id, $sim];
            }
        }
        if ($mejor === null) {
            return null;
        }
        $f = DB::table('lideres')->where('id', $mejor)->first(['id', 'nombre']);

        return $f ? $f->id.' | '.$f->nombre : null;
    }

    // 5 to 11 digits, or none.
    private static function cedulaValida(string $digitos): ?string
    {
        return strlen($digitos) >= 5 && strlen($digitos) <= 11 ? $digitos : null;
    }

    private function datosFicha(array $p, ?string $cedula, ?array $mun): array
    {
        $limpio = fn (string $v) => ($v = trim(preg_replace('/\s+/u', ' ', TextoExcel::arreglar($v)))) === '' ? null : $v;
        $partes = array_filter([
            'Funcionario 2.º semestre 2026',
            $limpio($p['perfil']) ? 'Perfil: '.$limpio($p['perfil']) : null,
            $limpio($p['entidad']) ? 'Entidad: '.$limpio($p['entidad']) : null,
            $limpio($p['programa']) ? 'Programa: '.$limpio($p['programa']) : null,
            $limpio($p['municipio_laboral']) ? 'Municipio laboral: '.$limpio($p['municipio_laboral']) : null,
        ]);
        $telefonos = $p['telefonos'];

        return [
            'nombre' => mb_strtoupper(trim(preg_replace('/\s+/u', ' ', TextoExcel::arreglar($p['nombre'])))),
            'cedula' => $cedula,
            'telefono' => $telefonos[0] ?? null,
            'contactos' => array_slice($telefonos, 1),
            'municipio' => $mun['nombre'] ?? '',
            'geographic_unit_id' => $mun['id'] ?? null,
            'provincia' => $mun ? ($mun['provincia'] ?? null) : $limpio($p['provincia']),
            'barrio' => $limpio($p['barrio']),
            'direccion' => $limpio($p['direccion']),
            // PERFIL is the person's trade, not a political cargo: only a catalog cargo is kept as cargo.
            'cargo' => $limpio($p['perfil']) ? $this->alcance->cargoDeCatalogo($p['perfil']) : null,
            'observacion' => Str::limit(implode(' · ', $partes), 480, ''),
        ];
    }

    public static function resumen(array $a): array
    {
        $estados = array_count_values(array_column($a['confirmadas'], 'estado'));

        return [
            'filas_excel' => $a['filas'],
            'cedulas_distintas' => $a['cedulas'],
            'confirmadas_cedula' => count(array_filter($a['confirmadas'], fn ($c) => $c['criterio'] === 'cedula')),
            'confirmadas_nombre_telefono' => count(array_filter($a['confirmadas'], fn ($c) => $c['criterio'] === 'nombre+teléfono')),
            'ya_eran' => $estados['ya era'] ?? 0,
            'por_marcar' => $estados['por marcar'] ?? 0,
            'omitidas' => $estados['omitida'] ?? 0,
            'dudosas' => count($a['dudosas']),
            'creadas' => count($a['nuevas']),
            'creadas_sin_municipio' => count(array_filter($a['nuevas'], fn ($n) => $n['municipio'] === null)),
        ];
    }

    // ---------------------------------------------------------------- apply

    // Marks funcionario = true and creates the new fichas (funcionario = true), one transaction per ficha, idempotent.
    public function aplicar(array $analisis, string $campaignId, string $marca, string $archivo): array
    {
        $cuenta = ['marcadas' => 0, 'cambiaron_mientras_tanto' => 0, 'creadas' => 0, 'creadas_sin_municipio' => 0];
        $ahora = now()->toDateTimeString();
        foreach ($analisis['confirmadas'] as $c) {
            if ($c['estado'] !== 'por marcar') {
                continue;
            }
            $hecho = DB::transaction(function () use ($c, $campaignId, $marca, $ahora) {
                $f = DB::table('lideres')->where('id', $c['ficha'])->where('campaign_id', $campaignId)->lockForUpdate()->first();
                // Re-checked under the lock: somebody may have changed it since the analysis.
                if (! $f || ! $f->is_active || $f->funcionario || ($this->col('exfuncionario') && $f->exfuncionario) || ($this->col('fallecido') && $f->fallecido)) {
                    return false;
                }
                DB::table('lideres')->where('id', $f->id)->update(['funcionario' => true, 'updated_at' => $ahora]);
                AuditLog::create([
                    'user_id' => null, 'action' => self::ACCION, 'entity_type' => 'votante', 'entity_id' => $f->id,
                    'metadata' => ['marca' => $marca, 'marcado_en' => $ahora],
                    'before_state' => ['funcionario' => false], 'after_state' => ['funcionario' => true],
                ]);

                return true;
            });
            $hecho ? $cuenta['marcadas']++ : $cuenta['cambiaron_mientras_tanto']++;
        }

        foreach ($analisis['nuevas'] as $n) {
            DB::transaction(function () use ($n, $campaignId, $marca, $archivo, $ahora) {
                $id = $this->crearFicha($n, $campaignId, $marca, $archivo, $ahora);
                AuditLog::create([
                    'user_id' => null, 'action' => self::ACCION, 'entity_type' => 'votante', 'entity_id' => $id,
                    'metadata' => ['marca' => $marca, 'marcado_en' => $ahora, 'creada' => true],
                    'before_state' => null, 'after_state' => ['funcionario' => true],
                ]);
            });
            $cuenta['creadas']++;
            $cuenta['creadas_sin_municipio'] += $n['municipio'] === null ? 1 : 0;
        }

        return $cuenta;
    }

    private function crearFicha(array $n, string $campaignId, string $marca, string $archivo, string $ahora): string
    {
        $id = (string) Str::uuid();
        $d = $n['ficha'];
        $meta = ['funcionarios_excel' => ['marca' => $marca, 'archivo' => basename($archivo), 'fecha' => substr($ahora, 0, 10),
            'filas' => $n['persona']['filas'], 'contactos' => count($d['contactos'])]];
        $datos = [
            'id' => $id, 'campaign_id' => $campaignId, 'nombre' => $d['nombre'], 'cedula' => $d['cedula'], 'telefono' => $d['telefono'],
            'municipio' => $d['municipio'], 'geographic_unit_id' => $d['geographic_unit_id'], 'provincia' => $d['provincia'],
            'barrio' => $d['barrio'], 'direccion' => $d['direccion'], 'cargo' => $d['cargo'], 'observacion' => $d['observacion'],
            'tipo' => 'directorio', 'is_active' => true, 'funcionario' => true, 'es_lider' => false, 'votos' => 0,
            'origen' => self::ORIGEN, 'origen_meta' => json_encode($meta, JSON_UNESCAPED_UNICODE),
            'migracion_flags' => $d['geographic_unit_id'] === null ? json_encode(['sin_municipio' => true]) : null,
            'created_at' => $ahora, 'updated_at' => $ahora,
        ];
        foreach (array_keys($datos) as $columna) {
            if (! $this->col($columna)) {
                unset($datos[$columna]);
            }
        }
        DB::table('lideres')->insert($datos);
        if (Schema::hasTable('lider_contactos')) {
            foreach ($d['contactos'] as $extra) {
                DB::table('lider_contactos')->insert(['id' => (string) Str::uuid(), 'lider_id' => $id, 'tipo' => 'celular', 'valor' => $extra,
                    'principal' => false, 'estado' => 'activo', 'created_at' => $ahora, 'updated_at' => $ahora]);
            }
        }

        return $id;
    }

    // Undoes a load: funcionario = false ONLY on the fichas that load marked, of the campaign, that are still as it left them
    // (nobody saved them since); the fichas it CREATED are deleted only while they are as created (never edited, no references).
    // $apply false only counts.
    public function revertir(string $marca, bool $apply, string $campaignId): array
    {
        $cuenta = ['revertidas' => 0, 'tocadas_despues_conservadas' => 0, 'creadas_borradas' => 0, 'creadas_conservadas' => 0,
            'ya_no_existen' => 0, 'de_otra_campana_omitidas' => 0];
        $filas = DB::table('audit_logs')->where('action', self::ACCION)->get()
            ->filter(fn ($a) => (json_decode((string) $a->metadata, true)['marca'] ?? null) === $marca);
        foreach ($filas as $fila) {
            $meta = json_decode($fila->metadata, true);
            $f = DB::table('lideres')->where('id', $fila->entity_id)->first();
            if (! $f) {
                $cuenta['ya_no_existen']++;
            } elseif ($f->campaign_id !== $campaignId) {
                $cuenta['de_otra_campana_omitidas']++;
            } elseif ($meta['creada'] ?? false) {
                $this->fichaCreadaSinCambios($f, $marca, $apply) ? $cuenta['creadas_borradas']++ : $cuenta['creadas_conservadas']++;
            } elseif (! $f->funcionario || (string) $f->updated_at !== (string) ($meta['marcado_en'] ?? null)) {
                $cuenta['tocadas_despues_conservadas']++;
            } else {
                $cuenta['revertidas']++;
                if ($apply) {
                    DB::transaction(function () use ($f, $marca) {
                        DB::table('lideres')->where('id', $f->id)->update(['funcionario' => false, 'updated_at' => now()]);
                        AuditLog::create([
                            'user_id' => null, 'action' => self::ACCION_REVERSA, 'entity_type' => 'votante', 'entity_id' => $f->id,
                            'metadata' => ['marca' => $marca], 'before_state' => ['funcionario' => true], 'after_state' => ['funcionario' => false],
                        ]);
                    });
                }
            }
        }

        return $cuenta;
    }

    // A ficha created by the load is deleted only if it is still as it was: marked by this load, never saved since, no other
    // alcance, no references (referidos, nexos, seguimientos, events...) and no more contacts than the load made.
    private function fichaCreadaSinCambios(object $f, string $marca, bool $borrar): bool
    {
        $meta = json_decode((string) ($f->origen_meta ?? ''), true)['funcionarios_excel'] ?? [];
        if (($f->origen ?? null) !== self::ORIGEN || ($meta['marca'] ?? null) !== $marca || (string) $f->updated_at !== (string) $f->created_at) {
            return false;
        }
        foreach (MergeLideres::references() as [$tabla, $columna]) {
            if ($tabla === 'lider_contactos') {
                continue;
            }
            if (Schema::hasTable($tabla) && DB::table($tabla)->where($columna, $f->id)->exists()) {
                return false;
            }
        }
        if ($f->cedula && DB::table('lideres')->where('referente_documento', $f->cedula)->where('campaign_id', $f->campaign_id)->exists()) {
            return false;
        }
        if (Schema::hasTable('lider_contactos') && DB::table('lider_contactos')->where('lider_id', $f->id)->count() > (int) ($meta['contactos'] ?? 0)) {
            return false;
        }
        if ($borrar) {
            if (Schema::hasTable('lider_contactos')) {
                DB::table('lider_contactos')->where('lider_id', $f->id)->delete();
            }
            DB::table('lideres')->where('id', $f->id)->delete();
        }

        return true;
    }

    // ---------------------------------------------------------------- reports

    private function datosCandidatas(array $dudosas): array
    {
        $ids = array_values(array_unique(array_merge(...array_map(fn ($d) => $d['candidatas'], $dudosas) ?: [[]])));
        $datos = [];
        foreach (array_chunk($ids, 500) as $bloque) {
            foreach (DB::table('lideres')->whereIn('id', $bloque)->get(['id', 'nombre', 'cedula', 'municipio']) as $f) {
                $datos[$f->id] = $f;
            }
        }

        return $datos;
    }

    // The CSV reports (they hold personal data: private folder only; a cell that starts like a formula is text).
    public function escribirCsv(array $a, string $carpeta): array
    {
        if (! is_dir($carpeta) && ! mkdir($carpeta, 0700, true) && ! is_dir($carpeta)) {
            throw new RuntimeException('No se pudo crear la carpeta de reportes.');
        }
        $filas = fn (array $personas) => implode(',', array_merge(...array_map(fn ($p) => $p['filas'], $personas)));
        $enMarcar = array_filter($a['confirmadas'], fn ($c) => $c['estado'] !== 'omitida');
        $omitidas = array_filter($a['confirmadas'], fn ($c) => $c['estado'] === 'omitida');
        $archivos = [
            'confirmadas.csv' => [['fila_excel', 'criterio', 'id_ficha', 'que_hara', 'nombre_excel', 'cedula_excel', 'nombre_ficha', 'municipio_ficha'],
                array_map(fn ($c) => [$filas($c['personas']), $c['criterio'], $c['ficha'], $c['estado'] === 'ya era' ? 'ya era funcionario' : 'marcar funcionario', $c['personas'][0]['nombre'], $c['personas'][0]['cedula'], $c['nombre_ficha'], $c['municipio_ficha']], $enMarcar)],
            'omitidas.csv' => [['fila_excel', 'id_ficha', 'motivo', 'nombre_excel', 'cedula_excel'],
                array_map(fn ($c) => [$filas($c['personas']), $c['ficha'], $c['motivo'], $c['personas'][0]['nombre'], $c['personas'][0]['cedula']], $omitidas)],
            'dudosas.csv' => [['fila_excel', 'nombre_excel', 'cedula_excel', 'telefono_excel', 'razon', 'candidata_1', 'candidata_2', 'candidata_3'],
                array_map(function ($d) use ($a) {
                    $celdas = array_map(function ($id) use ($a) {
                        $f = $a['dudosas_datos'][$id] ?? null;

                        return $f ? implode(' | ', [$id, $f->nombre, $f->cedula ?? '', $f->municipio ?? '']) : $id;
                    }, $d['candidatas']);

                    return [implode(',', $d['persona']['filas']), $d['persona']['nombre'], $d['persona']['cedula'], $d['persona']['contacto'], $d['razon'], ...array_pad($celdas, self::MAX_CANDIDATAS, '')];
                }, $a['dudosas'])],
            'nuevas.csv' => [['fila_excel', 'nombre', 'cedula', 'municipio', 'similar_a'],
                array_map(fn ($n) => [implode(',', $n['persona']['filas']), $n['ficha']['nombre'], $n['ficha']['cedula'] ?? '', $n['municipio']['nombre'] ?? 'Sin municipio', $n['similar'] ?? ''], $a['nuevas'])],
        ];
        foreach ($archivos as $nombreArchivo => [$cabecera, $lineas]) {
            $f = fopen($carpeta.DIRECTORY_SEPARATOR.$nombreArchivo, 'w');
            fwrite($f, "\xEF\xBB\xBF");
            fputcsv($f, $cabecera);
            foreach ($lineas as $linea) {
                fputcsv($f, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v, $linea));
            }
            fclose($f);
        }

        return array_keys($archivos);
    }
}
