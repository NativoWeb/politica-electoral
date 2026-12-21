<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Cupos (curules) OFICIALES por corporación, municipio y periodo (docs/alcance-politico.md, «Cupos 2027»). Tabla nueva e independiente:
// no toca contests.seats ni los datos históricos. La FK a geographic_units solo necesita REFERENCES (como las demás migraciones).
// Se carga con `php artisan cupos:importar-excel`. Reversa: el rollback de esta migración, o `delete from cupos_oficiales where periodo = '...'`.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cupos_oficiales')) {
            return;
        }
        Schema::create('cupos_oficiales', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('corporacion', 20);
            $table->uuid('geographic_unit_id');
            $table->unsignedInteger('cupos');
            $table->string('periodo', 20);
            $table->string('fuente', 300);
            $table->timestamps();

            $table->unique(['corporacion', 'geographic_unit_id', 'periodo'], 'cupos_oficiales_unico');
            $table->index(['corporacion', 'periodo']);
            $table->foreign('geographic_unit_id')->references('id')->on('geographic_units')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cupos_oficiales');
    }
};
