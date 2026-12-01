<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

// A past election an electoral campaign compares itself with (ADR-F6). The figures live in its values; es_principal
// marks the one opened by default (exactly one per campaign while it has any).
class ElectoralCampaignReference extends Model
{
    use HasUuids;

    protected $fillable = ['nombre', 'anio', 'fecha', 'fuente'];

    protected $casts = ['anio' => 'integer', 'fecha' => 'date:Y-m-d', 'es_principal' => 'boolean'];

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(ElectoralCampaign::class, 'electoral_campaign_id');
    }

    public function values(): HasMany
    {
        return $this->hasMany(ElectoralCampaignReferenceValue::class);
    }
}
