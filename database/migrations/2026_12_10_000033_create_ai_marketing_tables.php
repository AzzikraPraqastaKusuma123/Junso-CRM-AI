<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tim AI Marketing: pekerjaan, hasil tiap agent, dan data klaim resmi produk.
 * Satu pekerjaan berjalan Raka, Cleo, Nara, Tara, Ari, lalu diputuskan manusia.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_marketing_jobs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('master_sku_id')->nullable()->constrained('master_skus')->nullOnDelete();
            $table->json('brief');
            $table->string('target_agent', 10);
            $table->string('status', 24)->index();
            $table->string('next_agent', 10)->nullable();
            $table->unsignedTinyInteger('revision_count')->default(0);
            $table->unsignedTinyInteger('human_revisions')->default(0);
            $table->unsignedSmallInteger('ai_calls')->default(0);
            $table->unsignedInteger('total_tokens')->default(0);
            $table->text('status_message')->nullable();
            $table->json('flags')->nullable();
            $table->json('decisions')->nullable();
            $table->string('decision', 12)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('daily_task_id')->nullable()->constrained('daily_tasks')->nullOnDelete();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_marketing_steps', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ai_marketing_job_id')->constrained('ai_marketing_jobs')->cascadeOnDelete();
            $table->string('agent', 10);
            $table->unsignedTinyInteger('round')->default(0);
            $table->unsignedTinyInteger('attempt')->default(1);
            $table->string('status', 12);
            $table->boolean('passed')->nullable();
            $table->unsignedTinyInteger('score')->nullable();
            $table->json('output')->nullable();
            $table->json('sources')->nullable();
            $table->text('feedback')->nullable();
            $table->string('model', 80)->nullable();
            $table->unsignedInteger('tokens')->default(0);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['ai_marketing_job_id', 'agent']);
        });

        Schema::create('ai_product_facts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('master_sku_id')->unique()->constrained('master_skus')->cascadeOnDelete();
            $table->string('bpom_number', 60)->nullable();
            $table->text('ingredients')->nullable();
            $table->json('official_claims')->nullable();
            $table->json('forbidden_claims')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_product_facts');
        Schema::dropIfExists('ai_marketing_steps');
        Schema::dropIfExists('ai_marketing_jobs');
    }
};
