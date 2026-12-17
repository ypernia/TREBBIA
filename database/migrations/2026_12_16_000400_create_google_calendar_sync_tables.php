<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('google_calendar_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('professional_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('calendar_id');
            $table->text('refresh_token')->nullable();
            $table->text('access_token')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->unsignedSmallInteger('reminder_minutes')->nullable()->default(15);
            $table->string('status')->default('connected');
            $table->timestamps();
            $table->unique(['business_id', 'professional_id', 'user_id'], 'gcal_connection_owner_unique');
        });

        Schema::create('google_calendar_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('connection_id')->constrained('google_calendar_connections')->cascadeOnDelete();
            $table->foreignId('appointment_id')->constrained()->cascadeOnDelete();
            $table->string('event_id', 40);
            $table->unsignedBigInteger('revision')->default(1);
            $table->string('action');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('available_at')->nullable()->index();
            $table->string('last_error')->nullable();
            $table->unique(['connection_id', 'appointment_id'], 'gcal_event_appointment_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('google_calendar_events');
        Schema::dropIfExists('google_calendar_connections');
    }
};
