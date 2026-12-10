<?php

namespace App\Services\Alcance;

use Illuminate\Support\Str;

// Normalization of what the «lideres provincia comunera» Excel carries (names, phones, municipios) so that two
// spellings of the same thing compare equal. Pure functions: nothing here reads the database.
final class TextoExcel
{
    // Words that do not tell two names apart.
    private const VACIAS = ['DE', 'DEL', 'LA', 'LOS', 'LAS', 'Y', 'E'];

    // The Excel mixes encodings: «CONTRATACIÃ“N», «PEÃ‘A»... Undo the double encoding (UTF-8 read as Windows-1252, or as
    // ISO-8859-1) when that is what it is; a text that cannot be undone cleanly stays as it came.
    public static function arreglar(?string $texto): string
    {
        $texto = trim((string) $texto);
        if ($texto !== '' && preg_match('/Ã|Â|â€/u', $texto)) {
            foreach (['Windows-1252', 'ISO-8859-1'] as $codificacion) {
                $nuevo = @mb_convert_encoding($texto, $codificacion, 'UTF-8');
                if (is_string($nuevo) && $nuevo !== '' && mb_check_encoding($nuevo, 'UTF-8') && substr_count($nuevo, '?') <= substr_count($texto, '?')) {
                    return $nuevo;
                }
            }
        }

        return $texto;
    }

    // The text still has encoding debris after fixing it («Ã», «Â», the replacement character): it must not become data.
    public static function sospechoso(?string $texto): bool
    {
        return (bool) preg_match('/Ã|Â|\x{FFFD}|â€/u', self::arreglar($texto));
    }

    // A «name» that is really free text: a comma, digits, parentheses, «/», «:», «;», « - algo», «esposo de…», «hijo de…»,
    // «Y ESPOSA», «ESPOSA X», or six words or more (not counting «DE/DEL/LA/LOS/LAS/Y»).
    public static function nombreLibre(?string $nombre): bool
    {
        $original = self::arreglar($nombre);
        $texto = self::mayusculas($original);
        $parentesco = 'ESPOS[OA]|HIJ[OA]|MADRE|PADRE|AMIG[OA]|HERMAN[OA]|SUEGR[OA]|CUNAD[OA]|PRIM[OA]|TI[OA]|SOBRIN[OA]|NIET[OA]|YERNO|NUERA|COMPANER[OA]|CONOCID[OA]|REFERID[OA]|VIUD[OA]|NOVI[OA]|CONYUGE';

        return preg_match('/[,()\/:;]|\s-\s|\d/u', $original) === 1
            || count(self::palabras($original)) >= 6
            || preg_match('/\b('.$parentesco.')\s+(DE|DEL)\b/', $texto) === 1
            || preg_match('/\bY\s+('.$parentesco.')\b/', $texto) === 1
            || preg_match('/^('.$parentesco.')\s/', $texto) === 1;
    }

    // «Pérez Ruiz» and «Pérez Ruiz Jr» are two people; so are names that differ by one short word.
    public static function diferenciaDePersona(string $a, string $b): bool
    {
        $pa = $a === '' ? [] : explode(' ', $a);
        $pb = $b === '' ? [] : explode(' ', $b);
        $dif = array_merge(array_diff($pa, $pb), array_diff($pb, $pa));

        foreach ($dif as $palabra) {
            if (in_array($palabra, ['JR', 'SR', 'II', 'III', 'HIJO', 'PADRE'], true)) {
                return true;
            }
        }

        return count($dif) === 1 && strlen($dif[0]) <= 3;
    }

    // «Contratación» and «CONTRATACIÓN» and «Contratacion» are the same: upper case, no accents, only letters and digits.
    public static function mayusculas(?string $texto): string
    {
        $ascii = Str::upper(Str::ascii(self::arreglar($texto)));

        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^A-Z0-9]+/', ' ', $ascii)));
    }

    // The words of a name without «DE/DEL/LA/LOS...», each once.
    public static function palabras(?string $nombre): array
    {
        $palabras = array_filter(explode(' ', self::mayusculas($nombre)), fn ($p) => $p !== '' && ! in_array($p, self::VACIAS, true));

        return array_values(array_unique($palabras));
    }

    // The same set of words in any order gives the same key.
    public static function clave(?string $nombre): string
    {
        $palabras = self::palabras($nombre);
        sort($palabras);

        return implode(' ', $palabras);
    }

    // The municipio as it is compared: «EL GUACAMAYO» and «El Guacamayo».
    public static function municipio(?string $texto): string
    {
        return self::mayusculas($texto);
    }

    // The trigram set of pg_trgm: each word padded with two spaces before and one after.
    private static function trigramas(string $clave): array
    {
        $set = [];
        foreach (explode(' ', $clave) as $palabra) {
            if ($palabra === '') {
                continue;
            }
            $padded = '  '.$palabra.' ';
            for ($i = 0, $n = strlen($padded) - 2; $i < $n; $i++) {
                $set[substr($padded, $i, 3)] = true;
            }
        }

        return $set;
    }

    // pg_trgm's similarity() between two keys (0 to 1).
    public static function similitud(string $a, string $b): float
    {
        if ($a === $b) {
            return $a === '' ? 0.0 : 1.0;
        }
        $ta = self::trigramas($a);
        $tb = self::trigramas($b);
        if (! $ta || ! $tb) {
            return 0.0;
        }
        $comunes = count(array_intersect_key($ta, $tb));

        return $comunes / (count($ta) + count($tb) - $comunes);
    }

    // Every phone of a cell, and whether it had something that is not an interpretable phone.
    // Valid ones are 10 digits (a cellphone, with or without 57) or 7 (a landline): «3009990001 - 6001234»,
    // «300 999 0001», «300-999-0001», «3009990001 6001234», «3009990001-3001234567». Anything else with digits is NOT a
    // phone and is not patched together from neighbouring digits (300888000000, 3.00999E+9, 3009990001.5): the cell is
    // «ilegible» and a person must look at it.
    // @return array{telefonos: list<string>, ilegible: bool}
    public static function leerContacto(?string $celda): array
    {
        $out = [];
        $ilegible = false;
        // « - » with spaces, «/», «,», «;» and «y» separate two numbers; a hyphen inside a number does not.
        foreach (preg_split('/\s+-\s+|\s*[\/,;]\s*|\s+y\s+/iu', self::arreglar($celda)) as $trozo) {
            if (! preg_match('/\d/', $trozo)) {
                continue;
            }
            // Scientific notation or a decimal («3.00999E+9», «3009990001.5»): Excel damaged the number.
            if (preg_match('/\d[eE][+-]?\d/', $trozo) || preg_match('/^\s*\d+\.\d{1,2}\s*$/', $trozo)) {
                $ilegible = true;

                continue;
            }
            $todo = self::valido(preg_replace('/\D/', '', $trozo));
            if ($todo !== null) {
                $out[] = $todo;

                continue;
            }
            // Blocks between spaces («3009990001 6001234») or between hyphens («3009990001-3001234567»), only when every
            // block is a phone.
            foreach ([preg_split('/\s+/', trim($trozo)), preg_split('/\s*-\s*/', trim($trozo))] as $bloques) {
                $validos = array_map(fn ($b) => self::valido(preg_replace('/\D/', '', $b)), $bloques);
                if (count($bloques) > 1 && ! in_array(null, $validos, true)) {
                    array_push($out, ...$validos);

                    continue 2;
                }
            }
            $ilegible = true;
        }

        return ['telefonos' => array_values(array_unique($out)), 'ilegible' => $ilegible];
    }

    public static function telefonos(?string $celda): array
    {
        return self::leerContacto($celda)['telefonos'];
    }

    // One phone as it is compared: its last 10 digits (a 7-digit landline as is); null when it is not one.
    public static function telefono(?string $valor): ?string
    {
        return self::valido(preg_replace('/\D/', '', (string) $valor));
    }

    private static function valido(string $digitos): ?string
    {
        if (strlen($digitos) === 12 && str_starts_with($digitos, '57')) {
            $digitos = substr($digitos, 2);
        }

        return in_array(strlen($digitos), [7, 10], true) ? $digitos : null;
    }
}
