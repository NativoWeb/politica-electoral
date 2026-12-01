<?php

namespace App\Support;

use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

// Name search ignoring case and accents («dario» finds «Darío»). On PostgreSQL it uses public.f_unaccent, the
// IMMUTABLE wrapper of unaccent that the trigram index lideres_nombre_unaccent_trgm is built on (migration
// 2026_12_01_200001); unaccent itself is STABLE and cannot be indexed. Without that function (the migration could not
// create it) it falls back to a plain ILIKE, and on SQLite (tests) to LIKE.
class NombreSinTildes
{
    public const FUNCION = 'f_unaccent';

    private const CACHE_KEY = 'nombre-sin-tildes:f_unaccent';

    private static ?bool $disponible = null;

    // $patron is already a LIKE pattern (escaped, with its %).
    public static function where(Builder $query, string $columna, string $patron): void
    {
        if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/', $columna)) {
            throw new InvalidArgumentException("Columna inválida: {$columna}");
        }
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $query->where($columna, 'like', $patron);

            return;
        }
        self::disponible()
            ? $query->whereRaw('public.'.self::FUNCION."({$columna}) ILIKE public.".self::FUNCION.'(?)', [$patron])
            : $query->where($columna, 'ilike', $patron);
    }

    public static function disponible(): bool
    {
        return self::$disponible ??= (bool) Cache::remember(self::CACHE_KEY, 3600, fn () => DB::table('pg_proc as p')
            ->join('pg_namespace as n', 'n.oid', '=', 'p.pronamespace')
            ->where('n.nspname', 'public')->where('p.proname', self::FUNCION)->exists());
    }

    // After the migration (up or down) the next request asks again.
    public static function olvidar(): void
    {
        self::$disponible = null;
        Cache::forget(self::CACHE_KEY);
    }
}
