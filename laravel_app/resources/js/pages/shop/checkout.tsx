import { Head, router, useForm, usePage } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import {
    store as placeOrder,
    storeAddress,
} from '@/actions/App/Http/Controllers/Shop/CheckoutController';
import AreaSearch from '@/components/store/area-search';
import type { AreaResult } from '@/components/store/area-search';
import PriceTag from '@/components/store/price-tag';
import SectionHeader from '@/components/store/section-header';
import { StoreButton } from '@/components/store/store-button';
import { formatRupiah } from '@/lib/format';
import { cn } from '@/lib/utils';
import { checkout } from '@/routes';
import type { CheckoutPageProps, ShopAddress } from '@/types/shop';

const container = 'mx-auto w-full max-w-7xl px-4 md:px-6 lg:px-12';
const fieldClass =
    'mt-1 w-full border border-border-subtle bg-surface px-3 py-2 text-sm text-text-primary outline-none focus:border-navy';
const labelClass =
    'text-[11px] font-medium tracking-[0.14em] text-text-muted uppercase';

export default function Checkout() {
    const props = usePage<CheckoutPageProps>().props;
    const {
        items,
        subtotal,
        member_discount_threshold,
        member_discount_percent,
        is_member,
        member_number,
        free_shipping,
        addresses,
        selected_address_id,
        shipping_options,
        shipping_error,
        voucher,
    } = props;

    const [service, setService] = useState(shipping_options[0]?.service ?? '');
    const [memberNumber, setMemberNumber] = useState(member_number ?? '');
    const [voucherInput, setVoucherInput] = useState(voucher?.code ?? '');
    const [voucherLoading, setVoucherLoading] = useState(false);
    const [showAddressForm, setShowAddressForm] = useState(
        addresses.length === 0,
    );

    const selectedOption = useMemo(
        () => shipping_options.find((option) => option.service === service),
        [shipping_options, service],
    );

    // Preview diskon (server menghitung ulang & memverifikasi nomor saat order).
    // Diskon berlaku bila nomor member cocok milik sendiri & aktif, ATAU subtotal
    // di atas ambang.
    const memberRate =
        is_member && memberNumber.trim() === (member_number ?? '');
    const member_discount_active =
        memberRate || subtotal > member_discount_threshold;
    const member_discount = member_discount_active
        ? Math.floor((subtotal * member_discount_percent) / 100)
        : 0;

    // Voucher: kode dicek server (?voucher=KODE). Potongan dibatasi sisa
    // subtotal setelah diskon member; server menghitung ulang saat order.
    const appliedVoucher = voucher && voucher.error === null ? voucher : null;
    const voucher_discount = appliedVoucher
        ? Math.min(appliedVoucher.amount, subtotal - member_discount)
        : 0;

    const shippingCost = free_shipping ? 0 : (selectedOption?.cost ?? 0);
    const total = subtotal - member_discount - voucher_discount + shippingCost;

    const orderForm = useForm({
        address_id: selected_address_id,
        shipping_service: service,
        member_number: memberNumber,
        voucher_code: '',
    });

    const selectAddress = (id: number) => {
        router.get(
            checkout().url,
            appliedVoucher
                ? { address_id: id, voucher: appliedVoucher.code }
                : { address_id: id },
            { preserveScroll: true, preserveState: false },
        );
    };

    const checkVoucher = (code: string) => {
        const query: Record<string, string | number> = {};

        if (selected_address_id !== null) {
            query.address_id = selected_address_id;
        }

        if (code.trim() !== '') {
            query.voucher = code.trim();
        }

        router.get(checkout().url, query, {
            only: ['voucher'],
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onStart: () => setVoucherLoading(true),
            onFinish: () => setVoucherLoading(false),
        });
    };

    const removeVoucher = () => {
        setVoucherInput('');
        orderForm.clearErrors('voucher_code');
        checkVoucher('');
    };

    const submitOrder = () => {
        orderForm.transform(() => ({
            address_id: selected_address_id,
            shipping_service: service,
            member_number: memberNumber,
            voucher_code: appliedVoucher?.code ?? '',
        }));
        orderForm.post(placeOrder().url, { preserveScroll: true });
    };

    // Error `cart` datang dari validasi server (stok/ketersediaan), di luar
    // field form sehingga perlu diakses lewat tipe longgar.
    const cartError = (orderForm.errors as Record<string, string | undefined>)
        .cart;

    const canOrder =
        selected_address_id !== null &&
        service !== '' &&
        items.length > 0 &&
        !orderForm.processing;

    return (
        <>
            <Head title="Checkout" />

            <section className={`${container} py-16 md:py-20`}>
                <SectionHeader eyebrow="Checkout" title="Selesaikan Pesanan" />

                <div className="mt-12 grid gap-12 lg:grid-cols-3">
                    <div className="space-y-10 lg:col-span-2">
                        {/* Alamat pengiriman */}
                        <div>
                            <div className="flex items-center justify-between">
                                <p className="text-[12px] font-medium tracking-[0.18em] text-navy uppercase">
                                    Alamat Pengiriman
                                </p>
                                {addresses.length > 0 && (
                                    <button
                                        type="button"
                                        onClick={() =>
                                            setShowAddressForm((open) => !open)
                                        }
                                        className="text-[11px] font-medium tracking-[0.14em] text-navy uppercase underline-offset-4 hover:underline"
                                    >
                                        {showAddressForm
                                            ? 'Tutup'
                                            : '+ Tambah Alamat'}
                                    </button>
                                )}
                            </div>

                            {addresses.length > 0 && (
                                <div className="mt-5 space-y-3">
                                    {addresses.map((address) => (
                                        <AddressOption
                                            key={address.id}
                                            address={address}
                                            selected={
                                                address.id ===
                                                selected_address_id
                                            }
                                            onSelect={() =>
                                                selectAddress(address.id)
                                            }
                                        />
                                    ))}
                                </div>
                            )}

                            {showAddressForm && (
                                <AddressForm
                                    onCancel={
                                        addresses.length > 0
                                            ? () => setShowAddressForm(false)
                                            : undefined
                                    }
                                />
                            )}
                        </div>

                        {/* Layanan pengiriman */}
                        <div>
                            <p className="text-[12px] font-medium tracking-[0.18em] text-navy uppercase">
                                Layanan Pengiriman
                            </p>

                            {selected_address_id === null ? (
                                <p className="mt-4 text-sm text-text-muted">
                                    Pilih atau tambahkan alamat dahulu untuk
                                    melihat ongkos kirim.
                                </p>
                            ) : shipping_error !== null ? (
                                <p className="mt-4 border border-border-subtle bg-surface-muted px-4 py-3 text-sm text-text-muted">
                                    {shipping_error}
                                </p>
                            ) : shipping_options.length === 0 ? (
                                <p className="mt-4 text-sm text-text-muted">
                                    Tidak ada layanan untuk tujuan ini.
                                </p>
                            ) : (
                                <div className="mt-5 space-y-3">
                                    {free_shipping && (
                                        <p className="border border-navy bg-navy/5 px-4 py-2 text-[11px] font-medium tracking-[0.14em] text-navy uppercase">
                                            Gratis Ongkir untuk Pesanan Pertama
                                        </p>
                                    )}
                                    {shipping_options.map((option) => (
                                        <label
                                            key={option.service}
                                            className={cn(
                                                'flex cursor-pointer items-center justify-between border px-4 py-3 transition-colors',
                                                option.service === service
                                                    ? 'border-navy'
                                                    : 'border-border-subtle hover:border-navy',
                                            )}
                                        >
                                            <span className="flex items-center gap-3">
                                                <input
                                                    type="radio"
                                                    name="shipping_service"
                                                    value={option.service}
                                                    checked={
                                                        option.service ===
                                                        service
                                                    }
                                                    onChange={() =>
                                                        setService(
                                                            option.service,
                                                        )
                                                    }
                                                    className="accent-navy"
                                                />
                                                <span>
                                                    <span className="block text-sm font-medium text-text-primary">
                                                        {option.label}
                                                    </span>
                                                    {option.etd && (
                                                        <span className="block text-xs text-text-muted">
                                                            Estimasi{' '}
                                                            {option.etd}
                                                        </span>
                                                    )}
                                                </span>
                                            </span>
                                            <span className="text-sm font-medium text-navy">
                                                {free_shipping
                                                    ? 'Gratis'
                                                    : formatRupiah(option.cost)}
                                            </span>
                                        </label>
                                    ))}
                                </div>
                            )}
                            {orderForm.errors.shipping_service && (
                                <p className="mt-2 text-sm text-red-600">
                                    {orderForm.errors.shipping_service}
                                </p>
                            )}
                        </div>

                        {/* Junso Skin Club — diskon via nomor member */}
                        <div>
                            <p className="text-[12px] font-medium tracking-[0.18em] text-navy uppercase">
                                Junso Skin Club
                            </p>
                            {is_member ? (
                                <>
                                    <p className="mt-2 text-sm text-text-muted">
                                        Masukkan nomor member Anda untuk diskon{' '}
                                        {member_discount_percent}% tiap belanja.
                                    </p>
                                    <input
                                        type="text"
                                        value={memberNumber}
                                        onChange={(e) =>
                                            setMemberNumber(e.target.value)
                                        }
                                        placeholder="Nomor member"
                                        className="mt-2 w-full max-w-xs border border-border-subtle bg-surface px-3 py-2 text-sm tracking-[0.1em] text-text-primary outline-none focus:border-navy"
                                    />
                                    {memberRate && (
                                        <p className="mt-2 text-sm font-medium text-navy">
                                            ✓ Diskon member{' '}
                                            {member_discount_percent}%
                                            diterapkan.
                                        </p>
                                    )}
                                </>
                            ) : (
                                <p className="mt-2 text-sm text-text-muted">
                                    Member Junso Skin Club dapat diskon{' '}
                                    {member_discount_percent}% setiap belanja.
                                    Daftar di halaman Akun → Skin Club.
                                </p>
                            )}
                        </div>
                    </div>

                    {/* Ringkasan */}
                    <div className="h-fit border border-border-subtle p-6">
                        <p className="text-[12px] font-medium tracking-[0.18em] text-navy uppercase">
                            Ringkasan Pesanan
                        </p>

                        <div className="mt-5 space-y-3 border-t border-border-subtle pt-5">
                            {items.map((item) => (
                                <div
                                    key={item.variant_id}
                                    className="flex justify-between gap-3 text-sm"
                                >
                                    <span className="text-text-muted">
                                        {item.product_name}
                                        <span className="text-text-muted">
                                            {' '}
                                            × {item.qty}
                                        </span>
                                    </span>
                                    <span className="shrink-0 text-text-primary">
                                        {formatRupiah(item.line_total)}
                                    </span>
                                </div>
                            ))}
                        </div>

                        {/* Voucher: kode sekali pakai */}
                        <div className="mt-5 border-t border-border-subtle pt-5">
                            <p className="text-[11px] font-medium tracking-[0.14em] text-navy uppercase">
                                Kode Voucher
                            </p>
                            {appliedVoucher ? (
                                <div className="mt-3 flex items-center justify-between gap-2 border border-navy bg-navy/5 px-3 py-2.5">
                                    <span className="text-xs text-navy">
                                        <span className="font-semibold tracking-[0.08em]">
                                            {appliedVoucher.code}
                                        </span>{' '}
                                        · potongan{' '}
                                        {formatRupiah(appliedVoucher.amount)}
                                    </span>
                                    <button
                                        type="button"
                                        onClick={removeVoucher}
                                        className="text-[11px] font-medium tracking-[0.14em] text-text-muted uppercase hover:text-navy"
                                    >
                                        Hapus
                                    </button>
                                </div>
                            ) : (
                                <form
                                    onSubmit={(event) => {
                                        event.preventDefault();
                                        orderForm.clearErrors('voucher_code');
                                        checkVoucher(voucherInput);
                                    }}
                                    className="mt-3 flex gap-2"
                                >
                                    <input
                                        type="text"
                                        value={voucherInput}
                                        onChange={(e) =>
                                            setVoucherInput(
                                                e.target.value.toUpperCase(),
                                            )
                                        }
                                        placeholder="Masukkan kode voucher"
                                        className="w-full border border-border-subtle bg-surface px-3 py-2 text-xs tracking-[0.08em] text-text-primary outline-none focus:border-navy"
                                    />
                                    <StoreButton
                                        type="submit"
                                        variant="outline"
                                        className="shrink-0 px-4 text-xs"
                                        disabled={
                                            voucherInput.trim() === '' ||
                                            voucherLoading
                                        }
                                    >
                                        {voucherLoading ? 'Cek…' : 'Pakai'}
                                    </StoreButton>
                                </form>
                            )}
                            {voucher?.error && (
                                <p className="mt-2 text-xs text-red-600">
                                    {voucher.error}
                                </p>
                            )}
                            {orderForm.errors.voucher_code && (
                                <p className="mt-2 text-xs text-red-600">
                                    {orderForm.errors.voucher_code}
                                </p>
                            )}
                        </div>

                        <div className="mt-5 space-y-2 border-t border-border-subtle pt-5 text-sm">
                            <Row
                                label="Subtotal"
                                value={formatRupiah(subtotal)}
                            />
                            {member_discount_active && (
                                <Row
                                    label={`Diskon Member (${member_discount_percent}%)`}
                                    value={`− ${formatRupiah(member_discount)}`}
                                    accent
                                />
                            )}
                            {appliedVoucher && voucher_discount > 0 && (
                                <Row
                                    label={`Voucher ${appliedVoucher.code}`}
                                    value={`− ${formatRupiah(voucher_discount)}`}
                                    accent
                                />
                            )}
                            <Row
                                label="Ongkos Kirim"
                                value={
                                    free_shipping
                                        ? 'Gratis'
                                        : selectedOption
                                          ? formatRupiah(shippingCost)
                                          : '—'
                                }
                            />
                        </div>

                        <div className="mt-5 flex items-center justify-between border-t border-border-subtle pt-5">
                            <span className="text-[12px] font-medium tracking-[0.14em] text-navy uppercase">
                                Total
                            </span>
                            <PriceTag price={total} className="text-lg" />
                        </div>

                        <StoreButton
                            onClick={submitOrder}
                            disabled={!canOrder}
                            className="mt-6 w-full"
                        >
                            {orderForm.processing
                                ? 'Memproses…'
                                : 'Buat Pesanan'}
                        </StoreButton>

                        {cartError && (
                            <p className="mt-3 text-sm text-red-600">
                                {cartError}
                            </p>
                        )}
                        {orderForm.errors.address_id && (
                            <p className="mt-3 text-sm text-red-600">
                                {orderForm.errors.address_id}
                            </p>
                        )}

                        <p className="mt-4 text-xs text-text-muted">
                            Setelah pesanan dibuat, Anda akan menerima instruksi
                            pembayaran transfer beserta batas waktunya.
                        </p>
                    </div>
                </div>
            </section>
        </>
    );
}

function Row({
    label,
    value,
    accent,
}: {
    label: string;
    value: string;
    accent?: boolean;
}) {
    return (
        <div className="flex items-center justify-between">
            <span className="text-text-muted">{label}</span>
            <span className={accent ? 'text-navy' : 'text-text-primary'}>
                {value}
            </span>
        </div>
    );
}

function AddressOption({
    address,
    selected,
    onSelect,
}: {
    address: ShopAddress;
    selected: boolean;
    onSelect: () => void;
}) {
    return (
        <label
            className={cn(
                'flex cursor-pointer gap-3 border px-4 py-3 transition-colors',
                selected
                    ? 'border-navy'
                    : 'border-border-subtle hover:border-navy',
            )}
        >
            <input
                type="radio"
                name="address_id"
                checked={selected}
                onChange={onSelect}
                className="mt-1 accent-navy"
            />
            <span className="text-sm">
                <span className="block font-medium text-text-primary">
                    {address.recipient_name}
                    {address.label && (
                        <span className="text-text-muted">
                            {' '}
                            · {address.label}
                        </span>
                    )}
                </span>
                <span className="block text-text-muted">{address.phone}</span>
                <span className="block text-text-muted">
                    {address.address_line}, {address.district}, {address.city},{' '}
                    {address.province} {address.postal_code}
                </span>
            </span>
        </label>
    );
}

function AddressForm({ onCancel }: { onCancel?: () => void }) {
    const form = useForm({
        label: '',
        recipient_name: '',
        phone: '',
        province: '',
        city: '',
        district: '',
        postal_code: '',
        courier_area_code: '',
        address_line: '',
    });

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        form.post(storeAddress().url, { preserveScroll: true });
    };

    const field = (
        name: keyof typeof form.data,
        label: string,
        required = true,
    ) => (
        <div>
            <label className={labelClass}>{label}</label>
            <input
                type="text"
                value={form.data[name]}
                onChange={(event) => form.setData(name, event.target.value)}
                className={fieldClass}
                required={required}
            />
            {form.errors[name] && (
                <p className="mt-1 text-xs text-red-600">{form.errors[name]}</p>
            )}
        </div>
    );

    const selectArea = (area: AreaResult) => {
        form.setData((data) => ({
            ...data,
            province: area.province,
            city: area.city,
            district: area.district,
            postal_code: area.postal_code,
            courier_area_code: area.id,
        }));
    };

    return (
        <form
            onSubmit={submit}
            className="mt-5 space-y-4 border border-border-subtle p-5"
        >
            <div className="grid gap-4 sm:grid-cols-2">
                {field('recipient_name', 'Nama Penerima')}
                {field('phone', 'No. HP')}
            </div>
            <AreaSearch
                selected={{
                    province: form.data.province,
                    city: form.data.city,
                    district: form.data.district,
                    postal_code: form.data.postal_code,
                }}
                onSelect={selectArea}
                error={
                    form.errors.province ||
                    form.errors.city ||
                    form.errors.district ||
                    form.errors.postal_code
                }
            />
            <div>
                <label className={labelClass}>Alamat Lengkap</label>
                <textarea
                    value={form.data.address_line}
                    onChange={(event) =>
                        form.setData('address_line', event.target.value)
                    }
                    className={fieldClass}
                    rows={2}
                    required
                />
                {form.errors.address_line && (
                    <p className="mt-1 text-xs text-red-600">
                        {form.errors.address_line}
                    </p>
                )}
            </div>
            {field('label', 'Label (opsional, mis. Rumah)', false)}

            <div className="flex gap-3">
                <StoreButton disabled={form.processing} type="submit">
                    {form.processing ? 'Menyimpan…' : 'Simpan Alamat'}
                </StoreButton>
                {onCancel && (
                    <button
                        type="button"
                        onClick={onCancel}
                        className="text-[11px] font-medium tracking-[0.14em] text-text-muted uppercase hover:text-navy"
                    >
                        Batal
                    </button>
                )}
            </div>
        </form>
    );
}
