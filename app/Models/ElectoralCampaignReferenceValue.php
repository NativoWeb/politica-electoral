<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// The figures of a reference for one territory (geographic_unit_id) or one puesto de votación (puesto_votacion_id),
// never both. null = no data; «puestos» only on a territory.
class ElectoralCampaignReferenceValue extends Model
{
    use HasUuids;

    public const CAMPOS = ['puestos', 'mesas', 'habilitados', 'hombres', 'mujeres', 'votaron'];

    protected $fillable = ['electoral_campaign_reference_id', 'geographic_unit_id', 'puesto_votacion_id',
        'puestos', 'mesas', 'habilitados', 'hombres', 'mujeres', 'votaron'];

    protected $casts = [
        'puestos' => 'integer', 'mesas' => 'integer', 'habilitados' => 'integer',
        'hombres' => 'integer', 'mujeres' => 'integer', 'votaron' => 'integer',
    ];

    public function reference(): BelongsTo
    {
        return $this->belongsTo(ElectoralCampaignReference::class, 'electoral_campaign_reference_id');
    }
}
