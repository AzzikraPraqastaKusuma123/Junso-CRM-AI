<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('web_chat_sessions')) {
            Schema::create('web_chat_sessions', function (Blueprint $table): void {
                $table->id();
                $table->string('session_token', 64)->unique();
                $table->string('visitor_name', 120)->nullable();
                $table->string('visitor_phone', 40)->nullable();
                $table->string('visitor_email', 160)->nullable();
                $table->unsignedBigInteger('junso_user_id')->nullable()->index();
                $table->foreignId('crm_customer_id')->nullable()->constrained('crm_customers')->nullOnDelete();
                $table->string('mode', 16)->default('bot')->index(); // bot | admin | closed
                $table->boolean('needs_admin')->default(false)->index();
                $table->string('handoff_reason', 255)->nullable();
                $table->string('page_url', 500)->nullable();
                $table->foreignId('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->unsignedSmallInteger('unread_for_admin')->default(0);
                $table->string('last_message_preview', 255)->nullable();
                $table->timestamp('last_message_at')->nullable()->index();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('web_chat_messages')) {
            Schema::create('web_chat_messages', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('web_chat_session_id')->constrained('web_chat_sessions')->cascadeOnDelete();
                $table->string('sender_type', 16)->index(); // visitor | bot | admin | system
                $table->foreignId('sender_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('sender_name', 120)->nullable();
                $table->text('body');
                $table->json('meta')->nullable();
                $table->timestamps();

                $table->index(['web_chat_session_id', 'id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('web_chat_messages');
        Schema::dropIfExists('web_chat_sessions');
    }
};
