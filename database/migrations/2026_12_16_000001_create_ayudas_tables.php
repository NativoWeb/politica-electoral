<?php

use App\Services\Configuracion\CatalogoStore;
use App\Support\Configuracion\CatalogoRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// Módulo Ayudas (docs/ayudas.md): solicitudes de ayuda y de traslado con su bitácora. Tablas nuevas e independientes:
// no toca lideres, event_compromisos ni las vistas agent_ro. Sin llaves foráneas a users, lideres ni campaigns (en
// producción esas tablas pertenecen a otro rol, como en el Centro de configuración); sí a ayudas para la bitácora.
// Siembra las dos listas del Centro de configuración: una lista sin filas devolvería [] y los formularios quedarían vacíos.
return new class extends Migration
{
    private const CATALOGOS = ['ayuda_tipos', 'ayuda_entidades'];

    public function up(): void
    {
        Schema::create('ayudas', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('campaign_id');
            $table->string('tipo', 60);
            $table->date('fecha_solicitud')->nullable();
            $table->uuid('solicitante_lider_id')->nullable();
            $table->string('solicitante_nombre', 200);
            $table->string('solicitante_telefono', 30)->nullable();
            $table->uuid('geographic_unit_id')->nullable();
            $table->string('descripcion', 300)->nullable();
            $table->string('beneficiario_nombre', 200)->nullable();
            $table->string('beneficiario_cedula', 20)->nullable();
            $table->string('beneficiario_telefono', 30)->nullable();
            $table->uuid('beneficiario_lider_id')->nullable();
            $table->text('detalle')->nullable();
            $table->string('entidad', 60)->nullable();
            $table->string('entidad_detalle', 200)->nullable();
            $table->string('estado', 20)->default('solicitada');
            $table->date('fecha_cierre')->nullable();
            $table->boolean('prioritaria')->default(false);
            $table->uuid('request_token')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['campaign_id', 'estado']);
            $table->index('geographic_unit_id');
            $table->index('solicitante_lider_id');
            $table->index('beneficiario_lider_id');
            $table->index('beneficiario_cedula');
            $table->index('deleted_at');
            $table->index('fecha_solicitud');
            $table->unique(['campaign_id', 'request_token']);
        });

        Schema::create('ayuda_seguimientos', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('ayuda_id');
            $table->text('nota')->nullable();
            $table->string('estado_anterior', 20)->nullable();
            $table->string('estado_nuevo', 20)->nullable();
            $table->uuid('user_id')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('ayuda_id')->references('id')->on('ayudas')->cascadeOnDelete();
            $table->index(['ayuda_id', 'created_at']);
        });

        if (DB::getDriverName() === 'pgsql') {
            $estados = "'solicitada', 'en_tramite', 'realizada', 'no_concedida'";
            DB::statement("ALTER TABLE ayudas ADD CONSTRAINT ayudas_estado_check CHECK (estado IN ({$estados}))");
            DB::statement("ALTER TABLE ayuda_seguimientos ADD CONSTRAINT ayuda_seguimientos_estado_check CHECK ((estado_nuevo IS NULL OR estado_nuevo IN ({$estados})) AND (estado_anterior IS NULL OR estado_anterior IN ({$estados})))");
        }

        $this->seedCatalogos();
    }

    public function down(): void
    {
        Schema::dropIfExists('ayuda_seguimientos');
        Schema::dropIfExists('ayudas');

        if (Schema::hasTable('catalogo_opciones')) {
            DB::table('catalogo_opciones')->whereIn('catalogo', self::CATALOGOS)->delete();
            (new CatalogoStore)->olvidar();
        }
    }

    // Without the table (tests that do not create it) the registry's options rule as a fallback.
    private function seedCatalogos(): void
    {
        if (! Schema::hasTable('catalogo_opciones')) {
            return;
        }
        $now = now();
        foreach (self::CATALOGOS as $catalogo) {
            foreach (CatalogoRegistry::opcionesIniciales($catalogo) as $o) {
                DB::table('catalogo_opciones')->insertOrIgnore([
                    'id' => (string) Str::uuid(), 'catalogo' => $catalogo, 'valor' => $o['valor'], 'etiqueta' => $o['etiqueta'],
                    'orden' => $o['orden'], 'activo' => $o['activo'], 'color' => $o['color'], 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
        (new CatalogoStore)->olvidar();
    }
};
