import { Head, useForm } from '@inertiajs/react';
import { store } from '@/actions/App/Http/Controllers/Admin/VoucherController';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    BatchFields,
    voucherInput,
    voucherLabel,
} from '@/components/voucher-batch';
import type { BatchFormData } from '@/components/voucher-batch';
import { dashboard } from '@/routes/admin';
import { index as vouchersRoute } from '@/routes/admin/vouchers';

type CreateForm = BatchFormData & { codes: string; partner: string };

export default function AdminVoucherCreate() {
    const form = useForm<CreateForm>({
        name: '',
        amount: '',
        min_purchase: '',
        expires_on: '',
        is_active: true,
        codes: '',
        partner: '',
    });

    const { data, setData, errors, processing } = form;
    const codeCount = data.codes
        .split(/\r?\n/)
        .filter((line) => line.trim() !== '').length;

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        form.post(store().url);
    };

    return (
        <>
            <Head title="Batch Voucher Baru" />

            <form
                onSubmit={submit}
                className="flex flex-1 flex-col gap-6 p-4 md:p-6"
            >
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h1 className="font-display text-2xl font-medium text-navy">
                        Batch Voucher Baru
                    </h1>
                    <Button type="submit" disabled={processing}>
                        {processing ? 'Menyimpan…' : 'Simpan'}
                    </Button>
                </div>

                <div className="grid gap-6 lg:grid-cols-2">
                    <section className="rounded-xl border border-border-subtle bg-surface p-5">
                        <p className="mb-4 text-[12px] font-medium tracking-[0.14em] text-navy uppercase">
                            Aturan
                        </p>
                        <BatchFields
                            data={data}
                            onChange={(patch) =>
                                form.setData((current) => ({
                                    ...current,
                                    ...patch,
                                }))
                            }
                            errors={errors}
                        />
                    </section>

                    <section className="space-y-4 rounded-xl border border-border-subtle bg-surface p-5">
                        <p className="text-[12px] font-medium tracking-[0.14em] text-navy uppercase">
                            Kode Voucher
                        </p>
                        <div>
                            <label className={voucherLabel}>
                                Daftar Kode ({codeCount})
                            </label>
                            <textarea
                                value={data.codes}
                                onChange={(e) =>
                                    setData('codes', e.target.value)
                                }
                                rows={12}
                                className={`${voucherInput} font-mono`}
                                placeholder={'JNS381K742\nJNS914B205\n…'}
                            />
                            <p className="mt-0.5 text-xs text-text-muted">
                                Satu kode per baris. Bisa langsung salin satu
                                kolom dari Excel lalu tempel di sini. Kode juga
                                bisa ditambahkan nanti.
                            </p>
                            <InputError
                                message={errors.codes}
                                className="mt-1"
                            />
                        </div>
                        <div>
                            <label className={voucherLabel}>
                                Partner (opsional)
                            </label>
                            <input
                                value={data.partner}
                                onChange={(e) =>
                                    setData('partner', e.target.value)
                                }
                                className={voucherInput}
                                placeholder="mis. Barbershop Kemang"
                            />
                            <p className="mt-0.5 text-xs text-text-muted">
                                Diisikan ke semua kode di atas. Untuk partner
                                berbeda per kode, tulis per baris: KODE,Nama
                                Partner.
                            </p>
                        </div>
                    </section>
                </div>
            </form>
        </>
    );
}

AdminVoucherCreate.layout = {
    breadcrumbs: [
        { title: 'Dashboard', href: dashboard() },
        { title: 'Voucher', href: vouchersRoute() },
    ],
};
