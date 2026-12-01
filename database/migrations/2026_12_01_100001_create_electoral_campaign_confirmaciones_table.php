<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Who the operators confirmed by phone for one electoral campaign (docs/campanas-electorales.md, ADR-F7). A row exists
// only once someone touched it: no row = not confirmed and no description. version grows on every real change and is
// what the screen sends back to detect that another operator changed the row meanwhile (409).
// electoral_campaign_id and not campaign_id: in this repo campaign_id is the grupo político.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('electoral_campaign_confirmaciones', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('electoral_campaign_id');
            $table->uuid('lider_id');
            $table->boolean('confirmado')->default(false);
            $table->string('descripcion', 280)->nullable();
            $table->uuid('confirmado_por')->nullable();
            $table->timestampTz('confirmado_at')->nullable();
            $table->unsignedInteger('version')->default(0);
            $table->uuid('updated_by')->nullable();
            $table->timestamps();

            $table->unique(['electoral_campaign_id', 'lider_id']);
            $table->index(['electoral_campaign_id', 'confirmado_at']);
            $table->index('lider_id');
            $table->foreign('electoral_campaign_id')->references('id')->on('electoral_campaigns')->cascadeOnDelete();
            $table->foreign('lider_id')->references('id')->on('lideres')->cascadeOnDelete();
            $table->foreign('confirmado_por')->references('id')->on('users')->nullOnDelete();
            $table->foreign('updated_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('electoral_campaign_confirmaciones');
    }
};
