<?php

use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\CampaignController;
use App\Http\Controllers\Admin\CatalogCrudController;
use App\Http\Controllers\Admin\ConfiguracionController;
use App\Http\Controllers\Admin\EleccionCrudController;
use App\Http\Controllers\Admin\PersonCrudController;
use App\Http\Controllers\Admin\WhatsAppAnalyticsController;
use App\Http\Controllers\Admin\WhatsAppController;
use App\Http\Controllers\Admin\WhatsAppTemplateController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\AyudaCatalogoController;
use App\Http\Controllers\AyudaController;
use App\Http\Controllers\CampanaEventosController;
use App\Http\Controllers\CampanaTableroController;
use App\Http\Controllers\CargoCategoryController;
use App\Http\Controllers\ComparadorController;
use App\Http\Controllers\ComunaController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ElectoralCampaignController;
use App\Http\Controllers\ElectoralCampaignReferenceController;
use App\Http\Controllers\EventoActaController;
use App\Http\Controllers\EventoCompromisoController;
use App\Http\Controllers\EventoController;
use App\Http\Controllers\EventoImportController;
use App\Http\Controllers\EventoIntegracionController;
use App\Http\Controllers\EventoOcrController;
use App\Http\Controllers\EventoPublicoController;
use App\Http\Controllers\ExportController;
use App\Http\Controllers\GeoController;
use App\Http\Controllers\GrupoPoliticoVistaController;
use App\Http\Controllers\LegislativoController;
use App\Http\Controllers\LiderController;
use App\Http\Controllers\MapaPoliticoController;
use App\Http\Controllers\MunicipioController;
use App\Http\Controllers\OfflineController;
use App\Http\Controllers\OrganizacionActaController;
use App\Http\Controllers\OrganizacionController;
use App\Http\Controllers\OrganizacionImportController;
use App\Http\Controllers\PartidoController;
use App\Http\Controllers\PartidoCrudController;
use App\Http\Controllers\PersonaController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ReportesController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\TerritoryController;
use App\Http\Controllers\UnificarController;
use App\Http\Controllers\VotanteController;
use App\Http\Controllers\WhatsAppLinkController;
use App\Http\Middleware\NoStoreResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// Auth routes (guest only)
Route::get('/login', [LoginController::class, 'showLogin'])->name('login')->middleware('guest');
Route::post('/login', [LoginController::class, 'login'])->name('login.attempt')->middleware('guest');
Route::post('/logout', [LoginController::class, 'logout'])->name('logout')->middleware(['auth', 'audit']);

// Password reset (guest only)
Route::middleware('guest')->group(function () {
    Route::get('/olvide-password', [LoginController::class, 'showForgotPassword'])->name('password.request');
    Route::post('/olvide-password', [LoginController::class, 'sendResetLink'])->name('password.email');
    Route::get('/resetear-password/{token}', [LoginController::class, 'showResetPassword'])->name('password.reset');
    Route::post('/resetear-password', [LoginController::class, 'resetPassword'])->name('password.store');
});

// Force password change (auth but exempt from password.changed middleware)
Route::middleware('auth')->group(function () {
    Route::get('/forzar-cambio-password', [LoginController::class, 'showForceChangePassword'])->name('password.force-change');
    Route::post('/forzar-cambio-password', [LoginController::class, 'forceChangePassword'])->name('password.force-change.store');
});

// Eventos especiales: public registration by QR, no login (contract in docs/eventos-api.md)
Route::get('/e/{token}', [EventoPublicoController::class, 'show'])->name('eventos.publico.show');
Route::post('/e/{token}', [EventoPublicoController::class, 'store'])->name('eventos.publico.store')->middleware('throttle:eventos-publico');

// Public API (no auth required)
Route::middleware('auth')->get('/api/search', [SearchController::class, 'search'])->name('search');
Route::middleware('auth')->get('/api/comparar', [ComparadorController::class, 'comparar'])->name('comparar.api')->middleware('electoral.results');

// Offline API: it packs a municipio's Mapa Politico data and only the map downloads it
Route::middleware(['auth', 'password.changed', 'audit', 'permission:view.mapa'])->get('/api/offline/download/{municipioId}', [OfflineController::class, 'download'])->name('offline.download')->whereUuid('municipioId');

// Protected routes
Route::middleware(['auth', 'password.changed', 'audit'])->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/municipio/{id}', [MunicipioController::class, 'show'])->name('municipio.show')->whereUuid('id')->middleware('electoral.results');
    Route::get('/persona/{id}', [PersonaController::class, 'show'])->name('persona.show')->whereUuid('id')->middleware('electoral.results');
    Route::get('/partido/{id}', [PartidoController::class, 'show'])->name('partido.show')->whereUuid('id')->middleware('electoral.results');
    Route::get('/senado', [LegislativoController::class, 'senado'])->name('senado')->middleware('electoral.results');
    Route::get('/senado/{id}', [LegislativoController::class, 'senadoMunicipio'])->name('senado.municipio')->whereUuid('id')->middleware('electoral.results');
    Route::get('/camara', [LegislativoController::class, 'camara'])->name('camara')->middleware('electoral.results');
    Route::get('/camara/{id}', [LegislativoController::class, 'camaraMunicipio'])->name('camara.municipio')->whereUuid('id')->middleware('electoral.results');
    Route::get('/concejo', [LegislativoController::class, 'concejo'])->name('concejo')->middleware('electoral.results');
    Route::get('/concejo/{id}', [LegislativoController::class, 'concejoMunicipio'])->name('concejo.municipio')->whereUuid('id')->middleware('electoral.results');
    Route::get('/gobernador', [LegislativoController::class, 'gobernador'])->name('gobernador')->middleware('permission:view.gobernador')->middleware('electoral.results');
    Route::get('/gobernador/{id}', [LegislativoController::class, 'gobernadorMunicipio'])->name('gobernador.municipio')->whereUuid('id')->middleware('permission:view.gobernador')->middleware('electoral.results');
    Route::get('/asamblea', [LegislativoController::class, 'asamblea'])->name('asamblea')->middleware('electoral.results');
    Route::get('/asamblea/{id}', [LegislativoController::class, 'asambleaMunicipio'])->name('asamblea.municipio')->whereUuid('id')->middleware('electoral.results');
    Route::get('/consultas', [LegislativoController::class, 'consultas'])->name('consultas')->middleware('electoral.results');
    Route::get('/api/geo/municipios-todos', [GeoController::class, 'todosLosMunicipios'])->name('geo.municipios.todos');
    // Lideres are shown by the map and by Votantes: either view lets them in, nothing else does.
    Route::middleware('permission:view.mapa|view.votantes')->group(function () {
        Route::get('/lideres', [LiderController::class, 'index'])->name('lideres');
        Route::get('/lideres/{id}', [LiderController::class, 'show'])->name('lideres.show')->whereUuid('id');

        // Búsqueda de líderes para referidos (persona panel of the map and VotanteDetail)
        Route::get('/mapa-politico/search-lideres', [MapaPoliticoController::class, 'searchLideres'])->name('mapa-politico.search-lideres');
    });

    Route::middleware('permission:view.mapa')->group(function () {
        Route::get('/mapa-politico', [MapaPoliticoController::class, 'index'])->name('mapa-politico');
        Route::get('/mapa-politico/seccion', [MapaPoliticoController::class, 'seccion'])->name('mapa-politico.seccion');
        Route::get('/mapa-politico/persona/{id}', [MapaPoliticoController::class, 'persona'])->name('mapa-politico.persona')->middleware('person.resolve');
        Route::get('/mapa-politico/persona/{id}/posibles-duplicados', [MapaPoliticoController::class, 'posiblesDuplicados'])->name('mapa-politico.persona.duplicados')->middleware('person.resolve');
    });

    // Polygons only (no fichas): the map and the campaign's board (Tablero) draw them.
    Route::middleware('permission:view.mapa|view.campanas|manage.campanas')->group(function () {
        Route::get('/api/geo/municipios.geojson', [GeoController::class, 'municipios'])->name('geo.municipios');
        Route::get('/api/geo/comunas.geojson', [GeoController::class, 'comunas'])->name('geo.comunas');
    });

    // Votantes
    Route::middleware('permission:view.votantes')->group(function () {
        Route::get('/votantes', [VotanteController::class, 'index'])->name('votantes.index');
        Route::get('/votantes/{id}', [VotanteController::class, 'show'])->name('votantes.show');
        Route::get('/votantes/{id}/referidos', [VotanteController::class, 'referidos'])->name('votantes.referidos');
    });

    // Write routes — require can.write middleware (#4 RBAC) and the write.data permission (H1: the role alone is not enough).
    Route::middleware(['can.write', 'permission:write.data'])->group(function () {
        Route::middleware('permission:view.mapa')->group(function () {
            Route::post('/mapa-politico/crear-lider', [MapaPoliticoController::class, 'storeLider'])->name('mapa-politico.lider.store')->middleware(['offline.owner', 'grupo.propio']);
            Route::put('/mapa-politico/persona/{id}', [MapaPoliticoController::class, 'updatePersona'])->name('mapa-politico.persona.update')->middleware(['offline.owner', 'person.resolve']);
            Route::post('/mapa-politico/persona/{id}/nexos', [MapaPoliticoController::class, 'storeNexo'])->name('mapa-politico.nexo.store')->middleware(['offline.owner', 'person.resolve']);
            Route::put('/mapa-politico/nexos/{id}', [MapaPoliticoController::class, 'updateNexo'])->name('mapa-politico.nexo.update');
            Route::delete('/mapa-politico/nexos/{id}', [MapaPoliticoController::class, 'destroyNexo'])->name('mapa-politico.nexo.destroy')->middleware('offline.owner');
            Route::delete('/mapa-politico/persona/{id}', [MapaPoliticoController::class, 'destroyLider'])->name('mapa-politico.persona.destroy')->middleware('person.resolve');
            Route::post('/mapa-politico/persona/{id}/unificar', [MapaPoliticoController::class, 'mergeLider'])->name('mapa-politico.persona.merge')->middleware('person.resolve');
            Route::post('/mapa-politico/persona/{id}/municipios-influencia', [MapaPoliticoController::class, 'storeMunicipioInfluencia'])->name('mapa-politico.influencia.store')->middleware('person.resolve');
            Route::delete('/mapa-politico/persona/{id}/municipios-influencia/{influenciaId}', [MapaPoliticoController::class, 'destroyMunicipioInfluencia'])->name('mapa-politico.influencia.destroy')->middleware('person.resolve');
        });

        // Shared by both screens: VotanteDetail toggles and links referidos through the map's endpoints,
        // and the map's persona panel edits contactos and info politica through the Votantes ones.
        Route::middleware('permission:view.mapa|view.votantes')->group(function () {
            Route::post('/mapa-politico/persona/{id}/toggle', [MapaPoliticoController::class, 'toggleLider'])->name('mapa-politico.persona.toggle')->middleware('person.resolve');

            // "Unificar con otra persona" (UnifyRecords): campaign, territory and electoral rights are checked in the action.
            Route::middleware('permission:write.data')->group(function () {
                Route::get('/mapa-politico/persona/{id}/unificar-con/buscar', [UnificarController::class, 'buscar'])->name('mapa-politico.persona.unificar-con.buscar')->middleware('person.resolve');
                Route::post('/mapa-politico/persona/{id}/unificar-con/vista-previa', [UnificarController::class, 'vistaPrevia'])->name('mapa-politico.persona.unificar-con.preview')->middleware('person.resolve');
                Route::post('/mapa-politico/persona/{id}/unificar-con', [UnificarController::class, 'unificar'])->name('mapa-politico.persona.unificar-con')->middleware('person.resolve');
            });
            Route::post('/mapa-politico/persona/{id}/add-referido', [MapaPoliticoController::class, 'addReferido'])->name('mapa-politico.referido.add')->middleware('person.resolve');
            Route::delete('/mapa-politico/persona/{id}/referido/{referidoId}', [MapaPoliticoController::class, 'removeReferido'])->name('mapa-politico.referido.remove')->middleware('person.resolve');

            Route::post('/votantes/{id}/contactos', [VotanteController::class, 'storeContacto'])->name('votantes.contactos.store');
            Route::put('/votantes/contactos/{id}', [VotanteController::class, 'updateContacto'])->name('votantes.contactos.update');
            Route::delete('/votantes/contactos/{id}', [VotanteController::class, 'destroyContacto'])->name('votantes.contactos.destroy');
            Route::post('/votantes/{id}/info-politica', [VotanteController::class, 'storeInfoPolitica'])->name('votantes.info-politica.store');
            Route::put('/votantes/info-politica/{id}', [VotanteController::class, 'updateInfoPolitica'])->name('votantes.info-politica.update');
            Route::delete('/votantes/info-politica/{id}', [VotanteController::class, 'destroyInfoPolitica'])->name('votantes.info-politica.destroy');
            // The comuna chosen by hand in the ficha (persona panel of the map and VotanteDetail): never overwritten.
            Route::patch('/votantes/{id}/comuna', [ComunaController::class, 'updateFicha'])->name('votantes.comuna.update')->whereUuid('id');
            // Alcance político (docs/alcance-politico.md): the municipios where the ficha is also listed and opened read-only.
            Route::put('/votantes/{id}/alcance', [VotanteController::class, 'updateAlcance'])->name('votantes.alcance.update')->whereUuid('id');
            // "Diferente en Electo" of the ficha's notice: keep ours or take Electo's value.
            Route::post('/votantes/{id}/electo/diferencias/{campo}', [VotanteController::class, 'resolverDiferenciaElecto'])
                ->name('votantes.electo.diferencia')->whereUuid('id')->where('campo', '[a-z_]{1,40}');
        });

        Route::middleware('permission:view.votantes')->group(function () {
            Route::post('/votantes', [VotanteController::class, 'store'])->name('votantes.store')->middleware('grupo.propio');
            Route::put('/votantes/{id}', [VotanteController::class, 'update'])->name('votantes.update');
            Route::delete('/votantes/{id}', [VotanteController::class, 'destroy'])->name('votantes.destroy');
        });
    });

    // Campañas electorales (docs/campanas-electorales.md): hidden (404) until the module is on, also for the superadmin.
    // Group, territory and status of each campaign are checked by ElectoralCampaignAccess.
    Route::middleware('feature:campanas')->prefix('campanas-electorales')->name('campanas-electorales.')->group(function () {
        Route::middleware('permission:manage.campanas')->group(function () {
            Route::get('/nueva', [ElectoralCampaignController::class, 'create'])->name('create');
            Route::get('/opciones/candidatos', [ElectoralCampaignController::class, 'candidateOptions'])->name('candidatos');
            Route::post('/', [ElectoralCampaignController::class, 'store'])->name('store')->middleware('grupo.propio');
            Route::get('/{id}/editar', [ElectoralCampaignController::class, 'edit'])->name('edit')->whereUuid('id');
            Route::put('/{id}', [ElectoralCampaignController::class, 'update'])->name('update')->whereUuid('id');
            Route::post('/{id}/archivar', [ElectoralCampaignController::class, 'archive'])->name('archive')->whereUuid('id');
            Route::post('/{id}/reactivar', [ElectoralCampaignController::class, 'reactivate'])->name('reactivate')->whereUuid('id');
            Route::put('/{id}/metas', [ElectoralCampaignController::class, 'updateGoals'])->name('metas.update')->whereUuid('id');
            Route::get('/{id}/metas/plantilla', [ElectoralCampaignController::class, 'template'])->name('metas.plantilla')->whereUuid('id');
            Route::post('/{id}/metas/importar', [ElectoralCampaignController::class, 'import'])->name('metas.importar')->whereUuid('id');
            // Elecciones de referencia (ADR-F6): header, typing screen, figures by batch and the Excel.
            Route::controller(ElectoralCampaignReferenceController::class)->prefix('/{id}/referencias')->name('referencias.')
                ->whereUuid('id')->group(function () {
                    Route::post('/', 'store')->name('store');
                    Route::put('/{refId}', 'update')->name('update')->whereUuid('refId');
                    Route::delete('/{refId}', 'destroy')->name('destroy')->whereUuid('refId');
                    Route::get('/{refId}/editar', 'edit')->name('edit')->whereUuid('refId');
                    Route::put('/{refId}/datos', 'updateData')->name('datos')->whereUuid('refId');
                    Route::get('/{refId}/plantilla', 'template')->name('plantilla')->whereUuid('refId');
                    Route::post('/{refId}/importar', 'import')->name('importar')->whereUuid('refId');
                });
        });
        Route::middleware('permission:view.campanas|manage.campanas')->group(function () {
            Route::get('/{id}/tablero/eventos', [CampanaEventosController::class, 'show'])->name('tablero.eventos')->whereUuid('id');
            Route::get('/', [ElectoralCampaignController::class, 'index'])->name('index');
            Route::get('/{id}', [ElectoralCampaignController::class, 'show'])->name('show')->whereUuid('id');
            Route::get('/{id}/historial', [ElectoralCampaignController::class, 'history'])->name('historial')->whereUuid('id');
            // R4: the puestos of one territory with the reference and what the campaign has there (k = 5).
            Route::get('/{id}/referencias/{refId}/puestos', [ElectoralCampaignReferenceController::class, 'puestos'])->name('referencias.puestos')
                ->whereUuid('id')->whereUuid('refId');
            Route::get('/{id}/tablero', [CampanaTableroController::class, 'show'])->name('tablero')->whereUuid('id');
            Route::get('/{id}/tablero/territorio/{unitId}', [CampanaTableroController::class, 'territorio'])->name('tablero.territorio')
                ->whereUuid('id')->whereUuid('unitId');
            // People and confirmations (ADR-F7): seen with view.votantes, marked with write.data; group, territory and
            // status of the campaign and the ficha are checked by ConfirmacionesCampana.
            Route::middleware('permission:view.votantes')->group(function () {
                Route::get('/{id}/tablero/territorio/{unitId}/personas', [CampanaTableroController::class, 'personas'])->name('tablero.personas')
                    ->whereUuid('id')->whereUuid('unitId');
                Route::get('/{id}/confirmaciones/{liderId}/historial', [CampanaTableroController::class, 'historialPersona'])->name('confirmaciones.historial')
                    ->whereUuid('id')->whereUuid('liderId');
                Route::put('/{id}/confirmaciones/{liderId}', [CampanaTableroController::class, 'confirmar'])->name('confirmaciones.update')
                    ->whereUuid('id')->whereUuid('liderId')->middleware(['can.write', 'permission:write.data']);
            });
            Route::get('/{id}/tablero/exportar.xlsx', [CampanaTableroController::class, 'excel'])->name('tablero.excel')->whereUuid('id');
            Route::get('/{id}/tablero/exportar.pdf', [CampanaTableroController::class, 'pdf'])->name('tablero.pdf')->whereUuid('id');
        });
    });

    // Ayudas y traslados (docs/ayudas.md): seen with view.ayudas, written with manage.ayudas in the own grupo político;
    // campaign, territory and soft delete are checked in AyudaScope. No-store on every response (personal data of third parties).
    Route::prefix('ayudas')->name('ayudas.')->middleware(NoStoreResponse::class)->group(function () {
        Route::middleware('permission:view.ayudas')->group(function () {
            Route::get('/', [AyudaController::class, 'index'])->name('index');
            Route::get('/lista', [AyudaController::class, 'lista'])->name('lista');
            Route::get('/exportar', [AyudaController::class, 'exportar'])->name('exportar');
            Route::get('/persona/{liderId}', [AyudaController::class, 'persona'])->name('persona')->whereUuid('liderId');
            Route::get('/{id}', [AyudaController::class, 'show'])->name('show')->whereUuid('id');
        });

        Route::middleware(['can.write', 'permission:manage.ayudas', 'grupo.propio'])->group(function () {
            Route::post('/', [AyudaController::class, 'store'])->name('store');
            // «Otra» of the form: creates the tipo / entidad (or answers with the one that already exists). 20 per minute per user.
            Route::post('/catalogos/{catalogo}', [AyudaCatalogoController::class, 'store'])->name('catalogos.store')->middleware('throttle:ayudas-catalogo');
            Route::put('/{id}', [AyudaController::class, 'update'])->name('update')->whereUuid('id');
            Route::put('/{id}/estado', [AyudaController::class, 'estado'])->name('estado')->whereUuid('id');
            Route::post('/{id}/seguimientos', [AyudaController::class, 'seguimiento'])->name('nota')->whereUuid('id');
            Route::delete('/{id}', [AyudaController::class, 'destroy'])->name('destroy')->whereUuid('id');
        });
    });

    // Empresarios y gremios (docs/empresarios.md): seen with view.empresarios, written with manage.empresarios;
    // campaign and territory are checked in the controllers (OrganizacionScope).
    Route::prefix('empresarios')->name('empresarios.')->group(function () {
        Route::middleware('permission:view.empresarios|manage.empresarios')->group(function () {
            Route::get('/', [OrganizacionController::class, 'index'])->name('index');
            Route::get('/exportar.xlsx', [OrganizacionController::class, 'excel'])->name('exportar.excel');
            Route::get('/exportar.pdf', [OrganizacionController::class, 'pdf'])->name('exportar.pdf')->middleware('throttle:eventos-planilla');
            Route::get('/persona/{liderId}', [OrganizacionController::class, 'persona'])->name('persona')->whereUuid('liderId')
                ->middleware('permission:view.mapa|view.votantes');
            Route::get('/{id}', [OrganizacionController::class, 'show'])->name('show')->whereUuid('id');
            Route::get('/{id}/actas', [OrganizacionActaController::class, 'index'])->name('actas.index')->whereUuid('id');
            Route::get('/{id}/actas/{acta}', [OrganizacionActaController::class, 'show'])->name('actas.show')->whereUuid(['id', 'acta']);
            Route::get('/{id}/actas/{acta}/acta.docx', [OrganizacionActaController::class, 'word'])->name('actas.word')->whereUuid(['id', 'acta']);
            Route::get('/{id}/actas/{acta}/acta.pdf', [OrganizacionActaController::class, 'pdf'])->name('actas.pdf')->whereUuid(['id', 'acta'])
                ->middleware('throttle:eventos-planilla');
            Route::get('/{id}/actas/{acta}/archivo', [OrganizacionActaController::class, 'file'])->name('actas.archivo')->whereUuid(['id', 'acta']);
        });

        Route::middleware('permission:manage.empresarios')->group(function () {
            Route::get('/buscar/personas', [OrganizacionController::class, 'searchPersonas'])->name('buscar.personas');
            Route::post('/', [OrganizacionController::class, 'store'])->name('store')->middleware('grupo.propio');
            Route::put('/{id}', [OrganizacionController::class, 'update'])->name('update')->whereUuid('id');
            Route::delete('/{id}', [OrganizacionController::class, 'destroy'])->name('destroy')->whereUuid('id');
            Route::post('/{id}/miembros', [OrganizacionController::class, 'storeMember'])->name('miembros.store')->whereUuid('id')->middleware('grupo.propio');
            Route::put('/miembros/{miembro}', [OrganizacionController::class, 'updateMember'])->name('miembros.update')->whereUuid('miembro');
            Route::delete('/miembros/{miembro}', [OrganizacionController::class, 'destroyMember'])->name('miembros.destroy')->whereUuid('miembro');
            Route::post('/catalogos', [OrganizacionController::class, 'storeCatalog'])->name('catalogos.store')->middleware('grupo.propio');
            Route::put('/catalogos/{catalogo}', [OrganizacionController::class, 'updateCatalog'])->name('catalogos.update')->whereUuid('catalogo');

            Route::get('/plantilla.xlsx', [OrganizacionImportController::class, 'template'])->name('carga.plantilla');
            Route::post('/carga', [OrganizacionImportController::class, 'store'])->name('carga.subir')->middleware(['throttle:eventos-importar', 'grupo.propio']);
            Route::get('/carga/{import}', [OrganizacionImportController::class, 'show'])->name('carga.ver')->whereUuid('import');
            Route::patch('/carga/{import}/filas/{fila}', [OrganizacionImportController::class, 'updateRow'])->name('carga.fila')->whereUuid(['import', 'fila'])
                ->middleware('throttle:eventos-importar-fila');
            Route::post('/carga/{import}/confirmar', [OrganizacionImportController::class, 'confirm'])->name('carga.confirmar')->whereUuid('import')
                ->middleware('throttle:eventos-importar');
            Route::delete('/carga/{import}', [OrganizacionImportController::class, 'destroy'])->name('carga.descartar')->whereUuid('import');

            Route::get('/{id}/actas/nueva', [OrganizacionActaController::class, 'create'])->name('actas.create')->whereUuid('id');
            Route::get('/{id}/actas/plantilla.xlsx', [OrganizacionActaController::class, 'template'])->name('actas.plantilla')->whereUuid('id');
            Route::post('/{id}/actas/leer', [OrganizacionActaController::class, 'read'])->name('actas.leer')->whereUuid('id')->middleware('throttle:eventos-importar');
            Route::post('/{id}/actas/sugerencias', [OrganizacionActaController::class, 'suggest'])->name('actas.sugerencias')->whereUuid('id')->middleware('throttle:eventos-importar');
            Route::post('/{id}/actas', [OrganizacionActaController::class, 'store'])->name('actas.store')->whereUuid('id');
            Route::put('/{id}/actas/{acta}', [OrganizacionActaController::class, 'update'])->name('actas.update')->whereUuid(['id', 'acta']);
            Route::delete('/{id}/actas/{acta}', [OrganizacionActaController::class, 'destroy'])->name('actas.destroy')->whereUuid(['id', 'acta']);
            Route::get('/{id}/actas/{acta}/eliminar', [OrganizacionActaController::class, 'deletePreview'])->name('actas.delete-preview')->whereUuid(['id', 'acta'])
                ->middleware('permission:delete.actas');
            Route::post('/{id}/actas/{acta}/confirmar', [OrganizacionActaController::class, 'confirm'])->name('actas.confirm')->whereUuid(['id', 'acta']);
            Route::put('/{id}/actas/{acta}/correccion', [OrganizacionActaController::class, 'correct'])->name('actas.correct')->whereUuid(['id', 'acta'])
                ->middleware('permission:edit.actas');
            Route::post('/{id}/actas/{acta}/archivo', [OrganizacionActaController::class, 'attach'])->name('actas.attach')->whereUuid(['id', 'acta'])
                ->middleware('throttle:eventos-importar');
        });
    });

    // Eventos especiales: managed with manage.eventos alone and operated with register.asistentes alone
    // (neither needs write.data nor a write role); campaign and territory are checked in the controller.
    Route::prefix('eventos')->name('eventos.')->group(function () {
        Route::get('/', [EventoController::class, 'index'])->name('index')
            ->middleware('permission:view.eventos|manage.eventos|register.asistentes');

        Route::middleware('permission:manage.eventos')->group(function () {
            Route::get('/buscar/organizadores', [EventoController::class, 'searchOrganizers'])->name('buscar.organizadores');
            Route::get('/buscar/figuras', [EventoController::class, 'searchFigures'])->name('buscar.figuras');
        });

        // Phase 4: who attended what, outside the event's own page (needs to see attendees)
        Route::middleware('permission:view.eventos|manage.eventos')->group(function () {
            Route::get('/territorio', [EventoIntegracionController::class, 'territorio'])->name('territorio');
            Route::get('/territorio/excel', [EventoIntegracionController::class, 'territorioExcel'])->name('territorio.excel');
            Route::get('/persona/{liderId}', [EventoIntegracionController::class, 'persona'])->name('persona')
                ->middleware('permission:view.mapa|view.votantes');
            Route::get('/{id}/asistentes.xlsx', [EventoController::class, 'exportAttendees'])->name('asistentes.excel')->whereUuid('id');
        });

        // Compromisos of the actas of events (view.eventos) and of organizations (view.empresarios, docs/empresarios.md):
        // the controller shows and writes each origin only with its own permission.
        Route::middleware('permission:view.eventos|manage.eventos|view.empresarios|manage.empresarios')->group(function () {
            Route::get('/compromisos', [EventoCompromisoController::class, 'index'])->name('compromisos.index');
            Route::get('/compromisos.xlsx', [EventoCompromisoController::class, 'export'])->name('compromisos.excel');
            Route::get('/compromisos/alertas', [EventoCompromisoController::class, 'alertas'])->name('compromisos.alertas');
            Route::get('/compromisos/{compromiso}', [EventoCompromisoController::class, 'show'])->name('compromisos.show')->whereUuid('compromiso');
            Route::get('/compromisos/avances/{avance}/archivo', [EventoCompromisoController::class, 'file'])->name('compromisos.avances.archivo')->whereUuid('avance');
            Route::get('/persona/{liderId}/compromisos', [EventoCompromisoController::class, 'persona'])->name('persona.compromisos')
                ->middleware('permission:view.mapa|view.votantes');
            Route::put('/compromisos/{compromiso}/estado', [EventoCompromisoController::class, 'estado'])->name('compromisos.estado')->whereUuid('compromiso');
            Route::put('/compromisos/{compromiso}/recordatorio', [EventoCompromisoController::class, 'recordatorio'])->name('compromisos.recordatorio')->whereUuid('compromiso');
            Route::post('/compromisos/{compromiso}/avances', [EventoCompromisoController::class, 'avance'])->name('compromisos.avances')->whereUuid('compromiso')
                ->middleware('throttle:eventos-importar');
        });

        // Actas de reunión of events (§14): seen with view.eventos
        Route::middleware('permission:view.eventos|manage.eventos')->group(function () {
            Route::get('/{id}/actas', [EventoActaController::class, 'index'])->name('actas.index')->whereUuid('id');
            Route::get('/{id}/actas/{acta}', [EventoActaController::class, 'show'])->name('actas.show')->whereUuid(['id', 'acta']);
            Route::get('/{id}/actas/{acta}/acta.docx', [EventoActaController::class, 'word'])->name('actas.word')->whereUuid(['id', 'acta']);
            Route::get('/{id}/actas/{acta}/acta.pdf', [EventoActaController::class, 'pdf'])->name('actas.pdf')->whereUuid(['id', 'acta'])
                ->middleware('throttle:eventos-planilla');
            Route::get('/{id}/actas/{acta}/archivo', [EventoActaController::class, 'file'])->name('actas.archivo')->whereUuid(['id', 'acta']);
        });

        Route::middleware('permission:manage.eventos')->group(function () {
            Route::get('/{id}/actas/nueva', [EventoActaController::class, 'create'])->name('actas.create')->whereUuid('id');
            Route::get('/{id}/actas/plantilla.xlsx', [EventoActaController::class, 'template'])->name('actas.plantilla')->whereUuid('id');
            Route::post('/{id}/actas/leer', [EventoActaController::class, 'read'])->name('actas.leer')->whereUuid('id')
                ->middleware('throttle:eventos-importar');
            Route::post('/{id}/actas/sugerencias', [EventoActaController::class, 'suggest'])->name('actas.sugerencias')->whereUuid('id')
                ->middleware('throttle:eventos-importar');
            Route::post('/{id}/actas', [EventoActaController::class, 'store'])->name('actas.store')->whereUuid('id');
            Route::put('/{id}/actas/{acta}', [EventoActaController::class, 'update'])->name('actas.update')->whereUuid(['id', 'acta']);
            Route::delete('/{id}/actas/{acta}', [EventoActaController::class, 'destroy'])->name('actas.destroy')->whereUuid(['id', 'acta']);
            Route::get('/{id}/actas/{acta}/eliminar', [EventoActaController::class, 'deletePreview'])->name('actas.delete-preview')->whereUuid(['id', 'acta'])
                ->middleware('permission:delete.actas');
            Route::post('/{id}/actas/{acta}/confirmar', [EventoActaController::class, 'confirm'])->name('actas.confirm')->whereUuid(['id', 'acta']);
            Route::put('/{id}/actas/{acta}/correccion', [EventoActaController::class, 'correct'])->name('actas.correct')->whereUuid(['id', 'acta'])
                ->middleware('permission:edit.actas');
            Route::post('/{id}/actas/{acta}/archivo', [EventoActaController::class, 'attach'])->name('actas.attach')->whereUuid(['id', 'acta'])
                ->middleware('throttle:eventos-importar');
        });

        Route::get('/{id}', [EventoController::class, 'show'])->name('show')->whereUuid('id')
            ->middleware('permission:view.eventos|manage.eventos');

        Route::middleware('permission:register.asistentes|manage.eventos')->group(function () {
            Route::get('/{id}/operador', [EventoController::class, 'operador'])->name('operador')->whereUuid('id');
            Route::get('/{id}/planilla.pdf', [EventoController::class, 'planilla'])->name('planilla')->whereUuid('id')
                ->middleware('throttle:eventos-planilla');
            Route::post('/{id}/asistentes', [EventoController::class, 'registerAttendee'])->name('asistentes.store')->whereUuid('id')->middleware(['offline.owner', 'grupo.propio']);
        });

        Route::middleware('permission:manage.eventos')->group(function () {
            Route::post('/', [EventoController::class, 'store'])->name('store')->middleware('grupo.propio');
            Route::post('/tipos', [EventoController::class, 'storeType'])->name('tipos.store')->middleware('grupo.propio');
            Route::put('/tipos/{id}', [EventoController::class, 'updateType'])->name('tipos.update')->whereUuid('id');
            Route::delete('/tipos/{id}', [EventoController::class, 'destroyType'])->name('tipos.destroy')->whereUuid('id');
            Route::put('/{id}', [EventoController::class, 'update'])->name('update')->whereUuid('id');
            Route::delete('/{id}', [EventoController::class, 'destroy'])->name('destroy')->whereUuid('id');
            Route::post('/{id}/abrir', [EventoController::class, 'open'])->name('open')->whereUuid('id');
            Route::post('/{id}/cerrar', [EventoController::class, 'close'])->name('close')->whereUuid('id');
            Route::post('/{id}/cancelar', [EventoController::class, 'cancel'])->name('cancel')->whereUuid('id');
            Route::post('/{id}/token', [EventoController::class, 'regenerateToken'])->name('token')->whereUuid('id');
            Route::post('/{id}/asistentes/aprobar', [EventoController::class, 'approve'])->name('asistentes.approve')->whereUuid('id');
            Route::post('/{id}/asistentes/descartar', [EventoController::class, 'discard'])->name('asistentes.discard')->whereUuid('id');
            Route::post('/{id}/asistentes/recuperar', [EventoController::class, 'recoverAttendees'])->name('asistentes.recover')->whereUuid('id');
            Route::post('/{id}/asistentes/desvincular', [EventoController::class, 'unlinkAttendees'])->name('asistentes.unlink')->whereUuid('id');
            Route::post('/{id}/asistentes/eliminar', [EventoController::class, 'destroyAttendees'])->name('asistentes.destroy')->whereUuid('id');
            Route::put('/{id}/asistentes/{asistente}', [EventoController::class, 'updateAttendee'])->name('asistentes.update')->whereUuid(['id', 'asistente']);
            Route::get('/{id}/cargas/{import}/deshacer', [EventoController::class, 'importUndoPreview'])->name('cargas.preview')->whereUuid(['id', 'import']);
            Route::delete('/{id}/cargas/{import}', [EventoController::class, 'undoImport'])->name('cargas.destroy')->whereUuid(['id', 'import']);

            // Attendees from an Excel/CSV file (phase 3)
            Route::get('/{id}/plantilla.xlsx', [EventoImportController::class, 'template'])->name('importar.plantilla')->whereUuid('id');
            Route::get('/{id}/importar', [EventoImportController::class, 'index'])->name('importar')->whereUuid('id');
            Route::post('/{id}/importar', [EventoImportController::class, 'store'])->name('importar.subir')->whereUuid('id')
                ->middleware('throttle:eventos-importar');
            Route::get('/{id}/importar/{import}', [EventoImportController::class, 'show'])->name('importar.ver')->whereUuid(['id', 'import']);
            Route::put('/{id}/importar/{import}/hoja', [EventoImportController::class, 'sheet'])->name('importar.hoja')->whereUuid(['id', 'import'])
                ->middleware('throttle:eventos-importar');
            Route::put('/{id}/importar/{import}/columnas', [EventoImportController::class, 'mapping'])->name('importar.columnas')->whereUuid(['id', 'import'])
                ->middleware('throttle:eventos-importar');
            Route::patch('/{id}/importar/{import}/filas/{fila}', [EventoImportController::class, 'updateRow'])->name('importar.fila')->whereUuid(['id', 'import', 'fila'])
                ->middleware('throttle:eventos-importar-fila');
            Route::post('/{id}/importar/{import}/confirmar', [EventoImportController::class, 'confirm'])->name('importar.confirmar')->whereUuid(['id', 'import'])
                ->middleware('throttle:eventos-importar');
            Route::delete('/{id}/importar/{import}', [EventoImportController::class, 'destroy'])->name('importar.descartar')->whereUuid(['id', 'import'])
                ->middleware('throttle:eventos-importar-fila');

            // Printed sheets read with AI (phase 5, OFF unless EVENTOS_OCR_ENABLED and campaigns.ocr_enabled). Review,
            // corrections, confirmation and discard use the import routes above.
            Route::middleware('eventos.ocr')->prefix('/{id}/importar/ocr')->name('importar.ocr.')->whereUuid('id')->group(function () {
                Route::get('/', [EventoOcrController::class, 'index'])->name('index');
                Route::post('/', [EventoOcrController::class, 'store'])->name('subir')->middleware('throttle:eventos-ocr');
                Route::get('/{import}', [EventoOcrController::class, 'show'])->name('ver')->whereUuid('import');
                Route::post('/{import}/procesar', [EventoOcrController::class, 'process'])->name('procesar')->whereUuid('import')
                    ->middleware('throttle:eventos-ocr');
                Route::get('/{import}/paginas/{pagina}/archivo', [EventoOcrController::class, 'file'])->name('archivo')
                    ->whereUuid(['import', 'pagina'])->middleware('throttle:eventos-importar-fila');
            });
        });
    });

    // Change own password
    Route::post('/cambiar-password', function (Request $request) {
        $request->validate([
            'current_password' => 'required',
            'new_password' => 'required|string|min:8|confirmed',
        ]);

        if (! Hash::check($request->current_password, $request->user()->password)) {
            return back()->withErrors(['current_password' => 'La contraseña actual no es correcta']);
        }

        $request->user()->update(['password' => Hash::make($request->new_password)]);

        return back()->with('success', 'Contraseña actualizada');
    })->name('password.update');

    Route::get('/perfil', fn () => Inertia::render('Perfil'))->name('perfil');

    // WhatsApp agent linking (the one-time code is returned once, as JSON)
    Route::post('/perfil/whatsapp/codigo', [WhatsAppLinkController::class, 'store'])
        ->middleware('throttle:10,1')->name('perfil.whatsapp.codigo');
    Route::delete('/perfil/whatsapp', [WhatsAppLinkController::class, 'destroy'])->name('perfil.whatsapp.destroy');

    Route::get('/analisis', [ComparadorController::class, 'index'])->name('comparador')->middleware('electoral.results');

    // Reportes (docs/reportes.md): view.reportes lets in; the fuente asks its own view permission and the personal
    // columns export.datos_personales. Downloads are limited and audited by DescargaGuard, not by a throttle here.
    Route::prefix('reportes')->name('reportes.')->middleware('permission:view.reportes')->group(function () {
        Route::get('/', [ReportesController::class, 'index'])->name('index');
        Route::middleware('throttle:reportes-consulta')->group(function () {
            Route::get('/opciones/{filtro}', [ReportesController::class, 'opciones'])->name('opciones')->where('filtro', '[a-z_]{1,40}');
            Route::post('/{fuente}/conteo', [ReportesController::class, 'conteo'])->name('conteo')->where('fuente', '[a-z_]{1,40}');
            Route::post('/{fuente}/lista', [ReportesController::class, 'lista'])->name('lista')->where('fuente', '[a-z_]{1,40}');
            Route::post('/personas/plan-excel-referidos', [ReportesController::class, 'planExcelReferidos'])->name('personas.plan-excel-referidos');
        });
        Route::post('/{fuente}/excel', [ReportesController::class, 'excel'])->name('descargar.excel')->where('fuente', '[a-z_]{1,40}');
        Route::post('/{fuente}/pdf', [ReportesController::class, 'pdf'])->name('descargar.pdf')->where('fuente', '[a-z_]{1,40}');
    });

    // Exports
    Route::get('/exportar/excel', [ExportController::class, 'excel'])->name('export.excel');
    Route::get('/exportar/pdf', [ExportController::class, 'pdf'])->name('export.pdf');

    // PDF Reports
    Route::get('/reporte/persona/{id}', [ReportController::class, 'persona'])->name('reporte.persona')->whereUuid('id')->middleware('electoral.results');
    Route::get('/reporte/municipio/{id}', [ReportController::class, 'municipio'])->name('reporte.municipio')->whereUuid('id')->middleware('electoral.results');

    // The superadmin's header selector of grupo político (all or one), kept in the session.
    Route::post('/grupo-politico/vista', [GrupoPoliticoVistaController::class, 'update'])->name('grupo-politico.vista')->middleware('superadmin');

    // Campaigns: superadmin only, outside view.admin so any other role gets a 403 and not a redirect
    Route::prefix('admin/campanas')->name('admin.campaigns.')->middleware('superadmin')->group(function () {
        Route::get('/', [CampaignController::class, 'index'])->name('index');
        Route::get('/candidatos', [CampaignController::class, 'candidates'])->name('candidates');
        Route::post('/', [CampaignController::class, 'store'])->name('store');
        Route::put('/{id}', [CampaignController::class, 'update'])->name('update')->whereUuid('id');
        Route::post('/{id}/toggle', [CampaignController::class, 'toggle'])->name('toggle')->whereUuid('id');
    });

    // Centro de configuración: superadmin only and global (lists of the forms, ajustes, history). Outside view.admin so
    // any other role gets a 403 and not a redirect.
    Route::prefix('admin/configuracion')->name('admin.configuracion.')->middleware('superadmin')->group(function () {
        Route::get('/', [ConfiguracionController::class, 'index'])->name('index');
        Route::get('/listas/{catalogo}', [ConfiguracionController::class, 'lista'])->name('lista')->where('catalogo', '[a-z_]+');
        Route::post('/listas/{catalogo}/opciones', [ConfiguracionController::class, 'storeOpcion'])->name('opciones.store')->where('catalogo', '[a-z_]+');
        Route::post('/listas/{catalogo}/orden', [ConfiguracionController::class, 'reorder'])->name('opciones.reorder')->where('catalogo', '[a-z_]+');
        Route::put('/opciones/{id}', [ConfiguracionController::class, 'updateOpcion'])->name('opciones.update')->whereUuid('id');
        Route::delete('/opciones/{id}', [ConfiguracionController::class, 'destroyOpcion'])->name('opciones.destroy')->whereUuid('id');
        Route::get('/ajustes', [ConfiguracionController::class, 'ajustes'])->name('ajustes');
        Route::put('/ajustes/{clave}', [ConfiguracionController::class, 'updateAjuste'])->name('ajustes.update')->where('clave', '[a-z_.]+');
        Route::delete('/ajustes/{clave}', [ConfiguracionController::class, 'resetAjuste'])->name('ajustes.reset')->where('clave', '[a-z_.]+');
        Route::get('/historial', [ConfiguracionController::class, 'historial'])->name('historial');
        Route::post('/historial/{id}/revertir', [ConfiguracionController::class, 'revertir'])->name('historial.revertir')->whereUuid('id');
    });

    // Admin panel — requires view.admin permission
    Route::prefix('admin')->name('admin.')->middleware('permission:view.admin')->group(function () {
        Route::get('/auditoria', [AuditLogController::class, 'index'])->name('auditoria');
        Route::get('/', [AdminController::class, 'index'])->name('index');
        Route::middleware('permission:manage.users')->group(function () {
            Route::get('/usuarios', [AdminController::class, 'users'])->name('users');
            Route::post('/usuarios', [AdminController::class, 'storeUser'])->name('users.store');
            Route::put('/usuarios/{id}', [AdminController::class, 'updateUser'])->name('users.update')->whereUuid('id');
            Route::post('/usuarios/{id}/toggle', [AdminController::class, 'toggleUser'])->name('users.toggle')->whereUuid('id');
            Route::delete('/usuarios/{id}', [AdminController::class, 'destroyUser'])->name('users.destroy')->whereUuid('id');
        });

        // Barrio → comuna of the user's own grupo político and territory (not a platform screen: each group settles its
        // own barrio texts; docs/geografia.md).
        Route::get('/territorio/barrios-sin-comuna', [ComunaController::class, 'pendientes'])->name('territory.barrios.pendientes');
        Route::post('/territorio/barrios/alias', [ComunaController::class, 'storeAlias'])->name('territory.barrios.alias')->middleware(['can.write', 'grupo.propio']);

        // Platform screens (shared electoral data): read and write only for whoever edits it, the rest get a 403.
        Route::get('/territorio', [TerritoryController::class, 'index'])->name('territory')->middleware('electoral.platform');
        Route::get('/territorio/divisiones', [TerritoryController::class, 'divisiones'])->name('territory.divisiones')->middleware('electoral.platform');
        Route::get('/territorio/barrios', [TerritoryController::class, 'barrios'])->name('territory.barrios')->middleware('electoral.platform');
        Route::get('/territorio/departamento/{id}/municipios', [TerritoryController::class, 'municipiosDepartamento'])->name('territory.departamento.municipios')->middleware('electoral.platform')->whereUuid('id');
        Route::post('/territorio/departamento', [TerritoryController::class, 'storeDepartamento'])->name('territory.departamento.store')->middleware('electoral.platform');
        Route::post('/territorio/provincia', [TerritoryController::class, 'storeProvincia'])->name('territory.provincia.store')->middleware('electoral.platform');
        Route::post('/territorio/municipio', [TerritoryController::class, 'storeMunicipio'])->name('territory.municipio.store')->middleware('electoral.platform');
        Route::put('/territorio/{id}', [TerritoryController::class, 'update'])->name('territory.update')->middleware('electoral.platform');
        Route::post('/territorio/{id}/toggle', [TerritoryController::class, 'toggleActive'])->name('territory.toggle')->middleware('electoral.platform');

        Route::get('/partidos', [PartidoCrudController::class, 'index'])->name('partidos')->middleware('electoral.platform');
        Route::post('/partidos', [PartidoCrudController::class, 'store'])->name('partidos.store')->middleware('electoral.platform');
        Route::put('/partidos/{id}', [PartidoCrudController::class, 'update'])->name('partidos.update')->middleware('electoral.platform');
        Route::delete('/partidos/{id}', [PartidoCrudController::class, 'destroy'])->name('partidos.destroy')->middleware('electoral.platform');
        Route::post('/partidos/{id}/restore', [PartidoCrudController::class, 'restore'])->name('partidos.restore')->middleware('electoral.platform');
        Route::delete('/partidos/{id}/force', [PartidoCrudController::class, 'forceDelete'])->name('partidos.forceDelete')->middleware('electoral.platform');
        Route::post('/partidos/{id}/logo', [PartidoCrudController::class, 'uploadLogo'])->name('partidos.logo.store')->middleware('electoral.platform');
        Route::delete('/partidos/{id}/logo', [PartidoCrudController::class, 'destroyLogo'])->name('partidos.logo.destroy')->middleware('electoral.platform');

        Route::get('/importaciones', [AdminController::class, 'imports'])->name('imports')->middleware('electoral.platform');
        Route::get('/catalogos', [AdminController::class, 'catalogs'])->name('catalogs')->middleware('electoral.platform');

        // Personas CRUD
        Route::get('/personas', [PersonCrudController::class, 'index'])->name('personas')->middleware('electoral.platform');
        Route::get('/personas/{id}/json', [PersonCrudController::class, 'show'])->name('personas.show')->middleware('electoral.platform');
        Route::post('/personas', [PersonCrudController::class, 'store'])->name('personas.store')->middleware('electoral.platform');
        Route::put('/personas/{id}', [PersonCrudController::class, 'update'])->name('personas.update')->middleware('electoral.platform');
        Route::delete('/personas/{id}', [PersonCrudController::class, 'destroy'])->name('personas.destroy')->middleware('electoral.platform');
        Route::post('/personas/{id}/aliases', [PersonCrudController::class, 'storeAlias'])->name('personas.alias.store')->middleware('electoral.platform');
        Route::delete('/personas/{id}/aliases/{aliasId}', [PersonCrudController::class, 'destroyAlias'])->name('personas.alias.destroy')->middleware('electoral.platform');
        Route::post('/personas/{id}/contacts', [PersonCrudController::class, 'storeContact'])->name('personas.contact.store')->middleware('electoral.platform');
        Route::delete('/personas/{id}/contacts/{contactId}', [PersonCrudController::class, 'destroyContact'])->name('personas.contact.destroy')->middleware('electoral.platform');

        // WhatsApp: templates, recipients and sends of the user's own campaign, if it has WhatsApp enabled and the user holds
        // send.whatsapp (a superadmin holds it implicitly).
        Route::middleware(['campaign.whatsapp', 'permission:send.whatsapp'])->group(function () {
            Route::get('/whatsapp', [WhatsAppController::class, 'index'])->name('whatsapp');

            Route::get('/whatsapp/analytics/weekly', [WhatsAppAnalyticsController::class, 'weekly'])->name('whatsapp.analytics.weekly');

            Route::get('/whatsapp/sends/{send}/status', [WhatsAppController::class, 'status'])
                ->name('whatsapp.sends.status');

            Route::get('/whatsapp/birthdays/history', [WhatsAppController::class, 'birthdayHistory'])
                ->name('whatsapp.birthdays.history');

            Route::get('/whatsapp/birthdays/range', [WhatsAppController::class, 'birthdayRange'])
                ->name('whatsapp.birthdays.range');

            Route::get('/whatsapp/events/history', [WhatsAppController::class, 'eventHistory'])
                ->name('whatsapp.events.history');

            Route::get('/whatsapp/christmas/history', [WhatsAppController::class, 'christmasHistory'])
                ->name('whatsapp.christmas.history');

            Route::patch('/whatsapp/history/recipients/{recipientId}/phone', [WhatsAppController::class, 'updateHistoryRecipientPhone'])
                ->whereNumber('recipientId')
                ->name('whatsapp.history.recipients.phone');

            Route::post('/whatsapp/prepare', [WhatsAppController::class, 'prepare'])
                ->name('whatsapp.prepare');

            Route::get('/whatsapp/templates', [WhatsAppTemplateController::class, 'index'])
                ->name('whatsapp.templates');

            Route::post('/whatsapp/templates', [WhatsAppTemplateController::class, 'store'])
                ->name('whatsapp.templates.store');

            Route::put('/whatsapp/templates/{whatsappTemplate}', [WhatsAppTemplateController::class, 'update'])
                ->name('whatsapp.templates.update');

            Route::delete('/whatsapp/templates/{whatsappTemplate}', [WhatsAppTemplateController::class, 'destroy'])
                ->name('whatsapp.templates.destroy');
        });

        // Cargos CRUD
        Route::get('/cargos', [CargoCategoryController::class, 'index'])->name('cargos')->middleware('electoral.platform');
        Route::middleware('can.write')->group(function () {
            Route::post('/cargos', [CargoCategoryController::class, 'store'])->name('cargos.store')->middleware('electoral.platform');
            Route::put('/cargos/{id}', [CargoCategoryController::class, 'update'])->name('cargos.update')->middleware('electoral.platform');
            Route::post('/cargos/reorder', [CargoCategoryController::class, 'reorder'])->name('cargos.reorder')->middleware('electoral.platform');
            Route::post('/cargos/graduar', [CargoCategoryController::class, 'graduar'])->name('cargos.graduar')->middleware('electoral.platform');
        });

        // Catálogos CRUD
        Route::post('/catalogos/partidos', [CatalogCrudController::class, 'storePartido'])->name('catalogs.partido.store')->middleware('electoral.platform');
        Route::put('/catalogos/partidos/{id}', [CatalogCrudController::class, 'updatePartido'])->name('catalogs.partido.update')->middleware('electoral.platform');
        Route::delete('/catalogos/partidos/{id}', [CatalogCrudController::class, 'destroyPartido'])->name('catalogs.partido.destroy')->middleware('electoral.platform');
        Route::post('/catalogos/oficios', [CatalogCrudController::class, 'storeOficio'])->name('catalogs.oficio.store')->middleware('electoral.platform');
        Route::put('/catalogos/oficios/{id}', [CatalogCrudController::class, 'updateOficio'])->name('catalogs.oficio.update')->middleware('electoral.platform');
        Route::delete('/catalogos/oficios/{id}', [CatalogCrudController::class, 'destroyOficio'])->name('catalogs.oficio.destroy')->middleware('electoral.platform');
        Route::post('/catalogos/corporaciones', [CatalogCrudController::class, 'storeCorporacion'])->name('catalogs.corporacion.store')->middleware('electoral.platform');
        Route::put('/catalogos/corporaciones/{id}', [CatalogCrudController::class, 'updateCorporacion'])->name('catalogs.corporacion.update')->middleware('electoral.platform');
        Route::delete('/catalogos/corporaciones/{id}', [CatalogCrudController::class, 'destroyCorporacion'])->name('catalogs.corporacion.destroy')->middleware('electoral.platform');

        // Elecciones CRUD
        Route::get('/elecciones', [EleccionCrudController::class, 'index'])->name('elecciones')->middleware('electoral.platform');
        Route::get('/elecciones/{id}/json', [EleccionCrudController::class, 'showEvent'])->name('elecciones.show')->middleware('electoral.platform');
        Route::get('/elecciones/contest/{id}/json', [EleccionCrudController::class, 'showContest'])->name('elecciones.contest.show')->middleware('electoral.platform');
        Route::post('/elecciones/events', [EleccionCrudController::class, 'storeEvent'])->name('elecciones.event.store')->middleware('electoral.platform');
        Route::put('/elecciones/events/{id}', [EleccionCrudController::class, 'updateEvent'])->name('elecciones.event.update')->middleware('electoral.platform');
        Route::delete('/elecciones/events/{id}', [EleccionCrudController::class, 'destroyEvent'])->name('elecciones.event.destroy')->middleware('electoral.platform');
        Route::post('/elecciones/contests', [EleccionCrudController::class, 'storeContest'])->name('elecciones.contest.store')->middleware('electoral.platform');
        Route::post('/elecciones/candidacies', [EleccionCrudController::class, 'storeCandidacy'])->name('elecciones.candidacy.store')->middleware('electoral.platform');
        Route::put('/elecciones/candidacies/{id}', [EleccionCrudController::class, 'updateCandidacy'])->name('elecciones.candidacy.update')->middleware('electoral.platform');
        Route::post('/elecciones/results', [EleccionCrudController::class, 'storeResult'])->name('elecciones.result.store')->middleware('electoral.platform');
        Route::put('/elecciones/results/{id}', [EleccionCrudController::class, 'updateResult'])->name('elecciones.result.update')->middleware('electoral.platform');
    });
});
