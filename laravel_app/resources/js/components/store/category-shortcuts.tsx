import { Link } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { shop } from '@/routes';

export type ShortcutCategory = {
    id: number;
    name: string;
    slug: string;
};

const pill =
    'shrink-0 border border-border-subtle px-4 py-2 text-[11px] font-medium tracking-[0.14em] text-text-muted uppercase transition-colors hover:border-navy hover:text-navy';

/**
 * Pintasan kategori di bawah hero — loncat cepat ke katalog terfilter.
 * Brand-agnostic: kategori datang dari props. Di mobile baris bisa di-scroll
 * horizontal dengan tombol bulat prev/next; di desktop rata tengah (membungkus,
 * tanpa tombol).
 */
export default function CategoryShortcuts({
    categories,
}: {
    categories: ShortcutCategory[];
}) {
    const scrollRef = useRef<HTMLDivElement>(null);
    const [canPrev, setCanPrev] = useState(false);
    const [canNext, setCanNext] = useState(false);

    const updateArrows = useCallback(() => {
        const el = scrollRef.current;

        if (!el) {
            return;
        }

        setCanPrev(el.scrollLeft > 4);
        setCanNext(el.scrollLeft + el.clientWidth < el.scrollWidth - 4);
    }, []);

    useEffect(() => {
        const el = scrollRef.current;

        if (!el) {
            return;
        }

        // rAF: hitung kondisi awal di luar body efek (hindari setState sinkron).
        const raf = requestAnimationFrame(updateArrows);
        el.addEventListener('scroll', updateArrows, { passive: true });
        window.addEventListener('resize', updateArrows);

        return () => {
            cancelAnimationFrame(raf);
            el.removeEventListener('scroll', updateArrows);
            window.removeEventListener('resize', updateArrows);
        };
    }, [updateArrows, categories.length]);

    const scrollByDir = (dir: -1 | 1) =>
        scrollRef.current?.scrollBy({
            left: dir * Math.max(200, scrollRef.current.clientWidth * 0.7),
            behavior: 'smooth',
        });

    if (categories.length === 0) {
        return null;
    }

    return (
        <section className="bg-surface">
            <div className="relative mx-auto w-full max-w-7xl px-4 pt-2 pb-6 md:px-6 md:pb-8 lg:px-12">
                {/* Tombol bulat prev/next — hanya di layar kecil, saat ada sisa scroll */}
                {canPrev && (
                    <ScrollButton side="left" onClick={() => scrollByDir(-1)} />
                )}
                {canNext && (
                    <ScrollButton side="right" onClick={() => scrollByDir(1)} />
                )}

                <div
                    ref={scrollRef}
                    className="flex gap-2 overflow-x-auto pb-1 md:flex-wrap md:justify-center md:overflow-visible md:pb-0 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden"
                >
                    <Link href={shop().url} className={pill}>
                        Semua Produk
                    </Link>
                    {categories.map((category) => (
                        <Link
                            key={category.id}
                            href={`${shop().url}?category=${encodeURIComponent(category.slug)}`}
                            className={pill}
                        >
                            {category.name}
                        </Link>
                    ))}
                </div>
            </div>
        </section>
    );
}

function ScrollButton({
    side,
    onClick,
}: {
    side: 'left' | 'right';
    onClick: () => void;
}) {
    return (
        <button
            type="button"
            aria-label={side === 'left' ? 'Geser kiri' : 'Geser kanan'}
            onClick={onClick}
            className={`absolute top-1/2 z-10 flex h-8 w-8 -translate-y-1/2 items-center justify-center rounded-full border border-border-subtle bg-white text-navy shadow-sm transition-colors hover:bg-surface-muted md:hidden ${
                side === 'left' ? 'left-2' : 'right-2'
            }`}
        >
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true">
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
