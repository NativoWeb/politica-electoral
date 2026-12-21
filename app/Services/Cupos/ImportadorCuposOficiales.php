<?php

namespace App\Services\Cupos;

use App\Models\AuditLog;
use App\Services\Alcance\TextoExcel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;

// Loads the OFFICIAL cupos (curules) of the concejos from the Excel «concejos municipales Santander.xlsx» into `cupos_oficiales`
// (docs/alcance-politico.md, «Cupos 2027»). Never touches contests.seats. analizar() reads and validates everything and writes nothing;
// aplicar() writes in one transaction and only an analysis without errors. Public data (curules per municipio): no personal data.
class ImportadorCuposOficiales
{
    public const ACCION = 'CUPOS_OFICIALES_IMPORTADOS';

    public const CORPORACION = 'concejo';

    public const HOJA = 'Concejales Santander 2023';

    public const FUENTE = 'Registraduría/CNE: Elecciones territoriales 2023 – curules para concejo municipal';

    public const MIN = 1;

    public const MAX = 99;

    public function __construct(private readonly CuposElectorales $fuente) {}

    // ['errores' => [text], 'filas' => [['fila', 'excel', 'id', 'municipio', 'curules']], 'total_excel' => ?int, 'suma' => int, 'periodo', 'fuente',
    //  'archivo' => base name, 'diferencias' => [...]]. With errors nothing else is reliable and aplicar() refuses.
    public function analizar(string $archivo, string $periodo, string $fuente = self::FUENTE, string $hoja = self::HOJA): array
    {
        $errores = [];
        if (! preg_match('/^\d{4}-\d{4}$/', $periodo)) {
            $errores[] = "El periodo «{$periodo}» no tiene la forma AAAA-AAAA (p. ej. 2024-2027).";
        }
        if ($fuente === '' || mb_strlen($fuente) > 300) {
            $errores[] = 'La fuente debe tener entre 1 y 300 caracteres.';
        }
        [$filas, $total] = $this->leer($archivo, $hoja, $errores);
        $resueltas = $this->resolver($filas, $errores);

        $suma = array_sum(array_column($filas, 'curules'));
        if ($total !== null && $total !== $suma) {
            $errores[] = "La fila «TOTAL DE CURULES» dice {$total} y la suma de los municipios es {$suma}.";
        }

        $analisis = ['errores' => $errores, 'filas' => $resueltas, 'total_excel' => $total, 'suma' => $suma, 'periodo' => $periodo,
            'fuente' => $fuente, 'archivo' => basename(str_replace('\\', '/', $archivo)), 'diferencias' => []];
        if ($errores === []) {
            $analisis['diferencias'] = $this->diferencias($resueltas, $periodo);
        }

        return $analisis;
    }

    // Writes in one transaction. Idempotent: a row that already has the same cupos is not touched. Returns the counts.
    public function aplicar(array $analisis): array
    {
        if ($analisis['errores'] !== []) {
            throw new RuntimeException('El análisis tiene errores: no se escribe nada.');
        }
        if (! Schema::hasTable('cupos_oficiales')) {
            throw new RuntimeException('Falta la tabla cupos_oficiales: corre php artisan migrate.');
        }

        return DB::transaction(function () use ($analisis) {
            $cuenta = ['creadas' => 0, 'actualizadas' => 0, 'sin_cambio' => 0];
            $actuales = $this->actuales($analisis['periodo']);
            foreach ($analisis['filas'] as $f) {
                $previo = $actuales[$f['id']] ?? null;
                if ($previo === null) {
                    DB::table('cupos_oficiales')->insert(['id' => (string) Str::uuid(), 'corporacion' => self::CORPORACION, 'geographic_unit_id' => $f['id'],
                        'cupos' => $f['curules'], 'periodo' => $analisis['periodo'], 'fuente' => $analisis['fuente'], 'created_at' => now(), 'updated_at' => now()]);
                    $cuenta['creadas']++;
                } elseif ($previo !== $f['curules']) {
                    DB::table('cupos_oficiales')->where('corporacion', self::CORPORACION)->where('geographic_unit_id', $f['id'])
                        ->where('periodo', $analisis['periodo'])->update(['cupos' => $f['curules'], 'fuente' => $analisis['fuente'], 'updated_at' => now()]);
                    $cuenta['actualizadas']++;
                } else {
                    $cuenta['sin_cambio']++;
                }
            }
            if ($cuenta['creadas'] + $cuenta['actualizadas'] > 0) {
                AuditLog::create(['user_id' => null, 'action' => self::ACCION, 'entity_type' => 'cupos_oficiales', 'entity_id' => null,
                    'metadata' => ['corporacion' => self::CORPORACION, 'periodo' => $analisis['periodo'], 'archivo' => $analisis['archivo'],
                        'filas' => count($analisis['filas']), 'total' => $analisis['suma']] + $cuenta]);
            }

            return $cuenta;
        });
    }

    // [[fila, municipio, curules]] and the declared total (null when the sheet has none). Problems go to $errores.
    private function leer(string $archivo, string $hoja, array &$errores): array
    {
        if (! is_file($archivo)) {
            $errores[] = 'No existe el archivo.';

            return [[], null];
        }
        try {
            $reader = IOFactory::createReaderForFile($archivo);
            $reader->setReadDataOnly(true);
            $libro = $reader->load($archivo);
        } catch (\Throwable) {
            $errores[] = 'No se pudo leer el archivo como Excel.';

            return [[], null];
        }
        $sheet = null;
        foreach ($libro->getSheetNames() as $nombre) {
            if (TextoExcel::mayusculas($nombre) === TextoExcel::mayusculas($hoja)) {
                $sheet = $libro->getSheetByName($nombre);
            }
        }
        if (! $sheet) {
            $errores[] = "No hay una hoja «{$hoja}» en el archivo.";

            return [[], null];
        }
        $matriz = $sheet->toArray(null, true, true, false);

        $cab = null;
        foreach (array_slice($matriz, 0, 15, true) as $i => $row) {
            $mapa = [];
            foreach ($row as $c => $valor) {
                $mapa[TextoExcel::mayusculas((string) $valor)] = $c;
            }
            if (isset($mapa['DEPARTAMENTO'], $mapa['MUNICIPIO'], $mapa['CURULES'])) {
                $cab = ['fila' => $i, 'dep' => $mapa['DEPARTAMENTO'], 'mun' => $mapa['MUNICIPIO'], 'cur' => $mapa['CURULES']];
                break;
            }
        }
        if ($cab === null) {
            $errores[] = 'La hoja no tiene los encabezados Departamento, Municipio y Curules.';

            return [[], null];
        }

        $filas = [];
        $total = null;
        $totales = 0;
        $vistos = [];
        foreach ($matriz as $i => $row) {
            if ($i <= $cab['fila']) {
                continue;
            }
            $n = $i + 1;
            $dep = trim((string) ($row[$cab['dep']] ?? ''));
            $mun = TextoExcel::arreglar(trim((string) ($row[$cab['mun']] ?? '')));
            $cur = trim((string) ($row[$cab['cur']] ?? ''));
            if ($dep === '' && $mun === '' && $cur === '') {
                continue;
            }
            if (preg_match('/^TOTAL\b/', TextoExcel::mayusculas($mun))) {
                $totales++;
                if ($totales > 1) {
                    $errores[] = "Fila {$n}: hay más de una fila de total.";
                } elseif (! preg_match('/^\d+(\.0+)?$/', $cur)) {
                    $errores[] = "Fila {$n}: el total «{$cur}» no es un número entero.";
                } else {
                    $total = (int) $cur;
                }

                continue;
            }
            if ($totales > 0) {
                $errores[] = "Fila {$n}: hay datos después de la fila de total.";

                continue;
            }
            if ($mun === '') {
                $errores[] = "Fila {$n}: el municipio está vacío.";

                continue;
            }
            if ($dep !== '' && TextoExcel::mayusculas($dep) !== 'SANTANDER') {
                $errores[] = "Fila {$n}: el departamento «{$dep}» no es Santander.";
            }
            if (! preg_match('/^\d+(\.0+)?$/', $cur) || (int) $cur < self::MIN || (int) $cur > self::MAX) {
                $errores[] = "Fila {$n}: las curules de «{$mun}» («{$cur}») deben ser un entero entre ".self::MIN.' y '.self::MAX.'.';

                continue;
            }
            $clave = TextoExcel::municipio($mun);
            if (isset($vistos[$clave])) {
                $errores[] = "Fila {$n}: el municipio «{$mun}» está repetido (ya estaba en la fila {$vistos[$clave]}).";

                continue;
            }
            $vistos[$clave] = $n;
            $filas[] = ['fila' => $n, 'excel' => $mun, 'curules' => (int) $cur];
        }
        if ($filas === []) {
            $errores[] = 'La hoja no tiene municipios.';
        }

        return [$filas, $total];
    }

    // Each municipio of the Excel against the municipios of Santander (name without accents or case). Not found or ambiguous: error.
    private function resolver(array $filas, array &$errores): array
    {
        $porNombre = [];
        foreach ($this->municipiosSantander() as $m) {
            $porNombre[TextoExcel::municipio($m->canonical_name)][] = $m;
        }
        $out = [];
        foreach ($filas as $f) {
            $hallados = $porNombre[TextoExcel::municipio($f['excel'])] ?? [];
            if (count($hallados) === 0) {
                $errores[] = "Fila {$f['fila']}: el municipio «{$f['excel']}» no existe entre los municipios de Santander.";
            } elseif (count($hallados) > 1) {
                $errores[] = "Fila {$f['fila']}: el municipio «{$f['excel']}» es ambiguo (".count($hallados).' coincidencias en geographic_units).';
            } else {
                $out[] = $f + ['id' => $hallados[0]->id, 'municipio' => $hallados[0]->canonical_name];
            }
        }

        return $out;
    }

    // Municipios of Santander: type municipality, not under a departamento other than Santander (as CachedQueries does, without its cache).
    private function municipiosSantander(): array
    {
        return DB::table('geographic_units as g')
            ->leftJoin('geographic_units as prov', 'g.parent_id', '=', 'prov.id')
            ->leftJoin('geographic_units as dep', 'prov.parent_id', '=', 'dep.id')
            ->where('g.type', 'municipality')
            ->get(['g.id', 'g.canonical_name', 'prov.canonical_name as provincia', 'prov.type as parent_type', 'dep.canonical_name as departamento', 'dep.type as dep_type'])
            ->filter(function ($r) {
                $departamento = match (true) {
                    $r->parent_type === 'department' => $r->provincia,
                    $r->dep_type === 'department' => $r->departamento,
                    default => null,
                };

                return $departamento === null || $departamento === 'Santander';
            })->values()->all();
    }

    // municipio id => cupos already in cupos_oficiales for the periodo (empty without the table).
    private function actuales(string $periodo): array
    {
        if (! Schema::hasTable('cupos_oficiales')) {
            return [];
        }

        return DB::table('cupos_oficiales')->where('corporacion', self::CORPORACION)->where('periodo', $periodo)
            ->pluck('cupos', 'geographic_unit_id')->map(fn ($c) => (int) $c)->all();
    }

    // What the file would change: against contests.seats (what the card shows today) and against cupos_oficiales of the same periodo.
    private function diferencias(array $filas, string $periodo): array
    {
        $contests = $this->fuente->desdeContests()['concejo'];
        $actuales = $this->actuales($periodo);
        $d = ['contests_suma' => array_sum($contests), 'contests_coinciden' => 0, 'contests_difieren' => 0, 'contests_sin_dato' => 0,
            'tabla_nuevas' => 0, 'tabla_sin_cambio' => 0, 'tabla_actualizadas' => [], 'tabla_fuera_del_archivo' => 0, 'difieren' => []];
        foreach ($filas as $f) {
            $c = $contests[$f['id']] ?? null;
            if ($c === null) {
                $d['contests_sin_dato']++;
            } elseif ($c === $f['curules']) {
                $d['contests_coinciden']++;
            } else {
                $d['contests_difieren']++;
            }
            if ($c !== $f['curules']) {
                $d['difieren'][] = ['municipio' => $f['municipio'], 'oficial' => $f['curules'], 'contests' => $c];
            }
            $p = $actuales[$f['id']] ?? null;
            if ($p === null) {
                $d['tabla_nuevas']++;
            } elseif ($p === $f['curules']) {
                $d['tabla_sin_cambio']++;
            } else {
                $d['tabla_actualizadas'][] = ['municipio' => $f['municipio'], 'antes' => $p, 'ahora' => $f['curules']];
            }
        }
        $d['tabla_fuera_del_archivo'] = count(array_diff_key($actuales, array_flip(array_column($filas, 'id'))));

        return $d;
    }
}
