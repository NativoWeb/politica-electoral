<?php

namespace App\Models;

use App\Services\Geo\ComunaAssigner;
use App\Support\CurrentCampaign;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Lider extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'lideres';

    // Voters (Electo migration): their own section in the Mapa Político, loaded by pages, never offline.
    public const TIPO_VOTANTE = 'votante';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = true;

    protected $fillable = [
        // Original fields
        'nombre', 'provincia', 'municipio', 'cargo', 'tipo',
        'telefono', 'cedula', 'email', 'observacion', 'geographic_unit_id',
        'partido', 'direccion', 'barrio', 'zona', 'is_active', 'destacado', 'profesion', 'votos',
        // Identidad
        'tipo_documento', 'fecha_expedicion_doc', 'genero', 'fecha_nacimiento', 'foto',
        // Personal
        'estado_civil',
        // Referente
        'referente_documento', 'referente_nombre', 'referente_apellido',
        // Puesto de votacion
        'departamento_votacion', 'municipio_votacion', 'puesto_votacion',
        'direccion_puesto', 'mesa_votacion',
        // Tags booleanos
        'militante', 'autoriza_datos', 'verificado', 'fallecido',
        'empresario', 'reservista', 'funcionario', 'exfuncionario', 'gran_elector',
        // Campañas electorales: only through App\Support\EsLider (module on, key sent)
        'es_lider',
        // Confianza y convenio
        'nivel_confianza', 'convenio',
        // Hoja de vida
        'escolaridad', 'tipo_hoja_vida', 'fecha_registro_hv',
        // Redes sociales
        'facebook', 'twitter', 'instagram',
    ];

    protected $casts = [
        'fecha_nacimiento' => 'date',
        'fecha_expedicion_doc' => 'date',
        'fecha_registro_hv' => 'date',
        'is_active' => 'boolean',
        'destacado' => 'boolean',
        'militante' => 'boolean',
        'autoriza_datos' => 'boolean',
        'verificado' => 'boolean',
        'fallecido' => 'boolean',
        'empresario' => 'boolean',
        'reservista' => 'boolean',
        'funcionario' => 'boolean',
        'exfuncionario' => 'boolean',
        'gran_elector' => 'boolean',
        'es_lider' => 'boolean',
        'votos' => 'integer',
    ];

    // Only the campaigns the authenticated user can see; campaign_id is assigned by the server, never by the request.
    protected static function booted(): void
    {
        static::addGlobalScope('campaign', function (Builder $query) {
            app(CurrentCampaign::class)->scope($query, $query->getModel()->qualifyColumn('campaign_id'));
        });

        static::creating(function (Lider $lider) {
            if (! $lider->campaign_id) {
                app(CurrentCampaign::class)->abortIfCreateBlocked();
                $own = app(CurrentCampaign::class)->ownId();
                if ($own) {
                    $lider->campaign_id = $own;
                }
            }
        });

        // After campaign_id is set: the comuna comes from the cascade (barrio with the grupo politico's aliases, "COMUNA N"
        // written, polling station), so any of those fields can change it.
        $comuna = fn (Lider $lider) => app(ComunaAssigner::class)->applyToModel($lider, $lider->geographic_unit_id,
            ['barrio', 'geographic_unit_id', 'direccion', 'puesto_votacion', 'municipio_votacion']);
        static::creating($comuna);
        static::updating($comuna);
    }

    // Party names are stored in capitals, like political_organizations.canonical_name.
    protected function partido(): Attribute
    {
        return Attribute::make(set: fn (?string $value) => PoliticalOrganization::upperName($value));
    }

    public function contactos(): HasMany
    {
        return $this->hasMany(LiderContacto::class);
    }

    public function infoPolitica(): HasMany
    {
        return $this->hasMany(LiderInfoPolitica::class);
    }

    public function nexosFamiliares(): HasMany
    {
        return $this->hasMany(NexoFamiliar::class, 'person_id');
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function geographicUnit(): BelongsTo
    {
        return $this->belongsTo(GeographicUnit::class);
    }

    public function municipiosInfluencia(): HasMany
    {
        return $this->hasMany(LiderMunicipioInfluencia::class);
    }

    // The municipios marked as alcance político (the rest are Electo's informative assignments).
    public function alcancePolitico(): HasMany
    {
        return $this->hasMany(LiderMunicipioInfluencia::class)->where('alcance_politico', true);
    }
}
