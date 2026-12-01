import { Head, useForm, usePage } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import { useMemo } from 'react';
import {
    store,
    update,
} from '@/actions/App/Http/Controllers/Admin/TestimonialController';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { dashboard } from '@/routes/admin';
import { index as testimonialsRoute } from '@/routes/admin/testimonials';
import type { AdminTestimonialFormProps } from '@/types/admin';

type TestimonialForm = {
    author: string;
    product_caption: string;
    quote: string;
    sort_order: number;
    is_active: boolean;
    before: File | null;
    before_path: string;
    remove_before: boolean;
    after: File | null;
    after_path: string;
    remove_after: boolean;
};

const label =
    'mb-1.5 block text-[11px] font-medium tracking-[0.12em] text-text-muted uppercase';
const input =
    'w-full rounded-none border border-border-subtle bg-surface px-3 py-2 text-sm text-text-primary outline-none focus:border-navy';

export default function TestimonialFormScreen() {
    const { testimonial } = usePage<AdminTestimonialFormProps>().props;
    const isEdit = Boolean(testimonial?.id);

    const form = useForm<TestimonialForm>({
        author: testimonial?.author ?? '',
        product_caption: testimonial?.product_caption ?? '',
        quote: testimonial?.quote ?? '',
        sort_order: testimonial?.sort_order ?? 0,
        is_active: testimonial?.is_active ?? true,
        before: null,
        before_path: testimonial?.before_path ?? '',
        remove_before: false,
        after: null,
        after_path: testimonial?.after_path ?? '',
        remove_after: false,
    });

    const { data, setData, errors, processing } = form;

    const beforePreview = usePreview(
        data.before,
        data.remove_before,
        testimonial?.before_url ?? null,
    );
    const afterPreview = usePreview(
        data.after,
        data.remove_after,
        testimonial?.after_url ?? null,
    );

    const submit = (event: React.FormEvent) => {
        event.preventDefault();

        const url = isEdit ? update(testimonial!.id).url : store().url;
        form.post(url, { forceFormData: true });
    };

    return (
        <>
            <Head title={isEdit ? 'Ubah Testimoni' : 'Testimoni Baru'} />

            <form
                onSubmit={submit}
                className="flex flex-1 flex-col gap-6 p-4 md:p-6"
            >
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h1 className="font-display text-2xl font-medium text-navy">
                        {isEdit ? 'Ubah Testimoni' : 'Testimoni Baru'}
                    </h1>
                    <Button type="submit" disabled={processing}>
                        {processing ? 'Menyimpan…' : 'Simpan'}
                    </Button>
                </div>

                <div className="grid gap-6 lg:grid-cols-3">
                    {/* Kolom kiri — isi testimoni */}
                    <div className="space-y-6 lg:col-span-2">
                        <section className="space-y-4 rounded-xl border border-border-subtle bg-surface p-5">
                            <div>
                                <label className={label}>Nama / Handle</label>
                                <input
                                    value={data.author}
                                    onChange={(e) =>
                                        setData('author', e.target.value)
                                    }
                                    className={input}
                                    placeholder="mis. fahrisetiawan"
                                />
                                <InputError
                                    message={errors.author}
                                    className="mt-1"
                                />
                            </div>
                            <div>
                                <label className={label}>Caption Produk</label>
                                <input
                                    value={data.product_caption}
                                    onChange={(e) =>
                                        setData(
                                            'product_caption',
                                            e.target.value,
                                        )
                                    }
                                    className={input}
                                    placeholder="mis. setelah rutin pakai Junso Face Wash"
                                />
                                <p className="mt-0.5 text-xs text-text-muted">
                                    Teks kecil di bawah foto (otomatis diawali
                                    tanda *). Opsional.
                                </p>
                                <InputError
                                    message={errors.product_caption}
                                    className="mt-1"
                                />
                            </div>
                            <div>
                                <label className={label}>Kutipan</label>
                                <textarea
                                    value={data.quote}
                                    onChange={(e) =>
                                        setData('quote', e.target.value)
                                    }
                                    rows={5}
                                    className={input}
                                    placeholder="Tulis testimoni pelanggan…"
                                />
                                <p className="mt-0.5 text-xs text-text-muted">
                                    {data.quote.length}/1000
                                </p>
                                <InputError
                                    message={errors.quote}
                                    className="mt-1"
                                />
                            </div>
                        </section>

                        {/* Foto before/after */}
                        <section className="space-y-3 rounded-xl border border-border-subtle bg-surface p-5">
                            <h2 className="font-display text-lg font-medium text-navy">
                                Foto Before / After
                            </h2>
                            <p className="text-sm text-text-muted">
                                Dua foto sejajar (rasio potret 3:4). Opsional,
                                bisa diunggah belakangan.
                            </p>

                            <div className="grid gap-5 sm:grid-cols-2">
                                <PhotoField
                                    title="Before"
                                    preview={beforePreview}
                                    error={errors.before}
                                    onSelect={(file) => {
                                        setData('before', file);
                                        setData('remove_before', false);
                                    }}
                                    onRemove={() => {
                                        setData('before', null);
                                        setData('remove_before', true);
                                    }}
                                />
                                <PhotoField
                                    title="After"
                                    preview={afterPreview}
                                    error={errors.after}
                                    onSelect={(file) => {
                                        setData('after', file);
                                        setData('remove_after', false);
                                    }}
                                    onRemove={() => {
                                        setData('after', null);
                                        setData('remove_after', true);
                                    }}
                                />
                            </div>
                        </section>
                    </div>

                    {/* Kolom kanan — pengaturan */}
                    <div className="space-y-6">
                        <section className="space-y-4 rounded-xl border border-border-subtle bg-surface p-5">
                            <h2 className="font-display text-lg font-medium text-navy">
                                Pengaturan
                            </h2>
                            <label className="flex items-center gap-2 text-sm text-text-primary">
                                <input
                                    type="checkbox"
                                    checked={data.is_active}
                                    onChange={(e) =>
                                        setData('is_active', e.target.checked)
                                    }
                                />
                                Aktif (tampil ke publik)
                            </label>
                            <div>
                                <label className={label}>Urutan Tampil</label>
                                <input
                                    type="number"
                                    min={0}
                                    value={data.sort_order}
                                    onChange={(e) =>
                                        setData(
                                            'sort_order',
                                            Number(e.target.value),
                                        )
                                    }
                                    className={input}
                                />
                                <p className="mt-0.5 text-xs text-text-muted">
                                    Angka kecil tampil lebih dulu.
                                </p>
                                <InputError
                                    message={errors.sort_order}
                                    className="mt-1"
                                />
                            </div>
                        </section>
                    </div>
                </div>
            </form>
        </>
    );
}

/** Pratinjau foto: file baru menang, lalu foto lama (kecuali ditandai hapus). */
function usePreview(
    file: File | null,
    removed: boolean,
    existing: string | null,
): string | null {
    return useMemo(() => {
        if (file) {
            return URL.createObjectURL(file);
        }

        return removed ? null : existing;
    }, [file, removed, existing]);
}

function PhotoField({
    title,
    preview,
    error,
    onSelect,
    onRemove,
}: {
    title: string;
    preview: string | null;
    error?: string;
    onSelect: (file: File | null) => void;
    onRemove: () => void;
}) {
    return (
        <div className="space-y-2">
            <span className="text-[11px] font-medium tracking-[0.14em] text-navy uppercase">
                {title}
            </span>

            {preview && (
                <div className="relative overflow-hidden border border-border-subtle">
                    <img
                        src={preview}
                        alt={`Pratinjau ${title}`}
                        className="aspect-[3/4] w-full object-cover"
                    />
                    <button
                        type="button"
                        onClick={onRemove}
                        className="absolute top-2 right-2 flex items-center gap-1 bg-navy/80 px-2 py-1 text-[11px] font-medium tracking-[0.1em] text-white uppercase hover:bg-navy"
                    >
                        <Trash2 className="size-3.5" /> Hapus
                    </button>
                </div>
            )}

            <input
                type="file"
                accept="image/png,image/jpeg,image/webp"
                onChange={(e) => onSelect(e.target.files?.[0] ?? null)}
                className="block w-full text-sm text-text-muted file:mr-3 file:border-0 file:bg-navy file:px-4 file:py-2 file:text-xs file:font-medium file:tracking-[0.1em] file:text-white file:uppercase hover:file:bg-navy-hover"
            />
            <InputError message={error} />
        </div>
    );
}

TestimonialFormScreen.layout = {
    breadcrumbs: [
        { title: 'Dashboard', href: dashboard() },
        { title: 'Testimoni', href: testimonialsRoute() },
    ],
};
