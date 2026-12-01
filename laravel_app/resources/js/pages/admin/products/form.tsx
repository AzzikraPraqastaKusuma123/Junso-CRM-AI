import { Head, useForm, usePage } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import { useEffect, useMemo } from 'react';
import {
    store,
    update,
} from '@/actions/App/Http/Controllers/Admin/ProductController';
import { Button } from '@/components/ui/button';
import { fileInputClass } from '@/lib/styles';
import { dashboard } from '@/routes/admin';
import { index as productsRoute } from '@/routes/admin/products';
import type { AdminProductFormProps, AdminVariantForm } from '@/types/admin';

const field =
    'mt-1 w-full border border-border-subtle bg-surface px-3 py-2 text-sm text-text-primary outline-none focus:border-navy';
const label =
    'text-[11px] font-medium tracking-[0.14em] text-text-muted uppercase';

function emptyVariant(): AdminVariantForm {
    return {
        id: null,
        name: '',
        sku: '',
        barcode: '',
        price: 0,
        weight_grams: 1,
        length_cm: '',
        width_cm: '',
        height_cm: '',
        stock: 0,
        is_default: true,
        is_active: true,
    };
}

type FormData = {
    name: string;
    slug: string;
    category_id: number | '';
    tagline: string;
    short_description: string;
    description: string;
    how_to_use: string;
    is_active: boolean;
    variants: AdminVariantForm[];
    default_variant_index: number;
    images: File[];
    remove_image_ids: number[];
};

export default function ProductForm() {
    const { product, categories } = usePage<AdminProductFormProps>().props;
    const isEdit = product !== null;

    const form = useForm<FormData>({
        name: product?.name ?? '',
        slug: product?.slug ?? '',
        category_id: product?.category_id ?? '',
        tagline: product?.tagline ?? '',
        short_description: product?.short_description ?? '',
        description: product?.description ?? '',
        how_to_use: product?.how_to_use ?? '',
        is_active: product?.is_active ?? true,
        variants: product?.variants?.length
            ? product.variants.map((v) => ({
                  ...v,
                  name: v.name ?? '',
                  barcode: v.barcode ?? '',
                  length_cm: v.length_cm ?? '',
                  width_cm: v.width_cm ?? '',
                  height_cm: v.height_cm ?? '',
              }))
            : [emptyVariant()],
        default_variant_index: Math.max(
            0,
            product?.variants?.findIndex((v) => v.is_default) ?? 0,
        ),
        images: [],
        remove_image_ids: [],
    });

    const setVariant = (
        index: number,
        key: keyof AdminVariantForm,
        value: string | number,
    ) => {
        form.setData(
            'variants',
            form.data.variants.map((v, i) =>
                i === index ? { ...v, [key]: value } : v,
            ),
        );
    };

    const addVariant = () =>
        form.setData('variants', [
            ...form.data.variants,
            { ...emptyVariant(), is_default: false },
        ]);

    const removeVariant = (index: number) => {
        if (form.data.variants.length === 1) {
            return;
        }

        const variants = form.data.variants.filter((_, i) => i !== index);
        form.setData('variants', variants);

        if (form.data.default_variant_index >= variants.length) {
            form.setData('default_variant_index', 0);
        }
    };

    const toggleRemoveImage = (id: number) => {
        const set = new Set(form.data.remove_image_ids);

        if (set.has(id)) {
            set.delete(id);
        } else {
            set.add(id);
        }

        form.setData('remove_image_ids', [...set]);
    };

    // Pratinjau foto baru yang dipilih (sebelum disimpan). Revoke saat berubah.
    const newImagePreviews = useMemo(
        () => form.data.images.map((file) => URL.createObjectURL(file)),
        [form.data.images],
    );

    useEffect(
        () => () => newImagePreviews.forEach((url) => URL.revokeObjectURL(url)),
        [newImagePreviews],
    );

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        const url = isEdit ? update(product.id).url : store().url;
        form.post(url, { forceFormData: true });
    };

    const variantError = (index: number, key: string): string | undefined =>
        (form.errors as Record<string, string | undefined>)[
            `variants.${index}.${key}`
        ];

    return (
        <>
            <Head title={isEdit ? 'Ubah Produk' : 'Produk Baru'} />

            <form
                onSubmit={submit}
                className="flex flex-1 flex-col gap-6 p-4 md:p-6"
            >
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h1 className="font-display text-2xl font-medium text-navy">
                        {isEdit ? 'Ubah Produk' : 'Produk Baru'}
                    </h1>
                    <Button type="submit" disabled={form.processing}>
                        {form.processing ? 'Menyimpan…' : 'Simpan'}
                    </Button>
                </div>

                <div className="grid gap-6 lg:grid-cols-3">
                    {/* Info utama */}
                    <section className="space-y-4 rounded-xl border border-border-subtle bg-surface p-5 lg:col-span-2">
                        <div>
                            <label className={label}>Nama Produk</label>
                            <input
                                type="text"
                                value={form.data.name}
                                onChange={(e) =>
                                    form.setData('name', e.target.value)
                                }
                                className={field}
                                required
                            />
                            {form.errors.name && (
                                <p className="mt-1 text-xs text-red-600">
                                    {form.errors.name}
                                </p>
                            )}
                        </div>

                        <div className="grid gap-4 sm:grid-cols-2">
                            <div>
                                <label className={label}>Slug (opsional)</label>
                                <input
                                    type="text"
                                    value={form.data.slug}
                                    onChange={(e) =>
                                        form.setData('slug', e.target.value)
                                    }
                                    placeholder="otomatis dari nama"
                                    className={field}
                                />
                                {form.errors.slug && (
                                    <p className="mt-1 text-xs text-red-600">
                                        {form.errors.slug}
                                    </p>
                                )}
                            </div>
                            <div>
                                <label className={label}>Kategori</label>
                                <select
                                    value={form.data.category_id}
                                    onChange={(e) =>
                                        form.setData(
                                            'category_id',
                                            e.target.value === ''
                                                ? ''
                                                : Number(e.target.value),
                                        )
                                    }
                                    className={field}
                                >
                                    <option value="">— Tanpa Kategori —</option>
                                    {categories.map((c) => (
                                        <option key={c.id} value={c.id}>
                                            {c.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        </div>

                        <div>
                            <label className={label}>
                                Tagline (benefit, pisahkan dengan •)
                            </label>
                            <input
                                type="text"
                                value={form.data.tagline}
                                onChange={(e) =>
                                    form.setData('tagline', e.target.value)
                                }
                                className={field}
                            />
                        </div>

                        <div>
                            <label className={label}>Deskripsi Singkat</label>
                            <textarea
                                value={form.data.short_description}
                                onChange={(e) =>
                                    form.setData(
                                        'short_description',
                                        e.target.value,
                                    )
                                }
                                rows={2}
                                className={field}
                            />
                        </div>

                        <div>
                            <label className={label}>
                                Deskripsi Lengkap (pisahkan paragraf dengan
                                baris kosong)
                            </label>
                            <textarea
                                value={form.data.description}
                                onChange={(e) =>
                                    form.setData('description', e.target.value)
                                }
                                rows={5}
                                className={field}
                            />
                        </div>

                        <div>
                            <label className={label}>Cara Pemakaian</label>
                            <textarea
                                value={form.data.how_to_use}
                                onChange={(e) =>
                                    form.setData('how_to_use', e.target.value)
                                }
                                rows={3}
                                className={field}
                            />
                        </div>

                        <label className="flex items-center gap-2 text-sm text-text-primary">
                            <input
                                type="checkbox"
                                checked={form.data.is_active}
                                onChange={(e) =>
                                    form.setData('is_active', e.target.checked)
                                }
                                className="accent-navy"
                            />
                            Produk aktif (tampil di toko)
                        </label>
                    </section>

                    {/* Foto */}
                    <section className="space-y-4 rounded-xl border border-border-subtle bg-surface p-5">
                        <p className={label}>Foto Produk</p>

                        {isEdit && product.images.length > 0 && (
                            <div className="grid grid-cols-3 gap-2">
                                {product.images.map((img) => {
                                    const marked =
                                        form.data.remove_image_ids.includes(
                                            img.id,
                                        );

                                    return (
                                        <button
                                            type="button"
                                            key={img.id}
                                            onClick={() =>
                                                toggleRemoveImage(img.id)
                                            }
                                            className={`relative aspect-square overflow-hidden border ${
                                                marked
                                                    ? 'border-red-500 opacity-40'
                                                    : 'border-border-subtle'
                                            }`}
                                            title={
                                                marked
                                                    ? 'Akan dihapus'
                                                    : 'Klik untuk tandai hapus'
                                            }
                                        >
                                            <img
                                                src={img.url}
                                                alt={img.alt ?? ''}
                                                className="size-full object-cover"
                                            />
                                            {marked && (
                                                <span className="absolute inset-0 flex items-center justify-center text-red-600">
                                                    <Trash2 className="size-5" />
                                                </span>
                                            )}
                                        </button>
                                    );
                                })}
                            </div>
                        )}

                        <div>
                            <label className={label}>Tambah Foto</label>
                            <input
                                type="file"
                                accept=".jpg,.jpeg,.png,.webp"
                                multiple
                                onChange={(e) =>
                                    form.setData(
                                        'images',
                                        Array.from(e.target.files ?? []),
                                    )
                                }
                                className={`mt-2 ${fileInputClass}`}
                            />
                            <p className="mt-2 text-xs text-text-muted">
                                JPG/PNG/WEBP, maksimal 5 MB per foto. Bisa pilih
                                beberapa foto sekaligus.
                            </p>

                            {newImagePreviews.length > 0 && (
                                <>
                                    <p className="mt-3 text-xs text-text-muted">
                                        {newImagePreviews.length} foto baru akan
                                        ditambahkan:
                                    </p>
                                    <div className="mt-2 grid grid-cols-3 gap-2">
                                        {newImagePreviews.map((url, i) => (
                                            <div
                                                key={url}
                                                className="relative aspect-square overflow-hidden border border-navy"
                                            >
                                                <img
                                                    src={url}
                                                    alt={`Foto baru ${i + 1}`}
                                                    className="size-full object-cover"
                                                />
                                            </div>
                                        ))}
                                    </div>
                                </>
                            )}
                        </div>
                    </section>
                </div>

                {/* Varian */}
                <section className="space-y-4 rounded-xl border border-border-subtle bg-surface p-5">
                    <div className="flex items-center justify-between">
                        <p className={label}>Varian, Harga & Stok</p>
                        <button
                            type="button"
                            onClick={addVariant}
                            className="text-[11px] font-medium tracking-[0.12em] text-navy uppercase hover:underline"
                        >
                            + Tambah Varian
                        </button>
                    </div>

                    {typeof form.errors.variants === 'string' && (
                        <p className="text-xs text-red-600">
                            {form.errors.variants}
                        </p>
                    )}

                    <div className="space-y-4">
                        {form.data.variants.map((variant, index) => (
                            <div
                                key={index}
                                className="rounded-lg border border-border-subtle p-4"
                            >
                                <div className="mb-3 flex items-center justify-between">
                                    <label className="flex items-center gap-2 text-xs text-text-primary">
                                        <input
                                            type="radio"
                                            name="default_variant"
                                            checked={
                                                form.data
                                                    .default_variant_index ===
                                                index
                                            }
                                            onChange={() =>
                                                form.setData(
                                                    'default_variant_index',
                                                    index,
                                                )
                                            }
                                            className="accent-navy"
                                        />
                                        Varian utama
                                    </label>
                                    {form.data.variants.length > 1 && (
                                        <button
                                            type="button"
                                            onClick={() => removeVariant(index)}
                                            className="text-red-600 hover:text-red-700"
                                            aria-label="Hapus varian"
                                        >
                                            <Trash2 className="size-4" />
                                        </button>
                                    )}
                                </div>

                                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                    <VariantField
                                        label="Nama Varian"
                                        value={variant.name ?? ''}
                                        onChange={(v) =>
                                            setVariant(index, 'name', v)
                                        }
                                    />
                                    <VariantField
                                        label="SKU"
                                        value={variant.sku}
                                        onChange={(v) =>
                                            setVariant(index, 'sku', v)
                                        }
                                        error={variantError(index, 'sku')}
                                        required
                                    />
                                    <VariantField
                                        label="Barcode"
                                        value={variant.barcode ?? ''}
                                        onChange={(v) =>
                                            setVariant(index, 'barcode', v)
                                        }
                                    />
                                    <VariantField
                                        label="Harga (Rp)"
                                        type="number"
                                        value={String(variant.price)}
                                        onChange={(v) =>
                                            setVariant(
                                                index,
                                                'price',
                                                Number(v),
                                            )
                                        }
                                        error={variantError(index, 'price')}
                                        required
                                    />
                                    <VariantField
                                        label="Berat (gram)"
                                        type="number"
                                        value={String(variant.weight_grams)}
                                        onChange={(v) =>
                                            setVariant(
                                                index,
                                                'weight_grams',
                                                Number(v),
                                            )
                                        }
                                        error={variantError(
                                            index,
                                            'weight_grams',
                                        )}
                                        required
                                    />
                                    <VariantField
                                        label="Stok"
                                        type="number"
                                        value={String(variant.stock)}
                                        onChange={(v) =>
                                            setVariant(
                                                index,
                                                'stock',
                                                Number(v),
                                            )
                                        }
                                        error={variantError(index, 'stock')}
                                        required
                                    />
                                    <VariantField
                                        label="P (cm)"
                                        value={variant.length_cm ?? ''}
                                        onChange={(v) =>
                                            setVariant(index, 'length_cm', v)
                                        }
                                    />
                                    <VariantField
                                        label="L (cm)"
                                        value={variant.width_cm ?? ''}
                                        onChange={(v) =>
                                            setVariant(index, 'width_cm', v)
                                        }
                                    />
                                    <VariantField
                                        label="T (cm)"
                                        value={variant.height_cm ?? ''}
                                        onChange={(v) =>
                                            setVariant(index, 'height_cm', v)
                                        }
                                    />
                                </div>
                            </div>
                        ))}
                    </div>
                </section>

                <div>
                    <Button type="submit" disabled={form.processing}>
                        {form.processing ? 'Menyimpan…' : 'Simpan Produk'}
                    </Button>
                </div>
            </form>
        </>
    );
}

function VariantField({
    label: text,
    value,
    onChange,
    type = 'text',
    error,
    required,
}: {
    label: string;
    value: string;
    onChange: (value: string) => void;
    type?: string;
    error?: string;
    required?: boolean;
}) {
    return (
        <div>
            <label className={label}>{text}</label>
            <input
                type={type}
                value={value}
                onChange={(e) => onChange(e.target.value)}
                className={field}
                required={required}
            />
            {error && <p className="mt-1 text-xs text-red-600">{error}</p>}
        </div>
    );
}

ProductForm.layout = {
    breadcrumbs: [
        { title: 'Dashboard', href: dashboard() },
        { title: 'Produk', href: productsRoute() },
    ],
};
