<?php

namespace App\Http\Requests\CampanasElectorales;

use App\Models\ElectoralCampaign;
use App\Models\ElectoralCampaignReference;
use App\Services\CampanasElectorales\ElectoralCampaignAccess;
use App\Services\CampanasElectorales\ReferenciasService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

// Header of an elección de referencia (POST /{id}/referencias and PUT /{id}/referencias/{refId}). The campaign is found
// (404/403) and must be active (422), and the reference must be of it (404), before the body is looked at.
class ReferenciaRequest extends FormRequest
{
    public ElectoralCampaign $campana;

    public ?ElectoralCampaignReference $referencia = null;

    public function authorize(ElectoralCampaignAccess $access, ReferenciasService $referencias): bool
    {
        $this->campana = $access->find((string) $this->route('id'), true);
        if ($this->route('refId') !== null) {
            $this->referencia = $referencias->find($this->campana, $this->route('refId'));
        }
        $access->ensureActive($this->campana);

        return true;
    }

    protected function prepareForValidation(): void
    {
        $limpio = fn ($v) => is_string($v) ? (trim(preg_replace('/\s+/u', ' ', $v)) ?: null) : $v;
        $this->merge([
            'nombre' => $limpio($this->input('nombre')),
            'fuente' => $limpio($this->input('fuente')),
            'fecha' => $limpio($this->input('fecha')),
        ]);
    }

    public function rules(): array
    {
        $anio = config('campanas_electorales.referencias.anio');

        return [
            'nombre' => ['required', 'string', 'max:120'],
            'anio' => ['required', 'integer', "between:{$anio['min']},{$anio['max']}"],
            'fecha' => ['nullable', 'date_format:Y-m-d'],
            'fuente' => ['nullable', 'string', 'max:300'],
            'es_principal' => ['sometimes', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $v) {
            $fecha = $this->input('fecha');
            if (! $v->errors()->hasAny(['fecha', 'anio']) && is_string($fecha) && (int) substr($fecha, 0, 4) !== (int) $this->input('anio')) {
                $v->errors()->add('fecha', 'La fecha debe ser del año '.(int) $this->input('anio').'.');
            }
        }];
    }

    public function messages(): array
    {
        $anio = config('campanas_electorales.referencias.anio');

        return [
            'nombre.required' => 'Escribe el nombre de la elección (por ejemplo «Alcaldía 2023»).',
            'nombre.max' => 'El nombre puede tener hasta 120 letras.',
            'anio.*' => "Escribe el año de la elección, entre {$anio['min']} y {$anio['max']}.",
            'fecha.date_format' => 'Escribe la fecha como AAAA-MM-DD.',
            'fuente.max' => 'La fuente puede tener hasta 300 letras.',
            'es_principal.boolean' => 'Marca o desmarca «principal».',
        ];
    }

    public function datos(): array
    {
        $v = $this->validated();
        $out = ['nombre' => $v['nombre'], 'anio' => (int) $v['anio'], 'fecha' => $v['fecha'] ?? null, 'fuente' => $v['fuente'] ?? null];
        if (array_key_exists('es_principal', $v)) {
            $out['es_principal'] = (bool) $v['es_principal'];
        }

        return $out;
    }
}
