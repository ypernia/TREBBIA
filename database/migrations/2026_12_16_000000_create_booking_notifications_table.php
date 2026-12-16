<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_notifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('booking_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('professional_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 24);
            $table->dateTime('proposed_at');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->unique(['booking_request_id', 'user_id'], 'booking_notice_request_user_unique');
            $table->index(['business_id', 'user_id', 'read_at'], 'booking_notice_inbox_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_notifications');
    }
};
