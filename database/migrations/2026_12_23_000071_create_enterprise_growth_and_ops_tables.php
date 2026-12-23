<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('return_inspections')) {
            Schema::create('return_inspections', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('qc_complaint_id')->nullable()->constrained('qc_complaints')->nullOnDelete();
                $table->foreignId('omnichannel_order_id')->nullable()->constrained('omnichannel_orders')->nullOnDelete();
                $table->string('channel_code', 32)->default('tiktok')->index();
                $table->string('external_return_id', 120)->nullable()->unique();
                $table->string('order_number', 100)->index();
                $table->foreignId('master_sku_id')->nullable()->constrained('master_skus')->nullOnDelete();
                $table->string('sku', 80)->nullable()->index();
                $table->string('product_name', 200);
                $table->unsignedInteger('qty')->default(1);
                $table->string('condition', 24)->default('pending')->index(); // pending | good | damaged | expired
                $table->string('disposition', 24)->default('pending')->index(); // pending | restocked | write_off
                $table->unsignedBigInteger('unit_cost_hpp')->default(0);
                $table->unsignedBigInteger('loss_amount')->default(0);
                $table->text('notes')->nullable();
                $table->foreignId('inspected_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('inspected_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('sales_targets')) {
            Schema::create('sales_targets', function (Blueprint $table): void {
                $table->id();
                $table->string('period_month', 7)->index(); // YYYY-MM
                $table->string('scope_type', 24)->default('channel'); // channel | host | staff
                $table->string('scope_key', 100);
                $table->string('scope_label', 120);
                $table->unsignedInteger('target_units')->default(0);
                $table->unsignedBigInteger('target_gmv')->default(0);
                $table->unsignedInteger('commission_rate_bps')->default(0); // 100 = 1%
                $table->unsignedInteger('bonus_per_unit')->default(0);
                $table->unsignedSmallInteger('min_achievement_pct')->default(80);
                $table->text('notes')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->unique(['period_month', 'scope_type', 'scope_key'], 'sales_targets_period_scope_unique');
            });
        }

        if (! Schema::hasTable('retention_campaigns')) {
            Schema::create('retention_campaigns', function (Blueprint $table): void {
                $table->id();
                $table->string('name', 120);
                $table->string('trigger_type', 32)->index(); // repurchase_30d | at_risk_45d | vip_reward | abandoned_unpaid
                $table->unsignedSmallInteger('min_days_since_order')->default(30);
                $table->unsignedSmallInteger('max_days_since_order')->nullable();
                $table->string('voucher_code', 60)->nullable();
                $table->string('discount_label', 80)->nullable();
                $table->text('message_template');
                $table->string('channel', 24)->default('wa_private'); // wa_private | log_only
                $table->boolean('is_active')->default(true)->index();
                $table->unsignedInteger('sent_count')->default(0);
                $table->timestamp('last_run_at')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('retention_logs')) {
            Schema::create('retention_logs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('retention_campaign_id')->constrained('retention_campaigns')->cascadeOnDelete();
                $table->foreignId('crm_customer_id')->nullable()->constrained('crm_customers')->nullOnDelete();
                $table->foreignId('omnichannel_order_id')->nullable()->constrained('omnichannel_orders')->nullOnDelete();
                $table->string('phone', 40)->nullable()->index();
                $table->string('voucher_code', 60)->nullable();
                $table->text('message_body');
                $table->string('status', 24)->default('queued')->index(); // sent | queued | failed | skipped
                $table->string('error_message', 255)->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('loyalty_claims')) {
            Schema::create('loyalty_claims', function (Blueprint $table): void {
                $table->id();
                $table->string('claim_code', 40)->unique();
                $table->foreignId('omnichannel_order_id')->nullable()->unique()->constrained('omnichannel_orders')->nullOnDelete();
                $table->string('order_number', 100)->index();
                $table->string('channel_code', 32)->index();
                $table->foreignId('crm_customer_id')->nullable()->constrained('crm_customers')->nullOnDelete();
                $table->string('buyer_name', 120);
                $table->string('phone_normalized', 32)->index();
                $table->string('email', 160)->nullable();
                $table->unsignedInteger('points_awarded')->default(0);
                $table->string('voucher_code', 60);
                $table->string('status', 24)->default('approved')->index(); // approved | pending | rejected
                $table->timestamp('claimed_at');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('ad_spend_records')) {
            Schema::create('ad_spend_records', function (Blueprint $table): void {
                $table->id();
                $table->string('platform', 32)->index(); // tiktok_ads | meta_ads | shopee_ads
                $table->string('campaign_id', 100);
                $table->string('campaign_name', 200);
                $table->date('stat_date')->index();
                $table->unsignedBigInteger('spend')->default(0);
                $table->unsignedBigInteger('impressions')->default(0);
                $table->unsignedBigInteger('clicks')->default(0);
                $table->unsignedInteger('conversions')->default(0);
                $table->unsignedBigInteger('attributed_gmv')->default(0);
                $table->decimal('roas', 8, 2)->default(0);
                $table->json('raw_payload')->nullable();
                $table->timestamps();
                $table->unique(['platform', 'campaign_id', 'stat_date'], 'ad_spend_platform_campaign_date_unique');
            });
        }

        if (! Schema::hasTable('accurate_sync_records')) {
            Schema::create('accurate_sync_records', function (Blueprint $table): void {
                $table->id();
                $table->string('direction', 32)->index(); // push_invoice | pull_cashbank | pull_items
                $table->string('reference_key', 120)->index();
                $table->string('accurate_id', 100)->nullable();
                $table->string('summary_text', 255);
                $table->bigInteger('amount')->default(0);
                $table->string('status', 24)->default('success')->index(); // success | failed
                $table->text('error_message')->nullable();
                $table->json('raw_payload')->nullable();
                $table->foreignId('synced_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('synced_at');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('accurate_sync_records');
        Schema::dropIfExists('ad_spend_records');
        Schema::dropIfExists('loyalty_claims');
        Schema::dropIfExists('retention_logs');
        Schema::dropIfExists('retention_campaigns');
        Schema::dropIfExists('sales_targets');
        Schema::dropIfExists('return_inspections');
    }
};
