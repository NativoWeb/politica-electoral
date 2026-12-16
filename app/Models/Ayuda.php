<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

// Solicitud de ayuda o de traslado (docs/ayudas.md). campaign_id, estado and the audit columns are set by the server.
class Ayuda extends Model
{
    use HasUuids, SoftDeletes;

    public const SOLICITADA = 'solicitada';

    public const EN_TRAMITE = 'en_tramite';

    public const REALIZADA = 'realizada';

    public const NO_CONCEDIDA = 'no_concedida';

    public const ESTADOS = [self::SOLICITADA, self::EN_TRAMITE, self::REALIZADA, self::NO_CONCEDIDA];

    public const ABIERTAS = [self::SOLICITADA, self::EN_TRAMITE];

    public const CERRADAS = [self::REALIZADA, self::NO_CONCEDIDA];

    public const LABELS = [
        self::SOLICITADA => 'Solicitada',
        self::EN_TRAMITE => 'En trámite',
        self::REALIZADA => 'Realizada',
        self::NO_CONCEDIDA => 'No concedida',
    ];

    protected $table = 'ayudas';

    protected $guarded = ['*'];

    protected $casts = ['prioritaria' => 'boolean', 'fecha_solicitud' => 'date', 'fecha_cierre' => 'date'];

    public function seguimientos(): HasMany
    {
        return $this->hasMany(AyudaSeguimiento::class, 'ayuda_id');
    }

    public function esAbierta(): bool
    {
        return in_array($this->estado, self::ABIERTAS, true);
    }
}
