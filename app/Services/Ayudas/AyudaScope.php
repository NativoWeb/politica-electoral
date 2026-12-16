<?php

namespace App\Services\Ayudas;

use App\Http\Controllers\Concerns\ScopesTerritory;
use App\Http\Middleware\EnsureCanWrite;
use App\Models\Ayuda;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// The ayudas a user may open (docs/ayudas.md): visible campaigns (own + subcampaigns), the user's territory by municipio
// (an ayuda without municipio only for users without territory), not deleted. Writing needs the own campaign: a
// subcampaign's ayuda is read-only (403), another campaign's or another territory's is a 404.
class AyudaScope
{
    use ScopesTerritory;

    public static function canView(?User $user): bool
    {
        return (bool) $user && $user->hasPermission('view.ayudas');
    }

    public static function canManage(?User $user): bool
    {
        return (bool) $user && $user->hasPermission('manage.ayudas') && in_array($user->role?->code, EnsureCanWrite::WRITE_ROLES, true);
    }

    public function query(string $alias = 'a'): Builder
    {
        return $this->scope(DB::table("ayudas as {$alias}"), $alias);
    }

    public function scope(Builder $query, string $alias = 'a'): Builder
    {
        $query->whereNull("{$alias}.deleted_at");
        $this->campaign()->scope($query, "{$alias}.campaign_id");
        $this->scopeToTerritory($query, "{$alias}.geographic_unit_id");

        return $query;
    }

    public function find(string $id, bool $write = false): Ayuda
    {
        abort_unless(Str::isUuid($id), 404);
        $ayuda = Ayuda::find($id);
        abort_unless($ayuda !== null, 404);
        $this->authorizeCampaign($ayuda->campaign_id);
        $allowed = $this->allowedGeoIds();
        abort_unless($allowed === null || in_array($ayuda->geographic_unit_id, $allowed, true), 404);
        if ($write) {
            $this->authorizeCampaign($ayuda->campaign_id, true);
        }

        return $ayuda;
    }

    public function editable(object $ayuda): bool
    {
        return self::canManage(request()->user()) && $this->campaign()->isOwn($ayuda->campaign_id);
    }
}
