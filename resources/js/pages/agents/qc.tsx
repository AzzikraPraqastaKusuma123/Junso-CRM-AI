import { Head, router, useForm, usePage } from "@inertiajs/react";
import { CameraScanButton } from "@/components/agents/camera-scan";
import {
    AlertTriangle,
    CheckCircle2,
    Download,
    FlaskConical,
    RefreshCw,
    RotateCcw,
    PackageCheck,
    Plus,
    Printer,
    ScanLine,
    Truck,
    XCircle,
} from "lucide-react";
import { useState } from "react";
import {
    AccessNotice,
    AgentMenu,
    Stat,
    field,
    fileField,
    label,
    wib,
} from "@/components/agents/agent-shell";
import { ReturnInspectionPanel } from "@/components/return-inspection-panel";
import { PageHeader, SectionCard, btn } from "@/components/ui";
import { csrfHeaders } from "@/lib/instant-chat";
import type { SharedProps } from "@/types";

type Item = { sku: string; name: string; qty: number; batch_code: string; expired_at: string };

type Pkg = {
    id: number;
    code: string;
    source: string;
    order_ref: string | null;
    awb_expected: string | null;
    awb_scanned: string | null;
    entered_at: string | null;
    ship_deadline_at: string | null;
    courier_cutoff_at: string | null;
    items: Item[];
    packer: string | null;
    checker: string | null;
    packer_id: number | null;
    checker_id: number | null;
    from_platform: boolean;
    is_checker: boolean;
    has_proof: boolean;
    proof_viewable: boolean;
    physical_check: string;
    status: string;
    hold_reason: string | null;
    pending: string[];
    label_printed_at: string | null;
    handover_at: string | null;
    is_dummy: boolean;
    logs: { action: string; note: string | null; user: string | null; at: string | null }[];
};

type Alert = {
    key: string;
    type: string;
    level: string;
    package_id: number | null;
    code: string;
    reason: string;
    pic: string;
    action: string;
    is_dummy: boolean;
};

type Complaint = {
    id: number;
    sku: string;
    product_name: string | null;
    batch_code: string | null;
    channel: string;
    category: string;
    description: string;
    reported_on: string | null;
    status: string;
    pic: string | null;
    follow_up: string | null;
    is_dummy: boolean;
};

type Props = SharedProps & {
    view: string;
    sources: Record<string, string>;
    statusLabels: Record<string, string>;
    categories: string[];
    canConfigure: boolean;
    canAssign: boolean;
    cutoffTime: string;
    defaultCheckerId: number | null;
    leadMinutes: number;
    recipients: { id: number; name: string }[];
    team: { id: number; name: string }[];
    products: { id: number; sku: string; name: string }[];
    liveSessions: { id: number; label: string }[];
    alerts: Alert[];
    late: { packed: number[]; not_started: number[] };
    testReport: { scenario: string; expected: string; actual: string; ok: boolean }[];
    packages: Pkg[];
    complaints: Complaint[];
};

const STATUS_TONE: Record<string, string> = {
    baru: "bg-surface-muted text-text-muted",
    dipacking: "bg-sky-50 text-sky-700",
    tahan_qc: "bg-red-50 text-red-700",
    lolos_qc: "bg-emerald-50 text-emerald-700",
    diserahkan: "bg-navy text-white",
};

const VIEWS = [
    { key: "aktif", text: "Belum diserahkan" },
    { key: "selesai", text: "Sudah diserahkan" },
    { key: "uji", text: "Data uji" },
    { key: "semua", text: "Semua" },
];

export default function QcAgent(props: Props) {
    const { auth } = usePage<SharedProps>().props;
    const isAdmin = auth.user?.role === "administrator";
    const { view, statusLabels, alerts, late, testReport, packages, complaints, canConfigure } = props;
    const [showForm, setShowForm] = useState(false);
    const [syncingReturns, setSyncingReturns] = useState(false);
    const [qcActionBusy, setQcActionBusy] = useState<string | null>(null);
    const [returnSyncMsg, setReturnSyncMsg] = useState<string | null>(null);
    const lateIds = new Set([...late.packed, ...late.not_started]);
    const hasDummy = packages.some((p) => p.is_dummy) || testReport.length > 0;

    const handleSyncTikTokReturns = async () => {
        setSyncingReturns(true);
        setReturnSyncMsg(null);
        try {
            const res = await fetch("/tiktok-suite/returns/sync-qc", {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    ...csrfHeaders(),
                },
                body: JSON.stringify({ days: 30 }),
            });
            const data = (await res.json().catch(() => ({}))) as { ok?: boolean; message?: string };
            if (!res.ok) {
                setReturnSyncMsg(data.message ?? `Gagal menarik retur TikTok (HTTP ${res.status}).`);
                return;
            }
            setReturnSyncMsg(data.message ?? "Sinkron retur TikTok selesai.");
            if (data.ok) {
                router.reload({ only: ["complaints"] });
            }
        } catch {
            setReturnSyncMsg("Gagal menghubungi server saat menarik retur TikTok.");
        } finally {
            setSyncingReturns(false);
        }
    };

    return (
        <>
            <Head title="QC Pesanan dan Komplain" />
            <div className="space-y-5">
                <PageHeader
                    context="Agen AI SOP"
                    title="QC Pesanan dan Komplain"
                    description="Verifikasi QC paket sebelum serah terima kurir dan pemantauan komplain batch."
                    actions={
                        <>
                            <button type="button" className={btn.primary} onClick={() => setShowForm((v) => !v)} data-tour="qc-add">
                                <Plus /> Paket baru
                            </button>
                            <button
                                type="button"
                                className={btn.secondary}
                                data-tour="qc-import"
                                disabled={qcActionBusy !== null}
                                onClick={() =>
                                    router.post(
                                        "/agen/qc/import",
                                        {},
                                        {
                                            preserveScroll: true,
                                            onStart: () => setQcActionBusy("import"),
                                            onFinish: () => setQcActionBusy(null),
                                        },
                                    )
                                }
                            >
                                <RefreshCw className={qcActionBusy === "import" ? "animate-spin" : ""} />{" "}
                                {qcActionBusy === "import" ? "Menarik..." : "Tarik pesanan TikTok"}
                            </button>
                            <button
                                type="button"
                                className={btn.secondary}
                                disabled={syncingReturns || qcActionBusy !== null}
                                onClick={() => void handleSyncTikTokReturns()}
                            >
                                <RotateCcw className={syncingReturns ? "animate-spin" : ""} />{" "}
                                {syncingReturns ? "Menarik Retur..." : "Tarik Retur TikTok"}
                            </button>
                            {isAdmin && (
                                <button
                                    type="button"
                                    className={btn.secondary}
                                    data-tour="qc-demo"
                                    disabled={qcActionBusy !== null}
                                    onClick={() =>
                                        confirm("Buat 10 paket uji TikTok Live dan 2 komplain uji? Data uji lama diganti. Peringatan uji ditandai DATA UJI.") &&
                                        router.post(
                                            "/agen/qc/demo",
                                            {},
                                            {
                                                onStart: () => setQcActionBusy("demo"),
                                                onFinish: () => setQcActionBusy(null),
                                            },
                                        )
                                    }
                                >
                                    <FlaskConical /> {qcActionBusy === "demo" ? "Menyiapkan..." : "Jalankan uji dummy"}
                                </button>
                            )}
                            {isAdmin && hasDummy && (
                                <button
                                    type="button"
                                    className={btn.danger}
                                    disabled={qcActionBusy !== null}
                                    onClick={() =>
                                        confirm("Hapus semua data uji?") &&
                                        router.delete("/agen/qc/demo", {
                                            onStart: () => setQcActionBusy("delete-demo"),
                                            onFinish: () => setQcActionBusy(null),
                                        })
                                    }
                                >
                                    {qcActionBusy === "delete-demo" ? "Menghapus..." : "Hapus data uji"}
                                </button>
                            )}
                            <a className={btn.secondary} href="/agen/qc/report" data-tour="qc-report">
                                <Download /> Unduh laporan
                            </a>
                        </>
                    }
                />
                <AgentMenu active="/agen/qc" />
                <AccessNotice />

                {returnSyncMsg && (
                    <div className="rounded-xl border border-indigo-200 bg-indigo-50/70 px-4 py-2.5 text-xs font-medium text-navy">
                        {returnSyncMsg}
                    </div>
                )}

                {showForm && <PackageForm {...props} onDone={() => setShowForm(false)} />}

                <SectionCard
                    title={`Peringatan (${alerts.length})`}
                    subtitle={`Dikirim ke lonceng ${props.recipients.map((r) => r.name).join(" dan ") || "penerima belum ada"} tiap 10 menit. Batas peringatan ${props.leadMinutes} menit sebelum cutoff kurir.`}
                >
                    {alerts.length === 0 ? (
                        <p className="py-3 text-[13px] text-emerald-700">Tidak ada pesanan berisiko saat ini.</p>
                    ) : (
                        <ul className="space-y-2" data-tour="qc-alerts">
                            {alerts.map((a) => (
                                <li
                                    key={a.key}
                                    className={`rounded-xl border p-3 text-[13px] ${a.level === "kritis" ? "border-red-200 bg-red-50/70" : "border-amber-200 bg-amber-50/70"}`}
                                >
                                    <p className="flex flex-wrap items-center gap-2 font-semibold text-text-primary">
                                        <AlertTriangle className={`h-4 w-4 ${a.level === "kritis" ? "text-red-600" : "text-amber-600"}`} />
                                        {a.code}
                                        {a.is_dummy && <span className="rounded border border-indigo-200 bg-indigo-50 px-1.5 text-[10.5px] font-medium text-navy">DATA UJI</span>}
                                    </p>
                                    <dl className="mt-1 grid gap-0.5 sm:grid-cols-[110px_1fr]">
                                        <dt className="text-text-muted">Alasan</dt>
                                        <dd>{a.reason}</dd>
                                        <dt className="text-text-muted">PIC</dt>
                                        <dd>{a.pic}</dd>
                                        <dt className="text-text-muted">Tindak lanjut</dt>
                                        <dd>{a.action}</dd>
                                    </dl>
                                </li>
                            ))}
                        </ul>
                    )}
                </SectionCard>

                <div className="grid grid-cols-2 gap-3 md:grid-cols-4" data-tour="qc-late">
                    <Stat title="Lewat cutoff, sudah dipacking" value={late.packed.length} tone={late.packed.length ? "warn" : "default"} />
                    <Stat title="Lewat cutoff, belum dikerjakan" value={late.not_started.length} tone={late.not_started.length ? "bad" : "default"} />
                    <Stat title="Tahan QC" value={packages.filter((p) => p.status === "tahan_qc").length} />
                    <Stat title="Lolos, belum serah-terima" value={packages.filter((p) => p.status === "lolos_qc").length} />
                </div>

                {testReport.length > 0 && (
                    <SectionCard title="Hasil uji skenario SOP" subtitle="Data simulasi SOP untuk verifikasi alur bersama tim.">
                        <div className="overflow-x-auto" data-tour="qc-test">
                            <table className="w-full min-w-[640px] text-[12.5px]">
                                <thead className="text-left text-[11.5px] text-text-muted">
                                    <tr className="border-b border-border-subtle">
                                        <th className="px-2 py-2">Skenario</th>
                                        <th className="px-2 py-2">Yang diharapkan</th>
                                        <th className="px-2 py-2">Yang terjadi</th>
                                        <th className="px-2 py-2">Hasil</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {testReport.map((t) => (
                                        <tr key={t.scenario} className="border-b border-border-subtle/60 align-top">
                                            <td className="px-2 py-2 font-medium">{t.scenario}</td>
                                            <td className="px-2 py-2 text-text-muted">{t.expected}</td>
                                            <td className="px-2 py-2">{t.actual}</td>
                                            <td className="px-2 py-2">
                                                {t.ok ? (
                                                    <span className="inline-flex items-center gap-1 text-emerald-700">
                                                        <CheckCircle2 className="h-4 w-4" /> Lulus
                                                    </span>
                                                ) : (
                                                    <span className="inline-flex items-center gap-1 text-red-700">
                                                        <XCircle className="h-4 w-4" /> Gagal
                                                    </span>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </SectionCard>
                )}

                <SectionCard
                    title={`Paket (${packages.length})`}
                    subtitle="Urut dari cutoff kurir terdekat."
                    action={
                        <div className="flex flex-wrap gap-1" data-tour="qc-views">
                            {VIEWS.map((v) => (
                                <button
                                    key={v.key}
                                    type="button"
                                    onClick={() => router.get("/agen/qc", { view: v.key }, { preserveState: true })}
                                    className={`rounded-lg px-2.5 py-1 text-[12px] font-medium ${view === v.key ? "bg-navy text-white" : "bg-surface-muted text-text-muted"}`}
                                >
                                    {v.text}
                                </button>
                            ))}
                        </div>
                    }
                >
                    {packages.length === 0 ? (
                        <p className="py-6 text-center text-[13px] text-text-muted">
                            Belum ada paket. Mulai dari satu produk dan 10 paket TikTok Live, atau jalankan uji dummy dulu.
                        </p>
                    ) : (
                        <ul className="space-y-3" data-tour="qc-list">
                            {packages.map((p) => (
                                <PackageCard key={p.id} pkg={p} statusLabels={statusLabels} late={lateIds.has(p.id)} team={props.team} canAssign={props.canAssign} />
                            ))}
                        </ul>
                    )}
                </SectionCard>

                {!isAdmin && (
                    <ReturnInspectionPanel
                        products={props.products}
                        onMutated={() => router.reload({ only: ["complaints"] })}
                    />
                )}

                <Complaints {...props} complaints={complaints} />

                {canConfigure && <Settings {...props} />}
            </div>
        </>
    );
}

function PackageCard({
    pkg: p,
    statusLabels,
    late,
    team,
    canAssign,
}: {
    pkg: Pkg;
    statusLabels: Record<string, string>;
    late: boolean;
    team: { id: number; name: string }[];
    canAssign: boolean;
}) {
    const [mode, setMode] = useState<"" | "check" | "hold" | "handover" | "assign">("");
    const [showLog, setShowLog] = useState(false);
    const post = (path: string, data: Record<string, string> = {}) =>
        router.post(`/agen/qc/packages/${p.id}/${path}`, data, { preserveScroll: true, onSuccess: () => setMode("") });

    return (
        <li className={`rounded-xl border p-3 ${late ? "border-red-200" : "border-border-subtle"}`}>
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div className="min-w-0">
                    <p className="flex flex-wrap items-center gap-2 font-semibold text-text-primary">
                        {p.code}
                        <span className={`rounded-full px-2 py-0.5 text-[11px] font-medium ${STATUS_TONE[p.status] ?? ""}`}>{statusLabels[p.status] ?? p.status}</span>
                        {late && <span className="rounded-full bg-red-100 px-2 py-0.5 text-[11px] text-red-700">Lewat cutoff</span>}
                        {p.is_dummy && <span className="rounded bg-violet-100 px-1.5 text-[10.5px] text-violet-700">DATA UJI</span>}
                        {p.from_platform && <span className="rounded bg-sky-50 px-1.5 text-[10.5px] text-sky-700">Otomatis dari TikTok Shop</span>}
                        {!p.checker && p.status !== "diserahkan" && <span className="rounded bg-red-50 px-1.5 text-[10.5px] text-red-700">Checker belum ditetapkan</span>}
                    </p>
                    <p className="mt-0.5 text-[12px] text-text-muted">
                        Masuk {wib(p.entered_at)} · batas kirim {wib(p.ship_deadline_at)} · cutoff kurir <b>{wib(p.courier_cutoff_at)}</b>
                    </p>
                    <p className="mt-0.5 text-[12px] text-text-muted">
                        Packer {p.packer ?? "-"} · Checker {p.checker ?? "-"} · Resi {p.awb_expected ?? "-"}
                        {p.awb_scanned && ` · scan ${p.awb_scanned}`}
                        {p.order_ref && ` · ${p.order_ref}`}
                    </p>
                    <ul className="mt-1.5 flex flex-wrap gap-1.5 text-[11.5px]">
                        {p.items.map((i, k) => (
                            <li key={k} className="rounded-md bg-surface-muted px-2 py-0.5">
                                {i.sku} x{i.qty} · batch {i.batch_code || "-"} · exp {i.expired_at || "-"}
                            </li>
                        ))}
                        <li className={`rounded-md px-2 py-0.5 ${p.has_proof ? "bg-emerald-50 text-emerald-700" : "bg-red-50 text-red-700"}`}>
                            {p.has_proof ? "Bukti foto ada" : "Bukti foto kosong"}
                        </li>
                        <li className="rounded-md bg-surface-muted px-2 py-0.5">Cek fisik {p.physical_check}</li>
                        {p.label_printed_at && <li className="rounded-md bg-sky-50 px-2 py-0.5 text-sky-700">Resi tercetak {wib(p.label_printed_at)}</li>}
                        {p.handover_at && <li className="rounded-md bg-navy px-2 py-0.5 text-white">Diserahkan {wib(p.handover_at)}</li>}
                    </ul>
                    {p.hold_reason && <p className="mt-1.5 text-[12.5px] font-medium text-red-700">Alasan tahan: {p.hold_reason}</p>}
                    {p.status !== "diserahkan" && p.pending.length > 0 && (
                        <p className="mt-1 text-[12px] text-amber-800">Syarat lolos yang belum: {p.pending.join("; ")}</p>
                    )}
                </div>
                {p.status !== "diserahkan" && (
                    <div className="flex flex-wrap gap-1.5" data-tour="qc-actions">
                        {p.status === "baru" && (
                            <button type="button" className={btn.secondary} onClick={() => post("start")}>
                                Mulai packing
                            </button>
                        )}
                        <button type="button" className={btn.secondary} onClick={() => setMode(mode === "check" ? "" : "check")}>
                            <ScanLine /> Cek dan scan
                        </button>
                        {canAssign && !(["lolos_qc", "diserahkan"] as string[]).includes(p.status) && (
                            <button type="button" className={btn.ghost} onClick={() => setMode(mode === "assign" ? "" : "assign")}>
                                Packer dan checker
                            </button>
                        )}
                        {p.is_checker && p.status !== "lolos_qc" && (
                            <button type="button" className={btn.primary} onClick={() => post("pass")}>
                                <PackageCheck /> Loloskan QC
                            </button>
                        )}
                        {p.status !== "tahan_qc" && (
                            <button type="button" className={btn.danger} onClick={() => setMode(mode === "hold" ? "" : "hold")}>
                                Tahan QC
                            </button>
                        )}
                        {!p.label_printed_at && (
                            <button type="button" className={btn.ghost} onClick={() => post("label")}>
                                <Printer /> Resi tercetak
                            </button>
                        )}
                        {p.status === "lolos_qc" && (
                            <button type="button" className={btn.primary} onClick={() => setMode(mode === "handover" ? "" : "handover")}>
                                <Truck /> Serah-terima kurir
                            </button>
                        )}
                    </div>
                )}
            </div>

            {mode === "check" && <CheckForm pkg={p} onDone={() => setMode("")} />}
            {mode === "assign" && <AssignForm pkg={p} team={team} onDone={() => setMode("")} />}
            {mode === "hold" && <InlineInput placeholder="Alasan tahan" button="Tahan" onSubmit={(v) => post("hold", { reason: v })} />}
            {mode === "handover" && <InlineInput scan placeholder="Scan resi di depan kurir" button="Catat serah-terima" onSubmit={(v) => post("handover", { awb: v })} />}

            {p.logs.length > 0 && (
                <button type="button" className="mt-2 text-[11.5px] text-text-muted underline" onClick={() => setShowLog((v) => !v)}>
                    {showLog ? "Sembunyikan riwayat" : "Lihat riwayat"}
                </button>
            )}
            {showLog && (
                <ul className="mt-1 space-y-0.5 text-[11.5px] text-text-muted">
                    {p.logs.map((l, i) => (
                        <li key={i}>
                            {wib(l.at)} · {l.user ?? "sistem"} · {l.action}
                            {l.note ? `: ${l.note}` : ""}
                        </li>
                    ))}
                </ul>
            )}
        </li>
    );
}

function AssignForm({ pkg, team, onDone }: { pkg: Pkg; team: { id: number; name: string }[]; onDone: () => void }) {
    const form = useForm({
        packer_user_id: pkg.packer_id ? String(pkg.packer_id) : "",
        checker_user_id: pkg.checker_id ? String(pkg.checker_id) : "",
    });
    return (
        <form
            className="mt-2 flex flex-wrap items-end gap-2"
            onSubmit={(e) => {
                e.preventDefault();
                form.post(`/agen/qc/packages/${pkg.id}/assign`, { preserveScroll: true, onSuccess: onDone });
            }}
        >
            <div>
                <label className={label}>Packer</label>
                <select className={`${field} w-44`} value={form.data.packer_user_id} onChange={(e) => form.setData("packer_user_id", e.target.value)}>
                    <option value="">Diisi saat mulai packing</option>
                    {team.map((u) => (
                        <option key={u.id} value={u.id}>
                            {u.name}
                        </option>
                    ))}
                </select>
            </div>
            <div>
                <label className={label}>Checker</label>
                <select className={`${field} w-44`} value={form.data.checker_user_id} onChange={(e) => form.setData("checker_user_id", e.target.value)}>
                    <option value="">Pilih checker</option>
                    {team.map((u) => (
                        <option key={u.id} value={u.id}>
                            {u.name}
                        </option>
                    ))}
                </select>
                {form.errors.checker_user_id && <p className="mt-1 text-xs text-red-600">{form.errors.checker_user_id}</p>}
            </div>
            <button type="submit" className={btn.primary} disabled={form.processing || !form.data.checker_user_id}>
                Simpan
            </button>
        </form>
    );
}

function InlineInput({ placeholder, button, onSubmit, scan = false }: { placeholder: string; button: string; onSubmit: (v: string) => void; scan?: boolean }) {
    const [v, setV] = useState("");
    return (
        <form
            className="mt-2 flex flex-wrap gap-2"
            onSubmit={(e) => {
                e.preventDefault();
                if (v.trim()) onSubmit(v.trim());
            }}
        >
            <input autoFocus className={`${field} max-w-xs`} placeholder={placeholder} value={v} onChange={(e) => setV(e.target.value)} />
            {scan && <CameraScanButton onResult={setV} />}
            <button type="submit" className={btn.primary}>
                {button}
            </button>
        </form>
    );
}

function CheckForm({ pkg, onDone }: { pkg: Pkg; onDone: () => void }) {
    const form = useForm<{
        awb_scanned: string;
        physical_check: string;
        items: { batch_code: string; expired_at: string }[];
        proof: File | null;
    }>({
        awb_scanned: pkg.awb_scanned ?? "",
        physical_check: pkg.physical_check,
        items: pkg.items.map((i) => ({ batch_code: i.batch_code ?? "", expired_at: i.expired_at ?? "" })),
        proof: null,
    });

    return (
        <form
            className="mt-3 grid gap-3 rounded-xl bg-surface-muted/40 p-3 sm:grid-cols-3"
            onSubmit={(e) => {
                e.preventDefault();
                form.post(`/agen/qc/packages/${pkg.id}/check`, { forceFormData: true, preserveScroll: true, onSuccess: onDone });
            }}
        >
            <div>
                <label className={label}>Scan resi paket</label>
                <div className="flex gap-2">
                    <input className={`${field} min-w-0 flex-1`} value={form.data.awb_scanned} onChange={(e) => form.setData("awb_scanned", e.target.value)} />
                    <CameraScanButton onResult={(v) => form.setData("awb_scanned", v)} />
                </div>
            </div>
            <div>
                <label className={label}>Hasil cek fisik</label>
                <select className={field} value={form.data.physical_check} onChange={(e) => form.setData("physical_check", e.target.value)}>
                    <option value="belum">Belum dicek</option>
                    <option value="lolos">Sesuai</option>
                    <option value="gagal">Gagal cek</option>
                </select>
            </div>
            <div>
                <label className={label}>Foto bukti cek fisik</label>
                <input type="file" accept="image/*" capture="environment" className={fileField} onChange={(e) => form.setData("proof", e.target.files?.[0] ?? null)} />
                {pkg.proof_viewable && (
                    <a className="mt-1 inline-block text-[11.5px] text-navy underline" href={`/agen/qc/packages/${pkg.id}/proof`} target="_blank" rel="noreferrer">
                        Lihat foto tersimpan
                    </a>
                )}
                {form.errors.proof && <p className="mt-1 text-xs text-red-600">{form.errors.proof}</p>}
            </div>
            {pkg.items.map((item, i) => (
                <div key={i} className="grid gap-2 sm:col-span-3 sm:grid-cols-3">
                    <p className="self-center text-[12.5px] font-medium">
                        {item.sku} x{item.qty}
                    </p>
                    <input
                        className={field}
                        placeholder="Batch"
                        value={form.data.items[i]?.batch_code ?? ""}
                        onChange={(e) => form.setData("items", form.data.items.map((x, k) => (k === i ? { ...x, batch_code: e.target.value } : x)))}
                    />
                    <input
                        type="date"
                        className={field}
                        title="Tanggal exp"
                        value={form.data.items[i]?.expired_at ?? ""}
                        onChange={(e) => form.setData("items", form.data.items.map((x, k) => (k === i ? { ...x, expired_at: e.target.value } : x)))}
                    />
                </div>
            ))}
            <div className="sm:col-span-3">
                <button type="submit" className={btn.primary} disabled={form.processing}>
                    Simpan hasil cek
                </button>
            </div>
        </form>
    );
}

function PackageForm({ sources, team, products, liveSessions, onDone }: Props & { onDone: () => void }) {
    const form = useForm({
        source: "tiktok_live",
        live_session_id: "",
        order_ref: "",
        awb_expected: "",
        entered_at: "",
        ship_deadline_at: "",
        courier_cutoff_at: "",
        items: [{ sku: products[0]?.sku ?? "", name: products[0]?.name ?? "", qty: 1, batch_code: "", expired_at: "" }],
        packer_user_id: "",
        checker_user_id: "",
    });
    const setItem = (i: number, patch: Partial<Item>) =>
        form.setData("items", form.data.items.map((x, k) => (k === i ? { ...x, ...patch } : x)));

    return (
        <SectionCard title="Paket baru" subtitle="Isi tanpa nama atau nomor pembeli. Cukup nomor pesanan atau resi.">
            <form
                className="grid gap-3 sm:grid-cols-3"
                data-tour="qc-form"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post("/agen/qc/packages", { preserveScroll: true, onSuccess: onDone });
                }}
            >
                <div>
                    <label className={label}>Sumber</label>
                    <select className={field} value={form.data.source} onChange={(e) => form.setData("source", e.target.value)}>
                        {Object.entries(sources).map(([k, v]) => (
                            <option key={k} value={k}>
                                {v}
                            </option>
                        ))}
                    </select>
                </div>
                {form.data.source === "tiktok_live" && (
                    <div>
                        <label className={label}>Sesi Live</label>
                        <select className={field} value={form.data.live_session_id} onChange={(e) => form.setData("live_session_id", e.target.value)}>
                            <option value="">Tidak dipilih</option>
                            {liveSessions.map((s) => (
                                <option key={s.id} value={s.id}>
                                    {s.label}
                                </option>
                            ))}
                        </select>
                    </div>
                )}
                <div>
                    <label className={label}>Nomor pesanan</label>
                    <input className={field} value={form.data.order_ref} onChange={(e) => form.setData("order_ref", e.target.value)} />
                </div>
                <div>
                    <label className={label}>Resi pesanan</label>
                    <div className="flex gap-2">
                        <input className={field} value={form.data.awb_expected} onChange={(e) => form.setData("awb_expected", e.target.value)} />
                        <CameraScanButton onResult={(v) => form.setData("awb_expected", v)} />
                    </div>
                </div>
                <div>
                    <label className={label}>Jam masuk</label>
                    <input type="datetime-local" className={field} value={form.data.entered_at} onChange={(e) => form.setData("entered_at", e.target.value)} />
                </div>
                <div>
                    <label className={label}>Batas kirim platform</label>
                    <input type="datetime-local" className={field} value={form.data.ship_deadline_at} onChange={(e) => form.setData("ship_deadline_at", e.target.value)} />
                </div>
                <div>
                    <label className={label}>Cutoff kurir</label>
                    <input type="datetime-local" className={field} value={form.data.courier_cutoff_at} onChange={(e) => form.setData("courier_cutoff_at", e.target.value)} />
                    {form.errors.courier_cutoff_at && <p className="mt-1 text-xs text-red-600">{form.errors.courier_cutoff_at}</p>}
                </div>
                <div>
                    <label className={label}>Packer</label>
                    <select className={field} value={form.data.packer_user_id} onChange={(e) => form.setData("packer_user_id", e.target.value)}>
                        <option value="">Diisi saat mulai packing</option>
                        {team.map((u) => (
                            <option key={u.id} value={u.id}>
                                {u.name}
                            </option>
                        ))}
                    </select>
                </div>
                <div>
                    <label className={label}>Checker, satu-satunya yang boleh meloloskan</label>
                    <select className={field} value={form.data.checker_user_id} onChange={(e) => form.setData("checker_user_id", e.target.value)}>
                        <option value="">Pilih checker</option>
                        {team.map((u) => (
                            <option key={u.id} value={u.id}>
                                {u.name}
                            </option>
                        ))}
                    </select>
                    {form.errors.checker_user_id && <p className="mt-1 text-xs text-red-600">{form.errors.checker_user_id}</p>}
                </div>
                <div className="space-y-2 sm:col-span-3">
                    <label className={label}>SKU, jumlah, batch, dan exp</label>
                    {form.data.items.map((item, i) => (
                        <div key={i} className="grid gap-2 sm:grid-cols-4">
                            <select
                                className={field}
                                value={item.sku}
                                onChange={(e) => {
                                    const p = products.find((x) => x.sku === e.target.value);
                                    setItem(i, { sku: e.target.value, name: p?.name ?? "" });
                                }}
                            >
                                {products.map((p) => (
                                    <option key={p.id} value={p.sku}>
                                        {p.name}
                                    </option>
                                ))}
                            </select>
                            <input type="number" min={1} className={field} value={item.qty} onChange={(e) => setItem(i, { qty: Number(e.target.value) })} />
                            <input className={field} placeholder="Batch, boleh diisi saat cek" value={item.batch_code} onChange={(e) => setItem(i, { batch_code: e.target.value })} />
                            <input type="date" className={field} title="Tanggal exp" value={item.expired_at} onChange={(e) => setItem(i, { expired_at: e.target.value })} />
                        </div>
                    ))}
                    <button
                        type="button"
                        className={btn.ghost}
                        onClick={() => form.setData("items", [...form.data.items, { sku: products[0]?.sku ?? "", name: products[0]?.name ?? "", qty: 1, batch_code: "", expired_at: "" }])}
                    >
                        <Plus /> Tambah SKU
                    </button>
                    {form.errors.items && <p className="text-xs text-red-600">{form.errors.items}</p>}
                </div>
                <div className="sm:col-span-3">
                    <button type="submit" className={btn.primary} disabled={form.processing}>
                        Masukkan ke antrean QC
                    </button>
                </div>
            </form>
        </SectionCard>
    );
}

function Complaints({ complaints, categories, team, products }: Props) {
    const [open, setOpen] = useState(false);
    const form = useForm({
        sku: products[0]?.sku ?? "",
        product_name: products[0]?.name ?? "",
        batch_code: "",
        channel: "tiktok",
        category: "rusak",
        description: "",
        reported_on: new Date().toISOString().slice(0, 10),
        pic_user_id: "",
    });
    const [pendingFollowUp, setPendingFollowUp] = useState<{
        id: number;
        status: string;
        note: string;
    } | null>(null);
    const [savingFollowUp, setSavingFollowUp] = useState(false);

    const submitFollowUp = (id: number, status: string, followUp: string | null) => {
        setSavingFollowUp(true);
        router.patch(
            `/agen/qc/complaints/${id}`,
            { status, follow_up: followUp },
            {
                preserveScroll: true,
                onSuccess: () => setPendingFollowUp(null),
                onFinish: () => setSavingFollowUp(false),
            },
        );
    };

    return (
        <SectionCard
            title={`Komplain per SKU dan batch (${complaints.length})`}
            subtitle="Peringatan otomatis bila ada 2+ komplain pada SKU dan batch sama dalam 30 hari. Tanpa data pribadi pembeli."
            action={
                <button type="button" className={btn.secondary} onClick={() => setOpen((v) => !v)} data-tour="qc-complaint-add">
                    <Plus /> Catat komplain
                </button>
            }
        >
            {open && (
                <form
                    className="mb-4 grid gap-3 sm:grid-cols-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post("/agen/qc/complaints", { preserveScroll: true, onSuccess: () => setOpen(false) });
                    }}
                >
                    <div>
                        <label className={label}>Produk</label>
                        <select
                            className={field}
                            value={form.data.sku}
                            onChange={(e) => {
                                const p = products.find((x) => x.sku === e.target.value);
                                form.setData((d) => ({ ...d, sku: e.target.value, product_name: p?.name ?? "" }));
                            }}
                        >
                            {products.map((p) => (
                                <option key={p.id} value={p.sku}>
                                    {p.name}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <label className={label}>Batch</label>
                        <input className={field} value={form.data.batch_code} onChange={(e) => form.setData("batch_code", e.target.value)} />
                    </div>
                    <div>
                        <label className={label}>Jenis</label>
                        <select className={field} value={form.data.category} onChange={(e) => form.setData("category", e.target.value)}>
                            {categories.map((c) => (
                                <option key={c} value={c}>
                                    {c.replace("_", " ")}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <label className={label}>Tanggal</label>
                        <input type="date" className={field} value={form.data.reported_on} onChange={(e) => form.setData("reported_on", e.target.value)} />
                    </div>
                    <div>
                        <label className={label}>Kanal</label>
                        <select className={field} value={form.data.channel} onChange={(e) => form.setData("channel", e.target.value)}>
                            <option value="tiktok">TikTok</option>
                            <option value="shopee">Shopee</option>
                            <option value="website">Website</option>
                            <option value="offline">Offline</option>
                            <option value="lainnya">Lainnya</option>
                        </select>
                    </div>
                    <div>
                        <label className={label}>PIC</label>
                        <select className={field} value={form.data.pic_user_id} onChange={(e) => form.setData("pic_user_id", e.target.value)}>
                            <option value="">Belum ditentukan</option>
                            {team.map((u) => (
                                <option key={u.id} value={u.id}>
                                    {u.name}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="sm:col-span-2">
                        <label className={label}>Keluhan</label>
                        <input className={field} value={form.data.description} onChange={(e) => form.setData("description", e.target.value)} />
                        {form.errors.description && <p className="mt-1 text-xs text-red-600">{form.errors.description}</p>}
                    </div>
                    <div className="sm:col-span-4">
                        <button type="submit" className={btn.primary} disabled={form.processing}>
                            Simpan komplain
                        </button>
                    </div>
                </form>
            )}
            {complaints.length === 0 ? (
                <p className="py-3 text-[13px] text-text-muted">Belum ada komplain tercatat.</p>
            ) : (
                <ul className="divide-y divide-border-subtle/70" data-tour="qc-complaints">
                    {complaints.map((c) => (
                        <li key={c.id} className="flex flex-wrap items-start justify-between gap-2 py-2.5 text-[12.5px]">
                            <div className="min-w-0">
                                <p className="font-medium">
                                    {c.product_name ?? c.sku} · batch {c.batch_code || "-"}{" "}
                                    {c.is_dummy && <span className="rounded border border-indigo-200 bg-indigo-50 px-1.5 text-[10.5px] font-medium text-navy">DATA UJI</span>}
                                </p>
                                <p className="text-text-muted">
                                    {c.reported_on} · {c.channel} · {c.category.replace("_", " ")} · PIC {c.pic ?? "-"}
                                </p>
                                <p>{c.description}</p>
                                {c.follow_up && <p className="text-emerald-800">Tindak lanjut: {c.follow_up}</p>}
                            </div>
                            <div className="flex flex-col items-end gap-1.5">
                                <select
                                    className={`${field} w-auto`}
                                    value={pendingFollowUp?.id === c.id ? pendingFollowUp.status : c.status}
                                    disabled={savingFollowUp}
                                    onChange={(e) => {
                                        const nextStatus = e.target.value;
                                        if (nextStatus === "baru") {
                                            submitFollowUp(c.id, nextStatus, c.follow_up);
                                            return;
                                        }
                                        setPendingFollowUp({
                                            id: c.id,
                                            status: nextStatus,
                                            note: c.follow_up ?? "",
                                        });
                                    }}
                                >
                                    <option value="baru">Baru</option>
                                    <option value="ditangani">Ditangani</option>
                                    <option value="selesai">Selesai</option>
                                </select>
                            </div>
                            {pendingFollowUp?.id === c.id && (
                                <form
                                    className="mt-2 flex w-full flex-wrap items-center gap-2 rounded-lg border border-border-subtle bg-surface-muted/60 p-2.5"
                                    onSubmit={(e) => {
                                        e.preventDefault();
                                        submitFollowUp(
                                            c.id,
                                            pendingFollowUp.status,
                                            pendingFollowUp.note.trim() || c.follow_up,
                                        );
                                    }}
                                >
                                    <input
                                        type="text"
                                        value={pendingFollowUp.note}
                                        onChange={(e) =>
                                            setPendingFollowUp((prev) =>
                                                prev ? { ...prev, note: e.target.value } : null,
                                            )
                                        }
                                        placeholder="Catat tindak lanjut yang dilakukan..."
                                        aria-label="Tindak lanjut komplain"
                                        className={`${field} min-w-[180px] flex-1`}
                                        autoFocus
                                    />
                                    <button
                                        type="submit"
                                        disabled={savingFollowUp}
                                        className={btn.primary}
                                    >
                                        {savingFollowUp ? "Menyimpan..." : "Simpan status"}
                                    </button>
                                    <button
                                        type="button"
                                        disabled={savingFollowUp}
                                        onClick={() => setPendingFollowUp(null)}
                                        className={btn.ghost}
                                    >
                                        Batal
                                    </button>
                                </form>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </SectionCard>
    );
}

function Settings({ team, recipients, leadMinutes, cutoffTime, defaultCheckerId }: Props) {
    const form = useForm({
        recipient_ids: recipients.map((r) => r.id),
        lead_minutes: leadMinutes,
        cutoff_time: cutoffTime,
        default_checker_id: defaultCheckerId ? String(defaultCheckerId) : "",
    });
    const toggle = (id: number) =>
        form.setData("recipient_ids", form.data.recipient_ids.includes(id) ? form.data.recipient_ids.filter((x) => x !== id) : [...form.data.recipient_ids, id]);

    return (
        <SectionCard title="Setelan peringatan" subtitle="Atur penerima peringatan SOP, jam cutoff, dan checker bawaan (khusus Owner dan Admin).">
            <form
                className="space-y-3"
                data-tour="qc-settings"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post("/agen/qc/settings", { preserveScroll: true });
                }}
            >
                <div className="flex flex-wrap gap-1.5">
                    {team.map((u) => {
                        const on = form.data.recipient_ids.includes(u.id);
                        return (
                            <button
                                key={u.id}
                                type="button"
                                onClick={() => toggle(u.id)}
                                className={`rounded-md border px-2.5 py-1 text-[12px] font-medium transition-colors duration-150 ${on ? "border-navy bg-navy text-white" : "border-border-subtle bg-surface text-text-secondary hover:bg-surface-muted"}`}
                            >
                                {u.name}
                            </button>
                        );
                    })}
                </div>
                <div className="flex flex-wrap items-end gap-3">
                    <div>
                        <label className={label}>Peringatan berapa menit sebelum cutoff</label>
                        <input type="number" min={15} max={240} className={`${field} w-32`} value={form.data.lead_minutes} onChange={(e) => form.setData("lead_minutes", Number(e.target.value))} />
                    </div>
                    <div>
                        <label className={label}>Jam cutoff kurir harian</label>
                        <input type="time" className={`${field} w-32`} value={form.data.cutoff_time} onChange={(e) => form.setData("cutoff_time", e.target.value)} />
                    </div>
                    <div>
                        <label className={label}>Checker bawaan untuk pesanan TikTok</label>
                        <select className={`${field} w-48`} value={form.data.default_checker_id} onChange={(e) => form.setData("default_checker_id", e.target.value)}>
                            <option value="">Belum ada</option>
                            {team.map((u) => (
                                <option key={u.id} value={u.id}>
                                    {u.name}
                                </option>
                            ))}
                        </select>
                    </div>
                    <button type="submit" className={btn.primary} disabled={form.processing}>
                        Simpan setelan
                    </button>
                </div>
            </form>
        </SectionCard>
    );
}
