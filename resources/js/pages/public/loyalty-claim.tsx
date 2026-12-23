import { Head } from "@inertiajs/react";
import { Check, CheckCircle2, Copy, Gift, ShieldCheck } from "lucide-react";
import { useState } from "react";
import { csrfHeaders } from "@/lib/instant-chat";

type ClaimResult = {
    claim_code: string;
    order_number: string;
    points_awarded: number;
    voucher_code: string;
    total_points_balance: number;
};

export default function PublicLoyaltyClaimPage() {
    const [orderNumber, setOrderNumber] = useState("");
    const [phone, setPhone] = useState("");
    const [buyerName, setBuyerName] = useState("");
    const [email, setEmail] = useState("");
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [result, setResult] = useState<ClaimResult | null>(null);
    const [message, setMessage] = useState<string | null>(null);
    const [copied, setCopied] = useState(false);

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        if (submitting) return;
        setSubmitting(true);
        setError(null);
        try {
            const res = await fetch("/klaim-poin", {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    ...csrfHeaders(),
                },
                body: JSON.stringify({
                    order_number: orderNumber.trim(),
                    phone: phone.trim(),
                    buyer_name: buyerName.trim() || null,
                    email: email.trim() || null,
                }),
            });
            const data = await res.json();
            if (res.ok && data.ok && data.claim) {
                setResult(data.claim as ClaimResult);
                setMessage(String(data.message || "Klaim berhasil."));
            } else {
                const validationMsg = data.errors
                    ? String(Object.values(data.errors).flat()[0] ?? "")
                    : "";
                setError(
                    validationMsg ||
                        String(data.message || "Gagal memverifikasi klaim."),
                );
            }
        } catch {
            setError("Gagal terhubung ke server. Silakan coba lagi.");
        } finally {
            setSubmitting(false);
        }
    };

    const copyVoucher = async () => {
        if (!result) return;
        try {
            await navigator.clipboard.writeText(result.voucher_code);
            setCopied(true);
            window.setTimeout(() => setCopied(false), 1800);
        } catch {
            // abaikan
        }
    };

    return (
        <div className="min-h-dvh bg-surface-muted px-4 py-8 text-text-primary sm:py-12">
            <Head title="Klaim Poin Skin Club — JUNSO Official" />

            <div className="mx-auto max-w-md">
                <div className="mb-6 text-center">
                    <div className="mx-auto flex h-11 w-11 items-center justify-center rounded-[10px] bg-navy text-white">
                        <Gift className="h-5 w-5" />
                    </div>
                    <h1 className="mt-4 text-[22px] leading-tight font-semibold tracking-[-0.02em] text-text-primary">
                        Klaim Poin Skin Club JUNSO
                    </h1>
                    <p className="mt-1.5 text-[13px] leading-relaxed text-text-muted">
                        Masukkan nomor pesanan Shopee, TikTok Shop, atau website
                        junso.id untuk mendapatkan poin member dan kode voucher
                        belanja berikutnya.
                    </p>
                </div>

                {result ? (
                    <div className="rounded-[10px] border border-emerald-200 bg-surface p-6">
                        <div className="flex items-center gap-2 text-success">
                            <CheckCircle2 className="h-5 w-5" />
                            <h2 className="text-[15px] font-semibold">
                                Klaim Berhasil Terverifikasi
                            </h2>
                        </div>
                        <p className="mt-2 text-[13px] leading-relaxed text-text-secondary">
                            {message}
                        </p>

                        <div className="mt-4 divide-y divide-border-subtle rounded-lg border border-border-subtle bg-surface-muted/50 px-4 text-[13px]">
                            <div className="flex items-center justify-between py-2.5">
                                <span className="text-text-muted">
                                    Kode Klaim
                                </span>
                                <span className="font-mono font-semibold text-text-primary">
                                    {result.claim_code}
                                </span>
                            </div>
                            <div className="flex items-center justify-between py-2.5">
                                <span className="text-text-muted">
                                    Poin Didapat
                                </span>
                                <span className="font-semibold text-success tabular-nums">
                                    +{result.points_awarded} Poin
                                </span>
                            </div>
                            <div className="flex items-center justify-between py-2.5">
                                <span className="text-text-muted">
                                    Total Saldo Poin
                                </span>
                                <span className="font-semibold text-text-primary tabular-nums">
                                    {result.total_points_balance} Poin
                                </span>
                            </div>
                        </div>

                        <div className="mt-4 rounded-lg border border-dashed border-navy/35 bg-surface-muted/50 p-4 text-center">
                            <p className="text-[12px] font-medium text-text-muted">
                                Kode Voucher Repeat Order junso.id
                            </p>
                            <p className="mt-1 font-mono text-[20px] font-semibold tracking-wider text-navy tabular-nums">
                                {result.voucher_code}
                            </p>
                            <button
                                type="button"
                                onClick={() => void copyVoucher()}
                                className="mt-3 inline-flex h-10 items-center gap-1.5 rounded-lg bg-navy px-4 text-[13px] font-medium text-white transition-colors duration-150 hover:bg-navy-hover"
                            >
                                {copied ? (
                                    <Check className="h-4 w-4" />
                                ) : (
                                    <Copy className="h-4 w-4" />
                                )}
                                {copied
                                    ? "Kode Voucher Tersalin"
                                    : "Salin Kode Voucher"}
                            </button>
                        </div>
                    </div>
                ) : (
                    <form
                        onSubmit={handleSubmit}
                        className="space-y-4 rounded-[10px] border border-border-subtle bg-surface p-6"
                    >
                        {error && (
                            <div className="rounded-lg border border-rose-200 bg-rose-50 px-3.5 py-2.5 text-[13px] text-danger">
                                {error}
                            </div>
                        )}

                        <div>
                            <label className="mb-1.5 block text-[13px] font-medium text-text-primary">
                                Nomor Pesanan *
                            </label>
                            <input
                                type="text"
                                required
                                value={orderNumber}
                                onChange={(e) => setOrderNumber(e.target.value)}
                                placeholder="Contoh: 261223ABCXYZ atau 5789123456"
                                className="h-11 w-full rounded-lg border border-border-subtle bg-surface px-3.5 text-[14px] text-text-primary outline-none transition-colors duration-150 focus:border-navy focus:ring-2 focus:ring-navy/10 sm:h-10"
                            />
                        </div>

                        <div>
                            <label className="mb-1.5 block text-[13px] font-medium text-text-primary">
                                Nomor WhatsApp Aktif *
                            </label>
                            <input
                                type="tel"
                                required
                                value={phone}
                                onChange={(e) => setPhone(e.target.value)}
                                placeholder="Contoh: 081234567890"
                                className="h-11 w-full rounded-lg border border-border-subtle bg-surface px-3.5 text-[14px] text-text-primary outline-none transition-colors duration-150 focus:border-navy focus:ring-2 focus:ring-navy/10 sm:h-10"
                            />
                        </div>

                        <div>
                            <label className="mb-1.5 block text-[13px] font-medium text-text-primary">
                                Nama Lengkap
                            </label>
                            <input
                                type="text"
                                value={buyerName}
                                onChange={(e) => setBuyerName(e.target.value)}
                                placeholder="Nama Anda"
                                className="h-11 w-full rounded-lg border border-border-subtle bg-surface px-3.5 text-[14px] text-text-primary outline-none transition-colors duration-150 focus:border-navy focus:ring-2 focus:ring-navy/10 sm:h-10"
                            />
                        </div>

                        <div>
                            <label className="mb-1.5 block text-[13px] font-medium text-text-primary">
                                Email (opsional)
                            </label>
                            <input
                                type="email"
                                value={email}
                                onChange={(e) => setEmail(e.target.value)}
                                placeholder="email@contoh.com"
                                className="h-11 w-full rounded-lg border border-border-subtle bg-surface px-3.5 text-[14px] text-text-primary outline-none transition-colors duration-150 focus:border-navy focus:ring-2 focus:ring-navy/10 sm:h-10"
                            />
                        </div>

                        <button
                            type="submit"
                            disabled={submitting}
                            className="inline-flex h-11 w-full items-center justify-center rounded-lg bg-navy px-4 text-[14px] font-medium text-white transition-colors duration-150 hover:bg-navy-hover disabled:opacity-60 sm:h-10"
                        >
                            {submitting
                                ? "Memverifikasi Pesanan..."
                                : "Klaim Poin dan Voucher"}
                        </button>

                        <p className="flex items-center justify-center gap-1.5 text-[12px] text-text-muted">
                            <ShieldCheck className="h-3.5 w-3.5 text-success" />
                            1 pesanan berlaku untuk 1 kali klaim resmi JUNSO.
                        </p>
                    </form>
                )}
            </div>
        </div>
    );
}
