<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_payment_settings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->unique()->constrained();
            $table->string('grant_mode')->default('disabled');
            $table->unsignedBigInteger('monthly_fee_minor')->nullable();
            $table->dateTime('grant_expires_at')->nullable();
            $table->boolean('enabled')->default(false);
            $table->string('provider')->nullable();
            $table->string('mode')->default('in_person');
            $table->unsignedBigInteger('deposit')->nullable();
            $table->unsignedSmallInteger('payment_minutes')->default(15);
            $table->timestamps();
        });
        Schema::create('booking_service_payment_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained();
            $table->foreignId('service_id')->unique()->constrained();
            $table->string('mode');
            $table->unsignedBigInteger('deposit')->nullable();
            $table->timestamps();
        });
        Schema::create('booking_payment_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained();
            $table->foreignId('booking_request_id')->nullable()->constrained();
            $table->foreignId('appointment_id')->nullable()->constrained();
            $table->uuid('reference')->unique();
            $table->string('request_key', 64)->nullable();
            $table->string('provider')->nullable();
            $table->string('status')->default('pending');
            $table->char('currency', 3);
            $table->unsignedBigInteger('total_minor');
            $table->unsignedBigInteger('due_minor');
            $table->json('policy');
            $table->dateTime('expires_at')->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'request_key'], 'recaudo_request_unique');
        });
        Schema::create('booking_payment_holds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained();
            $table->foreignId('booking_payment_order_id')->unique()->constrained();
            $table->foreignId('professional_id')->constrained();
            $table->foreignId('resource_id')->nullable()->constrained();
            $table->dateTime('occupied_from');
            $table->dateTime('occupied_until');
            $table->dateTime('expires_at');
            $table->string('status')->default('active');
            $table->json('booking');
            $table->timestamps();
            $table->index(['business_id', 'professional_id', 'status', 'expires_at'], 'recaudo_hold_prof');
            $table->index(['business_id', 'resource_id', 'status', 'expires_at'], 'recaudo_hold_res');
        });
        Schema::create('booking_payment_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained();
            $table->foreignId('booking_payment_order_id')->constrained();
            $table->foreignId('recorded_by')->nullable()->constrained('users');
            $table->string('external_reference', 100);
            $table->string('kind');
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->timestamps();
            $table->unique(['business_id', 'external_reference'], 'recaudo_movement_unique');
        });
        Schema::table('appointments', function (Blueprint $table): void {
            $table->unsignedBigInteger('agreed_price_minor')->nullable();
            $table->char('agreed_currency', 3)->nullable();
        });
        Schema::table('plans', fn (Blueprint $table) => $table->boolean('includes_booking_payments')->default(false));
    }

    public function down(): void
    {
        Schema::table('plans', fn (Blueprint $table) => $table->dropColumn('includes_booking_payments'));
        Schema::table('appointments', fn (Blueprint $table) => $table->dropColumn(['agreed_price_minor', 'agreed_currency']));
        Schema::dropIfExists('booking_payment_movements');
        Schema::dropIfExists('booking_payment_holds');
        Schema::dropIfExists('booking_payment_orders');
        Schema::dropIfExists('booking_service_payment_rules');
        Schema::dropIfExists('booking_payment_settings');
    }
};
