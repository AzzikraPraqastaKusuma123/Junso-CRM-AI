<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('channel_listings', 'promo_price')) {
            Schema::table('channel_listings', function (Blueprint $table): void {
                $table->unsignedBigInteger('promo_price')->nullable()->after('channel_price');
                $table->boolean('is_active')->default(true)->after('sync_stock');
            });
        }

        if (! Schema::hasTable('channel_promotions')) {
            Schema::create('channel_promotions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('channel_id')->constrained('channels')->cascadeOnDelete();
                $table->string('title', 160);
                $table->string('promo_type', 32)->default('percentage'); // percentage | fixed_price | flash_sale
                $table->unsignedInteger('discount_percent')->nullable();
                $table->unsignedInteger('purchase_limit')->default(0);
                $table->timestamp('starts_at');
                $table->timestamp('ends_at');
                $table->string('status', 32)->default('active'); // active | scheduled | ended | draft | sync_failed
                $table->string('external_promo_id', 120)->nullable()->index();
                $table->json('items_json')->nullable();
                $table->string('last_sync_status', 32)->nullable();
                $table->text('last_sync_message')->nullable();
                $table->timestamp('last_synced_at')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['channel_id', 'status']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('channel_promotions');

        if (Schema::hasColumn('channel_listings', 'promo_price')) {
            Schema::table('channel_listings', function (Blueprint $table): void {
                $table->dropColumn(['promo_price', 'is_active']);
            });
        }
    }
};
