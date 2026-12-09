<?php

use App\Models\AffiliateSubmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Nomor Pendaftaran acak (mis. AFF-7K2Q9M) untuk setiap data form affiliate:
 * bukti bagi pendaftar & kunci pencarian bagi tim JUNSO. Acak agar jumlah pendaftar tidak tertebak.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('affiliate_submissions', function (Blueprint $table): void {
            $table->string('reference_code', 16)->nullable()->unique()->after('id');
        });

        foreach (DB::table('affiliate_submissions')->whereNull('reference_code')->pluck('id') as $id) {
            DB::table('affiliate_submissions')->where('id', $id)->update([
                'reference_code' => AffiliateSubmission::newReferenceCode(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('affiliate_submissions', function (Blueprint $table): void {
            $table->dropUnique(['reference_code']);
            $table->dropColumn('reference_code');
        });
    }
};
