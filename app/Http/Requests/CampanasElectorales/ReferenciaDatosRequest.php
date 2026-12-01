<?php

namespace App\Http\Requests\CampanasElectorales;

use App\Models\ElectoralCampaign;
use App\Models\ElectoralCampaignReference;
use App\Services\CampanasElectorales\ElectoralCampaignAccess;
use App\Services\CampanasElectorales\MetasService;
use App\Services\CampanasElectorales\ReferenciasService;
use Illuminate\Foundation\Http\FormRequest;

// Body of PUT /campanas-electorales/{id}/referencias/{refId}/datos: up to lote_max rows, each naming a territory, a
// puesto or a new puesto, with whole figures from 0 to meta_max or null. Campaign (404/403/422) and reference (404)
// are checked first.
class ReferenciaDatosRequest extends FormRequest
{
    public ElectoralCampaign $campana;

    public ElectoralCampaignReference $referencia;

    public function authorize(ElectoralCampaignAccess $access, ReferenciasService $referencias): bool
    {
        $this->campana = $access->find((string) $this->route('id'), true);
        $this->referencia = $referencias->find($this->campana, $this->route('refId'));
        $access->ensureActive($this->campana);

        return true;
    }

    public function rules(): array
    {
        $max = (int) config('campanas_electorales.meta_max');
        $numero = ['nullable', 'numeric', 'integer', 'min:0', "max:{$max}"];
        $rules = [
            'datos' => ['required', 'array', 'min:1', 'max:'.(int) config('campanas_electorales.lote_max')],
            'datos.*' => ['array'],
            'datos.*.geographic_unit_id' => ['nullable', 'uuid'],
            'datos.*.puesto_votacion_id' => ['nullable', 'uuid'],
            'datos.*.puesto_nuevo' => ['nullable', 'array'],
            'datos.*.puesto_nuevo.nombre' => ['required_with:datos.*.puesto_nuevo', 'nullable', 'string', 'max:200'],
            'datos.*.puesto_nuevo.municipio_id' => ['required_with:datos.*.puesto_nuevo', 'nullable', 'uuid'],
            'datos.*.puesto_nuevo.comuna_id' => ['nullable', 'uuid'],
        ];
        foreach (ReferenciasService::CAMPOS as $campo) {
            $rules["datos.*.{$campo}"] = $numero;
        }

        return $rules;
    }

    public function messages(): array
    {
        $lote = (int) config('campanas_electorales.lote_max');
        $out = [
            'datos.required' => 'No hay cifras para guardar.',
            'datos.array' => 'No hay cifras para guardar.',
            'datos.min' => 'No hay cifras para guardar.',
            'datos.max' => "Guarda hasta {$lote} filas a la vez, o usa la carga desde Excel.",
            'datos.*.array' => ReferenciasService::NO_ES_DE_LA_CAMPANA,
            'datos.*.geographic_unit_id.uuid' => ReferenciasService::NO_ES_DE_LA_CAMPANA,
            'datos.*.puesto_votacion_id.uuid' => ReferenciasService::PUESTO_FUERA,
            'datos.*.puesto_nuevo.array' => 'Escribe el nombre del puesto.',
            'datos.*.puesto_nuevo.nombre.*' => 'Escribe el nombre del puesto (hasta 200 letras).',
            'datos.*.puesto_nuevo.municipio_id.*' => ReferenciasService::NO_ES_DE_LA_CAMPANA,
            'datos.*.puesto_nuevo.comuna_id.*' => 'Esa comuna no es de esta campaña.',
        ];
        foreach (ReferenciasService::CAMPOS as $campo) {
            $out["datos.*.{$campo}.max"] = MetasService::tope();
            $out["datos.*.{$campo}.*"] = MetasService::NUMERO;
        }

        return $out;
    }

    // The rows as sent, keeping which figure keys came (a missing key changes nothing).
    public function items(): array
    {
        $claves = array_flip(['geographic_unit_id', 'puesto_votacion_id', 'puesto_nuevo', ...ReferenciasService::CAMPOS]);

        return array_map(fn ($item) => array_intersect_key($item, $claves), $this->validated()['datos']);
    }
}
