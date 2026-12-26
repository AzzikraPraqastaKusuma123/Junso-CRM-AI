<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('affiliate_auto_chat_settings')) {
            Schema::create('affiliate_auto_chat_settings', function (Blueprint $table): void {
                $table->id();
                $table->string('channel_code', 32)->unique()->default('tiktok');

                // Data Penawaran Resmi (Input Admin/Owner terlebih dahulu)
                $table->string('brand_name', 120)->default('JUNSO STORE');
                $table->string('form_url', 300)->default('https://crm.junso.id/f/affiliate-junso');
                $table->string('whatsapp_contact', 60)->default('+62 851-2805-7003');
                $table->string('commission_summary', 255)->default('Komisi hingga 15% per produk melalui TikTok Shop');
                $table->string('sample_policy', 500)->default('Sampel gratis tersedia untuk kreator aktif yang mengisi formulir dan mengajukan lewat TikTok Shop.');
                $table->text('offer_highlights')->nullable();
                $table->string('default_product_id', 80)->nullable();
                $table->string('default_target_collaboration_id', 80)->nullable();
                $table->text('extra_instructions')->nullable();

                // Template Pesan Outreach
                $table->text('template_outreach')->nullable();
                $table->text('template_followup')->nullable();
                $table->text('template_sample_reminder')->nullable();
                $table->string('attach_card_type', 40)->default('none'); // none | product | target_collaboration
                $table->boolean('ai_personalize_outreach')->default(true);

                // Saklar dan Pagar Keamanan Auto-Chat & Auto-Reply AI
                $table->boolean('outreach_enabled')->default(false);
                $table->boolean('auto_reply_enabled')->default(false);
                $table->string('auto_reply_mode', 24)->default('semi_auto'); // semi_auto | full_auto
                $table->unsignedInteger('daily_outreach_limit')->default(30);
                $table->unsignedTinyInteger('max_initial_messages')->default(3);
                $table->unsignedTinyInteger('followup_delay_days')->default(3);
                $table->unsignedSmallInteger('human_pause_hours')->default(24);
                $table->string('active_hours_start', 5)->default('09:00');
                $table->string('active_hours_end', 5)->default('20:00');
                $table->json('allowed_topics_json')->nullable();
                $table->json('escalation_keywords_json')->nullable();

                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('affiliate_auto_chat_jobs')) {
            Schema::create('affiliate_auto_chat_jobs', function (Blueprint $table): void {
                $table->id();
                $table->string('batch_code', 40)->index();
                $table->string('scenario', 32)->default('outreach')->index(); // outreach | followup | sample_reminder
                $table->string('creator_username', 120)->index();
                $table->string('creator_open_id', 120)->nullable();
                $table->string('conversation_id', 120)->nullable()->index();
                $table->text('message_text');
                $table->string('card_type', 40)->nullable(); // PRODUCT_CARD | TARGET_COLLABORATION_CARD
                $table->string('card_ref_id', 100)->nullable();
                $table->string('status', 24)->default('queued')->index(); // queued | sent | replied | skipped_limit | cancelled | failed
                $table->timestamp('scheduled_for')->nullable()->index();
                $table->timestamp('sent_at')->nullable()->index();
                $table->string('sent_message_id', 120)->nullable();
                $table->string('error_message', 500)->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('affiliate_inbox_ai_states')) {
            Schema::create('affiliate_inbox_ai_states', function (Blueprint $table): void {
                $table->id();
                $table->string('conversation_id', 120)->unique();
                $table->string('creator_username', 120)->index();
                $table->string('creator_im_id', 120)->nullable();
                $table->string('last_creator_message_id', 120)->nullable();
                $table->text('last_creator_message_text')->nullable();
                $table->timestamp('last_creator_message_at')->nullable();
                $table->string('ai_status', 24)->default('idle')->index(); // idle | draft_ready | auto_replied | needs_admin | paused_human
                $table->text('draft_reply')->nullable();
                $table->string('draft_card_type', 40)->nullable();
                $table->string('draft_card_ref_id', 100)->nullable();
                $table->string('draft_reason', 300)->nullable();
                $table->string('escalation_reason', 300)->nullable();
                $table->timestamp('paused_until')->nullable()->index();
                $table->timestamp('last_ai_replied_at')->nullable();
                $table->string('last_ai_message_id', 120)->nullable();
                $table->unsignedTinyInteger('initial_messages_sent')->default(0);
                $table->boolean('creator_has_replied')->default(false);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('affiliate_inbox_ai_states');
        Schema::dropIfExists('affiliate_auto_chat_jobs');
        Schema::dropIfExists('affiliate_auto_chat_settings');
    }
};
