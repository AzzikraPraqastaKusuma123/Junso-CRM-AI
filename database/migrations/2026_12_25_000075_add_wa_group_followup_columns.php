<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bot grup WA: tidak ada pertanyaan yang hilang.
 * - Antrean pertanyaan yang kena jeda balasan.
 * - Daftar "Butuh Admin" dengan status dan pengingat bertingkat.
 * - Jenis lampiran seperti foto dan voice note.
 * - Mode Admin yang kembali otomatis ke mode bot.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('wa_group_messages')) {
            Schema::table('wa_group_messages', function (Blueprint $table): void {
                if (! Schema::hasColumn('wa_group_messages', 'needs_admin_status')) {
                    $table->string('needs_admin_status', 16)->nullable()->index(); // open | handled
                    $table->string('needs_admin_reason', 24)->nullable(); // bot_asked | media | queue_expired | hourly_limit | daily_limit
                    $table->timestamp('needs_admin_at')->nullable();
                    $table->unsignedTinyInteger('needs_admin_reminded')->default(0);
                    $table->foreignId('handled_by')->nullable()->constrained('users')->nullOnDelete();
                    $table->timestamp('handled_at')->nullable();
                }
                if (! Schema::hasColumn('wa_group_messages', 'reply_due_at')) {
                    $table->timestamp('reply_due_at')->nullable()->index(); // antrean jawaban bot
                }
                if (! Schema::hasColumn('wa_group_messages', 'media_type')) {
                    $table->string('media_type', 16)->nullable(); // image | audio | video | document | sticker
                }
            });
        }

        if (Schema::hasTable('wa_group_sessions')) {
            Schema::table('wa_group_sessions', function (Blueprint $table): void {
                if (! Schema::hasColumn('wa_group_sessions', 'auto_admin')) {
                    $table->boolean('auto_admin')->default(false); // mode Admin karena Admin membalas, bukan dipilih manual
                    $table->timestamp('admin_replied_at')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('wa_group_messages') && Schema::hasColumn('wa_group_messages', 'needs_admin_status')) {
            Schema::table('wa_group_messages', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('handled_by');
                $table->dropIndex(['needs_admin_status']);
                $table->dropIndex(['reply_due_at']);
                $table->dropColumn(['needs_admin_status', 'needs_admin_reason', 'needs_admin_at', 'needs_admin_reminded', 'handled_at', 'reply_due_at', 'media_type']);
            });
        }
        if (Schema::hasTable('wa_group_sessions') && Schema::hasColumn('wa_group_sessions', 'auto_admin')) {
            Schema::table('wa_group_sessions', function (Blueprint $table): void {
                $table->dropColumn(['auto_admin', 'admin_replied_at']);
            });
        }
    }
};
