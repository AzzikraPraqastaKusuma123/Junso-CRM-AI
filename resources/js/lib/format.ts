export function formatRupiah(value: number | null | undefined): string {
    const n = Number(value ?? 0);
    if (!Number.isFinite(n)) {
        return 'Rp 0';
    }

    return 'Rp ' + n.toLocaleString('id-ID');
}

export function formatRupiahCompact(value: number | null | undefined): string {
    const raw = Number(value ?? 0);
    const n = Number.isFinite(raw) ? raw : 0;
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

    const d = new Date(value);
    if (Number.isNaN(d.getTime())) {
        return '—';
    }

    return d.toLocaleString('id-ID', {
        timeZone: 'Asia/Jakarta',
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}

export function humanAuditEvent(event: string): { label: string; tone: string } {
    switch (event.toLowerCase()) {
        case 'login_success':
            return {
                label: 'Berhasil Masuk',
                tone: 'border-emerald-200 bg-emerald-50 text-emerald-800',
            };
        case 'captcha_failed':
            return {
                label: 'Salah CAPTCHA',
                tone: 'border-amber-200 bg-amber-50 text-amber-800',
            };
        case 'locked_out':
            return {
                label: 'Terkunci Sementara',
                tone: 'border-rose-200 bg-rose-50 text-rose-700',
            };
        case 'login_failed':
            return {
                label: 'Sandi Salah',
                tone: 'border-rose-200 bg-rose-50 text-rose-700',
            };
        case 'inactive_blocked':
            return {
                label: 'Akun Nonaktif',
                tone: 'border-rose-200 bg-rose-50 text-rose-700',
            };
        case 'not_app_blocked':
            return {
                label: 'Ditolak di Aplikasi HP',
                tone: 'border-amber-200 bg-amber-50 text-amber-800',
            };
        case 'password_changed':
            return {
                label: 'Ganti Sandi',
                tone: 'border-indigo-200 bg-indigo-50 text-navy',
            };
        case 'logout':
            return {
                label: 'Keluar',
                tone: 'border-border-subtle bg-surface-muted text-text-secondary',
            };
        default:
            return {
                label: event.replace(/_/g, ' '),
                tone: 'border-border-subtle bg-surface-muted text-text-primary',
            };
    }
}

export function formatGrowth(value: number | null | undefined): string {
    if (value === null || value === undefined) {
        return '—';
    }

    const n = Number(value);
    if (!Number.isFinite(n)) {
        return '—';
    }

    const prefix = n > 0 ? '+' : '';
    return `${prefix}${n.toLocaleString('id-ID', { maximumFractionDigits: 1 })}%`;
}

export function channelBadgeClass(code: string | null | undefined): string {
    switch (code) {
        case 'web_junso':
            return 'border-navy/20 bg-indigo-50 text-navy';
        case 'shopee':
            return 'border-orange-200 bg-orange-50 text-orange-800';
        case 'tiktok':
            return 'border-teal-200 bg-teal-50 text-teal-800';
        case 'offline_event':
            return 'border-slate-200 bg-slate-100 text-slate-700';
        default:
            return 'border-border-subtle bg-surface-muted text-text-muted';
    }
}

export function channelColorHex(code: string | null | undefined): string {
    switch (code) {
        case 'web_junso':
            return '#09103A';
        case 'shopee':
            return '#EE4D2D';
        case 'tiktok':
            return '#0E9F9A';
        case 'offline_event':
            return '#64748B';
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
            return 'border-[#2C3B7E]/25 bg-[#2C3B7E] text-white';
        case 'loyal_vip':
            return 'border-indigo-200 bg-indigo-50 text-indigo-800';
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
