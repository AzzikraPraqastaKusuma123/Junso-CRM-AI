const tone: Record<string, string> = {
    menunggu_pembayaran: 'bg-amber-100 text-amber-800',
    menunggu_verifikasi: 'bg-blue-100 text-blue-800',
    diproses: 'bg-indigo-100 text-indigo-800',
    dikirim: 'bg-cyan-100 text-cyan-800',
    selesai: 'bg-green-100 text-green-800',
    dibatalkan: 'bg-red-100 text-red-700',
};

export default function OrderStatusBadge({
    status,
    label,
}: {
    status: string;
    label: string;
}) {
    return (
        <span
            className={`inline-block px-2 py-1 text-[10px] font-medium tracking-[0.08em] uppercase ${
                tone[status] ?? 'bg-neutral-100 text-neutral-700'
            }`}
        >
            {label}
        </span>
    );
}
