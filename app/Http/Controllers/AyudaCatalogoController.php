<?php

namespace App\Http\Controllers;

use App\Http\Requests\Ayudas\CatalogoItemRequest;
use App\Services\Ayudas\AyudaCatalogoService;
use Illuminate\Http\JsonResponse;

// POST /ayudas/catalogos/{tipos|entidades} {nombre}: creates the option «Otra» asks for, or answers with the one that
// already exists (409) so the form selects it. Route middleware: manage.ayudas, throttle, no-store.
class AyudaCatalogoController extends Controller
{
    public function __construct(private AyudaCatalogoService $catalogos) {}

    public function store(CatalogoItemRequest $request): JsonResponse
    {
        $lista = $request->lista();
        $res = $this->catalogos->crear($lista, $request->nombre(), $request->user());
        $this->catalogos->auditar($request, $lista, $res);

        if ($res['creado']) {
            return response()->json(['success' => true, 'item' => $res['item']], 201);
        }

        $nombre = $res['item']['etiqueta'];

        return response()->json([
            'success' => false,
            'message' => $res['inactivo']
                ? "«{$nombre}» ya existe pero está desactivada: pida a un administrador que la active en el Centro de configuración."
                : "«{$nombre}» ya existe: se usará la que ya está.",
            'existente' => $res['item'],
            'inactivo' => $res['inactivo'],
        ], 409);
    }
}
