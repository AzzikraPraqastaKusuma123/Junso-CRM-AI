import { Head, usePage } from '@inertiajs/react';
import type { PageBlock } from '@/types/admin';

type CustomPage = {
    title: string;
    slug: string;
    meta_title: string | null;
    meta_description: string | null;
    banner_url: string | null;
    blocks: PageBlock[];
};

const container = 'mx-auto w-full max-w-3xl px-4 md:px-6';

/** Tautan internal (/...) pakai navigasi biasa; eksternal buka tab baru. */
function isExternal(url: string): boolean {
    return /^https?:\/\//i.test(url);
}

function Block({ block }: { block: PageBlock }) {
    switch (block.type) {
        case 'heading':
            return block.level === 3 ? (
                <h3 className="mt-8 font-display text-xl font-medium text-navy">
                    {block.text}
                </h3>
            ) : (
                <h2 className="mt-10 font-display text-2xl font-medium text-navy md:text-3xl">
                    {block.text}
                </h2>
            );

        case 'paragraph':
            return (
                <p className="mt-4 text-base leading-relaxed whitespace-pre-line text-text-muted">
                    {block.text}
                </p>
            );

        case 'image':
            return (
                <figure className="mt-8">
                    <img
                        src={block.url}
                        alt={block.alt ?? ''}
                        className="w-full rounded-md border border-border-subtle"
                        loading="lazy"
                    />
                    {block.alt ? (
                        <figcaption className="mt-2 text-center text-xs text-text-muted">
                            {block.alt}
                        </figcaption>
                    ) : null}
                </figure>
            );

        case 'button':
            return (
                <div className="mt-8">
                    <a
                        href={block.url}
                        {...(isExternal(block.url)
                            ? { target: '_blank', rel: 'noreferrer' }
                            : {})}
                        className="inline-flex items-center bg-navy px-6 py-3 text-[12px] font-medium tracking-[0.14em] text-white uppercase transition-colors hover:bg-navy-hover"
                    >
                        {block.label}
                    </a>
                </div>
            );
    }
}

export default function CustomPage() {
    const { page } = usePage<{ page: CustomPage }>().props;

    return (
        <>
            <Head title={page.meta_title || page.title}>
                {page.meta_description ? (
                    <meta name="description" content={page.meta_description} />
                ) : null}
            </Head>

            {page.banner_url && (
                <div className="w-full bg-surface-muted">
                    <img
                        src={page.banner_url}
                        alt={page.title}
                        className="mx-auto aspect-[16/6] w-full max-w-7xl object-cover"
                    />
                </div>
            )}

            <article className={`${container} py-14 md:py-20`}>
                <h1 className="font-display text-3xl font-medium text-navy md:text-4xl">
                    {page.title}
                </h1>

                {page.blocks.map((block, index) => (
                    <Block key={index} block={block} />
                ))}
            </article>
        </>
    );
}
