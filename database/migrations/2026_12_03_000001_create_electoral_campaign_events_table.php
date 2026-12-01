<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The electoral campaigns an event is for (docs/campanas-electorales.md, fase D). Optional: an event may have none or
// several, always of its own grupo político (checked by the server). Additive; the events table is not touched.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('electoral_campaign_events', function (Blueprint $table) {
            $table->uuid('electoral_campaign_id');
            $table->uuid('event_id');
            $table->uuid('created_by')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->primary(['electoral_campaign_id', 'event_id']);
            $table->foreign('electoral_campaign_id')->references('id')->on('electoral_campaigns')->cascadeOnDelete();
            $table->foreign('event_id')->references('id')->on('events')->cascadeOnDelete();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
            $table->index('event_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('electoral_campaign_events');
    }
};
