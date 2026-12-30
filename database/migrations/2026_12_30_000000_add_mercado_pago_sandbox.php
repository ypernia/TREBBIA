<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mercado_pago_test_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->unique()->constrained();
            $table->string('seller_id', 32)->unique();
            $table->text('access_token');
            $table->dateTime('expires_at');
            $table->timestamps();
        });
        Schema::table('booking_payment_orders', function (Blueprint $table): void {
            $table->foreignId('mercado_pago_test_account_id')->nullable()->constrained();
            $table->string('external_checkout_id')->nullable();
            $table->text('external_checkout_url')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('booking_payment_orders', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('mercado_pago_test_account_id');
            $table->dropColumn(['external_checkout_id', 'external_checkout_url']);
        });
        Schema::dropIfExists('mercado_pago_test_accounts');
    }
};
