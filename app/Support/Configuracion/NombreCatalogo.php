<?php

namespace App\Support\Configuracion;

use Illuminate\Support\Str;

// The ONE place that decides when two names of a list are "the same": lower case, no accents or diaeresis (ñ = n),
// no punctuation, one space between words. «Policia nacional», « POLICÍA   NACIONAL. » and «Policía Nacional» are
// the same name; so are «Otra», «otro», «Otras» and «Otros» (canonico). Used by the migration that fills
// catalogo_opciones.nombre_normalizado, by the model that keeps it and by the quick creation of the Ayudas lists.
// Works without ext-intl: marks of decomposed text (NFD) are removed first, precomposed letters (NFC) by Str::ascii.
class NombreCatalogo
{
    // Spellings of «Otra/Otro»: reserved in every list that has it, all of them are the same name.
    public const OTRA = 'otra';

    public const OTRA_VARIANTES = ['otra', 'otro', 'otras', 'otros'];

    // Words of the screen that mean «no choice»: not an option of the list.
    public const VACIOS = ['aun no se sabe', 'ninguno', 'ninguna'];

    // What is shown: trimmed, inner whitespace (also non-breaking) collapsed, accents and capitals as written.
    public static function etiqueta(string $nombre): string
    {
        return trim((string) preg_replace('/[\s\p{Z}\p{Cc}\p{Cf}]+/u', ' ', $nombre));
    }

    // Comparison form; '' when nothing letter or digit is left (only symbols, emojis, punctuation).
    public static function normalizar(string $nombre): string
    {
        $s = str_replace(["'", '’', '‘', '`', '´', '.'], '', $nombre);
        $s = (string) preg_replace('/[^\p{L}\p{N}\p{Mn}]+/u', ' ', $s);
        $s = (string) preg_replace('/\p{Mn}+/u', '', $s);
        $s = strtolower(Str::ascii($s));
        $s = (string) preg_replace('/[^a-z0-9]+/', ' ', $s);

        return trim($s);
    }

    // The key stored in nombre_normalizado and compared: normalizar() with every «Otra/Otro» spelling as one.
    public static function canonico(string $nombre): string
    {
        $n = self::normalizar($nombre);

        return in_array($n, self::OTRA_VARIANTES, true) ? self::OTRA : $n;
    }

    public static function esOtra(string $nombre): bool
    {
        return self::canonico($nombre) === self::OTRA;
    }

    public static function esVacio(string $nombre): bool
    {
        return in_array(self::normalizar($nombre), self::VACIOS, true);
    }
}
