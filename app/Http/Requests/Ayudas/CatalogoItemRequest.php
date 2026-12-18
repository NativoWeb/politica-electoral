<?php

namespace App\Http\Requests\Ayudas;

use App\Services\Ayudas\AyudaCatalogoService;
use App\Support\Configuracion\NombreCatalogo;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

// POST /ayudas/catalogos/{catalogo}: the name of the new tipo / entidad. Permission is checked by the route middleware.
class CatalogoItemRequest extends FormRequest
{
    public const MIN = 3;

    public const MAX = 80;

    // An unknown list is a 404, before validating anything.
    public function authorize(): bool
    {
        abort_unless(isset(AyudaCatalogoService::CATALOGOS[(string) $this->route('catalogo')]), 404);

        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('nombre'))) {
            $this->merge(['nombre' => NombreCatalogo::etiqueta($this->input('nombre'))]);
        }
    }

    public function rules(): array
    {
        return [
            'nombre' => ['bail', 'required', 'string', 'min:'.self::MIN, 'max:'.self::MAX, function (string $attribute, mixed $value, Closure $fail) {
                $value = (string) $value;
                if (! mb_check_encoding($value, 'UTF-8') || preg_match('/[<>]/', $value)) {
                    $fail('El nombre solo puede llevar texto: sin los signos < ni >.');
                } elseif (! preg_match('/\p{L}/u', $value) || NombreCatalogo::normalizar($value) === '') {
                    $fail('El nombre debe tener letras (no solo números o símbolos).');
                }
            }],
        ];
    }

    public function messages(): array
    {
        return [
            'nombre.required' => 'Escriba el nombre.',
            'nombre.string' => 'El nombre debe ser texto.',
            'nombre.min' => 'El nombre debe tener al menos '.self::MIN.' caracteres.',
            'nombre.max' => 'El nombre no puede pasar de '.self::MAX.' caracteres.',
        ];
    }

    public function nombre(): string
    {
        return (string) $this->validated('nombre');
    }

    public function lista(): string
    {
        return AyudaCatalogoService::CATALOGOS[(string) $this->route('catalogo')];
    }
}
