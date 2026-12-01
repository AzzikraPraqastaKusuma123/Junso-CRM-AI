export function formatRupiah(value: number | null | undefined): string {
    return 'Rp ' + Number(value ?? 0).toLocaleString('id-ID');
}

export function formatRupiahCompact(value: number | null | undefined): string {
    const n = Number(value ?? 0);
    const abs = Math.abs(n);
    const sign = n < 0 ? '-' : '';

    if (abs >= 1_000_000_000) {
        return `${sign}Rp ${(abs / 1_000_000_000).toLocaleString('id-ID', { maximumFractionDigits: 1 })} M`;
    }
    if (abs >= 1_000_000) {
        return `${sign}Rp ${(abs / 1_000_000).toLocaleString('id-ID', { maximumFractionDigits: 1 })} jt`;
    }
    if (abs >= 1_000) {
        return `${sign}Rp ${Math.round(abs / 1_000).toLocaleString('id-ID')} rb`;
    }

    return `${sign}Rp ${abs.toLocaleString('id-ID')}`;
}

export function formatDateTime(value: string | null | undefined): string {
    if (!value) {
        return '—';
    }

    return new Date(value).toLocaleString('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}

export function formatGrowth(value: number | null | undefined): string {
    if (value === null || value === undefined) {
        return '—';
    }

    const prefix = value > 0 ? '+' : '';
    return `${prefix}${value.toLocaleString('id-ID', { maximumFractionDigits: 1 })}%`;
}

export function channelBadgeClass(code: string | null | undefined): string {
    switch (code) {
        case 'web_junso':
            return 'border-[#5B4CE4]/20 bg-[#F0EEFF] text-[#493AD1]';
        case 'shopee':
            return 'border-[#EC4899]/25 bg-[#FDF2F8] text-[#BE185D]';
        case 'tiktok':
            return 'border-slate-200 bg-slate-100 text-slate-800';
        default:
            return 'border-border-subtle bg-surface-muted text-text-muted';
    }
}

export function channelColorHex(code: string | null | undefined): string {
    switch (code) {
        case 'web_junso':
            return '#5B4CE4';
        case 'shopee':
            return '#EC4899';
        case 'tiktok':
            return '#A3B82B';
        default:
            return '#94A3B8';
    }
}

export function statusBadgeClass(status: string): string {
    switch (status) {
        case 'completed':
        case 'success':
            return 'border-emerald-200 bg-emerald-50 text-emerald-700';
        case 'shipped':
            return 'border-indigo-200 bg-indigo-50 text-indigo-700';
        case 'ready_to_ship':
        case 'processing':
            return 'border-amber-200 bg-amber-50 text-amber-700';
        case 'cancelled':
        case 'failed':
            return 'border-rose-200 bg-rose-50 text-rose-700';
        default:
            return 'border-border-subtle bg-surface-muted text-text-muted';
    }
}

export function rfmBadgeClass(segment: string): string {
    switch (segment) {
        case 'champions':
            return 'border-[#5B4CE4]/25 bg-[#5B4CE4] text-white';
        case 'loyal_vip':
            return 'border-[#EC4899]/25 bg-[#FDF2F8] text-[#BE185D]';
        case 'potential_loyalist':
            return 'border-emerald-200 bg-emerald-50 text-emerald-700';
        case 'at_risk':
            return 'border-amber-200 bg-amber-50 text-amber-700';
        case 'hibernating':
            return 'border-rose-200 bg-rose-50 text-rose-700';
        default:
            return 'border-border-subtle bg-surface-muted text-text-muted';
    }
}
