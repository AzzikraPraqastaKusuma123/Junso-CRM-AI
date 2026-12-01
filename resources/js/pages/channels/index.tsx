import { Head, router, useForm, usePage } from '@inertiajs/react';
import {
    ExternalLink,
    FlaskConical,
    Link2,
    PackageCheck,
    ShoppingBag,
    Users,
} from 'lucide-react';
import { useState } from 'react';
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
    has_token: boolean;
    listings_count: number;
    orders_count: number;
    last_synced_at: string | null;
    oauth_url: string | null;
};

export default function ChannelsIndex() {
    const { channels } = usePage<SharedProps & { channels: ChannelItem[] }>()
        .props;
    const [editing, setEditing] = useState<ChannelItem | null>(null);

    return (
        <>
            <Head title="Kanal Jualan" />

            <div className="space-y-6">
                <div>
                    <p className="text-[11px] font-medium tracking-[0.2em] text-text-muted uppercase">
                        Integrasi Omnichannel
                    </p>
                    <h1 className="font-display text-3xl font-medium text-navy">
                        Kanal Jualan & Marketplace
                    </h1>
                    <p className="mt-1 text-sm text-text-muted">
                        Kelola koneksi Website junso.id (HMAC Bridge), Shopee
                        Open Platform v2, dan TikTok Shop Partner API v2.
                    </p>
                </div>

                <div className="grid gap-5 lg:grid-cols-3">
                    {channels.map((ch) => (
                        <div
                            key={ch.id}
                            className="flex flex-col justify-between border border-border-subtle bg-surface p-5"
                        >
                            <div>
                                <div className="flex items-start justify-between gap-3">
                                    <div>
                                        <span
                                            className={`inline-block border px-2 py-0.5 text-[10px] font-semibold uppercase ${channelBadgeClass(ch.code)}`}
                                        >
                                            {ch.label}
                                        </span>
                                        <h2 className="mt-2 font-display text-2xl font-medium text-navy">
                                            {ch.shop_name || ch.name}
                                        </h2>
                                        <p className="text-xs text-text-muted">
                                            Shop ID:{' '}
                                            {ch.external_shop_id || 'Belum diisi'}{' '}
                                            · Mode:{' '}
                                            <span className="font-medium uppercase">
                                                {ch.mode}
                                            </span>
                                        </p>
                                    </div>
                                    <span
                                        className={`border px-2 py-0.5 text-[10px] font-medium uppercase ${
                                            ch.is_active
                                                ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
                                                : 'border-border-subtle bg-surface-muted text-text-muted'
                                        }`}
                                    >
                                        {ch.is_active ? 'Aktif' : 'Nonaktif'}
                                    </span>
                                </div>

                                <div className="mt-4 grid grid-cols-2 gap-2 border-y border-border-subtle py-3 text-xs">
                                    <div>
                                        <p className="text-text-muted">
                                            Listing Produk
                                        </p>
                                        <p className="font-semibold text-navy">
                                            {ch.listings_count} SKU
                                        </p>
                                    </div>
                                    <div>
                                        <p className="text-text-muted">
                                            Total Order
                                        </p>
                                        <p className="font-semibold text-navy">
                                            {ch.orders_count} Order
                                        </p>
                                    </div>
                                    <div className="col-span-2">
                                        <p className="text-text-muted">
                                            Sinkron Terakhir:{' '}
                                            <span className="text-text-primary">
                                                {formatDateTime(
                                                    ch.last_synced_at,
                                                )}
                                            </span>
                                        </p>
                                    </div>
                                </div>
                            </div>

                            <div className="mt-4 space-y-2">
                                <div className="grid grid-cols-2 gap-2">
                                    <button
                                        type="button"
                                        onClick={() =>
                                            router.post(
                                                `/channels/${ch.id}/test`,
                                            )
                                        }
                                        className="inline-flex items-center justify-center gap-1.5 border border-navy px-3 py-2 text-[11px] font-medium text-navy uppercase transition-colors hover:bg-navy hover:text-white"
                                    >
                                        <Link2 className="h-3.5 w-3.5" />
                                        Uji Koneksi
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => setEditing(ch)}
                                        className="border border-border-subtle px-3 py-2 text-[11px] font-medium text-text-primary uppercase hover:border-navy"
                                    >
                                        Konfigurasi
                                    </button>
                                </div>

                                <div className="grid grid-cols-2 gap-2">
                                    <button
                                        type="button"
                                        onClick={() =>
                                            router.post(
                                                `/channels/${ch.id}/sync-products`,
                                            )
                                        }
                                        className="inline-flex items-center justify-center gap-1.5 bg-surface-muted px-3 py-2 text-[11px] font-medium text-text-primary hover:bg-border-subtle"
                                    >
                                        <PackageCheck className="h-3.5 w-3.5" />
                                        Tarik Produk
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() =>
                                            router.post(
                                                `/channels/${ch.id}/sync-orders`,
                                            )
                                        }
                                        className="inline-flex items-center justify-center gap-1.5 bg-surface-muted px-3 py-2 text-[11px] font-medium text-text-primary hover:bg-border-subtle"
                                    >
                                        <ShoppingBag className="h-3.5 w-3.5" />
                                        Tarik Order
                                    </button>
                                </div>

                                {ch.code === 'web_junso' ? (
                                    <button
                                        type="button"
                                        onClick={() =>
                                            router.post(
                                                `/channels/${ch.id}/sync-customers`,
                                            )
                                        }
                                        className="inline-flex w-full items-center justify-center gap-1.5 bg-navy px-3 py-2 text-[11px] font-medium tracking-[0.08em] text-white uppercase hover:bg-navy-hover"
                                    >
                                        <Users className="h-3.5 w-3.5" />
                                        Tarik Profil & Skin Club
                                    </button>
                                ) : (
                                    <div className="space-y-2">
                                        <button
                                            type="button"
                                            onClick={() =>
                                                router.post(
                                                    `/channels/${ch.id}/simulate-order`,
                                                )
                                            }
                                            className="inline-flex w-full items-center justify-center gap-1.5 border border-dashed border-navy/40 px-3 py-2 text-[11px] font-medium text-navy hover:bg-surface-muted"
                                        >
                                            <FlaskConical className="h-3.5 w-3.5" />
                                            Simulasi Order Sandbox
                                        </button>
                                        {ch.oauth_url && (
                                            <a
                                                href={ch.oauth_url}
                                                target="_blank"
                                                rel="noreferrer"
                                                className="inline-flex w-full items-center justify-center gap-1.5 text-[11px] font-medium text-navy hover:underline"
                                            >
                                                Otorisasi OAuth Shopee
                                                <ExternalLink className="h-3 w-3" />
                                            </a>
                                        )}
                                    </div>
                                )}
                            </div>
                        </div>
                    ))}
                </div>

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
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
            <form
                onSubmit={submit}
                className="w-full max-w-md space-y-4 border border-border-subtle bg-surface p-6"
            >
                <div className="border-b border-border-subtle pb-3">
                    <h2 className="font-display text-2xl font-medium text-navy">
                        Konfigurasi {channel.name}
                    </h2>
                </div>

                <div>
                    <label className="mb-1 block text-[11px] font-medium tracking-[0.1em] text-text-muted uppercase">
                        Nama Toko
                    </label>
                    <input
                        value={form.data.shop_name}
                        onChange={(e) =>
                            form.setData('shop_name', e.target.value)
                        }
                        className="w-full border border-border-subtle px-3 py-2 text-sm outline-none focus:border-navy"
                    />
                </div>

                <div className="grid grid-cols-2 gap-3">
                    <div>
                        <label className="mb-1 block text-[11px] font-medium tracking-[0.1em] text-text-muted uppercase">
                            Shop ID Eksternal
                        </label>
                        <input
                            value={form.data.external_shop_id}
                            onChange={(e) =>
                                form.setData('external_shop_id', e.target.value)
                            }
                            className="w-full border border-border-subtle px-3 py-2 text-sm outline-none focus:border-navy"
                        />
                    </div>
                    <div>
                        <label className="mb-1 block text-[11px] font-medium tracking-[0.1em] text-text-muted uppercase">
                            Mode
                        </label>
                        <select
                            value={form.data.mode}
                            onChange={(e) =>
                                form.setData(
                                    'mode',
                                    e.target.value as 'live' | 'sandbox',
                                )
                            }
                            className="w-full border border-border-subtle px-3 py-2 text-sm outline-none focus:border-navy"
                        >
                            <option value="sandbox">Sandbox</option>
                            <option value="live">Live</option>
                        </select>
                    </div>
                </div>

                {channel.code !== 'web_junso' && (
                    <div>
                        <label className="mb-1 block text-[11px] font-medium tracking-[0.1em] text-text-muted uppercase">
                            Access Token OAuth (kosongkan jika tidak ganti)
                        </label>
                        <input
                            type="password"
                            value={form.data.access_token}
                            onChange={(e) =>
                                form.setData('access_token', e.target.value)
                            }
                            placeholder={
                                channel.has_token
                                    ? 'Sudah tersimpan (terenkripsi)'
                                    : 'Tempel access token'
                            }
                            className="w-full border border-border-subtle px-3 py-2 text-sm outline-none focus:border-navy"
                        />
                    </div>
                )}

                {channel.code === 'tiktok' && (
                    <div>
                        <label className="mb-1 block text-[11px] font-medium tracking-[0.1em] text-text-muted uppercase">
                            TikTok Shop Cipher
                        </label>
                        <input
                            value={form.data.shop_cipher}
                            onChange={(e) =>
                                form.setData('shop_cipher', e.target.value)
                            }
                            placeholder="Opsional (untuk API TikTok Shop)"
                            className="w-full border border-border-subtle px-3 py-2 text-sm outline-none focus:border-navy"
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
                    Aktifkan sinkronisasi untuk kanal ini
                </label>

                <div className="flex justify-end gap-2 pt-2">
                    <button
                        type="button"
                        onClick={onClose}
                        className="border border-border-subtle px-4 py-2 text-xs uppercase"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        disabled={form.processing}
                        className="bg-navy px-4 py-2 text-xs font-medium text-white uppercase hover:bg-navy-hover"
                    >
                        Simpan
                    </button>
                </div>
            </form>
        </div>
    );
}
