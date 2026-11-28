<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A compromiso of an acta may belong to its own municipio (a meeting of several municipios, each with its
// compromisos). Nullable: the compromisos already saved keep none and are followed by the event's (or the
// organization's) municipio, as until now. Additive; no agent_ro view reads event_compromisos.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_compromisos', function (Blueprint $table) {
            $table->uuid('geographic_unit_id')->nullable();
            $table->foreign('geographic_unit_id')->references('id')->on('geographic_units')->nullOnDelete();
            $table->index('geographic_unit_id');
        });
    }

    public function down(): void
    {
        Schema::table('event_compromisos', function (Blueprint $table) {
            $table->dropForeign(['geographic_unit_id']);
            $table->dropIndex(['geographic_unit_id']);
            $table->dropColumn('geographic_unit_id');
        });
    }
};
