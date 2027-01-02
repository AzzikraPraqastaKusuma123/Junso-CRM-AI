import { Head, router, useForm, usePage } from "@inertiajs/react";
import {
    BellRing,
    Eye,
    EyeOff,
    ImageUp,
    PlugZap,
    RefreshCw,
    Search,
    X,
} from "lucide-react";
import { useEffect, useRef, useState } from "react";
import { AssistantAvatar } from "@/components/assistant-avatar";
import { AndroidAppReleaseCard } from "@/components/android-app-release-card";
import { useConfirmDialog } from "@/components/confirm-dialog";
import {
    PlatformSetupWizardBar,
    type PlatformWizardItem,
} from "@/components/platform-setup-wizard";
import { PageHeader, SectionCard, btn } from "@/components/ui";
import {
    SocialPermissionCheck,
    guardLocalConnect,
} from "@/components/social-permission-check";
import { formatDateTime } from "@/lib/format";
import type { SharedProps } from "@/types";

type SettingsProps = SharedProps & {
    settings: {
        junso_web_base_url: string;
        junso_bridge_secret: string;
        shopee_partner_id: string;
        shopee_partner_key: string;
        shopee_env: "production";
        shopee_warehouse_partner_id: string;
        shopee_warehouse_partner_key: string;
        shopee_warehouse_location_id: string;
        shopee_video_partner_id: string;
        shopee_video_partner_key: string;
        shopee_live_partner_id: string;
        shopee_live_partner_key: string;
        tiktok_app_key: string;
        tiktok_app_secret: string;
        tiktok_env: "production";
        tiktok_service_id: string;
        tiktok_warehouse_app_key: string;
        tiktok_warehouse_app_secret: string;
        tiktok_warehouse_service_id: string;
        tiktok_warehouse_id: string;
        tiktok_auto_sync_analytics: boolean;
        tiktok_content_client_key: string;
        tiktok_content_client_secret: string;
        tiktok_publish_enabled: boolean;
        meta_app_id: string;
        meta_app_secret: string;
        meta_login_config_id: string;
        meta_ad_account_id?: string;
        meta_pixel_id?: string;
        meta_capi_access_token?: string;
        meta_capi_test_event_code?: string;
        meta_capi_enabled?: boolean;
        threads_app_id?: string;
        threads_app_secret?: string;
        tiktok_ads_advertiser_id?: string;
        tiktok_ads_access_token?: string;
        accurate_client_id?: string;
        accurate_client_secret?: string;
        alert_telegram_bot_token: string;
        alert_telegram_chat_id: string;
        alert_email_enabled: boolean;
        alert_email_recipients: string;
        social_publish_enabled?: boolean;
        public_form_host?: string;
        ai_provider: "local" | "gemini" | "openai";
        ai_api_key: string;
        ai_model: string;
        ai_daily_token_limit?: number;
        ai_heavy_model?: string;
        ai_user_daily_token_limit?: number;
        youtube_api_key: string;
        ai_monthly_token_limit?: number;
        auto_sync_stock: boolean;
        assistant_name: string;
        assistant_briefing_time: string;
        assistant_avatar_path?: string;
    };
    assistant?: { avatar_url: string | null };
    secretsSet?: Partial<Record<SecretKey, boolean>>;
    webOverview?: {
        source_url: string;
        is_production_domain: boolean;
        last_synced_at: string | null;
        products: number;
        web_stock_total: number;
        orders_total: number;
        customers_count: number;
    };
    tiktokContent: {
        configured: boolean;
        connected: boolean;
        display_name: string | null;
        last_synced_at: string | null;
        last_error: string | null;
        redirect_uri: string;
        can_publish?: boolean;
        mode?: "empty" | "sandbox" | "production" | "custom" | "invalid";
        key_warning?: string | null;
        needs_reconnect?: boolean;
        token_expires_at?: string | null;
        refresh_expires_at?: string | null;
        scopes?: string;
    };
    metaConnection?: {
        configured: boolean;
        connected: boolean;
        page_name: string | null;
        ig_username: string | null;
        selected_page_id: string | null;
        pages: Array<{ id: string; name: string; ig_username: string | null }>;
        connected_at: string | null;
        redirect_uri: string;
        business_login?: boolean;
        user_token_expires_at?: string | null;
        publish_enabled_here: boolean;
        local_server?: boolean;
        health?: {
            ok: boolean;
            checked_at: string;
            error: string | null;
        } | null;
        granted_scopes?: string[];
        ad_account_id?: string | null;
        ads_ready?: boolean;
        pixel_id?: string | null;
        capi_ready?: boolean;
        capi_enabled?: boolean;
    };
    threadsConnection?: {
        configured: boolean;
        connected: boolean;
        username: string | null;
        expires_at: string | null;
        redirect_uri: string;
        local_server?: boolean;
        problem?: string | null;
    };
    shopeeVideo?: {
        configured: boolean;
        connected: boolean;
        account_id: string | null;
        last_synced_at: string | null;
        last_error: string | null;
        redirect_uri: string;
    };
    shopeeLive?: {
        configured: boolean;
        connected: boolean;
        user_id: string | null;
        active_session_id: string | null;
        last_synced_at: string | null;
        last_error: string | null;
        redirect_uri: string;
    };
    marketplaceWarehouse?: {
        tiktok: {
            shop_connected: boolean;
            shop_id: string | null;
            shop_name: string | null;
            uses_separate_key: boolean;
            warehouse_id: string;
        };
        shopee: {
            shop_connected: boolean;
            shop_id: string | null;
            shop_name: string | null;
            uses_separate_key: boolean;
            location_id: string;
        };
    };
    callbackUrls?: {
        shopee: string;
        tiktok: string;
        accurate?: string;
    };
    socialPublish?: {
        active: boolean;
        from_env: boolean;
        production: boolean;
        app_host: string;
        locked_host: string;
    };
    accurateApi?: {
        client_configured: boolean;
        connected: boolean;
        db_name: string;
        host: string;
    };
    webhookUrls: {
        junso: string;
        shopee: string;
        tiktok: string;
    };
    platformHealth?: Record<string, string>;
};

type SecretKey =
    | "junso_bridge_secret"
    | "shopee_partner_key"
    | "shopee_warehouse_partner_key"
    | "shopee_video_partner_key"
    | "shopee_live_partner_key"
    | "tiktok_app_secret"
    | "tiktok_warehouse_app_secret"
    | "tiktok_content_client_secret"
    | "meta_app_secret"
    | "meta_capi_access_token"
    | "threads_app_secret"
    | "tiktok_ads_access_token"
    | "accurate_client_secret"
    | "ai_api_key"
    | "youtube_api_key"
    | "alert_telegram_bot_token";

export default function SettingsIndex() {
    const {
        settings,
        webhookUrls,
        callbackUrls,
        webOverview,
        tiktokContent,
        metaConnection,
        threadsConnection,
        shopeeVideo,
        shopeeLive,
        marketplaceWarehouse,
        accurateApi,
        socialPublish,
        platformHealth = {},
        secretsSet = {},
        assistant,
    } = usePage<SettingsProps>().props;
    // eslint-disable-next-line @typescript-eslint/no-unused-vars
    const { assistant_avatar_path: _avatarPath, ...editable } = settings;
    const form = useForm({
        ...editable,
        shopee_env: "production" as const,
        tiktok_env: "production" as const,
        shopee_warehouse_partner_id:
            settings.shopee_warehouse_partner_id ?? "",
        shopee_warehouse_partner_key: "",
        shopee_warehouse_location_id:
            settings.shopee_warehouse_location_id ?? "",
        shopee_video_partner_id: settings.shopee_video_partner_id ?? "",
        shopee_video_partner_key: "",
        shopee_live_partner_id: settings.shopee_live_partner_id ?? "",
        shopee_live_partner_key: "",
        assistant_name: settings.assistant_name ?? "",
        assistant_briefing_time: settings.assistant_briefing_time || "07:00",
        tiktok_service_id: settings.tiktok_service_id ?? "",
        tiktok_warehouse_app_key: settings.tiktok_warehouse_app_key ?? "",
        tiktok_warehouse_app_secret: "",
        tiktok_warehouse_service_id: settings.tiktok_warehouse_service_id ?? "",
        tiktok_warehouse_id: settings.tiktok_warehouse_id ?? "",
        tiktok_auto_sync_analytics: settings.tiktok_auto_sync_analytics ?? true,
        tiktok_content_client_key: settings.tiktok_content_client_key ?? "",
        tiktok_content_client_secret: "",
        tiktok_publish_enabled: settings.tiktok_publish_enabled ?? false,
        meta_app_id: settings.meta_app_id ?? "",
        meta_app_secret: "",
        meta_login_config_id: settings.meta_login_config_id ?? "",
        meta_ad_account_id: settings.meta_ad_account_id ?? "",
        meta_pixel_id: settings.meta_pixel_id ?? "",
        meta_capi_access_token: "",
        meta_capi_test_event_code: settings.meta_capi_test_event_code ?? "",
        meta_capi_enabled: settings.meta_capi_enabled ?? false,
        threads_app_id: settings.threads_app_id ?? "",
        threads_app_secret: "",
        tiktok_ads_advertiser_id: settings.tiktok_ads_advertiser_id ?? "",
        tiktok_ads_access_token: "",
        accurate_client_id: settings.accurate_client_id ?? "",
        accurate_client_secret: "",
        alert_telegram_bot_token: settings.alert_telegram_bot_token ?? "",
        alert_telegram_chat_id: settings.alert_telegram_chat_id ?? "",
        alert_email_enabled: settings.alert_email_enabled ?? false,
        alert_email_recipients: settings.alert_email_recipients ?? "",
        social_publish_enabled: settings.social_publish_enabled ?? false,
        public_form_host: settings.public_form_host ?? "",
        ai_daily_token_limit: Number(settings.ai_daily_token_limit ?? 0),
        ai_monthly_token_limit: Number(settings.ai_monthly_token_limit ?? 0),
        ai_heavy_model: settings.ai_heavy_model ?? "",
        ai_user_daily_token_limit: Number(
            settings.ai_user_daily_token_limit ?? 0,
        ),
        clear_secrets: [] as SecretKey[],
    });

    const secretProps = (key: SecretKey) => ({
        value: form.data[key],
        onChange: (v: string) => form.setData(key, v),
        error: form.errors[key],
        isSet: !!secretsSet[key],
        cleared: form.data.clear_secrets.includes(key),
        onToggleClear: () =>
            form.setData(
                "clear_secrets",
                form.data.clear_secrets.includes(key)
                    ? form.data.clear_secrets.filter((k) => k !== key)
                    : [...form.data.clear_secrets, key],
            ),
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.put("/settings");
    };

    type SettingsTab =
        | "toko"
        | "sosial"
        | "ai"
        | "notifikasi"
        | "akuntansi"
        | "semua";

    const tabForSection = (sectionId: string): SettingsTab => {
        if (
            sectionId === "sec-tiktok-content" ||
            sectionId === "sec-meta" ||
            sectionId === "sec-shopee-media" ||
            sectionId === "sec-posting-otomatis" ||
            sectionId === "sec-tiktok-ads"
        ) {
            return "sosial";
        }
        if (sectionId === "sec-ai-asisten") {
            return "ai";
        }
        if (sectionId === "sec-alert-admin") {
            return "notifikasi";
        }
        if (sectionId === "sec-accurate-api") {
            return "akuntansi";
        }
        return "toko";
    };

    const [settingsQuery, setSettingsQuery] = useState("");
    const settingsSearchIndex: Array<{
        id: string;
        title: string;
        tab: Exclude<SettingsTab, "semua">;
        tabLabel: string;
        keywords: string;
    }> = [
        {
            id: "sec-web-junso",
            title: "Website junso.id (Bridge dan Webhook)",
            tab: "toko",
            tabLabel: "Toko Online",
            keywords: "website junso bridge secret webhook",
        },
        {
            id: "sec-shopee-shop",
            title: "Koneksi Toko Shopee",
            tab: "toko",
            tabLabel: "Toko Online",
            keywords: "shopee partner id key toko marketplace",
        },
        {
            id: "sec-tiktok-shop",
            title: "Koneksi Toko TikTok Shop",
            tab: "toko",
            tabLabel: "Toko Online",
            keywords: "tiktok shop app key secret oauth marketplace",
        },
        {
            id: "sec-warehouse-api",
            title: "API Stok dan Gudang Marketplace",
            tab: "toko",
            tabLabel: "Toko Online",
            keywords: "gudang warehouse stok lokasi shopee tiktok",
        },
        {
            id: "sec-tiktok-content",
            title: "Konten TikTok Organik (Display dan Posting)",
            tab: "sosial",
            tabLabel: "Sosial dan Iklan",
            keywords: "tiktok konten video organik login kit client key sandbox",
        },
        {
            id: "sec-meta",
            title: "Meta: Facebook, Instagram, Threads, Ads, dan Pixel CAPI",
            tab: "sosial",
            tabLabel: "Sosial dan Iklan",
            keywords: "meta facebook instagram threads pixel capi ads configuration id",
        },
        {
            id: "sec-shopee-media",
            title: "Shopee Video dan Shopee Live",
            tab: "sosial",
            tabLabel: "Sosial dan Iklan",
            keywords: "shopee video live streaming media",
        },
        {
            id: "sec-posting-otomatis",
            title: "Posting Otomatis dan Domain Formulir",
            tab: "sosial",
            tabLabel: "Sosial dan Iklan",
            keywords: "posting otomatis jadwal domain formulir affiliate",
        },
        {
            id: "sec-tiktok-ads",
            title: "TikTok Ads API (GMV Max dan Blended ROAS)",
            tab: "sosial",
            tabLabel: "Sosial dan Iklan",
            keywords: "tiktok ads gmv max roas advertiser token",
        },
        {
            id: "sec-ai-asisten",
            title: "Asisten AI (Gemini, OpenAI, YouTube, Bot WA)",
            tab: "ai",
            tabLabel: "AI dan Asisten",
            keywords: "gemini openai claude ai api key token kuota youtube whatsapp bot asisten avatar",
        },
        {
            id: "sec-sync-config",
            title: "Pengaturan Sinkronisasi",
            tab: "toko",
            tabLabel: "Toko Online",
            keywords: "sinkronisasi otomatis interval cron stok",
        },
        {
            id: "sec-alert-admin",
            title: "Notifikasi Gangguan ke Administrator (Telegram dan Email)",
            tab: "notifikasi",
            tabLabel: "Notifikasi",
            keywords: "telegram email alert gangguan notifikasi admin webhook",
        },
        {
            id: "sec-accurate-api",
            title: "Accurate Online API (OAuth2 Langsung)",
            tab: "akuntansi",
            tabLabel: "Akuntansi",
            keywords: "accurate akuntansi oauth faktur kas bank",
        },
    ];

    const matchedSettings = settingsQuery.trim()
        ? settingsSearchIndex.filter((item) => {
              const q = settingsQuery.trim().toLowerCase();
              return (
                  item.title.toLowerCase().includes(q) ||
                  item.tabLabel.toLowerCase().includes(q) ||
                  item.keywords.includes(q)
              );
          })
        : [];

    const jumpToSettingSection = (sectionId: string) => {
        const targetTab = tabForSection(sectionId);
        setActiveTab(targetTab);
        setSettingsQuery("");
        window.setTimeout(() => {
            const el = document.getElementById(sectionId);
            if (el) {
                el.scrollIntoView({ behavior: "smooth", block: "start" });
            }
        }, 60);
    };

    const [activeTab, setActiveTab] = useState<SettingsTab>(() => {
        if (typeof window === "undefined") return "toko";
        const qTab = new URLSearchParams(window.location.search).get("tab");
        if (
            qTab === "toko" ||
            qTab === "sosial" ||
            qTab === "ai" ||
            qTab === "notifikasi" ||
            qTab === "akuntansi" ||
            qTab === "semua"
        ) {
            return qTab;
        }
        const h = window.location.hash.replace(/^#/, "");
        if (h) return tabForSection(h);
        return "toko";
    });

    // Bila ada error validasi dari server, otomatis lompat ke tab yang bermasalah.
    useEffect(() => {
        const errKeys = Object.keys(form.errors);
        if (errKeys.length === 0) return;
        const first = errKeys[0];
        if (
            first.startsWith("tiktok_content_") ||
            first.startsWith("meta_") ||
            first.startsWith("threads_") ||
            first.startsWith("tiktok_ads_") ||
            first.startsWith("shopee_video_") ||
            first.startsWith("shopee_live_") ||
            first.startsWith("social_publish_") ||
            first.startsWith("public_form_")
        ) {
            setActiveTab("sosial");
        } else if (
            first.startsWith("ai_") ||
            first.startsWith("assistant_") ||
            first.startsWith("youtube_") ||
            first.startsWith("wa_group_")
        ) {
            setActiveTab("ai");
        } else if (first.startsWith("alert_")) {
            setActiveTab("notifikasi");
        } else if (first.startsWith("accurate_")) {
            setActiveTab("akuntansi");
        } else {
            setActiveTab("toko");
        }
    }, [form.errors]);

    const showTab = (tab: Exclude<SettingsTab, "semua">) =>
        activeTab === "semua" || activeTab === tab;

    const handleSelectSection = (sectionId: string) => {
        if (activeTab !== "semua") {
            setActiveTab(tabForSection(sectionId));
        }
    };

    const settingsTabs: Array<{
        key: SettingsTab;
        label: string;
        warn?: boolean;
    }> = [
        { key: "toko", label: "Toko Online" },
        {
            key: "sosial",
            label: "Sosial dan Iklan",
            warn: Boolean(
                tiktokContent.needs_reconnect || tiktokContent.key_warning,
            ),
        },
        { key: "ai", label: "AI dan Asisten" },
        { key: "notifikasi", label: "Notifikasi" },
        { key: "akuntansi", label: "Akuntansi" },
        { key: "semua", label: "Semua" },
    ];

    const wizardPlatforms: PlatformWizardItem[] = [
        {
            key: "web_junso",
            name: "Website junso.id",
            connected: Boolean(
                form.data.junso_web_base_url &&
                    (secretsSet.junso_bridge_secret ||
                        form.data.junso_bridge_secret),
            ),
            keysReady: Boolean(
                form.data.junso_web_base_url &&
                    (secretsSet.junso_bridge_secret ||
                        form.data.junso_bridge_secret),
            ),
            summary: webOverview
                ? `${webOverview.products} produk · ${webOverview.orders_total} order tersinkron`
                : "Bridge produk, pesanan, stok, dan chat website",
            sectionId: "sec-web-junso",
            webhookUrl: webhookUrls.junso,
            scopes: ["HMAC-SHA256 Bridge", "orders.sync", "products.sync", "web-chat"],
            connectUrl: "/channels",
            connectLabel: "Uji Koneksi Website",
            problem: platformHealth.web_junso ?? null,
            missingKeys: [
                ...(!form.data.junso_web_base_url ? ["Alamat Website"] : []),
                ...(!secretsSet.junso_bridge_secret &&
                !form.data.junso_bridge_secret
                    ? ["Kunci Rahasia Website"]
                    : []),
            ],
        },
        {
            key: "tiktok_shop",
            name: "TikTok Shop",
            connected: Boolean(marketplaceWarehouse?.tiktok.shop_connected),
            keysReady: Boolean(
                form.data.tiktok_app_key &&
                    (secretsSet.tiktok_app_secret ||
                        form.data.tiktok_app_secret),
            ),
            summary: marketplaceWarehouse?.tiktok.shop_name
                ? `Toko ${marketplaceWarehouse.tiktok.shop_name} aktif`
                : "Pesanan, stok, harga, promo, finance, dan affiliate",
            sectionId: "sec-tiktok-shop",
            redirectUri: callbackUrls?.tiktok ?? null,
            webhookUrl: webhookUrls.tiktok,
            scopes: [
                "seller.order.info",
                "seller.product.basic",
                "seller.fulfillment.basic",
                "seller.finance.info",
                "data.shop_analytics.public.read",
                "seller.affiliate_collaboration",
            ],
            portalUrl: "https://partner.tiktokshop.com/",
            portalLabel: "Buka TikTok Shop Partner Center",
            problem: platformHealth.tiktok_shop ?? null,
            connectUrl: "/channels",
            connectLabel: "Sambungkan di Toko Online",
            missingKeys: [
                ...(!form.data.tiktok_app_key ? ["App Key TikTok"] : []),
                ...(!secretsSet.tiktok_app_secret &&
                !form.data.tiktok_app_secret
                    ? ["App Secret TikTok"]
                    : []),
            ],
        },
        {
            key: "tiktok_content",
            name: "TikTok Konten",
            connected: tiktokContent.connected,
            keysReady: tiktokContent.configured,
            summary: tiktokContent.connected
                ? `Akun ${tiktokContent.display_name || "resmi"} tersambung`
                : "Tarik video akun resmi dan kirim draf TikTok",
            sectionId: "sec-tiktok-content",
            redirectUri: tiktokContent.redirect_uri,
            scopes: ["user.info.basic", "video.list", "video.upload"],
            portalUrl: "https://developers.tiktok.com/",
            portalLabel: "Buka TikTok for Developers",
            problem:
                tiktokContent.key_warning ||
                (tiktokContent.needs_reconnect
                    ? tiktokContent.last_error || "Perlu login ulang akun TikTok."
                    : null) ||
                platformHealth.tiktok_content ||
                null,
            connectUrl: "/settings/tiktok-content/connect",
            connectLabel: "Sambungkan Akun TikTok",
            missingKeys: [
                ...(!form.data.tiktok_content_client_key
                    ? ["Client Key TikTok Konten"]
                    : []),
                ...(!secretsSet.tiktok_content_client_secret &&
                !form.data.tiktok_content_client_secret
                    ? ["Client Secret TikTok Konten"]
                    : []),
            ],
        },
        {
            key: "shopee",
            name: "Shopee Toko",
            connected: Boolean(marketplaceWarehouse?.shopee.shop_connected),
            keysReady: Boolean(
                form.data.shopee_partner_id &&
                    (secretsSet.shopee_partner_key ||
                        form.data.shopee_partner_key),
            ),
            summary: marketplaceWarehouse?.shopee.shop_name
                ? `Toko ${marketplaceWarehouse.shopee.shop_name} aktif`
                : "Pesanan, stok 2 arah, diskon, finance, Video dan Live",
            sectionId: "sec-shopee-shop",
            redirectUri: callbackUrls?.shopee ?? null,
            webhookUrl: webhookUrls.shopee,
            scopes: [
                "order",
                "product",
                "logistics",
                "payment",
                "discount",
                "sellerchat",
            ],
            portalUrl: "https://open.shopee.com/",
            portalLabel: "Buka Shopee Open Platform",
            problem: platformHealth.shopee ?? null,
            connectUrl: "/channels",
            connectLabel: "Sambungkan di Toko Online",
            missingKeys: [
                ...(!form.data.shopee_partner_id
                    ? ["Partner ID Shopee"]
                    : []),
                ...(!secretsSet.shopee_partner_key &&
                !form.data.shopee_partner_key
                    ? ["Partner Key Shopee"]
                    : []),
            ],
        },
        {
            key: "meta",
            name: "Meta (IG, FB, CAPI)",
            connected: Boolean(metaConnection?.connected),
            keysReady: Boolean(metaConnection?.configured),
            summary: metaConnection?.connected
                ? `${metaConnection.page_name || "Page"} · ${metaConnection.ig_username ? `@${metaConnection.ig_username}` : "IG"}`
                : "Auto-publish Reels/Feed, Insight, DM, Ads, dan CAPI",
            sectionId: "sec-meta",
            redirectUri: metaConnection?.redirect_uri ?? null,
            scopes: [
                "pages_manage_posts",
                "instagram_basic",
                "instagram_content_publish",
                "instagram_manage_insights",
                "instagram_manage_comments",
                "instagram_manage_messages",
                "ads_read",
            ],
            portalUrl: "https://developers.facebook.com/apps/",
            portalLabel: "Buka Meta for Developers",
            problem:
                (metaConnection?.health?.ok === false
                    ? metaConnection.health.error || "Meta menolak sambungan ini."
                    : null) ||
                platformHealth.meta ||
                null,
            connectUrl: "/settings/meta/connect",
            connectLabel: "Login Facebook dan Instagram",
            missingKeys: [
                ...(!form.data.meta_app_id ? ["App ID Meta"] : []),
                ...(!secretsSet.meta_app_secret && !form.data.meta_app_secret
                    ? ["App Secret Meta"]
                    : []),
            ],
        },
        {
            key: "threads",
            name: "Threads API",
            connected: Boolean(threadsConnection?.connected),
            keysReady: Boolean(threadsConnection?.configured),
            summary: threadsConnection?.connected
                ? `Akun @${threadsConnection.username || "threads"} aktif`
                : "Publikasi konten terjadwal ke akun Threads",
            sectionId: "sec-meta",
            redirectUri: threadsConnection?.redirect_uri ?? null,
            scopes: [
                "threads_basic",
                "threads_content_publish",
                "threads_manage_insights",
            ],
            portalUrl: "https://developers.facebook.com/apps/",
            portalLabel: "Buka Meta for Developers (Threads)",
            problem:
                threadsConnection?.problem || platformHealth.threads || null,
            connectUrl: "/agen/jadwal/threads/connect",
            connectLabel: "Sambungkan Akun Threads",
            missingKeys: [
                ...(!form.data.threads_app_id ? ["Threads App ID"] : []),
                ...(!secretsSet.threads_app_secret &&
                !form.data.threads_app_secret
                    ? ["Threads App Secret"]
                    : []),
            ],
        },
    ];

    return (
        <>
            <Head title="Pengaturan API" />

            <div className="space-y-4 sm:space-y-6">
                <PageHeader title="Pengaturan API" />

                <PlatformSetupWizardBar
                    platforms={wizardPlatforms}
                    onSelectSection={handleSelectSection}
                />

                {/* Pencarian Cepat dan Navigasi Kategori Setelan API (Khusus Administrator) */}
                <div className="space-y-2">
                    <div className="relative">
                        <Search className="pointer-events-none absolute top-1/2 left-3.5 h-4 w-4 -translate-y-1/2 text-text-muted" />
                        <input
                            type="search"
                            value={settingsQuery}
                            onChange={(e) => setSettingsQuery(e.target.value)}
                            onKeyDown={(e) => {
                                if (
                                    e.key === "Enter" &&
                                    matchedSettings.length > 0
                                ) {
                                    e.preventDefault();
                                    jumpToSettingSection(matchedSettings[0].id);
                                }
                                if (e.key === "Escape") {
                                    setSettingsQuery("");
                                }
                            }}
                            aria-label="Cari pengaturan API"
                            placeholder="Cari cepat pengaturan: Meta, Threads, TikTok, Shopee, Gemini, Telegram, Accurate..."
                            className="h-10 w-full rounded-[10px] border border-border-subtle bg-surface pr-9 pl-10 text-[13.5px] text-text-primary outline-none transition-colors placeholder:text-text-muted focus:border-navy focus:ring-2 focus:ring-navy/10"
                        />
                        {settingsQuery && (
                            <button
                                type="button"
                                onClick={() => setSettingsQuery("")}
                                aria-label="Hapus pencarian pengaturan"
                                className="absolute top-1/2 right-2.5 inline-flex h-7 w-7 -translate-y-1/2 items-center justify-center rounded-md text-text-muted hover:bg-surface-muted hover:text-text-primary"
                            >
                                <X className="h-4 w-4" />
                            </button>
                        )}
                        {settingsQuery.trim() !== "" && (
                            <div className="mt-1.5 overflow-hidden rounded-[10px] border border-border-subtle bg-surface shadow-sm">
                                {matchedSettings.length === 0 ? (
                                    <p className="px-3.5 py-2.5 text-xs text-text-muted">
                                        Tidak ada bagian pengaturan yang cocok
                                        dengan &ldquo;{settingsQuery}&rdquo;.
                                    </p>
                                ) : (
                                    <ul className="divide-y divide-border-subtle">
                                        {matchedSettings.map((item) => (
                                            <li key={item.id}>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        jumpToSettingSection(
                                                            item.id,
                                                        )
                                                    }
                                                    className="flex w-full items-center justify-between gap-3 px-3.5 py-2.5 text-left text-[13px] transition-colors hover:bg-surface-muted"
                                                >
                                                    <span className="font-medium text-text-primary">
                                                        {item.title}
                                                    </span>
                                                    <span className="shrink-0 rounded-md bg-navy/[0.07] px-2 py-0.5 text-[11px] font-medium text-navy">
                                                        {item.tabLabel}
                                                    </span>
                                                </button>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </div>
                        )}
                    </div>

                    <div
                        role="tablist"
                        aria-label="Kategori Pengaturan API"
                        className="flex items-center gap-1.5 overflow-x-auto rounded-[10px] border border-border-subtle bg-surface p-1.5 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden"
                    >
                        {settingsTabs.map((t) => {
                            const active = activeTab === t.key;
                            return (
                                <button
                                    key={t.key}
                                    type="button"
                                    role="tab"
                                    aria-selected={active}
                                    onClick={() => setActiveTab(t.key)}
                                    className={`inline-flex h-9 shrink-0 items-center gap-1.5 rounded-lg px-3 text-[12.5px] font-medium whitespace-nowrap transition-colors ${
                                        active
                                            ? "bg-navy text-white"
                                            : "text-text-secondary hover:bg-surface-muted hover:text-text-primary"
                                    }`}
                                >
                                    <span>{t.label}</span>
                                    {t.warn && (
                                        <span
                                            aria-hidden="true"
                                            className={`h-1.5 w-1.5 rounded-full ${active ? "bg-amber-300" : "bg-danger"}`}
                                        />
                                    )}
                                </button>
                            );
                        })}
                    </div>
                </div>

                <form onSubmit={submit} className="space-y-4 sm:space-y-6">
                    <div className={showTab("toko") ? "space-y-4 sm:space-y-6" : "hidden"}>
                    <div id="sec-web-junso" className="scroll-mt-20">
                    <SectionCard title="Website junso.id">
                        <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                            <Field
                                label="Alamat Website junso.id"
                                value={form.data.junso_web_base_url}
                                onChange={(v) =>
                                    form.setData("junso_web_base_url", v)
                                }
                                placeholder="https://junso.id"
                                error={form.errors.junso_web_base_url}
                            />
                            <SecretInput
                                label="Kunci Rahasia Website"
                                {...secretProps("junso_bridge_secret")}
                            />
                        </div>
                        <p className="mt-3 rounded-xl border border-border-subtle bg-surface-muted px-3.5 py-2.5 text-xs text-text-muted">
                            Alamat Webhook Website → CRM:{" "}
                            <span className="break-all font-mono text-navy">
                                {webhookUrls.junso}
                            </span>
                        </p>
                        {webOverview && (
                            <div className="mt-2.5 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-indigo-200 bg-indigo-50/50 px-3.5 py-2.5 text-xs">
                                <span className="font-semibold text-text-primary">
                                    Bridge aktif di{" "}
                                    <span className="font-mono text-navy">
                                        {webOverview.source_url}
                                    </span>{" "}
                                    ({webOverview.products} produk ·{" "}
                                    {webOverview.web_stock_total} stok web ·{" "}
                                    {webOverview.orders_total} order ·{" "}
                                    {webOverview.customers_count} pelanggan)
                                </span>
                                <span className="text-[11px] text-text-muted">
                                    Sinkron:{" "}
                                    {formatDateTime(webOverview.last_synced_at)}
                                </span>
                            </div>
                        )}
                    </SectionCard>
                    </div>

                    <div className="grid grid-cols-1 gap-4 sm:gap-5 lg:grid-cols-2 lg:gap-6">
                        <div id="sec-shopee-shop" className="scroll-mt-20">
                        <SectionCard title="Koneksi Toko Shopee">
                            <div className="space-y-3.5">
                                <div className="inline-flex items-center gap-1.5 rounded-md border border-emerald-200 bg-emerald-50 px-2.5 py-1 text-[12px] font-medium text-success">
                                    Koneksi Langsung · Toko Asli (Production)
                                </div>
                                <Field
                                    label="Partner ID Shopee"
                                    value={form.data.shopee_partner_id}
                                    onChange={(v) =>
                                        form.setData("shopee_partner_id", v)
                                    }
                                />
                                <SecretInput
                                    label="Partner Key Shopee"
                                    {...secretProps("shopee_partner_key")}
                                />
                                {callbackUrls?.shopee && (
                                    <p className="rounded-xl bg-surface-muted px-3 py-2 text-[11px] text-text-muted">
                                        Redirect URL OAuth Shopee:{" "}
                                        <span className="break-all font-mono text-navy">
                                            {callbackUrls.shopee}
                                        </span>
                                    </p>
                                )}
                                <p className="rounded-xl bg-surface-muted px-3 py-2 text-[11px] text-text-muted">
                                    Alamat Webhook Shopee:{" "}
                                    <span className="break-all font-mono text-navy">
                                        {webhookUrls.shopee}
                                    </span>
                                </p>
                            </div>
                        </SectionCard>
                        </div>

                        <div id="sec-tiktok-shop" className="scroll-mt-20">
                        <SectionCard title="Koneksi Toko TikTok Shop">
                            <div className="space-y-3.5">
                                <div className="inline-flex items-center gap-1.5 rounded-md border border-emerald-200 bg-emerald-50 px-2.5 py-1 text-[12px] font-medium text-success">
                                    Koneksi Langsung · Toko Asli (Production)
                                </div>
                                <Field
                                    label="App Key TikTok"
                                    value={form.data.tiktok_app_key}
                                    onChange={(v) =>
                                        form.setData("tiktok_app_key", v)
                                    }
                                />
                                <SecretInput
                                    label="App Secret TikTok"
                                    {...secretProps("tiktok_app_secret")}
                                />
                                <Field
                                    label="Service ID TikTok Partner Center"
                                    value={form.data.tiktok_service_id}
                                    onChange={(v) =>
                                        form.setData("tiktok_service_id", v)
                                    }
                                    placeholder="Dipakai untuk tombol Sambungkan Akun"
                                    error={form.errors.tiktok_service_id}
                                />
                                <label className="flex items-start gap-2 rounded-xl border border-border-subtle bg-surface-muted/50 px-3 py-2 text-[11px] text-text-primary">
                                    <input
                                        type="checkbox"
                                        checked={
                                            form.data.tiktok_auto_sync_analytics
                                        }
                                        onChange={(e) =>
                                            form.setData(
                                                "tiktok_auto_sync_analytics",
                                                e.target.checked,
                                            )
                                        }
                                        className="mt-0.5 accent-navy"
                                    />
                                    <span>
                                        Tarik otomatis data{" "}
                                        <strong>
                                            TikTok Live dan Konten Video
                                        </strong>{" "}
                                        via Analytics API setiap kali sinkron
                                        otomatis berjalan (butuh scope{" "}
                                        <code className="font-mono">
                                            data.shop_analytics.public.read
                                        </code>
                                        ).
                                    </span>
                                </label>
                                <p className="rounded-xl bg-surface-muted px-3 py-2 text-[11px] text-text-muted">
                                    Alamat Webhook TikTok:{" "}
                                    <span className="break-all font-mono text-navy">
                                        {webhookUrls.tiktok}
                                    </span>
                                </p>
                                <TikTokWebhookManager
                                    shopConnected={Boolean(
                                        marketplaceWarehouse?.tiktok
                                            .shop_connected,
                                    )}
                                    webhookUrl={webhookUrls.tiktok}
                                />
                            </div>
                        </SectionCard>
                        </div>
                    </div>

                    <div id="sec-warehouse-api" className="scroll-mt-20">
                    <SectionCard title="API Stok dan Gudang Marketplace (TikTok Shop dan Shopee)">
                        <p className="mb-3 text-xs text-text-muted">
                            Sambungkan kredensial API dan ID Gudang agar CRM bisa menarik daftar gudang asli serta menginput stok langsung ke TikTok Shop (
                            <code className="font-mono">
                                /logistics/202309/warehouses
                            </code>{" "}
                            dan{" "}
                            <code className="font-mono">
                                /inventory/update
                            </code>
                            ) maupun Shopee (
                            <code className="font-mono">
                                v2.shop.get_warehouse_detail
                            </code>{" "}
                            dan{" "}
                            <code className="font-mono">
                                v2.product.update_stock
                            </code>
                            ).
                        </p>

                        <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
                            <div className="space-y-3 rounded-xl border border-border-subtle p-3.5">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <p className="text-xs font-semibold text-navy">
                                        1. API Gudang dan Stok TikTok Shop
                                    </p>
                                    <span
                                        className={`inline-flex items-center rounded-full border px-2 py-0.5 text-[11px] font-semibold ${
                                            marketplaceWarehouse?.tiktok
                                                .shop_connected
                                                ? "border-emerald-200 bg-emerald-50 text-emerald-800"
                                                : "border-amber-200 bg-amber-50 text-amber-800"
                                        }`}
                                    >
                                        {marketplaceWarehouse?.tiktok
                                            .shop_connected
                                            ? `Toko Aktif${marketplaceWarehouse.tiktok.shop_id ? ` · ${marketplaceWarehouse.tiktok.shop_id}` : ""}`
                                            : "Toko Belum Terhubung"}
                                    </span>
                                </div>

                                <Field
                                    label="App Key Gudang TikTok (Opsional jika sama dengan Toko TikTok)"
                                    value={form.data.tiktok_warehouse_app_key}
                                    onChange={(v) =>
                                        form.setData(
                                            "tiktok_warehouse_app_key",
                                            v,
                                        )
                                    }
                                    placeholder="Kosongkan untuk pakai App Key Toko TikTok utama"
                                    error={
                                        form.errors.tiktok_warehouse_app_key
                                    }
                                />
                                <SecretInput
                                    label="App Secret Gudang TikTok (Opsional jika sama)"
                                    {...secretProps(
                                        "tiktok_warehouse_app_secret",
                                    )}
                                />
                                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                    <Field
                                        label="Service ID Gudang (Opsional)"
                                        value={
                                            form.data
                                                .tiktok_warehouse_service_id
                                        }
                                        onChange={(v) =>
                                            form.setData(
                                                "tiktok_warehouse_service_id",
                                                v,
                                            )
                                        }
                                        placeholder="Service ID Partner Center"
                                        error={
                                            form.errors
                                                .tiktok_warehouse_service_id
                                        }
                                    />
                                    <Field
                                        label="Warehouse ID TikTok Shop"
                                        value={form.data.tiktok_warehouse_id}
                                        onChange={(v) =>
                                            form.setData(
                                                "tiktok_warehouse_id",
                                                v,
                                            )
                                        }
                                        placeholder="Contoh: 7068517275539719942"
                                        error={form.errors.tiktok_warehouse_id}
                                    />
                                </div>

                                <p className="rounded-lg bg-surface-muted px-2.5 py-2 text-[11px] text-text-muted">
                                    Scope wajib di TikTok Partner Center:{" "}
                                    <code className="font-mono text-text-primary">
                                        seller.logistics
                                    </code>{" "}
                                    (Logistics Basic),{" "}
                                    <code className="font-mono text-text-primary">
                                        seller.product.basic
                                    </code>
                                    ,{" "}
                                    <code className="font-mono text-text-primary">
                                        seller.product.write
                                    </code>
                                    . Stok gudang FBT tidak dapat diubah via API.
                                </p>

                                <MarketplaceWarehouseTester
                                    platform="tiktok"
                                    onSelectId={(id) =>
                                        form.setData("tiktok_warehouse_id", id)
                                    }
                                />
                            </div>

                            <div className="space-y-3 rounded-xl border border-border-subtle p-3.5">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <p className="text-xs font-semibold text-navy">
                                        2. API Gudang dan Stok Shopee
                                    </p>
                                    <span
                                        className={`inline-flex items-center rounded-full border px-2 py-0.5 text-[11px] font-semibold ${
                                            marketplaceWarehouse?.shopee
                                                .shop_connected
                                                ? "border-emerald-200 bg-emerald-50 text-emerald-800"
                                                : "border-amber-200 bg-amber-50 text-amber-800"
                                        }`}
                                    >
                                        {marketplaceWarehouse?.shopee
                                            .shop_connected
                                            ? `Toko Aktif${marketplaceWarehouse.shopee.shop_id ? ` · ${marketplaceWarehouse.shopee.shop_id}` : ""}`
                                            : "Toko Belum Terhubung"}
                                    </span>
                                </div>

                                <Field
                                    label="Partner ID Gudang Shopee (Opsional jika sama dengan Toko Shopee)"
                                    value={
                                        form.data.shopee_warehouse_partner_id
                                    }
                                    onChange={(v) =>
                                        form.setData(
                                            "shopee_warehouse_partner_id",
                                            v,
                                        )
                                    }
                                    placeholder="Kosongkan untuk pakai Partner ID Shopee utama"
                                    error={
                                        form.errors.shopee_warehouse_partner_id
                                    }
                                />
                                <SecretInput
                                    label="Partner Key Gudang Shopee (Opsional jika sama)"
                                    {...secretProps(
                                        "shopee_warehouse_partner_key",
                                    )}
                                />
                                <Field
                                    label="Location ID Gudang Shopee"
                                    value={
                                        form.data.shopee_warehouse_location_id
                                    }
                                    onChange={(v) =>
                                        form.setData(
                                            "shopee_warehouse_location_id",
                                            v,
                                        )
                                    }
                                    placeholder="Contoh: IDZ (wajib untuk Multi-Warehouse Shopee)"
                                    error={
                                        form.errors.shopee_warehouse_location_id
                                    }
                                />

                                <p className="rounded-lg bg-surface-muted px-2.5 py-2 text-[11px] text-text-muted">
                                    Modul wajib di Shopee Open Platform:{" "}
                                    <code className="font-mono text-text-primary">
                                        Product
                                    </code>{" "}
                                    dan{" "}
                                    <code className="font-mono text-text-primary">
                                        Shop
                                    </code>{" "}
                                    (menggunakan{" "}
                                    <code className="font-mono text-text-primary">
                                        seller_stock
                                    </code>
                                    ; hanya stok seller yang bisa diubah, bukan{" "}
                                    <code className="font-mono text-text-primary">
                                        shopee_stock
                                    </code>
                                    ).
                                </p>

                                <MarketplaceWarehouseTester
                                    platform="shopee"
                                    onSelectId={(id) =>
                                        form.setData(
                                            "shopee_warehouse_location_id",
                                            id,
                                        )
                                    }
                                />
                            </div>
                        </div>

                        <p className="mt-3 text-[11px] text-text-muted">
                            Setelah mengisi API Key atau memilih{" "}
                            <b>Warehouse ID / Location ID</b>, klik{" "}
                            <b>Simpan Pengaturan</b> di bagian bawah halaman ini
                            untuk menyimpan konfigurasi secara permanen.
                        </p>
                    </SectionCard>
                    </div>
                    </div>

                    <div className={showTab("sosial") ? "space-y-4 sm:space-y-6" : "hidden"}>
                    <div id="sec-tiktok-content" className="scroll-mt-20">
                    <SectionCard title="Konten TikTok Organik">
                        {(() => {
                            const tkKey = form.data.tiktok_content_client_key.trim();
                            const looksLikeSecret =
                                tkKey.length >= 28 &&
                                /[A-Z]/.test(tkKey) &&
                                /[a-z]/.test(tkKey);
                            const modeBadge = looksLikeSecret
                                ? {
                                      label: "Format mirip Client Secret",
                                      cls: "border-rose-200 bg-rose-50 text-danger",
                                  }
                                : tkKey.startsWith("sbaw")
                                  ? {
                                        label: "Mode Sandbox (sbaw...)",
                                        cls: "border-amber-200 bg-amber-50 text-amber-800",
                                    }
                                  : tkKey.startsWith("aw")
                                    ? {
                                          label: "Mode Production (aw...)",
                                          cls: "border-emerald-200 bg-emerald-50 text-emerald-700",
                                      }
                                    : null;

                            return (
                                <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                                    <div className="space-y-3">
                                        <div>
                                            <div className="mb-1 flex flex-wrap items-center justify-between gap-2">
                                                <label className="text-xs font-semibold text-text-primary">
                                                    Client Key TikTok for Developers
                                                </label>
                                                {modeBadge && (
                                                    <span
                                                        className={`rounded-md border px-2 py-0.5 text-[11px] font-medium ${modeBadge.cls}`}
                                                    >
                                                        {modeBadge.label}
                                                    </span>
                                                )}
                                            </div>
                                            <input
                                                type="text"
                                                value={
                                                    form.data
                                                        .tiktok_content_client_key
                                                }
                                                onChange={(e) =>
                                                    form.setData(
                                                        "tiktok_content_client_key",
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder="Contoh Sandbox: sbaw... atau Production: aw..."
                                                className="w-full rounded-lg border border-border-subtle bg-surface px-3 py-2 text-[14px] text-text-primary outline-none focus:border-navy sm:text-[13px]"
                                            />
                                            {looksLikeSecret && (
                                                <p className="mt-1 text-xs font-medium text-danger">
                                                    Teks ini terlihat seperti Client Secret (32 huruf besar-kecil). Gunakan Client Key (awalan sbaw... untuk Sandbox atau aw... untuk Production).
                                                </p>
                                            )}
                                            {form.errors
                                                .tiktok_content_client_key && (
                                                <p className="mt-1 text-xs text-danger">
                                                    {
                                                        form.errors
                                                            .tiktok_content_client_key
                                                    }
                                                </p>
                                            )}
                                        </div>
                                        <SecretInput
                                            label="Client Secret TikTok for Developers"
                                            {...secretProps(
                                                "tiktok_content_client_secret",
                                            )}
                                        />
                                        <p className="rounded-xl bg-surface-muted px-3 py-2 text-[11px] text-text-muted">
                                            Daftarkan Redirect URI ini di aplikasi TikTok for Developers (Login Kit + Display API, scope{" "}
                                            <code className="font-mono">
                                                user.info.basic, video.list
                                            </code>
                                            ):{" "}
                                            <span className="break-all font-mono text-navy">
                                                {tiktokContent.redirect_uri}
                                            </span>
                                        </p>
                                        <label className="flex items-start gap-2 rounded-xl border border-border-subtle px-3 py-2 text-xs">
                                            <input
                                                type="checkbox"
                                                checked={
                                                    form.data
                                                        .tiktok_publish_enabled
                                                }
                                                onChange={(e) =>
                                                    form.setData(
                                                        "tiktok_publish_enabled",
                                                        e.target.checked,
                                                    )
                                                }
                                                className="mt-0.5 accent-navy"
                                            />
                                            <span>
                                                <b>
                                                    Izinkan posting video otomatis ke TikTok
                                                </b>
                                                <span className="mt-0.5 block text-[11px] text-text-muted">
                                                    Menambah scope{" "}
                                                    <code className="font-mono">
                                                        video.publish
                                                    </code>
                                                    . Hanya aktifkan jika produk Content Posting API sudah dipasang di tab yang sama (Sandbox atau Production).
                                                </span>
                                                {tiktokContent.connected && (
                                                    <span
                                                        className={`mt-1 block text-[11px] font-semibold ${tiktokContent.can_publish ? "text-emerald-700" : "text-amber-700"}`}
                                                    >
                                                        {tiktokContent.can_publish
                                                            ? "Akun sudah memberi izin posting."
                                                            : "Akun belum memberi izin posting."}
                                                    </span>
                                                )}
                                            </span>
                                        </label>
                                    </div>
                                    <TikTokContentStatus
                                        status={tiktokContent}
                                    />
                                </div>
                            );
                        })()}
                    </SectionCard>
                    </div>

                    <div id="sec-meta" className="scroll-mt-20">
                    <SectionCard title="Meta: Facebook, Instagram, Threads, Meta Ads, dan Pixel CAPI">
                        <div className="space-y-5">
                            <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                                <div className="space-y-3">
                                    <p className="text-xs font-semibold text-navy">
                                        1. Facebook Page dan Instagram Business
                                    </p>
                                    <Field
                                        label="App ID Meta for Developers"
                                        value={form.data.meta_app_id}
                                        onChange={(v) =>
                                            form.setData("meta_app_id", v)
                                        }
                                        error={form.errors.meta_app_id}
                                    />
                                    <SecretInput
                                        label="App Secret Meta for Developers"
                                        {...secretProps("meta_app_secret")}
                                    />
                                    <Field
                                        label="Login Configuration ID (untuk aplikasi tipe Business)"
                                        value={form.data.meta_login_config_id}
                                        onChange={(v) =>
                                            form.setData(
                                                "meta_login_config_id",
                                                v,
                                            )
                                        }
                                        error={form.errors.meta_login_config_id}
                                    />
                                    <p className="rounded-xl bg-surface-muted px-3 py-2 text-[11px] text-text-muted">
                                        Izin penuh: posting konten, analitik
                                        akun, moderasi komentar, Inbox DM IG dan
                                        Messenger (
                                        <code>
                                            instagram_manage_messages,
                                            pages_messaging
                                        </code>
                                        ), dan Meta Ads (
                                        <code>ads_read, ads_management</code>).
                                        Daftarkan Redirect URI ini di Facebook
                                        Login:{" "}
                                        <span className="break-all font-mono text-navy">
                                            {metaConnection?.redirect_uri ?? ""}
                                        </span>
                                    </p>
                                </div>
                                {metaConnection && (
                                    <MetaStatus status={metaConnection} />
                                )}
                            </div>

                            {/* Threads API + Meta Ads + Pixel CAPI */}
                            <div className="grid grid-cols-1 gap-4 border-t border-border-subtle pt-4 lg:grid-cols-2">
                                {/* 2. Threads API */}
                                <div className="space-y-3 rounded-xl border border-border-subtle p-3.5">
                                    <p className="text-xs font-semibold text-navy">
                                        2. Threads API (Tanpa Edit .env)
                                    </p>
                                    <Field
                                        label="Threads App ID"
                                        value={form.data.threads_app_id ?? ""}
                                        onChange={(v) =>
                                            form.setData("threads_app_id", v)
                                        }
                                        error={form.errors.threads_app_id}
                                    />
                                    <SecretInput
                                        label="Threads App Secret"
                                        {...secretProps("threads_app_secret")}
                                    />
                                    {threadsConnection && (
                                        <div className="space-y-2 rounded-lg bg-surface-muted/60 p-2.5 text-[11px]">
                                            <p className="font-semibold text-text-primary">
                                                {threadsConnection.connected
                                                    ? `Tersambung · @${threadsConnection.username ?? "threads"}`
                                                    : threadsConnection.configured
                                                      ? "Siap disambungkan"
                                                      : "Isi App ID dan Secret lalu simpan"}
                                            </p>
                                            <p className="text-text-muted">
                                                Redirect URI:{" "}
                                                <span className="break-all font-mono text-navy">
                                                    {
                                                        threadsConnection.redirect_uri
                                                    }
                                                </span>
                                            </p>
                                            {threadsConnection.configured && (
                                                <div className="flex flex-wrap gap-2 pt-1">
                                                    <a
                                                        href="/agen/jadwal/threads/connect"
                                                        onClick={(e) =>
                                                            guardLocalConnect(
                                                                e,
                                                                threadsConnection.local_server,
                                                                "Threads",
                                                            )
                                                        }
                                                        className={
                                                            threadsConnection.connected
                                                                ? btn.secondary
                                                                : btn.primary
                                                        }
                                                    >
                                                        <PlugZap className="h-3.5 w-3.5" />
                                                        {threadsConnection.connected
                                                            ? "Sambungkan Ulang Threads"
                                                            : "Sambungkan Threads"}
                                                    </a>
                                                    {threadsConnection.connected && (
                                                        <button
                                                            type="button"
                                                            className={btn.ghost}
                                                            onClick={() => {
                                                                if (
                                                                    !window.confirm(
                                                                        "Putuskan sambungan Threads API? Penjadwalan dan sinkron Threads akan berhenti sampai disambungkan ulang.",
                                                                    )
                                                                ) {
                                                                    return;
                                                                }
                                                                router.delete(
                                                                    "/agen/jadwal/threads",
                                                                    {
                                                                        preserveScroll: true,
                                                                    },
                                                                );
                                                            }}
                                                        >
                                                            Putuskan
                                                        </button>
                                                    )}
                                                </div>
                                            )}
                                            {threadsConnection.connected &&
                                                threadsConnection.problem && (
                                                    <p className="rounded-lg bg-red-50 px-2 py-1.5 text-red-800">
                                                        Threads menolak sambungan:{" "}
                                                        {threadsConnection.problem}
                                                    </p>
                                                )}
                                            {threadsConnection.connected && (
                                                <SocialPermissionCheck
                                                    url="/settings/threads/check"
                                                    label="Threads"
                                                />
                                            )}
                                        </div>
                                    )}
                                </div>

                                {/* 3. Meta Ads + Meta Pixel CAPI */}
                                <div className="space-y-3 rounded-xl border border-border-subtle p-3.5">
                                    <p className="text-xs font-semibold text-navy">
                                        3. Meta Ads (Iklan) dan Meta Pixel CAPI
                                        (Website junso.id)
                                    </p>
                                    <Field
                                        label="Meta Ad Account ID (contoh: act_1234567890)"
                                        value={
                                            form.data.meta_ad_account_id ?? ""
                                        }
                                        onChange={(v) =>
                                            form.setData(
                                                "meta_ad_account_id",
                                                v,
                                            )
                                        }
                                        error={form.errors.meta_ad_account_id}
                                    />
                                    <Field
                                        label="Meta Pixel ID / Dataset ID"
                                        value={form.data.meta_pixel_id ?? ""}
                                        onChange={(v) =>
                                            form.setData("meta_pixel_id", v)
                                        }
                                        error={form.errors.meta_pixel_id}
                                    />
                                    <SecretInput
                                        label="Meta Conversions API (CAPI) Access Token"
                                        {...secretProps(
                                            "meta_capi_access_token",
                                        )}
                                    />
                                    <Field
                                        label="Test Event Code CAPI (opsional, untuk uji di Events Manager)"
                                        value={
                                            form.data
                                                .meta_capi_test_event_code ?? ""
                                        }
                                        onChange={(v) =>
                                            form.setData(
                                                "meta_capi_test_event_code",
                                                v,
                                            )
                                        }
                                        error={
                                            form.errors
                                                .meta_capi_test_event_code
                                        }
                                    />
                                    <label className="flex cursor-pointer items-start gap-2 rounded-lg bg-surface-muted/60 p-2.5 text-xs">
                                        <input
                                            type="checkbox"
                                            checked={
                                                !!form.data.meta_capi_enabled
                                            }
                                            onChange={(e) =>
                                                form.setData(
                                                    "meta_capi_enabled",
                                                    e.target.checked,
                                                )
                                            }
                                            className="mt-0.5 h-4 w-4 rounded border-border-subtle text-navy"
                                        />
                                        <span>
                                            <span className="font-semibold text-text-primary">
                                                Aktifkan Meta Conversions API
                                                (CAPI) otomatis
                                            </span>
                                            <span className="mt-0.5 block text-[11px] text-text-muted">
                                                Setiap pesanan lunas dari
                                                website junso.id otomatis
                                                mengirim event Purchase
                                                terenkripsi SHA-256 ke Meta
                                                Pixel agar optimasi iklan makin
                                                akurat.
                                            </span>
                                        </span>
                                    </label>
                                </div>
                            </div>
                        </div>
                    </SectionCard>
                    </div>

                    <div id="sec-shopee-media" className="scroll-mt-20">
                    <SectionCard title="Shopee Video dan Shopee Live">
                        <p className="mb-3 text-xs text-text-muted">
                            Sesuai dokumentasi Shopee Open Platform v2, fitur{" "}
                            <b>Shopee Video Management</b> (
                            <code>v2.video</code>) dan{" "}
                            <b>Livestream Management</b> (
                            <code>v2.livestream</code>, User-type API)
                            menggunakan App Type terpisah dari{" "}
                            <i>Seller In-House System</i>. Isi jika Anda sudah
                            membuat App-nya di <code>open.shopee.com</code>.
                        </p>
                        <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
                            <div className="space-y-3 rounded-xl border border-border-subtle p-3.5">
                                <p className="text-xs font-semibold text-text-primary">
                                    1. Shopee Video (
                                    <code>v2.video.get_video_list</code>)
                                </p>
                                <Field
                                    label="Partner ID Shopee Video"
                                    value={form.data.shopee_video_partner_id}
                                    onChange={(v) =>
                                        form.setData(
                                            "shopee_video_partner_id",
                                            v,
                                        )
                                    }
                                    error={form.errors.shopee_video_partner_id}
                                />
                                <SecretInput
                                    label="Partner Key Shopee Video"
                                    {...secretProps("shopee_video_partner_key")}
                                />
                                {shopeeVideo && (
                                    <>
                                        <p className="rounded-lg bg-surface-muted px-2.5 py-1.5 text-[11px] text-text-muted">
                                            Redirect URL:{" "}
                                            <span className="break-all font-mono text-navy">
                                                {shopeeVideo.redirect_uri}
                                            </span>
                                        </p>
                                        <ShopeeMediaStatus
                                            kind="video"
                                            configured={shopeeVideo.configured}
                                            connected={shopeeVideo.connected}
                                            accountLabel={
                                                shopeeVideo.account_id
                                            }
                                            lastSyncedAt={
                                                shopeeVideo.last_synced_at
                                            }
                                            lastError={shopeeVideo.last_error}
                                        />
                                    </>
                                )}
                            </div>

                            <div className="space-y-3 rounded-xl border border-border-subtle p-3.5">
                                <p className="text-xs font-semibold text-text-primary">
                                    2. Shopee Live (<code>v2.livestream</code> ·
                                    User OAuth)
                                </p>
                                <Field
                                    label="Partner ID Shopee Live"
                                    value={form.data.shopee_live_partner_id}
                                    onChange={(v) =>
                                        form.setData(
                                            "shopee_live_partner_id",
                                            v,
                                        )
                                    }
                                    error={form.errors.shopee_live_partner_id}
                                />
                                <SecretInput
                                    label="Partner Key Shopee Live"
                                    {...secretProps("shopee_live_partner_key")}
                                />
                                {shopeeLive && (
                                    <>
                                        <p className="rounded-lg bg-surface-muted px-2.5 py-1.5 text-[11px] text-text-muted">
                                            Redirect URL:{" "}
                                            <span className="break-all font-mono text-navy">
                                                {shopeeLive.redirect_uri}
                                            </span>
                                        </p>
                                        <ShopeeMediaStatus
                                            kind="live"
                                            configured={shopeeLive.configured}
                                            connected={shopeeLive.connected}
                                            accountLabel={
                                                shopeeLive.user_id
                                                    ? `User #${shopeeLive.user_id}`
                                                    : null
                                            }
                                            lastSyncedAt={
                                                shopeeLive.last_synced_at
                                            }
                                            lastError={shopeeLive.last_error}
                                        />
                                    </>
                                )}
                            </div>
                        </div>
                    </SectionCard>
                    </div>
                    </div>

                    <div className={showTab("ai") ? "space-y-4 sm:space-y-6" : "hidden"}>
                    <div id="sec-ai-asisten" className="scroll-mt-20">
                    <SectionCard title="Asisten AI">
                        <div className="grid grid-cols-1 gap-5 lg:grid-cols-[220px_minmax(0,1fr)]">
                            <AssistantIdentity
                                name={
                                    form.data.assistant_name || "Asisten Junso"
                                }
                                avatarUrl={assistant?.avatar_url ?? null}
                            />

                            <div className="space-y-4">
                                <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                                    <Field
                                        label="Nama Asisten"
                                        value={form.data.assistant_name}
                                        onChange={(v) =>
                                            form.setData("assistant_name", v)
                                        }
                                        placeholder="Asisten Junso"
                                        error={form.errors.assistant_name}
                                    />
                                    <div>
                                        <label className="mb-1 block text-xs font-semibold text-text-primary">
                                            Jam Update Harian (WIB)
                                        </label>
                                        <input
                                            type="time"
                                            value={
                                                form.data
                                                    .assistant_briefing_time ||
                                                "07:00"
                                            }
                                            onChange={(e) =>
                                                form.setData(
                                                    "assistant_briefing_time",
                                                    e.target.value,
                                                )
                                            }
                                            className="w-full rounded-lg border border-border-subtle px-3.5 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                        />
                                        {form.errors
                                            .assistant_briefing_time && (
                                            <p className="mt-1 text-xs text-danger">
                                                Format jam harus JJ:MM, misalnya
                                                07:00.
                                            </p>
                                        )}
                                    </div>
                                </div>

                                <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
                                    <div>
                                        <label className="mb-1 block text-xs font-semibold text-text-primary">
                                            Penyedia AI
                                        </label>
                                        <select
                                            value={form.data.ai_provider}
                                            onChange={(e) => {
                                                const next = e.target.value as
                                                    | "local"
                                                    | "gemini"
                                                    | "openai";
                                                form.setData(
                                                    "ai_provider",
                                                    next,
                                                );
                                                if (
                                                    next === "gemini" &&
                                                    (!form.data.ai_model ||
                                                        form.data.ai_model.startsWith(
                                                            "gpt-",
                                                        ))
                                                ) {
                                                    form.setData(
                                                        "ai_model",
                                                        "gemini-3.5-flash-lite",
                                                    );
                                                } else if (
                                                    next === "openai" &&
                                                    (!form.data.ai_model ||
                                                        form.data.ai_model.startsWith(
                                                            "gemini-",
                                                        ))
                                                ) {
                                                    form.setData(
                                                        "ai_model",
                                                        "gpt-4o-mini",
                                                    );
                                                }
                                            }}
                                            className="w-full rounded-xl border border-border-subtle bg-surface px-3 py-2 text-xs outline-none focus:border-navy"
                                        >
                                            <option value="gemini">
                                                Google Gemini API (Rekomendasi)
                                            </option>
                                            <option value="openai">
                                                OpenAI API (Chat dan Laporan)
                                            </option>
                                            <option value="local">
                                                Tanpa AI, mesin data bawaan
                                            </option>
                                        </select>
                                    </div>
                                    <Field
                                        label="Nama Model AI"
                                        value={form.data.ai_model}
                                        onChange={(v) =>
                                            form.setData("ai_model", v)
                                        }
                                        placeholder={
                                            form.data.ai_provider === "openai"
                                                ? "gpt-4o-mini"
                                                : "gemini-3.5-flash-lite"
                                        }
                                    />
                                    <SecretInput
                                        label={
                                            form.data.ai_provider === "openai"
                                                ? "Kunci API OpenAI"
                                                : "Kunci API Gemini"
                                        }
                                        {...secretProps("ai_api_key")}
                                    />
                                    <SecretInput
                                        label="Kunci YouTube Data API untuk Analisis Link"
                                        {...secretProps("youtube_api_key")}
                                    />
                                </div>

                                {form.data.ai_provider === "gemini" && (
                                    <div className="space-y-2.5 rounded-xl border border-indigo-200/80 bg-indigo-50/45 p-3.5">
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <p className="text-xs font-semibold text-navy">
                                                Pilih Cepat Model Google Gemini
                                            </p>
                                            <a
                                                href="https://aistudio.google.com/apikey"
                                                target="_blank"
                                                rel="noreferrer noopener"
                                                className="inline-flex items-center gap-1 rounded-lg bg-navy px-2.5 py-1 text-[11px] font-semibold text-white transition-colors hover:bg-navy-hover"
                                            >
                                                Buat API Key di Google AI Studio
                                                →
                                            </a>
                                        </div>
                                        <div className="flex flex-wrap gap-1.5">
                                            {[
                                                {
                                                    id: "gemini-3.5-flash-lite",
                                                    note: "Rekomendasi · Cepat dan Super Hemat",
                                                },
                                                {
                                                    id: "gemini-3.5-flash",
                                                    note: "Lebih Cerdas dan Seimbang",
                                                },
                                                {
                                                    id: "gemini-3.8-flash",
                                                    note: "Analisis Paling Dalam",
                                                },
                                            ].map((m) => {
                                                const active =
                                                    (form.data.ai_model ||
                                                        "gemini-3.5-flash-lite") ===
                                                    m.id;
                                                return (
                                                    <button
                                                        key={m.id}
                                                        type="button"
                                                        onClick={() =>
                                                            form.setData(
                                                                "ai_model",
                                                                m.id,
                                                            )
                                                        }
                                                        className={`rounded-lg border px-2.5 py-1.5 text-left text-[11px] transition-all ${
                                                            active
                                                                ? "border-navy bg-navy text-white shadow-2xs"
                                                                : "border-border-subtle bg-surface text-text-primary hover:border-navy/40"
                                                        }`}
                                                    >
                                                        <span className="block font-mono font-semibold">
                                                            {m.id}
                                                        </span>
                                                        <span
                                                            className={`block text-[10px] ${active ? "text-white/80" : "text-text-muted"}`}
                                                        >
                                                            {m.note}
                                                        </span>
                                                    </button>
                                                );
                                            })}
                                        </div>
                                        <p className="text-[11px] leading-relaxed text-text-muted">
                                            Status Kunci API:{" "}
                                            {secretsSet.ai_api_key ? (
                                                <span className="font-semibold text-emerald-700">
                                                    Sudah tersimpan · Gemini AI
                                                    siap dipakai
                                                </span>
                                            ) : (
                                                <span className="font-semibold text-amber-800">
                                                    Belum diisi — buat kunci
                                                    gratis di Google AI Studio,
                                                    tempel di kolom Kunci API
                                                    Gemini, lalu klik Simpan.
                                                </span>
                                            )}{" "}
                                            Setelah simpan, uji koneksi live di{" "}
                                            <a
                                                href="/admin/tokens"
                                                className="font-semibold text-navy hover:underline"
                                            >
                                                Monitor Token dan AI
                                            </a>
                                            .
                                        </p>
                                    </div>
                                )}

                                <div
                                    className="grid grid-cols-1 gap-4 sm:grid-cols-2"
                                    data-tour="settings-ai-engine"
                                >
                                    <div>
                                        <Field
                                            label="Model Berat untuk Analisis Rumit (opsional)"
                                            value={form.data.ai_heavy_model}
                                            onChange={(v) =>
                                                form.setData("ai_heavy_model", v)
                                            }
                                            placeholder={
                                                form.data.ai_provider === "openai"
                                                    ? "gpt-4o"
                                                    : "gemini-3.5-flash"
                                            }
                                        />
                                        <p className="mt-1 text-[11px] text-text-muted">
                                            Dipakai AI asisten hanya untuk
                                            strategi, proyeksi, perbandingan,
                                            atau pertanyaan panjang. Pertanyaan
                                            biasa tetap memakai model utama
                                            yang hemat.
                                        </p>
                                    </div>
                                    <div>
                                        <label className="mb-1 block text-xs font-semibold text-text-primary">
                                            Batas Token AI Asisten per Orang
                                            per Hari (0 = tanpa batas)
                                        </label>
                                        <input
                                            type="number"
                                            min={0}
                                            step={1000}
                                            value={
                                                form.data
                                                    .ai_user_daily_token_limit
                                            }
                                            onChange={(e) =>
                                                form.setData(
                                                    "ai_user_daily_token_limit",
                                                    Math.max(
                                                        0,
                                                        Number(
                                                            e.target.value,
                                                        ) || 0,
                                                    ),
                                                )
                                            }
                                            className="w-full rounded-lg border border-border-subtle px-3.5 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                        />
                                        <p className="mt-1 text-[11px] text-text-muted">
                                            Supaya satu akun tidak menghabiskan
                                            kuota AI seluruh tim.
                                        </p>
                                    </div>
                                </div>

                                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                    <div>
                                        <label className="mb-1 block text-xs font-semibold text-text-primary">
                                            Batas Token AI Harian (0 = tanpa
                                            batas)
                                        </label>
                                        <input
                                            type="number"
                                            min={0}
                                            step={1000}
                                            value={
                                                form.data.ai_daily_token_limit
                                            }
                                            onChange={(e) =>
                                                form.setData(
                                                    "ai_daily_token_limit",
                                                    Math.max(
                                                        0,
                                                        Number(
                                                            e.target.value,
                                                        ) || 0,
                                                    ),
                                                )
                                            }
                                            className="w-full rounded-lg border border-border-subtle px-3.5 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                        />
                                        <p className="mt-1 text-[11px] text-text-muted">
                                            Peringatan otomatis dikirim saat
                                            pemakaian harian ≥ 80% dan kritis
                                            saat 100%.
                                        </p>
                                    </div>
                                    <div>
                                        <label className="mb-1 block text-xs font-semibold text-text-primary">
                                            Batas Token AI Bulanan (0 = tanpa
                                            batas)
                                        </label>
                                        <input
                                            type="number"
                                            min={0}
                                            step={10000}
                                            value={
                                                form.data.ai_monthly_token_limit
                                            }
                                            onChange={(e) =>
                                                form.setData(
                                                    "ai_monthly_token_limit",
                                                    Math.max(
                                                        0,
                                                        Number(
                                                            e.target.value,
                                                        ) || 0,
                                                    ),
                                                )
                                            }
                                            className="w-full rounded-lg border border-border-subtle px-3.5 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                        />
                                        <p className="mt-1 text-[11px] text-text-muted">
                                            Bantu kontrol biaya Gemini / OpenAI
                                            bulanan secara real-time.
                                        </p>
                                    </div>
                                </div>

                                <p className="text-[11.5px] leading-snug text-text-muted">
                                    Asisten membaca data sesuai peran (Karyawan tanpa akses rupiah; sandi, token, dan kunci API selalu terlindungi). Tanpa kunci AI, mesin data bawaan tetap aktif.
                                </p>

                                <AssistantActions />
                            </div>
                        </div>
                    </SectionCard>
                    </div>
                    </div>

                    <div className={showTab("sosial") ? "space-y-4 sm:space-y-6" : "hidden"}>
                    <div id="sec-posting-otomatis" className="scroll-mt-20">
                    <SectionCard title="Posting Otomatis dan Domain Formulir">
                        <div className="space-y-4">
                            <label className="flex items-start gap-2 rounded-xl border border-border-subtle px-3.5 py-2.5 text-xs">
                                <input
                                    type="checkbox"
                                    checked={Boolean(form.data.social_publish_enabled)}
                                    onChange={(e) =>
                                        form.setData(
                                            "social_publish_enabled",
                                            e.target.checked,
                                        )
                                    }
                                    className="mt-0.5 accent-navy"
                                />
                                <span>
                                    <b>
                                        Nyalakan mesin posting otomatis di
                                        server ini
                                    </b>
                                    <span className="mt-0.5 block text-[11px] text-text-muted">
                                        Kirim jadwal posting IG, FB, Threads, dan TikTok otomatis tepat jam. Khusus server hosting (terkunci ke domain server).
                                    </span>
                                    {form.errors.social_publish_enabled && (
                                        <span className="mt-1 block text-[11px] font-semibold text-danger">
                                            {form.errors.social_publish_enabled}
                                        </span>
                                    )}
                                </span>
                            </label>
                            {socialPublish && (
                                <p
                                    className={`rounded-lg px-3 py-2 text-[11px] ${socialPublish.active ? "bg-emerald-50 text-emerald-800" : "bg-amber-50 text-amber-800"}`}
                                >
                                    {socialPublish.active
                                        ? socialPublish.from_env
                                            ? "Aktif di server ini, dinyalakan dari file .env server."
                                            : `Aktif di server ini, terkunci ke ${socialPublish.locked_host}.`
                                        : !socialPublish.production
                                          ? "Tidak aktif. Server ini bukan hosting, jadi posting otomatis memang dimatikan."
                                          : socialPublish.locked_host &&
                                              socialPublish.locked_host !==
                                                  socialPublish.app_host
                                            ? `Tidak aktif. Sakelar dinyalakan di ${socialPublish.locked_host}, bukan di server ini. Matikan, simpan, lalu nyalakan lagi di sini.`
                                            : "Tidak aktif. Centang kotak di atas lalu simpan untuk menyalakan."}
                                </p>
                            )}
                            <div>
                                <Field
                                    label="Domain khusus formulir affiliate, boleh kosong"
                                    value={form.data.public_form_host ?? ""}
                                    onChange={(v) =>
                                        form.setData("public_form_host", v)
                                    }
                                    placeholder="form.junso.id"
                                    error={form.errors.public_form_host}
                                />
                                <p className="mt-1 text-[11px] text-text-muted">
                                    Domain khusus ini hanya membuka formulir affiliate (halaman login dan CRM diblokir). Arahkan domain ke hosting terlebih dahulu.
                                </p>
                            </div>
                        </div>
                    </SectionCard>
                    </div>
                    </div>

                    <div className={showTab("toko") ? "space-y-4 sm:space-y-6" : "hidden"}>
                    <div id="sec-sync-config" className="scroll-mt-20">
                    <SectionCard title="Pengaturan Sinkronisasi">
                        <label className="flex items-center gap-2 rounded-xl border border-border-subtle bg-surface-muted/50 px-3.5 py-2.5 text-xs">
                            <input
                                type="checkbox"
                                checked={form.data.auto_sync_stock}
                                onChange={(e) =>
                                    form.setData(
                                        "auto_sync_stock",
                                        e.target.checked,
                                    )
                                }
                                className="accent-navy"
                            />
                            Perbarui stok ke semua toko secara otomatis setiap
                            kali ada pesanan baru atau perubahan stok gudang
                        </label>
                    </SectionCard>
                    </div>
                    </div>

                    <div className={showTab("notifikasi") ? "space-y-4 sm:space-y-6" : "hidden"}>
                    <div id="sec-alert-admin" className="scroll-mt-20">
                    <SectionCard title="Notifikasi Gangguan ke Administrator (Real-Time)">
                        <p className="mb-3 text-xs leading-relaxed text-text-muted">
                            Setiap kali API TikTok Shop, Shopee, Website
                            junso.id, Webhook, push stok, atau refresh token
                            mengalami error, peringatan otomatis langsung tampil
                            di banner dan menu <strong>Alert Sistem</strong>{" "}
                            Administrator. Isi Telegram atau Email di bawah jika
                            ingin menerima peringatan juga di luar browser.
                        </p>
                        <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                            <SecretInput
                                label="Token Bot Telegram (Opsional)"
                                {...secretProps("alert_telegram_bot_token")}
                            />
                            <Field
                                label="Chat ID Telegram Administrator (Opsional)"
                                value={form.data.alert_telegram_chat_id}
                                onChange={(v) =>
                                    form.setData("alert_telegram_chat_id", v)
                                }
                                placeholder="mis. 123456789 atau -100xxxxxxxxxx"
                                error={form.errors.alert_telegram_chat_id}
                            />
                        </div>
                        <div className="mt-3 space-y-3">
                            <label className="flex items-center gap-2 rounded-xl border border-border-subtle bg-surface-muted/50 px-3.5 py-2.5 text-xs">
                                <input
                                    type="checkbox"
                                    checked={form.data.alert_email_enabled}
                                    onChange={(e) =>
                                        form.setData(
                                            "alert_email_enabled",
                                            e.target.checked,
                                        )
                                    }
                                    className="accent-navy"
                                />
                                Kirim juga alert gangguan ke Email Administrator
                                (memakai konfigurasi SMTP/MAIL server)
                            </label>
                            <Field
                                label="Daftar Email Penerima Alert (Opsional — kosongkan untuk kirim ke semua akun Administrator aktif)"
                                value={form.data.alert_email_recipients}
                                onChange={(v) =>
                                    form.setData("alert_email_recipients", v)
                                }
                                placeholder="admin@junso.id, it@junso.id"
                                error={form.errors.alert_email_recipients}
                            />
                        </div>
                        <div className="mt-3 flex flex-wrap items-center justify-between gap-2">
                            <span className="text-[11px] text-text-muted">
                                Simpan pengaturan lebih dulu sebelum menguji
                                kirim notifikasi.
                            </span>
                            <button
                                type="button"
                                onClick={() =>
                                    router.post(
                                        "/settings/alerts/test",
                                        {},
                                        { preserveScroll: true },
                                    )
                                }
                                className={btn.secondary}
                            >
                                <BellRing className="h-3.5 w-3.5" />
                                Kirim Tes Alert Administrator
                            </button>
                        </div>
                    </SectionCard>
                    </div>
                    </div>

                    <div className={showTab("sosial") ? "space-y-4 sm:space-y-6" : "hidden"}>
                    <div id="sec-tiktok-ads" className="scroll-mt-20">
                    <SectionCard
                        title="TikTok Ads API (GMV Max dan Blended ROAS)"
                        subtitle="Hubungkan Advertiser ID dan Access Token TikTok Ads untuk sinkron biaya iklan dan ROAS."
                    >
                        <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
                            <Field
                                label="Advertiser ID TikTok Ads"
                                value={form.data.tiktok_ads_advertiser_id}
                                onChange={(v) =>
                                    form.setData("tiktok_ads_advertiser_id", v)
                                }
                                placeholder="mis. 7391234567890123456"
                                error={form.errors.tiktok_ads_advertiser_id}
                            />
                            <SecretInput
                                label="Access Token TikTok Ads API"
                                {...secretProps("tiktok_ads_access_token")}
                            />
                        </div>
                    </SectionCard>
                    </div>
                    </div>

                    <div className={showTab("akuntansi") ? "space-y-4 sm:space-y-6" : "hidden"}>
                    <div id="sec-accurate-api" className="scroll-mt-20">
                    <SectionCard
                        title="Accurate Online API (OAuth2 Langsung)"
                        subtitle={
                            accurateApi?.connected
                                ? `Database aktif: ${accurateApi.db_name || "Accurate Online"}`
                                : "Isi Client ID dan Client Secret dari Developer Portal Accurate Online untuk sinkron saldo kas/bank dan dorong faktur harian."
                        }
                    >
                        <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
                            <Field
                                label="Client ID Accurate Online"
                                value={form.data.accurate_client_id}
                                onChange={(v) =>
                                    form.setData("accurate_client_id", v)
                                }
                                placeholder="Client ID dari accurate.id"
                                error={form.errors.accurate_client_id}
                            />
                            <SecretInput
                                label="Client Secret Accurate Online"
                                {...secretProps("accurate_client_secret")}
                            />
                        </div>
                        {callbackUrls?.accurate && (
                            <p className="mt-2.5 text-[11px] text-text-muted">
                                Redirect URI OAuth:{" "}
                                <code className="rounded bg-surface-muted px-1.5 py-0.5 font-mono text-navy">
                                    {callbackUrls.accurate}
                                </code>
                            </p>
                        )}
                        {accurateApi?.client_configured && (
                            <div className="mt-3">
                                <a
                                    href="/auth/accurate/redirect"
                                    className={btn.secondary}
                                >
                                    <PlugZap className="h-3.5 w-3.5" />
                                    {accurateApi.connected
                                        ? "Otorisasi Ulang Accurate Online"
                                        : "Sambungkan Akun Accurate Online"}
                                </a>
                            </div>
                        )}
                    </SectionCard>
                    </div>
                    </div>

                    <div className="sticky bottom-[calc(4.5rem+env(safe-area-inset-bottom))] z-20 flex flex-wrap items-center justify-between gap-2 rounded-[10px] border border-border-subtle bg-surface p-3 pr-16 shadow-sm sm:pr-20 md:bottom-4 md:pr-20">
                        <span className="text-[12.5px] font-medium text-text-muted">
                            {form.isDirty ? (
                                <span className="inline-flex items-center gap-1.5 text-amber-800">
                                    <span className="h-2 w-2 rounded-full bg-amber-500" />
                                    Ada perubahan belum disimpan
                                </span>
                            ) : (
                                "Semua pengaturan sudah tersimpan"
                            )}
                        </span>
                        <button
                            type="submit"
                            disabled={form.processing}
                            className="inline-flex h-11 w-full items-center justify-center rounded-lg bg-navy px-6 text-[13.5px] font-semibold text-white transition-colors duration-150 hover:bg-navy-hover disabled:opacity-60 sm:h-10 sm:w-auto"
                        >
                            {form.processing
                                ? "Sedang menyimpan..."
                                : "Simpan Pengaturan"}
                        </button>
                    </div>
                </form>

                <AndroidAppReleaseCard />
            </div>
        </>
    );
}

/** Pratinjau dan ganti avatar asisten (unggah terpisah dari form utama). */
function AssistantIdentity({
    name,
    avatarUrl,
}: {
    name: string;
    avatarUrl: string | null;
}) {
    const fileRef = useRef<HTMLInputElement>(null);
    const [uploading, setUploading] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const upload = (file: File) => {
        setError(null);
        router.post(
            "/settings/assistant/avatar",
            { avatar: file },
            {
                forceFormData: true,
                preserveScroll: true,
                onStart: () => setUploading(true),
                onFinish: () => setUploading(false),
                onError: (e) =>
                    setError(e.avatar ?? "Gagal mengunggah avatar."),
            },
        );
    };

    const [dragging, setDragging] = useState(false);
    const hasFiles = (e: React.DragEvent) =>
        Array.from(e.dataTransfer.types).includes("Files");

    return (
        <div className="flex flex-col gap-4 sm:flex-row sm:items-center lg:flex-col lg:items-start">
            <div
                onDragOver={(e) => {
                    if (!hasFiles(e)) return;
                    e.preventDefault();
                    setDragging(true);
                }}
                onDragLeave={() => setDragging(false)}
                onDrop={(e) => {
                    if (!hasFiles(e)) return;
                    e.preventDefault();
                    setDragging(false);
                    const f = e.dataTransfer.files[0];
                    if (!f) return;
                    if (!/^image\/(png|jpeg|webp)$/.test(f.type)) {
                        setError("Gunakan gambar PNG, JPG, atau WEBP.");
                        return;
                    }
                    upload(f);
                }}
                title="Seret gambar ke sini untuk mengganti avatar"
                className={`flex items-center gap-3 rounded-xl border p-3 transition-colors lg:w-full ${
                    dragging
                        ? "border-dashed border-navy bg-navy/5"
                        : "border-border-subtle bg-surface-muted/60"
                }`}
            >
                <AssistantAvatar url={avatarUrl} size={48} />
                <div className="min-w-0">
                    <p className="truncate text-[13px] font-semibold text-text-primary">
                        {name}
                    </p>
                    <p className="text-[11px] text-text-muted">
                        {dragging
                            ? "Lepaskan untuk mengunggah"
                            : "Pratinjau di chat · seret gambar ke sini"}
                    </p>
                </div>
            </div>
            <div className="flex flex-wrap gap-2">
                <input
                    ref={fileRef}
                    type="file"
                    accept="image/png,image/jpeg,image/webp"
                    className="hidden"
                    onChange={(e) => {
                        const f = e.target.files?.[0];
                        if (f) upload(f);
                        e.target.value = "";
                    }}
                />
                <button
                    type="button"
                    disabled={uploading}
                    onClick={() => fileRef.current?.click()}
                    className={btn.secondary}
                >
                    <ImageUp className="h-4 w-4" />
                    {uploading ? "Mengunggah…" : "Ganti avatar"}
                </button>
                {avatarUrl && (
                    <button
                        type="button"
                        disabled={uploading}
                        onClick={() =>
                            router.delete("/settings/assistant/avatar", {
                                preserveScroll: true,
                                onStart: () => setUploading(true),
                                onFinish: () => setUploading(false),
                            })
                        }
                        className={btn.ghost}
                    >
                        Pakai ikon bawaan
                    </button>
                )}
            </div>
            {error && <p className="text-xs text-danger">{error}</p>}
            <p className="hidden text-[11px] text-text-muted lg:block">
                PNG, JPG, atau WEBP persegi, maks. 2 MB.
            </p>
        </div>
    );
}

/** Tes koneksi Gemini dan buat ulang update harian. */
function AssistantActions() {
    const [result, setResult] = useState<{
        ok: boolean;
        message: string;
    } | null>(null);
    const [busy, setBusy] = useState<"test" | "briefing" | null>(null);

    const run = async (kind: "test" | "briefing") => {
        setBusy(kind);
        setResult(null);
        try {
            const xsrf = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
            const res = await fetch(
                kind === "test"
                    ? "/settings/assistant/test"
                    : "/settings/assistant/briefing",
                {
                    method: "POST",
                    credentials: "same-origin",
                    headers: {
                        Accept: "application/json",
                        "X-Requested-With": "XMLHttpRequest",
                        "X-XSRF-TOKEN": xsrf ? decodeURIComponent(xsrf[1]) : "",
                    },
                },
            );
            const parsed = (await res.json().catch(() => null)) as {
                ok?: boolean;
                message?: string;
            } | null;
            setResult(
                res.ok && parsed
                    ? {
                          ok: Boolean(parsed.ok),
                          message: String(parsed.message ?? "Selesai."),
                      }
                    : {
                          ok: false,
                          message:
                              parsed?.message ??
                              (res.status === 429
                                  ? "Terlalu sering. Tunggu sebentar."
                                  : `Gagal menghubungi server (HTTP ${res.status}).`),
                      },
            );
        } catch {
            setResult({ ok: false, message: "Koneksi terputus." });
        } finally {
            setBusy(null);
        }
    };

    return (
        <div className="space-y-2">
            <div className="flex flex-wrap gap-2">
                <button
                    type="button"
                    disabled={busy !== null}
                    onClick={() => run("test")}
                    className={btn.secondary}
                >
                    <PlugZap className="h-4 w-4" />
                    {busy === "test" ? "Menguji…" : "Tes koneksi AI"}
                </button>
                <button
                    type="button"
                    disabled={busy !== null}
                    onClick={() => run("briefing")}
                    className={btn.secondary}
                >
                    <RefreshCw
                        className={`h-4 w-4 ${busy === "briefing" ? "animate-spin" : ""}`}
                    />
                    Buat ulang update hari ini
                </button>
            </div>
            <p className="text-[11px] text-text-muted">
                Simpan pengaturan terlebih dahulu sebelum menguji.
            </p>
            {result && (
                <p
                    className={`rounded-lg border px-3 py-2 text-xs ${result.ok ? "border-emerald-200 bg-emerald-50 text-emerald-800" : "border-red-200 bg-red-50 text-red-800"}`}
                >
                    {result.message}
                </p>
            )}
        </div>
    );
}

function Field({
    label,
    value,
    onChange,
    placeholder,
    error,
}: {
    label: string;
    value: string;
    onChange: (value: string) => void;
    placeholder?: string;
    error?: string;
}) {
    return (
        <div>
            <label className="mb-1 block text-xs font-semibold text-text-primary">
                {label}
            </label>
            <input
                value={value}
                onChange={(e) => onChange(e.target.value)}
                placeholder={placeholder}
                className="w-full rounded-lg border border-border-subtle px-3.5 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
            />
            {error && <p className="mt-1 text-xs text-danger">{error}</p>}
        </div>
    );
}

function SecretInput({
    label,
    value,
    onChange,
    error,
    isSet = false,
    cleared = false,
    onToggleClear,
}: {
    label: string;
    value: string;
    onChange: (value: string) => void;
    error?: string;
    isSet?: boolean;
    cleared?: boolean;
    onToggleClear?: () => void;
}) {
    const [visible, setVisible] = useState(false);
    const placeholder = cleared
        ? "Akan dihapus saat disimpan"
        : isSet
          ? "Tersimpan. Kosongkan bila tidak diubah"
          : "Belum diisi";

    return (
        <div>
            <label className="mb-1 block text-xs font-semibold text-text-primary">
                {label}
            </label>
            <div className="relative">
                <input
                    type={visible ? "text" : "password"}
                    value={value}
                    disabled={cleared}
                    autoComplete="new-password"
                    placeholder={placeholder}
                    onChange={(e) => onChange(e.target.value)}
                    className="w-full rounded-lg border border-border-subtle py-2.5 pr-11 pl-3.5 text-base outline-none focus:border-navy disabled:bg-surface-muted sm:py-2 sm:text-[13px]"
                />
                <button
                    type="button"
                    onClick={() => setVisible((v) => !v)}
                    className="absolute inset-y-0 right-0 flex w-10 items-center justify-center text-text-muted hover:text-navy"
                    aria-label="Tampilkan atau sembunyikan kunci"
                >
                    {visible ? (
                        <EyeOff className="h-4 w-4" />
                    ) : (
                        <Eye className="h-4 w-4" />
                    )}
                </button>
            </div>
            {isSet && onToggleClear && (
                <label className="mt-1 flex items-center gap-1.5 text-[11px] text-text-muted">
                    <input
                        type="checkbox"
                        checked={cleared}
                        onChange={onToggleClear}
                        className="accent-navy"
                    />
                    Hapus kunci yang tersimpan
                </label>
            )}
            {error && <p className="mt-1 text-xs text-danger">{error}</p>}
        </div>
    );
}

function TikTokContentStatus({
    status,
}: {
    status: SettingsProps["tiktokContent"];
}) {
    const [busy, setBusy] = useState(false);
    const confirmDialog = useConfirmDialog();

    if (!status.configured) {
        return (
            <div className="rounded-xl border border-border-subtle bg-surface-muted/50 p-3 text-xs text-text-muted">
                Isi Client Key dan Client Secret lalu klik{" "}
                <b>Simpan Pengaturan</b>. Setelah itu tombol{" "}
                <b>Sambungkan Akun TikTok</b> muncul di sini.
            </div>
        );
    }

    return (
        <div className="space-y-3 rounded-xl border border-border-subtle p-3 text-xs">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="font-semibold text-text-primary">
                    {status.connected
                        ? status.needs_reconnect
                            ? `Perlu Login Ulang${status.display_name ? ` · ${status.display_name}` : ""}`
                            : `Tersambung${status.display_name ? ` · ${status.display_name}` : ""}`
                        : "Belum tersambung"}
                </p>
                {status.mode === "sandbox" && (
                    <span className="rounded-md border border-amber-200 bg-amber-50 px-2 py-0.5 text-[10.5px] font-medium text-amber-800">
                        Sandbox
                    </span>
                )}
                {status.mode === "production" && (
                    <span className="rounded-md border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[10.5px] font-medium text-emerald-700">
                        Production
                    </span>
                )}
            </div>
            {status.key_warning && (
                <p className="rounded-lg border border-rose-200 bg-rose-50 px-2.5 py-2 text-rose-800">
                    {status.key_warning}
                </p>
            )}
            {status.connected && (
                <div className="space-y-0.5 text-text-muted">
                    <p>
                        Sinkron terakhir:{" "}
                        {status.last_synced_at
                            ? formatDateTime(status.last_synced_at)
                            : "belum pernah"}{" "}
                        · otomatis tiap 30 menit
                    </p>
                    {status.refresh_expires_at && !status.needs_reconnect && (
                        <p>
                            Masa berlaku sesi hingga:{" "}
                            {formatDateTime(status.refresh_expires_at)}
                        </p>
                    )}
                </div>
            )}
            {status.needs_reconnect && (
                <p className="rounded-lg border border-amber-200 bg-amber-50 px-2.5 py-2 text-amber-900">
                    Sinkron otomatis dijeda agar tidak kena batas percobaan TikTok. Klik <b>Sambungkan Ulang</b> lalu login lewat <b>Use QR code</b> dari HP akun TikTok resmi.
                </p>
            )}
            {status.last_error && (
                <p className="rounded-lg bg-red-50 px-2.5 py-1.5 text-red-700">
                    {status.last_error}
                </p>
            )}
            <div className="flex flex-wrap gap-2">
                <a
                    href="/settings/tiktok-content/connect"
                    className={
                        !status.connected || status.needs_reconnect
                            ? btn.primary
                            : btn.secondary
                    }
                >
                    <PlugZap className="h-3.5 w-3.5" />
                    {status.connected
                        ? "Sambungkan Ulang"
                        : "Sambungkan Akun TikTok"}
                </a>
                {status.connected && (
                    <>
                        <button
                            type="button"
                            disabled={busy}
                            className={btn.secondary}
                            onClick={() =>
                                router.post(
                                    "/settings/tiktok-content/sync",
                                    {},
                                    {
                                        preserveScroll: true,
                                        onStart: () => setBusy(true),
                                        onFinish: () => setBusy(false),
                                    },
                                )
                            }
                        >
                            <RefreshCw
                                className={`h-3.5 w-3.5 ${busy ? "animate-spin" : ""}`}
                            />
                            Tarik Video Sekarang
                        </button>
                        <button
                            type="button"
                            disabled={busy}
                            className={btn.ghost}
                            onClick={async () => {
                                const ok = await confirmDialog.ask({
                                    title: "Putuskan Konten TikTok Organik",
                                    message:
                                        "Tarik video dan posting otomatis TikTok akan berhenti sampai Anda menyambungkan akun kembali.",
                                    confirmLabel: "Putuskan",
                                    danger: true,
                                });
                                if (!ok) return;
                                router.delete("/settings/tiktok-content", {
                                    preserveScroll: true,
                                    onStart: () => setBusy(true),
                                    onFinish: () => setBusy(false),
                                });
                            }}
                        >
                            Putuskan
                        </button>
                    </>
                )}
            </div>
            {confirmDialog.dialog}
        </div>
    );
}

function MetaStatus({
    status,
}: {
    status: NonNullable<SettingsProps["metaConnection"]>;
}) {
    const confirmDialog = useConfirmDialog();
    if (!status.configured) {
        return (
            <div className="rounded-xl border border-border-subtle bg-surface-muted/50 p-3 text-xs text-text-muted">
                Isi App ID dan App Secret lalu klik <b>Simpan Pengaturan</b>.
                Setelah itu tombol <b>Sambungkan Meta</b> muncul di sini.
            </div>
        );
    }

    return (
        <div className="space-y-3 rounded-xl border border-border-subtle p-3 text-xs">
            <p className="font-semibold text-text-primary">
                {status.connected
                    ? `Tersambung · Halaman ${status.page_name ?? "-"}`
                    : "Belum tersambung"}
            </p>
            {status.connected && (
                <p className="text-text-muted">
                    Instagram:{" "}
                    {status.ig_username
                        ? `@${status.ig_username}`
                        : "Halaman ini belum terhubung ke Instagram Bisnis"}
                </p>
            )}
            {status.connected && (
                <p className="text-text-muted">
                    Login:{" "}
                    {status.business_login
                        ? "Facebook Login for Business"
                        : "Facebook Login biasa"}
                    {" · "}
                    {status.user_token_expires_at
                        ? `perlu login ulang sebelum ${new Date(status.user_token_expires_at).toLocaleDateString("id-ID", { day: "numeric", month: "long", year: "numeric" })}`
                        : "token jangka panjang"}
                </p>
            )}
            {status.connected && status.pages.length > 1 && (
                <label className="block">
                    <span className="mb-1 block text-[11px] font-semibold text-text-primary">
                        Halaman untuk posting
                    </span>
                    <select
                        value={status.selected_page_id ?? ""}
                        onChange={(e) =>
                            router.post(
                                "/settings/meta/page",
                                { page_id: e.target.value },
                                { preserveScroll: true },
                            )
                        }
                        className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                    >
                        {status.pages.map((p) => (
                            <option key={p.id} value={p.id}>
                                {p.name}
                                {p.ig_username ? ` · @${p.ig_username}` : ""}
                            </option>
                        ))}
                    </select>
                </label>
            )}
            {status.connected && status.health && !status.health.ok && (
                <p className="rounded-lg bg-red-50 px-2 py-1.5 text-red-800">
                    Cek otomatis terakhir ditolak Meta:{" "}
                    {status.health.error ?? "token tidak berlaku"}
                </p>
            )}
            {status.local_server && (
                <p className="rounded-lg bg-amber-50 px-2 py-1.5 text-amber-800">
                    Ini CRM lokal. Jangan sambungkan Meta di sini memakai
                    aplikasi Meta yang sama dengan hosting, karena login
                    terakhir menimpa pilihan Halaman di crm.junso.id.
                </p>
            )}
            <p
                className={`rounded-lg px-2 py-1.5 ${status.publish_enabled_here ? "bg-emerald-50 text-emerald-800" : "bg-amber-50 text-amber-800"}`}
            >
                {status.publish_enabled_here
                    ? "Mesin posting otomatis aktif di server ini."
                    : "Mesin posting otomatis tidak aktif di server ini. Nyalakan di kartu Posting Otomatis pada halaman ini, dari server hosting, supaya video tidak terposting dua kali."}
            </p>
            <div className="flex flex-wrap gap-2">
                <a
                    href="/settings/meta/connect"
                    onClick={(e) =>
                        guardLocalConnect(e, status.local_server, "Meta")
                    }
                    className={status.connected ? btn.secondary : btn.primary}
                >
                    <PlugZap className="h-3.5 w-3.5" />
                    {status.connected ? "Sambungkan Ulang" : "Sambungkan Meta"}
                </a>
                {status.connected && (
                    <button
                        type="button"
                        className={btn.ghost}
                        onClick={async () => {
                            const ok = await confirmDialog.ask({
                                title: "Putuskan Sambungan Meta",
                                message:
                                    "Feed, inbox DM Instagram dan Messenger, serta posting otomatis Facebook dan Instagram akan berhenti.",
                                confirmLabel: "Putuskan",
                                danger: true,
                            });
                            if (!ok) return;
                            router.delete("/settings/meta", {
                                preserveScroll: true,
                            });
                        }}
                    >
                        Putuskan
                    </button>
                )}
            </div>
            {status.connected && (
                <SocialPermissionCheck
                    url="/settings/meta/check"
                    label="Meta"
                />
            )}
            {confirmDialog.dialog}
        </div>
    );
}

function ShopeeMediaStatus({
    kind,
    configured,
    connected,
    accountLabel,
    lastSyncedAt,
    lastError,
}: {
    kind: "video" | "live";
    configured: boolean;
    connected: boolean;
    accountLabel: string | null;
    lastSyncedAt: string | null;
    lastError: string | null;
}) {
    const [busy, setBusy] = useState(false);
    const confirmDialog = useConfirmDialog();
    const label = kind === "video" ? "Shopee Video" : "Shopee Live";
    const base =
        kind === "video" ? "/settings/shopee-video" : "/settings/shopee-live";

    if (!configured) {
        return (
            <p className="rounded-lg bg-surface-muted/60 px-2.5 py-2 text-[11px] text-text-muted">
                Isi Partner ID dan Key {label} lalu klik{" "}
                <b>Simpan Pengaturan</b> untuk memunculkan tombol sambungkan.
            </p>
        );
    }

    return (
        <div className="space-y-2 rounded-lg border border-border-subtle bg-surface-muted/30 p-2.5 text-xs">
            <p className="font-semibold text-text-primary">
                {connected
                    ? `Tersambung${accountLabel ? ` · ${accountLabel}` : ""}`
                    : "Belum tersambung"}
            </p>
            {connected && (
                <p className="text-[11px] text-text-muted">
                    Sinkron terakhir:{" "}
                    {lastSyncedAt
                        ? formatDateTime(lastSyncedAt)
                        : "belum pernah"}
                </p>
            )}
            {lastError && (
                <p className="rounded-md bg-red-50 px-2 py-1 text-[11px] text-red-700">
                    {lastError}
                </p>
            )}
            <div className="flex flex-wrap gap-2">
                <a
                    href={`${base}/connect`}
                    className={connected ? btn.secondary : btn.primary}
                >
                    <PlugZap className="h-3.5 w-3.5" />
                    {connected ? "Sambungkan Ulang" : `Sambungkan ${label}`}
                </a>
                {connected && kind === "video" && (
                    <button
                        type="button"
                        disabled={busy}
                        className={btn.secondary}
                        onClick={() =>
                            router.post(
                                `${base}/sync`,
                                {},
                                {
                                    preserveScroll: true,
                                    onStart: () => setBusy(true),
                                    onFinish: () => setBusy(false),
                                },
                            )
                        }
                    >
                        <RefreshCw
                            className={`h-3.5 w-3.5 ${busy ? "animate-spin" : ""}`}
                        />
                        Tarik Video
                    </button>
                )}
                {connected && (
                    <button
                        type="button"
                        disabled={busy}
                        className={btn.ghost}
                        onClick={async () => {
                            const ok = await confirmDialog.ask({
                                title: `Putuskan ${label}`,
                                message: `Sinkronisasi ${label} akan berhenti sampai Anda menyambungkan akun kembali.`,
                                confirmLabel: "Putuskan",
                                danger: true,
                            });
                            if (!ok) return;
                            router.delete(base, {
                                preserveScroll: true,
                                onStart: () => setBusy(true),
                                onFinish: () => setBusy(false),
                            });
                        }}
                    >
                        Putuskan
                    </button>
                )}
            </div>
            {confirmDialog.dialog}
        </div>
    );
}

function MarketplaceWarehouseTester({
    platform,
    onSelectId,
}: {
    platform: "tiktok" | "shopee";
    onSelectId: (id: string) => void;
}) {
    const [busy, setBusy] = useState(false);
    const [result, setResult] = useState<{
        ok: boolean;
        message: string;
        warehouses: Array<{
            id?: string;
            location_id?: string;
            warehouse_id?: string;
            name?: string;
            warehouse_name?: string;
            type?: string;
            is_default?: boolean;
            address?: string;
        }>;
    } | null>(null);

    const checkWarehouses = async () => {
        setBusy(true);
        setResult(null);
        try {
            const xsrf = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
            const url =
                platform === "tiktok"
                    ? "/settings/marketplace-warehouse/tiktok/check"
                    : "/settings/marketplace-warehouse/shopee/check";
            const res = await fetch(url, {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                    "X-XSRF-TOKEN": xsrf ? decodeURIComponent(xsrf[1]) : "",
                },
            });
            const data = (await res.json().catch(() => ({}))) as {
                ok?: boolean;
                message?: string;
                warehouses?: Array<{
                    id?: string;
                    location_id?: string;
                    warehouse_id?: string;
                    name?: string;
                    warehouse_name?: string;
                    type?: string;
                    is_default?: boolean;
                    address?: string;
                }>;
            };
            setResult({
                ok: Boolean(data.ok),
                message:
                    data.message ??
                    (res.ok
                        ? "Pemeriksaan selesai."
                        : `Gagal memeriksa gudang (kode ${res.status}).`),
                warehouses: Array.isArray(data.warehouses)
                    ? data.warehouses
                    : [],
            });
        } catch {
            setResult({
                ok: false,
                message: "Koneksi terputus saat menghubungi server.",
                warehouses: [],
            });
        } finally {
            setBusy(false);
        }
    };

    return (
        <div className="space-y-2 border-t border-border-subtle pt-2.5">
            <button
                type="button"
                disabled={busy}
                onClick={checkWarehouses}
                className={btn.secondary}
            >
                <PlugZap className="h-3.5 w-3.5" />
                {busy
                    ? "Memeriksa API Gudang…"
                    : platform === "tiktok"
                      ? "Cek dan Tarik Gudang TikTok"
                      : "Cek dan Tarik Gudang Shopee"}
            </button>

            {result && (
                <div
                    className={`space-y-2 rounded-lg border px-3 py-2 text-[11px] ${
                        result.ok
                            ? "border-emerald-200 bg-emerald-50 text-emerald-900"
                            : "border-amber-200 bg-amber-50 text-amber-900"
                    }`}
                >
                    <p className="font-semibold">{result.message}</p>
                    {result.warehouses.length > 0 && (
                        <ul className="space-y-1.5">
                            {result.warehouses.map((w, idx) => {
                                const code =
                                    platform === "tiktok"
                                        ? w.id ?? ""
                                        : w.location_id || w.warehouse_id || "";
                                const label =
                                    platform === "tiktok"
                                        ? w.name ?? "Gudang TikTok"
                                        : w.warehouse_name ?? "Gudang Shopee";
                                return (
                                    <li
                                        key={`${code}-${idx}`}
                                        className="flex flex-wrap items-center justify-between gap-2 rounded-md border border-emerald-200/70 bg-white px-2.5 py-1.5 text-text-primary"
                                    >
                                        <div className="min-w-0">
                                            <p className="truncate font-semibold">
                                                {label}
                                                {w.is_default
                                                    ? " (Default)"
                                                    : ""}
                                            </p>
                                            <p className="truncate font-mono text-[10px] text-text-muted">
                                                ID: {code || "-"}
                                                {w.address
                                                    ? ` · ${w.address}`
                                                    : w.type
                                                      ? ` · ${w.type}`
                                                      : ""}
                                            </p>
                                        </div>
                                        {code && (
                                            <button
                                                type="button"
                                                onClick={() => onSelectId(code)}
                                                className="shrink-0 rounded-md bg-navy px-2 py-1 text-[10px] font-semibold text-white hover:bg-navy-hover"
                                            >
                                                Pakai ID ini
                                            </button>
                                        )}
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                </div>
            )}
        </div>
    );
}

function TikTokWebhookManager({
    shopConnected,
    webhookUrl,
}: {
    shopConnected: boolean;
    webhookUrl: string;
}) {
    const [busy, setBusy] = useState<"check" | "register" | null>(null);
    const [result, setResult] = useState<{
        ok: boolean;
        message: string;
        registered_count: number;
        expected_count: number;
        missing: string[];
        webhooks: Array<{ event_type: string; address: string }>;
        cs_scope_granted?: boolean;
        cs_webhook_registered?: boolean;
    } | null>(null);

    const callEndpoint = async (mode: "check" | "register") => {
        setBusy(mode);
        setResult(null);
        try {
            const xsrf = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
            const url =
                mode === "check"
                    ? "/settings/tiktok-webhooks/check"
                    : "/settings/tiktok-webhooks/register";
            const res = await fetch(url, {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                    "X-XSRF-TOKEN": xsrf ? decodeURIComponent(xsrf[1]) : "",
                },
            });
            const data = (await res.json().catch(() => ({}))) as {
                ok?: boolean;
                message?: string;
                registered_count?: number;
                expected_topics?: string[];
                missing?: string[];
                webhooks?: Array<{ event_type: string; address: string }>;
                cs_scope_granted?: boolean;
                cs_webhook_registered?: boolean;
            };
            const expectedCount = Array.isArray(data.expected_topics)
                ? data.expected_topics.length
                : 10;
            setResult({
                ok: Boolean(data.ok),
                message:
                    data.message ??
                    (res.ok
                        ? "Pemeriksaan webhook selesai."
                        : `Gagal memproses webhook (kode ${res.status}).`),
                registered_count: Number(data.registered_count ?? 0),
                expected_count: expectedCount,
                missing: Array.isArray(data.missing) ? data.missing : [],
                webhooks: Array.isArray(data.webhooks) ? data.webhooks : [],
                cs_scope_granted: Boolean(data.cs_scope_granted),
                cs_webhook_registered: Boolean(data.cs_webhook_registered),
            });
        } catch {
            setResult({
                ok: false,
                message: "Koneksi terputus saat menghubungi server.",
                registered_count: 0,
                expected_count: 10,
                missing: [],
                webhooks: [],
            });
        } finally {
            setBusy(null);
        }
    };

    const isLocalHost =
        webhookUrl.startsWith("http://") ||
        webhookUrl.includes("localhost") ||
        webhookUrl.includes("127.0.0.1");

    return (
        <div className="space-y-2.5 rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="text-[11px] font-semibold text-text-primary">
                    Webhook Real-Time TikTok Shop (Tanpa SSH)
                </p>
                {result && (
                    <span
                        className={`inline-flex items-center rounded-full border px-2 py-0.5 text-[10px] font-semibold tabular-nums ${
                            result.missing.length === 0 && result.ok
                                ? "border-emerald-200 bg-emerald-50 text-emerald-800"
                                : "border-amber-200 bg-amber-50 text-amber-800"
                        }`}
                    >
                        {result.registered_count}/{result.expected_count}{" "}
                        terdaftar
                    </span>
                )}
            </div>

            <div className="flex flex-wrap gap-2">
                <button
                    type="button"
                    disabled={busy !== null || !shopConnected}
                    onClick={() => void callEndpoint("check")}
                    className={btn.secondary}
                >
                    <RefreshCw
                        className={`h-3.5 w-3.5 ${busy === "check" ? "animate-spin" : ""}`}
                    />
                    {busy === "check"
                        ? "Memeriksa…"
                        : "Cek Status Webhook"}
                </button>
                <button
                    type="button"
                    disabled={busy !== null || !shopConnected || isLocalHost}
                    onClick={() => void callEndpoint("register")}
                    className={btn.primary}
                    title={
                        isLocalHost
                            ? "Pendaftaran webhook hanya bisa dijalankan di domain HTTPS produksi (crm.junso.id)"
                            : "Daftarkan seluruh topik webhook TikTok Shop otomatis"
                    }
                >
                    <PlugZap className="h-3.5 w-3.5" />
                    {busy === "register"
                        ? "Mendaftarkan…"
                        : "Daftarkan Webhook TikTok"}
                </button>
            </div>

            {!shopConnected ? (
                <p className="text-[11px] text-text-muted">
                    Sambungkan toko TikTok Shop di menu Toko Online terlebih
                    dahulu untuk mengecek atau mendaftarkan webhook.
                </p>
            ) : isLocalHost ? (
                <p className="text-[11px] text-text-muted">
                    Tombol pendaftaran aktif otomatis saat CRM dibuka di domain
                    HTTPS hosting (misalnya{" "}
                    <span className="font-mono text-navy">
                        https://crm.junso.id
                    </span>
                    ).
                </p>
            ) : null}

            {result && (
                <div
                    className={`space-y-2 rounded-lg border px-3 py-2 text-[11px] ${
                        result.ok && result.missing.length === 0
                            ? "border-emerald-200 bg-emerald-50 text-emerald-900"
                            : "border-amber-200 bg-amber-50 text-amber-900"
                    }`}
                >
                    <p className="font-semibold">{result.message}</p>
                    {result.missing.length > 0 && (
                        <p className="text-[10.5px] leading-relaxed">
                            Belum terdaftar:{" "}
                            <span className="font-mono">
                                {result.missing.join(", ")}
                            </span>
                        </p>
                    )}
                    {result.webhooks.length > 0 && (
                        <ul className="max-h-36 space-y-1 overflow-y-auto pt-0.5">
                            {result.webhooks.map((hook, idx) => (
                                <li
                                    key={`${hook.event_type}-${idx}`}
                                    className="flex flex-wrap items-center justify-between gap-1 rounded border border-border-subtle/70 bg-white px-2 py-1 text-[10.5px] text-text-primary"
                                >
                                    <span className="font-mono font-semibold text-navy">
                                        {hook.event_type}
                                    </span>
                                    <span className="truncate font-mono text-[10px] text-text-muted">
                                        {hook.address}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}
        </div>
    );
}
