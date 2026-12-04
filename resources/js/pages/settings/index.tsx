import { Head, useForm, usePage } from '@inertiajs/react';
import { Eye, EyeOff } from 'lucide-react';
import { useState } from 'react';
import { PageHeader, SectionCard } from '@/components/ui';
import { formatDateTime } from '@/lib/format';
import type { SharedProps } from '@/types';

type SettingsProps = SharedProps & {
    settings: {
        junso_web_base_url: string;
        junso_bridge_secret: string;
        shopee_partner_id: string;
        shopee_partner_key: string;
        shopee_env: 'sandbox' | 'production';
        tiktok_app_key: string;
        tiktok_app_secret: string;
        tiktok_env: 'sandbox' | 'production';
        tiktok_service_id: string;
        ai_provider: 'local' | 'gemini' | 'openai';
        ai_api_key: string;
        ai_model: string;
        auto_sync_stock: boolean;
    };
    secretsSet?: Partial<Record<SecretKey, boolean>>;
    webOverview?: {
        source_url: string;
        is_production_domain: boolean;
        last_synced_at: string | null;
        products: number;
        web_stock_total: number;
        orders_total: number;
        customers_count: number;
    };
    webhookUrls: {
        junso: string;
        shopee: string;
        tiktok: string;
    };
};

type SecretKey =
    | 'junso_bridge_secret'
    | 'shopee_partner_key'
    | 'tiktok_app_secret'
    | 'ai_api_key';

export default function SettingsIndex() {
    const { settings, webhookUrls, webOverview, secretsSet = {} } =
        usePage<SettingsProps>().props;
    const form = useForm({
        ...settings,
        tiktok_service_id: settings.tiktok_service_id ?? '',
        clear_secrets: [] as SecretKey[],
    });

    const secretProps = (key: SecretKey) => ({
        value: form.data[key],
        onChange: (v: string) => form.setData(key, v),
        error: form.errors[key],
        isSet: !!secretsSet[key],
        cleared: form.data.clear_secrets.includes(key),
        onToggleClear: () =>
            form.setData(
                'clear_secrets',
                form.data.clear_secrets.includes(key)
                    ? form.data.clear_secrets.filter((k) => k !== key)
                    : [...form.data.clear_secrets, key],
            ),
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.put('/settings');
    };

    return (
        <>
            <Head title="Pengaturan API" />

            <div className="space-y-3.5">
                <PageHeader title="Pengaturan API" />

                <form onSubmit={submit} className="space-y-3.5">
                    <SectionCard title="Website junso.id">
                        <div className="grid gap-4 md:grid-cols-2">
                            <Field
                                label="Alamat Website junso.id"
                                value={form.data.junso_web_base_url}
                                onChange={(v) =>
                                    form.setData('junso_web_base_url', v)
                                }
                                placeholder="https://junso.id"
                                error={form.errors.junso_web_base_url}
                            />
                            <SecretInput
                                label="Kunci Rahasia Website (Bridge Secret)"
                                {...secretProps('junso_bridge_secret')}
                            />
                        </div>
                        <p className="mt-3 rounded-xl border border-border-subtle bg-surface-muted px-3.5 py-2.5 text-xs text-text-muted">
                            Alamat Webhook Website → CRM:{' '}
                            <span className="break-all font-mono text-navy">
                                {webhookUrls.junso}
                            </span>
                        </p>
                        {webOverview && (
                            <div className="mt-2.5 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-indigo-200 bg-indigo-50/50 px-3.5 py-2.5 text-xs">
                                <span className="font-semibold text-text-primary">
                                    Bridge aktif di{' '}
                                    <span className="font-mono text-navy">
                                        {webOverview.source_url}
                                    </span>{' '}
                                    ({webOverview.products} produk ·{' '}
                                    {webOverview.web_stock_total} stok web ·{' '}
                                    {webOverview.orders_total} order ·{' '}
                                    {webOverview.customers_count} pelanggan)
                                </span>
                                <span className="text-[11px] text-text-muted">
                                    Sinkron:{' '}
                                    {formatDateTime(webOverview.last_synced_at)}
                                </span>
                            </div>
                        )}
                    </SectionCard>

                    <div className="grid gap-3.5 lg:grid-cols-2">
                        <SectionCard title="Koneksi Toko Shopee">
                            <div className="space-y-3">
                                <div>
                                    <label className="mb-1 block text-xs font-semibold text-text-primary">
                                        Mode Operasi
                                    </label>
                                    <select
                                        value={form.data.shopee_env}
                                        onChange={(e) =>
                                            form.setData(
                                                'shopee_env',
                                                e.target.value as
                                                    | 'sandbox'
                                                    | 'production',
                                            )
                                        }
                                        className="w-full rounded-xl border border-border-subtle bg-surface px-3 py-2 text-xs outline-none focus:border-navy"
                                    >
                                        <option value="sandbox">
                                            Mode Simulasi (Uji Coba Aman)
                                        </option>
                                        <option value="production">
                                            Toko Asli (Production)
                                        </option>
                                    </select>
                                </div>
                                <Field
                                    label="Partner ID Shopee"
                                    value={form.data.shopee_partner_id}
                                    onChange={(v) =>
                                        form.setData('shopee_partner_id', v)
                                    }
                                />
                                <SecretInput
                                    label="Partner Key Shopee"
                                    {...secretProps('shopee_partner_key')}
                                />
                                <p className="rounded-xl bg-surface-muted px-3 py-2 text-[11px] text-text-muted">
                                    Alamat Webhook Shopee:{' '}
                                    <span className="break-all font-mono text-navy">
                                        {webhookUrls.shopee}
                                    </span>
                                </p>
                            </div>
                        </SectionCard>

                        <SectionCard title="Koneksi Toko TikTok Shop">
                            <div className="space-y-3">
                                <div>
                                    <label className="mb-1 block text-xs font-semibold text-text-primary">
                                        Mode Operasi
                                    </label>
                                    <select
                                        value={form.data.tiktok_env}
                                        onChange={(e) =>
                                            form.setData(
                                                'tiktok_env',
                                                e.target.value as
                                                    | 'sandbox'
                                                    | 'production',
                                            )
                                        }
                                        className="w-full rounded-xl border border-border-subtle bg-surface px-3 py-2 text-xs outline-none focus:border-navy"
                                    >
                                        <option value="sandbox">
                                            Mode Simulasi (Uji Coba Aman)
                                        </option>
                                        <option value="production">
                                            Toko Asli (Production)
                                        </option>
                                    </select>
                                </div>
                                <Field
                                    label="App Key TikTok"
                                    value={form.data.tiktok_app_key}
                                    onChange={(v) =>
                                        form.setData('tiktok_app_key', v)
                                    }
                                />
                                <SecretInput
                                    label="App Secret TikTok"
                                    {...secretProps('tiktok_app_secret')}
                                />
                                <Field
                                    label="Service ID TikTok (Partner Center)"
                                    value={form.data.tiktok_service_id}
                                    onChange={(v) =>
                                        form.setData('tiktok_service_id', v)
                                    }
                                    placeholder="Dipakai untuk tombol Sambungkan Akun"
                                    error={form.errors.tiktok_service_id}
                                />
                                <p className="rounded-xl bg-surface-muted px-3 py-2 text-[11px] text-text-muted">
                                    Alamat Webhook TikTok:{' '}
                                    <span className="break-all font-mono text-navy">
                                        {webhookUrls.tiktok}
                                    </span>
                                </p>
                            </div>
                        </SectionCard>
                    </div>

                    <SectionCard title="Pengaturan Sinkronisasi">
                        <div className="grid gap-4 md:grid-cols-3">
                            <div>
                                <label className="mb-1 block text-xs font-semibold text-text-primary">
                                    Layanan Ringkasan
                                </label>
                                <select
                                    value={form.data.ai_provider}
                                    onChange={(e) =>
                                        form.setData(
                                            'ai_provider',
                                            e.target.value as
                                                | 'local'
                                                | 'gemini'
                                                | 'openai',
                                        )
                                    }
                                    className="w-full rounded-xl border border-border-subtle bg-surface px-3 py-2 text-xs outline-none focus:border-navy"
                                >
                                    <option value="local">
                                        Perhitungan Lokal (Tanpa API Key)
                                    </option>
                                    <option value="gemini">
                                        Google Gemini API
                                    </option>
                                    <option value="openai">OpenAI API</option>
                                </select>
                            </div>
                            <Field
                                label="Nama Model (Opsional)"
                                value={form.data.ai_model}
                                onChange={(v) => form.setData('ai_model', v)}
                                placeholder="gemini-2.5-flash"
                            />
                            <SecretInput
                                label="Kunci API (jika pakai Gemini/OpenAI)"
                                {...secretProps('ai_api_key')}
                            />
                        </div>

                        <label className="mt-4 flex items-center gap-2 rounded-xl border border-border-subtle bg-surface-muted/50 px-3.5 py-2.5 text-xs">
                            <input
                                type="checkbox"
                                checked={form.data.auto_sync_stock}
                                onChange={(e) =>
                                    form.setData(
                                        'auto_sync_stock',
                                        e.target.checked,
                                    )
                                }
                                className="accent-navy"
                            />
                            Perbarui stok ke semua toko secara otomatis setiap
                            kali ada pesanan baru atau perubahan stok gudang
                        </label>
                    </SectionCard>

                    <button
                        type="submit"
                        disabled={form.processing}
                        className="rounded-xl bg-navy px-6 py-2.5 text-xs font-bold text-white hover:bg-navy-hover disabled:opacity-60"
                    >
                        {form.processing
                            ? 'Sedang menyimpan...'
                            : 'Simpan Pengaturan'}
                    </button>
                </form>
            </div>
        </>
    );
}

function Field({
    label,
    value,
    onChange,
    placeholder,
    error,
}: {
    label: string;
    value: string;
    onChange: (value: string) => void;
    placeholder?: string;
    error?: string;
}) {
    return (
        <div>
            <label className="mb-1 block text-xs font-semibold text-text-primary">
                {label}
            </label>
            <input
                value={value}
                onChange={(e) => onChange(e.target.value)}
                placeholder={placeholder}
                className="w-full rounded-xl border border-border-subtle px-3.5 py-2 text-xs outline-none focus:border-navy"
            />
            {error && <p className="mt-1 text-xs text-danger">{error}</p>}
        </div>
    );
}

function SecretInput({
    label,
    value,
    onChange,
    error,
    isSet = false,
    cleared = false,
    onToggleClear,
}: {
    label: string;
    value: string;
    onChange: (value: string) => void;
    error?: string;
    isSet?: boolean;
    cleared?: boolean;
    onToggleClear?: () => void;
}) {
    const [visible, setVisible] = useState(false);
    const placeholder = cleared
        ? 'Akan dihapus saat disimpan'
        : isSet
          ? 'Tersimpan. Kosongkan bila tidak diubah'
          : 'Belum diisi';

    return (
        <div>
            <label className="mb-1 block text-xs font-semibold text-text-primary">
                {label}
            </label>
            <div className="relative">
                <input
                    type={visible ? 'text' : 'password'}
                    value={value}
                    disabled={cleared}
                    autoComplete="new-password"
                    placeholder={placeholder}
                    onChange={(e) => onChange(e.target.value)}
                    className="w-full rounded-xl border border-border-subtle py-2 pr-9 pl-3.5 text-xs outline-none focus:border-navy disabled:bg-surface-muted"
                />
                <button
                    type="button"
                    onClick={() => setVisible((v) => !v)}
                    className="absolute top-2 right-2.5 text-text-muted hover:text-navy"
                    aria-label="Tampilkan atau sembunyikan kunci"
                >
                    {visible ? (
                        <EyeOff className="h-4 w-4" />
                    ) : (
                        <Eye className="h-4 w-4" />
                    )}
                </button>
            </div>
            {isSet && onToggleClear && (
                <label className="mt-1 flex items-center gap-1.5 text-[11px] text-text-muted">
                    <input
                        type="checkbox"
                        checked={cleared}
                        onChange={onToggleClear}
                        className="accent-navy"
                    />
                    Hapus kunci yang tersimpan
                </label>
            )}
            {error && <p className="mt-1 text-xs text-danger">{error}</p>}
        </div>
    );
}
