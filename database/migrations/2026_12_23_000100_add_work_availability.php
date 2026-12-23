<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_breaks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('professional_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('weekday');
            $table->time('starts_at');
            $table->time('ends_at');
            $table->string('label', 80);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['business_id', 'weekday', 'is_active']);
        });
        Schema::table('services', function (Blueprint $table) {
            $table->unsignedSmallInteger('preparation_before')->default(0);
            $table->unsignedSmallInteger('preparation_after')->default(0);
        });
        Schema::table('appointments', function (Blueprint $table) {
            $table->dateTime('occupied_from')->nullable();
            $table->dateTime('occupied_until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('appointments', fn (Blueprint $table) => $table->dropColumn(['occupied_from', 'occupied_until']));
        Schema::table('services', fn (Blueprint $table) => $table->dropColumn(['preparation_before', 'preparation_after']));
        Schema::dropIfExists('work_breaks');
    }
};
