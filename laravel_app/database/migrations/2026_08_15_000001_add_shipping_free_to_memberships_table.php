<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            // Dikunci saat pendaftaran (lihat MembershipApplicationService::apply)
            // dari setting 'membership_facewash_free_shipping_enabled', bukan
            // dibaca ulang dari setting saat ini — supaya histori pendaftaran lama
            // tidak berubah kalau admin ganti setting belakangan.
            $table->boolean('shipping_free')->default(false)->after('shipping_cost');
        });
    }

    public function down(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->dropColumn('shipping_free');
        });
    }
};
