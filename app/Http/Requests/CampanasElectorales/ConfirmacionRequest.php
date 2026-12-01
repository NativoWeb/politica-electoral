<?php

namespace App\Http\Requests\CampanasElectorales;

use App\Models\ElectoralCampaign;
use App\Services\CampanasElectorales\ConfirmacionesCampana;
use App\Services\CampanasElectorales\ElectoralCampaignAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

// Body of PUT /campanas-electorales/{id}/confirmaciones/{liderId}: confirmado and/or descripcion (a missing key = no
// change) and the version the screen saw. The campaign is found (404), must be of the own group (403) and active (422)
// before the body is looked at.
class ConfirmacionRequest extends FormRequest
{
    public ElectoralCampaign $campana;

    public function authorize(ElectoralCampaignAccess $access, ConfirmacionesCampana $confirmaciones): bool
    {
        $this->campana = $access->find((string) $this->route('id'));
        $confirmaciones->autorizarEscritura($this->campana);

        return true;
    }

    public function rules(): array
    {
        return [
            'confirmado' => ['sometimes', 'boolean'],
            'descripcion' => ['sometimes', 'nullable', 'string', 'max:'.ConfirmacionesCampana::DESCRIPCION_MAX],
            'version' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ];
    }

    public function messages(): array
    {
        return [
            'confirmado.boolean' => 'Marca o desmarca la casilla «Confirmado».',
            'descripcion.string' => 'Escribe la descripción como texto.',
            'descripcion.max' => 'La descripción admite hasta '.ConfirmacionesCampana::DESCRIPCION_MAX.' caracteres.',
            'version.*' => 'Recarga la lista e intenta de nuevo.',
        ];
    }

    public function after(): array
    {
        return [function (Validator $v) {
            if (! $this->has('confirmado') && ! $this->has('descripcion')) {
                $v->errors()->add('confirmado', 'No hay cambios para guardar.');
            }
        }];
    }

    // Only the keys sent: a missing one is left as it is.
    public function cambios(): array
    {
        return array_intersect_key($this->validated(), array_flip(['confirmado', 'descripcion']));
    }

    public function version(): ?int
    {
        $v = $this->validated()['version'] ?? null;

        return $v === null ? null : (int) $v;
    }
}
