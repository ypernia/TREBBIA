<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinical_charts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->foreignId('client_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('number');
            $table->timestamps();
            $table->unique(['business_id', 'client_id']);
            $table->unique(['business_id', 'number']);
        });

        Schema::create('clinical_chart_professional', function (Blueprint $table) {
            $table->foreignId('clinical_chart_id')->constrained()->restrictOnDelete();
            $table->foreignId('professional_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->primary(['clinical_chart_id', 'professional_id', 'user_id'], 'clinical_chart_grant_pk');
        });

        Schema::create('clinical_treatments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clinical_chart_id')->constrained()->restrictOnDelete();
            $table->foreignId('professional_id')->constrained()->restrictOnDelete();
            $table->string('name', 140);
            $table->string('specialty', 100);
            $table->date('started_on');
            $table->unsignedSmallInteger('planned_sessions')->nullable();
            $table->string('status')->default('active');
            $table->date('closed_on')->nullable();
            $table->text('closure_reason')->nullable();
            $table->timestamps();
        });

        Schema::create('clinical_template_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->string('kind');
            $table->unsignedInteger('version');
            $table->json('schema');
            $table->timestamp('published_at');
            $table->unique(['business_id', 'kind', 'version']);
        });

        Schema::table('clinical_records', function (Blueprint $table) {
            $table->foreignId('clinical_chart_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('clinical_treatment_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('author_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('original_record_id')->nullable()->constrained('clinical_records')->restrictOnDelete();
            $table->string('kind')->nullable();
            $table->timestamp('finalized_at')->nullable();
            $table->foreignId('clinical_template_version_id')->nullable()->constrained()->restrictOnDelete();
            $table->json('template_schema')->nullable();
            $table->json('template_answers')->nullable();
        });

        Schema::create('clinical_audit_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('clinical_chart_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('clinical_record_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('action', 40);
            $table->json('context')->nullable();
            $table->timestamp('created_at');
        });

    }

    public function down(): void
    {
        throw new LogicException('La reversión requiere restaurar un respaldo para conservar la historia clínica.');
    }
};
