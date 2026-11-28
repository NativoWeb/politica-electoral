<?php

namespace App\Services\Eventos\Actas;

use App\Http\Controllers\Concerns\ScopesTerritory;
use App\Services\Eventos\ImportColumns;
use App\Support\GeoTerritory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// The municipio of a compromiso (event_compromisos.geographic_unit_id): one of Santander (every municipio when the
// departamento is not loaded) inside the current user's territory. A name typed in the Excel template is resolved by
// its canonical name or a geographic_aliases alias, without accents, case or a leading «Municipio de».
class CompromisoMunicipios
{
    use ScopesTerritory;

    public const SANTANDER_CODE = '68';

    private ?array $all = null;

    private ?array $names = null;

    // [{id, nombre}] the user may choose, by name.
    public function options(): array
    {
        $allowed = $this->allowedGeoIds();
        $out = [];
        foreach ($this->all() as $id => $nombre) {
            if ($allowed === null || in_array($id, $allowed, true)) {
                $out[] = ['id' => $id, 'nombre' => $nombre];
            }
        }

        return $out;
    }

    public function allowed(?string $id): bool
    {
        $allowed = $this->allowedGeoIds();

        return $id !== null && isset($this->all()[$id]) && ($allowed === null || in_array($id, $allowed, true));
    }

    public function name(?string $id): ?string
    {
        return $id === null ? null : ($this->all()[$id] ?? null);
    }

    // [id|null, motivo|null]: motivo 'desconocido' (no such municipio) or 'fuera' (outside the user's territory).
    public function resolve(?string $text): array
    {
        $key = self::key($text);
        if ($key === '') {
            return [null, null];
        }
        $id = $this->names()[$key] ?? null;
        if ($id === null) {
            return [null, 'desconocido'];
        }

        return $this->allowed($id) ? [$id, null] : [null, 'fuera'];
    }

    // «MUNICIPIO DE SIMACOTA», «Mpio. de Simacota» and «simacota» are the same key.
    public static function key(?string $text): string
    {
        $key = ImportColumns::normalize($text);

        return trim((string) preg_replace('/^(?:municipio|mpio|mun)\s+(?:de\s+)?/', '', $key));
    }

    // [id => canonical name] of the municipios of Santander, by name.
    private function all(): array
    {
        if ($this->all !== null) {
            return $this->all;
        }
        $query = DB::table('geographic_units')->where('type', 'municipality');
        $santander = DB::table('geographic_units')->where('type', 'department')
            ->where(fn ($q) => $this->whereCode($q)->orWhere('canonical_name', 'Santander'))
            ->value('id');
        if ($santander !== null) {
            $query->whereIn('id', GeoTerritory::selfAndDescendants($santander));
        }

        return $this->all = $query->orderBy('canonical_name')->pluck('canonical_name', 'id')->all();
    }

    private function whereCode($query)
    {
        return Schema::hasColumn('geographic_units', 'official_code') ? $query->where('official_code', self::SANTANDER_CODE) : $query->whereRaw('1 = 0');
    }

    // [key => id] by canonical name and by alias. A key shared by two municipios is left out: it would be a guess.
    private function names(): array
    {
        if ($this->names !== null) {
            return $this->names;
        }
        $pairs = [];
        foreach ($this->all() as $id => $nombre) {
            $pairs[] = [self::key($nombre), $id];
        }
        if ($this->all() !== [] && Schema::hasTable('geographic_aliases')) {
            foreach (array_chunk(array_keys($this->all()), 500) as $ids) {
                foreach (DB::table('geographic_aliases')->whereIn('geographic_unit_id', $ids)->get(['geographic_unit_id', 'raw_alias']) as $alias) {
                    $pairs[] = [self::key($alias->raw_alias), $alias->geographic_unit_id];
                }
            }
        }
        $names = [];
        $ambiguous = [];
        foreach ($pairs as [$key, $id]) {
            if ($key === '' || isset($ambiguous[$key])) {
                continue;
            }
            if (isset($names[$key]) && $names[$key] !== $id) {
                unset($names[$key]);
                $ambiguous[$key] = true;

                continue;
            }
            $names[$key] = $id;
        }

        return $this->names = $names;
    }
}
