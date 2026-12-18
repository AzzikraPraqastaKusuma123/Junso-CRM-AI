<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ai_marketing_jobs')) {
            return;
        }

        Schema::table('ai_marketing_jobs', function (Blueprint $table): void {
            if (! Schema::hasColumn('ai_marketing_jobs', 'mode')) {
                $table->string('mode', 24)->default('ide')->after('brief');
            }
            if (! Schema::hasColumn('ai_marketing_jobs', 'video_path')) {
                $table->string('video_path', 255)->nullable()->after('mode');
            }
            if (! Schema::hasColumn('ai_marketing_jobs', 'video_name')) {
                $table->string('video_name', 191)->nullable()->after('video_path');
            }
            if (! Schema::hasColumn('ai_marketing_jobs', 'video_mime')) {
                $table->string('video_mime', 80)->nullable()->after('video_name');
            }
            if (! Schema::hasColumn('ai_marketing_jobs', 'video_size')) {
                $table->unsignedBigInteger('video_size')->nullable()->after('video_mime');
            }
            if (! Schema::hasColumn('ai_marketing_jobs', 'gemini_file_uri')) {
                $table->string('gemini_file_uri', 512)->nullable()->after('video_size');
            }
            if (! Schema::hasColumn('ai_marketing_jobs', 'gemini_file_name')) {
                $table->string('gemini_file_name', 255)->nullable()->after('gemini_file_uri');
            }
            if (! Schema::hasColumn('ai_marketing_jobs', 'gemini_file_expires_at')) {
                $table->timestamp('gemini_file_expires_at')->nullable()->after('gemini_file_name');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('ai_marketing_jobs')) {
            return;
        }

        $cols = array_values(array_filter([
            'mode',
            'video_path',
            'video_name',
            'video_mime',
            'video_size',
            'gemini_file_uri',
            'gemini_file_name',
            'gemini_file_expires_at',
        ], fn (string $col): bool => Schema::hasColumn('ai_marketing_jobs', $col)));

        if ($cols !== []) {
            Schema::table('ai_marketing_jobs', function (Blueprint $table) use ($cols): void {
                $table->dropColumn($cols);
            });
        }
    }
};
