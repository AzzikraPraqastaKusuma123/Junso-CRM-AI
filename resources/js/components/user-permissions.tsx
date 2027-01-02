import { router } from "@inertiajs/react";
import { Check, KeyRound, ShieldQuestion, X } from "lucide-react";
import { useState } from "react";
import { SectionCard } from "@/components/ui";
import { formatDateTime } from "@/lib/format";
import type { PermissionCode, PermissionOption } from "@/types";

export type PermissionUser = {
    id: number;
    name: string;
    role_label: string;
    permissions?: PermissionCode[];
    eligible_permissions?: PermissionCode[];
};

export type AccessRequestRow = {
    id: number;
    user_id: number;
    user: string | null;
    role: string | null;
    permission: PermissionCode;
    permission_label: string;
    reason: string | null;
    status: "pending" | "approved" | "rejected";
    admin_note: string | null;
    decider: string | null;
    created_at: string | null;
    decided_at: string | null;
};

const statusStyle: Record<AccessRequestRow["status"], string> = {
    pending: "border-amber-200 bg-amber-50 text-amber-800",
    approved: "border-emerald-200 bg-emerald-50 text-emerald-700",
    rejected: "border-rose-200 bg-rose-50 text-rose-700",
};

const statusLabel: Record<AccessRequestRow["status"], string> = {
    pending: "Menunggu",
    approved: "Disetujui",
    rejected: "Ditolak",
};

/** Daftar permintaan akses dari Owner/Karyawan untuk diputuskan Administrator. */
export function AccessRequestsCard({
    requests,
    canDecide,
}: {
    requests: AccessRequestRow[];
    canDecide: boolean;
}) {
    const [notes, setNotes] = useState<Record<number, string>>({});
    const [busy, setBusy] = useState<number | null>(null);
    const pending = requests.filter((r) => r.status === "pending").length;

    const decide = (r: AccessRequestRow, decision: "approve" | "reject") => {
        setBusy(r.id);
        router.post(
            `/access-requests/${r.id}/decide`,
            { decision, note: notes[r.id] ?? "" },
            { preserveScroll: true, onFinish: () => setBusy(null) },
        );
    };

    return (
        <div id="akses" className="scroll-mt-20">
            <SectionCard
                title="Permintaan Akses"
                subtitle="Tinjau permintaan akses ubah data dari Owner atau Karyawan."
                action={
                    pending > 0 ? (
                        <span className="rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-[11px] font-semibold text-amber-800">
                            {pending} menunggu
                        </span>
                    ) : undefined
                }
            >
                {requests.length === 0 ? (
                    <p className="flex items-center gap-2 py-4 text-xs text-text-muted">
                        <ShieldQuestion className="h-4 w-4" />
                        Belum ada permintaan akses dalam 7 hari terakhir.
                    </p>
                ) : (
                    <ul className="divide-y divide-border-subtle">
                        {requests.map((r) => (
                            <li
                                key={r.id}
                                className="flex flex-col gap-2 py-3 text-xs md:flex-row md:items-start md:justify-between"
                            >
                                <div className="min-w-0 space-y-1">
                                    <p className="font-semibold text-text-primary">
                                        {r.user ?? "Pengguna"}{" "}
                                        <span className="font-normal text-text-muted">
                                            ({r.role ?? "-"}) meminta{" "}
                                        </span>
                                        {r.permission_label}
                                    </p>
                                    {r.reason && (
                                        <p className="text-text-muted">
                                            Alasan: {r.reason}
                                        </p>
                                    )}
                                    <p className="text-[11px] text-text-muted">
                                        {formatDateTime(r.created_at)}
                                        {r.status !== "pending" &&
                                            ` · ${statusLabel[r.status]} oleh ${r.decider ?? "-"} ${formatDateTime(r.decided_at)}`}
                                        {r.admin_note &&
                                            ` · Catatan: ${r.admin_note}`}
                                    </p>
                                </div>
                                {r.status === "pending" && canDecide ? (
                                    <div className="flex shrink-0 flex-wrap items-center gap-1.5">
                                        <input
                                            value={notes[r.id] ?? ""}
                                            onChange={(e) =>
                                                setNotes({
                                                    ...notes,
                                                    [r.id]: e.target.value,
                                                })
                                            }
                                            placeholder="Catatan (opsional)"
                                            className="h-8 w-full rounded-lg border border-border-subtle bg-surface px-2 text-[14px] sm:text-[13px] outline-none focus:border-navy sm:w-44"
                                        />
                                        <button
                                            type="button"
                                            disabled={busy === r.id}
                                            onClick={() => decide(r, "approve")}
                                            className="inline-flex h-8 items-center gap-1 rounded-lg bg-emerald-600 px-2.5 text-[11px] font-semibold text-white hover:bg-emerald-700 disabled:opacity-50"
                                        >
                                            <Check className="h-3.5 w-3.5" />
                                            Setujui
                                        </button>
                                        <button
                                            type="button"
                                            disabled={busy === r.id}
                                            onClick={() => decide(r, "reject")}
                                            className="inline-flex h-8 items-center gap-1 rounded-lg border border-rose-200 px-2.5 text-[11px] font-semibold text-rose-600 hover:bg-rose-50 disabled:opacity-50"
                                        >
                                            <X className="h-3.5 w-3.5" />
                                            Tolak
                                        </button>
                                    </div>
                                ) : (
                                    <span
                                        className={`shrink-0 self-start rounded-full border px-2 py-0.5 text-[11px] font-semibold ${statusStyle[r.status]}`}
                                    >
                                        {statusLabel[r.status]}
                                    </span>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </SectionCard>
        </div>
    );
}

/** Matriks izin ubah data per akun. Hanya Administrator yang bisa mengubah. */
export function PermissionMatrixCard({
    users,
    options,
    canManage,
}: {
    users: PermissionUser[];
    options: PermissionOption[];
    canManage: boolean;
}) {
    const [busy, setBusy] = useState<number | null>(null);

    const toggle = (u: PermissionUser, p: PermissionCode) => {
        const current = u.permissions ?? [];
        const next = current.includes(p)
            ? current.filter((x) => x !== p)
            : [...current, p];
        setBusy(u.id);
        router.put(
            `/users/${u.id}/permissions`,
            { permissions: next },
            { preserveScroll: true, onFinish: () => setBusy(null) },
        );
    };

    return (
        <SectionCard
            title="Izin Ubah Data"
            subtitle="Atur akun yang diizinkan mengubah data; akun tanpa izin hanya bisa melihat."
        >
            {/* Tampilan kartu mobile agar nama akun selalu terlihat jelas saat mengubah izin */}
            <div className="space-y-3 md:hidden">
                {users.map((u) => {
                    const eligibleOpts = options.filter((o) =>
                        (u.eligible_permissions ?? []).includes(o.value),
                    );
                    return (
                        <div
                            key={u.id}
                            className="rounded-xl border border-border-subtle bg-surface p-3.5"
                        >
                            <div className="flex items-center justify-between gap-2">
                                <div className="min-w-0">
                                    <p className="truncate text-[13.5px] font-semibold text-text-primary">
                                        {u.name}
                                    </p>
                                    <p className="text-[11.5px] text-text-muted">
                                        {u.role_label}
                                    </p>
                                </div>
                                <span className="rounded-md bg-surface-muted px-2 py-0.5 text-[11px] font-medium text-text-secondary tabular-nums">
                                    {(u.permissions ?? []).length} aktif
                                </span>
                            </div>
                            {eligibleOpts.length > 0 ? (
                                <div className="mt-2.5 flex flex-wrap gap-1.5">
                                    {eligibleOpts.map((o) => {
                                        const on = (u.permissions ?? []).includes(
                                            o.value,
                                        );
                                        return (
                                            <button
                                                key={o.value}
                                                type="button"
                                                disabled={
                                                    !canManage || busy === u.id
                                                }
                                                onClick={() => toggle(u, o.value)}
                                                aria-pressed={on}
                                                className={`inline-flex min-h-[36px] items-center gap-1.5 rounded-lg border px-2.5 text-[12px] font-medium transition-colors disabled:opacity-50 ${
                                                    on
                                                        ? "border-navy bg-navy text-white"
                                                        : "border-border-subtle bg-surface-muted/40 text-text-secondary hover:bg-surface-muted"
                                                }`}
                                            >
                                                {on && (
                                                    <Check className="h-3.5 w-3.5" />
                                                )}
                                                {o.label}
                                            </button>
                                        );
                                    })}
                                </div>
                            ) : (
                                <p className="mt-2 text-[11.5px] text-text-muted">
                                    Tidak ada izin opsional untuk peran ini.
                                </p>
                            )}
                        </div>
                    );
                })}
            </div>

            <div className="hidden overflow-x-auto md:block">
                <table className="w-full min-w-[680px] text-left text-xs">
                    <thead className="border-b border-border-subtle text-[11px] font-semibold text-text-muted">
                        <tr>
                            <th className="sticky left-0 z-10 bg-surface py-2.5 pr-3 whitespace-nowrap shadow-[2px_0_4px_-2px_rgba(0,0,0,0.06)]">
                                Akun
                            </th>
                            {options.map((o) => (
                                <th
                                    key={o.value}
                                    className="px-2 py-2.5 text-center whitespace-nowrap"
                                    title={o.description}
                                >
                                    {o.label}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-border-subtle">
                        {users.map((u) => (
                            <tr key={u.id}>
                                <td className="sticky left-0 z-10 bg-surface py-2.5 pr-3 shadow-[2px_0_4px_-2px_rgba(0,0,0,0.06)]">
                                    <p className="font-semibold text-text-primary">
                                        {u.name}
                                    </p>
                                    <p className="text-[11px] text-text-muted">
                                        {u.role_label}
                                    </p>
                                </td>
                                {options.map((o) => {
                                    const eligible = (
                                        u.eligible_permissions ?? []
                                    ).includes(o.value);
                                    const on = (u.permissions ?? []).includes(
                                        o.value,
                                    );
                                    return (
                                        <td
                                            key={o.value}
                                            className="px-2 py-2.5 text-center"
                                        >
                                            {eligible ? (
                                                <input
                                                    type="checkbox"
                                                    checked={on}
                                                    disabled={
                                                        !canManage ||
                                                        busy === u.id
                                                    }
                                                    onChange={() =>
                                                        toggle(u, o.value)
                                                    }
                                                    aria-label={`${o.label} untuk ${u.name}`}
                                                    className="h-4 w-4 cursor-pointer accent-navy disabled:cursor-not-allowed"
                                                />
                                            ) : (
                                                <span
                                                    className="text-text-muted"
                                                    title="Tidak tersedia untuk peran ini"
                                                >
                                                    –
                                                </span>
                                            )}
                                        </td>
                                    );
                                })}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            <ul className="mt-3 grid gap-1 text-[11px] text-text-muted sm:grid-cols-2">
                {options.map((o) => (
                    <li key={o.value}>
                        <span className="font-semibold text-text-primary">
                            {o.label}:
                        </span>{" "}
                        {o.description}
                    </li>
                ))}
            </ul>
        </SectionCard>
    );
}

export type PasswordHelpRow = {
    id: number;
    email: string;
    user_id: number | null;
    user: string | null;
    role: string | null;
    contact: string | null;
    message: string | null;
    ip_address: string | null;
    status: "pending" | "resolved";
    resolver: string | null;
    created_at: string | null;
    resolved_at: string | null;
};

/** Permintaan "Lupa kata sandi? Hubungi Admin" dari halaman login. */
export function PasswordHelpCard({
    requests,
    canManage,
    onReset,
}: {
    requests: PasswordHelpRow[];
    canManage: boolean;
    onReset: (userId: number) => void;
}) {
    const pending = requests.filter((r) => r.status === "pending").length;
    const waLink = (contact: string) => {
        const digits = contact.replace(/\D/g, "").replace(/^0/, "62");
        return digits.length >= 9 ? `https://wa.me/${digits}` : null;
    };
    const [resolvingId, setResolvingId] = useState<number | null>(null);

    return (
        <div id="lupa-sandi" className="scroll-mt-20">
            <SectionCard
                title="Permintaan Lupa Kata Sandi"
                subtitle="Permintaan dari halaman login. Klik Reset Sandi lalu sampaikan sandi baru ke pengguna."
                action={
                    pending > 0 ? (
                        <span className="rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-[11px] font-semibold text-amber-800">
                            {pending} menunggu
                        </span>
                    ) : undefined
                }
            >
                {requests.length === 0 ? (
                    <p className="flex items-center gap-2 py-4 text-xs text-text-muted">
                        <KeyRound className="h-4 w-4" />
                        Belum ada permintaan lupa kata sandi dalam 7 hari
                        terakhir.
                    </p>
                ) : (
                    <ul className="divide-y divide-border-subtle">
                        {requests.map((r) => {
                            const wa = r.contact ? waLink(r.contact) : null;
                            return (
                                <li
                                    key={r.id}
                                    className="flex flex-col gap-2 py-3 text-xs md:flex-row md:items-start md:justify-between"
                                >
                                    <div className="min-w-0 space-y-1">
                                        <p className="font-semibold text-text-primary">
                                            {r.user ?? (
                                                <span className="text-rose-600">
                                                    Email tidak terdaftar
                                                </span>
                                            )}{" "}
                                            <span className="font-normal text-text-muted">
                                                {r.email}
                                                {r.role ? ` · ${r.role}` : ""}
                                            </span>
                                        </p>
                                        {r.message && (
                                            <p className="text-text-muted">
                                                “{r.message}”
                                            </p>
                                        )}
                                        <p className="text-[11px] text-text-muted">
                                            {formatDateTime(r.created_at)}
                                            {r.contact && (
                                                <>
                                                    {" · WA: "}
                                                    {wa ? (
                                                        <a
                                                            href={wa}
                                                            target="_blank"
                                                            rel="noreferrer"
                                                            className="font-semibold text-navy hover:underline"
                                                        >
                                                            {r.contact}
                                                        </a>
                                                    ) : (
                                                        r.contact
                                                    )}
                                                </>
                                            )}
                                            {r.ip_address &&
                                                ` · IP ${r.ip_address}`}
                                            {r.status === "resolved" &&
                                                ` · Selesai oleh ${r.resolver ?? "-"} ${formatDateTime(r.resolved_at)}`}
                                        </p>
                                    </div>
                                    {r.status === "pending" && canManage ? (
                                        <div className="flex shrink-0 flex-wrap items-center gap-1.5">
                                            {r.user_id !== null && (
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        onReset(r.user_id!)
                                                    }
                                                    className="inline-flex h-8 items-center gap-1 rounded-lg bg-navy px-2.5 text-[11px] font-semibold text-white hover:bg-navy-hover"
                                                >
                                                    <KeyRound className="h-3.5 w-3.5" />
                                                    Reset Sandi
                                                </button>
                                            )}
                                            <button
                                                type="button"
                                                disabled={resolvingId === r.id}
                                                onClick={() =>
                                                    router.patch(
                                                        `/password-help/${r.id}/resolve`,
                                                        {},
                                                        {
                                                            preserveScroll: true,
                                                            onStart: () =>
                                                                setResolvingId(
                                                                    r.id,
                                                                ),
                                                            onFinish: () =>
                                                                setResolvingId(
                                                                    null,
                                                                ),
                                                        },
                                                    )
                                                }
                                                className="inline-flex h-8 items-center gap-1 rounded-lg border border-border-subtle px-2.5 text-[11px] font-semibold text-text-muted hover:text-text-primary disabled:opacity-50"
                                            >
                                                <Check className="h-3.5 w-3.5" />
                                                {resolvingId === r.id
                                                    ? "Menyimpan..."
                                                    : "Tandai selesai"}
                                            </button>
                                        </div>
                                    ) : (
                                        <span
                                            className={`shrink-0 self-start rounded-full border px-2 py-0.5 text-[11px] font-semibold ${
                                                r.status === "pending"
                                                    ? "border-amber-200 bg-amber-50 text-amber-800"
                                                    : "border-emerald-200 bg-emerald-50 text-emerald-700"
                                            }`}
                                        >
                                            {r.status === "pending"
                                                ? "Menunggu"
                                                : "Selesai"}
                                        </span>
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                )}
            </SectionCard>
        </div>
    );
}
