<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Melengkapi kolom metrik resmi TikTok Shop LIVE Analytics (202609/202612/202512/202510)
 * dan Shopee Open Platform v2 Livestream Management (v2.livestream.*),
 * termasuk sumber trafik, performa produk pin/keranjang, dan tren interval.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('live_sessions')) {
            Schema::table('live_sessions', function (Blueprint $table): void {
                if (! Schema::hasColumn('live_sessions', 'live_impressions')) {
                    $table->unsignedBigInteger('live_impressions')->default(0)->after('views_total');
                }
                if (! Schema::hasColumn('live_sessions', 'enter_room_rate_pct')) {
                    $table->decimal('enter_room_rate_pct', 6, 2)->default(0)->after('live_impressions');
                }
                if (! Schema::hasColumn('live_sessions', 'acu')) {
                    $table->unsignedInteger('acu')->default(0)->after('peak_viewers');
                }
                if (! Schema::hasColumn('live_sessions', 'engaged_viewers')) {
                    $table->unsignedInteger('engaged_viewers')->default(0)->after('acu');
                }
                if (! Schema::hasColumn('live_sessions', 'over_1m_view_rate_pct')) {
                    $table->decimal('over_1m_view_rate_pct', 6, 2)->default(0)->after('engaged_viewers');
                }
                if (! Schema::hasColumn('live_sessions', 'comment_rate_pct')) {
                    $table->decimal('comment_rate_pct', 6, 2)->default(0)->after('comments_count');
                }
                if (! Schema::hasColumn('live_sessions', 'add_to_cart_count')) {
                    $table->unsignedInteger('add_to_cart_count')->default(0)->after('product_clicks');
                }
                if (! Schema::hasColumn('live_sessions', 'ctor_sku_pct')) {
                    $table->decimal('ctor_sku_pct', 6, 2)->default(0)->after('click_to_order_pct');
                }
                if (! Schema::hasColumn('live_sessions', 'order_rate_sku_pct')) {
                    $table->decimal('order_rate_sku_pct', 6, 2)->default(0)->after('ctor_sku_pct');
                }
                if (! Schema::hasColumn('live_sessions', 'payment_rate_pct')) {
                    $table->decimal('payment_rate_pct', 6, 2)->default(0)->after('order_rate_sku_pct');
                }
                if (! Schema::hasColumn('live_sessions', 'main_orders_count')) {
                    $table->unsignedInteger('main_orders_count')->default(0)->after('orders_count');
                }
                if (! Schema::hasColumn('live_sessions', 'created_sku_orders_count')) {
                    $table->unsignedInteger('created_sku_orders_count')->default(0)->after('main_orders_count');
                }
                if (! Schema::hasColumn('live_sessions', 'attributed_gmv')) {
                    $table->unsignedBigInteger('attributed_gmv')->default(0)->after('gmv');
                }
                if (! Schema::hasColumn('live_sessions', 'watch_gpm')) {
                    $table->unsignedBigInteger('watch_gpm')->default(0)->after('attributed_gmv');
                }
                if (! Schema::hasColumn('live_sessions', 'show_gpm')) {
                    $table->unsignedBigInteger('show_gpm')->default(0)->after('watch_gpm');
                }
                if (! Schema::hasColumn('live_sessions', 'gmv_per_hour')) {
                    $table->unsignedBigInteger('gmv_per_hour')->default(0)->after('show_gpm');
                }
                if (! Schema::hasColumn('live_sessions', 'aov')) {
                    $table->unsignedBigInteger('aov')->default(0)->after('avg_price');
                }
                if (! Schema::hasColumn('live_sessions', 'traffic_sources_json')) {
                    $table->json('traffic_sources_json')->nullable()->after('notes');
                }
                if (! Schema::hasColumn('live_sessions', 'pinned_products_json')) {
                    $table->json('pinned_products_json')->nullable()->after('traffic_sources_json');
                }
                if (! Schema::hasColumn('live_sessions', 'audience_profile_json')) {
                    $table->json('audience_profile_json')->nullable()->after('pinned_products_json');
                }
                if (! Schema::hasColumn('live_sessions', 'extra_metrics_json')) {
                    $table->json('extra_metrics_json')->nullable()->after('audience_profile_json');
                }
            });
        }

        if (Schema::hasTable('live_session_snapshots')) {
            Schema::table('live_session_snapshots', function (Blueprint $table): void {
                if (! Schema::hasColumn('live_session_snapshots', 'impressions')) {
                    $table->unsignedInteger('impressions')->default(0)->after('views_total');
                }
                if (! Schema::hasColumn('live_session_snapshots', 'comments_count')) {
                    $table->unsignedInteger('comments_count')->default(0)->after('likes_count');
                }
                if (! Schema::hasColumn('live_session_snapshots', 'shares_count')) {
                    $table->unsignedInteger('shares_count')->default(0)->after('comments_count');
                }
                if (! Schema::hasColumn('live_session_snapshots', 'product_clicks')) {
                    $table->unsignedInteger('product_clicks')->default(0)->after('shares_count');
                }
                if (! Schema::hasColumn('live_session_snapshots', 'add_to_cart_count')) {
                    $table->unsignedInteger('add_to_cart_count')->default(0)->after('product_clicks');
                }
                if (! Schema::hasColumn('live_session_snapshots', 'engaged_viewers')) {
                    $table->unsignedInteger('engaged_viewers')->default(0)->after('current_viewers');
                }
                if (! Schema::hasColumn('live_session_snapshots', 'entering_viewers')) {
                    $table->unsignedInteger('entering_viewers')->default(0)->after('engaged_viewers');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('live_sessions')) {
            Schema::table('live_sessions', function (Blueprint $table): void {
                $cols = array_values(array_filter([
                    'live_impressions',
                    'enter_room_rate_pct',
                    'acu',
                    'engaged_viewers',
                    'over_1m_view_rate_pct',
                    'comment_rate_pct',
                    'add_to_cart_count',
                    'ctor_sku_pct',
                    'order_rate_sku_pct',
                    'payment_rate_pct',
                    'main_orders_count',
                    'created_sku_orders_count',
                    'attributed_gmv',
                    'watch_gpm',
                    'show_gpm',
                    'gmv_per_hour',
                    'aov',
                    'traffic_sources_json',
                    'pinned_products_json',
                    'audience_profile_json',
                    'extra_metrics_json',
                ], static fn (string $c): bool => Schema::hasColumn('live_sessions', $c)));

                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('live_session_snapshots')) {
            Schema::table('live_session_snapshots', function (Blueprint $table): void {
                $cols = array_values(array_filter([
                    'impressions',
                    'comments_count',
                    'shares_count',
                    'product_clicks',
                    'add_to_cart_count',
                    'engaged_viewers',
                    'entering_viewers',
                ], static fn (string $c): bool => Schema::hasColumn('live_session_snapshots', $c)));

                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
