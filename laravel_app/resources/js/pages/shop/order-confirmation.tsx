import { Head, router, useForm, usePage } from '@inertiajs/react';
import { CheckCircle2, FileText } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { store as uploadProof } from '@/actions/App/Http/Controllers/Shop/PaymentController';
import PriceTag from '@/components/store/price-tag';
import { StoreButton, StoreButtonLink } from '@/components/store/store-button';
import { formatRupiah } from '@/lib/format';
import { fileInputClass } from '@/lib/styles';
import { shop } from '@/routes';
import type { OrderConfirmationProps } from '@/types/shop';

const container = 'mx-auto w-full max-w-3xl px-4 md:px-6';

/** Tombol "Bayar Sekarang" — tautan KELUAR ke halaman hosted DOKU, jadi
 * anchor biasa (bukan Inertia Link, yang akan mencoba visit XHR ke domain
 * lain dan gagal). Gaya disamakan dengan StoreButton variant solid. */
const payNowClass =
    'inline-flex items-center justify-center px-8 py-3 text-[12px] font-medium tracking-[0.12em] uppercase transition-colors bg-navy text-white hover:bg-navy-hover';

/** Hitung mundur batas pembayaran yang berdetak tiap detik. */
function Countdown({ deadline }: { deadline: string }) {
    const target = new Date(deadline).getTime();
    const [remaining, setRemaining] = useState(() => target - Date.now());

    useEffect(() => {
        const id = setInterval(() => setRemaining(target - Date.now()), 1000);

        return () => clearInterval(id);
    }, [target]);

    if (remaining <= 0) {
        return (
            <span className="font-medium text-red-600">
                Batas waktu pembayaran telah lewat.
            </span>
        );
    }

    const totalSec = Math.floor(remaining / 1000);
    const h = Math.floor(totalSec / 3600);
    const m = Math.floor((totalSec % 3600) / 60);
    const s = totalSec % 60;
    const pad = (n: number) => String(n).padStart(2, '0');

    return (
        <span className="font-medium text-navy tabular-nums">
            {h > 0 ? `${h} jam ` : ''}
            {pad(m)} menit {pad(s)} detik
        </span>
    );
}

export default function OrderConfirmation() {
    const { order, bank_accounts, payment, flash } =
        usePage<OrderConfirmationProps>().props;

    const fileInput = useRef<HTMLInputElement>(null);
    const proofForm = useForm<{ proof: File | null }>({ proof: null });

    const awaitingPayment = order.status === 'menunggu_pembayaran';

    const deadline = order.payment_deadline_at
        ? new Date(order.payment_deadline_at).toLocaleString('id-ID', {
              dateStyle: 'full',
              timeStyle: 'short',
          })
        : null;

    const bankConfigured = bank_accounts.length > 0;

    // Selama menunggu pembayaran gateway, poll ringan tiap 5 detik supaya
    // begitu webhook DOKU masuk & status pindah ke "diproses", halaman update
    // sendiri tanpa pelanggan perlu refresh manual.
    useEffect(() => {
        if (!payment.is_gateway_order || !awaitingPayment) {
            return;
        }

        const id = setInterval(() => {
            router.reload({ only: ['order', 'payment'] });
        }, 5000);

        return () => clearInterval(id);
    }, [payment.is_gateway_order, awaitingPayment]);

    // Pratinjau bukti yang dipilih sebelum dikirim (alur lama, transfer
    // manual): gambar tampil sebagai thumbnail, PDF sebagai chip nama file.
    // Object URL di-revoke saat berganti.
    const proofFile = proofForm.data.proof;
    const proofPreview = useMemo(() => {
        if (!proofFile) {
            return null;
        }

        const isImage = proofFile.type.startsWith('image/');

        return {
            name: proofFile.name,
            isImage,
            url: isImage ? URL.createObjectURL(proofFile) : null,
        };
    }, [proofFile]);

    useEffect(
        () => () => {
            if (proofPreview?.url) {
                URL.revokeObjectURL(proofPreview.url);
            }
        },
        [proofPreview],
    );

    const submitProof = (event: React.FormEvent) => {
        event.preventDefault();
        proofForm.post(uploadProof(order.id).url, {
            preserveScroll: true,
            onSuccess: () => {
                proofForm.reset('proof');

                if (fileInput.current) {
                    fileInput.current.value = '';
                }
            },
        });
    };

    return (
        <>
            <Head title={`Pesanan ${order.order_number}`} />

            <section className={`${container} py-16 md:py-20`}>
                <div className="flex flex-col items-center text-center">
                    <CheckCircle2
                        className="size-12 text-navy"
                        strokeWidth={1.5}
                    />
                    <h1 className="mt-4 font-display text-3xl font-medium tracking-wide text-navy uppercase">
                        Pesanan Diterima
                    </h1>
                    <p className="mt-2 text-sm text-text-muted">
                        Nomor pesanan Anda
                    </p>
                    <p className="font-display text-xl font-medium text-text-primary">
                        {order.order_number}
                    </p>
                </div>

                {/* Instruksi pembayaran */}
                <div className="mt-10 border border-navy p-6">
                    <p className="text-[12px] font-medium tracking-[0.18em] text-navy uppercase">
                        {payment.is_gateway_order
                            ? 'Pembayaran'
                            : 'Instruksi Pembayaran'}
                    </p>

                    {!payment.is_gateway_order && (
                        <p className="mt-3 text-sm text-text-muted">
                            Selesaikan pembayaran sebesar berikut melalui
                            transfer bank:
                        </p>
                    )}
                    <div className="mt-3">
                        <PriceTag price={order.total} className="text-2xl" />
                    </div>

                    {payment.is_gateway_order ? (
                        <div className="mt-4">
                            {awaitingPayment ? (
                                payment.checkout_url ? (
                                    <>
                                        <p className="text-sm text-text-muted">
                                            Selesaikan pembayaran memakai
                                            transfer VA, QRIS, e-wallet, atau
                                            kartu kredit melalui halaman
                                            pembayaran aman DOKU.
                                        </p>
                                        <a
                                            href={payment.checkout_url}
                                            className={`mt-4 ${payNowClass}`}
                                        >
                                            Bayar Sekarang
                                        </a>
                                        {order.payment_deadline_at && (
                                            <div className="mt-4 text-sm text-text-muted">
                                                <p>
                                                    Sisa waktu pembayaran:{' '}
                                                    <Countdown
                                                        deadline={
                                                            order.payment_deadline_at
                                                        }
                                                    />
                                                </p>
                                                {deadline && (
                                                    <p className="mt-1">
                                                        Batas: {deadline}.
                                                        Pesanan otomatis
                                                        dibatalkan bila melewati
                                                        batas waktu.
                                                    </p>
                                                )}
                                            </div>
                                        )}
                                        <p className="mt-4 text-xs text-text-muted">
                                            Halaman ini akan otomatis diperbarui
                                            begitu pembayaran Anda diterima.
                                        </p>
                                    </>
                                ) : (
                                    <>
                                        <p className="text-sm text-red-600">
                                            {payment.checkout_error ??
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
                                )
                            ) : (
                                <p className="text-sm text-text-muted">
                                    Pembayaran Anda telah diterima. Pesanan
                                    sedang diproses.
                                </p>
                            )}
                        </div>
                    ) : (
                        <>
                            {bankConfigured ? (
                                <div className="mt-4 space-y-3">
                                    {bank_accounts.length > 1 && (
                                        <p className="text-sm text-text-muted">
                                            Transfer ke salah satu rekening
                                            berikut:
                                        </p>
                                    )}
                                    {bank_accounts.map((acc, index) => (
                                        <dl
                                            key={index}
                                            className="space-y-1 border border-border-subtle p-4 text-sm"
                                        >
                                            <div className="flex justify-between">
                                                <dt className="text-text-muted">
                                                    Bank
                                                </dt>
                                                <dd className="text-text-primary">
                                                    {acc.bank}
                                                </dd>
                                            </div>
                                            <div className="flex justify-between">
                                                <dt className="text-text-muted">
                                                    No. Rekening
                                                </dt>
                                                <dd className="font-medium text-text-primary">
                                                    {acc.account_number}
                                                </dd>
                                            </div>
                                            <div className="flex justify-between">
                                                <dt className="text-text-muted">
                                                    Atas Nama
                                                </dt>
                                                <dd className="text-text-primary">
                                                    {acc.account_holder}
                                                </dd>
                                            </div>
                                        </dl>
                                    ))}
                                    <div className="flex justify-between text-sm">
                                        <span className="text-text-muted">
                                            Berita Transfer
                                        </span>
                                        <span className="font-medium text-text-primary">
                                            {order.order_number}
                                        </span>
                                    </div>
                                </div>
                            ) : (
                                <p className="mt-4 border border-border-subtle bg-surface-muted px-4 py-3 text-sm text-text-muted">
                                    Rekening tujuan akan ditampilkan di sini
                                    setelah dikonfigurasi admin toko.
                                </p>
                            )}

                            {order.payment_deadline_at && awaitingPayment && (
                                <div className="mt-4 text-sm text-text-muted">
                                    <p>
                                        Sisa waktu pembayaran:{' '}
                                        <Countdown
                                            deadline={order.payment_deadline_at}
                                        />
                                    </p>
                                    {deadline && (
                                        <p className="mt-1">
                                            Batas: {deadline}. Pesanan otomatis
                                            dibatalkan bila melewati batas
                                            waktu.
                                        </p>
                                    )}
                                </div>
                            )}

                            {/* Status / unggah bukti pembayaran */}
                            <div className="mt-6 border-t border-border-subtle pt-5">
                                {flash.success && (
                                    <p className="mb-4 border border-navy bg-navy/5 px-4 py-2 text-sm text-navy">
                                        {flash.success}
                                    </p>
                                )}

                                {payment.can_upload ? (
                                    <form onSubmit={submitProof}>
                                        <p className="text-[11px] font-medium tracking-[0.14em] text-text-muted uppercase">
                                            Unggah Bukti Pembayaran
                                        </p>
                                        {payment.proof_status === 'rejected' &&
                                            payment.rejection_reason && (
                                                <p className="mt-2 text-sm text-red-600">
                                                    Bukti sebelumnya ditolak:{' '}
                                                    {payment.rejection_reason}.
                                                    Silakan unggah ulang.
                                                </p>
                                            )}
                                        <input
                                            ref={fileInput}
                                            type="file"
                                            accept=".jpg,.jpeg,.png,.webp,.pdf"
                                            onChange={(event) =>
                                                proofForm.setData(
                                                    'proof',
                                                    event.target.files?.[0] ??
                                                        null,
                                                )
                                            }
                                            className={`mt-3 ${fileInputClass}`}
                                        />
                                        <p className="mt-2 text-xs text-text-muted">
                                            Format JPG, PNG, WEBP, atau PDF.
                                            Maksimal 5 MB.
                                        </p>
                                        {proofPreview &&
                                            (proofPreview.isImage &&
                                            proofPreview.url ? (
                                                <figure className="mt-3">
                                                    <img
                                                        src={proofPreview.url}
                                                        alt="Pratinjau bukti pembayaran"
                                                        className="max-h-64 w-auto rounded border border-border-subtle"
                                                    />
                                                    <figcaption className="mt-1.5 text-xs text-text-muted">
                                                        {proofPreview.name}
                                                    </figcaption>
                                                </figure>
                                            ) : (
                                                <div className="mt-3 flex items-center gap-2 border border-border-subtle px-3 py-2 text-sm text-text-muted">
                                                    <FileText className="size-4 shrink-0" />
                                                    <span className="truncate">
                                                        {proofPreview.name}
                                                    </span>
                                                </div>
                                            ))}
                                        {proofForm.errors.proof && (
                                            <p className="mt-2 text-sm text-red-600">
                                                {proofForm.errors.proof}
                                            </p>
                                        )}
                                        <StoreButton
                                            type="submit"
                                            disabled={
                                                !proofForm.data.proof ||
                                                proofForm.processing
                                            }
                                            className="mt-4"
                                        >
                                            {proofForm.processing
                                                ? 'Mengunggah…'
                                                : 'Kirim Bukti'}
                                        </StoreButton>
                                    </form>
                                ) : (
                                    <p className="text-sm text-text-muted">
                                        {payment.proof_status === 'accepted'
                                            ? 'Pembayaran Anda telah diverifikasi. Pesanan sedang diproses.'
                                            : 'Bukti pembayaran Anda sedang diverifikasi admin. Terima kasih.'}
                                    </p>
                                )}
                            </div>
                        </>
                    )}
                </div>

                {/* Ringkasan */}
                <div className="mt-8 border border-border-subtle p-6">
                    <p className="text-[12px] font-medium tracking-[0.18em] text-navy uppercase">
                        Ringkasan
                    </p>

                    <div className="mt-4 space-y-2 text-sm">
                        {order.items.map((item, index) => (
                            <div
                                key={index}
                                className="flex justify-between gap-3"
                            >
                                <span className="text-text-muted">
                                    {item.product_name} × {item.qty}
                                </span>
                                <span className="text-text-primary">
                                    {formatRupiah(item.line_total)}
                                </span>
                            </div>
                        ))}
                    </div>

                    <div className="mt-4 space-y-2 border-t border-border-subtle pt-4 text-sm">
                        <div className="flex justify-between">
                            <span className="text-text-muted">Subtotal</span>
                            <span className="text-text-primary">
                                {formatRupiah(order.subtotal)}
                            </span>
                        </div>
                        {order.member_discount > 0 && (
                            <div className="flex justify-between">
                                <span className="text-text-muted">
                                    Diskon Member
                                </span>
                                <span className="text-navy">
                                    − {formatRupiah(order.member_discount)}
                                </span>
                            </div>
                        )}
                        {order.voucher_discount > 0 && (
                            <div className="flex justify-between">
                                <span className="text-text-muted">
                                    Voucher {order.voucher_code}
                                </span>
                                <span className="text-navy">
                                    − {formatRupiah(order.voucher_discount)}
                                </span>
                            </div>
                        )}
                        <div className="flex justify-between">
                            <span className="text-text-muted">
                                Ongkos Kirim
                            </span>
                            <span className="text-text-primary">
                                {order.is_first_order_free_shipping
                                    ? 'Gratis'
                                    : formatRupiah(order.shipping_cost)}
                            </span>
                        </div>
                    </div>

                    <div className="mt-4 flex justify-between border-t border-border-subtle pt-4">
                        <span className="text-[12px] font-medium tracking-[0.14em] text-navy uppercase">
                            Total
                        </span>
                        <PriceTag price={order.total} className="text-base" />
                    </div>
                </div>

                <div className="mt-8 text-center">
                    <StoreButtonLink href={shop()} variant="outline">
                        Lanjut Belanja
                    </StoreButtonLink>
                </div>
            </section>
        </>
    );
}
