<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('wa_group_sessions')) {
            Schema::create('wa_group_sessions', function (Blueprint $table): void {
                $table->id();
                $table->string('provider', 16)->default('fonnte'); // fonnte | wablas
                $table->string('group_jid', 120)->unique(); // ID grup, mis. 1203...@g.us
                $table->string('group_name', 160)->nullable();
                $table->string('mode', 16)->default('bot')->index(); // bot | admin | off
                $table->boolean('is_allowed')->default(true)->index(); // grup ini boleh dijawab bot
                $table->foreignId('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->unsignedSmallInteger('unread_for_admin')->default(0);
                $table->string('last_message_preview', 255)->nullable();
                $table->timestamp('last_message_at')->nullable()->index();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('wa_group_messages')) {
            Schema::create('wa_group_messages', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('wa_group_session_id')->constrained('wa_group_sessions')->cascadeOnDelete();
                $table->string('sender_type', 16)->index(); // member | bot | admin | system
                $table->foreignId('sender_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('sender_name', 120)->nullable();
                $table->string('sender_phone', 40)->nullable();
                $table->text('body');
                $table->json('meta')->nullable();
                $table->timestamps();

                $table->index(['wa_group_session_id', 'id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_group_messages');
        Schema::dropIfExists('wa_group_sessions');
    }
};
