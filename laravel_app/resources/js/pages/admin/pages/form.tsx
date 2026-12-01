import { Head, useForm, usePage } from '@inertiajs/react';
import {
    ArrowDown,
    ArrowUp,
    Heading,
    Image as ImageIcon,
    Link2,
    Pilcrow,
    Trash2,
} from 'lucide-react';
import { useMemo } from 'react';
import {
    store,
    update,
} from '@/actions/App/Http/Controllers/Admin/PageController';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { dashboard } from '@/routes/admin';
import { index as pagesRoute } from '@/routes/admin/pages';
import type { AdminPageFormProps } from '@/types/admin';

/** Blok versi editor — gambar memuat File baru + path/url lama untuk pratinjau. */
type EditorBlock =
    | { type: 'heading'; level: 2 | 3; text: string }
    | { type: 'paragraph'; text: string }
    | {
          type: 'image';
          file: File | null;
          path: string;
          url: string;
          alt: string;
      }
    | { type: 'button'; label: string; url: string };

type PageForm = {
    title: string;
    slug: string;
    meta_title: string;
    meta_description: string;
    is_active: boolean;
    banner: File | null;
    banner_path: string;
    remove_banner: boolean;
    blocks: EditorBlock[];
};

const slugify = (value: string): string =>
    value
        .toLowerCase()
        .trim()
        .replace(/[^a-z0-9\s-]/g, '')
        .replace(/\s+/g, '-')
        .replace(/-+/g, '-');

const label =
    'mb-1.5 block text-[11px] font-medium tracking-[0.12em] text-text-muted uppercase';
const input =
    'w-full rounded-none border border-border-subtle bg-surface px-3 py-2 text-sm text-text-primary outline-none focus:border-navy';

const newBlock = (type: EditorBlock['type']): EditorBlock => {
    switch (type) {
        case 'heading':
            return { type: 'heading', level: 2, text: '' };
        case 'paragraph':
            return { type: 'paragraph', text: '' };
        case 'image':
            return { type: 'image', file: null, path: '', url: '', alt: '' };
        case 'button':
            return { type: 'button', label: '', url: '' };
    }
};

export default function PageFormScreen() {
    const { page } = usePage<AdminPageFormProps>().props;
    const isEdit = Boolean(page?.id);

    const form = useForm<PageForm>({
        title: page?.title ?? '',
        slug: page?.slug ?? '',
        meta_title: page?.meta_title ?? '',
        meta_description: page?.meta_description ?? '',
        is_active: page?.is_active ?? true,
        banner: null,
        banner_path: page?.banner_path ?? '',
        remove_banner: false,
        blocks: (page?.blocks ?? []).map(
            (b): EditorBlock =>
                b.type === 'image'
                    ? {
                          type: 'image',
                          file: null,
                          path: b.path ?? '',
                          url: b.url ?? '',
                          alt: b.alt ?? '',
                      }
                    : (b as EditorBlock),
        ),
    });

    const { data, setData, errors, processing } = form;

    // Pratinjau banner: file baru menang, lalu banner lama (kecuali dihapus).
    const bannerPreview = useMemo(() => {
        if (data.banner) {
            return URL.createObjectURL(data.banner);
        }

        return !data.remove_banner ? (page?.banner_url ?? null) : null;
    }, [data.banner, data.remove_banner, page?.banner_url]);

    const updateBlock = (index: number, patch: Partial<EditorBlock>) => {
        setData(
            'blocks',
            data.blocks.map((block, i) =>
                i === index ? ({ ...block, ...patch } as EditorBlock) : block,
            ),
        );
    };

    const addBlock = (type: EditorBlock['type']) => {
        setData('blocks', [...data.blocks, newBlock(type)]);
    };

    const removeBlock = (index: number) => {
        setData(
            'blocks',
            data.blocks.filter((_, i) => i !== index),
        );
    };

    const moveBlock = (index: number, dir: -1 | 1) => {
        const target = index + dir;

        if (target < 0 || target >= data.blocks.length) {
            return;
        }

        const next = [...data.blocks];
        [next[index], next[target]] = [next[target], next[index]];
        setData('blocks', next);
    };

    const blockError = (index: number, key: string): string | undefined =>
        (errors as Record<string, string | undefined>)[
            `blocks.${index}.${key}`
        ];

    const submit = (event: React.FormEvent) => {
        event.preventDefault();

        // Buang field pratinjau (url) yang tak perlu dikirim untuk blok gambar.
        form.transform((payload) => ({
            ...payload,
            blocks: payload.blocks.map((block) => {
                if (block.type === 'image') {
                    return {
                        type: 'image',
                        alt: block.alt,
                        path: block.path,
                        ...(block.file ? { file: block.file } : {}),
                    };
                }

                return block;
            }),
        }));

        const url = isEdit ? update(page!.id).url : store().url;
        form.post(url, { forceFormData: true });
    };

    return (
        <>
            <Head title={isEdit ? 'Ubah Halaman' : 'Halaman Baru'} />

            <form
                onSubmit={submit}
                className="flex flex-1 flex-col gap-6 p-4 md:p-6"
            >
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h1 className="font-display text-2xl font-medium text-navy">
                        {isEdit ? 'Ubah Halaman' : 'Halaman Baru'}
                    </h1>
                    <Button type="submit" disabled={processing}>
                        {processing ? 'Menyimpan…' : 'Simpan'}
                    </Button>
                </div>

                <div className="grid gap-6 lg:grid-cols-3">
                    {/* Kolom kiri — konten */}
                    <div className="space-y-6 lg:col-span-2">
                        <section className="space-y-4 rounded-xl border border-border-subtle bg-surface p-5">
                            <div>
                                <label className={label}>Judul Halaman</label>
                                <input
                                    value={data.title}
                                    onChange={(e) => {
                                        setData('title', e.target.value);

                                        if (!isEdit) {
                                            setData(
                                                'slug',
                                                slugify(e.target.value),
                                            );
                                        }
                                    }}
                                    className={input}
                                    placeholder="mis. Kebijakan Kami"
                                />
                                <InputError
                                    message={errors.title}
                                    className="mt-1"
                                />
                            </div>
                            <div>
                                <label className={label}>URL (slug)</label>
                                <div className="flex items-center">
                                    <span className="border border-r-0 border-border-subtle bg-surface-muted px-3 py-2 font-mono text-sm text-text-muted">
                                        /
                                    </span>
                                    <input
                                        value={data.slug}
                                        onChange={(e) =>
                                            setData(
                                                'slug',
                                                slugify(e.target.value),
                                            )
                                        }
                                        className={`${input} font-mono`}
                                        placeholder="kebijakan-kami"
                                    />
                                </div>
                                <InputError
                                    message={errors.slug}
                                    className="mt-1"
                                />
                            </div>
                        </section>

                        {/* Banner */}
                        <section className="space-y-3 rounded-xl border border-border-subtle bg-surface p-5">
                            <h2 className="font-display text-lg font-medium text-navy">
                                Banner
                            </h2>
                            <p className="text-sm text-text-muted">
                                Gambar lebar di atas halaman (opsional, rasio
                                16:6).
                            </p>

                            {bannerPreview && (
                                <div className="relative overflow-hidden rounded-md border border-border-subtle">
                                    <img
                                        src={bannerPreview}
                                        alt="Pratinjau banner"
                                        className="aspect-[16/6] w-full object-cover"
                                    />
                                    <button
                                        type="button"
                                        onClick={() => {
                                            setData('banner', null);
                                            setData('remove_banner', true);
                                        }}
                                        className="absolute top-2 right-2 flex items-center gap-1 bg-navy/80 px-2 py-1 text-[11px] font-medium tracking-[0.1em] text-white uppercase hover:bg-navy"
                                    >
                                        <Trash2 className="size-3.5" /> Hapus
                                    </button>
                                </div>
                            )}

                            <input
                                type="file"
                                accept="image/png,image/jpeg,image/webp"
                                onChange={(e) => {
                                    setData(
                                        'banner',
                                        e.target.files?.[0] ?? null,
                                    );
                                    setData('remove_banner', false);
                                }}
                                className="block w-full text-sm text-text-muted file:mr-3 file:border-0 file:bg-navy file:px-4 file:py-2 file:text-xs file:font-medium file:tracking-[0.1em] file:text-white file:uppercase hover:file:bg-navy-hover"
                            />
                            <InputError message={errors.banner} />
                        </section>

                        {/* Blok konten */}
                        <section className="space-y-4 rounded-xl border border-border-subtle bg-surface p-5">
                            <h2 className="font-display text-lg font-medium text-navy">
                                Konten
                            </h2>

                            {data.blocks.length === 0 && (
                                <p className="rounded-md border border-dashed border-border-subtle px-4 py-8 text-center text-sm text-text-muted">
                                    Belum ada blok. Tambahkan di bawah.
                                </p>
                            )}

                            {data.blocks.map((block, index) => (
                                <div
                                    key={index}
                                    className="rounded-md border border-border-subtle p-4"
                                >
                                    <div className="mb-3 flex items-center justify-between">
                                        <span className="text-[11px] font-medium tracking-[0.14em] text-navy uppercase">
                                            {
                                                {
                                                    heading: 'Heading',
                                                    paragraph: 'Paragraf',
                                                    image: 'Gambar',
                                                    button: 'Tombol',
                                                }[block.type]
                                            }
                                        </span>
                                        <div className="flex items-center gap-1">
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    moveBlock(index, -1)
                                                }
                                                disabled={index === 0}
                                                className="p-1 text-text-muted hover:text-navy disabled:opacity-30"
                                                aria-label="Naikkan blok"
                                            >
                                                <ArrowUp className="size-4" />
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    moveBlock(index, 1)
                                                }
                                                disabled={
                                                    index ===
                                                    data.blocks.length - 1
                                                }
                                                className="p-1 text-text-muted hover:text-navy disabled:opacity-30"
                                                aria-label="Turunkan blok"
                                            >
                                                <ArrowDown className="size-4" />
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    removeBlock(index)
                                                }
                                                className="p-1 text-red-600 hover:text-red-700"
                                                aria-label="Hapus blok"
                                            >
                                                <Trash2 className="size-4" />
                                            </button>
                                        </div>
                                    </div>

                                    {block.type === 'heading' && (
                                        <div className="space-y-2">
                                            <div className="flex gap-2">
                                                {([2, 3] as const).map(
                                                    (lvl) => (
                                                        <button
                                                            key={lvl}
                                                            type="button"
                                                            onClick={() =>
                                                                updateBlock(
                                                                    index,
                                                                    {
                                                                        level: lvl,
                                                                    },
                                                                )
                                                            }
                                                            className={`px-3 py-1 text-xs font-medium tracking-[0.1em] uppercase ${
                                                                block.level ===
                                                                lvl
                                                                    ? 'bg-navy text-white'
                                                                    : 'border border-border-subtle text-text-muted'
                                                            }`}
                                                        >
                                                            H{lvl}
                                                        </button>
                                                    ),
                                                )}
                                            </div>
                                            <input
                                                value={block.text}
                                                onChange={(e) =>
                                                    updateBlock(index, {
                                                        text: e.target.value,
                                                    })
                                                }
                                                className={input}
                                                placeholder="Teks judul"
                                            />
                                            <InputError
                                                message={blockError(
                                                    index,
                                                    'text',
                                                )}
                                            />
                                        </div>
                                    )}

                                    {block.type === 'paragraph' && (
                                        <div>
                                            <textarea
                                                value={block.text}
                                                onChange={(e) =>
                                                    updateBlock(index, {
                                                        text: e.target.value,
                                                    })
                                                }
                                                rows={4}
                                                className={input}
                                                placeholder="Tulis paragraf…"
                                            />
                                            <InputError
                                                message={blockError(
                                                    index,
                                                    'text',
                                                )}
                                            />
                                        </div>
                                    )}

                                    {block.type === 'image' && (
                                        <div className="space-y-2">
                                            {(block.file || block.url) && (
                                                <img
                                                    src={
                                                        block.file
                                                            ? URL.createObjectURL(
                                                                  block.file,
                                                              )
                                                            : block.url
                                                    }
                                                    alt={block.alt}
                                                    className="max-h-56 w-auto rounded border border-border-subtle"
                                                />
                                            )}
                                            <input
                                                type="file"
                                                accept="image/png,image/jpeg,image/webp"
                                                onChange={(e) =>
                                                    updateBlock(index, {
                                                        file:
                                                            e.target
                                                                .files?.[0] ??
                                                            null,
                                                    })
                                                }
                                                className="block w-full text-sm text-text-muted file:mr-3 file:border-0 file:bg-navy file:px-4 file:py-2 file:text-xs file:font-medium file:tracking-[0.1em] file:text-white file:uppercase hover:file:bg-navy-hover"
                                            />
                                            <input
                                                value={block.alt}
                                                onChange={(e) =>
                                                    updateBlock(index, {
                                                        alt: e.target.value,
                                                    })
                                                }
                                                className={input}
                                                placeholder="Teks alternatif (alt)"
                                            />
                                            <InputError
                                                message={blockError(
                                                    index,
                                                    'file',
                                                )}
                                            />
                                        </div>
                                    )}

                                    {block.type === 'button' && (
                                        <div className="grid gap-2 sm:grid-cols-2">
                                            <div>
                                                <input
                                                    value={block.label}
                                                    onChange={(e) =>
                                                        updateBlock(index, {
                                                            label: e.target
                                                                .value,
                                                        })
                                                    }
                                                    className={input}
                                                    placeholder="Label tombol"
                                                />
                                                <InputError
                                                    message={blockError(
                                                        index,
                                                        'label',
                                                    )}
                                                />
                                            </div>
                                            <div>
                                                <input
                                                    value={block.url}
                                                    onChange={(e) =>
                                                        updateBlock(index, {
                                                            url: e.target.value,
                                                        })
                                                    }
                                                    className={`${input} font-mono`}
                                                    placeholder="https://… atau /shop"
                                                />
                                                <InputError
                                                    message={blockError(
                                                        index,
                                                        'url',
                                                    )}
                                                />
                                            </div>
                                        </div>
                                    )}
                                </div>
                            ))}

                            {/* Tambah blok */}
                            <div className="flex flex-wrap gap-2 border-t border-border-subtle pt-4">
                                {(
                                    [
                                        ['heading', 'Heading', Heading],
                                        ['paragraph', 'Paragraf', Pilcrow],
                                        ['image', 'Gambar', ImageIcon],
                                        ['button', 'Tombol', Link2],
                                    ] as const
                                ).map(([type, text, Icon]) => (
                                    <button
                                        key={type}
                                        type="button"
                                        onClick={() => addBlock(type)}
                                        className="flex items-center gap-1.5 border border-border-subtle px-3 py-1.5 text-xs font-medium tracking-[0.1em] text-navy uppercase hover:bg-surface-muted"
                                    >
                                        <Icon className="size-4" /> {text}
                                    </button>
                                ))}
                            </div>
                        </section>
                    </div>

                    {/* Kolom kanan — pengaturan & SEO */}
                    <div className="space-y-6">
                        <section className="space-y-3 rounded-xl border border-border-subtle bg-surface p-5">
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
                        </section>

                        <section className="space-y-4 rounded-xl border border-border-subtle bg-surface p-5">
                            <h2 className="font-display text-lg font-medium text-navy">
                                SEO
                            </h2>
                            <div>
                                <label className={label}>Meta Title</label>
                                <input
                                    value={data.meta_title}
                                    onChange={(e) =>
                                        setData('meta_title', e.target.value)
                                    }
                                    className={input}
                                    placeholder="Kosongkan = pakai judul"
                                />
                                <InputError
                                    message={errors.meta_title}
                                    className="mt-1"
                                />
                            </div>
                            <div>
                                <label className={label}>
                                    Meta Description
                                </label>
                                <textarea
                                    value={data.meta_description}
                                    onChange={(e) =>
                                        setData(
                                            'meta_description',
                                            e.target.value,
                                        )
                                    }
                                    rows={3}
                                    className={input}
                                    placeholder="Ringkasan singkat untuk hasil pencarian"
                                />
                                <p className="mt-0.5 text-xs text-text-muted">
                                    {data.meta_description.length}/500
                                </p>
                                <InputError
                                    message={errors.meta_description}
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

PageFormScreen.layout = {
    breadcrumbs: [
        { title: 'Dashboard', href: dashboard() },
        { title: 'Halaman', href: pagesRoute() },
    ],
};
