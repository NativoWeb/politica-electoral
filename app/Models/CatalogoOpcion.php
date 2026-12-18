<?php

namespace App\Models;

use App\Support\Configuracion\CatalogoRegistry;
use App\Support\Configuracion\NombreCatalogo;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

// One option of a list of the Centro de configuración (App\Support\Configuracion\CatalogoRegistry).
class CatalogoOpcion extends Model
{
    use HasUuids;

    protected $table = 'catalogo_opciones';

    protected $fillable = ['catalogo', 'valor', 'etiqueta', 'orden', 'activo', 'color', 'metadata'];

    protected $casts = [
        'orden' => 'integer',
        'activo' => 'boolean',
        'metadata' => 'array',
    ];

    // nombre_normalizado is kept by the model, whoever writes (Centro de configuración, quick creation, revert), only in
    // the lists that forbid duplicates; the unique index (catalogo, nombre_normalizado) then guards the database.
    protected static function booted(): void
    {
        static::saving(function (CatalogoOpcion $opcion) {
            if (! CatalogoRegistry::existe((string) $opcion->catalogo) || ! Schema::hasColumn($opcion->getTable(), 'nombre_normalizado')) {
                return;
            }
            $opcion->nombre_normalizado = CatalogoRegistry::sinDuplicados($opcion->catalogo) ? NombreCatalogo::canonico((string) $opcion->etiqueta) : null;
        });
    }

    // The editable state, as config_cambios keeps it before and after a change.
    public function estado(): array
    {
        return ['etiqueta' => $this->etiqueta, 'orden' => (int) $this->orden, 'activo' => (bool) $this->activo, 'color' => $this->color];
    }
}
