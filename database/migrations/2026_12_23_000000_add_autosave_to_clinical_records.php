<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clinical_records', function (Blueprint $table) {
            $table->unsignedInteger('draft_revision')->default(0);
            $table->uuid('draft_key')->nullable();
            $table->unique(['business_id', 'draft_key'], 'clinical_draft_key_unique');
        });
    }

    public function down(): void
    {
        Schema::table('clinical_records', function (Blueprint $table) {
            $table->dropUnique('clinical_draft_key_unique');
            $table->dropColumn(['draft_revision', 'draft_key']);
        });
    }
};
