<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('affiliate_tracking_links', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 40)->unique();
            $table->foreignId('affiliate_submission_id')
                ->nullable()
                ->constrained('affiliate_submissions')
                ->nullOnDelete();
            $table->foreignId('master_sku_id')
                ->nullable()
                ->constrained('master_skus')
                ->nullOnDelete();
            $table->string('creator_username', 80)->nullable()->index();
            $table->string('title', 160);
            $table->string('channel', 32)->default('tiktok')->index();
            $table->string('destination_url', 1000);
            $table->string('tiktok_share_link', 1000)->nullable();
            $table->string('tiktok_material_id', 120)->nullable();
            $table->string('tiktok_link_status', 32)->nullable();
            $table->string('tiktok_link_note', 255)->nullable();
            $table->string('utm_source', 60)->default('affiliate');
            $table->string('utm_medium', 60)->default('social');
            $table->string('utm_campaign', 100)->nullable();
            $table->unsignedBigInteger('clicks_total')->default(0);
            $table->unsignedBigInteger('unique_clicks')->default(0);
            $table->timestamp('last_clicked_at')->nullable()->index();
            $table->boolean('is_active')->default(true)->index();
            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('affiliate_link_clicks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('affiliate_tracking_link_id')
                ->constrained('affiliate_tracking_links')
                ->cascadeOnDelete();
            $table->string('ip_hash', 64)->index();
            $table->string('referer', 500)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->string('device_type', 20)->default('mobile');
            $table->timestamp('clicked_at')->useCurrent()->index();

            $table->index(['affiliate_tracking_link_id', 'ip_hash'], 'aff_link_clicks_unique_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('affiliate_link_clicks');
        Schema::dropIfExists('affiliate_tracking_links');
    }
};
