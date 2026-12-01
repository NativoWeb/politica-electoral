<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Elecciones de referencia of an electoral campaign (docs/campanas-electorales.md, ADR-F6): past elections whose
// turnout the team types or loads from Excel, one row per municipio/comuna/corregimiento or per puesto de votación.
// A missing figure is NULL, never 0. Only new tables: lideres and puestos_votacion keep their schema; the puestos the
// team creates stay in puestos_votacion (fuente 'digitado campañas') after a rollback.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('electoral_campaign_references', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('electoral_campaign_id');
            $table->string('nombre', 120);
            $table->smallInteger('anio');
            $table->date('fecha')->nullable();
            $table->string('fuente', 300)->nullable();
            $table->boolean('es_principal')->default(false);
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestamps();

            $table->foreign('electoral_campaign_id')->references('id')->on('electoral_campaigns')->cascadeOnDelete();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('updated_by')->references('id')->on('users')->nullOnDelete();
        });
        DB::statement('CREATE UNIQUE INDEX electoral_campaign_references_name_unique ON electoral_campaign_references (electoral_campaign_id, lower(nombre))');
        DB::statement('CREATE UNIQUE INDEX electoral_campaign_references_principal_unique ON electoral_campaign_references (electoral_campaign_id) WHERE es_principal');

        Schema::create('electoral_campaign_reference_values', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('electoral_campaign_reference_id');
            $table->uuid('geographic_unit_id')->nullable();
            $table->uuid('puesto_votacion_id')->nullable();
            $table->integer('puestos')->nullable();
            $table->integer('mesas')->nullable();
            $table->integer('habilitados')->nullable();
            $table->integer('hombres')->nullable();
            $table->integer('mujeres')->nullable();
            $table->integer('votaron')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestamps();

            $table->foreign('electoral_campaign_reference_id', 'ec_reference_values_reference_fk')
                ->references('id')->on('electoral_campaign_references')->cascadeOnDelete();
            $table->foreign('geographic_unit_id')->references('id')->on('geographic_units')->restrictOnDelete();
            $table->foreign('puesto_votacion_id')->references('id')->on('puestos_votacion')->restrictOnDelete();
            $table->foreign('updated_by')->references('id')->on('users')->nullOnDelete();
            $table->index('puesto_votacion_id');
        });
        DB::statement('CREATE UNIQUE INDEX ec_reference_values_unit_unique ON electoral_campaign_reference_values (electoral_campaign_reference_id, geographic_unit_id) WHERE geographic_unit_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX ec_reference_values_puesto_unique ON electoral_campaign_reference_values (electoral_campaign_reference_id, puesto_votacion_id) WHERE puesto_votacion_id IS NOT NULL');

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE electoral_campaign_references ADD CONSTRAINT electoral_campaign_references_anio_check CHECK (anio BETWEEN 2000 AND 2040)');
            DB::statement('ALTER TABLE electoral_campaign_reference_values ADD CONSTRAINT ec_reference_values_target_check CHECK ((geographic_unit_id IS NULL) <> (puesto_votacion_id IS NULL))');
            DB::statement('ALTER TABLE electoral_campaign_reference_values ADD CONSTRAINT ec_reference_values_puestos_check CHECK (puesto_votacion_id IS NULL OR puestos IS NULL)');
            DB::statement('ALTER TABLE electoral_campaign_reference_values ADD CONSTRAINT ec_reference_values_values_check CHECK ('
                .'(puestos IS NULL OR puestos >= 0) AND (mesas IS NULL OR mesas >= 0) AND (habilitados IS NULL OR habilitados >= 0) '
                .'AND (hombres IS NULL OR hombres >= 0) AND (mujeres IS NULL OR mujeres >= 0) AND (votaron IS NULL OR votaron >= 0))');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('electoral_campaign_reference_values');
        Schema::dropIfExists('electoral_campaign_references');
    }
};
