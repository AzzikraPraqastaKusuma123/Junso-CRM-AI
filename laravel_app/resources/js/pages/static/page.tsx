import { Head, usePage } from '@inertiajs/react';
import SectionHeader from '@/components/store/section-header';

const container = 'mx-auto w-full max-w-3xl px-4 md:px-6';

type StaticPageProps = {
    title: string;
    intro: string;
    sections: { heading: string; body: string }[];
};

export default function StaticPage() {
    const { title, intro, sections } = usePage<StaticPageProps>().props;

    return (
        <>
            <Head title={title}>
                <meta name="description" content={intro} />
            </Head>

            <section className={`${container} py-16 md:py-20`}>
                <SectionHeader eyebrow="Informasi" title={title} />
                <p className="mt-6 text-base leading-relaxed text-text-muted">
                    {intro}
                </p>

                <div className="mt-10 space-y-8">
                    {sections.map((section) => (
                        <div
                            key={section.heading}
                            className="border-t border-border-subtle pt-5"
                        >
                            <h2 className="text-[12px] font-medium tracking-[0.14em] text-navy uppercase">
                                {section.heading}
                            </h2>
                            <p className="mt-3 text-base leading-relaxed text-text-muted">
                                {section.body}
                            </p>
                        </div>
                    ))}
                </div>
            </section>
        </>
    );
}
