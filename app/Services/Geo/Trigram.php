<?php

namespace App\Services\Geo;

// pg_trgm's similarity() in PHP, for short lists matched in memory (the ~90 polling stations of a municipio): words are
// runs of letters and digits, lowercased, each padded with two spaces before and one after; the score is shared
// trigrams over all distinct trigrams of both texts.
class Trigram
{
    public static function similarity(string $a, string $b): float
    {
        $ta = self::trigrams($a);
        $tb = self::trigrams($b);
        if ($ta === [] || $tb === []) {
            return 0.0;
        }
        $shared = count(array_intersect_key($ta, $tb));

        return $shared / (count($ta) + count($tb) - $shared);
    }

    // Trigrams already worked out (a pure function): the same ~90 names are compared with thousands of texts. Bounded.
    private const MEMO_MAX = 5000;

    private static array $memo = [];

    // Long jobs (the puestos of a reference, geo:asignar-comunas) empty it when they finish.
    public static function olvidar(): void
    {
        self::$memo = [];
    }

    /** @return array<string, true> */
    public static function trigrams(string $text): array
    {
        if (isset(self::$memo[$text])) {
            return self::$memo[$text];
        }
        if (count(self::$memo) >= self::MEMO_MAX) {
            self::$memo = [];
        }

        return self::$memo[$text] = self::calcular($text);
    }

    /** @return array<string, true> */
    private static function calcular(string $text): array
    {
        $out = [];
        preg_match_all('/[a-z0-9]+/', strtolower($text), $words);
        foreach ($words[0] as $word) {
            $padded = '  '.$word.' ';
            for ($i = 0, $n = strlen($padded) - 2; $i < $n; $i++) {
                $out[substr($padded, $i, 3)] = true;
            }
        }

        return $out;
    }
}
