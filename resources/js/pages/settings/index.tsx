import { Head, useForm, usePage } from '@inertiajs/react';
import { Eye, EyeOff } from 'lucide-react';
import { useState } from 'react';
import { SectionCard } from '@/components/ui';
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
            <Head title="Pengaturan Hub" />

            <div className="space-y-6">
                <div>
                    <p className="text-[11px] font-medium tracking-[0.2em] text-text-muted uppercase">
                        Kredensial & Otomatisasi
                    </p>
                    <h1 className="font-display text-3xl font-medium text-navy">
                        Pengaturan Hub Omnichannel & AI
                    </h1>
                </div>

                <form onSubmit={submit} className="space-y-6">
                    <SectionCard
                        title="Bridge Website junso.id"
                        subtitle="Menghubungkan Hub ke REST API /api/bridge/* milik website utama menggunakan HMAC-SHA256"
                    >
                        <div className="grid gap-4 md:grid-cols-2">
                            <Field
                                label="Base URL Website junso.id"
                                value={form.data.junso_web_base_url}
                                onChange={(v) =>
                                    form.setData('junso_web_base_url', v)
                                }
                                placeholder="https://junso.id"
                                error={form.errors.junso_web_base_url}
                            />
                            <SecretInput
                                label="Bridge Secret (cocok dengan CRM_BRIDGE_SECRET)"
                                value={form.data.junso_bridge_secret}
                                onChange={(v) =>
                                    form.setData('junso_bridge_secret', v)
                                }
                                error={form.errors.junso_bridge_secret}
                            />
                        </div>
                        <p className="mt-3 bg-surface-muted px-3 py-2 text-xs text-text-muted">
                            Endpoint Webhook Website → Hub:{' '}
                            <span className="font-mono text-navy">
                                {webhookUrls.junso}
                            </span>
                        </p>
                    </SectionCard>

                    <div className="grid gap-6 lg:grid-cols-2">
                        <SectionCard title="Shopee Open Platform v2">
                            <div className="space-y-3">
                                <div>
                                    <label className="mb-1 block text-[11px] font-medium tracking-[0.1em] text-text-muted uppercase">
                                        Environment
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
                                        className="w-full border border-border-subtle px-3 py-2 text-sm outline-none focus:border-navy"
                                    >
                                        <option value="sandbox">
                                            Sandbox / Simulasi
                                        </option>
                                        <option value="production">
                                            Production
                                        </option>
                                    </select>
                                </div>
                                <Field
                                    label="Partner ID"
                                    value={form.data.shopee_partner_id}
                                    onChange={(v) =>
                                        form.setData('shopee_partner_id', v)
                                    }
                                />
                                <SecretInput
                                    label="Partner Key"
                                    value={form.data.shopee_partner_key}
                                    onChange={(v) =>
                                        form.setData('shopee_partner_key', v)
                                    }
                                />
                                <p className="bg-surface-muted px-3 py-2 text-[11px] text-text-muted">
                                    Webhook URL:{' '}
                                    <span className="font-mono text-navy">
                                        {webhookUrls.shopee}
                                    </span>
                                </p>
                            </div>
                        </SectionCard>

                        <SectionCard title="TikTok Shop Partner API v2">
                            <div className="space-y-3">
                                <div>
                                    <label className="mb-1 block text-[11px] font-medium tracking-[0.1em] text-text-muted uppercase">
                                        Environment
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
                                        className="w-full border border-border-subtle px-3 py-2 text-sm outline-none focus:border-navy"
                                    >
                                        <option value="sandbox">
                                            Sandbox / Simulasi
                                        </option>
                                        <option value="production">
                                            Production
                                        </option>
                                    </select>
                                </div>
                                <Field
                                    label="App Key"
                                    value={form.data.tiktok_app_key}
                                    onChange={(v) =>
                                        form.setData('tiktok_app_key', v)
                                    }
                                />
                                <SecretInput
                                    label="App Secret"
                                    value={form.data.tiktok_app_secret}
                                    onChange={(v) =>
                                        form.setData('tiktok_app_secret', v)
                                    }
                                />
                                <p className="bg-surface-muted px-3 py-2 text-[11px] text-text-muted">
                                    Webhook URL:{' '}
                                    <span className="font-mono text-navy">
                                        {webhookUrls.tiktok}
                                    </span>
                                </p>
                            </div>
                        </SectionCard>
                    </div>

                    <SectionCard title="AI CRM Strategist & Auto-Sync Stok">
                        <div className="grid gap-4 md:grid-cols-3">
                            <div>
                                <label className="mb-1 block text-[11px] font-medium tracking-[0.1em] text-text-muted uppercase">
                                    AI Provider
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
                                    className="w-full border border-border-subtle px-3 py-2 text-sm outline-none focus:border-navy"
                                >
                                    <option value="local">
                                        Local Heuristik (Tanpa API Key)
                                    </option>
                                    <option value="gemini">
                                        Google Gemini API
                                    </option>
                                    <option value="openai">OpenAI API</option>
                                </select>
                            </div>
                            <Field
                                label="Model AI"
                                value={form.data.ai_model}
                                onChange={(v) => form.setData('ai_model', v)}
                                placeholder="gemini-2.5-flash"
                            />
                            <SecretInput
                                label="AI API Key"
                                value={form.data.ai_api_key}
                                onChange={(v) => form.setData('ai_api_key', v)}
                            />
                        </div>

                        <label className="mt-4 flex items-center gap-2 text-xs">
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
                            Dorong perubahan stok otomatis ke semua kanal saat
                            ada pesanan masuk atau adjustment manual
                        </label>
                    </SectionCard>

                    <button
                        type="submit"
                        disabled={form.processing}
                        className="bg-navy px-6 py-3 text-xs font-medium tracking-[0.14em] text-white uppercase hover:bg-navy-hover disabled:opacity-60"
                    >
                        {form.processing ? 'Menyimpan...' : 'Simpan Pengaturan'}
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
            <label className="mb-1 block text-[11px] font-medium tracking-[0.1em] text-text-muted uppercase">
                {label}
            </label>
            <input
                value={value}
                onChange={(e) => onChange(e.target.value)}
                placeholder={placeholder}
                className="w-full border border-border-subtle px-3 py-2 text-sm outline-none focus:border-navy"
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
            <label className="mb-1 block text-[11px] font-medium tracking-[0.1em] text-text-muted uppercase">
                {label}
            </label>
            <div className="relative">
                <input
                    type={visible ? 'text' : 'password'}
                    value={value}
                    onChange={(e) => onChange(e.target.value)}
                    className="w-full border border-border-subtle py-2 pr-9 pl-3 text-sm outline-none focus:border-navy"
                />
                <button
                    type="button"
                    onClick={() => setVisible((v) => !v)}
                    className="absolute top-2.5 right-2.5 text-text-muted hover:text-navy"
                    aria-label="Tampilkan rahasia"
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
