import { Head, useForm, usePage } from '@inertiajs/react';
import { Eye, EyeOff } from 'lucide-react';
import { useState } from 'react';
import { PageHeader, SectionCard } from '@/components/ui';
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
        ai_provider: 'local' | 'gemini' | 'openai';
        ai_api_key: string;
        ai_model: string;
        auto_sync_stock: boolean;
    };
    webhookUrls: {
        junso: string;
        shopee: string;
        tiktok: string;
    };
};

export default function SettingsIndex() {
    const { settings, webhookUrls } = usePage<SettingsProps>().props;
    const form = useForm({ ...settings });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.put('/settings');
    };

    return (
        <>
            <Head title="Pengaturan API & Toko" />

            <div className="space-y-5">
                <PageHeader
                    context="Pengaturan Sistem"
                    title="Kunci API, Sambungan Toko & Otomatisasi"
                    description="Isi kredensial sambungan toko Anda di sini. Jika belum siap ke toko asli, biarkan mode Simulasi agar aman saat belajar."
                />

                <form onSubmit={submit} className="space-y-5">
                    <SectionCard
                        title="Sambungan Website junso.id"
                        subtitle="Alamat website utama serta kunci rahasia untuk menyamakan data pesanan dan stok secara otomatis"
                    >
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
                                value={form.data.junso_bridge_secret}
                                onChange={(v) =>
                                    form.setData('junso_bridge_secret', v)
                                }
                                error={form.errors.junso_bridge_secret}
                            />
                        </div>
                        <p className="mt-3 rounded-xl border border-border-subtle bg-surface-muted px-3.5 py-2.5 text-xs text-text-muted">
                            Alamat Webhook Website → CRM:{' '}
                            <span className="font-mono text-navy">
                                {webhookUrls.junso}
                            </span>
                        </p>
                    </SectionCard>

                    <div className="grid gap-5 lg:grid-cols-2">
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
                                    value={form.data.shopee_partner_key}
                                    onChange={(v) =>
                                        form.setData('shopee_partner_key', v)
                                    }
                                />
                                <p className="rounded-xl bg-surface-muted px-3 py-2 text-[11px] text-text-muted">
                                    Alamat Webhook Shopee:{' '}
                                    <span className="font-mono text-navy">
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
                                    value={form.data.tiktok_app_secret}
                                    onChange={(v) =>
                                        form.setData('tiktok_app_secret', v)
                                    }
                                />
                                <p className="rounded-xl bg-surface-muted px-3 py-2 text-[11px] text-text-muted">
                                    Alamat Webhook TikTok:{' '}
                                    <span className="font-mono text-navy">
                                        {webhookUrls.tiktok}
                                    </span>
                                </p>
                            </div>
                        </SectionCard>
                    </div>

                    <SectionCard
                        title="Ringkasan Otomatis & Update Stok"
                        subtitle="Pilih mesin penyusun ringkasan bisnis serta aktifkan sinkronisasi stok otomatis"
                    >
                        <div className="grid gap-4 md:grid-cols-3">
                            <div>
                                <label className="mb-1 block text-xs font-semibold text-text-primary">
                                    Sumber Ringkasan &amp; Saran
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
                                value={form.data.ai_api_key}
                                onChange={(v) => form.setData('ai_api_key', v)}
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
}: {
    label: string;
    value: string;
    onChange: (value: string) => void;
    error?: string;
}) {
    const [visible, setVisible] = useState(false);

    return (
        <div>
            <label className="mb-1 block text-xs font-semibold text-text-primary">
                {label}
            </label>
            <div className="relative">
                <input
                    type={visible ? 'text' : 'password'}
                    value={value}
                    onChange={(e) => onChange(e.target.value)}
                    className="w-full rounded-xl border border-border-subtle py-2 pr-9 pl-3.5 text-xs outline-none focus:border-navy"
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
            {error && <p className="mt-1 text-xs text-danger">{error}</p>}
        </div>
    );
}
