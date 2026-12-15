<?php

namespace App\Support;

use Illuminate\Support\Str;

// The five cargos of the «2027» view of the Mapa Político (resources/js/lib/vista2027.js has the same list; a test checks both against
// database/seeders/CargoCategorySeeder.php). One place for PHP.
final class Cargos2027
{
    // clave => cargo as the catalog spells it
    public const LISTA = [
        'alcaldia' => 'Candidato Alcaldía 2027',
        'concejo' => 'Candidato Concejo 2027',
        'asamblea' => 'Candidato Asamblea 2027',
        'edil' => 'Candidato Edil 2027',
        'directorio' => 'Candidato Directorio 2027',
    ];

    // Case and accents ignored, as the filter by cargo does (lower(unaccent(trim(...)))).
    public static function normaliza(string $cargo): string
    {
        return Str::lower(Str::ascii(trim($cargo)));
    }

    // «edil» for «Candidato Edil 2027» (any case or accents), null for any other text.
    public static function clave(string $cargo): ?string
    {
        $buscado = self::normaliza($cargo);
        foreach (self::LISTA as $clave => $nombre) {
            if (self::normaliza($nombre) === $buscado) {
                return $clave;
            }
        }

        return null;
    }

    // The filter is the 2027 view only when EVERY cargo of it is one of the five (and there is at least one).
    public static function esVista(array $cargos): bool
    {
        $cargos = array_values(array_filter(array_map('trim', $cargos), fn ($c) => $c !== ''));

        return $cargos !== [] && ! array_filter($cargos, fn ($c) => self::clave($c) === null);
    }
}
