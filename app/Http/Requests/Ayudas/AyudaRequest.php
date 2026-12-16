<?php

namespace App\Http\Requests\Ayudas;

use App\Models\Ayuda;
use App\Rules\OpcionDeCatalogo;
use App\Services\Ayudas\AyudaScope;
use App\Support\Cedula;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

// POST /ayudas (every required field) and PUT /ayudas/{id} (only the fields sent; estado is changed in its own route).
// Authorization is done by the route middleware and AyudaScope, not here.
class AyudaRequest extends FormRequest
{
    public const CAMPOS = ['tipo', 'fecha_solicitud', 'solicitante_lider_id', 'solicitante_nombre', 'solicitante_telefono', 'geographic_unit_id',
        'descripcion', 'beneficiario_nombre', 'beneficiario_cedula', 'beneficiario_telefono', 'beneficiario_lider_id', 'detalle', 'entidad',
        'entidad_detalle', 'prioritaria'];

    // Runs before the validation: an ayuda of another grupo or territory is a 404 and a subgrupo's a 403, never a 422.
    public function authorize(): bool
    {
        if (! $this->isMethod('POST')) {
            app(AyudaScope::class)->find((string) $this->route('id'), true);
        }

        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];
        // municipio_id is the name the resource uses (municipio.id); geographic_unit_id is the column. The first one wins.
        if ($this->has('municipio_id')) {
            $merge['geographic_unit_id'] = $this->input('municipio_id');
        }
        foreach (['solicitante_telefono', 'beneficiario_telefono'] as $field) {
            if (is_string($this->input($field))) {
                $merge[$field] = self::phone($this->input($field));
            }
        }
        if (is_string($this->input('beneficiario_cedula'))) {
            $merge['beneficiario_cedula'] = Cedula::normalize($this->input('beneficiario_cedula')) ?: null;
        }
        foreach (['solicitante_nombre', 'beneficiario_nombre', 'descripcion', 'entidad_detalle'] as $field) {
            if (is_string($this->input($field))) {
                $merge[$field] = preg_replace('/\s+/u', ' ', trim($this->input($field))) ?: null;
            }
        }
        $this->merge($merge);
    }

    // "(300) 123-4567" and "+57 300 123 4567" become "3001234567" and "+573001234567"; null when nothing is left.
    public static function phone(string $value): ?string
    {
        $value = trim($value);
        $digits = preg_replace('/\D/', '', $value);

        return $digits === '' ? null : (str_starts_with($value, '+') ? '+' : '').$digits;
    }

    public function rules(): array
    {
        $create = $this->isMethod('POST');
        $actual = ! $create && Str::isUuid((string) $this->route('id')) ? Ayuda::find($this->route('id')) : null;
        $first = $create ? ['required'] : ['sometimes', 'required'];
        $maybe = $create ? ['nullable'] : ['sometimes', 'nullable'];

        return [
            'tipo' => [...$first, 'string', new OpcionDeCatalogo('ayuda_tipos', [$actual?->tipo])],
            // On PUT the estado (and the token) sent by a form that edits the whole record are ignored: the estado has its own route.
            'estado' => $create ? ['nullable', 'string', 'in:'.implode(',', Ayuda::ESTADOS)] : ['sometimes', 'nullable'],
            'fecha_solicitud' => [...$maybe, 'date_format:Y-m-d'],
            'solicitante_lider_id' => [...$maybe, 'uuid'],
            'solicitante_nombre' => [...$first, 'string', 'max:200'],
            'solicitante_telefono' => [...$maybe, 'regex:/^\+?\d{7,15}$/'],
            'geographic_unit_id' => [...$maybe, 'uuid'],
            'descripcion' => [...$maybe, 'string', 'max:300'],
            'beneficiario_nombre' => [...$maybe, 'string', 'max:200'],
            'beneficiario_cedula' => [...$maybe, 'regex:/^\d{5,11}$/'],
            'beneficiario_telefono' => [...$maybe, 'regex:/^\+?\d{7,15}$/'],
            'beneficiario_lider_id' => [...$maybe, 'uuid'],
            'detalle' => [...$maybe, 'string', 'max:4000'],
            'entidad' => [...$maybe, 'string', new OpcionDeCatalogo('ayuda_entidades', [$actual?->entidad])],
            'entidad_detalle' => [...$maybe, 'string', 'max:200'],
            'prioritaria' => ['sometimes', 'nullable', 'boolean'],
            'request_token' => $create ? ['nullable', 'uuid'] : ['sometimes', 'nullable'],
            'confirmar_duplicado' => ['sometimes', 'nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'tipo.required' => 'Elija el tipo de ayuda.',
            'estado.in' => 'Ese estado no existe.',
            'fecha_solicitud.date_format' => 'Escriba una fecha de solicitud válida (año-mes-día).',
            'solicitante_nombre.required' => 'Escriba el nombre de quien solicita.',
            'solicitante_nombre.max' => 'El nombre de quien solicita no puede pasar de 200 caracteres.',
            'solicitante_telefono.regex' => 'El teléfono de quien solicita no es válido (7 a 15 dígitos).',
            'beneficiario_telefono.regex' => 'El teléfono del beneficiario no es válido (7 a 15 dígitos).',
            'beneficiario_cedula.regex' => 'La cédula del beneficiario debe tener solo números (entre 5 y 11 dígitos).',
            'beneficiario_nombre.max' => 'El nombre del beneficiario no puede pasar de 200 caracteres.',
            'descripcion.max' => 'La descripción no puede pasar de 300 caracteres. Use «Detalle» para lo demás.',
            'detalle.max' => 'El detalle no puede pasar de 4000 caracteres.',
            'entidad_detalle.max' => 'El detalle de la entidad no puede pasar de 200 caracteres.',
            '*.uuid' => 'El identificador no es válido.',
            '*.string' => 'El valor no es válido.',
            'prioritaria.boolean' => 'Indique si es prioritaria (sí o no).',
        ];
    }

    // The columns the request carries (those present), municipio_id already folded into geographic_unit_id.
    public function datos(): array
    {
        return array_intersect_key($this->validated(), array_flip(self::CAMPOS));
    }
}
