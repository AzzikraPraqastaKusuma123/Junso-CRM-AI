import { Head, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import AccountNav from '@/components/account/account-nav';
import AreaSearch from '@/components/store/area-search';
import type { AreaResult } from '@/components/store/area-search';
import SectionHeader from '@/components/store/section-header';
import { StoreButton } from '@/components/store/store-button';
import {
    defaultMethod,
    destroy,
    store,
    update,
} from '@/routes/account/addresses';
import type { AccountAddress, AccountAddressesProps } from '@/types/account';

const container = 'mx-auto w-full max-w-4xl px-4 md:px-6';
const field =
    'mt-1 w-full border border-border-subtle bg-surface px-3 py-2 text-sm outline-none focus:border-navy';
const labelClass =
    'text-[11px] font-medium tracking-[0.14em] text-text-muted uppercase';

type FormValues = {
    label: string;
    recipient_name: string;
    phone: string;
    province: string;
    city: string;
    district: string;
    postal_code: string;
    courier_area_code: string;
    address_line: string;
};

function toValues(address?: AccountAddress): FormValues {
    return {
        label: address?.label ?? '',
        recipient_name: address?.recipient_name ?? '',
        phone: address?.phone ?? '',
        province: address?.province ?? '',
        city: address?.city ?? '',
        district: address?.district ?? '',
        postal_code: address?.postal_code ?? '',
        courier_area_code: address?.courier_area_code ?? '',
        address_line: address?.address_line ?? '',
    };
}

export default function AccountAddresses() {
    const { addresses } = usePage<AccountAddressesProps>().props;
    const [editing, setEditing] = useState<number | 'new' | null>(
        addresses.length === 0 ? 'new' : null,
    );

    const remove = (id: number) => {
        if (confirm('Hapus alamat ini?')) {
            router.delete(destroy(id).url, { preserveScroll: true });
        }
    };

    return (
        <>
            <Head title="Alamat Saya" />

            <section className={`${container} py-12 md:py-16`}>
                <SectionHeader eyebrow="Akun" title="Alamat Saya" />
                <div className="mt-8">
                    <AccountNav />
                </div>

                <div className="mt-8 flex justify-end">
                    {editing !== 'new' && (
                        <button
                            type="button"
                            onClick={() => setEditing('new')}
                            className="text-[11px] font-medium tracking-[0.14em] text-navy uppercase hover:underline"
                        >
                            + Tambah Alamat
                        </button>
                    )}
                </div>

                {editing === 'new' && (
                    <AddressForm
                        onDone={() => setEditing(null)}
                        onCancel={
                            addresses.length > 0
                                ? () => setEditing(null)
                                : undefined
                        }
                    />
                )}

                <div className="mt-6 space-y-4">
                    {addresses.map((address) =>
                        editing === address.id ? (
                            <AddressForm
                                key={address.id}
                                address={address}
                                onDone={() => setEditing(null)}
                                onCancel={() => setEditing(null)}
                            />
                        ) : (
                            <div
                                key={address.id}
                                className="border border-border-subtle p-5"
                            >
                                <div className="flex flex-wrap items-start justify-between gap-3">
                                    <div className="text-sm">
                                        <p className="font-medium text-text-primary">
                                            {address.recipient_name}
                                            {address.label && (
                                                <span className="text-text-muted">
                                                    {' '}
                                                    · {address.label}
                                                </span>
                                            )}
                                            {address.is_default && (
                                                <span className="ml-2 bg-navy px-1.5 py-0.5 text-[9px] font-medium tracking-[0.08em] text-white uppercase">
                                                    Utama
                                                </span>
                                            )}
                                        </p>
                                        <p className="text-text-muted">
                                            {address.phone}
                                        </p>
                                        <p className="mt-1 text-text-muted">
                                            {address.address_line},{' '}
                                            {address.district}, {address.city},{' '}
                                            {address.province}{' '}
                                            {address.postal_code}
                                        </p>
                                    </div>
                                    <div className="flex flex-col items-end gap-1 text-[11px] font-medium tracking-[0.12em] uppercase">
                                        {!address.is_default && (
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    router.post(
                                                        defaultMethod(
                                                            address.id,
                                                        ).url,
                                                        {},
                                                        {
                                                            preserveScroll: true,
                                                        },
                                                    )
                                                }
                                                className="text-navy hover:underline"
                                            >
                                                Jadikan Utama
                                            </button>
                                        )}
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setEditing(address.id)
                                            }
                                            className="text-navy hover:underline"
                                        >
                                            Ubah
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => remove(address.id)}
                                            className="text-red-600 hover:underline"
                                        >
                                            Hapus
                                        </button>
                                    </div>
                                </div>
                            </div>
                        ),
                    )}
                </div>
            </section>
        </>
    );
}

function AddressForm({
    address,
    onDone,
    onCancel,
}: {
    address?: AccountAddress;
    onDone: () => void;
    onCancel?: () => void;
}) {
    const form = useForm<FormValues>(toValues(address));
    const isEdit = address !== undefined;

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: onDone };

        if (isEdit) {
            form.put(update(address.id).url, options);
        } else {
            form.post(store().url, {
                ...options,
                onSuccess: () => {
                    form.reset();
                    onDone();
                },
            });
        }
    };

    const input = (name: keyof FormValues, title: string, required = true) => (
        <div>
            <label className={labelClass}>{title}</label>
            <input
                type="text"
                value={form.data[name]}
                onChange={(e) => form.setData(name, e.target.value)}
                className={field}
                required={required}
            />
            {form.errors[name] && (
                <p className="mt-1 text-xs text-red-600">{form.errors[name]}</p>
            )}
        </div>
    );

    const selectArea = (area: AreaResult) => {
        form.setData((data) => ({
            ...data,
            province: area.province,
            city: area.city,
            district: area.district,
            postal_code: area.postal_code,
            courier_area_code: area.id,
        }));
    };

    return (
        <form
            onSubmit={submit}
            className="space-y-4 border border-border-subtle p-5"
        >
            <div className="grid gap-4 sm:grid-cols-2">
                {input('recipient_name', 'Nama Penerima')}
                {input('phone', 'No. HP')}
            </div>
            <AreaSearch
                selected={{
                    province: form.data.province,
                    city: form.data.city,
                    district: form.data.district,
                    postal_code: form.data.postal_code,
                }}
                onSelect={selectArea}
                error={
                    form.errors.province ||
                    form.errors.city ||
                    form.errors.district ||
                    form.errors.postal_code
                }
            />
            <div>
                <label className={labelClass}>Alamat Lengkap</label>
                <textarea
                    value={form.data.address_line}
                    onChange={(e) =>
                        form.setData('address_line', e.target.value)
                    }
                    rows={2}
                    className={field}
                    required
                />
                {form.errors.address_line && (
                    <p className="mt-1 text-xs text-red-600">
                        {form.errors.address_line}
                    </p>
                )}
            </div>
            {input('label', 'Label (opsional, mis. Rumah)', false)}

            <div className="flex gap-3">
                <StoreButton type="submit" disabled={form.processing}>
                    {form.processing ? 'Menyimpan…' : 'Simpan'}
                </StoreButton>
                {onCancel && (
                    <button
                        type="button"
                        onClick={onCancel}
                        className="text-[11px] font-medium tracking-[0.14em] text-text-muted uppercase hover:text-navy"
                    >
                        Batal
                    </button>
                )}
            </div>
        </form>
    );
}
