<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_task_messages', function (Blueprint $table): void {
            $table->string('attachment_path', 255)->nullable()->after('message_type');
            $table->string('attachment_name', 255)->nullable()->after('attachment_path');
            $table->string('attachment_mime', 120)->nullable()->after('attachment_name');
            $table->unsignedBigInteger('attachment_size')->nullable()->after('attachment_mime');
            $table->boolean('is_proof')->default(false)->index()->after('attachment_size');
            $table->boolean('is_daily_note')->default(false)->index()->after('is_proof');
        });
    }

    public function down(): void
    {
        Schema::table('daily_task_messages', function (Blueprint $table): void {
            $table->dropColumn([
                'attachment_path',
                'attachment_name',
                'attachment_mime',
                'attachment_size',
                'is_proof',
                'is_daily_note',
            ]);
        });
    }
};
