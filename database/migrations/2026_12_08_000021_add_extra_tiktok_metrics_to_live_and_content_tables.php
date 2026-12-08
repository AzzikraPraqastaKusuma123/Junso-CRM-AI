<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('live_sessions')) {
            Schema::table('live_sessions', function (Blueprint $table): void {
                if (! Schema::hasColumn('live_sessions', 'product_impressions')) {
                    $table->unsignedInteger('product_impressions')->default(0)->after('product_clicks');
                }
                if (! Schema::hasColumn('live_sessions', 'products_pinned')) {
                    $table->unsignedSmallInteger('products_pinned')->default(0)->after('product_impressions');
                }
                if (! Schema::hasColumn('live_sessions', 'ctr_pct')) {
                    $table->decimal('ctr_pct', 6, 2)->default(0)->after('products_pinned');
                }
                if (! Schema::hasColumn('live_sessions', 'click_to_order_pct')) {
                    $table->decimal('click_to_order_pct', 6, 2)->default(0)->after('ctr_pct');
                }
                if (! Schema::hasColumn('live_sessions', 'avg_price')) {
                    $table->unsignedBigInteger('avg_price')->default(0)->after('gmv');
                }
            });
        }

        if (Schema::hasTable('content_posts')) {
            Schema::table('content_posts', function (Blueprint $table): void {
                if (! Schema::hasColumn('content_posts', 'duration_seconds')) {
                    $table->unsignedInteger('duration_seconds')->default(0)->after('posted_at');
                }
                if (! Schema::hasColumn('content_posts', 'ctr_pct')) {
                    $table->decimal('ctr_pct', 6, 2)->default(0)->after('product_clicks');
                }
                if (! Schema::hasColumn('content_posts', 'avg_customers')) {
                    $table->unsignedInteger('avg_customers')->default(0)->after('units_sold');
                }
                if (! Schema::hasColumn('content_posts', 'gpm')) {
                    $table->unsignedBigInteger('gpm')->default(0)->after('gmv');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('live_sessions')) {
            Schema::table('live_sessions', function (Blueprint $table): void {
                $cols = array_values(array_filter(
                    ['product_impressions', 'products_pinned', 'ctr_pct', 'click_to_order_pct', 'avg_price'],
                    static fn (string $c): bool => Schema::hasColumn('live_sessions', $c)
                ));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('content_posts')) {
            Schema::table('content_posts', function (Blueprint $table): void {
                $cols = array_values(array_filter(
                    ['duration_seconds', 'ctr_pct', 'avg_customers', 'gpm'],
                    static fn (string $c): bool => Schema::hasColumn('content_posts', $c)
                ));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
