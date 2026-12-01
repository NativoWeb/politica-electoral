<?php

namespace App\Http\Controllers;

use App\Services\CampanasElectorales\ElectoralCampaignAccess;
use App\Services\CampanasElectorales\EventosCampana;
use Illuminate\Http\JsonResponse;

// Events associated with an electoral campaign (fase D), behind the same middlewares as the board. Who sees the
// campaign is decided by ElectoralCampaignAccess::find (404 for another group or outside the territory).
class CampanaEventosController extends Controller
{
    public function __construct(
        private readonly ElectoralCampaignAccess $access,
        private readonly EventosCampana $eventos,
    ) {}

    // GET /campanas-electorales/{id}/tablero/eventos
    public function show(string $id): JsonResponse
    {
        $c = $this->access->find($id);

        return response()->json(['success' => true, 'data' => $this->eventos->datos($c)]);
    }
}
