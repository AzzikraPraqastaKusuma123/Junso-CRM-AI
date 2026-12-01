import { Head, router, useForm, usePage } from '@inertiajs/react';
import { useEffect, useMemo } from 'react';
import MembershipController, {
    store,
} from '@/actions/App/Http/Controllers/Account/MembershipController';
import AccountNav from '@/components/account/account-nav';
import AreaSearch from '@/components/store/area-search';
import type { AreaResult } from '@/components/store/area-search';
import MembershipCard from '@/components/store/membership-card';
import { StoreButton } from '@/components/store/store-button';
import { formatRupiah } from '@/lib/format';
import { cn } from '@/lib/utils';
import type { AccountMembershipProps } from '@/types/account';

const container = 'mx-auto w-full max-w-3xl px-4 py-12 md:px-6 md:py-16';
const field =
    'mt-1 w-full border border-border-subtle bg-surface px-3 py-2 text-sm text-text-primary outline-none focus:border-navy';
const label =
    'text-[11px] font-medium tracking-[0.14em] text-text-muted uppercase';
/** Tombol "Bayar Sekarang" — tautan KELUAR ke halaman hosted DOKU, jadi
 * anchor biasa (bukan Inertia Link) — sama seperti shop/order-confirmation.tsx. */
const payNowClass =
    'mt-4 inline-flex items-center justify-center px-8 py-3 text-[12px] font-medium tracking-[0.12em] uppercase transition-colors bg-navy text-white hover:bg-navy-hover';

type ApplyForm = {
    phone: string;
    address: string;
    shipping_province: string;
    shipping_city: string;
    shipping_district: string;
    shipping_postal_code: string;
    shipping_area_code: string;
    shipping_service: string;
    skin_type: string;
    goals: string[];
    interest: string;
    birthdate: string;
};

export default function AccountMembership() {
    const {
        membership,
        payment,
        gateway_payment: gatewayPayment,
        shipping_options,
        shipping_error,
        options,
    } = usePage<AccountMembershipProps>().props;

    const status = membership?.status ?? null;
    const isActive = membership?.is_active ?? false;
    const isPending = status === 'pending';
    const showForm =
        !membership || status === 'rejected' || status === 'expired';
    const facewashPromoEnabled = payment.facewash_promo_enabled;
    const facewashFreeShippingEnabled = payment.facewash_free_shipping_enabled;

    const waLink = `https://wa.me/${payment.whatsapp}?text=${encodeURIComponent(
        'Halo Junso, saya sudah transfer iuran Junso Skin Club. Berikut bukti transfernya.',
    )}`;

    // Selama menunggu pembayaran gateway, poll ringan tiap 5 detik supaya
    // begitu webhook DOKU masuk & keanggotaan aktif, halaman update sendiri
    // tanpa perlu refresh manual — sama seperti shop/order-confirmation.tsx.
    useEffect(() => {
        if (!gatewayPayment.is_gateway_membership || !isPending) {
            return;
        }

        const id = setInterval(() => {
            router.reload({ only: ['membership', 'gateway_payment'] });
        }, 5000);

        return () => clearInterval(id);
    }, [gatewayPayment.is_gateway_membership, isPending]);

    const form = useForm<ApplyForm>({
        phone: membership?.phone ?? '',
        address: membership?.address ?? '',
        shipping_province: membership?.shipping_province ?? '',
        shipping_city: membership?.shipping_city ?? '',
        shipping_district: membership?.shipping_district ?? '',
        shipping_postal_code: membership?.shipping_postal_code ?? '',
        shipping_area_code: membership?.shipping_area_code ?? '',
        shipping_service: membership?.shipping_service ?? '',
        skin_type: membership?.skin_type ?? '',
        goals: membership?.goals ?? [],
        interest: membership?.interest ?? '',
        birthdate: membership?.birthdate ?? '',
    });

    const selectedOption = useMemo(
        () =>
            shipping_options.find(
                (option) => option.service === form.data.shipping_service,
            ),
        [shipping_options, form.data.shipping_service],
    );

    const shippingCost = facewashPromoEnabled
        ? (selectedOption?.cost ?? 0)
        : 0;
    const payableShippingCost = facewashFreeShippingEnabled ? 0 : shippingCost;
    const total = payment.fee + payableShippingCost;
    const paidShippingCost = membership?.shipping_free
        ? 0
        : (membership?.shipping_cost ?? 0);

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        form.post(store().url, { preserveScroll: true });
    };

    const toggleGoal = (value: string) => {
        form.setData(
            'goals',
            form.data.goals.includes(value)
                ? form.data.goals.filter((g) => g !== value)
                : [...form.data.goals, value],
        );
    };

    // Alamat dipilih lewat pencarian area → simpan komponen wilayah lalu ambil
    // ulang daftar kurir/ongkir untuk kode pos itu (partial reload). Beda dari
    // pemilihan alamat di checkout: di sini wilayah adalah input bebas yang
    // hanya ada di state form lokal, jadi wajib preserveState agar tidak
    // ke-reset saat remount.
    const selectArea = (area: AreaResult) => {
        form.setData((data) => ({
            ...data,
            shipping_province: area.province,
            shipping_city: area.city,
            shipping_district: area.district,
            shipping_postal_code: area.postal_code,
            shipping_area_code: area.id,
            shipping_service: '',
        }));

        router.get(
            MembershipController.index().url,
            {
                shipping_postal_code: area.postal_code,
                shipping_area_code: area.id,
            },
            {
                only: ['shipping_options', 'shipping_error'],
                preserveScroll: true,
                preserveState: true,
            },
        );
    };

    return (
        <>
            <Head title="Junso Skin Club" />

            <section className={container}>
                <h1 className="font-display text-3xl font-medium text-navy">
                    Junso Skin Club
                </h1>
                <div className="mt-6">
                    <AccountNav />
                </div>

                {/* Kartu member aktif */}
                {isActive && membership && (
                    <div className="mt-8 space-y-6">
                        <MembershipCard
                            name={membership.name}
                            memberNo={membership.member_no}
                            tier={membership.tier}
                            expiresAt={membership.expires_at}
                            active
                        />
                        <p className="text-sm text-text-muted">
                            Keanggotaan Anda aktif hingga{' '}
                            <span className="font-medium text-text-primary">
                                {membership.expires_at
                                    ? new Date(
                                          membership.expires_at,
                                      ).toLocaleDateString('id-ID', {
                                          dateStyle: 'long',
                                      })
                                    : '—'}
                            </span>
                            . Tunjukkan kartu ini untuk klaim benefit member.
                        </p>
                    </div>
                )}

                {/* Menunggu pembayaran */}
                {isPending && gatewayPayment.is_gateway_membership && (
                    <div className="mt-8 space-y-5">
                        <div className="border border-navy bg-navy/5 px-4 py-3 text-sm text-navy">
                            Pendaftaran Anda diterima. Selesaikan pembayaran
                            untuk mengaktifkan keanggotaan.
                        </div>

                        <GatewayPaymentPanel
                            payment={payment}
                            shippingCost={paidShippingCost}
                            gatewayPayment={gatewayPayment}
                        />
                    </div>
                )}

                {/* Menunggu verifikasi — alur lama, pendaftaran sebelum DOKU */}
                {isPending && !gatewayPayment.is_gateway_membership && (
                    <div className="mt-8 space-y-5">
                        <div className="border border-navy bg-navy/5 px-4 py-3 text-sm text-navy">
                            Pendaftaran Anda diterima dan sedang{' '}
                            <strong>menunggu verifikasi pembayaran</strong>.
                            Selesaikan langkah berikut.
                        </div>

                        <PaymentInstructions
                            payment={payment}
                            shippingCost={paidShippingCost}
                            waLink={waLink}
                        />
                    </div>
                )}

                {/* Form pendaftaran (baru / ditolak / kedaluwarsa) */}
                {showForm && (
                    <div className="mt-8 space-y-6">
                        {status === 'rejected' && membership?.admin_note && (
                            <div className="border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-700">
                                Pendaftaran sebelumnya ditolak:{' '}
                                {membership.admin_note}. Silakan daftar ulang.
                            </div>
                        )}
                        {status === 'expired' && (
                            <div className="border border-border-subtle bg-surface-muted px-4 py-3 text-sm text-text-muted">
                                Keanggotaan Anda telah berakhir. Daftar ulang
                                untuk memperpanjang.
                            </div>
                        )}

                        {/* Benefit & biaya */}
                        <div className="border border-border-subtle bg-surface p-5">
                            <p className="text-[12px] font-medium tracking-[0.18em] text-navy uppercase">
                                Bergabung dengan Junso Skin Club
                            </p>
                            <p className="mt-2 text-sm text-text-muted">
                                Biaya keanggotaan{' '}
                                <span className="font-semibold text-navy">
                                    {formatRupiah(payment.fee)}
                                </span>{' '}
                                berlaku selama {payment.duration_months} bulan.{' '}
                                {facewashPromoEnabled && payment.benefit_text}
                            </p>
                            {facewashPromoEnabled &&
                                (facewashFreeShippingEnabled ? (
                                    <p className="mt-2 text-xs text-text-muted">
                                        Ongkir pengiriman facewash{' '}
                                        <span className="font-medium text-emerald-700">
                                            GRATIS
                                        </span>{' '}
                                        (ditanggung Junso). Pilih kurir &
                                        alamat tujuan di bawah.
                                    </p>
                                ) : (
                                    <p className="mt-2 text-xs text-text-muted">
                                        Ongkir pengiriman facewash dihitung
                                        sesuai alamat & kurir yang Anda pilih
                                        di bawah, lalu ditambahkan ke total
                                        bayar.
                                    </p>
                                ))}
                        </div>

                        <form
                            onSubmit={submit}
                            className="space-y-5 border border-border-subtle bg-surface p-5"
                        >
                            <div>
                                <label className={label}>
                                    No. HP / WhatsApp
                                </label>
                                <input
                                    type="text"
                                    value={form.data.phone}
                                    onChange={(e) =>
                                        form.setData('phone', e.target.value)
                                    }
                                    className={field}
                                    placeholder="08xxxxxxxxxx"
                                />
                                {form.errors.phone && (
                                    <p className="mt-1 text-xs text-red-600">
                                        {form.errors.phone}
                                    </p>
                                )}
                            </div>

                            {facewashPromoEnabled ? (
                                <div className="space-y-4">
                                    <AreaSearch
                                        selected={{
                                            province:
                                                form.data.shipping_province,
                                            city: form.data.shipping_city,
                                            district:
                                                form.data.shipping_district,
                                            postal_code:
                                                form.data.shipping_postal_code,
                                        }}
                                        onSelect={selectArea}
                                        error={
                                            form.errors.shipping_province ||
                                            form.errors.shipping_city ||
                                            form.errors.shipping_district ||
                                            form.errors.shipping_postal_code
                                        }
                                    />

                                    <div>
                                        <label className={label}>
                                            Alamat Lengkap (nama jalan, no.
                                            rumah)
                                        </label>
                                        <textarea
                                            value={form.data.address}
                                            onChange={(e) =>
                                                form.setData(
                                                    'address',
                                                    e.target.value,
                                                )
                                            }
                                            rows={3}
                                            className={field}
                                            placeholder="Nama jalan, no. rumah, RT/RW"
                                        />
                                        {form.errors.address && (
                                            <p className="mt-1 text-xs text-red-600">
                                                {form.errors.address}
                                            </p>
                                        )}
                                    </div>

                                    {form.data.shipping_postal_code !== '' && (
                                        <div>
                                            <label className={label}>
                                                Kurir Pengiriman Facewash
                                            </label>
                                            {shipping_error ? (
                                                <p className="mt-2 text-sm text-red-600">
                                                    {shipping_error}
                                                </p>
                                            ) : shipping_options.length ===
                                              0 ? (
                                                <p className="mt-2 text-sm text-text-muted">
                                                    Tidak ada layanan kurir
                                                    untuk tujuan ini.
                                                </p>
                                            ) : (
                                                <div className="mt-2 space-y-2">
                                                    {shipping_options.map(
                                                        (option) => (
                                                            <label
                                                                key={
                                                                    option.service
                                                                }
                                                                className={cn(
                                                                    'flex cursor-pointer items-center justify-between border px-4 py-3 transition-colors',
                                                                    option.service ===
                                                                        form
                                                                            .data
                                                                            .shipping_service
                                                                        ? 'border-navy'
                                                                        : 'border-border-subtle hover:border-navy',
                                                                )}
                                                            >
                                                                <span className="flex items-center gap-3">
                                                                    <input
                                                                        type="radio"
                                                                        name="shipping_service"
                                                                        value={
                                                                            option.service
                                                                        }
                                                                        checked={
                                                                            option.service ===
                                                                            form
                                                                                .data
                                                                                .shipping_service
                                                                        }
                                                                        onChange={() =>
                                                                            form.setData(
                                                                                'shipping_service',
                                                                                option.service,
                                                                            )
                                                                        }
                                                                        className="accent-navy"
                                                                    />
                                                                    <span>
                                                                        <span className="block text-sm font-medium text-text-primary">
                                                                            {
                                                                                option.label
                                                                            }
                                                                        </span>
                                                                        {option.etd && (
                                                                            <span className="block text-xs text-text-muted">
                                                                                Estimasi{' '}
                                                                                {
                                                                                    option.etd
                                                                                }
                                                                            </span>
                                                                        )}
                                                                    </span>
                                                                </span>
                                                                <span className="text-sm font-medium text-navy">
                                                                    {facewashFreeShippingEnabled ? (
                                                                        <>
                                                                            <span className="mr-1 text-text-muted line-through">
                                                                                {formatRupiah(
                                                                                    option.cost,
                                                                                )}
                                                                            </span>
                                                                            <span className="text-emerald-700">
                                                                                Gratis
                                                                            </span>
                                                                        </>
                                                                    ) : (
                                                                        formatRupiah(
                                                                            option.cost,
                                                                        )
                                                                    )}
                                                                </span>
                                                            </label>
                                                        ),
                                                    )}
                                                </div>
                                            )}
                                            {form.errors.shipping_service && (
                                                <p className="mt-2 text-sm text-red-600">
                                                    {
                                                        form.errors
                                                            .shipping_service
                                                    }
                                                </p>
                                            )}
                                        </div>
                                    )}

                                    {selectedOption && (
                                        <div className="border border-navy bg-navy/5 px-4 py-3 text-sm">
                                            <div className="flex items-center justify-between">
                                                <span className="text-text-muted">
                                                    {facewashFreeShippingEnabled
                                                        ? 'Total bayar (iuran saja, ongkir gratis)'
                                                        : 'Total bayar (iuran + ongkir)'}
                                                </span>
                                                <span className="font-display text-lg font-medium text-navy">
                                                    {formatRupiah(total)}
                                                </span>
                                            </div>
                                            {facewashFreeShippingEnabled && (
                                                <p className="mt-1 text-xs text-text-muted">
                                                    Ongkir{' '}
                                                    {formatRupiah(
                                                        shippingCost,
                                                    )}{' '}
                                                    ditanggung Junso.
                                                </p>
                                            )}
                                        </div>
                                    )}
                                </div>
                            ) : (
                                <div>
                                    <label className={label}>
                                        Alamat Lengkap
                                    </label>
                                    <textarea
                                        value={form.data.address}
                                        onChange={(e) =>
                                            form.setData(
                                                'address',
                                                e.target.value,
                                            )
                                        }
                                        rows={3}
                                        className={field}
                                        placeholder="Nama jalan, no. rumah, kelurahan, kecamatan, kota, kode pos"
                                    />
                                    {form.errors.address && (
                                        <p className="mt-1 text-xs text-red-600">
                                            {form.errors.address}
                                        </p>
                                    )}
                                </div>
                            )}

                            {/* Survei opsional */}
                            <div>
                                <label className={label}>
                                    Jenis kulit (opsional)
                                </label>
                                <select
                                    value={form.data.skin_type}
                                    onChange={(e) =>
                                        form.setData(
                                            'skin_type',
                                            e.target.value,
                                        )
                                    }
                                    className={field}
                                >
                                    <option value="">— pilih —</option>
                                    {options.skin_types.map((o) => (
                                        <option key={o.value} value={o.value}>
                                            {o.label}
                                        </option>
                                    ))}
                                </select>
                            </div>

                            <div>
                                <label className={label}>
                                    Tujuan kulit (opsional, boleh lebih dari
                                    satu)
                                </label>
                                <div className="mt-2 space-y-2">
                                    {options.goals.map((o) => (
                                        <label
                                            key={o.value}
                                            className="flex items-center gap-2 text-sm text-text-primary"
                                        >
                                            <input
                                                type="checkbox"
                                                checked={form.data.goals.includes(
                                                    o.value,
                                                )}
                                                onChange={() =>
                                                    toggleGoal(o.value)
                                                }
                                                className="accent-navy"
                                            />
                                            {o.label}
                                        </label>
                                    ))}
                                </div>
                            </div>

                            <div>
                                <label className={label}>
                                    Tertarik dengan (opsional)
                                </label>
                                <select
                                    value={form.data.interest}
                                    onChange={(e) =>
                                        form.setData('interest', e.target.value)
                                    }
                                    className={field}
                                >
                                    <option value="">— pilih —</option>
                                    {options.interests.map((o) => (
                                        <option key={o.value} value={o.value}>
                                            {o.label}
                                        </option>
                                    ))}
                                </select>
                            </div>

                            <div>
                                <label className={label}>
                                    Tanggal lahir (opsional)
                                </label>
                                <input
                                    type="date"
                                    value={form.data.birthdate}
                                    onChange={(e) =>
                                        form.setData(
                                            'birthdate',
                                            e.target.value,
                                        )
                                    }
                                    className={field}
                                />
                            </div>

                            <StoreButton
                                type="submit"
                                disabled={form.processing}
                            >
                                {form.processing
                                    ? 'Mengirim…'
                                    : 'Daftar & Lanjut Bayar'}
                            </StoreButton>
                        </form>
                    </div>
                )}
            </section>
        </>
    );
}

function GatewayPaymentPanel({
    payment,
    shippingCost,
    gatewayPayment,
}: {
    payment: AccountMembershipProps['payment'];
    shippingCost: number;
    gatewayPayment: AccountMembershipProps['gateway_payment'];
}) {
    const total = payment.fee + shippingCost;

    return (
        <div className="border border-navy p-5">
            <p className="text-[12px] font-medium tracking-[0.18em] text-navy uppercase">
                Pembayaran
            </p>
            <p className="mt-1 font-display text-2xl font-medium text-navy">
                {formatRupiah(total)}
            </p>
            {shippingCost > 0 && (
                <p className="mt-1 text-xs text-text-muted">
                    Iuran {formatRupiah(payment.fee)} + ongkir facewash{' '}
                    {formatRupiah(shippingCost)}.
                </p>
            )}

            {gatewayPayment.checkout_url ? (
                <>
                    <p className="mt-3 text-sm text-text-muted">
                        Selesaikan pembayaran memakai transfer VA, QRIS,
                        e-wallet, atau kartu kredit melalui halaman
                        pembayaran aman DOKU.
                    </p>
                    <a
                        href={gatewayPayment.checkout_url}
                        className={payNowClass}
                    >
                        Bayar Sekarang
                    </a>
                    <p className="mt-4 text-xs text-text-muted">
                        Halaman ini akan otomatis diperbarui begitu
                        pembayaran Anda diterima.
                    </p>
                </>
            ) : (
                <>
                    <p className="mt-3 text-sm text-red-600">
                        {gatewayPayment.checkout_error ??
                            'Gagal membuka halaman pembayaran. Silakan coba lagi.'}
                    </p>
                    <StoreButton
                        type="button"
                        className="mt-4"
                        onClick={() => router.reload()}
                    >
                        Coba Lagi
                    </StoreButton>
                </>
            )}
        </div>
    );
}

function PaymentInstructions({
    payment,
    shippingCost,
    waLink,
}: {
    payment: AccountMembershipProps['payment'];
    shippingCost: number;
    waLink: string;
}) {
    const total = payment.fee + shippingCost;

    return (
        <div className="border border-navy p-5">
            <p className="text-[12px] font-medium tracking-[0.18em] text-navy uppercase">
                Instruksi Pembayaran
            </p>
            <p className="mt-3 text-sm text-text-muted">
                Transfer total sebesar:
            </p>
            <p className="mt-1 font-display text-2xl font-medium text-navy">
                {formatRupiah(total)}
            </p>
            {shippingCost > 0 && (
                <p className="mt-1 text-xs text-text-muted">
                    Iuran {formatRupiah(payment.fee)} + ongkir facewash{' '}
                    {formatRupiah(shippingCost)}.
                </p>
            )}

            <dl className="mt-4 space-y-1 border border-border-subtle p-4 text-sm">
                <div className="flex justify-between">
                    <dt className="text-text-muted">Bank</dt>
                    <dd className="text-text-primary">{payment.bank}</dd>
                </div>
                <div className="flex justify-between">
                    <dt className="text-text-muted">No. Rekening</dt>
                    <dd className="font-medium text-text-primary">
                        {payment.account_number}
                    </dd>
                </div>
                <div className="flex justify-between">
                    <dt className="text-text-muted">Atas Nama</dt>
                    <dd className="text-text-primary">
                        {payment.account_holder}
                    </dd>
                </div>
            </dl>

            <p className="mt-4 text-sm text-text-muted">
                Setelah transfer, kirim bukti via WhatsApp. Admin akan
                memverifikasi dan mengaktifkan keanggotaan Anda.
            </p>
            <a
                href={waLink}
                target="_blank"
                rel="noopener noreferrer"
                className="mt-3 inline-flex items-center gap-2 bg-navy px-5 py-3 text-[12px] font-medium tracking-[0.12em] text-white uppercase transition-colors hover:bg-navy-hover"
            >
                Kirim Bukti via WhatsApp
            </a>
        </div>
    );
}
