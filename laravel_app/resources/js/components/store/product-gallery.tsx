import { ChevronLeft, ChevronRight, X } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';
import ProductPhoto from '@/components/store/product-photo';
import { cn } from '@/lib/utils';
import type { ShopImage } from '@/types/shop';

type GalleryImage = ShopImage & { id: number };

/**
 * Galeri foto produk: foto utama + panah next/prev + counter, thumbnail di
 * bawah, dan lightbox (perbesar) saat foto diklik dengan navigasi panah/keyboard.
 * Mengikuti design-system Junso (navy, radius 0).
 */
export default function ProductGallery({
    images,
    alt,
}: {
    images: GalleryImage[];
    alt: string;
}) {
    const count = images.length;
    const [index, setIndex] = useState(0);
    const [lightbox, setLightbox] = useState(false);

    const go = useCallback(
        (dir: number) => {
            if (count === 0) {
                return;
            }

            setIndex((i) => (i + dir + count) % count);
        },
        [count],
    );

    // Navigasi keyboard saat lightbox terbuka (← → untuk geser, Esc tutup).
    useEffect(() => {
        if (!lightbox) {
            return;
        }

        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape') {
                setLightbox(false);
            } else if (e.key === 'ArrowLeft') {
                go(-1);
            } else if (e.key === 'ArrowRight') {
                go(1);
            }
        };

        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, [lightbox, go]);

    const current = images[index] ?? null;
    const hasMultiple = count > 1;

    return (
        <div>
            {/* Foto utama */}
            <div className="relative aspect-4/5 overflow-hidden bg-surface-muted">
                <button
                    type="button"
                    onClick={() => count > 0 && setLightbox(true)}
                    aria-label="Perbesar foto"
                    className={cn(
                        'block size-full',
                        count > 0 && 'cursor-zoom-in',
                    )}
                >
                    <ProductPhoto image={current} alt={alt} />
                </button>

                {hasMultiple && (
                    <>
                        <button
                            type="button"
                            onClick={() => go(-1)}
                            aria-label="Foto sebelumnya"
                            className="absolute top-1/2 left-3 -translate-y-1/2 bg-navy/80 p-2 text-white transition-colors hover:bg-navy"
                        >
                            <ChevronLeft size={18} />
                        </button>
                        <button
                            type="button"
                            onClick={() => go(1)}
                            aria-label="Foto berikutnya"
                            className="absolute top-1/2 right-3 -translate-y-1/2 bg-navy/80 p-2 text-white transition-colors hover:bg-navy"
                        >
                            <ChevronRight size={18} />
                        </button>
                        <span className="absolute right-3 bottom-3 bg-navy/80 px-2.5 py-1 text-[11px] font-medium tracking-[0.1em] text-white">
                            {index + 1} / {count}
                        </span>
                    </>
                )}
            </div>

            {/* Thumbnail */}
            {hasMultiple && (
                <div className="mt-4 flex gap-3 overflow-x-auto pb-1">
                    {images.map((image, i) => (
                        <button
                            key={image.id}
                            type="button"
                            onClick={() => setIndex(i)}
                            aria-label={`Foto ${i + 1}`}
                            className={cn(
                                'aspect-square w-20 shrink-0 overflow-hidden bg-surface-muted transition-opacity',
                                i === index
                                    ? 'outline outline-1 outline-offset-2 outline-navy'
                                    : 'opacity-60 hover:opacity-100',
                            )}
                        >
                            <ProductPhoto
                                image={image}
                                alt={image.alt ?? alt}
                            />
                        </button>
                    ))}
                </div>
            )}

            {/* Lightbox */}
            {lightbox && current && (
                <div
                    className="fixed inset-0 z-50 flex items-center justify-center bg-navy/95 p-4"
                    onClick={() => setLightbox(false)}
                    role="dialog"
                    aria-modal="true"
                    aria-label="Pratinjau foto"
                >
                    <button
                        type="button"
                        onClick={() => setLightbox(false)}
                        aria-label="Tutup"
                        className="absolute top-4 right-4 p-2 text-white/80 transition-colors hover:text-white"
                    >
                        <X size={24} />
                    </button>

                    {hasMultiple && (
                        <>
                            <button
                                type="button"
                                onClick={(e) => {
                                    e.stopPropagation();
                                    go(-1);
                                }}
                                aria-label="Foto sebelumnya"
                                className="absolute top-1/2 left-4 -translate-y-1/2 p-3 text-white/80 transition-colors hover:text-white"
                            >
                                <ChevronLeft size={28} />
                            </button>
                            <button
                                type="button"
                                onClick={(e) => {
                                    e.stopPropagation();
                                    go(1);
                                }}
                                aria-label="Foto berikutnya"
                                className="absolute top-1/2 right-4 -translate-y-1/2 p-3 text-white/80 transition-colors hover:text-white"
                            >
                                <ChevronRight size={28} />
                            </button>
                            <span className="absolute bottom-5 left-1/2 -translate-x-1/2 text-[12px] tracking-[0.14em] text-white/80 uppercase">
                                {index + 1} / {count}
                            </span>
                        </>
                    )}

                    <img
                        src={current.url}
                        alt={current.alt ?? alt}
                        onClick={(e) => e.stopPropagation()}
                        className="max-h-[85vh] max-w-[90vw] object-contain"
                    />
                </div>
            )}
        </div>
    );
}
