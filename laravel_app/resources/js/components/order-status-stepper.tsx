/**
 * Stepper alur status pesanan (business-rules §4):
 * menunggu_pembayaran → menunggu_verifikasi → diproses → dikirim → selesai.
 * Pesanan dibatalkan tidak punya posisi di alur — ditampilkan sebagai panel
 * merah berisi alasan, menggantikan stepper.
 */

const STEPS: { value: string; label: string }[] = [
    { value: 'menunggu_pembayaran', label: 'Menunggu Pembayaran' },
    { value: 'menunggu_verifikasi', label: 'Verifikasi' },
    { value: 'diproses', label: 'Diproses' },
    { value: 'dikirim', label: 'Dikirim' },
    { value: 'selesai', label: 'Selesai' },
];

function CheckIcon() {
    return (
        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" aria-hidden="true">
            <path
                d="M5 13l4 4L19 7"
                stroke="currentColor"
                strokeWidth="3"
                strokeLinecap="round"
                strokeLinejoin="round"
            />
        </svg>
    );
}

export function OrderStatusStepper({
    status,
    cancelReason,
}: {
    status: string;
    cancelReason?: string | null;
}) {
    if (status === 'dibatalkan') {
        return (
            <div className="border border-red-200 bg-red-50 px-4 py-3">
                <p className="text-sm font-medium text-red-700">
                    Pesanan dibatalkan
                </p>
                {cancelReason && (
                    <p className="mt-0.5 text-sm text-red-600">
                        Alasan: {cancelReason}
                    </p>
                )}
            </div>
        );
    }

    const current = STEPS.findIndex((step) => step.value === status);

    return (
        <ol className="flex items-start">
            {STEPS.map((step, index) => {
                const done = index < current;
                const active = index === current;

                return (
                    <li
                        key={step.value}
                        className={`flex items-start ${index > 0 ? 'flex-1' : ''}`}
                    >
                        {index > 0 && (
                            <span
                                aria-hidden
                                className={`mx-2 mt-3 h-px flex-1 ${
                                    index <= current
                                        ? 'bg-navy'
                                        : 'bg-border-subtle'
                                }`}
                            />
                        )}
                        <span className="flex flex-col items-center gap-1.5">
                            <span
                                className={`flex h-6 w-6 items-center justify-center rounded-full border text-[11px] font-semibold ${
                                    done
                                        ? 'border-navy bg-navy text-white'
                                        : active
                                          ? 'border-navy bg-white text-navy'
                                          : 'border-border-subtle bg-white text-text-muted'
                                }`}
                            >
                                {done ? <CheckIcon /> : index + 1}
                            </span>
                            <span
                                className={`max-w-24 text-center text-[10px] leading-tight font-medium tracking-[0.08em] uppercase ${
                                    active
                                        ? 'text-navy'
                                        : done
                                          ? 'text-text-primary'
                                          : 'text-text-muted'
                                }`}
                            >
                                {step.label}
                            </span>
                        </span>
                    </li>
                );
            })}
        </ol>
    );
}
