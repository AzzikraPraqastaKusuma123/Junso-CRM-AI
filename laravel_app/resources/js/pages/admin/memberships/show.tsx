import { Head, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import {
    activate,
    reject,
} from '@/actions/App/Http/Controllers/Admin/MembershipController';
import { Button } from '@/components/ui/button';
import { formatRupiah } from '@/lib/format';
import { dashboard } from '@/routes/admin';
import { index as membershipsRoute } from '@/routes/admin/memberships';
import type { AdminMembershipShowProps } from '@/types/admin';

function formatDate(value: string | null): string {
    return value
        ? new Date(value).toLocaleDateString('id-ID', { dateStyle: 'long' })
        : '—';
}

function Row({ label, value }: { label: string; value: string | null }) {
    return (
        <div className="flex justify-between gap-4 border-b border-border-subtle py-2 text-sm">
            <dt className="text-text-muted">{label}</dt>
            <dd className="text-right text-text-primary">{value ?? '—'}</dd>
        </div>
    );
}

export default function AdminMembershipShow() {
    const { membership } = usePage<AdminMembershipShowProps>().props;
    const [showReject, setShowReject] = useState(false);

    const activateForm = useForm({});
    const rejectForm = useForm({ reason: '' });

    const canActivate =
        membership.status === 'pending' || membership.status === 'expired';
    const canReject = membership.status === 'pending';
    const isGatewayMembership = membership.payment_gateway === 'doku';

    return (
        <>
            <Head title={`Keanggotaan ${membership.name ?? ''}`} />

            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h1 className="font-display text-2xl font-medium text-navy">
                        {membership.name}
                    </h1>
                    <span className="bg-navy px-2 py-1 text-[10px] font-medium tracking-[0.1em] text-white uppercase">
                        {membership.status_label}
                    </span>
                </div>

                <div className="grid gap-6 lg:grid-cols-2">
                    {/* Data keanggotaan */}
                    <section className="rounded-xl border border-border-subtle bg-surface p-5">
                        <p className="text-[12px] font-medium tracking-[0.18em] text-navy uppercase">
                            Data Keanggotaan
                        </p>
                        <dl className="mt-3">
                            <Row label="Email" value={membership.email} />
                            <Row label="No. HP" value={membership.phone} />
                            <Row
                                label="No. Kartu"
                                value={membership.member_no}
                            />
                            <Row label="Tipe" value={membership.tier} />
                            <Row
                                label="Daftar"
                                value={formatDate(membership.applied_at)}
                            />
                            <Row
                                label="Mulai"
                                value={formatDate(membership.started_at)}
                            />
                            <Row
                                label="Berlaku s/d"
                                value={formatDate(membership.expires_at)}
                            />
                        </dl>
                        <div className="mt-3">
                            <p className="text-[11px] font-medium tracking-[0.14em] text-text-muted uppercase">
                                Alamat
                            </p>
                            <p className="mt-1 text-sm whitespace-pre-line text-text-primary">
                                {membership.address}
                            </p>
                            {membership.shipping_postal_code && (
                                <p className="mt-1 text-sm text-text-muted">
                                    {membership.shipping_district},{' '}
                                    {membership.shipping_city},{' '}
                                    {membership.shipping_province}{' '}
                                    {membership.shipping_postal_code}
                                </p>
                            )}
                        </div>
                        {membership.shipping_service && (
                            <div className="mt-3">
                                <p className="text-[11px] font-medium tracking-[0.14em] text-text-muted uppercase">
                                    Kirim Facewash Gratis Via
                                </p>
                                <p className="mt-1 text-sm text-text-primary">
                                    {membership.shipping_service}
                                    {membership.shipping_cost !== null &&
                                        ` (${formatRupiah(membership.shipping_cost)})`}
                                    {membership.shipping_free && (
                                        <span className="ml-2 text-xs font-medium text-emerald-700">
                                            (ongkir ditanggung Junso, tidak
                                            dibayar member)
                                        </span>
                                    )}
                                </p>
                            </div>
                        )}
                    </section>

                    {/* Survei */}
                    <section className="rounded-xl border border-border-subtle bg-surface p-5">
                        <p className="text-[12px] font-medium tracking-[0.18em] text-navy uppercase">
                            Survei
                        </p>
                        <dl className="mt-3">
                            <Row
                                label="Jenis kulit"
                                value={membership.skin_type}
                            />
                            <Row label="Tertarik" value={membership.interest} />
                            <Row
                                label="Tanggal lahir"
                                value={formatDate(membership.birthdate)}
                            />
                        </dl>
                        <div className="mt-3">
                            <p className="text-[11px] font-medium tracking-[0.14em] text-text-muted uppercase">
                                Tujuan kulit
                            </p>
                            {membership.goals.length > 0 ? (
                                <ul className="mt-1 list-inside list-disc text-sm text-text-primary">
                                    {membership.goals.map((g) => (
                                        <li key={g}>{g}</li>
                                    ))}
                                </ul>
                            ) : (
                                <p className="mt-1 text-sm text-text-muted">
                                    —
                                </p>
                            )}
                        </div>
                        {membership.admin_note && (
                            <p className="mt-3 border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700">
                                Catatan penolakan: {membership.admin_note}
                            </p>
                        )}
                    </section>
                </div>

                {/* Aksi admin */}
                {(canActivate || canReject) && (
                    <section className="rounded-xl border border-border-subtle bg-surface p-5">
                        <p className="text-[12px] font-medium tracking-[0.18em] text-navy uppercase">
                            Tindakan
                        </p>
                        {isGatewayMembership && membership.status === 'pending' ? (
                            <p className="mt-2 text-sm text-text-muted">
                                Iuran dibayar otomatis lewat DOKU. Keanggotaan
                                aktif dengan sendirinya begitu pembayaran
                                diterima (webhook), tanpa perlu tindakan admin.
                                Tombol di bawah hanya untuk aktivasi manual
                                kalau ada kasus khusus (mis. pembayaran sudah
                                masuk tapi notifikasi gagal).
                            </p>
                        ) : (
                            <p className="mt-2 text-sm text-text-muted">
                                Aktifkan setelah bukti transfer (via WhatsApp)
                                diverifikasi. Nomor kartu & masa berlaku
                                diterbitkan otomatis.
                            </p>
                        )}
                        <div className="mt-4 flex flex-wrap gap-3">
                            {canActivate && (
                                <Button
                                    type="button"
                                    variant={
                                        isGatewayMembership &&
                                        membership.status === 'pending'
                                            ? 'outline'
                                            : 'default'
                                    }
                                    disabled={activateForm.processing}
                                    onClick={() =>
                                        activateForm.post(
                                            activate(membership.id).url,
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    {activateForm.processing
                                        ? 'Mengaktifkan…'
                                        : isGatewayMembership &&
                                            membership.status === 'pending'
                                          ? 'Aktifkan Manual (Override)'
                                          : 'Aktifkan Keanggotaan'}
                                </Button>
                            )}
                            {canReject && (
                                <button
                                    type="button"
                                    onClick={() => setShowReject((v) => !v)}
                                    className="border border-red-500 px-4 py-2 text-[12px] font-medium tracking-[0.1em] text-red-600 uppercase transition-colors hover:bg-red-500 hover:text-white"
                                >
                                    Tolak
                                </button>
                            )}
                        </div>

                        {showReject && canReject && (
                            <form
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    rejectForm.post(reject(membership.id).url, {
                                        preserveScroll: true,
                                        onSuccess: () =>
                                            rejectForm.reset('reason'),
                                    });
                                }}
                                className="mt-4 space-y-2"
                            >
                                <textarea
                                    value={rejectForm.data.reason}
                                    onChange={(e) =>
                                        rejectForm.setData(
                                            'reason',
                                            e.target.value,
                                        )
                                    }
                                    rows={2}
                                    placeholder="Alasan penolakan (mis. bukti transfer tidak valid)"
                                    className="w-full border border-border-subtle bg-surface px-3 py-2 text-sm outline-none focus:border-navy"
                                />
                                {rejectForm.errors.reason && (
                                    <p className="text-xs text-red-600">
                                        {rejectForm.errors.reason}
                                    </p>
                                )}
                                <button
                                    type="submit"
                                    disabled={rejectForm.processing}
                                    className="bg-red-600 px-4 py-2 text-[12px] font-medium tracking-[0.1em] text-white uppercase hover:bg-red-700 disabled:opacity-50"
                                >
                                    Kirim Penolakan
                                </button>
                            </form>
                        )}
                    </section>
                )}
            </div>
        </>
    );
}

AdminMembershipShow.layout = {
    breadcrumbs: [
        { title: 'Dashboard', href: dashboard() },
        { title: 'Keanggotaan', href: membershipsRoute() },
    ],
};
