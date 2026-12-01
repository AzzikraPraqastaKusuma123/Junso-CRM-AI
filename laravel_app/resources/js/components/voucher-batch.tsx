import InputError from '@/components/input-error';
import type { AdminVoucherBatch } from '@/types/admin';

export const voucherLabel =
    'mb-1.5 block text-[11px] font-medium tracking-[0.12em] text-text-muted uppercase';
export const voucherInput =
    'w-full rounded-none border border-border-subtle bg-surface px-3 py-2 text-sm text-text-primary outline-none focus:border-navy';

/** "2026-12-31" → "31 Des 2026"; null → "Tanpa batas". */
export function formatExpiry(date: string | null): string {
    if (date === null) {
        return 'Tanpa batas';
    }

    return new Date(`${date}T00:00:00`).toLocaleDateString('id-ID', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
    });
}

export function BatchStatusBadge({
    batch,
}: {
    batch: Pick<AdminVoucherBatch, 'is_active' | 'is_expired'>;
}) {
    const [tone, text] = !batch.is_active
        ? ['bg-neutral-200 text-neutral-600', 'Nonaktif']
        : batch.is_expired
          ? ['bg-red-100 text-red-700', 'Kedaluwarsa']
          : ['bg-green-100 text-green-800', 'Aktif'];

    return (
        <span
            className={`inline-block px-2 py-1 text-[10px] font-medium tracking-[0.08em] uppercase ${tone}`}
        >
            {text}
        </span>
    );
}

export type BatchFormData = {
    name: string;
    amount: number | '';
    min_purchase: number | '';
    expires_on: string;
    is_active: boolean;
};

/** Field aturan batch, dipakai bersama halaman buat & kelola batch. */
export function BatchFields({
    data,
    onChange,
    errors,
}: {
    data: BatchFormData;
    onChange: (patch: Partial<BatchFormData>) => void;
    errors: Partial<Record<keyof BatchFormData, string>>;
}) {
    const money = (value: string): number | '' =>
        value === '' ? '' : Math.max(0, Number(value.replace(/\D/g, '')));

    return (
        <div className="space-y-4">
            <div>
                <label className={voucherLabel}>Nama Batch</label>
                <input
                    value={data.name}
                    onChange={(e) => onChange({ name: e.target.value })}
                    className={voucherInput}
                    placeholder="mis. Partner 50rb"
                />
                <InputError message={errors.name} className="mt-1" />
            </div>

            <div className="grid gap-4 sm:grid-cols-2">
                <div>
                    <label className={voucherLabel}>Potongan (Rp)</label>
                    <input
                        inputMode="numeric"
                        value={data.amount}
                        onChange={(e) =>
                            onChange({ amount: money(e.target.value) })
                        }
                        className={voucherInput}
                        placeholder="50000"
                    />
                    <InputError message={errors.amount} className="mt-1" />
                </div>
                <div>
                    <label className={voucherLabel}>Minimal Belanja (Rp)</label>
                    <input
                        inputMode="numeric"
                        value={data.min_purchase}
                        onChange={(e) =>
                            onChange({ min_purchase: money(e.target.value) })
                        }
                        className={voucherInput}
                        placeholder="0"
                    />
                    <p className="mt-0.5 text-xs text-text-muted">
                        Dari subtotal produk, belum termasuk ongkir. Kosongkan
                        atau 0 bila tanpa minimal.
                    </p>
                    <InputError
                        message={errors.min_purchase}
                        className="mt-1"
                    />
                </div>
            </div>

            <div className="grid gap-4 sm:grid-cols-2">
                <div>
                    <label className={voucherLabel}>Berlaku Sampai</label>
                    <input
                        type="date"
                        value={data.expires_on}
                        onChange={(e) =>
                            onChange({ expires_on: e.target.value })
                        }
                        className={voucherInput}
                    />
                    <p className="mt-0.5 text-xs text-text-muted">
                        Berlaku sampai pukul 23.59 WIB di tanggal ini. Kosongkan
                        bila tanpa batas.
                    </p>
                    <InputError message={errors.expires_on} className="mt-1" />
                </div>
                <label className="flex items-center gap-2 self-center text-sm text-text-primary">
                    <input
                        type="checkbox"
                        checked={data.is_active}
                        onChange={(e) =>
                            onChange({ is_active: e.target.checked })
                        }
                        className="accent-navy"
                    />
                    Aktif (bisa dipakai saat checkout)
                </label>
            </div>
        </div>
    );
}
