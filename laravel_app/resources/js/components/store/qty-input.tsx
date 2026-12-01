import { Minus, Plus } from 'lucide-react';

/**
 * Pemilih jumlah (− 1 +). Qty minimum 1, dibatasi stok (business-rules §2).
 */
export default function QtyInput({
    value,
    onChange,
    min = 1,
    max,
    size = 'md',
}: {
    value: number;
    onChange: (value: number) => void;
    min?: number;
    max?: number;
    /** "sm" untuk baris item di drawer/halaman cart */
    size?: 'sm' | 'md';
}) {
    const clamp = (next: number) =>
        Math.min(max ?? Number.MAX_SAFE_INTEGER, Math.max(min, next));

    const buttonWidth = size === 'sm' ? 'w-8' : 'w-12';
    const valueWidth = size === 'sm' ? 'w-10 text-xs' : 'w-14 text-sm';
    const height = size === 'sm' ? 'h-8' : '';

    return (
        <div className={`flex items-stretch border border-navy ${height}`}>
            <button
                type="button"
                aria-label="Kurangi jumlah"
                disabled={value <= min}
                onClick={() => onChange(clamp(value - 1))}
                className={`flex ${buttonWidth} items-center justify-center text-navy transition-colors hover:bg-surface-muted disabled:opacity-40`}
            >
                <Minus className="size-4" />
            </button>
            <span
                className={`flex ${valueWidth} items-center justify-center border-x border-navy font-medium`}
            >
                {value}
            </span>
            <button
                type="button"
                aria-label="Tambah jumlah"
                disabled={max !== undefined && value >= max}
                onClick={() => onChange(clamp(value + 1))}
                className={`flex ${buttonWidth} items-center justify-center text-navy transition-colors hover:bg-surface-muted disabled:opacity-40`}
            >
                <Plus className="size-4" />
            </button>
        </div>
    );
}
