import { Head, Link, usePage } from '@inertiajs/react';
import heroProducts from '@/assets/junso-all-product.webp';
import memberCard from '@/assets/member-card.webp';
import labPhoto from '@/assets/product-laboratory.webp';
import CategoryShortcuts from '@/components/store/category-shortcuts';
import type { ShortcutCategory } from '@/components/store/category-shortcuts';
import HeroCarousel from '@/components/store/hero-carousel';
import type { HeroBanner } from '@/components/store/hero-carousel';
import ProductCard from '@/components/store/product-card';
import ProductPhoto from '@/components/store/product-photo';
import SectionHeader from '@/components/store/section-header';
import { StoreButtonLink } from '@/components/store/store-button';
import TestimonialSection from '@/components/store/testimonial-section';
import { club, register, shop } from '@/routes';
import { show } from '@/routes/products';
import type {
    ShopProductCard,
    StoreSharedProps,
    Testimonial,
} from '@/types/shop';

const container = 'mx-auto w-full max-w-7xl px-4 md:px-6 lg:px-12';

/**
 * Tiga langkah pemakaian — meneruskan section "Three Steps" site lama.
 * Produk tiap langkah dicari dari lineup berdasarkan slug kategori.
 */
const steps = [
    {
        number: '01',
        name: 'Cleanse',
        categorySlug: 'face-cleanser',
        description:
            'Bersihkan minyak berlebih dan residu polusi tanpa membuat kulit ketarik.',
    },
    {
        number: '02',
        name: 'Treat',
        categorySlug: 'toner-serum',
        description:
            'Rawat kulit secara terarah, kontrol minyak dan bantu redakan jerawat.',
    },
    {
        number: '03',
        name: 'Protect',
        categorySlug: 'sunscreen',
        description:
            'Lindungi kulit dari paparan UVA/UVB setiap hari, tanpa rasa lengket.',
    },
];

export default function Home({
    lineup,
    heroBanners,
    categories,
    testimonials,
}: {
    lineup: ShopProductCard[];
    heroBanners: HeroBanner[];
    categories: ShortcutCategory[];
    testimonials: Testimonial[];
}) {
    const { auth } = usePage<StoreSharedProps>().props;

    return (
        <>
            <Head title="Skincare Pria Presisi">
                <meta
                    name="description"
                    content="Junso: skincare presisi untuk pria. Formula klinis, rutinitas tiga langkah sederhana: cleanse, treat, protect."
                />
            </Head>

            {/* Hero — carousel banner kelolaan admin bila ada; jika belum diisi,
                fallback ke hero brand bawaan di bawah. */}
            {heroBanners.length > 0 ? (
                <HeroCarousel banners={heroBanners} />
            ) : (
                <section className="relative overflow-hidden border-b border-border-subtle bg-surface-muted">
                    {/* Gambar produk sebagai latar: di mobile lebar penuh menempel
                        ke bawah, di desktop di sisi kanan. */}
                    <div
                        className="pointer-events-none absolute inset-0 bg-[length:100%_auto] bg-bottom bg-no-repeat md:bg-[length:auto_118%] md:bg-[right_-1rem_center]"
                        style={{ backgroundImage: `url(${heroProducts})` }}
                        aria-hidden="true"
                    />
                    {/* Scrim keterbacaan teks — vertikal dari atas (mobile),
                        horizontal dari kiri (desktop). */}
                    <div
                        className="pointer-events-none absolute inset-0 bg-gradient-to-b from-surface-muted from-45% to-transparent md:hidden"
                        aria-hidden="true"
                    />
                    <div
                        className="pointer-events-none absolute inset-0 hidden bg-gradient-to-r from-surface-muted via-surface-muted/90 to-transparent md:block"
                        aria-hidden="true"
                    />

                    <div
                        className={`relative ${container} flex min-h-[85vh] flex-col items-center pt-16 text-center md:min-h-[640px] md:flex-row md:items-center md:py-32 md:text-left`}
                    >
                        <div className="max-w-xl">
                            <p className="text-[11px] font-medium tracking-[0.18em] text-text-muted uppercase">
                                Precision Skincare for Men
                            </p>
                            <h1 className="mt-4 font-sans text-5xl text-navy md:text-7xl">
                                Junso Precision System
                            </h1>
                            <p className="mt-6 max-w-xl text-base leading-relaxed text-text-muted">
                                Every JUNSO formula is created with intention.
                                <br />
                                We focus on essential ingredients, measured
                                performance, and routines that fit naturally
                                into modern men’s lives.
                            </p>
                            <div className="mt-10 flex flex-col items-center justify-center gap-3 sm:flex-row md:justify-start">
                                <StoreButtonLink href={shop()}>
                                    Belanja Sekarang
                                </StoreButtonLink>
                                <StoreButtonLink
                                    href="#filosofi"
                                    variant="outline"
                                >
                                    Filosofi Kami
                                </StoreButtonLink>
                            </div>
                        </div>
                    </div>
                </section>
            )}

            {/* Pintasan kategori — loncat cepat ke katalog terfilter.
                Hanya tampil bila ada banner carousel; saat hero brand fallback
                yang tampil, pintasan ini disembunyikan. */}
            {heroBanners.length > 0 && (
                <CategoryShortcuts categories={categories} />
            )}

            {/* The Lineup */}
            <section className={`${container} py-20 md:py-24`}>
                <SectionHeader
                    eyebrow="The Lineup"
                    title="Lima Formula Presisi"
                    align="center"
                />
                <div className="mt-12 grid grid-cols-2 gap-x-6 gap-y-12 md:grid-cols-3 xl:grid-cols-5">
                    {lineup.map((product) => (
                        <ProductCard key={product.id} product={product} />
                    ))}
                </div>
                <div className="mt-12 text-center">
                    <Link
                        href={shop()}
                        className="text-[12px] font-medium tracking-[0.14em] text-navy uppercase underline-offset-4 hover:underline"
                    >
                        Lihat Semua Produk →
                    </Link>
                </div>
            </section>

            {/* Filosofi — foto lini produksi sebagai latar, teks putih + scrim navy */}
            <section id="filosofi" className="relative overflow-hidden bg-navy">
                <div
                    className="absolute inset-0 bg-cover bg-center"
                    style={{ backgroundImage: `url(${labPhoto})` }}
                    aria-hidden="true"
                />
                <div
                    className="absolute inset-0 bg-gradient-to-r from-navy/90 via-navy/65 to-navy/40"
                    aria-hidden="true"
                />

                <div
                    className={`relative ${container} grid gap-10 py-24 md:grid-cols-2 md:gap-16 md:py-32`}
                >
                    <div>
                        <p className="text-[11px] font-medium tracking-[0.18em] text-white/60 uppercase">
                            Filosofi
                        </p>
                        <h2 className="mt-3 font-sans text-4xl text-white md:text-5xl">
                            Presisi, Bukan Sekadar Rutinitas
                        </h2>
                    </div>
                    <div className="space-y-5 text-base leading-relaxed text-white/80 md:pt-2">
                        <p>
                            Kulit pria menghadapi tantangan yang berbeda:
                            produksi minyak lebih tinggi, paparan luar ruang
                            lebih sering, dan waktu perawatan yang terbatas.
                            Junso dirancang dari titik itu: setiap formula
                            bekerja terarah pada masalah yang nyata.
                        </p>
                        <p>
                            Tanpa langkah berlebihan, tanpa janji berlebihan.
                            Tiga langkah sederhana dengan bahan aktif yang
                            terukur: membersihkan, merawat, dan melindungi,
                            agar kulit tetap stabil dalam ritme harian Anda.
                        </p>
                    </div>
                </div>
            </section>

            {/* Three Steps */}
            <section className={`${container} py-20 md:py-24`}>
                <SectionHeader
                    eyebrow="Three Steps"
                    title="Tiga Langkah Presisi"
                    align="center"
                />
                <div className="mt-12 grid gap-10 md:grid-cols-3">
                    {steps.map((step) => {
                        const product = lineup.find(
                            (item) => item.category?.slug === step.categorySlug,
                        );

                        return (
                            <div key={step.number}>
                                {/* Foto langkah: SATU-SATUNYA elemen rounded di storefront */}
                                <div className="aspect-square overflow-hidden rounded-3xl bg-surface-muted">
                                    <ProductPhoto
                                        image={product?.image ?? null}
                                        alt={`Langkah ${step.number}: ${step.name}`}
                                    />
                                </div>
                                <p className="mt-6 text-[11px] font-medium tracking-[0.18em] text-text-muted uppercase">
                                    Step {step.number}
                                </p>
                                <h3 className="mt-2 font-sans text-3xl text-navy">
                                    {step.name}
                                </h3>
                                <p className="mt-3 text-sm leading-relaxed text-text-muted">
                                    {step.description}
                                </p>
                                {product && (
                                    <Link
                                        href={show(product.slug)}
                                        className="mt-4 inline-block text-[12px] font-medium tracking-[0.14em] text-navy uppercase underline-offset-4 hover:underline"
                                    >
                                        {product.name} →
                                    </Link>
                                )}
                            </div>
                        );
                    })}
                </div>
            </section>

            {/* Testimoni pelanggan — kelolaan admin; slider bila > 3 entri */}
            <TestimonialSection
                testimonials={testimonials}
                title="Testimoni Junso Skincare"
            />

            {/* CTA Junso Club */}
            <section className="overflow-hidden bg-navy">
                <div
                    className={`${container} grid items-center gap-12 py-20 md:grid-cols-2 md:gap-16 md:py-24`}
                >
                    <div className="text-center md:text-left">
                        <p className="text-[11px] font-medium tracking-[0.18em] text-white/60 uppercase">
                            Junso Club
                        </p>
                        <h2 className="mt-3 font-sans text-4xl text-white md:text-5xl">
                            Join The Club
                        </h2>
                        <p className="mx-auto mt-5 max-w-xl text-base leading-relaxed text-white/80 md:mx-0">
                            Setiap akun Junso adalah member Junso Club.
                            Kumpulkan poin dari setiap transaksi dan nikmati
                            harga khusus untuk pembelian tertentu.
                        </p>
                        <div className="mt-8 flex justify-center md:justify-start">
                            {auth.user ? (
                                <StoreButtonLink href={club()} variant="white">
                                    Lihat Junso Club
                                </StoreButtonLink>
                            ) : (
                                <StoreButtonLink
                                    href={register()}
                                    variant="white"
                                >
                                    Daftar Sekarang
                                </StoreButtonLink>
                            )}
                        </div>
                    </div>

                    <div className="flex justify-center md:justify-end">
                        <img
                            src={memberCard}
                            alt="Kartu member Junso Club VIP"
                            loading="lazy"
                            className="w-full max-w-sm rotate-[-4deg] drop-shadow-2xl md:max-w-md"
                        />
                    </div>
                </div>
            </section>
        </>
    );
}
