<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// The parties of a campaign (coalitions). electoral_campaigns.political_organization_id stays as the principal one
// (orden 0), which the goal suggestions use. Existing campaigns get their current party copied here.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('electoral_campaign_organizations', function (Blueprint $table) {
            $table->uuid('electoral_campaign_id');
            $table->uuid('political_organization_id');
            $table->smallInteger('orden');
            $table->timestamps();

            $table->primary(['electoral_campaign_id', 'political_organization_id']);
            $table->foreign('electoral_campaign_id')->references('id')->on('electoral_campaigns')->cascadeOnDelete();
            $table->foreign('political_organization_id')->references('id')->on('political_organizations')->cascadeOnDelete();
            $table->index('political_organization_id');
        });

        DB::statement('INSERT INTO electoral_campaign_organizations (electoral_campaign_id, political_organization_id, orden, created_at, updated_at)
            SELECT id, political_organization_id, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP FROM electoral_campaigns WHERE political_organization_id IS NOT NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('electoral_campaign_organizations');
    }
};
