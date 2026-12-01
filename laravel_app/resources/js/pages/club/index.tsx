import { Head, usePage } from '@inertiajs/react';
import {
    CalendarClock,
    ContactRound,
    CreditCard,
    Crown,
    Gift,
    ScanFace,
    ShieldCheck,
    Sparkles,
    Tag,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import SectionHeader from '@/components/store/section-header';
import { StoreButtonLink } from '@/components/store/store-button';
import TestimonialSection from '@/components/store/testimonial-section';
import { formatRupiah } from '@/lib/format';
import { register } from '@/routes';
import { membership as membershipRoute, points } from '@/routes/account';
import type { ClubProps } from '@/types/account';

const container = 'mx-auto w-full max-w-5xl px-4 md:px-6 lg:px-8';

export default function Club() {
    const { membership, skinClub, testimonials } = usePage<ClubProps>().props;

    const benefits: { icon: LucideIcon; title: string; body: string }[] = [
        {
            icon: CreditCard,
            title: 'Kartu Member Digital',
            body: 'Bisa diakses lewat WhatsApp atau langsung di junso.id',
        },
        {
            icon: Sparkles,
            title: 'Hak Istimewa Member Penuh',
            body: 'Diskon, akses peluncuran lebih awal, hadiah, prioritas event, dan panduan personal',
        },
        {
            icon: CalendarClock,
            title: 'Berlaku 12 Bulan',
            body: 'Keanggotaan anda aktif selama satu tahun penuh. Perpanjang sebelum masa berlaku habis.',
        },
    ];

    const perks: { icon: LucideIcon; title: string; body: string }[] = [
        {
            icon: Tag,
            title: 'Harga Khusus Member',
            body: 'Diskon hingga 20% di setiap pembelian. Karena loyalitas selalu layak dihargai.',
        },
        {
            icon: ContactRound,
            title: 'Promo & Bundling Khusus Member',
            body: 'Penawaran eksklusif dan paket bundling edisi terbatas hanya di dalam club.',
        },
        {
            icon: Gift,
            title: 'Hadiah & Reward Gratis',
            body: 'Handuk premium, parfum, merchandise, eksklusif event, dan hadiah musiman.',
        },
        {
            icon: Crown,
            title: 'Pengalaman Prioritas',
            body: 'Peluncuran produk, gathering komunitas, brand activation, dan kolaborasi mendatang.',
        },
        {
            icon: ShieldCheck,
            title: 'Uji Produk Lebih Awal',
            body: 'Member terpilih mendapat akses eksklusif mencoba formula baru Junso sebelum rilis resmi.',
        },
        {
            icon: ScanFace,
            title: 'Rekomendasi Kulit Personal',
            body: 'Panduan skincare yang disesuaikan dengan kondisi kulit, gaya hidup, dan tujuan Anda.',
        },
    ];

    return (
        <>
            <Head title="Junso Club" />

            {/* Kartu member navy */}
            <section className="bg-navy py-16 text-white md:py-24">
                <div className={container}>
                    <p className="text-[11px] font-medium tracking-[0.24em] text-white/70 uppercase">
                        Junso Club
                    </p>
                    <h1 className="mt-3 font-display text-4xl font-medium tracking-wide uppercase md:text-6xl">
                        Join The Club
                    </h1>
                    {membership ? (
                        <div className="mt-8 inline-block border border-white/30 px-6 py-5">
                            <p className="text-[11px] tracking-[0.18em] text-white/70 uppercase">
                                Halo, {membership.name}
                            </p>
                            <p className="mt-1 font-display text-3xl">
                                {membership.points_balance} Poin
                            </p>
                            <a
                                href={points().url}
                                className="mt-2 inline-block text-[11px] font-medium tracking-[0.14em] text-white uppercase underline-offset-4 hover:underline"
                            >
                                Lihat Riwayat Poin →
                            </a>
                        </div>
                    ) : (
                        <div className="mt-8">
                            <p className="max-w-lg text-sm text-white/80">
                                Daftar gratis dan nikmati poin di setiap
                                belanja, harga khusus member, serta gratis
                                ongkir pesanan pertama.
                            </p>
                            <div className="mt-6">
                                <StoreButtonLink
                                    href={register()}
                                    variant="white"
                                >
                                    Daftar Sekarang
                                </StoreButtonLink>
                            </div>
                        </div>
                    )}
                </div>
            </section>

            {/* Junso Skin Club — keanggotaan berbayar (tier VIP) */}
            {skinClub && (
                <section className={`${container} pt-16 md:pt-20`}>
                    <div className="border border-navy bg-navy/5 p-6 md:p-8">
                        <p className="text-[12px] font-medium tracking-[0.18em] text-navy uppercase">
                            Junso Skin Club · Keanggotaan VIP
                        </p>
                        {skinClub.is_member ? (
                            <>
                                <p className="mt-3 text-sm text-text-primary">
                                    🎉 Anda adalah member Junso Skin Club aktif.
                                    Lihat kartu keanggotaan Anda.
                                </p>
                                <div className="mt-5">
                                    <StoreButtonLink href={membershipRoute()}>
                                        Lihat Kartu Member
                                    </StoreButtonLink>
                                </div>
                            </>
                        ) : skinClub.status === 'pending' ? (
                            <>
                                <p className="mt-3 text-sm text-text-primary">
                                    Pendaftaran Skin Club Anda sedang menunggu
                                    verifikasi pembayaran.
                                </p>
                                <div className="mt-5">
                                    <StoreButtonLink href={membershipRoute()}>
                                        Lihat Status & Instruksi Bayar
                                    </StoreButtonLink>
                                </div>
                            </>
                        ) : (
                            <>
                                <p className="mt-3 max-w-2xl text-sm text-text-muted">
                                    Jadi member VIP dengan iuran{' '}
                                    <span className="font-semibold text-navy">
                                        {formatRupiah(skinClub.fee)}
                                    </span>{' '}
                                    berlaku {skinClub.duration_months} bulan.{' '}
                                    {skinClub.benefit_text} dan kartu
                                    keanggotaan digital.
                                </p>
                                <div className="mt-5">
                                    <StoreButtonLink href={membershipRoute()}>
                                        Gabung Skin Club
                                    </StoreButtonLink>
                                </div>
                            </>
                        )}
                    </div>
                </section>
            )}

            {/* Benefit */}
            <section className={`${container} py-16 md:py-20`}>
                <SectionHeader eyebrow="Benefit" title="Keuntungan Member" />
                <div className="mt-10 grid gap-x-8 gap-y-10 md:grid-cols-3">
                    {[...benefits, ...perks].map((benefit) => {
                        const Icon = benefit.icon;

                        return (
                            <div
                                key={benefit.title}
                                className="border-t border-border-subtle pt-5"
                            >
                                <Icon
                                    className="size-6 text-navy"
                                    strokeWidth={1.5}
                                    aria-hidden
                                />
                                <p className="mt-4 text-[12px] font-medium tracking-[0.14em] text-navy uppercase">
                                    {benefit.title}
                                </p>
                                <p className="mt-3 text-sm leading-relaxed text-text-muted">
                                    {benefit.body}
                                </p>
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
        </>
    );
}
