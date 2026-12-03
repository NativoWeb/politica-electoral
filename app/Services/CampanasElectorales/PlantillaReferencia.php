<?php

namespace App\Services\CampanasElectorales;

use App\Models\ElectoralCampaign;
use App\Models\ElectoralCampaignReference;
use App\Services\Geo\PuestoNormalizer;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Reader\XLSX\Options as ReaderOptions;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

// The Excel of an elección de referencia: one row per territory of the campaign and one per puesto of its municipios,
// with the figures already saved, so the team corrects over what is there. Reading: an empty cell changes nothing; a
// PUESTO row whose name is not in the list asks to create it (ReferenciasService decides). One bad row and nothing is
// saved: every problem comes back as «Fila N: …».
class PlantillaReferencia
{
    public const COLUMNAS = ['NIVEL', 'CÓDIGO', 'MUNICIPIO', 'TERRITORIO / PUESTO', 'PUESTOS', 'MESAS', 'HABILITADOS', 'HOMBRES', 'MUJERES', 'VOTARON', 'NOTA'];

    public const SIN_COMUNA = 'Sin comuna en la lista: no suma en ninguna comuna, no se digita.';

    private const NIVELES = ['MUNICIPIO' => 'municipio', 'COMUNA' => 'comuna', 'CORREGIMIENTO' => 'comuna', 'PUESTO' => 'puesto'];

    private const NOMBRE = ['TERRITORIO / PUESTO', 'TERRITORIO/PUESTO', 'TERRITORIO', 'PUESTO', 'NOMBRE'];

    public function descargar(ElectoralCampaign $c, ElectoralCampaignReference $ref, array $pantalla): StreamedResponse
    {
        $filename = 'referencia-'.(Str::slug($c->name) ?: 'campana').'-'.(Str::slug($ref->nombre) ?: 'referencia').'.xlsx';

        return new StreamedResponse(function () use ($pantalla) {
            $options = new Options;
            foreach ([1 => 13, 2 => 13, 3 => 22, 4 => 48, 5 => 11, 6 => 11, 7 => 14, 8 => 12, 9 => 12, 10 => 12, 11 => 60] as $col => $width) {
                $options->setColumnWidth($width, $col);
            }
            $writer = new Writer($options);
            $writer->openToFile('php://output');
            $writer->getCurrentSheet()->setName('Datos');
            $header = (new Style)->setFontBold()->setFontColor(Color::WHITE)->setBackgroundColor('003B71');
            // A sum is gray: it is read, not typed.
            $suma = (new Style)->setFontItalic()->setFontColor('595959')->setBackgroundColor('EDEDED');
            $writer->addRow(Row::fromValues(self::COLUMNAS, $header));
            foreach (self::filas($pantalla) as $r) {
                $writer->addRow(Row::fromValues($r, str_starts_with((string) $r[10], 'Se calcula sola') ? $suma : null));
            }
            $writer->close();
        }, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    // The rows in screen order: a municipio, its puestos without comuna, then each comuna followed by its puestos.
    public static function filas(array $pantalla): array
    {
        $codigoDe = array_column($pantalla['filas'], 'codigo', 'id');
        $nombreDe = array_column($pantalla['filas'], 'nombre', 'id');
        $puestosDe = [];
        foreach ($pantalla['puestos'] as $p) {
            $puestosDe[$p['comuna_id'] ?? $p['municipio_id']][] = $p;
        }
        $municipioDe = fn (array $f) => $nombreDe[$f['municipio_id']] ?? '';
        $cifras = fn (?array $v, bool $puesto) => array_map(fn ($campo) => $puesto && $campo === 'puestos' ? null : ($v[$campo] ?? null), ReferenciasService::CAMPOS);

        $out = [];
        foreach ($pantalla['filas'] as $f) {
            $esMunicipio = $f['tipo'] === 'municipality';
            $conComunas = $esMunicipio && ($f['con_comunas'] ?? false);
            $out[] = [$esMunicipio ? 'MUNICIPIO' : 'COMUNA', (string) $f['codigo'], PlantillaMetas::texto($esMunicipio ? $f['nombre'] : $municipioDe($f)),
                PlantillaMetas::texto($f['nombre']), ...$cifras($f['valores'], false), self::nota($f, $conComunas, count($puestosDe[$f['id']] ?? []))];
            foreach ($puestosDe[$f['id']] ?? [] as $p) {
                // A puesto without comuna in a municipio with comunas sums nowhere: its figures are not offered to type.
                $suelto = $conComunas && $p['comuna_id'] === null;
                $out[] = ['PUESTO', (string) ($codigoDe[$p['comuna_id'] ?? $p['municipio_id']] ?? $codigoDe[$p['municipio_id']] ?? ''),
                    PlantillaMetas::texto($nombreDe[$p['municipio_id']] ?? ''), PlantillaMetas::texto($p['nombre']), ...$cifras($suelto ? null : $p['valores'], true),
                    $suelto ? self::SIN_COMUNA : ''];
            }
        }

        return $out;
    }

    // What the NOTA column says of a territory: a sum is worked out alone; one with puestos below may be typed only
    // while its puestos are empty.
    private static function nota(array $f, bool $conComunas, int $puestos): string
    {
        if ($f['calculado'] ?? false) {
            $n = (int) ($f['suma']['con'] ?? 0);
            $de = $f['suma']['nivel'] === 'comunas' ? ($n === 1 ? 'comuna' : 'comunas') : ($n === 1 ? 'puesto' : 'puestos');

            return "Se calcula sola: suma de {$n} {$de}. Si cambias sus ".($f['suma']['nivel'] === 'comunas' ? 'comunas' : 'puestos')
                .', deja esta fila como está o vacía.';
        }
        if ($conComunas) {
            return 'Se calcula sola si escribes sus comunas o puestos; si no, escríbela aquí.';
        }

        return $puestos > 0 ? 'Se calcula sola si escribes sus puestos; si no, escríbela aquí.' : '';
    }

    /**
     * The figures of the file as a batch for ReferenciasService, with the Excel row of each item and the errors of the
     * rows that could not be read (those rows are left out of the batch).
     *
     * @return array{items: array<int, array<string, mixed>>, filas: array<int, int>, errores: array<int, string>}
     *
     * @throws MetasInvalidas when the file itself is not usable (no headings, too many rows, unreadable)
     */
    public function leer(string $path, array $filas): array
    {
        $porCodigo = [];
        foreach ($filas as $f) {
            if ($f['codigo'] !== null && $f['codigo'] !== '') {
                $porCodigo[mb_strtoupper(trim((string) $f['codigo']))] = $f;
            }
        }
        $max = (int) config('campanas_electorales.importacion.max_filas');
        $errores = [];
        $items = [];
        $filaDe = [];
        $vistos = [];
        $leidas = 0;
        $columnas = null;

        $options = new ReaderOptions;
        $options->SHOULD_PRESERVE_EMPTY_ROWS = true;
        $reader = new Reader($options);
        try {
            $reader->open($path);
            foreach ($reader->getSheetIterator() as $sheet) {
                $numero = 0;
                foreach ($sheet->getRowIterator() as $row) {
                    $numero++;
                    $valores = $row->toArray();
                    if ($columnas === null) {
                        $columnas = $this->columnas($valores);
                        if ($columnas === null) {
                            self::fallar('La primera fila debe tener las columnas NIVEL, CÓDIGO, TERRITORIO / PUESTO y al menos una cifra (MESAS, HABILITADOS…): usa la plantilla de la referencia.');
                        }

                        continue;
                    }
                    if ($this->vacia($valores)) {
                        continue;
                    }
                    if (++$leidas > $max) {
                        self::fallar('El archivo tiene más de '.TerritorioCampana::miles($max).' filas.');
                    }
                    $leido = $this->fila($valores, $columnas, $porCodigo, $numero, $vistos);
                    if ($leido['errores']) {
                        array_push($errores, ...$leido['errores']);

                        continue;
                    }
                    if ($leido['item'] !== null) {
                        $filaDe[count($items)] = $numero;
                        $items[] = $leido['item'];
                    }
                }
                break;
            }
        } catch (MetasInvalidas $e) {
            throw $e;
        } catch (Throwable) {
            self::fallar('No pudimos leer el archivo: sube el .xlsx de la plantilla.');
        } finally {
            $reader->close();
        }

        if ($columnas === null) {
            self::fallar('El archivo está vacío: usa la plantilla de la referencia.');
        }

        return ['items' => $items, 'filas' => $filaDe, 'errores' => $errores];
    }

    // One row of the file: its item (null when it brings no figure) or its errors.
    private function fila(array $valores, array $columnas, array $porCodigo, int $numero, array &$vistos): array
    {
        $errores = [];
        $nivelTexto = PlantillaMetas::normalizar(PlantillaMetas::celdaTexto($valores[$columnas['nivel']] ?? null));
        $nivel = self::NIVELES[$nivelTexto] ?? null;
        $codigo = mb_strtoupper(trim(PlantillaMetas::celdaTexto($valores[$columnas['codigo']] ?? null)));
        $nombre = trim((string) preg_replace('/\s+/u', ' ', PlantillaMetas::celdaTexto($valores[$columnas['nombre']] ?? null)));
        $nombre = preg_match("/^'[=+\\-@]/", $nombre) ? substr($nombre, 1) : $nombre;

        if ($nivel === null) {
            return ['item' => null, 'errores' => ["Fila {$numero}: NIVEL debe ser MUNICIPIO, COMUNA o PUESTO."]];
        }
        if ($codigo === '') {
            return ['item' => null, 'errores' => ["Fila {$numero}: falta el código del territorio."]];
        }
        $f = $porCodigo[$codigo] ?? null;
        if ($f === null) {
            return ['item' => null, 'errores' => ["Fila {$numero}: el código {$codigo} no es de esta campaña."]];
        }

        $item = [];
        if ($nivel === 'municipio' || $nivel === 'comuna') {
            $esMunicipio = $f['tipo'] === 'municipality';
            if ($nivel === 'municipio' && ! $esMunicipio) {
                return ['item' => null, 'errores' => ["Fila {$numero}: el código {$codigo} es de una comuna o corregimiento: usa NIVEL COMUNA."]];
            }
            if ($nivel === 'comuna' && $esMunicipio) {
                return ['item' => null, 'errores' => ["Fila {$numero}: el código {$codigo} es de un municipio: usa NIVEL MUNICIPIO."]];
            }
            $clave = 'u:'.$f['id'];
            $item['geographic_unit_id'] = $f['id'];
        } else {
            $norm = PuestoNormalizer::normalize($nombre);
            if ($norm === '') {
                return ['item' => null, 'errores' => ["Fila {$numero}: falta el nombre del puesto."]];
            }
            $clave = 'p:'.$f['municipio_id'].'|'.$norm;
            $item['puesto_nuevo'] = ['nombre' => $nombre, 'municipio_id' => $f['municipio_id'],
                'comuna_id' => $f['tipo'] === 'municipality' ? null : $f['id']];
        }
        if (isset($vistos[$clave])) {
            $que = $nivel === 'puesto' ? "el puesto «{$nombre}»" : "el código {$codigo}";

            return ['item' => null, 'errores' => ["Fila {$numero}: {$que} está repetido (fila {$vistos[$clave]})."]];
        }
        $vistos[$clave] = $numero;

        foreach ($columnas['campos'] as $indice => $campo) {
            [$valor, $error] = PlantillaMetas::numero($valores[$indice] ?? null);
            if ($error !== null) {
                $errores[] = 'Fila '.$numero.': '.strtoupper($campo).' '.$error;
            } elseif ($valor !== null) {
                if ($nivel === 'puesto' && $campo === 'puestos') {
                    $errores[] = "Fila {$numero}: PUESTOS va solo en el municipio o la comuna, no en un puesto.";
                } else {
                    $item[$campo] = $valor;
                }
            }
        }
        if ($errores) {
            return ['item' => null, 'errores' => $errores];
        }

        return ['item' => count($item) > 1 ? $item : null, 'errores' => []];
    }

    private function columnas(array $valores): ?array
    {
        $out = ['nivel' => null, 'codigo' => null, 'nombre' => null, 'campos' => []];
        foreach ($valores as $i => $v) {
            $h = PlantillaMetas::normalizar(PlantillaMetas::celdaTexto($v));
            $campo = strtolower($h);
            if ($h === 'NIVEL') {
                $out['nivel'] = $i;
            } elseif ($h === 'CODIGO' || $h === 'CODIGO DANE') {
                $out['codigo'] = $i;
            } elseif (in_array($h, self::NOMBRE, true) && $out['nombre'] === null) {
                $out['nombre'] = $i;
            } elseif (in_array($campo, ReferenciasService::CAMPOS, true)) {
                $out['campos'][$i] = $campo;
            }
        }

        return $out['nivel'] === null || $out['codigo'] === null || $out['nombre'] === null || $out['campos'] === [] ? null : $out;
    }

    private function vacia(array $valores): bool
    {
        foreach ($valores as $v) {
            if ($v !== null && trim(PlantillaMetas::celdaTexto($v)) !== '') {
                return false;
            }
        }

        return true;
    }

    private static function fallar(string $mensaje): never
    {
        throw new MetasInvalidas([['indice' => null, 'campo' => null, 'mensaje' => $mensaje]]);
    }
}
