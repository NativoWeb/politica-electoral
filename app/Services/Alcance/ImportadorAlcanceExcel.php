<?php

namespace App\Services\Alcance;

use App\Actions\Votantes\MergeLideres;
use App\Actions\Votantes\SetAlcancePolitico;
use App\Models\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;

// Loads the Excel «lideres provincia comunera» (sheet COMUNERA) as alcance político (docs/alcance-politico.md): the people
// that are already fichas of the campaign get the municipio of the Excel as alcance; those that are not are created
// without municipio of origin, with that alcance. It only ever ADDS: no name, phone or other data of an existing ficha
// is changed. Everything is read and matched in memory (one pass over the campaign's fichas), so it is one query per
// table, not one per Excel row, with ~130.000 fichas.
class ImportadorAlcanceExcel
{
    public const ACCION = 'ALCANCE_EXCEL';

    public const ACCION_REVERSA = 'ALCANCE_EXCEL_REVERSA';

    public const ORIGEN = 'excel_alcance';

    public const SIMILITUD_MIN = 0.5;

    public const SIMILITUD_ALTA = 0.9;

    public const MAX_CANDIDATAS = 10;

    // campaign fichas: id => [clave, activa, geographic_unit_id]
    private array $fichas = [];

    private array $porClave = [];

    private array $porTelefono = [];

    private array $porPalabra = [];

    // fichas with any phone (their own or a contact), and the ones this very load created in an earlier run
    private array $conTelefono = [];

    private array $deCarga = [];

    // Schema::hasColumn once per run
    private array $columnas = [];

    // Distinct cargos of the new fichas that are not in the catalog (reported, not an error)
    public array $cargosFuera = [];

    private ?array $catalogoCargos = null;

    private ?array $catalogoPartidos = null;

    public function __construct(private readonly SetAlcancePolitico $set) {}

    private function tabla(string $tabla): bool
    {
        return $this->columnas[$tabla] ??= Schema::hasTable($tabla);
    }

    private function col(string $tabla, string $columna): bool
    {
        return $this->columnas[$tabla.'.'.$columna] ??= Schema::hasColumn($tabla, $columna);
    }

    public static function nota(string $marca): string
    {
        return 'Carga Excel '.$marca;
    }

    // ---------------------------------------------------------------- reading

    // [['fila', 'provincia', 'municipio', 'nombre', 'cargo', 'contacto', 'votos', 'partido', 'observacion']]
    public function leer(string $archivo, string $hoja = 'COMUNERA'): array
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
        $matriz = $sheet->toArray(null, true, true, false);

        $columnas = null;
        $filas = [];
        foreach ($matriz as $i => $row) {
            if ($columnas === null) {
                $mapa = [];
                foreach ($row as $c => $valor) {
                    $mapa[TextoExcel::mayusculas((string) $valor)] = $c;
                }
                if (isset($mapa['NOMBRE'], $mapa['MUNICIPIO'])) {
                    $columnas = $mapa;
                }

                continue;
            }
            $celda = fn (string $col) => isset($columnas[$col]) ? trim((string) ($row[$columnas[$col]] ?? '')) : '';
            $nombre = TextoExcel::arreglar($celda('NOMBRE'));
            if ($nombre === '') {
                continue;
            }
            $filas[] = [
                'fila' => $i + 1,
                'provincia' => TextoExcel::arreglar($celda('PROVINCIA')),
                'municipio' => TextoExcel::arreglar($celda('MUNICIPIO')),
                'nombre' => $nombre,
                'cargo' => TextoExcel::arreglar($celda('CARGO')),
                'contacto' => $celda('CONTACTO'),
                'votos' => $celda('VOTOS'),
                'partido' => TextoExcel::arreglar($celda('PARTIDO')),
                'observacion' => TextoExcel::arreglar($celda('OBSERVACION')),
            ];
        }
        if ($columnas === null) {
            throw new RuntimeException('La hoja no tiene las columnas NOMBRE y MUNICIPIO.');
        }

        return $filas;
    }

    // The municipality units by name (accent- and case-less), only Santander's when a name repeats in the country.
    public function municipios(): array
    {
        $unidades = DB::table('geographic_units')->get(['id', 'type', 'canonical_name', 'parent_id'])->keyBy('id');
        $enSantander = function ($u) use ($unidades) {
            for ($n = 0; $u && $n < 6; $n++, $u = $u->parent_id ? ($unidades[$u->parent_id] ?? null) : null) {
                if (TextoExcel::mayusculas($u->canonical_name) === 'SANTANDER') {
                    return true;
                }
            }

            return false;
        };
        $porNombre = [];
        foreach ($unidades as $u) {
            if ($u->type === 'municipality') {
                $porNombre[TextoExcel::municipio($u->canonical_name)][] = $u;
            }
        }
        $mapa = [];
        foreach ($porNombre as $nombre => $lista) {
            if (count($lista) > 1) {
                $lista = array_values(array_filter($lista, $enSantander));
            }
            if (count($lista) === 1) {
                $mapa[$nombre] = ['id' => $lista[0]->id, 'nombre' => $lista[0]->canonical_name, 'provincia' => $unidades->get($lista[0]->parent_id)?->canonical_name];
            }
        }

        return $mapa;
    }

    // ---------------------------------------------------------------- the index of the campaign's fichas

    private function indexar(string $campaignId): void
    {
        $this->fichas = $this->porClave = $this->porTelefono = $this->porPalabra = $this->conTelefono = $this->deCarga = [];
        $extra = array_values(array_filter(['fallecido', 'origen'], fn ($c) => $this->col('lideres', $c)));
        DB::table('lideres')->where('campaign_id', $campaignId)->select(['id', 'nombre', 'telefono', 'is_active', 'geographic_unit_id', ...$extra])
            ->orderBy('id')->chunkById(5000, function ($bloque) {
                foreach ($bloque as $f) {
                    $clave = TextoExcel::clave($f->nombre);
                    // A deceased ficha counts as inactive.
                    $orden = TextoExcel::palabras($f->nombre);
                    $this->fichas[$f->id] = [$clave, (bool) $f->is_active && ! ($f->fallecido ?? false), $f->geographic_unit_id, $orden[0] ?? '', $orden ? end($orden) : ''];
                    if (($f->origen ?? null) === self::ORIGEN) {
                        $this->deCarga[$f->id] = true;
                    }
                    $this->porClave[$clave][] = $f->id;
                    foreach (explode(' ', $clave) as $palabra) {
                        if ($palabra !== '') {
                            $this->porPalabra[$palabra][] = $f->id;
                        }
                    }
                    foreach (TextoExcel::telefonos($f->telefono) as $tel) {
                        $this->porTelefono[$tel][] = $f->id;
                        $this->conTelefono[$f->id] = true;
                    }
                }
            }, 'id');

        // Extra phones: lider_contactos of the campaign's fichas.
        if ($this->tabla('lider_contactos')) {
            DB::table('lider_contactos as c')->join('lideres as l', 'l.id', '=', 'c.lider_id')->where('l.campaign_id', $campaignId)
                ->select('c.id', 'c.lider_id', 'c.valor')->orderBy('c.id')->chunkById(5000, function ($bloque) {
                    foreach ($bloque as $c) {
                        if (! str_contains((string) $c->valor, '@')) {
                            foreach (TextoExcel::telefonos($c->valor) as $tel) {
                                $this->porTelefono[$tel][] = $c->lider_id;
                                $this->conTelefono[$c->lider_id] = true;
                            }
                        }
                    }
                }, 'c.id', 'id');
        }
    }

    // ---------------------------------------------------------------- analysis (read only)

    // The rows grouped by person, matched against the campaign's fichas. Writes nothing.
    public function analizar(string $archivo, string $campaignId, string $hoja = 'COMUNERA'): array
    {
        $filas = $this->leer($archivo, $hoja);
        $municipios = $this->municipios();

        $sinResolver = [];
        $revisar = [];
        $personas = [];
        foreach ($filas as $fila) {
            $mun = $fila['municipio'] === '' || TextoExcel::sospechoso($fila['municipio']) ? null : ($municipios[TextoExcel::municipio($fila['municipio'])] ?? null);
            if (! $mun) {
                $sinResolver[] = ['fila' => $fila['fila'], 'municipio' => $fila['municipio'], 'nombre' => $fila['nombre']];

                continue;
            }
            // Free text in the name column («NELSON MORENO, amigo de…», «hijo de…») or broken encoding: a person decides, never the load.
            if (TextoExcel::nombreLibre($fila['nombre']) || TextoExcel::sospechoso($fila['nombre'])) {
                $revisar[] = ['fila' => $fila['fila'], 'municipio' => $fila['municipio'], 'nombre' => $fila['nombre'], 'contacto' => $fila['contacto'], 'motivo' => 'nombre con texto libre'];

                continue;
            }
            $this->unir($personas, $fila, $mun);
        }

        $this->indexar($campaignId);
        $resultado = ['confirmadas' => [], 'ya_viven' => [], 'ambiguas' => [], 'nuevas' => [], 'sin_resolver' => $sinResolver, 'revisar_manual' => $revisar, 'filas' => count($filas)];
        $confirmadas = [];
        foreach ($personas as $persona) {
            $c = $this->clasificar($persona);
            if ($c['tipo'] === 'confirmada') {
                $confirmadas[] = [$persona, $c];
            } elseif ($c['tipo'] === 'ambigua') {
                $resultado['ambiguas'][] = ['persona' => $persona] + $c;
            } elseif ($persona['ilegible']) {
                // A contact that cannot be read as a phone: do not create a ficha that may duplicate someone already registered.
                $resultado['revisar_manual'][] = ['fila' => implode(',', $persona['filas']), 'municipio' => implode(', ', $persona['municipios']),
                    'nombre' => $persona['nombre'], 'contacto' => $persona['contacto'], 'motivo' => 'teléfono que no se pudo interpretar'];
            } else {
                $resultado['nuevas'][] = ['persona' => $this->normalizarNueva($persona)];
            }
        }
        $this->detallarConfirmadas($confirmadas, $resultado);
        $this->fichas = $this->porClave = $this->porTelefono = $this->porPalabra = $this->conTelefono = $this->deCarga = [];
        $resultado['cargos_fuera'] = array_values(array_unique($this->cargosFuera));
        sort($resultado['cargos_fuera']);

        return $resultado;
    }

    // Two rows of the Excel with the same words in the name (and no different phones) are one person.
    private function unir(array &$personas, array $fila, array $mun): void
    {
        $clave = TextoExcel::clave($fila['nombre']);
        ['telefonos' => $telefonos, 'ilegible' => $ilegible] = TextoExcel::leerContacto($fila['contacto']);
        foreach ($personas as &$p) {
            if ($p['clave'] === $clave && (! $p['telefonos'] || ! $telefonos || array_intersect($p['telefonos'], $telefonos))) {
                $p['telefonos'] = array_values(array_unique([...$p['telefonos'], ...$telefonos]));
                $p['ilegible'] = $p['ilegible'] || $ilegible;
                $p['contacto'] = trim($p['contacto'].($fila['contacto'] !== '' && $fila['contacto'] !== $p['contacto'] ? ' | '.$fila['contacto'] : ''));
                $p['municipios'][$mun['id']] = $mun['nombre'];
                $p['filas'][] = $fila['fila'];
                foreach (['cargo', 'partido', 'observacion', 'votos'] as $campo) {
                    if ($p[$campo] === '' && $fila[$campo] !== '') {
                        $p[$campo] = $fila[$campo];
                    }
                }

                return;
            }
        }
        unset($p);
        $personas[] = [
            'nombre' => $fila['nombre'], 'clave' => $clave, 'telefonos' => $telefonos, 'municipios' => [$mun['id'] => $mun['nombre']],
            'filas' => [$fila['fila']], 'cargo' => $fila['cargo'], 'partido' => $fila['partido'], 'observacion' => $fila['observacion'],
            'votos' => $fila['votos'], 'contacto' => $fila['contacto'], 'ilegible' => $ilegible,
        ];
    }

    private function clasificar(array $persona): array
    {
        $clave = $persona['clave'];
        $palabras = $clave === '' ? [] : explode(' ', $clave);
        $exactas = $this->porClave[$clave] ?? [];

        $porTelefono = [];
        foreach ($persona['telefonos'] as $tel) {
            foreach ($this->porTelefono[$tel] ?? [] as $id) {
                $porTelefono[$id] = true;
            }
        }
        $porTelefono = array_keys($porTelefono);

        // Names that share words: the postings of the two rarest words, then the ones that share enough of them.
        $parecidas = [];
        $relacionadas = [];
        if ($palabras) {
            usort($palabras, fn ($a, $b) => count($this->porPalabra[$a] ?? []) <=> count($this->porPalabra[$b] ?? []));
            $candidatas = [];
            // The postings of the three rarest words THAT HAVE ONE (a misspelled word has none: the next one is used), skipping the very
            // common ones (20.000 fichas or more, which narrow nothing down) unless nothing else is left.
            $usadas = 0;
            foreach ($palabras as $palabra) {
                $lista = $this->porPalabra[$palabra] ?? [];
                if (! $lista || count($lista) >= 20000) {
                    continue;
                }
                foreach ($lista as $id) {
                    $candidatas[$id] = true;
                }
                if (++$usadas === 3) {
                    break;
                }
            }
            if (! $candidatas) {
                foreach ($palabras as $palabra) {
                    if (! empty($this->porPalabra[$palabra]) && count($this->porPalabra[$palabra]) < 60000) {
                        $candidatas = array_flip($this->porPalabra[$palabra]);

                        break;
                    }
                }
            }
            $minimo = min(2, count($palabras));
            foreach (array_keys($candidatas) as $id) {
                $clavePosible = $this->fichas[$id][0];
                $comunes = count(array_intersect($palabras, explode(' ', $clavePosible)));
                // A ficha (active or not, with any phone) whose words contain the Excel's or are contained in them.
                if ($comunes >= 2 && ($comunes === count($palabras) || $comunes === count(explode(' ', $clavePosible)))) {
                    $relacionadas[$id] = true;
                }
                if ($comunes >= $minimo) {
                    $sim = TextoExcel::similitud($clave, $clavePosible);
                    if ($sim >= self::SIMILITUD_MIN) {
                        $parecidas[$id] = $sim;
                    }
                }
            }
        }
        // The candidates, the best match first (same phone, then the most alike name).
        $porFicha = array_flip($porTelefono);
        $todas = function () use ($porTelefono, $exactas, $parecidas, $porFicha, $clave) {
            $ids = array_values(array_unique([...$porTelefono, ...$exactas, ...array_keys($parecidas)]));
            usort($ids, fn ($a, $b) => [isset($porFicha[$b]), TextoExcel::similitud($clave, $this->fichas[$b][0])] <=> [isset($porFicha[$a]), TextoExcel::similitud($clave, $this->fichas[$a][0])]);

            return array_slice($ids, 0, self::MAX_CANDIDATAS);
        };
        $ambigua = fn (string $razon) => ['tipo' => 'ambigua', 'razon' => $razon, 'candidatas' => $todas()];

        // With a matching phone the name must be the same words or very alike (0.8): a sibling or a relative who shares the
        // phone (MARIA PEREZ GOMEZ / JUAN PEREZ GOMEZ) is not the same person.
        $mismoNombre = fn (string $id) => $this->fichas[$id][0] === $clave
            || (TextoExcel::similitud($clave, $this->fichas[$id][0]) >= self::SIMILITUD_ALTA && ! TextoExcel::diferenciaDePersona($clave, $this->fichas[$id][0]));
        // Or an incomplete name: a matching phone and every word of one name is inside the other («ZZANA SALAS» /
        // «ZZANA MILENA SALAS CORZO»), at least two words, no JR/SR/II/III/HIJO/PADRE on either side.
        $contenido = fn (string $id) => $this->nombreContenido($persona['nombre'], $this->fichas[$id][0]);
        $compatibles = array_values(array_filter($porTelefono, fn ($id) => $mismoNombre($id) || $contenido($id)));

        if (count($compatibles) === 1) {
            $id = $compatibles[0];
            if ($mismoNombre($id)) {
                return ['tipo' => 'confirmada', 'ficha' => $id, 'criterio' => 'teléfono y nombre'];
            }
            // An incomplete name confirms only when nothing else could be the person: (a) the phone is of this ficha ALONE in
            // the whole campaign (active or not, main phone or contact); (b) the longer name has three words or more and the
            // shorter two or more; (c) they share the first word or the last one («MARIA JOSE» is not «MARIA JOSE RODRIGUEZ»
            // of a family that shares a phone); and (d) no other ficha has the same words or contains / is contained in them,
            // even with another phone («JUAN PEREZ» may be the ficha «Juan Perez», not «Juan Perez Gomez»). In doubt: ambiguous.
            $otras = array_diff(array_unique([...array_keys($relacionadas), ...$exactas]), [$id]);
            if (count($porTelefono) !== 1 || $otras) {
                return $ambigua('varias fichas posibles');
            }
            if (! $this->contenidoConfirmable($persona['nombre'], $id)) {
                return $ambigua('nombre incompleto sin respaldo suficiente');
            }

            return ['tipo' => 'confirmada', 'ficha' => $id, 'criterio' => 'telefono+nombre_contenido'];
        }
        if (count($compatibles) > 1) {
            return $ambigua('varias fichas posibles');
        }
        if ($porTelefono) {
            return $ambigua('mismo teléfono con otro nombre');
        }

        // No phone in common. By name alone: ONE ficha with the same words, a name of three words or more, and the Excel
        // without phone or the ficha without any phone (two names alike with different phones are two people). A ficha
        // this same load created earlier is found again by its name.
        if (count($exactas) > 1) {
            return $ambigua('varias fichas posibles');
        }
        if (count($exactas) === 1) {
            $id = $exactas[0];
            if (isset($this->deCarga[$id])) {
                return ['tipo' => 'confirmada', 'ficha' => $id, 'criterio' => 'nombre'];
            }
            if (count(TextoExcel::palabras($persona['nombre'])) < 3) {
                return $ambigua('nombre de solo 2 palabras sin teléfono que lo respalde');
            }
            if ($persona['ilegible']) {
                return $ambigua('teléfono que no se pudo interpretar');
            }
            if ($persona['telefonos'] && isset($this->conTelefono[$id])) {
                return $ambigua('mismo nombre con otro teléfono');
            }

            return ['tipo' => 'confirmada', 'ficha' => $id, 'criterio' => 'nombre'];
        }

        return $parecidas ? $ambigua('nombre parecido sin teléfono') : ['tipo' => 'nueva'];
    }

    // The cargo and the party of a new ficha as the app's catalogs spell them («LIDER» -> «Líder», «CONCEJAL» -> «Concejal»,
    // «CD» -> «Centro Democrático»). The Excel's CARGO column is often free text («Amigo de…», «Abogada»): what is not a
    // catalog cargo does NOT become a cargo (the Mapa lists every distinct cargo): the ficha gets none and the text goes to
    // the observation. A text with the word «líder» counts as «Líder» (the rule of EsLider) and a «concejal» (not «ex») as
    // «Concejal». A party that is not known is not stored either: its text goes to the observation too.
    private function normalizarNueva(array $persona): array
    {
        $notas = $persona['observacion'] !== '' ? [$persona['observacion']] : [];
        $cargos = $this->catalogoCargos();
        $texto = TextoExcel::mayusculas($persona['cargo']);
        if ($texto !== '') {
            $palabras = explode(' ', $texto);
            $norm = $cargos[$texto]
                ?? (in_array('LIDER', $palabras, true) || in_array('LIDERES', $palabras, true) ? $cargos['LIDER'] ?? null : null)
                ?? (in_array('CONCEJAL', $palabras, true) && ! array_intersect(['EX', 'EXCONCEJAL', 'ASPIRANTE', 'CANDIDATO'], $palabras) ? $cargos['CONCEJAL'] ?? null : null);
            if ($norm) {
                $persona['cargo_norm'] = $norm;
            } else {
                $this->cargosFuera[] = $texto;
            }
            if (! $norm || TextoExcel::mayusculas($norm) !== $texto) {
                $notas[] = 'Cargo (Excel): '.$persona['cargo'];
            }
        }
        if ($persona['partido'] !== '') {
            $partido = $this->catalogoPartidos()[TextoExcel::mayusculas($persona['partido'])] ?? null;
            if ($partido) {
                $persona['partido_norm'] = $partido;
            } else {
                $notas[] = 'Partido (Excel): '.$persona['partido'];
            }
        }
        $persona['observacion_final'] = $notas ? implode(' | ', $notas) : null;

        return $persona;
    }

    // A text that IS a cargo of the catalog (exactly, without accents or case), spelled as the catalog does; null otherwise.
    public function cargoDeCatalogo(string $texto): ?string
    {
        return $this->catalogoCargos()[TextoExcel::mayusculas($texto)] ?? null;
    }

    private function catalogoCargos(): array
    {
        if ($this->catalogoCargos === null) {
            $nombres = ['Alcalde Electo', 'Candidato Alcaldía', 'Concejal', 'Candidato Concejo', 'Líder'];
            if ($this->tabla('cargo_categories')) {
                $nombres = [...$nombres, ...DB::table('cargo_categories')->where('is_active', true)->pluck('name')->all()];
            }
            $this->catalogoCargos = [];
            foreach ($nombres as $nombre) {
                $this->catalogoCargos[TextoExcel::mayusculas($nombre)] ??= $nombre;
            }
        }

        return $this->catalogoCargos;
    }

    private function catalogoPartidos(): array
    {
        if ($this->catalogoPartidos === null) {
            $this->catalogoPartidos = [];
            if ($this->tabla('political_organizations')) {
                $conSigla = $this->col('political_organizations', 'acronym');
                foreach (DB::table('political_organizations')->get($conSigla ? ['canonical_name', 'acronym'] : ['canonical_name']) as $o) {
                    foreach ([$o->canonical_name, $o->acronym ?? null] as $texto) {
                        if ($texto) {
                            $this->catalogoPartidos[TextoExcel::mayusculas($texto)] ??= $o->canonical_name;
                        }
                    }
                }
            }
        }

        return $this->catalogoPartidos;
    }

    // Every word of one name is among the words of the other (either way), two words at least, and neither has a
    // generational mark: «ZZANA REYES» is inside «ZZANA ALIRIO REYES SILVA»; «LOPEZ RUIZ» is not inside «LOPEZ RUIZ JR».
    private function nombreContenido(string $nombreExcel, string $claveFicha): bool
    {
        $a = TextoExcel::palabras($nombreExcel);
        $b = $claveFicha === '' ? [] : explode(' ', $claveFicha);
        if (min(count($a), count($b)) < 2 || array_intersect([...$a, ...$b], ['JR', 'SR', 'II', 'III', 'HIJO', 'PADRE'])) {
            return false;
        }

        return ! array_diff($a, $b) || ! array_diff($b, $a);
    }

    // The name-contained match is solid enough: the container (the longer name) has 3 words or more, the contained one 2 or
    // more, and they start or end with the same word.
    private function contenidoConfirmable(string $nombreExcel, string $id): bool
    {
        $excel = TextoExcel::palabras($nombreExcel);
        [$clave, , , $primera, $ultima] = $this->fichas[$id];
        $ficha = $clave === '' ? [] : explode(' ', $clave);
        if (! array_diff($excel, $ficha)) {
            [$contenidas, $contenedoras] = [count($excel), count($ficha)];
            $comparte = $excel[0] === $primera || end($excel) === $ultima;
        } else {
            [$contenidas, $contenedoras] = [count($ficha), count($excel)];
            $comparte = $primera === $excel[0] || $ultima === end($excel);
        }

        return $contenedoras >= 3 && $contenidas >= 2 && $comparte;
    }

    // What each confirmed municipio will do, from the ficha's current state.
    private function detallarConfirmadas(array $confirmadas, array &$resultado): void
    {
        $ids = array_values(array_unique(array_map(fn ($c) => $c[1]['ficha'], $confirmadas)));
        $fichas = [];
        $marcadas = [];
        foreach (array_chunk($ids, 500) as $bloque) {
            foreach (DB::table('lideres')->whereIn('id', $bloque)->get(['id', 'geographic_unit_id', 'municipio', 'is_active', ...($this->col('lideres', 'fallecido') ? ['fallecido'] : [])]) as $f) {
                $fichas[$f->id] = $f;
            }
            foreach (DB::table('lider_municipios_influencia')->whereIn('lider_id', $bloque)->where('alcance_politico', true)->get(['lider_id', 'geographic_unit_id']) as $m) {
                $marcadas[$m->lider_id][$m->geographic_unit_id] = true;
            }
        }
        foreach ($confirmadas as [$persona, $c]) {
            $ficha = $fichas[$c['ficha']] ?? null;
            if (! $ficha) {
                continue;
            }
            foreach ($persona['municipios'] as $geoId => $nombreMun) {
                $linea = ['persona' => $persona, 'municipio' => $nombreMun, 'geo' => $geoId, 'ficha' => $ficha->id,
                    'municipio_origen' => $ficha->municipio, 'criterio' => $c['criterio']];
                if ($ficha->geographic_unit_id === $geoId) {
                    $resultado['ya_viven'][] = $linea;
                } elseif (! $ficha->is_active || ($ficha->fallecido ?? false)) {
                    $resultado['confirmadas'][] = $linea + ['accion' => 'omitida: ficha inactiva'];
                } elseif (isset($marcadas[$ficha->id][$geoId])) {
                    $resultado['confirmadas'][] = $linea + ['accion' => 'ya tiene alcance'];
                } else {
                    $resultado['confirmadas'][] = $linea + ['accion' => 'agregar alcance'];
                }
            }
        }
    }

    public static function resumen(array $analisis): array
    {
        $personas = fn (array $lineas) => count(array_unique(array_map(fn ($l) => $l['ficha'], $lineas)));
        $acciones = array_count_values(array_column($analisis['confirmadas'], 'accion'));

        return [
            'filas_excel' => $analisis['filas'],
            'confirmadas_fichas' => $personas($analisis['confirmadas']),
            'alcances_por_agregar' => $acciones['agregar alcance'] ?? 0,
            'ya_tienen_alcance' => $acciones['ya tiene alcance'] ?? 0,
            'fichas_inactivas_omitidas' => $acciones['omitida: ficha inactiva'] ?? 0,
            'ya_viven_alli' => count($analisis['ya_viven']),
            'ambiguas' => count($analisis['ambiguas']),
            'nuevas' => count($analisis['nuevas']),
            'sin_resolver' => count($analisis['sin_resolver']),
            'revisar_manual' => count($analisis['revisar_manual']),
            'cargos_fuera_de_catalogo' => count($analisis['cargos_fuera'] ?? []),
        ];
    }

    // ---------------------------------------------------------------- apply

    // Writes: one transaction per ficha. Idempotent: what already has its alcance is not touched, and a ficha created by a
    // previous run is found again by name and phone.
    public function aplicar(array $analisis, string $campaignId, string $marca, string $archivo): array
    {
        $cuenta = ['alcances_agregados' => 0, 'fichas_con_alcance' => 0, 'fichas_creadas' => 0];
        $nota = self::nota($marca);

        $porFicha = [];
        foreach ($analisis['confirmadas'] as $l) {
            if ($l['accion'] === 'agregar alcance') {
                $porFicha[$l['ficha']][] = $l['geo'];
            }
        }
        foreach ($porFicha as $liderId => $geos) {
            $r = DB::transaction(function () use ($liderId, $geos, $nota, $marca) {
                $r = $this->set->agregarSistema($liderId, $geos, $nota);
                $this->auditar($liderId, $marca, $r, false);

                return $r;
            });
            $n = count($r['agregadas']) + count($r['volteadas']);
            $cuenta['alcances_agregados'] += $n;
            $cuenta['fichas_con_alcance'] += $n > 0 ? 1 : 0;
        }

        foreach ($analisis['nuevas'] as $n) {
            $persona = $n['persona'];
            $r = DB::transaction(function () use ($persona, $campaignId, $marca, $archivo, $nota) {
                $id = $this->crearFicha($persona, $campaignId, $marca, $archivo);
                $r = $this->set->agregarSistema($id, array_keys($persona['municipios']), $nota);
                $this->auditar($id, $marca, $r, true);

                return $r;
            });
            $cuenta['fichas_creadas']++;
            $cuenta['alcances_agregados'] += count($r['agregadas']);
        }

        return $cuenta;
    }

    private function crearFicha(array $persona, string $campaignId, string $marca, string $archivo): string
    {
        $id = (string) Str::uuid();
        $ahora = now();
        $telefonos = $persona['telefonos'];
        $votos = preg_replace('/\D/', '', (string) $persona['votos']);
        $meta = ['alcance_excel' => ['marca' => $marca, 'archivo' => basename($archivo), 'fecha' => $ahora->toDateString(),
            'filas' => $persona['filas'], 'contactos' => max(0, count($telefonos) - 1)]];
        $datos = [
            'id' => $id, 'campaign_id' => $campaignId, 'nombre' => Str::title(Str::lower($persona['nombre'])), 'municipio' => '',
            'geographic_unit_id' => null, 'cargo' => $persona['cargo_norm'] ?? null, 'tipo' => 'directorio', 'telefono' => $telefonos[0] ?? null,
            'partido' => $persona['partido_norm'] ?? null, 'observacion' => $persona['observacion_final'] ?? ($persona['observacion'] ?: null),
            'votos' => $votos === '' ? 0 : min((int) $votos, 2000000000), 'is_active' => true, 'origen' => self::ORIGEN,
            'origen_meta' => json_encode($meta, JSON_UNESCAPED_UNICODE), 'migracion_flags' => json_encode(['sin_municipio' => true]),
            'created_at' => $ahora, 'updated_at' => $ahora,
        ];
        foreach (array_keys($datos) as $columna) {
            if (! $this->col('lideres', $columna)) {
                unset($datos[$columna]);
            }
        }
        DB::table('lideres')->insert($datos);

        if ($this->tabla('lider_contactos')) {
            foreach (array_slice($telefonos, 1) as $extra) {
                DB::table('lider_contactos')->insert(['id' => (string) Str::uuid(), 'lider_id' => $id, 'tipo' => 'celular', 'valor' => $extra,
                    'principal' => false, 'estado' => 'activo', 'created_at' => $ahora, 'updated_at' => $ahora]);
            }
        }

        return $id;
    }

    // The audit trail: system actor, ids and counts only (never names or phones).
    private function auditar(string $liderId, string $marca, array $r, bool $creada): void
    {
        if (! $r['agregadas'] && ! $r['volteadas'] && ! $creada) {
            return;
        }
        AuditLog::create([
            'user_id' => null, 'action' => self::ACCION, 'entity_type' => 'votante', 'entity_id' => $liderId,
            'metadata' => ['marca' => $marca, 'creada' => $creada, 'agregadas' => $r['agregadas'], 'volteadas' => $r['volteadas']],
            'before_state' => ['alcance_politico' => array_values([...$r['ya_tenia'], ...$r['volteadas']])],
            'after_state' => ['alcance_politico' => array_values([...$r['ya_tenia'], ...$r['volteadas'], ...$r['agregadas']])],
        ]);
    }

    // ---------------------------------------------------------------- revert

    // Undoes one load by its mark: the alcance rows it inserted, the Electo rows it took (given back) and the fichas it
    // created, only while they have no references and nobody edited them. $apply false only counts.
    public function revertir(string $marca, bool $apply, string $campaignId): array
    {
        $cuenta = ['alcances_quitados' => 0, 'asignaciones_devueltas' => 0, 'fichas_borradas' => 0, 'fichas_conservadas' => 0, 'de_otra_campana_omitidas' => 0, 'ya_no_existen' => 0];
        $nota = self::nota($marca);
        $filas = DB::table('audit_logs')->where('action', self::ACCION)->get()
            ->filter(fn ($a) => (json_decode((string) $a->metadata, true)['marca'] ?? null) === $marca);

        foreach ($filas as $fila) {
            $meta = json_decode($fila->metadata, true);
            $liderId = $fila->entity_id;
            // Only the fichas of the campaign the command was told to work on.
            $campana = DB::table('lideres')->where('id', $liderId)->value('campaign_id');
            if ($campana === null) {
                $cuenta['ya_no_existen']++;

                continue;
            }
            if ($campana !== $campaignId) {
                $cuenta['de_otra_campana_omitidas']++;

                continue;
            }
            $propias = DB::table('lider_municipios_influencia')->where('lider_id', $liderId)->where('nota', $nota)
                ->where('alcance_politico', true)->whereIn('geographic_unit_id', $meta['agregadas'] ?? []);
            $devueltas = DB::table('lider_municipios_influencia')->where('lider_id', $liderId)->where('alcance_politico', true)
                ->whereNull('created_by')->whereIn('geographic_unit_id', $meta['volteadas'] ?? []);
            $cuenta['alcances_quitados'] += (clone $propias)->count();
            $cuenta['asignaciones_devueltas'] += (clone $devueltas)->count();
            if ($apply) {
                $propias->delete();
                $devueltas->update(['alcance_politico' => false, 'updated_at' => now()]);
            }

            if (! ($meta['creada'] ?? false)) {
                continue;
            }
            if ($this->fichaSinCambios($liderId, $marca, $nota, $apply)) {
                $cuenta['fichas_borradas']++;
            } else {
                $cuenta['fichas_conservadas']++;
            }
        }
        if ($apply && ($cuenta['alcances_quitados'] + $cuenta['asignaciones_devueltas'] + $cuenta['fichas_borradas']) > 0) {
            AuditLog::create(['user_id' => null, 'action' => self::ACCION_REVERSA, 'entity_type' => 'votante', 'metadata' => ['marca' => $marca] + $cuenta]);
        }

        return $cuenta;
    }

    // A ficha created by the load is deleted only if it is still as it was: marked by this load, never edited, no
    // other alcance, no references (referidos, nexos, seguimientos, events...) and no more contacts than the load made.
    private function fichaSinCambios(string $liderId, string $marca, string $nota, bool $borrar): bool
    {
        $ficha = DB::table('lideres')->where('id', $liderId)->where('origen', self::ORIGEN)->first();
        if (! $ficha) {
            return false;
        }
        $meta = json_decode((string) $ficha->origen_meta, true)['alcance_excel'] ?? [];
        if (($meta['marca'] ?? null) !== $marca || (string) $ficha->updated_at !== (string) $ficha->created_at) {
            return false;
        }
        if (DB::table('lider_municipios_influencia')->where('lider_id', $liderId)->where(fn ($q) => $q->where('nota', '!=', $nota)->orWhereNull('nota'))->exists()) {
            return false;
        }
        foreach (MergeLideres::references() as [$tabla, $columna]) {
            if (in_array($tabla, ['lider_municipios_influencia', 'lider_contactos'], true)) {
                continue;
            }
            if (Schema::hasTable($tabla) && DB::table($tabla)->where($columna, $liderId)->exists()) {
                return false;
            }
        }
        if ($ficha->cedula && DB::table('lideres')->where('referente_documento', $ficha->cedula)->where('campaign_id', $ficha->campaign_id)->exists()) {
            return false;
        }
        if ($this->tabla('lider_contactos') && DB::table('lider_contactos')->where('lider_id', $liderId)->count() > (int) ($meta['contactos'] ?? 0)) {
            return false;
        }
        if ($borrar) {
            DB::table('lider_municipios_influencia')->where('lider_id', $liderId)->delete();
            if (Schema::hasTable('lider_contactos')) {
                DB::table('lider_contactos')->where('lider_id', $liderId)->delete();
            }
            DB::table('lideres')->where('id', $liderId)->delete();
        }

        return true;
    }

    // ---------------------------------------------------------------- reports

    // The CSV reports of an analysis (they hold personal data: private folder only).
    public function escribirCsv(array $a, string $carpeta): array
    {
        if (! is_dir($carpeta) && ! mkdir($carpeta, 0700, true) && ! is_dir($carpeta)) {
            throw new RuntimeException('No se pudo crear la carpeta de reportes.');
        }
        $nombres = fn (array $p) => $p['nombre'];
        $telefono = fn (array $p) => implode(' / ', $p['telefonos']);
        $archivos = [
            'confirmadas.csv' => [['fila_excel', 'municipio', 'id_ficha', 'municipio_origen', 'criterio', 'que_hara', 'nombre_excel', 'telefono_excel'],
                array_map(fn ($l) => [implode(',', $l['persona']['filas']), $l['municipio'], $l['ficha'], $l['municipio_origen'], $l['criterio'], $l['accion'], $nombres($l['persona']), $telefono($l['persona'])], $a['confirmadas'])],
            'ya_viven_alli.csv' => [['fila_excel', 'municipio', 'id_ficha', 'municipio_origen', 'nombre_excel'],
                array_map(fn ($l) => [implode(',', $l['persona']['filas']), $l['municipio'], $l['ficha'], $l['municipio_origen'], $nombres($l['persona'])], $a['ya_viven'])],
            'ambiguas_revisar.csv' => [['fila_excel', 'municipio', 'nombre_excel', 'telefono_excel', 'razon', 'candidata_1', 'candidata_2', 'candidata_3', 'candidata_4', 'candidata_5', 'decision'],
                $this->filasRevisar($a['ambiguas'])],
            'ambiguas.csv' => [['fila_excel', 'municipios', 'nombre_excel', 'telefono_excel', 'razon', 'id_candidata', 'nombre_candidata', 'telefono_candidata', 'municipio_candidata'], $this->filasAmbiguas($a['ambiguas'])],
            'nuevas.csv' => [['fila_excel', 'municipios', 'nombre', 'telefono', 'cargo', 'partido', 'votos'],
                array_map(fn ($n) => [implode(',', $n['persona']['filas']), implode(', ', $n['persona']['municipios']), $n['persona']['nombre'], $telefono($n['persona']), $n['persona']['cargo'], $n['persona']['partido'], $n['persona']['votos']], $a['nuevas'])],
            'revisar_manual.csv' => [['fila_excel', 'municipio', 'nombre_original', 'telefono', 'motivo'],
                array_map(fn ($r) => [$r['fila'], $r['municipio'], $r['nombre'], $r['contacto'], $r['motivo']], $a['revisar_manual'])],
            'sin_resolver.csv' => [['fila_excel', 'municipio_excel', 'nombre'], array_map(fn ($s) => [$s['fila'], $s['municipio'], $s['nombre']], $a['sin_resolver'])],
        ];
        foreach ($archivos as $nombre => [$cabecera, $lineas]) {
            $f = fopen($carpeta.DIRECTORY_SEPARATOR.$nombre, 'w');
            fwrite($f, "\xEF\xBB\xBF");
            fputcsv($f, $cabecera);
            foreach ($lineas as $linea) {
                // A cell that starts like a formula is text, never a formula.
                fputcsv($f, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v, $linea));
            }
            fclose($f);
        }

        return array_keys($archivos);
    }

    private const CANDIDATAS_REVISAR = 5;

    // The candidate fichas (id, nombre, telefono, municipio) of some ambiguous people, by id.
    private function datosCandidatas(array $ambiguas): array
    {
        $ids = array_values(array_unique(array_merge(...array_map(fn ($a) => $a['candidatas'], $ambiguas) ?: [[]])));
        $datos = [];
        foreach (array_chunk($ids, 500) as $bloque) {
            foreach (DB::table('lideres')->whereIn('id', $bloque)->get(['id', 'nombre', 'telefono', 'municipio']) as $f) {
                $datos[$f->id] = $f;
            }
        }

        return $datos;
    }

    // ONE line per person of the Excel (not per candidate) for the person who decides: up to 5 candidates, the best match first,
    // each as «id | nombre | teléfono | municipio de origen», and an empty «decision» column to fill in.
    private function filasRevisar(array $ambiguas): array
    {
        $datos = $this->datosCandidatas($ambiguas);
        $out = [];
        foreach ($ambiguas as $a) {
            $celdas = array_map(function ($id) use ($datos) {
                $f = $datos[$id] ?? null;

                return $f ? implode(' | ', [$id, $f->nombre, $f->telefono ?? '', $f->municipio ?? '']) : $id;
            }, array_slice($a['candidatas'], 0, self::CANDIDATAS_REVISAR));
            $out[] = [implode(',', $a['persona']['filas']), implode(', ', $a['persona']['municipios']), $a['persona']['nombre'], $a['persona']['contacto'],
                $a['razon'], ...array_pad($celdas, self::CANDIDATAS_REVISAR, ''), ''];
        }

        return $out;
    }

    // ---------------------------------------------------------------- decisions on the ambiguous ones

    // The revised ambiguas_revisar.csv: [fila_excel => [nombre, decision, municipios]] (the «decision» of a line: the id of a
    // ficha, «nueva», or «omitir»/empty; the optional «municipios»: names separated by «;» or «,», which REPLACE the municipio
    // of the Excel row).
    public function leerDecisiones(string $csv): array
    {
        if (! is_file($csv) || ($contenido = file_get_contents($csv)) === false) {
            throw new RuntimeException('No se pudo abrir el archivo de decisiones.');
        }
        // What Excel saves: a BOM, «;» as the delimiter in Spanish, and UTF-8 or Windows-1252.
        $contenido = preg_replace('/^\xEF\xBB\xBF/', '', $contenido);
        if (! mb_check_encoding($contenido, 'UTF-8')) {
            $contenido = mb_convert_encoding($contenido, 'UTF-8', 'Windows-1252');
        }
        $primera = strtok($contenido, "\r\n") ?: '';
        $delimitador = substr_count($primera, ';') > substr_count($primera, ',') ? ';' : ',';

        $flujo = fopen('php://memory', 'r+');
        fwrite($flujo, $contenido);
        rewind($flujo);
        $lineas = [];
        while (($l = fgetcsv($flujo, 0, $delimitador, '"', '')) !== false) {
            if ($l !== [null]) {
                $lineas[] = $l;
            }
        }
        fclose($flujo);

        $col = array_flip(array_map(fn ($c) => TextoExcel::mayusculas((string) $c), array_shift($lineas) ?? []));
        foreach (['FILA EXCEL', 'NOMBRE EXCEL', 'DECISION'] as $necesaria) {
            if (! isset($col[$necesaria])) {
                throw new RuntimeException('El CSV de decisiones no tiene la columna '.strtolower(str_replace(' ', '_', $necesaria)).' (guárdalo desde Excel como CSV UTF-8, con los encabezados de ambiguas_revisar.csv).');
            }
        }
        $out = [];
        foreach ($lineas as $l) {
            $out[trim((string) ($l[$col['FILA EXCEL']] ?? ''))] = [
                (string) ($l[$col['NOMBRE EXCEL']] ?? ''), trim((string) ($l[$col['DECISION']] ?? '')),
                isset($col['MUNICIPIOS']) ? trim((string) ($l[$col['MUNICIPIOS']] ?? '')) : '',
            ];
        }

        return $out;
    }

    // Applies (or, with $apply false, only counts) the decisions over the ambiguous people of an analysis:
    // a ficha id adds the alcance to that ficha (of the campaign, active, alive), «nueva» creates the ficha as the new ones
    // are, «omitir» or empty does nothing. A decision whose line is not an ambiguous one of this Excel, or whose name is not the
    // line's, is not applied. Idempotent: the alcance is added only once, and a ficha this load created is found again.
    public function aplicarDecisiones(array $analisis, array $decisiones, string $campaignId, string $marca, string $archivo, bool $apply): array
    {
        $cuenta = ['a_ficha' => 0, 'nueva' => 0, 'omitidas' => 0, 'invalidas_no_coincide' => 0, 'invalidas_ficha' => 0, 'municipios_invalidos' => 0,
            'sin_municipios_validos' => 0, 'alcances_por_agregar' => 0, 'ya_viven_alli' => 0, 'alcances_agregados' => 0, 'fichas_creadas' => 0];
        $nota = self::nota($marca);
        $porFila = [];
        foreach ($analisis['ambiguas'] as $a) {
            $porFila[implode(',', $a['persona']['filas'])] = $a;
        }
        $creadas = null;
        $mapa = null;

        foreach ($decisiones as $fila => [$nombre, $decision, $municipiosTexto]) {
            if ($decision === '' || TextoExcel::mayusculas($decision) === 'OMITIR') {
                $cuenta['omitidas']++;

                continue;
            }
            $a = $porFila[$fila] ?? null;
            if (! $a || TextoExcel::clave($nombre) !== $a['persona']['clave']) {
                $cuenta['invalidas_no_coincide']++;

                continue;
            }
            $persona = $a['persona'];

            // The municipios of the decision: those written by the person who reviews REPLACE the Excel row's; empty = the row's.
            $geos = array_keys($persona['municipios']);
            if ($municipiosTexto !== '') {
                $mapa ??= $this->municipios();
                [$geos, $invalidos] = $this->municipiosDe($municipiosTexto, $mapa);
                $cuenta['municipios_invalidos'] += $invalidos;
                if (! $geos) {
                    $cuenta['sin_municipios_validos']++;

                    continue;
                }
            }

            if (TextoExcel::mayusculas($decision) === 'NUEVA') {
                $cuenta['nueva']++;
                $creadas ??= $this->fichasDeCarga($campaignId);
                $previa = $creadas[$persona['clave']] ?? null;
                $cuenta['alcances_por_agregar'] += count($previa ? array_diff($geos, $this->marcadas($previa)) : $geos);
                if ($apply) {
                    $r = DB::transaction(function () use ($persona, $previa, $geos, $campaignId, $marca, $archivo, $nota) {
                        $id = $previa ?? $this->crearFicha($this->normalizarNueva($persona), $campaignId, $marca, $archivo);
                        $r = $this->set->agregarSistema($id, $geos, $nota);
                        $this->auditar($id, $marca, $r, $previa === null);

                        return $r;
                    });
                    $previa === null ? $cuenta['fichas_creadas']++ : null;
                    $cuenta['alcances_agregados'] += count($r['agregadas']) + count($r['volteadas']);
                    $cuenta['ya_viven_alli'] += count($r['origen']);
                }

                continue;
            }

            // A ficha id: of this campaign, active and alive.
            $ficha = Str::isUuid($decision) ? DB::table('lideres')->where('id', $decision)->where('campaign_id', $campaignId)->first() : null;
            if (! $ficha || ! $ficha->is_active || ($this->col('lideres', 'fallecido') && ($ficha->fallecido ?? false))) {
                $cuenta['invalidas_ficha']++;

                continue;
            }
            $cuenta['a_ficha']++;
            $propios = array_diff($geos, [$ficha->geographic_unit_id]);
            $cuenta['alcances_por_agregar'] += count(array_diff($propios, $this->marcadas($ficha->id)));
            if ($apply) {
                $r = DB::transaction(function () use ($ficha, $geos, $marca, $nota) {
                    $r = $this->set->agregarSistema($ficha->id, $geos, $nota);
                    $this->auditar($ficha->id, $marca, $r, false);

                    return $r;
                });
                $cuenta['alcances_agregados'] += count($r['agregadas']) + count($r['volteadas']);
                $cuenta['ya_viven_alli'] += count($r['origen']);
            } else {
                $cuenta['ya_viven_alli'] += count($geos) - count($propios);
            }
        }

        return $cuenta;
    }

    // «Socorro; Oiba, Suaita» -> [ids of the municipios of Santander, how many names are not one]. Same resolver as the Excel.
    private function municipiosDe(string $texto, array $mapa): array
    {
        $ids = [];
        $invalidos = 0;
        foreach (preg_split('/[;,]/', $texto) as $nombre) {
            if (trim($nombre) === '') {
                continue;
            }
            $mun = TextoExcel::sospechoso($nombre) ? null : ($mapa[TextoExcel::municipio($nombre)] ?? null);
            $mun ? $ids[$mun['id']] = true : $invalidos++;
        }

        return [array_keys($ids), $invalidos];
    }

    // The municipios where a ficha already has alcance marked.
    private function marcadas(string $liderId): array
    {
        return DB::table('lider_municipios_influencia')->where('lider_id', $liderId)->where('alcance_politico', true)->pluck('geographic_unit_id')->all();
    }

    // The fichas an earlier run of this load created in the campaign: [name key => id].
    private function fichasDeCarga(string $campaignId): array
    {
        if (! $this->col('lideres', 'origen')) {
            return [];
        }
        $out = [];
        foreach (DB::table('lideres')->where('campaign_id', $campaignId)->where('origen', self::ORIGEN)->get(['id', 'nombre']) as $f) {
            $out[TextoExcel::clave($f->nombre)] ??= $f->id;
        }

        return $out;
    }

    private function filasAmbiguas(array $ambiguas): array
    {
        $datos = $this->datosCandidatas($ambiguas);
        $out = [];
        foreach ($ambiguas as $a) {
            foreach ($a['candidatas'] as $id) {
                $f = $datos[$id] ?? null;
                $out[] = [implode(',', $a['persona']['filas']), implode(', ', $a['persona']['municipios']), $a['persona']['nombre'], implode(' / ', $a['persona']['telefonos']),
                    $a['razon'], $id, $f->nombre ?? '', $f->telefono ?? '', $f->municipio ?? ''];
            }
        }

        return $out;
    }
}
