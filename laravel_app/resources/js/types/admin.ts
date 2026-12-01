import type { TrackingEvent } from './account';

/** Lencana notifikasi sidebar admin (jumlah item menunggu tindakan). */
export type AdminBadges = {
    pendingOrders: number;
    pendingMemberships: number;
};

export type AdminDashboardProps = {
    stats: {
        new_orders_today: number;
        awaiting_verification: number;
        revenue_this_month: number;
        orders_this_month: number;
        memberships_pending: number;
        memberships_active: number;
    };
    best_sellers: { product_name: string; total_qty: number }[];
};

export type OrderStatusOption = { value: string; label: string };

export type AdminOrderRow = {
    id: number;
    order_number: string;
    customer: string | null;
    status: string;
    status_label: string;
    total: number;
    created_at: string | null;
};

/** Bentuk paginator Laravel (subset yang dipakai). */
export type Paginated<T> = {
    data: T[];
    links: { url: string | null; label: string; active: boolean }[];
    current_page: number;
    last_page: number;
    total: number;
};

export type AdminOrdersIndexProps = {
    orders: Paginated<AdminOrderRow>;
    filters: { status: string };
    statuses: OrderStatusOption[];
};

export type AdminOrderProof = {
    id: number;
    status: string;
    status_label: string;
    original_name: string | null;
    rejection_reason: string | null;
    uploaded_at: string | null;
    url: string;
    is_image: boolean;
};

export type AdminOrderDetail = {
    id: number;
    order_number: string;
    status: string;
    status_label: string;
    subtotal: number;
    member_discount: number;
    voucher_code: string | null;
    voucher_discount: number;
    shipping_cost: number;
    total: number;
    is_first_order_free_shipping: boolean;
    payment_deadline_at: string | null;
    shipping_service: string | null;
    airwaybill_number: string | null;
    shipping_status: string | null;
    shipping_status_updated_at: string | null;
    shipped_at: string | null;
    completed_at: string | null;
    cancelled_at: string | null;
    cancel_reason: string | null;
    created_at: string | null;
    customer: { name: string | null; email: string | null };
    shipping_address: {
        recipient_name: string;
        phone: string;
        province: string;
        city: string;
        district: string;
        postal_code: string;
        address_line: string;
    };
    items: {
        product_name: string;
        variant_name: string | null;
        sku: string;
        qty: number;
        price: number;
        line_total: number;
    }[];
    payment_proofs: AdminOrderProof[];
};

export type AdminOrderShowProps = {
    order: AdminOrderDetail;
    tracking: TrackingEvent[];
};

/** Flash message dari shared props Inertia (HandleInertiaRequests). */
export type SharedFlash = {
    flash?: { success: string | null; error: string | null };
};

export type AdminProductRow = {
    id: number;
    name: string;
    category: string | null;
    price: number | null;
    stock: number;
    is_active: boolean;
    image_count: number;
};

export type AdminProductsIndexProps = {
    products: Paginated<AdminProductRow>;
};

export type AdminCategory = { id: number; name: string };

export type AdminVariantForm = {
    id: number | null;
    name: string | null;
    sku: string;
    barcode: string | null;
    price: number;
    weight_grams: number;
    length_cm: string | null;
    width_cm: string | null;
    height_cm: string | null;
    stock: number;
    is_default: boolean;
    is_active: boolean;
};

export type AdminProductImage = { id: number; url: string; alt: string | null };

export type AdminProductForm = {
    id: number;
    name: string;
    slug: string;
    category_id: number | null;
    tagline: string | null;
    short_description: string | null;
    description: string | null;
    how_to_use: string | null;
    is_active: boolean;
    variants: AdminVariantForm[];
    images: AdminProductImage[];
};

export type AdminProductFormProps = {
    product: AdminProductForm | null;
    categories: AdminCategory[];
};

export type StoreSettings = {
    bank_accounts: Array<{
        bank: string;
        account_number: string;
        account_holder: string;
    }>;
    seo_title: string | null;
    seo_meta_description: string | null;
    seo_share_image_path: string | null;
    origin_address: string | null;
    origin_postal_code: string | null;
    origin_latitude: string | null;
    origin_longitude: string | null;
    biteship_api_key: string | null;
    biteship_couriers: string | null;
    biteship_shipper_name: string | null;
    biteship_shipper_phone: string | null;
    biteship_webhook_token: string | null;
    whatsapp_number: string | null;
    admin_notification_email: string | null;
    payment_deadline_hours: number;
    auto_complete_days: number;
    doku_mode: string | null;
    doku_client_id: string | null;
    doku_secret_key: string | null;
    free_shipping_first_order_enabled: boolean;
    announcement_enabled: boolean;
    announcement_text: string | null;
    points_rupiah_per_point: number;
    member_discount_threshold: number;
    member_discount_percent: number;
    membership_fee: number;
    membership_duration_months: number;
    membership_benefit_text: string | null;
    membership_bank: string | null;
    membership_account_number: string | null;
    membership_account_holder: string | null;
    membership_facewash_promo_enabled: boolean;
    membership_facewash_free_shipping_enabled: boolean;
    membership_facewash_weight_grams: number;
    analytics_ga4_id: string | null;
    analytics_meta_pixel_id: string | null;
    mail_host: string | null;
    mail_port: number | null;
    mail_username: string | null;
    mail_password: string | null;
    mail_encryption: string | null;
    mail_from_address: string | null;
    mail_from_name: string | null;
};

export type AdminBranding = {
    name: string;
    logo_url: string | null;
    favicon_url: string | null;
    seo_title: string | null;
    seo_meta_description: string | null;
    share_image_url: string | null;
};

export type AdminHeroBanner = {
    image_path: string;
    image_url: string;
    link: string;
};

export type AdminSettingsProps = {
    settings: StoreSettings;
    branding: AdminBranding;
    heroBanners: AdminHeroBanner[];
};

export type AdminMemberRow = {
    id: number;
    name: string;
    email: string;
    is_admin: boolean;
    orders_count: number;
    points_balance: number;
    joined_at: string | null;
};

export type AdminMembersIndexProps = {
    members: Paginated<AdminMemberRow>;
};

export type AdminMemberPointTx = {
    id: number;
    type: string;
    type_label: string;
    points: number;
    note: string | null;
    created_at: string | null;
};

export type AdminMemberOrder = {
    id: number;
    order_number: string;
    status: string;
    status_label: string;
    total: number;
    created_at: string | null;
};

export type AdminMemberDetail = {
    id: number;
    name: string;
    email: string;
    is_admin: boolean;
    joined_at: string | null;
    points_balance: number;
};

export type AdminMemberShowProps = {
    member: AdminMemberDetail;
    orders: Paginated<AdminMemberOrder>;
    points: Paginated<AdminMemberPointTx>;
};

export type AdminMembershipRow = {
    id: number;
    name: string | null;
    email: string | null;
    member_no: string | null;
    tier: string;
    status: string;
    status_label: string;
    applied_at: string | null;
    expires_at: string | null;
};

export type AdminMembershipsIndexProps = {
    memberships: Paginated<AdminMembershipRow>;
    filter: { status: string };
    statuses: { value: string; label: string }[];
};

export type AdminMembershipDetail = {
    id: number;
    name: string | null;
    email: string | null;
    member_no: string | null;
    tier: string;
    status: string;
    status_label: string;
    payment_gateway: string | null;
    phone: string;
    address: string;
    shipping_province: string | null;
    shipping_city: string | null;
    shipping_district: string | null;
    shipping_postal_code: string | null;
    shipping_service: string | null;
    shipping_cost: number | null;
    shipping_free: boolean;
    skin_type: string | null;
    goals: string[];
    interest: string | null;
    birthdate: string | null;
    applied_at: string | null;
    started_at: string | null;
    expires_at: string | null;
    admin_note: string | null;
};

export type AdminMembershipShowProps = {
    membership: AdminMembershipDetail;
};

export type AdminReportBestSeller = {
    product_name: string;
    qty: number;
    revenue: number;
};

export type AdminReportsProps = {
    filters: { from: string; to: string };
    summary: { orders_count: number; revenue: number };
    best_sellers: AdminReportBestSeller[];
};

/* ── Halaman statis kustom (CMS) ───────────────────────────────────────── */

/** Blok konten halaman statis. `url` hanya ada di sisi tampilan (gambar). */
export type PageBlock =
    | { type: 'heading'; level: 2 | 3; text: string }
    | { type: 'paragraph'; text: string }
    | { type: 'image'; path?: string; alt?: string; url?: string }
    | { type: 'button'; label: string; url: string };

export type AdminPageRow = {
    id: number;
    title: string;
    slug: string;
    is_active: boolean;
    updated_at: string | null;
};

export type AdminPagesIndexProps = {
    pages: AdminPageRow[];
};

/** Bentuk halaman saat diedit (null = buat baru). */
export type AdminPageDetail = {
    id: number;
    title: string;
    slug: string;
    meta_title: string | null;
    meta_description: string | null;
    is_active: boolean;
    banner_path: string | null;
    banner_url: string | null;
    blocks: PageBlock[];
};

export type AdminPageFormProps = {
    page: AdminPageDetail | null;
};

/* ── Testimoni pelanggan (before/after) ────────────────────────────────── */

export type AdminTestimonialRow = {
    id: number;
    author: string;
    product_caption: string | null;
    is_active: boolean;
    sort_order: number;
    has_photos: boolean;
    updated_at: string | null;
};

export type AdminTestimonialsIndexProps = {
    testimonials: AdminTestimonialRow[];
};

/** Bentuk testimoni saat diedit (null = buat baru). */
export type AdminTestimonialDetail = {
    id: number;
    author: string;
    product_caption: string | null;
    quote: string;
    sort_order: number;
    is_active: boolean;
    before_path: string | null;
    before_url: string | null;
    after_path: string | null;
    after_url: string | null;
};

export type AdminTestimonialFormProps = {
    testimonial: AdminTestimonialDetail | null;
};

/** Batch voucher: aturan bersama untuk sekumpulan kode sekali pakai. */
export type AdminVoucherBatch = {
    id: number;
    name: string;
    amount: number;
    min_purchase: number;
    expires_on: string | null;
    is_expired: boolean;
    is_active: boolean;
    total_count: number;
    used_count: number;
};

export type AdminVouchersIndexProps = {
    batches: AdminVoucherBatch[];
};

export type AdminVoucherCode = {
    id: number;
    code: string;
    partner: string | null;
    used_at: string | null;
    order: { id: number; order_number: string; status_label: string } | null;
};

export type AdminVoucherShowProps = {
    batch: AdminVoucherBatch;
    codes: Paginated<AdminVoucherCode>;
    filters: { q: string; status: string };
};
