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
            return 'border-[#133A2E]/20 bg-[#133A2E] text-white';
        case 'shopee':
            return 'border-[#C85A32]/25 bg-[#FFF4EE] text-[#A8421E]';
        case 'tiktok':
            return 'border-[#272E2A]/20 bg-[#1F2522] text-white';
        default:
            return 'border-border-subtle bg-surface-muted text-text-muted';
    }
}

export function channelColorHex(code: string | null | undefined): string {
    switch (code) {
        case 'web_junso':
            return '#133A2E';
        case 'shopee':
            return '#C85A32';
        case 'tiktok':
            return '#4B5550';
        default:
            return '#9CA39F';
    }
}

export function statusBadgeClass(status: string): string {
    switch (status) {
        case 'completed':
        case 'success':
            return 'border-emerald-200 bg-emerald-50 text-emerald-800';
        case 'shipped':
            return 'border-sky-200 bg-sky-50 text-sky-800';
        case 'ready_to_ship':
        case 'processing':
            return 'border-amber-200 bg-amber-50 text-amber-800';
        case 'cancelled':
        case 'failed':
            return 'border-red-200 bg-red-50 text-red-700';
        default:
            return 'border-border-subtle bg-surface-muted text-text-muted';
    }
}

export function rfmBadgeClass(segment: string): string {
    switch (segment) {
        case 'champions':
            return 'border-[#133A2E] bg-[#133A2E] text-white';
        case 'loyal_vip':
            return 'border-emerald-200 bg-emerald-50 text-emerald-900';
        case 'potential_loyalist':
            return 'border-teal-200 bg-teal-50 text-teal-800';
        case 'at_risk':
            return 'border-amber-200 bg-amber-50 text-amber-800';
        case 'hibernating':
            return 'border-red-200 bg-red-50 text-red-700';
        default:
            return 'border-border-subtle bg-surface-muted text-text-muted';
    }
}
