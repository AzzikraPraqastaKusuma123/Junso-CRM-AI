export function formatRupiah(value: number | null | undefined): string {
    return 'Rp ' + Number(value ?? 0).toLocaleString('id-ID');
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

export function channelBadgeClass(code: string | null | undefined): string {
    switch (code) {
        case 'web_junso':
            return 'border-navy/20 bg-navy text-white';
        case 'shopee':
            return 'border-orange-200 bg-orange-50 text-orange-800';
        case 'tiktok':
            return 'border-zinc-300 bg-zinc-900 text-white';
        default:
            return 'border-border-subtle bg-surface-muted text-text-muted';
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
            return 'border-navy bg-navy text-white';
        case 'loyal_vip':
            return 'border-indigo-200 bg-indigo-50 text-indigo-900';
        case 'potential_loyalist':
            return 'border-emerald-200 bg-emerald-50 text-emerald-800';
        case 'at_risk':
            return 'border-amber-200 bg-amber-50 text-amber-800';
        case 'hibernating':
            return 'border-red-200 bg-red-50 text-red-700';
        default:
            return 'border-border-subtle bg-surface-muted text-text-muted';
    }
}
