<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// Bitácora de una ayuda: una nota y/o un cambio de estado (escrito automáticamente).
class AyudaSeguimiento extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'ayuda_seguimientos';

    protected $guarded = ['*'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
