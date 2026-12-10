<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Penerima hasil Tim AI Marketing di NOT. Kosong berarti Semua Staf.
 *
 * Tahap persetujuan manusia dihapus: hasil yang lolos Ari langsung dikirim ke NOT.
 * Pemegang izin lama "Setujui konten AI" dipindah ke izin "Jalankan Tim AI Marketing".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_marketing_jobs', function (Blueprint $table): void {
            $table->foreignId('recipient_id')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
        });

        $holders = DB::table('user_permissions')->where('permission', 'ai_marketing.approve')->get(['user_id', 'granted_by']);
        foreach ($holders as $h) {
            DB::table('user_permissions')->insertOrIgnore([
                'user_id' => $h->user_id,
                'permission' => 'ai_marketing.run',
                'granted_by' => $h->granted_by,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        DB::table('user_permissions')->where('permission', 'ai_marketing.approve')->delete();
        DB::table('access_requests')->where('permission', 'ai_marketing.approve')->where('status', 'pending')->delete();

        DB::table('ai_marketing_jobs')->whereIn('status', ['awaiting_approval', 'approved', 'rejected'])->update([
            'status' => DB::raw("CASE status WHEN 'approved' THEN 'sent' WHEN 'rejected' THEN 'stopped' ELSE 'needs_review' END"),
        ]);
    }

    public function down(): void
    {
        Schema::table('ai_marketing_jobs', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('recipient_id');
        });
    }
};
