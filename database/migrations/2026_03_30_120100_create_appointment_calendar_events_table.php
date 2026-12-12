<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('appointment_calendar_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('appointment_id')->constrained('appointments')->cascadeOnDelete();
            $table->foreignId('staff_id')->constrained('staff')->cascadeOnDelete();
            $table->string('provider', 32)->default('google');
            $table->string('external_event_id');
            $table->string('external_calendar_id')->default('primary');
            $table->string('sync_status', 32)->default('synced');
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->unique(['appointment_id', 'provider']);
            $table->index(['staff_id', 'provider']);
            $table->index('external_event_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appointment_calendar_events');
    }
};
