<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('content_posts') && ! Schema::hasColumn('content_posts', 'account_type')) {
            Schema::table('content_posts', function (Blueprint $table): void {
                $table->string('account_type', 20)->default('official')->after('source')->index();
            });
        }

        if (Schema::hasTable('live_sessions') && ! Schema::hasColumn('live_sessions', 'account_type')) {
            Schema::table('live_sessions', function (Blueprint $table): void {
                $table->string('account_type', 20)->default('official')->after('source')->index();
            });
        }

        // Backfill data yang sudah ada: pisahkan konten & LIVE kreator affiliate dari akun resmi @junsoofficial.
        $officialHandles = ['junsoofficial'];
        if (Schema::hasTable('crm_settings')) {
            $extra = (string) (DB::table('crm_settings')->where('key', 'tiktok_official_handles')->value('value') ?? '');
            foreach (explode(',', $extra) as $part) {
                $clean = strtolower(ltrim(trim($part), '@'));
                if ($clean !== '') {
                    $officialHandles[] = $clean;
                }
            }
        }
        $officialSet = array_flip(array_unique($officialHandles));

        if (Schema::hasTable('content_posts') && Schema::hasColumn('content_posts', 'account_type')) {
            DB::table('content_posts')
                ->where('platform', 'tiktok')
                ->where('source', 'api')
                ->get(['id', 'url'])
                ->each(function (object $row) use ($officialSet): void {
                    $handle = null;
                    if (! empty($row->url) && preg_match('/tiktok\.com\/@([A-Za-z0-9._]+)/i', (string) $row->url, $m) === 1) {
                        $handle = strtolower($m[1]);
                    }
                    $isOfficial = $handle !== null && isset($officialSet[$handle]);
                    DB::table('content_posts')
                        ->where('id', $row->id)
                        ->update(['account_type' => $isOfficial ? 'official' : 'affiliate']);
                });
        }

        if (Schema::hasTable('live_sessions') && Schema::hasColumn('live_sessions', 'account_type')) {
            DB::table('live_sessions')
                ->where('platform', 'tiktok')
                ->where('source', 'api')
                ->get(['id', 'host_name', 'live_url'])
                ->each(function (object $row) use ($officialSet): void {
                    $handle = null;
                    if (! empty($row->live_url) && preg_match('/tiktok\.com\/@([A-Za-z0-9._]+)/i', (string) $row->live_url, $m) === 1) {
                        $handle = strtolower($m[1]);
                    } elseif (! empty($row->host_name)) {
                        $handle = strtolower(ltrim(trim((string) $row->host_name), '@'));
                    }
                    $isOfficial = $handle !== null && isset($officialSet[$handle]);
                    DB::table('live_sessions')
                        ->where('id', $row->id)
                        ->update(['account_type' => $isOfficial ? 'official' : 'affiliate']);
                });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('content_posts') && Schema::hasColumn('content_posts', 'account_type')) {
            Schema::table('content_posts', function (Blueprint $table): void {
                $table->dropColumn('account_type');
            });
        }

        if (Schema::hasTable('live_sessions') && Schema::hasColumn('live_sessions', 'account_type')) {
            Schema::table('live_sessions', function (Blueprint $table): void {
                $table->dropColumn('account_type');
            });
        }
    }
};
