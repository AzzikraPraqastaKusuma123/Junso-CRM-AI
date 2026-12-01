import type { User } from './auth';

export type ShopCategory = {
    id: number;
    name: string;
    slug: string;
};

export type ShopImage = {
    url: string;
    alt: string | null;
};

/** Testimoni pelanggan (before/after) untuk storefront — home & club. */
export type Testimonial = {
    id: number;
    author: string;
    product_caption: string | null;
    quote: string;
    before_url: string | null;
    after_url: string | null;
};

/** Bentuk data dari ProductCardResource (home & katalog). */
export type ShopProductCard = {
    id: number;
    name: string;
    slug: string;
    tagline: string | null;
    size_label: string | null;
    /** Varian default — target tombol "Tambah ke Keranjang". */
    variant_id: number | null;
    /** Integer rupiah — format dengan formatRupiah(). */
    price: number;
    in_stock: boolean;
    category: ShopCategory | null;
    image: ShopImage | null;
};

/** Item cart ter-resolve dari CartService — harga selalu segar dari DB. */
export type ShopCartItem = {
    variant_id: number;
    product_name: string;
    variant_name: string | null;
    slug: string;
    price: number;
    qty: number;
    stock: number;
    line_total: number;
    image: ShopImage | null;
};

export type ShopCart = {
    items: ShopCartItem[];
    count: number;
    subtotal: number;
};

export type ShopProductVariant = {
    id: number;
    name: string | null;
    price: number;
    stock: number;
    is_default: boolean;
};

export type ShopProductDetail = {
    id: number;
    name: string;
    slug: string;
    tagline: string | null;
    short_description: string | null;
    description_paragraphs: string[];
    how_to_use: string | null;
    category: ShopCategory | null;
    images: (ShopImage & { id: number })[];
    variants: ShopProductVariant[];
};

export type ShopAddress = {
    id: number;
    label: string | null;
    recipient_name: string;
    phone: string;
    province: string;
    city: string;
    district: string;
    postal_code: string;
    address_line: string;
    is_default: boolean;
};

/** Satu opsi layanan kurir dari ShippingService. */
export type ShippingOption = {
    service: string;
    label: string;
    /** Integer rupiah. */
    cost: number;
    etd: string | null;
};

/** Props halaman checkout (shop/checkout). */
export type CheckoutPageProps = {
    items: ShopCartItem[];
    subtotal: number;
    member_discount: number;
    member_discount_active: boolean;
    member_discount_threshold: number;
    member_discount_percent: number;
    is_member: boolean;
    member_number: string | null;
    free_shipping: boolean;
    total_weight_grams: number;
    addresses: ShopAddress[];
    selected_address_id: number | null;
    shipping_options: ShippingOption[];
    shipping_error: string | null;
    /** Hasil cek kode voucher (?voucher=KODE); null = belum ada kode dicek. */
    voucher: CheckoutVoucher | null;
};

export type CheckoutVoucher = {
    code: string;
    amount: number;
    min_purchase: number;
    /** Pesan bila kode tidak bisa dipakai; null = sah. */
    error: string | null;
};

export type OrderConfirmationItem = {
    product_name: string;
    variant_name: string | null;
    qty: number;
    price: number;
    line_total: number;
};

/** Props halaman konfirmasi pesanan (shop/order-confirmation). */
export type OrderConfirmationProps = {
    order: {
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
        shipping_recipient_name: string;
        shipping_city: string;
        items: OrderConfirmationItem[];
    };
    bank_accounts: Array<{
        bank: string;
        account_number: string;
        account_holder: string;
    }>;
    payment: {
        is_gateway_order: boolean;
        checkout_url: string | null;
        checkout_url_expires_at: string | null;
        checkout_error: string | null;
        // Alur lama (transfer manual) — hanya untuk pesanan sebelum fitur
        // pembayaran otomatis ada (docs/business-rules.md §5).
        can_upload: boolean;
        proof_status: string | null;
        proof_status_label: string | null;
        rejection_reason: string | null;
    };
    flash: { success: string | null };
};

/** Shared props Inertia yang dipakai layout storefront. */
export type StoreSharedProps = {
    auth: { user: User | null };
    cart: ShopCart;
    store: {
        name: string;
        logo: string | null;
        whatsapp: string;
        contact_email: string;
        social: {
            instagram: string;
            tiktok: string;
            facebook: string;
            facebook_url: string | null;
        };
        announcement: {
            enabled: boolean;
            text: string | null;
        };
    };
};
