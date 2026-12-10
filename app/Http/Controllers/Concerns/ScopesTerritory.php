<?php

namespace App\Http\Controllers\Concerns;

use App\Support\AlcancePolitico;
use App\Support\Cedula;
use App\Support\CurrentCampaign;
use App\Support\GeoTerritory;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// Enforces the user's territory_scope (allowed municipio ids) on single records, not only on listings,
// and the campaign isolation of lideres and nexos: a record of a campaign the user cannot see is a 404,
// one the user can see but that belongs to another campaign (a subcampaign) is read-only (403 on writes).
trait ScopesTerritory
{
    protected function campaign(): CurrentCampaign
    {
        return app(CurrentCampaign::class);
    }

    // Lideres of every campaign the user can see: for reads.
    protected function visibleLideres(?string $alias = null)
    {
        return $this->campaign()->scope(DB::table($alias ? "lideres as {$alias}" : 'lideres'), ($alias ?? 'lideres').'.campaign_id');
    }

    // Lideres of the user's own campaign: for writes and for links that lead to a write.
    protected function ownLideres(?string $alias = null)
    {
        $query = DB::table($alias ? "lideres as {$alias}" : 'lideres');
        $own = $this->campaign()->ownId();
        if ($own !== null) {
            $query->where(($alias ?? 'lideres').'.campaign_id', $own);
        }

        return $query;
    }

    // Rows of the user's own campaign before a subcampaign's, where the first match is the one used.
    protected function ownFirst($query, string $column = 'campaign_id')
    {
        $own = $this->campaign()->ownId();
        if ($own !== null) {
            $query->orderByRaw("CASE WHEN {$column} = ? THEN 0 ELSE 1 END", [$own]);
        }

        return $query;
    }

    protected function authorizeCampaign(?string $campaignId, bool $write = false): void
    {
        abort_unless($this->campaign()->isVisible($campaignId), 404);
        if ($write && ! $this->campaign()->isOwn($campaignId)) {
            abort(403, 'Este registro pertenece a otro grupo político: solo se puede consultar.');
        }
    }

    // $lider needs campaign_id and geographic_unit_id.
    protected function authorizeLiderRow(object $lider, bool $write = false): void
    {
        $this->authorizeCampaign($lider->campaign_id ?? null, $write);
        $this->authorizeGeo($lider->geographic_unit_id ?? null);
    }

    // A missing lider is left to the caller.
    protected function authorizeLiderWrite(?string $liderId): void
    {
        $lider = $liderId ? DB::table('lideres')->where('id', $liderId)->first(['geographic_unit_id', 'campaign_id']) : null;
        if ($lider) {
            $this->authorizeLiderRow($lider, true);
        }
    }

    protected function allowedGeoIds(): ?array
    {
        return request()->user()?->allowedGeoIds();
    }

    // What a contest's geographic_unit_id is compared with: the user's municipios plus every department all of whose
    // municipios are among them (a departmental contest, Asamblea or Gobernación, is then in the territory).
    protected function allowedContestGeoIds(): ?array
    {
        $allowed = $this->allowedGeoIds();
        if ($allowed === null || $allowed === []) {
            return $allowed;
        }
        $departments = DB::table('geographic_units')
            ->whereIn('id', collect($allowed)->flatMap(fn ($id) => GeoTerritory::selfAndAncestors($id))->unique()->values()->all())
            ->where('type', 'department')
            ->pluck('id');
        $covered = $departments->filter(fn ($dept) => DB::table('geographic_units')
            ->whereIn('id', GeoTerritory::selfAndDescendants($dept))
            ->where('type', 'municipality')
            ->whereNotIn('id', $allowed)
            ->doesntExist());

        return array_values(array_unique(array_merge($allowed, $covered->all())));
    }

    protected function denyOutsideTerritory(): never
    {
        abort(403, 'Este registro está fuera de tu territorio.');
    }

    // Where a ficha is created or moved to: a municipio of the user's territory.
    protected function authorizeDestinationGeo(?string $geoId): void
    {
        $allowed = $this->allowedGeoIds();
        if ($allowed !== null && (! $geoId || ! in_array($geoId, $allowed, true))) {
            abort(403, 'Ese municipio está fuera de tu territorio.');
        }
    }

    protected function authorizeGeo(?string $geoId): void
    {
        $allowed = $this->allowedGeoIds();
        if ($allowed !== null && (! $geoId || ! in_array($geoId, $allowed, true))) {
            $this->denyOutsideTerritory();
        }
    }

    // READ-ONLY twin of authorizeLiderRow(): besides the user's territory, a ficha whose origin is outside it is also
    // reachable when it has alcance político (marked by hand) in one of the user's municipios. Only the routes that
    // show a ficha use it (show, referidos, the Mapa's persona); every write keeps authorizeLiderRow(write: true).
    // $lider needs id, campaign_id and geographic_unit_id. Returns true when the ficha is seen only through its alcance.
    protected function authorizeLiderView(object $lider): bool
    {
        $this->authorizeCampaign($lider->campaign_id ?? null);
        $allowed = $this->allowedGeoIds();
        $geo = $lider->geographic_unit_id ?? null;
        if ($allowed === null || ($geo && in_array($geo, $allowed, true))) {
            return false;
        }
        if ($allowed !== [] && ($lider->id ?? null) && AlcancePolitico::hayEn($allowed)
            && AlcancePolitico::liderIdsEn($allowed)->where('lider_id', $lider->id)->exists()) {
            return true;
        }
        $this->denyOutsideTerritory();
    }

    // authorizePersonOrLider() for reads: a lider also opens through its alcance. Returns true in that case.
    protected function authorizePersonOrLiderView(?string $id): bool
    {
        if (! $id) {
            return false;
        }
        $lider = DB::table('lideres')->where('id', $id)->first(['id', 'geographic_unit_id', 'campaign_id']);
        if ($lider) {
            return $this->authorizeLiderView($lider);
        }
        $this->authorizePersonOrLider($id);

        return false;
    }

    // A missing lider is left to the caller (404); an existing one outside the territory is denied.
    protected function authorizeLider(?string $liderId): void
    {
        $lider = $liderId ? DB::table('lideres')->where('id', $liderId)->first(['geographic_unit_id', 'campaign_id']) : null;
        if ($lider) {
            $this->authorizeLiderRow($lider);
        }
    }

    // Electoral persons belong to a territory through their candidacies or their results there, and only a grupo
    // político that sees the electoral results reaches one at all.
    // $write only matters for lideres: shared electoral persons are guarded by canEditElectoral() where edited.
    protected function authorizePersonOrLider(?string $id, bool $write = false): void
    {
        if (! $id) {
            return;
        }
        $lider = DB::table('lideres')->where('id', $id)->first(['geographic_unit_id', 'campaign_id']);
        if ($lider) {
            $this->authorizeLiderRow($lider, $write);

            return;
        }
        if (! $this->campaign()->seesElectoralResults() && DB::table('persons')->where('id', $id)->exists()) {
            CurrentCampaign::denyElectoralResults();
        }
        $allowed = $this->allowedGeoIds();
        if ($allowed === null) {
            return;
        }
        if (! DB::table('persons')->where('id', $id)->exists()) {
            return;
        }
        $inTerritory = DB::table('candidacies as c')
            ->join('contests as con', 'c.contest_id', '=', 'con.id')
            ->where('c.person_id', $id)
            ->where(fn ($q) => $q->whereIn('con.geographic_unit_id', $this->allowedContestGeoIds())
                ->orWhereExists(fn ($r) => $r->from('electoral_results as er')
                    ->whereColumn('er.candidacy_id', 'c.id')
                    ->whereIn('er.geographic_unit_id', $allowed)))
            ->exists();
        if (! $inTerritory) {
            $this->denyOutsideTerritory();
        }
    }

    protected function duplicateCedulaMessage(string $cedula, object $existente): string
    {
        $allowed = $this->allowedGeoIds();
        if ($allowed !== null && ! in_array($existente->geographic_unit_id ?? null, $allowed, true)) {
            return "Ya existe un líder con cédula {$cedula} en otro territorio.";
        }

        return "Ya existe un líder con cédula {$cedula}: {$existente->nombre}";
    }

    // The referente of a ficha has to be an active lider of the own campaign, in any of its municipios. An unchanged document is kept as is: old
    // fichas and the Electo import carry referentes that may not be registered.
    protected function ensureReferenteRegistered(?string $documento, ?string $actual = null): void
    {
        if ($documento === null || $documento === '' || $documento === Cedula::normalize($actual ?? '')) {
            return;
        }
        if (! $this->ownLideres()->where('cedula', $documento)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['referente_documento' => 'Esta persona no está registrada en el sistema.']);
        }
    }

    protected function scopeToTerritory($query, string $column = 'geographic_unit_id')
    {
        $allowed = $this->allowedGeoIds();
        if ($allowed !== null) {
            $query->whereIn($column, $allowed);
        }

        return $query;
    }
}
