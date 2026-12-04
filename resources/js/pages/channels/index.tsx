import { Head, router, useForm, usePage } from '@inertiajs/react';
import {
    CheckCircle2,
    Circle,
    ExternalLink,
    FlaskConical,
    KeyRound,
    Link2,
    PackageCheck,
    RefreshCw,
    ShoppingBag,
    Users,
} from 'lucide-react';
import { useState } from 'react';
import { PageHeader, WorkflowStepsBar } from '@/components/ui';
import { channelBadgeClass, formatDateTime } from '@/lib/format';
import type { SharedProps } from '@/types';

type ChannelItem = {
    id: number;
    code: 'web_junso' | 'shopee' | 'tiktok';
    label: string;
    name: string;
    shop_name: string | null;
    external_shop_id: string | null;
    mode: 'live' | 'sandbox';
    is_active: boolean;
    is_configured?: boolean;
    has_token: boolean;
    has_refresh_token?: boolean;
    has_app_keys?: boolean;
    api_env?: string;
    token_expires_at?: string | null;
    listings_count: number;
    orders_count: number;
    last_synced_at: string | null;
    oauth_url: string | null;
};

type WebOverview = {
    source_url: string;
    is_production_domain: boolean;
    mode: string;
    last_synced_at: string | null;
    products: number;
    variants: number;
    listings_count: number;
    web_stock_total: number;
    synced_listing_stock_total: number;
    warehouse_sellable_stock: number;
    orders_total: number;
    orders_paid: number;
    orders_cancelled: number;
    units_total: number;
    units_sold: number;
    customers_count: number;
    synced_customers_count: number;
    active_members: number;
    points_total: number;
};

type ConnectionState = {
    label: string;
    tone: string;
    detail: string;
};

function connectionState(ch: ChannelItem): ConnectionState {
    if (!ch.is_active) {
        return {
            label: 'Nonaktif',
            tone: 'border-border-subtle bg-surface-muted text-text-muted',
            detail: 'Sinkronisasi kanal ini dimatikan.',
        };
    }

    if (ch.code === 'web_junso') {
        return ch.is_configured
            ? {
                  label: 'Terhubung',
                  tone: 'border-emerald-200 bg-emerald-50 text-emerald-800',
                  detail: 'Bridge API website aktif.',
              }
            : {
                  label: 'Belum Diatur',
                  tone: 'border-amber-200 bg-amber-50 text-amber-800',
                  detail: 'Isi Bridge Secret di Pengaturan API.',
              };
    }

    const expired =
        ch.token_expires_at != null &&
        new Date(ch.token_expires_at).getTime() < Date.now();

    if (ch.is_configured && expired && !ch.has_refresh_token) {
        return {
            label: 'Token Kedaluwarsa',
            tone: 'border-red-200 bg-red-50 text-red-700',
            detail: 'Sambungkan ulang akun toko.',
        };
    }

    if (ch.is_configured) {
        return ch.api_env === 'production'
            ? {
                  label: 'Terhubung (Toko Asli)',
                  tone: 'border-emerald-200 bg-emerald-50 text-emerald-800',
                  detail: 'Data ditarik langsung dari API marketplace.',
              }
            : {
                  label: 'Terhubung (Sandbox)',
                  tone: 'border-sky-200 bg-sky-50 text-sky-800',
                  detail: 'Terhubung ke API uji coba marketplace, bukan toko asli.',
              };
    }

    return {
        label: 'Belum Terhubung',
        tone: 'border-amber-200 bg-amber-50 text-amber-800',
        detail: 'Masih mode simulasi: data tidak berasal dari toko asli.',
    };
}

function SetupChecklist({ ch }: { ch: ChannelItem }) {
    const steps = [
        {
            done: !!ch.has_app_keys,
            text:
                ch.code === 'shopee'
                    ? 'Partner ID dan Partner Key diisi'
                    : 'App Key dan App Secret diisi',
        },
        { done: ch.has_token, text: 'Akun toko disambungkan (OAuth)' },
        { done: !!ch.is_configured, text: 'Shop ID dan token aktif' },
    ];

    return (
        <ul className="mt-3 space-y-1 text-[11px]">
            {steps.map((s) => (
                <li
                    key={s.text}
                    className={`flex items-center gap-1.5 ${s.done ? 'text-emerald-700' : 'text-text-muted'}`}
                >
                    {s.done ? (
                        <CheckCircle2 className="h-3.5 w-3.5" />
                    ) : (
                        <Circle className="h-3.5 w-3.5" />
                    )}
                    {s.text}
                </li>
            ))}
        </ul>
    );
}

export default function ChannelsIndex() {
    const { channels, webOverview, callbackUrls } = usePage<
        SharedProps & {
            channels: ChannelItem[];
            webOverview?: WebOverview;
            callbackUrls?: { shopee: string; tiktok: string };
        }
    >().props;
    const [editing, setEditing] = useState<ChannelItem | null>(null);
    const [busyAction, setBusyAction] = useState<string | null>(null);

    const runAction = (key: string, url: string) => {
        router.post(
            url,
            {},
            {
                preserveScroll: true,
                onStart: () => setBusyAction(key),
                onFinish: () => setBusyAction(null),
            },
        );
    };

    const activeCount = channels.filter((c) => c.is_active).length;

    return (
        <>
            <Head title="Toko Online" />

            <div className="space-y-3.5">
                <PageHeader
                    title="Koneksi Toko Online"
                    description="Hubungkan Website junso.id, Shopee, dan TikTok Shop agar produk, pesanan, dan stok diperbarui otomatis."
                    actions={
                        <button
                            type="button"
                            disabled={busyAction !== null}
                            onClick={() =>
                                runAction('sync-all', '/channels/sync-all')
                            }
                            className="inline-flex items-center gap-1.5 rounded-xl bg-navy px-4 py-2 text-xs font-bold text-white hover:bg-navy-hover disabled:opacity-60"
                        >
                            <RefreshCw
                                className={`h-3.5 w-3.5 ${busyAction === 'sync-all' ? 'animate-spin' : ''}`}
                            />
                            {busyAction === 'sync-all'
                                ? 'Menyinkronkan...'
                                : 'Sinkron Semua 3 Kanal'}
                        </button>
                    }
                />

                <WorkflowStepsBar
                    steps={[
                        {
                            step: 1,
                            title: 'Isi Setelan API',
                            href: '/settings',
                            tone: 'slate',
                        },
                        {
                            step: 2,
                            title: 'Cek Koneksi',
                            count: activeCount,
                            countLabel: 'aktif',
                            tone: 'indigo',
                        },
                        {
                            step: 3,
                            title: 'Tarik Data Toko',
                            tone: 'teal',
                        },
                    ]}
                />

                <div className="grid gap-3.5 lg:grid-cols-3">
                    {channels.map((ch) => (
                        <div
                            key={ch.id}
                            className="flex flex-col justify-between rounded-2xl border border-border-subtle bg-surface p-5 shadow-[0_1px_3px_rgba(17,24,39,0.03)]"
                        >
                            <div>
                                <div className="flex items-start justify-between gap-3">
                                    <div>
                                        <span
                                            className={`inline-block rounded-md border px-2 py-0.5 text-[10px] font-bold uppercase ${channelBadgeClass(ch.code)}`}
                                        >
                                            {ch.label}
                                        </span>
                                        <h2 className="mt-2 text-lg font-bold text-text-primary">
                                            {ch.shop_name || ch.name}
                                        </h2>
                                        <p className="text-xs text-text-muted">
                                            ID Toko:{' '}
                                            {ch.external_shop_id || 'Belum diisi'}{' '}
                                            ·{' '}
                                            <span className="font-semibold">
                                                {ch.mode === 'live'
                                                    ? 'Toko Asli'
                                                    : 'Mode Simulasi'}
                                            </span>
                                        </p>
                                    </div>
                                    <span
                                        title={connectionState(ch).detail}
                                        className={`shrink-0 rounded-full border px-2.5 py-0.5 text-[10px] font-bold ${connectionState(ch).tone}`}
                                    >
                                        {connectionState(ch).label}
                                    </span>
                                </div>

                                <p className="mt-2 text-[11px] text-text-muted">
                                    {connectionState(ch).detail}
                                </p>

                                {ch.code !== 'web_junso' && (
                                    <SetupChecklist ch={ch} />
                                )}

                                <div className="mt-4 grid grid-cols-2 gap-2 border-y border-border-subtle py-3 text-xs">
                                    <div>
                                        <p className="text-text-muted">
                                            Produk Terhubung
                                        </p>
                                        <p className="tabular-nums font-bold text-navy">
                                            {ch.listings_count} produk
                                        </p>
                                    </div>
                                    <div>
                                        <p className="text-text-muted">
                                            Total Pesanan
                                        </p>
                                        <p className="tabular-nums font-bold text-navy">
                                            {ch.orders_count} pesanan
                                        </p>
                                    </div>
                                    {ch.code === 'web_junso' && webOverview && (
                                        <div className="col-span-2 grid grid-cols-2 gap-2 rounded-xl border border-indigo-100 bg-indigo-50/40 p-2.5 text-[11px]">
                                            <div>
                                                <p className="text-text-muted">
                                                    Stok Web vs Gudang
                                                </p>
                                                <p className="tabular-nums font-bold text-text-primary">
                                                    {webOverview.web_stock_total.toLocaleString('id-ID')}{' '}
                                                    web /{' '}
                                                    {webOverview.warehouse_sellable_stock.toLocaleString('id-ID')}{' '}
                                                    gudang
                                                </p>
                                            </div>
                                            <div>
                                                <p className="text-text-muted">
                                                    Pelanggan dan Member
                                                </p>
                                                <p className="tabular-nums font-bold text-text-primary">
                                                    {webOverview.customers_count}{' '}
                                                    akun ·{' '}
                                                    {webOverview.active_members}{' '}
                                                    member ·{' '}
                                                    {webOverview.points_total}{' '}
                                                    poin
                                                </p>
                                            </div>
                                            <div className="col-span-2 text-[10px] text-text-muted">
                                                Sumber:{' '}
                                                <span className="font-mono font-semibold text-navy">
                                                    {webOverview.source_url}
                                                </span>{' '}
                                                · {webOverview.units_sold} pcs
                                                terjual ({webOverview.units_total}{' '}
                                                pcs dipesan)
                                            </div>
                                        </div>
                                    )}
                                    <div className="col-span-2 space-y-0.5">
                                        <p className="text-text-muted">
                                            Sinkron terakhir:{' '}
                                            <span className="text-text-primary">
                                                {formatDateTime(
                                                    ch.last_synced_at,
                                                )}
                                            </span>
                                        </p>
                                        {ch.code !== 'web_junso' &&
                                            ch.has_token && (
                                                <p className="text-text-muted">
                                                    Token berlaku s/d:{' '}
                                                    <span className="text-text-primary">
                                                        {formatDateTime(
                                                            ch.token_expires_at ??
                                                                null,
                                                        )}
                                                    </span>{' '}
                                                    (diperbarui otomatis)
                                                </p>
                                            )}
                                    </div>
                                </div>
                            </div>

                            <div className="mt-4 space-y-2">
                                <div className="grid grid-cols-2 gap-2">
                                    <button
                                        type="button"
                                        disabled={busyAction !== null}
                                        onClick={() =>
                                            runAction(
                                                `${ch.id}-test`,
                                                `/channels/${ch.id}/test`,
                                            )
                                        }
                                        className="inline-flex items-center justify-center gap-1.5 rounded-xl border border-navy px-3 py-2 text-[11px] font-bold text-navy transition-colors hover:bg-navy hover:text-white disabled:opacity-60"
                                    >
                                        <Link2 className="h-3.5 w-3.5" />
                                        {busyAction === `${ch.id}-test`
                                            ? 'Mengecek...'
                                            : 'Cek Koneksi'}
                                    </button>
                                    <button
                                        type="button"
                                        disabled={busyAction !== null}
                                        onClick={() => setEditing(ch)}
                                        className="rounded-xl border border-border-subtle px-3 py-2 text-[11px] font-bold text-text-primary hover:border-navy disabled:opacity-60"
                                    >
                                        Atur Toko
                                    </button>
                                </div>

                                <div className="grid grid-cols-2 gap-2">
                                    <button
                                        type="button"
                                        disabled={busyAction !== null}
                                        onClick={() =>
                                            runAction(
                                                `${ch.id}-products`,
                                                `/channels/${ch.id}/sync-products`,
                                            )
                                        }
                                        className="inline-flex items-center justify-center gap-1.5 rounded-xl bg-surface-muted px-3 py-2 text-[11px] font-semibold text-text-primary hover:bg-border-subtle disabled:opacity-60"
                                    >
                                        <PackageCheck className="h-3.5 w-3.5" />
                                        {busyAction === `${ch.id}-products`
                                            ? 'Menarik...'
                                            : 'Tarik Produk'}
                                    </button>
                                    <button
                                        type="button"
                                        disabled={busyAction !== null}
                                        onClick={() =>
                                            runAction(
                                                `${ch.id}-orders`,
                                                `/channels/${ch.id}/sync-orders`,
                                            )
                                        }
                                        className="inline-flex items-center justify-center gap-1.5 rounded-xl bg-surface-muted px-3 py-2 text-[11px] font-semibold text-text-primary hover:bg-border-subtle disabled:opacity-60"
                                    >
                                        <ShoppingBag className="h-3.5 w-3.5" />
                                        {busyAction === `${ch.id}-orders`
                                            ? 'Menarik...'
                                            : 'Tarik Pesanan'}
                                    </button>
                                </div>

                                {ch.code === 'web_junso' ? (
                                    <div className="space-y-2">
                                        <button
                                            type="button"
                                            disabled={busyAction !== null}
                                            onClick={() =>
                                                runAction(
                                                    `${ch.id}-customers`,
                                                    `/channels/${ch.id}/sync-customers`,
                                                )
                                            }
                                            className="inline-flex w-full items-center justify-center gap-1.5 rounded-xl bg-navy px-3 py-2 text-[11px] font-bold text-white hover:bg-navy-hover disabled:opacity-60"
                                        >
                                            <Users className="h-3.5 w-3.5" />
                                            {busyAction ===
                                            `${ch.id}-customers`
                                                ? 'Menarik Member...'
                                                : 'Tarik Member'}
                                        </button>
                                        <button
                                            type="button"
                                            disabled={busyAction !== null}
                                            onClick={() =>
                                                runAction(
                                                    `${ch.id}-push`,
                                                    `/channels/${ch.id}/push-stock`,
                                                )
                                            }
                                            className="inline-flex w-full items-center justify-center gap-1.5 rounded-xl border border-indigo-200 bg-indigo-50/70 px-3 py-2 text-[11px] font-bold text-navy hover:bg-navy hover:text-white disabled:opacity-60"
                                        >
                                            <RefreshCw
                                                className={`h-3.5 w-3.5 ${busyAction === `${ch.id}-push` ? 'animate-spin' : ''}`}
                                            />
                                            {busyAction === `${ch.id}-push`
                                                ? 'Mengirim Stok...'
                                                : 'Push Stok ke Website'}
                                        </button>
                                    </div>
                                ) : (
                                    <div className="space-y-2">
                                        <button
                                            type="button"
                                            disabled={busyAction !== null}
                                            onClick={() =>
                                                runAction(
                                                    `${ch.id}-push`,
                                                    `/channels/${ch.id}/push-stock`,
                                                )
                                            }
                                            className="inline-flex w-full items-center justify-center gap-1.5 rounded-xl border border-indigo-200 bg-indigo-50/70 px-3 py-2 text-[11px] font-bold text-navy hover:bg-navy hover:text-white disabled:opacity-60"
                                        >
                                            <RefreshCw
                                                className={`h-3.5 w-3.5 ${busyAction === `${ch.id}-push` ? 'animate-spin' : ''}`}
                                            />
                                            {busyAction === `${ch.id}-push`
                                                ? 'Mengirim Stok...'
                                                : `Push Stok ke ${ch.label}`}
                                        </button>
                                        {!ch.is_configured && (
                                            <button
                                                type="button"
                                                disabled={busyAction !== null}
                                                onClick={() =>
                                                    runAction(
                                                        `${ch.id}-simulate`,
                                                        `/channels/${ch.id}/simulate-order`,
                                                    )
                                                }
                                                className="inline-flex w-full items-center justify-center gap-1.5 rounded-xl border border-dashed border-navy/40 px-3 py-2 text-[11px] font-semibold text-navy hover:bg-surface-muted disabled:opacity-60"
                                            >
                                                <FlaskConical className="h-3.5 w-3.5" />
                                                {busyAction ===
                                                `${ch.id}-simulate`
                                                    ? 'Membuat...'
                                                    : 'Buat Order Simulasi (Uji Alur)'}
                                            </button>
                                        )}
                                        {ch.has_refresh_token && (
                                            <button
                                                type="button"
                                                disabled={busyAction !== null}
                                                onClick={() =>
                                                    runAction(
                                                        `${ch.id}-refresh`,
                                                        `/channels/${ch.id}/refresh-token`,
                                                    )
                                                }
                                                className="inline-flex w-full items-center justify-center gap-1.5 rounded-xl border border-border-subtle px-3 py-2 text-[11px] font-semibold text-text-primary hover:border-navy disabled:opacity-60"
                                            >
                                                <KeyRound className="h-3.5 w-3.5" />
                                                {busyAction ===
                                                `${ch.id}-refresh`
                                                    ? 'Memperbarui...'
                                                    : 'Perbarui Token Sekarang'}
                                            </button>
                                        )}
                                        {ch.oauth_url ? (
                                            <a
                                                href={ch.oauth_url}
                                                className="inline-flex w-full items-center justify-center gap-1.5 rounded-xl bg-navy px-3 py-2 text-[11px] font-bold text-white hover:bg-navy-hover"
                                            >
                                                {ch.has_token
                                                    ? `Sambungkan Ulang Akun ${ch.label}`
                                                    : `Sambungkan Akun ${ch.label}`}
                                                <ExternalLink className="h-3 w-3" />
                                            </a>
                                        ) : (
                                            <a
                                                href="/settings"
                                                className="block w-full rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-center text-[11px] font-semibold text-amber-800 hover:bg-amber-100"
                                            >
                                                Isi kredensial {ch.label} di
                                                Pengaturan API dulu
                                            </a>
                                        )}
                                    </div>
                                )}
                            </div>
                        </div>
                    ))}
                </div>

                {callbackUrls && (
                    <div className="rounded-2xl border border-border-subtle bg-surface p-4 text-xs">
                        <p className="font-bold text-text-primary">
                            Redirect URL OAuth Marketplace (Untuk Shopee Open
                            Platform dan TikTok Partner Portal)
                        </p>
                        <div className="mt-2 grid gap-2 sm:grid-cols-2">
                            <p className="rounded-xl bg-surface-muted px-3 py-2 text-[11px] text-text-muted">
                                Callback Shopee:{' '}
                                <span className="break-all font-mono text-navy">
                                    {callbackUrls.shopee}
                                </span>
                            </p>
                            <p className="rounded-xl bg-surface-muted px-3 py-2 text-[11px] text-text-muted">
                                Callback TikTok Shop:{' '}
                                <span className="break-all font-mono text-navy">
                                    {callbackUrls.tiktok}
                                </span>
                            </p>
                        </div>
                        {/^https?:\/\/(127\.0\.0\.1|localhost)/.test(
                            callbackUrls.shopee,
                        ) && (
                            <p className="mt-2 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-[11px] text-amber-800">
                                Alamat ini masih lokal (127.0.0.1). Shopee dan
                                TikTok hanya menerima redirect dan webhook ke
                                domain publik HTTPS. Jalankan CRM di domain
                                publik (misalnya crm.junso.id) sebelum
                                menyambungkan toko asli.
                            </p>
                        )}
                    </div>
                )}

                {editing && (
                    <EditChannelModal
                        channel={editing}
                        onClose={() => setEditing(null)}
                    />
                )}
            </div>
        </>
    );
}

function EditChannelModal({
    channel,
    onClose,
}: {
    channel: ChannelItem;
    onClose: () => void;
}) {
    const form = useForm({
        shop_name: channel.shop_name ?? '',
        external_shop_id: channel.external_shop_id ?? '',
        mode: channel.mode,
        is_active: channel.is_active,
        access_token: '',
        shop_cipher: '',
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.patch(`/channels/${channel.id}`, {
            onSuccess: () => onClose(),
        });
    };

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4">
            <form
                onSubmit={submit}
                className="max-h-[90dvh] w-full max-w-md space-y-4 overflow-y-auto rounded-2xl border border-border-subtle bg-surface p-5 shadow-xl sm:p-6"
            >
                <div className="border-b border-border-subtle pb-3">
                    <h2 className="text-base font-bold text-text-primary">
                        Pengaturan {channel.name}
                    </h2>
                </div>

                <div>
                    <label className="mb-1 block text-xs font-semibold text-text-primary">
                        Nama Toko
                    </label>
                    <input
                        value={form.data.shop_name}
                        onChange={(e) =>
                            form.setData('shop_name', e.target.value)
                        }
                        className="w-full rounded-xl border border-border-subtle px-3.5 py-2 text-xs outline-none focus:border-navy"
                    />
                </div>

                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div>
                        <label className="mb-1 block text-xs font-semibold text-text-primary">
                            ID Toko Marketplace
                        </label>
                        <input
                            value={form.data.external_shop_id}
                            onChange={(e) =>
                                form.setData('external_shop_id', e.target.value)
                            }
                            className="w-full rounded-xl border border-border-subtle px-3.5 py-2 text-xs outline-none focus:border-navy"
                        />
                    </div>
                    <div>
                        <label className="mb-1 block text-xs font-semibold text-text-primary">
                            Mode Koneksi
                        </label>
                        <select
                            value={form.data.mode}
                            onChange={(e) =>
                                form.setData(
                                    'mode',
                                    e.target.value as 'live' | 'sandbox',
                                )
                            }
                            className="w-full rounded-xl border border-border-subtle bg-surface px-3 py-2 text-xs outline-none focus:border-navy"
                        >
                            <option value="sandbox">
                                Mode Simulasi (Uji Coba)
                            </option>
                            <option value="live">Toko Asli (Live)</option>
                        </select>
                    </div>
                </div>

                {channel.code !== 'web_junso' && (
                    <div>
                        <label className="mb-1 block text-xs font-semibold text-text-primary">
                            Access Token (biarkan kosong bila tidak diubah)
                        </label>
                        <input
                            type="password"
                            value={form.data.access_token}
                            onChange={(e) =>
                                form.setData('access_token', e.target.value)
                            }
                            placeholder={
                                channel.has_token
                                    ? 'Token sudah tersimpan aman'
                                    : 'Tempel access token'
                            }
                            className="w-full rounded-xl border border-border-subtle px-3.5 py-2 text-xs outline-none focus:border-navy"
                        />
                    </div>
                )}

                {channel.code === 'tiktok' && (
                    <div>
                        <label className="mb-1 block text-xs font-semibold text-text-primary">
                            TikTok Shop Cipher
                        </label>
                        <input
                            value={form.data.shop_cipher}
                            onChange={(e) =>
                                form.setData('shop_cipher', e.target.value)
                            }
                            placeholder="Opsional untuk API TikTok Shop"
                            className="w-full rounded-xl border border-border-subtle px-3.5 py-2 text-xs outline-none focus:border-navy"
                        />
                    </div>
                )}

                <label className="flex items-center gap-2 text-xs">
                    <input
                        type="checkbox"
                        checked={form.data.is_active}
                        onChange={(e) =>
                            form.setData('is_active', e.target.checked)
                        }
                        className="accent-navy"
                    />
                    Aktifkan sinkronisasi pesanan serta stok untuk toko ini
                </label>

                <div className="flex justify-end gap-2 pt-2">
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-xl border border-border-subtle px-4 py-2 text-xs font-semibold text-text-muted hover:text-text-primary"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        disabled={form.processing}
                        className="rounded-xl bg-navy px-4 py-2 text-xs font-bold text-white hover:bg-navy-hover"
                    >
                        Simpan
                    </button>
                </div>
            </form>
        </div>
    );
}
