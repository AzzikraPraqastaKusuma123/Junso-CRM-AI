import Autoplay from 'embla-carousel-autoplay';
import useEmblaCarousel from 'embla-carousel-react';
import { useCallback, useEffect, useState } from 'react';
import SectionHeader from '@/components/store/section-header';
import type { Testimonial } from '@/types/shop';

/**
 * Section testimoni pelanggan (before/after). Brand-agnostic: judul & data
 * datang dari props. Bila lebih dari 3 testimoni, berubah jadi slider ala
 * marketplace: auto-slide, panah prev/next muncul saat hover, dot indikator.
 * 3 atau kurang ditampilkan sebagai grid statis.
 */
export default function TestimonialSection({
    testimonials,
    eyebrow = 'Testimoni',
    title = 'Cerita Pelanggan',
}: {
    testimonials: Testimonial[];
    eyebrow?: string;
    title?: string;
}) {
    if (testimonials.length === 0) {
        return null;
    }

    const isSlider = testimonials.length > 3;

    return (
        <section className="bg-surface-muted py-16 md:py-20">
            <div className="mx-auto w-full max-w-7xl px-4 md:px-6 lg:px-12">
                <SectionHeader eyebrow={eyebrow} title={title} align="center" />

                <div className="mt-12">
                    {isSlider ? (
                        <TestimonialSlider testimonials={testimonials} />
                    ) : (
                        <div className="grid gap-10 md:grid-cols-3">
                            {testimonials.map((item) => (
                                <TestimonialCard key={item.id} item={item} />
                            ))}
                        </div>
                    )}
                </div>
            </div>
        </section>
    );
}

function TestimonialSlider({ testimonials }: { testimonials: Testimonial[] }) {
    const [emblaRef, emblaApi] = useEmblaCarousel(
        { loop: true, align: 'start' },
        [
            Autoplay({
                delay: 5000,
                stopOnInteraction: false,
                stopOnMouseEnter: true,
            }),
        ],
    );
    const [selected, setSelected] = useState(0);

    const scrollPrev = useCallback(() => emblaApi?.scrollPrev(), [emblaApi]);
    const scrollNext = useCallback(() => emblaApi?.scrollNext(), [emblaApi]);
    const scrollTo = useCallback(
        (index: number) => emblaApi?.scrollTo(index),
        [emblaApi],
    );

    useEffect(() => {
        if (!emblaApi) {
            return;
        }

        const onSelect = () => setSelected(emblaApi.selectedScrollSnap());

        emblaApi.on('select', onSelect).on('reInit', onSelect);

        return () => {
            emblaApi.off('select', onSelect).off('reInit', onSelect);
        };
    }, [emblaApi]);

    // Jumlah dot = jumlah "halaman" geser (dibaca saat render, ikut berubah
    // pada reInit lewat re-render yang dipicu onSelect). Hindari setState dalam
    // effect agar tidak memicu cascading render.
    const snaps = emblaApi ? emblaApi.scrollSnapList() : [];

    return (
        <div className="group relative">
            <div ref={emblaRef} className="overflow-hidden">
                <div className="-mx-4 flex">
                    {testimonials.map((item) => (
                        <div
                            key={item.id}
                            className="min-w-0 flex-[0_0_100%] px-4 md:flex-[0_0_50%] lg:flex-[0_0_33.333%]"
                        >
                            <TestimonialCard item={item} />
                        </div>
                    ))}
                </div>
            </div>

            {/* Panah prev/next — tersembunyi, muncul saat hover (desktop). */}
            <ArrowButton
                side="left"
                onClick={scrollPrev}
                label="Testimoni sebelumnya"
            />
            <ArrowButton
                side="right"
                onClick={scrollNext}
                label="Testimoni berikutnya"
            />

            {/* Dot indikator */}
            <div className="mt-8 flex justify-center gap-1.5">
                {snaps.map((_, index) => (
                    <button
                        key={index}
                        type="button"
                        aria-label={`Ke testimoni ${index + 1}`}
                        aria-current={index === selected}
                        onClick={() => scrollTo(index)}
                        className={`h-1.5 rounded-full transition-all ${
                            index === selected
                                ? 'w-5 bg-navy'
                                : 'w-1.5 bg-navy/30 hover:bg-navy/50'
                        }`}
                    />
                ))}
            </div>
        </div>
    );
}

function TestimonialCard({ item }: { item: Testimonial }) {
    return (
        <figure className="flex h-full flex-col">
            <div className="grid grid-cols-2 gap-3">
                <TestimonialPhoto url={item.before_url} />
                <TestimonialPhoto url={item.after_url} />
            </div>

            {item.product_caption && (
                <figcaption className="mt-3 text-[11px] text-text-muted italic">
                    *{item.product_caption}
                </figcaption>
            )}

            <blockquote className="mt-5 text-center text-sm leading-relaxed text-text-primary">
                &ldquo;{item.quote}&rdquo;
            </blockquote>

            <p className="mt-5 text-center text-[12px] font-medium tracking-[0.08em] text-text-muted">
                -{item.author}
            </p>
        </figure>
    );
}

function TestimonialPhoto({ url }: { url: string | null }) {
    if (!url) {
        return (
            <div className="flex aspect-[3/4] items-center justify-center bg-border-subtle text-[10px] tracking-[0.1em] text-text-muted uppercase">
                Foto menyusul
            </div>
        );
    }

    return (
        <img
            src={url}
            alt=""
            loading="lazy"
            className="aspect-[3/4] w-full object-cover"
        />
    );
}

function ArrowButton({
    side,
    onClick,
    label,
}: {
    side: 'left' | 'right';
    onClick: () => void;
    label: string;
}) {
    return (
        <button
            type="button"
            aria-label={label}
            onClick={onClick}
            className={`absolute top-[34%] z-10 flex h-9 w-9 -translate-y-1/2 items-center justify-center rounded-full bg-white/90 text-navy opacity-0 shadow-sm transition-opacity group-hover:opacity-100 hover:bg-white focus:opacity-100 ${
                side === 'left' ? '-left-2 lg:-left-4' : '-right-2 lg:-right-4'
            }`}
        >
            <svg
                width="18"
                height="18"
                viewBox="0 0 24 24"
                fill="none"
                aria-hidden="true"
            >
                <path
                    d={side === 'left' ? 'M15 18l-6-6 6-6' : 'M9 6l6 6-6 6'}
                    stroke="currentColor"
                    strokeWidth="2"
                    strokeLinecap="round"
                    strokeLinejoin="round"
                />
            </svg>
        </button>
    );
}
