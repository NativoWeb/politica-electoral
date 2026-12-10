<?php

namespace App\Actions\Votantes;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Concerns\ScopesTerritory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

// Sets the alcance político of one ficha: the municipios, besides its origin, where it is also listed and opened
// read-only (docs/alcance-politico.md). Same door as editing the ficha: its grupo político and, for someone with a
// limited territory, its origin inside the territory. Whoever has a limited territory only adds municipios inside it
// and neither sees nor removes the ones outside (they are kept).
// Rows Electo assigned (alcance_politico = false) are never touched, except to take one as alcance (it is flipped)
// and to give it back (a row from Electo goes back to informative; a hand-made one is deleted).
class SetAlcancePolitico
{
    use ScopesTerritory;

    // Ids (geographic units) of the ficha's alcance before and after, for the audit trail.
    public array $antes = [];

    public array $despues = [];

    // $municipios: the full set of municipios the user wants as alcance (inside their territory when limited).
    // $incremental: $municipios are only ADDED to the alcance the ficha has when the lock is taken (read inside the
    // transaction, so two simultaneous additions do not overwrite each other).
    public function handle(string $liderId, array $municipios, ?string $userId, ?string $nota = null, bool $incremental = false): void
    {
        $pedidos = array_values(array_unique($municipios));

        DB::transaction(function () use ($liderId, $pedidos, $userId, $nota, $incremental) {
            $lider = DB::table('lideres')->where('id', $liderId)->lockForUpdate()->first();
            if (! $lider) {
                throw new BusinessRuleException('No encontrado.', 404);
            }
            $this->authorizeLiderRow($lider, true);

            $filas = DB::table('lider_municipios_influencia')->where('lider_id', $liderId)->get()->keyBy('geographic_unit_id');
            $marcadas = $filas->filter(fn ($f) => (bool) $f->alcance_politico);
            $deseados = $incremental ? array_values(array_unique([...$marcadas->keys()->all(), ...$pedidos])) : $pedidos;

            $municipiosValidos = $pedidos === [] ? collect() : DB::table('geographic_units as g')
                ->leftJoin('geographic_units as p', 'p.id', '=', 'g.parent_id')
                ->whereIn('g.id', $pedidos)->where('g.type', 'municipality')
                ->get(['g.id', 'g.canonical_name', 'p.canonical_name as provincia'])->keyBy('id');
            if ($municipiosValidos->count() !== count($pedidos)) {
                throw ValidationException::withMessages(['municipios' => 'Hay un municipio que no existe o no es un municipio.']);
            }
            if (in_array($lider->geographic_unit_id, $pedidos, true)) {
                throw ValidationException::withMessages(['municipios' => 'Ese municipio ya es el municipio de origen de la ficha.']);
            }

            $this->antes = $marcadas->keys()->sort()->values()->all();

            $permitidos = $this->allowedGeoIds();
            $agregar = array_values(array_diff($deseados, $marcadas->keys()->all()));
            foreach ($agregar as $geoId) {
                $this->authorizeDestinationGeo($geoId);
            }
            $quitar = $marcadas->keys()->reject(fn ($id) => in_array($id, $deseados, true)
                || ($permitidos !== null && ! in_array($id, $permitidos, true)))->all();

            foreach ($agregar as $geoId) {
                $existente = $filas->get($geoId);
                if ($existente) {
                    DB::table('lider_municipios_influencia')->where('id', $existente->id)
                        ->update(['alcance_politico' => true, 'created_by' => $userId, 'updated_at' => now()]);

                    continue;
                }
                $geo = $municipiosValidos->get($geoId);
                DB::table('lider_municipios_influencia')->insert([
                    'id' => (string) Str::uuid(), 'lider_id' => $liderId, 'geographic_unit_id' => $geoId,
                    'municipio_name' => $geo->canonical_name, 'provincia_name' => $geo->provincia, 'nota' => $nota,
                    'alcance_politico' => true, 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            foreach ($quitar as $geoId) {
                $fila = $marcadas->get($geoId);
                $fila->origen !== null
                    ? DB::table('lider_municipios_influencia')->where('id', $fila->id)->update(['alcance_politico' => false, 'updated_at' => now()])
                    : DB::table('lider_municipios_influencia')->where('id', $fila->id)->delete();
            }

            $this->despues = collect($this->antes)->diff($quitar)->merge($agregar)->sort()->values()->all();
        });
    }

    public function agregar(string $liderId, string $geoId, ?string $userId, ?string $nota = null): void
    {
        $this->handle($liderId, [$geoId], $userId, $nota, true);
    }

    // Removes the alcance of a ficha when its origin changes to that same municipio (an origin is never also alcance).
    public static function limpiarOrigen(string $liderId, ?string $geoId): void
    {
        if (! $geoId) {
            return;
        }
        $query = DB::table('lider_municipios_influencia')->where('lider_id', $liderId)->where('geographic_unit_id', $geoId)->where('alcance_politico', true);
        $query->whereNull('origen')->delete();
        DB::table('lider_municipios_influencia')->where('lider_id', $liderId)->where('geographic_unit_id', $geoId)
            ->where('alcance_politico', true)->update(['alcance_politico' => false]);
    }
}
