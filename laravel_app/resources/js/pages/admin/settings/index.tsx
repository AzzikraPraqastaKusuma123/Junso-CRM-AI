import { Head, useForm, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { update } from '@/actions/App/Http/Controllers/Admin/SettingController';
import { Button } from '@/components/ui/button';
import { formatRupiah } from '@/lib/format';
import { fileInputClass } from '@/lib/styles';
import { dashboard } from '@/routes/admin';
import { edit as settingsRoute } from '@/routes/admin/settings';
import type { AdminSettingsProps, StoreSettings } from '@/types/admin';

/** Satu baris banner dalam form admin (campuran gambar lama & unggahan baru). */
type BannerRow = {
    image_path: string; // path lama di disk; '' bila baris baru
    image: File | null; // unggahan baru; menimpa image_path bila diisi
    link: string;
    preview: string; // URL pratinjau (gambar lama atau object URL file baru)
};

type BannerForm = {
    banners: BannerRow[];
};

type BrandingForm = {
    brand_name: string;
    logo: File | null;
    favicon: File | null;
    remove_logo: boolean;
    remove_favicon: boolean;
    seo_title: string;
    seo_meta_description: string;
    share_image: File | null;
    remove_share_image: boolean;
};

type TabId =
    | 'branding'
    | 'banner'
    | 'pembayaran'
    | 'pengiriman'
    | 'membership'
    | 'konten'
    | 'integrasi';

const TABS: { id: TabId; label: string }[] = [
    { id: 'branding', label: 'Branding' },
    { id: 'banner', label: 'Banner Hero' },
    { id: 'pembayaran', label: 'Pembayaran' },
    { id: 'pengiriman', label: 'Pengiriman' },
    { id: 'membership', label: 'Membership & Ongkir' },
    { id: 'konten', label: 'Tampilan & Kontak' },
    { id: 'integrasi', label: 'Integrasi' },
];

/** Peta field → tab, untuk auto-buka tab yang memuat error validasi. */
const FIELD_TAB: Record<string, TabId> = {
    bank_accounts: 'pembayaran',
    payment_deadline_hours: 'pembayaran',
    auto_complete_days: 'pembayaran',
    doku_mode: 'pembayaran',
    doku_client_id: 'pembayaran',
    doku_secret_key: 'pembayaran',
    origin_address: 'pengiriman',
    origin_postal_code: 'pengiriman',
    origin_latitude: 'pengiriman',
    origin_longitude: 'pengiriman',
    biteship_api_key: 'pengiriman',
    biteship_couriers: 'pengiriman',
    biteship_shipper_name: 'pengiriman',
    biteship_shipper_phone: 'pengiriman',
    biteship_webhook_token: 'pengiriman',
    free_shipping_first_order_enabled: 'membership',
    points_rupiah_per_point: 'membership',
    member_discount_threshold: 'membership',
    member_discount_percent: 'membership',
    membership_fee: 'membership',
    membership_duration_months: 'membership',
    membership_benefit_text: 'membership',
    membership_bank: 'membership',
    membership_account_number: 'membership',
    membership_account_holder: 'membership',
    membership_facewash_promo_enabled: 'membership',
    membership_facewash_free_shipping_enabled: 'membership',
    membership_facewash_weight_grams: 'membership',
    announcement_enabled: 'konten',
    announcement_text: 'konten',
    whatsapp_number: 'konten',
    admin_notification_email: 'konten',
    analytics_ga4_id: 'integrasi',
    analytics_meta_pixel_id: 'integrasi',
    mail_host: 'integrasi',
    mail_port: 'integrasi',
    mail_username: 'integrasi',
    mail_password: 'integrasi',
    mail_encryption: 'integrasi',
    mail_from_address: 'integrasi',
    mail_from_name: 'integrasi',
};

const field =
    'mt-1 w-full border border-border-subtle bg-surface px-3 py-2 text-sm text-text-primary outline-none focus:border-navy';
const label =
    'text-[11px] font-medium tracking-[0.14em] text-text-muted uppercase';

/** Field rahasia: tersamar secara default, dengan tombol Lihat/Sembunyikan. */
function SecretField({
    title,
    value,
    onChange,
    hint,
    error,
}: {
    title: string;
    value: string | null;
    onChange: (value: string) => void;
    hint?: string;
    error?: string;
}) {
    const [show, setShow] = useState(false);

    return (
        <div>
            <label className={label}>{title}</label>
            <div className="relative">
                <input
                    type={show ? 'text' : 'password'}
                    value={value ?? ''}
                    onChange={(e) => onChange(e.target.value)}
                    className={`${field} pr-24`}
                    autoComplete="off"
                />
                <button
                    type="button"
                    onClick={() => setShow((s) => !s)}
                    className="absolute top-1/2 right-2 -translate-y-1/2 text-[11px] font-medium tracking-[0.1em] text-navy uppercase hover:underline"
                >
                    {show ? 'Sembunyikan' : 'Lihat'}
                </button>
            </div>
            {hint && <p className="mt-1 text-xs text-text-muted">{hint}</p>}
            {error && <p className="mt-1 text-xs text-red-600">{error}</p>}
        </div>
    );
}

/**
 * Cek saldo Biteship on-demand (saldo memotong tiap cek ongkir/tracking; kalau
 * habis, opsi ongkir di checkout kosong). Endpoint dipanggil saat tombol ditekan
 * agar tidak memperlambat load halaman / memanggil saat API mati.
 */
function BiteshipBalance() {
    const [loading, setLoading] = useState(false);
    const [result, setResult] = useState<{
        available: boolean;
        balance: number | null;
        message: string | null;
    } | null>(null);

    const check = async () => {
        setLoading(true);

        try {
            const res = await fetch('/admin/settings/biteship-balance', {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
            setResult(await res.json());
        } catch {
            setResult({
                available: false,
                balance: null,
                message: 'Gagal menghubungi server.',
            });
        } finally {
            setLoading(false);
        }
    };

    const low = result?.available && (result.balance ?? 0) <= 0;

    return (
        <div className="border border-border-subtle bg-surface-muted p-3">
            <div className="flex items-center justify-between gap-3">
                <div>
                    <p className={label}>Saldo Biteship</p>
                    {result === null ? (
                        <p className="mt-1 text-xs text-text-muted">
                            Saldo memotong tiap cek ongkir & pelacakan resi.
                        </p>
                    ) : result.available ? (
                        <p
                            className={`mt-1 text-sm font-semibold ${low ? 'text-red-600' : 'text-navy'}`}
                        >
                            {formatRupiah(result.balance ?? 0)}
                            {low && ' (segera top up)'}
                        </p>
                    ) : (
                        <p className="mt-1 text-xs text-red-600">
                            {result.message}
                        </p>
                    )}
                </div>
                <button
                    type="button"
                    onClick={check}
                    disabled={loading}
                    className="border border-navy px-3 py-2 text-xs font-medium tracking-[0.1em] text-navy uppercase transition-colors hover:bg-navy hover:text-white disabled:opacity-50"
                >
                    {loading ? 'Memeriksa…' : 'Cek Saldo'}
                </button>
            </div>
        </div>
    );
}

export default function AdminSettings() {
    const { settings, branding, heroBanners, flash } = usePage<
        AdminSettingsProps & {
            flash?: { success: string | null };
        }
    >().props;

    const [tab, setTab] = useState<TabId>('branding');

    const form = useForm<StoreSettings>({ ...settings });

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        form.post(update().url, {
            preserveScroll: true,
            onError: (errors) => {
                const first = Object.keys(errors)[0];
                const target = first ? FIELD_TAB[first] : undefined;

                if (target) {
                    setTab(target);
                }
            },
        });
    };

    const brandingForm = useForm<BrandingForm>({
        brand_name: branding.name ?? '',
        logo: null,
        favicon: null,
        remove_logo: false,
        remove_favicon: false,
        seo_title: branding.seo_title ?? '',
        seo_meta_description: branding.seo_meta_description ?? '',
        share_image: null,
        remove_share_image: false,
    });

    const submitBranding = (event: React.FormEvent) => {
        event.preventDefault();
        brandingForm.post('/admin/settings/branding', {
            preserveScroll: true,
            forceFormData: true,
            onSuccess: () =>
                brandingForm.reset(
                    'logo',
                    'favicon',
                    'remove_logo',
                    'remove_favicon',
                    'share_image',
                    'remove_share_image',
                ),
        });
    };

    // Banner hero — form terpisah (unggah berkas, sama seperti branding).
    const bannerForm = useForm<BannerForm>({
        banners: heroBanners.map((b) => ({
            image_path: b.image_path,
            image: null,
            link: b.link,
            preview: b.image_url,
        })),
    });

    // Re-sinkron dari props setelah simpan berhasil (heroBanners jadi referensi
    // baru) — buang File yang sudah terunggah & pakai path tersimpan. Saat user
    // sedang mengedit (props belum berubah), efek ini tidak menimpa.
    useEffect(() => {
        bannerForm.setData(
            'banners',
            heroBanners.map((b) => ({
                image_path: b.image_path,
                image: null,
                link: b.link,
                preview: b.image_url,
            })),
        );
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [heroBanners]);

    const banners = bannerForm.data.banners;

    const setBanner = (index: number, patch: Partial<BannerRow>) =>
        bannerForm.setData(
            'banners',
            banners.map((b, i) => (i === index ? { ...b, ...patch } : b)),
        );

    const addBanner = () =>
        bannerForm.setData('banners', [
            ...banners,
            { image_path: '', image: null, link: '', preview: '' },
        ]);

    const removeBanner = (index: number) =>
        bannerForm.setData(
            'banners',
            banners.filter((_, i) => i !== index),
        );

    const moveBanner = (index: number, dir: -1 | 1) => {
        const target = index + dir;

        if (target < 0 || target >= banners.length) {
return;
}

        const next = [...banners];
        [next[index], next[target]] = [next[target], next[index]];
        bannerForm.setData('banners', next);
    };

    const pickBannerImage = (index: number, file: File | null) =>
        setBanner(index, {
            image: file,
            preview: file ? URL.createObjectURL(file) : banners[index].preview,
        });

    const submitBanners = (event: React.FormEvent) => {
        event.preventDefault();
        bannerForm.post('/admin/settings/banners', {
            preserveScroll: true,
            forceFormData: true,
        });
    };

    const text = (key: keyof StoreSettings, title: string, hint?: string) => (
        <div>
            <label className={label}>{title}</label>
            <input
                type="text"
                value={(form.data[key] as string | null) ?? ''}
                onChange={(e) => form.setData(key, e.target.value)}
                className={field}
            />
            {hint && <p className="mt-1 text-xs text-text-muted">{hint}</p>}
            {form.errors[key] && (
                <p className="mt-1 text-xs text-red-600">{form.errors[key]}</p>
            )}
        </div>
    );

    const accounts = form.data.bank_accounts ?? [];

    const setAccount = (index: number, key: string, value: string) => {
        form.setData(
            'bank_accounts',
            accounts.map((acc, i) =>
                i === index ? { ...acc, [key]: value } : acc,
            ),
        );
    };

    const addAccount = () =>
        form.setData('bank_accounts', [
            ...accounts,
            { bank: '', account_number: '', account_holder: '' },
        ]);

    const removeAccount = (index: number) =>
        form.setData(
            'bank_accounts',
            accounts.filter((_, i) => i !== index),
        );

    const number = (key: keyof StoreSettings, title: string, hint?: string) => (
        <div>
            <label className={label}>{title}</label>
            <input
                type="number"
                value={String(form.data[key] ?? '')}
                onChange={(e) => form.setData(key, Number(e.target.value))}
                className={field}
            />
            {hint && <p className="mt-1 text-xs text-text-muted">{hint}</p>}
            {form.errors[key] && (
                <p className="mt-1 text-xs text-red-600">{form.errors[key]}</p>
            )}
        </div>
    );

    /** Kelas wrapper isi tab: grid 2 kolom saat aktif, disembunyikan saat tidak. */
    const pane = (id: TabId) =>
        tab === id ? 'grid gap-6 lg:grid-cols-2' : 'hidden';

    return (
        <>
            <Head title="Pengaturan" />

            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <h1 className="font-display text-2xl font-medium text-navy">
                    Pengaturan Toko
                </h1>

                {flash?.success && (
                    <p className="border border-navy bg-navy/5 px-4 py-2 text-sm text-navy">
                        {flash.success}
                    </p>
                )}

                {/* Navigasi tab — kelompokkan kartu agar tidak menumpuk */}
                <div className="flex flex-wrap gap-1 border-b border-border-subtle">
                    {TABS.map((t) => (
                        <button
                            key={t.id}
                            type="button"
                            onClick={() => setTab(t.id)}
                            className={`-mb-px border-b-2 px-4 py-2 text-xs font-medium tracking-[0.14em] uppercase transition-colors ${
                                tab === t.id
                                    ? 'border-navy text-navy'
                                    : 'border-transparent text-text-muted hover:text-text-primary'
                            }`}
                        >
                            {t.label}
                        </button>
                    ))}
                </div>

                {/* Branding — form terpisah karena melibatkan unggah berkas */}
                <form
                    onSubmit={submitBranding}
                    className={
                        tab === 'branding' ? 'flex flex-col gap-6' : 'hidden'
                    }
                >
                    <Section title="Branding (Nama, Logo & Favicon)">
                        <div>
                            <label className={label}>Nama Brand</label>
                            <input
                                type="text"
                                value={brandingForm.data.brand_name}
                                onChange={(e) =>
                                    brandingForm.setData(
                                        'brand_name',
                                        e.target.value,
                                    )
                                }
                                className={field}
                            />
                            <p className="mt-1 text-xs text-text-muted">
                                Tampil di header, footer, sidebar admin, dan
                                judul tab.
                            </p>
                            {brandingForm.errors.brand_name && (
                                <p className="mt-1 text-xs text-red-600">
                                    {brandingForm.errors.brand_name}
                                </p>
                            )}
                        </div>

                        <div className="grid gap-4 sm:grid-cols-2">
                            <div>
                                <label className={label}>Logo</label>
                                {branding.logo_url && (
                                    <img
                                        src={branding.logo_url}
                                        alt="Logo saat ini"
                                        className="mt-2 h-12 w-auto border border-border-subtle bg-surface-muted p-1"
                                    />
                                )}
                                <input
                                    type="file"
                                    accept=".png,.jpg,.jpeg,.webp"
                                    onChange={(e) =>
                                        brandingForm.setData(
                                            'logo',
                                            e.target.files?.[0] ?? null,
                                        )
                                    }
                                    className={`mt-2 ${fileInputClass}`}
                                />
                                <p className="mt-1 text-xs text-text-muted">
                                    PNG/JPG/WEBP, maks 2 MB. Kosongkan = pakai
                                    tulisan nama brand.
                                </p>
                                {branding.logo_url && (
                                    <label className="mt-2 flex items-center gap-2 text-xs text-text-primary">
                                        <input
                                            type="checkbox"
                                            checked={
                                                brandingForm.data.remove_logo
                                            }
                                            onChange={(e) =>
                                                brandingForm.setData(
                                                    'remove_logo',
                                                    e.target.checked,
                                                )
                                            }
                                            className="accent-navy"
                                        />
                                        Hapus logo
                                    </label>
                                )}
                                {brandingForm.errors.logo && (
                                    <p className="mt-1 text-xs text-red-600">
                                        {brandingForm.errors.logo}
                                    </p>
                                )}
                            </div>

                            <div>
                                <label className={label}>Favicon</label>
                                {branding.favicon_url && (
                                    <img
                                        src={branding.favicon_url}
                                        alt="Favicon saat ini"
                                        className="mt-2 size-8 border border-border-subtle bg-surface-muted p-1"
                                    />
                                )}
                                <input
                                    type="file"
                                    accept=".png,.ico"
                                    onChange={(e) =>
                                        brandingForm.setData(
                                            'favicon',
                                            e.target.files?.[0] ?? null,
                                        )
                                    }
                                    className={`mt-2 ${fileInputClass}`}
                                />
                                <p className="mt-1 text-xs text-text-muted">
                                    PNG/ICO, maks 512 KB. Ikon di tab browser.
                                </p>
                                {branding.favicon_url && (
                                    <label className="mt-2 flex items-center gap-2 text-xs text-text-primary">
                                        <input
                                            type="checkbox"
                                            checked={
                                                brandingForm.data.remove_favicon
                                            }
                                            onChange={(e) =>
                                                brandingForm.setData(
                                                    'remove_favicon',
                                                    e.target.checked,
                                                )
                                            }
                                            className="accent-navy"
                                        />
                                        Hapus favicon
                                    </label>
                                )}
                                {brandingForm.errors.favicon && (
                                    <p className="mt-1 text-xs text-red-600">
                                        {brandingForm.errors.favicon}
                                    </p>
                                )}
                            </div>
                        </div>
                    </Section>

                    <Section title="SEO & Pratinjau Share (Open Graph)">
                        <p className="text-xs text-text-muted">
                            Mengatur judul, deskripsi, dan gambar yang muncul
                            saat link toko dibagikan (WhatsApp, Instagram, dll)
                            serta di hasil pencarian Google.
                        </p>

                        <div>
                            <label className={label}>Judul Share</label>
                            <input
                                type="text"
                                value={brandingForm.data.seo_title}
                                onChange={(e) =>
                                    brandingForm.setData(
                                        'seo_title',
                                        e.target.value,
                                    )
                                }
                                className={field}
                                maxLength={70}
                            />
                            <p className="mt-1 text-xs text-text-muted">
                                Kosongkan = pakai nama brand. Maks 70 karakter.
                            </p>
                            {brandingForm.errors.seo_title && (
                                <p className="mt-1 text-xs text-red-600">
                                    {brandingForm.errors.seo_title}
                                </p>
                            )}
                        </div>

                        <div>
                            <label className={label}>Deskripsi Share</label>
                            <textarea
                                value={brandingForm.data.seo_meta_description}
                                onChange={(e) =>
                                    brandingForm.setData(
                                        'seo_meta_description',
                                        e.target.value,
                                    )
                                }
                                className={field}
                                rows={3}
                                maxLength={200}
                            />
                            <p className="mt-1 text-xs text-text-muted">
                                ±1–2 kalimat. Maks 200 karakter.
                            </p>
                            {brandingForm.errors.seo_meta_description && (
                                <p className="mt-1 text-xs text-red-600">
                                    {brandingForm.errors.seo_meta_description}
                                </p>
                            )}
                        </div>

                        <div>
                            <label className={label}>Gambar Share</label>
                            {branding.share_image_url && (
                                <img
                                    src={branding.share_image_url}
                                    alt="Gambar share saat ini"
                                    className="mt-2 h-28 w-auto border border-border-subtle bg-surface-muted p-1"
                                />
                            )}
                            <input
                                type="file"
                                accept=".png,.jpg,.jpeg,.webp"
                                onChange={(e) =>
                                    brandingForm.setData(
                                        'share_image',
                                        e.target.files?.[0] ?? null,
                                    )
                                }
                                className={`mt-2 ${fileInputClass}`}
                            />
                            <p className="mt-1 text-xs text-text-muted">
                                PNG/JPG/WEBP, ideal 1200×630 px, maks 2 MB.
                                Kosong = pakai logo (bila ada).
                            </p>
                            {branding.share_image_url && (
                                <label className="mt-2 flex items-center gap-2 text-xs text-text-primary">
                                    <input
                                        type="checkbox"
                                        checked={
                                            brandingForm.data.remove_share_image
                                        }
                                        onChange={(e) =>
                                            brandingForm.setData(
                                                'remove_share_image',
                                                e.target.checked,
                                            )
                                        }
                                        className="accent-navy"
                                    />
                                    Hapus gambar share
                                </label>
                            )}
                            {brandingForm.errors.share_image && (
                                <p className="mt-1 text-xs text-red-600">
                                    {brandingForm.errors.share_image}
                                </p>
                            )}
                        </div>
                    </Section>

                    <Button type="submit" disabled={brandingForm.processing}>
                        {brandingForm.processing
                            ? 'Menyimpan…'
                            : 'Simpan Branding'}
                    </Button>
                </form>

                {/* Banner Hero — carousel halaman depan. Form terpisah (unggah berkas). */}
                <form
                    onSubmit={submitBanners}
                    className={
                        tab === 'banner' ? 'flex flex-col gap-6' : 'hidden'
                    }
                >
                    <Section title="Banner Hero (Carousel Halaman Depan)">
                        <p className="text-xs text-text-muted">
                            Gambar yang tampil berganti otomatis di bagian atas
                            halaman depan. Ukuran ideal 1600×600 piksel (rasio
                            16:6), maks 4 MB. Gambar yang diunggah otomatis
                            dipaskan ke rasio ini (bagian tengah dipakai), jadi
                            tak perlu memotong sendiri. Urutan dari atas ke
                            bawah = urutan tampil. Kosongkan semua = pakai hero
                            brand bawaan.
                        </p>

                        {banners.length === 0 && (
                            <p className="text-xs text-text-muted">
                                Belum ada banner. Tambahkan minimal satu untuk
                                mengaktifkan carousel.
                            </p>
                        )}

                        {banners.map((banner, i) => {
                            const imgError =
                                bannerForm.errors[
                                    `banners.${i}.image` as keyof typeof bannerForm.errors
                                ];
                            const linkError =
                                bannerForm.errors[
                                    `banners.${i}.link` as keyof typeof bannerForm.errors
                                ];

                            return (
                                <div
                                    key={i}
                                    className="space-y-3 border border-border-subtle p-3"
                                >
                                    <div className="flex items-center justify-between">
                                        <span className={label}>
                                            Banner {i + 1}
                                        </span>
                                        <div className="flex items-center gap-2">
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    moveBanner(i, -1)
                                                }
                                                disabled={i === 0}
                                                aria-label="Naikkan urutan"
                                                className="px-2 py-1 text-xs text-navy disabled:opacity-30"
                                            >
                                                ↑
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => moveBanner(i, 1)}
                                                disabled={
                                                    i === banners.length - 1
                                                }
                                                aria-label="Turunkan urutan"
                                                className="px-2 py-1 text-xs text-navy disabled:opacity-30"
                                            >
                                                ↓
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => removeBanner(i)}
                                                className="px-2 py-1 text-xs font-medium tracking-[0.1em] text-red-600 uppercase hover:underline"
                                            >
                                                Hapus
                                            </button>
                                        </div>
                                    </div>

                                    {banner.preview && (
                                        <img
                                            src={banner.preview}
                                            alt={`Pratinjau banner ${i + 1}`}
                                            className="aspect-[16/6] w-full border border-border-subtle bg-surface-muted object-cover"
                                        />
                                    )}

                                    <div>
                                        <label className={label}>
                                            Gambar Banner
                                        </label>
                                        <input
                                            type="file"
                                            accept=".png,.jpg,.jpeg,.webp"
                                            onChange={(e) =>
                                                pickBannerImage(
                                                    i,
                                                    e.target.files?.[0] ?? null,
                                                )
                                            }
                                            className={`mt-1 ${fileInputClass}`}
                                        />
                                        {imgError && (
                                            <p className="mt-1 text-xs text-red-600">
                                                {imgError}
                                            </p>
                                        )}
                                    </div>

                                    <div>
                                        <label className={label}>
                                            Link Tujuan (opsional)
                                        </label>
                                        <input
                                            type="text"
                                            value={banner.link}
                                            onChange={(e) =>
                                                setBanner(i, {
                                                    link: e.target.value,
                                                })
                                            }
                                            placeholder="/katalog atau https://…"
                                            className={field}
                                        />
                                        <p className="mt-1 text-xs text-text-muted">
                                            Kosong = banner tidak bisa diklik.
                                            Diawali “/” = halaman dalam toko;
                                            “https://…” = situs luar.
                                        </p>
                                        {linkError && (
                                            <p className="mt-1 text-xs text-red-600">
                                                {linkError}
                                            </p>
                                        )}
                                    </div>
                                </div>
                            );
                        })}

                        <button
                            type="button"
                            onClick={addBanner}
                            className="border border-navy px-3 py-2 text-xs font-medium tracking-[0.1em] text-navy uppercase transition-colors hover:bg-navy hover:text-white"
                        >
                            + Tambah Banner
                        </button>
                    </Section>

                    <Button type="submit" disabled={bannerForm.processing}>
                        {bannerForm.processing ? 'Menyimpan…' : 'Simpan Banner'}
                    </Button>
                </form>

                {/* Pengaturan lain (teks) — satu form, dikelompokkan per tab */}
                <form
                    onSubmit={submit}
                    className={
                        tab === 'branding' || tab === 'banner'
                            ? 'hidden'
                            : 'flex flex-col gap-6'
                    }
                >
                    <div className={pane('pembayaran')}>
                        <Section title="Rekening Pembayaran">
                            {accounts.length === 0 && (
                                <p className="text-xs text-text-muted">
                                    Belum ada rekening. Tambahkan minimal satu
                                    agar pelanggan bisa membayar.
                                </p>
                            )}
                            {accounts.map((acc, i) => (
                                <div
                                    key={i}
                                    className="space-y-2 border border-border-subtle p-3"
                                >
                                    <div className="flex items-center justify-between">
                                        <span className={label}>
                                            Rekening {i + 1}
                                        </span>
                                        <button
                                            type="button"
                                            onClick={() => removeAccount(i)}
                                            className="text-xs font-medium text-red-600 hover:underline"
                                        >
                                            Hapus
                                        </button>
                                    </div>
                                    <input
                                        type="text"
                                        value={acc.bank}
                                        onChange={(e) =>
                                            setAccount(
                                                i,
                                                'bank',
                                                e.target.value,
                                            )
                                        }
                                        placeholder="Nama Bank (mis. BCA)"
                                        className={field}
                                    />
                                    <input
                                        type="text"
                                        value={acc.account_number}
                                        onChange={(e) =>
                                            setAccount(
                                                i,
                                                'account_number',
                                                e.target.value,
                                            )
                                        }
                                        placeholder="Nomor Rekening"
                                        className={field}
                                    />
                                    <input
                                        type="text"
                                        value={acc.account_holder}
                                        onChange={(e) =>
                                            setAccount(
                                                i,
                                                'account_holder',
                                                e.target.value,
                                            )
                                        }
                                        placeholder="Atas Nama"
                                        className={field}
                                    />
                                </div>
                            ))}
                            <button
                                type="button"
                                onClick={addAccount}
                                className="border border-navy px-3 py-2 text-xs font-medium tracking-[0.1em] text-navy uppercase transition-colors hover:bg-navy hover:text-white"
                            >
                                + Tambah Rekening
                            </button>
                        </Section>

                        <Section title="Pesanan & Pembayaran">
                            {number(
                                'payment_deadline_hours',
                                'Batas Bayar (jam)',
                                'Pesanan otomatis dibatalkan jika lewat.',
                            )}
                            {number(
                                'auto_complete_days',
                                'Auto Selesai (hari setelah dikirim)',
                            )}
                        </Section>

                        <Section title="Pembayaran Otomatis (DOKU)">
                            <div>
                                <label className={label}>Mode</label>
                                <select
                                    value={form.data.doku_mode ?? 'sandbox'}
                                    onChange={(e) =>
                                        form.setData(
                                            'doku_mode',
                                            e.target.value,
                                        )
                                    }
                                    className={field}
                                >
                                    <option value="sandbox">
                                        Sandbox (uji coba)
                                    </option>
                                    <option value="production">
                                        Production (transaksi asli)
                                    </option>
                                </select>
                                {form.errors.doku_mode && (
                                    <p className="mt-1 text-xs text-red-600">
                                        {form.errors.doku_mode}
                                    </p>
                                )}
                            </div>
                            <SecretField
                                title="Client ID DOKU"
                                value={form.data.doku_client_id}
                                onChange={(v) =>
                                    form.setData('doku_client_id', v)
                                }
                                error={form.errors.doku_client_id}
                                hint="Dari Merchant Administration DOKU. Kosong = pembayaran belum aktif (halaman konfirmasi checkout tampil error)."
                            />
                            <SecretField
                                title="Secret Key DOKU"
                                value={form.data.doku_secret_key}
                                onChange={(v) =>
                                    form.setData('doku_secret_key', v)
                                }
                                error={form.errors.doku_secret_key}
                                hint="Dipakai menandatangani (signature) request & memverifikasi notifikasi pembayaran."
                            />
                            <p className="border border-border-subtle bg-surface-muted px-3 py-2 text-xs text-text-muted">
                                URL notifikasi (webhook) untuk didaftarkan di
                                dashboard DOKU:{' '}
                                <span className="font-medium text-text-primary">
                                    &lt;domain&gt;/webhooks/doku
                                </span>
                            </p>
                        </Section>
                    </div>

                    <div className={pane('pengiriman')}>
                        <Section title="Gudang Asal Pengiriman">
                            {text(
                                'origin_address',
                                'Alamat Gudang',
                                'Alamat lengkap titik penjemputan. Wajib diisi agar resi bisa dibuat.',
                            )}
                            {text(
                                'origin_postal_code',
                                'Kode Pos Gudang',
                                'Dipakai untuk menghitung ongkir & membuat resi. Cara serah paket (dijemput/antar gerai) ditentukan otomatis mengikuti kurir.',
                            )}
                            {text(
                                'origin_latitude',
                                'Latitude Gudang',
                                'Wajib untuk kurir Lion Parcel. Buka Google Maps, klik kanan titik gudang, klik angka koordinat untuk menyalin. Angka pertama adalah latitude (mis. -6.137800).',
                            )}
                            {text(
                                'origin_longitude',
                                'Longitude Gudang',
                                'Angka kedua dari koordinat Google Maps (mis. 106.782600). Isi keduanya memakai titik desimal, bukan koma.',
                            )}
                        </Section>

                        <Section title="Pengiriman (Biteship)">
                            <SecretField
                                title="API Key Biteship"
                                value={form.data.biteship_api_key}
                                onChange={(v) =>
                                    form.setData('biteship_api_key', v)
                                }
                                error={form.errors.biteship_api_key}
                                hint="Dari dashboard Biteship. Kosong = ongkir pakai tarif simulasi."
                            />
                            {text(
                                'biteship_couriers',
                                'Kurir Aktif',
                                'Kode kurir dipisah koma, mis. jne,jnt,sicepat,anteraja,lion',
                            )}
                            {text(
                                'biteship_shipper_name',
                                'Nama Pengirim (Gudang)',
                                'Dipakai sebagai kontak penjemputan paket. Wajib untuk membuat resi.',
                            )}
                            {text(
                                'biteship_shipper_phone',
                                'No. HP Pengirim',
                                'No. HP yang dihubungi kurir saat menjemput. Wajib untuk membuat resi.',
                            )}
                            <SecretField
                                title="Token Webhook Biteship"
                                value={form.data.biteship_webhook_token}
                                onChange={(v) =>
                                    form.setData('biteship_webhook_token', v)
                                }
                                error={form.errors.biteship_webhook_token}
                                hint="Token rahasia agar status pengiriman diperbarui otomatis. Isi nilai yang sama di dashboard Biteship, dengan URL webhook: <domain>/webhooks/biteship. Kosong = update status manual."
                            />
                            <BiteshipBalance />
                        </Section>
                    </div>

                    <div className={pane('membership')}>
                        <Section title="Junso Club & Ongkir">
                            <label className="flex items-center gap-2 text-sm text-text-primary">
                                <input
                                    type="checkbox"
                                    checked={
                                        form.data
                                            .free_shipping_first_order_enabled
                                    }
                                    onChange={(e) =>
                                        form.setData(
                                            'free_shipping_first_order_enabled',
                                            e.target.checked,
                                        )
                                    }
                                    className="accent-navy"
                                />
                                Aktifkan gratis ongkir pesanan pertama
                            </label>
                            {number(
                                'points_rupiah_per_point',
                                'Rupiah per 1 Poin',
                                'mis. 10000 = 1 poin tiap Rp 10.000.',
                            )}
                            {number(
                                'member_discount_threshold',
                                'Ambang Diskon Member (Rp)',
                                'Diskon aktif bila subtotal melebihi nilai ini.',
                            )}
                            {number(
                                'member_discount_percent',
                                'Besaran Diskon Member (%)',
                            )}
                        </Section>

                        <Section title="Junso Skin Club (Berbayar)">
                            {number(
                                'membership_fee',
                                'Iuran Keanggotaan (Rp)',
                                'Iuran sekali untuk satu periode keanggotaan.',
                            )}
                            {number(
                                'membership_duration_months',
                                'Masa Berlaku (bulan)',
                                'mis. 12 = berlaku 1 tahun sejak diaktifkan.',
                            )}
                            {text(
                                'membership_benefit_text',
                                'Teks Benefit',
                                'mis. Gratis facewash senilai Rp279.000.',
                            )}
                            {text('membership_bank', 'Bank Tujuan Iuran')}
                            {text(
                                'membership_account_number',
                                'No. Rekening Iuran',
                            )}
                            {text(
                                'membership_account_holder',
                                'Atas Nama Rekening',
                            )}
                            <label className="flex items-center gap-2 text-sm text-text-primary">
                                <input
                                    type="checkbox"
                                    checked={
                                        form.data
                                            .membership_facewash_promo_enabled
                                    }
                                    onChange={(e) =>
                                        form.setData(
                                            'membership_facewash_promo_enabled',
                                            e.target.checked,
                                        )
                                    }
                                    className="accent-navy"
                                />
                                Aktifkan promo facewash gratis (ongkir dihitung
                                & ditambahkan ke total bayar)
                            </label>
                            <label className="flex items-center gap-2 text-sm text-text-primary">
                                <input
                                    type="checkbox"
                                    checked={
                                        form.data
                                            .membership_facewash_free_shipping_enabled
                                    }
                                    onChange={(e) =>
                                        form.setData(
                                            'membership_facewash_free_shipping_enabled',
                                            e.target.checked,
                                        )
                                    }
                                    className="accent-navy"
                                />
                                Ongkir facewash gratis (ditanggung Junso, tidak
                                dibebankan ke member; kurir tetap dihitung
                                untuk cetak resi)
                            </label>
                            {number(
                                'membership_facewash_weight_grams',
                                'Berat Facewash (gram)',
                                'Dipakai hitung ongkir kirim facewash gratis ke alamat member.',
                            )}
                        </Section>
                    </div>

                    <div className={pane('konten')}>
                        <Section title="Banner Pengumuman">
                            <label className="flex items-center gap-2 text-sm text-text-primary">
                                <input
                                    type="checkbox"
                                    checked={form.data.announcement_enabled}
                                    onChange={(e) =>
                                        form.setData(
                                            'announcement_enabled',
                                            e.target.checked,
                                        )
                                    }
                                    className="accent-navy"
                                />
                                Tampilkan banner di atas header
                            </label>
                            {text(
                                'announcement_text',
                                'Teks Banner',
                                'mis. Free Shipping on First Order. Kosongkan untuk menyembunyikan.',
                            )}
                        </Section>

                        <Section title="Kontak">
                            {text(
                                'whatsapp_number',
                                'Nomor WhatsApp CS',
                                'Format 62xxx (tanpa tanda +).',
                            )}
                            {text(
                                'admin_notification_email',
                                'Email Notifikasi Pesanan Baru',
                                'Tujuan email saat ada pesanan masuk. Kosongkan untuk memakai default customercare@junso.id.',
                            )}
                        </Section>
                    </div>

                    <div className={pane('integrasi')}>
                        <Section title="Analytics">
                            {text(
                                'analytics_ga4_id',
                                'Google Analytics 4 (Measurement ID)',
                                'mis. G-XXXXXXXXXX. Kosongkan untuk menonaktifkan.',
                            )}
                            {text(
                                'analytics_meta_pixel_id',
                                'Meta Pixel ID',
                                'Hanya angka. Kosongkan untuk menonaktifkan.',
                            )}
                        </Section>

                        <Section title="Email (SMTP)">
                            {text(
                                'mail_host',
                                'SMTP Host',
                                'Kosongkan untuk memakai pengaturan dari server (.env).',
                            )}
                            {number(
                                'mail_port',
                                'SMTP Port',
                                'mis. 587 (TLS) / 465 (SSL).',
                            )}
                            {text('mail_username', 'Username')}
                            {text('mail_password', 'Password')}
                            <div>
                                <label className={label}>Enkripsi</label>
                                <select
                                    value={form.data.mail_encryption ?? ''}
                                    onChange={(e) =>
                                        form.setData(
                                            'mail_encryption',
                                            e.target.value || null,
                                        )
                                    }
                                    className={field}
                                >
                                    <option value="">Tidak ada</option>
                                    <option value="tls">TLS</option>
                                    <option value="ssl">SSL</option>
                                </select>
                                {form.errors.mail_encryption && (
                                    <p className="mt-1 text-xs text-red-600">
                                        {form.errors.mail_encryption}
                                    </p>
                                )}
                            </div>
                            {text('mail_from_address', 'Email Pengirim (From)')}
                            {text('mail_from_name', 'Nama Pengirim (From)')}
                        </Section>
                    </div>

                    <div>
                        <Button type="submit" disabled={form.processing}>
                            {form.processing
                                ? 'Menyimpan…'
                                : 'Simpan Pengaturan'}
                        </Button>
                    </div>
                </form>
            </div>
        </>
    );
}

function Section({
    title,
    children,
}: {
    title: string;
    children: React.ReactNode;
}) {
    return (
        <section className="space-y-4 rounded-xl border border-border-subtle bg-surface p-5">
            <p className="text-[12px] font-medium tracking-[0.18em] text-navy uppercase">
                {title}
            </p>
            {children}
        </section>
    );
}

AdminSettings.layout = {
    breadcrumbs: [
        { title: 'Dashboard', href: dashboard() },
        { title: 'Pengaturan', href: settingsRoute() },
    ],
};
