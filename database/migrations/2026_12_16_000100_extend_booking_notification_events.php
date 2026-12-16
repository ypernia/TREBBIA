<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('booking_notifications', function (Blueprint $table): void {
            $table->unsignedBigInteger('booking_request_id')->nullable()->change();
            $table->foreignId('appointment_id')->nullable()->constrained()->nullOnDelete();
            $table->string('event_key', 100)->nullable();
            $table->unique(['user_id', 'event_key'], 'booking_notice_user_event_unique');
            $table->index('booking_request_id', 'booking_notice_request_idx');
        });
        Schema::table('booking_notifications', function (Blueprint $table): void {
            $table->dropUnique('booking_notice_request_user_unique');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Rolling back would discard notifications for appointments and repeated events.');
    }
};
