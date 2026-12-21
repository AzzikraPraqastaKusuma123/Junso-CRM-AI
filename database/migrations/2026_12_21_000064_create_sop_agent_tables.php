<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tabel untuk SOP Zikra: Analisis Marketplace, Operasional dan Affiliate,
 * Asisten Konten, serta QC Pesanan dan Komplain. Semuanya tabel baru.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Data Seller Center per produk dan periode. Kolom kosong = belum tersedia, bukan nol.
        Schema::create('marketplace_product_stats', function (Blueprint $table): void {
            $table->id();
            $table->string('channel_code', 24)->index();
            $table->foreignId('master_sku_id')->nullable()->constrained('master_skus')->nullOnDelete();
            $table->string('product_ref', 120);
            $table->string('product_name', 200);
            $table->date('period_start');
            $table->date('period_end');
            $table->unsignedBigInteger('impressions')->nullable();
            $table->unsignedBigInteger('clicks')->nullable();
            $table->unsignedInteger('orders_paid')->nullable();
            $table->unsignedInteger('orders_completed')->nullable();
            $table->unsignedInteger('units_sold')->nullable();
            $table->unsignedBigInteger('gmv')->nullable();
            $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['channel_code', 'product_ref', 'period_start', 'period_end'], 'mps_unique_period');
            $table->index(['period_start', 'period_end']);
        });

        // Kontak kreator affiliate. Satu akun hanya dihitung sekali sebagai kontak pertama.
        Schema::create('affiliate_contacts', function (Blueprint $table): void {
            $table->id();
            $table->string('handle', 100);
            $table->string('handle_key', 100)->unique();
            $table->string('platform', 24)->default('tiktok');
            $table->string('contact_channel', 24)->default('dm');
            $table->string('whatsapp_normalized', 32)->nullable()->index();
            $table->foreignId('pic_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('first_contacted_at')->index();
            $table->timestamp('responded_at')->nullable()->index();
            $table->timestamp('form_submitted_at')->nullable()->index();
            $table->foreignId('affiliate_submission_id')->nullable()->constrained('affiliate_submissions')->nullOnDelete();
            $table->date('next_follow_up_on')->nullable()->index();
            $table->string('outcome', 24)->default('proses');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('affiliate_contact_followups', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('affiliate_contact_id')->constrained('affiliate_contacts')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 300)->nullable();
            $table->timestamp('followed_up_at')->index();
            $table->timestamps();
        });

        // Paket yang diperiksa QC sebelum diserahkan ke kurir. Tanpa data pribadi pembeli.
        Schema::create('qc_packages', function (Blueprint $table): void {
            $table->id();
            $table->string('internal_code', 32)->unique();
            $table->string('source', 24)->default('tiktok_live')->index();
            $table->foreignId('live_session_id')->nullable()->constrained('live_sessions')->nullOnDelete();
            $table->foreignId('omnichannel_order_id')->nullable()->constrained('omnichannel_orders')->nullOnDelete();
            $table->string('order_ref', 64)->nullable();
            $table->string('awb_expected', 64)->nullable();
            $table->string('awb_scanned', 64)->nullable();
            $table->timestamp('entered_at');
            $table->timestamp('ship_deadline_at')->nullable();
            $table->timestamp('courier_cutoff_at')->nullable()->index();
            $table->json('items');
            $table->foreignId('packer_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('checker_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('proof_path', 255)->nullable();
            $table->string('physical_check', 12)->default('belum');
            $table->string('status', 20)->default('baru')->index();
            $table->string('hold_reason', 300)->nullable();
            $table->timestamp('packing_started_at')->nullable();
            $table->timestamp('packed_at')->nullable();
            $table->timestamp('passed_at')->nullable();
            $table->foreignId('passed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('label_printed_at')->nullable();
            $table->timestamp('handover_at')->nullable();
            $table->timestamp('handover_scan_at')->nullable();
            $table->foreignId('handover_by')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_dummy')->default(false)->index();
            $table->string('dummy_scenario', 32)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('qc_package_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('qc_package_id')->constrained('qc_packages')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 32);
            $table->string('note', 300)->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        // Komplain dicatat per SKU dan batch. Jangan isi nama atau nomor pembeli.
        Schema::create('qc_complaints', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('qc_package_id')->nullable()->constrained('qc_packages')->nullOnDelete();
            $table->string('sku', 80)->index();
            $table->string('product_name', 200)->nullable();
            $table->string('batch_code', 80)->nullable()->index();
            $table->string('channel', 24)->default('tiktok');
            $table->string('category', 24)->default('lainnya');
            $table->string('description', 1000);
            $table->date('reported_on')->index();
            $table->string('status', 16)->default('baru')->index();
            $table->foreignId('pic_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('follow_up', 500)->nullable();
            $table->boolean('is_dummy')->default(false)->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Draf brief, ide, dan rundown dari Asisten Konten.
        Schema::create('content_briefs', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 12)->index();
            $table->string('title', 200);
            $table->string('platform', 24)->default('tiktok');
            $table->boolean('is_wave')->default(false);
            $table->json('products')->nullable();
            $table->string('topic', 500)->nullable();
            $table->longText('body');
            $table->string('status', 16)->default('draf')->index();
            $table->timestamp('scheduled_at')->nullable();
            $table->string('posted_url', 500)->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->string('ai_engine', 16)->default('template');
            $table->foreignId('pic_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_briefs');
        Schema::dropIfExists('qc_complaints');
        Schema::dropIfExists('qc_package_logs');
        Schema::dropIfExists('qc_packages');
        Schema::dropIfExists('affiliate_contact_followups');
        Schema::dropIfExists('affiliate_contacts');
        Schema::dropIfExists('marketplace_product_stats');
    }
};
