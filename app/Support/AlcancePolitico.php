<?php

namespace App\Support;

use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Alcance político (docs/alcance-politico.md): the municipios, besides its origin (lideres.geographic_unit_id), where
// a ficha is also LISTED and can be OPENED read-only. Marked by hand in lider_municipios_influencia.alcance_politico.
// It never edits, never counts (cards, metas, Campañas, the WhatsApp agent, mass sends and offline stay by origin) and
// never decides the grupo político: every query that uses it already comes filtered by campaign.
final class AlcancePolitico
{
    // Everything the user may see (origin + alcance), only the fichas of the origin, only those that appear by alcance.
    public const AMBOS = 'ambos';

    public const ORIGEN = 'origen';

    public const SOLO = 'solo';

    public const MODOS = [self::AMBOS, self::ORIGEN, self::SOLO];

    public const MAX_MUNICIPIOS = 100;

    private static ?bool $disponible = null;

    // The mode of a request of the web screens (and their exports): ?alcance=, «ambos» when absent. A request built by
    // code (the WhatsApp agent builds its own listing requests) has no route: it stays «origen» unless it asks.
    public static function modoDe(Request $request): string
    {
        $valor = $request->input('alcance');

        return is_string($valor) && in_array($valor, self::MODOS, true) ? $valor : ($request->route() !== null ? self::AMBOS : self::ORIGEN);
    }

    // Until the migration runs (or in a database without the table) or with ALCANCE_POLITICO_ACTIVO=false the feature is off.
    public static function disponible(): bool
    {
        return self::$disponible ??= config('alcance.activo', true)
            && Schema::hasTable('lider_municipios_influencia')
            && Schema::hasColumn('lider_municipios_influencia', 'alcance_politico');
    }

    public static function olvidar(): void
    {
        self::$disponible = null;
    }

    // One cheap query per request: when nobody has alcance in these municipios the listings add nothing to their SQL
    // (so the day it is deployed their queries are identical to the old ones).
    public static function hayEn(array $geoIds): bool
    {
        if ($geoIds === [] || ! self::disponible()) {
            return false;
        }

        return DB::table('lider_municipios_influencia')->where('alcance_politico', true)->whereIn('geographic_unit_id', $geoIds)->exists();
    }

    // The ficha ids with alcance in any of these municipios. Used as «lideres.id IN (...)»: not correlated, so
    // PostgreSQL evaluates it once as a hashed subplan.
    public static function liderIdsEn(array $geoIds): QueryBuilder
    {
        return DB::table('lider_municipios_influencia')->select('lider_id')
            ->where('alcance_politico', true)->whereIn('geographic_unit_id', $geoIds);
    }

    // The geographic unit ids that count as «origin» of a listing, null = no restriction; $buscados are the ids of the
    // municipio the user filtered by (null without that filter); $permitidos the user's territory (null = all).
    public static function conjunto(?array $buscados, ?array $permitidos): ?array
    {
        if ($buscados !== null) {
            return $permitidos === null ? $buscados : array_values(array_intersect($buscados, $permitidos));
        }

        return $permitidos;
    }

    // Whether a row shown by a listing is there only by alcance: its origin is not in the origin set (nor, for a ficha
    // without unit, the municipio text the listing also matches). $origen null = the listing has no alcance arm.
    public static function esPorAlcance(?array $origen, ?string $municipioTexto, object|array $fila): bool
    {
        $fila = (object) $fila;
        if ($origen === null) {
            return false;
        }
        $geo = $fila->geographic_unit_id ?? null;
        if ($geo !== null && in_array($geo, $origen, true)) {
            return false;
        }

        return ! ($geo === null && $municipioTexto !== null && ($fila->municipio ?? null) === $municipioTexto);
    }

    // The marked alcance of one ficha for a screen: [{id: geographic unit, nombre, provincia}], what Electo assigned
    // (read only, does not count) and how many alcance rows lie outside the viewer's territory (kept, not shown).
    // $permitidos = the territory of who looks (null = all).
    public static function fichaPayload(string $liderId, ?array $permitidos): array
    {
        $asignables = ['alcance_municipios_asignables' => self::municipiosAsignables($permitidos)];
        if (! self::disponible()) {
            return ['alcance_politico' => [], 'asignaciones_electo' => [], 'alcance_fuera_de_territorio' => 0] + $asignables;
        }
        $filas = DB::table('lider_municipios_influencia')->where('lider_id', $liderId)->orderBy('municipio_name')->get();
        $visible = fn ($f) => $permitidos === null || in_array($f->geographic_unit_id, $permitidos, true);
        $marcadas = $filas->filter(fn ($f) => (bool) $f->alcance_politico);

        return [
            'alcance_politico' => $marcadas->filter($visible)->map(fn ($f) => [
                'id' => $f->geographic_unit_id, 'nombre' => $f->municipio_name, 'provincia' => $f->provincia_name,
            ])->values()->all(),
            'asignaciones_electo' => $filas->filter(fn ($f) => ! $f->alcance_politico && $f->origen === 'electo' && $visible($f))->map(fn ($f) => [
                'id' => $f->geographic_unit_id, 'nombre' => $f->municipio_name, 'provincia' => $f->provincia_name, 'nota' => $f->nota,
            ])->values()->all(),
            'alcance_fuera_de_territorio' => $marcadas->reject($visible)->count(),
        ] + $asignables;
    }

    // Which municipios the viewer may assign as alcance (what SetAlcancePolitico accepts): null = any municipio (no limited
    // territory), otherwise the ids of their territory that are municipios. Only ids of their own territory, nothing else.
    public static function municipiosAsignables(?array $permitidos): ?array
    {
        if ($permitidos === null) {
            return null;
        }

        return $permitidos === [] ? [] : DB::table('geographic_units')->whereIn('id', $permitidos)->where('type', 'municipality')->pluck('id')->values()->all();
    }
}
