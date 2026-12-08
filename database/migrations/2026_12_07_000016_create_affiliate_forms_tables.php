<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('affiliate_forms', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 80)->unique();
            $table->string('title', 180);
            $table->text('description')->nullable();
            $table->text('thank_you_message')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('require_access_code')->default(false);
            $table->string('access_code', 64)->nullable();
            $table->json('fields');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('affiliate_submissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('affiliate_form_id')->constrained('affiliate_forms')->cascadeOnDelete();
            $table->string('full_name', 150);
            $table->unsignedSmallInteger('age')->nullable();
            $table->string('whatsapp', 40)->nullable();
            $table->string('whatsapp_normalized', 32)->nullable()->index();
            $table->string('tiktok_username', 100)->nullable();
            $table->string('shopee_username', 100)->nullable();
            $table->boolean('consent_agreed')->default(false);
            $table->json('answers')->nullable();
            $table->string('status', 24)->default('baru')->index();
            $table->text('internal_notes')->nullable();
            $table->string('submitted_ip', 45)->nullable();
            $table->timestamp('submitted_at')->useCurrent();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['affiliate_form_id', 'submitted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('affiliate_submissions');
        Schema::dropIfExists('affiliate_forms');
    }
};
