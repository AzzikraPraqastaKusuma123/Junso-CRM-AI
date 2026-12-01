import { Link } from '@inertiajs/react';
import Autoplay from 'embla-carousel-autoplay';
import useEmblaCarousel from 'embla-carousel-react';
import { useCallback, useEffect, useState  } from 'react';
import type {ReactNode} from 'react';

export type HeroBanner = {
    image_url: string;
    link: string | null;
};

/**
 * Carousel banner hero ala marketplace: auto-slide, panah prev/next muncul saat
 * hover, dan dot indikator. Brand-agnostic — gambar & link datang dari props
 * (dikelola admin), jadi komponen ini bisa dipakai ulang di proyek lain.
 */
export default function HeroCarousel({ banners }: { banners: HeroBanner[] }) {
    const [emblaRef, emblaApi] = useEmblaCarousel({ loop: true }, [
        Autoplay({
            delay: 5000,
            stopOnInteraction: false,
            stopOnMouseEnter: true,
        }),
    ]);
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

    if (banners.length === 0) {
return null;
}

    const single = banners.length === 1;

    return (
        <section className="bg-surface">
            <div className="mx-auto w-full max-w-7xl px-4 py-4 md:px-6 md:py-6 lg:px-12">
                <div className="group relative overflow-hidden rounded-[14px]">
                    <div ref={emblaRef} className="overflow-hidden">
                        <div className="flex">
                            {banners.map((banner, index) => (
                                <div
                                    key={index}
                                    className="relative min-w-0 flex-[0_0_100%]"
                                >
                                    <BannerLink link={banner.link}>
                                        <img
                                            src={banner.image_url}
                                            alt=""
                                            className="aspect-[16/6] w-full object-cover"
                                            loading={
                                                index === 0 ? 'eager' : 'lazy'
                                            }
                                        />
                                    </BannerLink>
                                </div>
                            ))}
                        </div>
                    </div>

                    {/* Panah prev/next — tersembunyi, muncul saat hover (desktop). */}
                    {!single && (
                        <>
                            <ArrowButton
                                side="left"
                                onClick={scrollPrev}
                                label="Banner sebelumnya"
                            />
                            <ArrowButton
                                side="right"
                                onClick={scrollNext}
                                label="Banner berikutnya"
                            />
                        </>
                    )}

                    {/* Dot indikator */}
                    {!single && (
                        <div className="absolute bottom-3 left-1/2 flex -translate-x-1/2 gap-1.5">
                            {banners.map((_, index) => (
                                <button
                                    key={index}
                                    type="button"
                                    aria-label={`Ke banner ${index + 1}`}
                                    aria-current={index === selected}
                                    onClick={() => scrollTo(index)}
                                    className={`h-1.5 rounded-full transition-all ${
                                        index === selected
                                            ? 'w-5 bg-white'
                                            : 'w-1.5 bg-white/60 hover:bg-white/80'
                                    }`}
                                />
                            ))}
                        </div>
                    )}
                </div>
            </div>
        </section>
    );
}

/** Bungkus banner dengan link bila ada: internal (/...) pakai Inertia Link. */
function BannerLink({
    link,
    children,
}: {
    link: string | null;
    children: ReactNode;
}) {
    if (!link) {
return <>{children}</>;
}

    if (link.startsWith('/')) {
        return (
            <Link href={link} className="block">
                {children}
            </Link>
        );
    }

    return (
        <a
            href={link}
            target="_blank"
            rel="noopener noreferrer"
            className="block"
        >
            {children}
        </a>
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
            className={`absolute top-1/2 z-10 flex h-9 w-9 -translate-y-1/2 items-center justify-center rounded-full bg-white/90 text-navy opacity-0 shadow-sm transition-opacity group-hover:opacity-100 hover:bg-white focus:opacity-100 ${
                side === 'left' ? 'left-3' : 'right-3'
            }`}
        >
            {side === 'left' ? (
                <svg
                    width="18"
                    height="18"
                    viewBox="0 0 24 24"
                    fill="none"
                    aria-hidden="true"
                >
                    <path
                        d="M15 18l-6-6 6-6"
                        stroke="currentColor"
                        strokeWidth="2"
                        strokeLinecap="round"
                        strokeLinejoin="round"
                    />
                </svg>
            ) : (
                <svg
                    width="18"
                    height="18"
                    viewBox="0 0 24 24"
                    fill="none"
                    aria-hidden="true"
                >
                    <path
                        d="M9 6l6 6-6 6"
                        stroke="currentColor"
                        strokeWidth="2"
                        strokeLinecap="round"
                        strokeLinejoin="round"
                    />
                </svg>
            )}
        </button>
    );
}
