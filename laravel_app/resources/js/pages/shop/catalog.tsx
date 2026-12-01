import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { Pagination } from '@/components/pagination';
import ProductCard from '@/components/store/product-card';
import SectionHeader from '@/components/store/section-header';
import { cn } from '@/lib/utils';
import { shop } from '@/routes';
import type { PaginatorLink } from '@/types';
import type { ShopCategory, ShopProductCard } from '@/types/shop';

const container = 'mx-auto w-full max-w-7xl px-4 md:px-6 lg:px-12';

type Paginated<T> = {
    data: T[];
    links: PaginatorLink[];
    last_page: number;
};

type CatalogFilters = { q: string; sort: string };

const SORT_OPTIONS: { value: string; label: string }[] = [
    { value: 'terbaru', label: 'Terbaru' },
    { value: 'nama', label: 'Nama A–Z' },
    { value: 'termurah', label: 'Harga Termurah' },
    { value: 'termahal', label: 'Harga Termahal' },
];

export default function Catalog({
    products,
    categories,
    activeCategory,
    filters,
}: {
    products: Paginated<ShopProductCard>;
    categories: ShopCategory[];
    activeCategory: string | null;
    filters: CatalogFilters;
}) {
    const [search, setSearch] = useState(filters.q);

    // Navigasi ke katalog dengan menggabungkan filter aktif; nilai kosong dibuang
    // agar URL tetap bersih. Halaman direset ke 1 saat filter berubah.
    const go = (params: Record<string, string | null>) => {
        const merged: Record<string, string> = {};
        const next = {
            category: activeCategory,
            q: filters.q,
            sort: filters.sort,
            ...params,
        };

        for (const [key, value] of Object.entries(next)) {
            if (value !== null && value !== '' && value !== 'terbaru') {
                merged[key] = value;
            }
        }

        router.get(shop().url, merged, {
            preserveScroll: true,
            preserveState: true,
        });
    };

    const pill = (active: boolean) =>
        cn(
            'border px-4 py-2 text-[11px] font-medium tracking-[0.14em] uppercase transition-colors',
            active
                ? 'border-navy bg-navy text-white'
                : 'border-border-subtle text-text-muted hover:border-navy hover:text-navy',
        );

    return (
        <>
            <Head title="Shop">
                <meta
                    name="description"
                    content="Belanja produk Junso: face cleanser, sunscreen, acne care, toner serum, dan hair cream untuk pria."
                />
            </Head>

            <section className={`${container} py-16 md:py-20`}>
                <SectionHeader eyebrow="Shop" title="Semua Produk" />

                {/* Pencarian + urutkan */}
                <div className="mt-10 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            go({ q: search.trim() });
                        }}
                        className="flex w-full max-w-sm border border-border-subtle"
                        role="search"
                    >
                        <input
                            type="search"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder="Cari produk…"
                            aria-label="Cari produk"
                            className="w-full bg-transparent px-4 py-2 text-sm text-text-primary outline-none placeholder:text-text-muted"
                        />
                        <button
                            type="submit"
                            className="bg-navy px-4 text-[11px] font-medium tracking-[0.14em] text-white uppercase transition-colors hover:bg-navy-hover"
                        >
                            Cari
                        </button>
                    </form>

                    <label className="flex items-center gap-2 text-[11px] font-medium tracking-[0.14em] text-text-muted uppercase">
                        Urutkan
                        <select
                            value={filters.sort}
                            onChange={(e) => go({ sort: e.target.value })}
                            className="border border-border-subtle bg-transparent px-3 py-2 text-sm tracking-normal text-text-primary normal-case outline-none"
                        >
                            {SORT_OPTIONS.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {option.label}
                                </option>
                            ))}
                        </select>
                    </label>
                </div>

                {/* Filter kategori sederhana (prd §5) */}
                <div className="mt-6 flex flex-wrap gap-2">
                    <button
                        type="button"
                        onClick={() => go({ category: null })}
                        className={pill(activeCategory === null)}
                    >
                        Semua
                    </button>
                    {categories.map((category) => (
                        <button
                            key={category.id}
                            type="button"
                            onClick={() => go({ category: category.slug })}
                            className={pill(activeCategory === category.slug)}
                        >
                            {category.name}
                        </button>
                    ))}
                </div>

                {products.data.length === 0 ? (
                    <p className="mt-16 text-center text-sm text-text-muted">
                        {filters.q
                            ? `Tidak ada produk yang cocok dengan "${filters.q}".`
                            : 'Belum ada produk pada kategori ini.'}
                    </p>
                ) : (
                    <>
                        <div className="mt-12 grid grid-cols-2 gap-x-6 gap-y-12 md:grid-cols-3 xl:grid-cols-5">
                            {products.data.map((product) => (
                                <ProductCard
                                    key={product.id}
                                    product={product}
                                />
                            ))}
                        </div>

                        <Pagination
                            links={products.links}
                            lastPage={products.last_page}
                            className="mt-12 justify-center"
                        />
                    </>
                )}
            </section>
        </>
    );
}
