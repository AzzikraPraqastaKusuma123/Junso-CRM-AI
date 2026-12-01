import type { Paginated } from './admin';
import type { ShippingOption, Testimonial } from './shop';

export type AccountOrderRow = {
    id: number;
    order_number: string;
    status: string;
    status_label: string;
    total: number;
    created_at: string | null;
};

export type AccountOrdersProps = {
    orders: Paginated<AccountOrderRow>;
};

export type TrackingEvent = {
    status: string;
    description: string | null;
    timestamp: string;
};

export type AccountOrderDetail = {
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
    created_at: string | null;
    shipped_at: string | null;
    completed_at: string | null;
    cancelled_at: string | null;
    cancel_reason: string | null;
    can_pay: boolean;
    can_cancel: boolean;
    proof_status: string | null;
    proof_status_label: string | null;
    proof_url: string | null;
    proof_is_image: boolean;
    proof_original_name: string | null;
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
        qty: number;
        price: number;
        line_total: number;
    }[];
};

export type AccountOrderDetailProps = {
    order: AccountOrderDetail;
    tracking: TrackingEvent[];
};

export type AccountAddress = {
    id: number;
    label: string | null;
    recipient_name: string;
    phone: string;
    province: string;
    city: string;
    district: string;
    postal_code: string;
    courier_area_code: string | null;
    address_line: string;
    is_default: boolean;
};

export type AccountAddressesProps = {
    addresses: AccountAddress[];
};

export type AccountPointTx = {
    id: number;
    type: string;
    type_label: string;
    points: number;
    note: string | null;
    created_at: string | null;
};

export type AccountPointsProps = {
    balance: number;
    transactions: Paginated<AccountPointTx>;
};

export type ClubProps = {
    membership: { name: string; points_balance: number } | null;
    skinClub: {
        is_member: boolean;
        status: string | null;
        fee: number;
        benefit_text: string;
        duration_months: number;
    } | null;
    rules: {
        rupiah_per_point: number;
        discount_threshold: number;
        discount_percent: number;
    };
    testimonials: Testimonial[];
};

export type MembershipOption = { value: string; label: string };

export type MembershipData = {
    status: string;
    status_label: string;
    is_active: boolean;
    name: string;
    member_no: string | null;
    tier: string;
    started_at: string | null;
    expires_at: string | null;
    phone: string;
    address: string;
    shipping_province: string | null;
    shipping_city: string | null;
    shipping_district: string | null;
    shipping_postal_code: string | null;
    shipping_area_code: string | null;
    shipping_service: string | null;
    shipping_cost: number | null;
    shipping_free: boolean;
    skin_type: string | null;
    goals: string[];
    interest: string | null;
    birthdate: string | null;
    admin_note: string | null;
};

export type MembershipPaymentInfo = {
    fee: number;
    duration_months: number;
    benefit_text: string;
    bank: string;
    account_number: string;
    account_holder: string;
    whatsapp: string;
    facewash_promo_enabled: boolean;
    facewash_free_shipping_enabled: boolean;
};

export type MembershipGatewayPaymentInfo = {
    is_gateway_membership: boolean;
    checkout_url: string | null;
    checkout_url_expires_at: string | null;
    checkout_error: string | null;
};

export type AccountMembershipProps = {
    membership: MembershipData | null;
    payment: MembershipPaymentInfo;
    gateway_payment: MembershipGatewayPaymentInfo;
    shipping_options: ShippingOption[];
    shipping_error: string | null;
    options: {
        skin_types: MembershipOption[];
        goals: MembershipOption[];
        interests: MembershipOption[];
    };
};
