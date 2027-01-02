import { Landmark, Link2, RefreshCw, Send } from "lucide-react";
import { useCallback, useEffect, useState } from "react";
import { SectionCard, btn } from "@/components/ui";
import { formatDateTime, formatRupiah } from "@/lib/format";
import { csrfHeaders } from "@/lib/instant-chat";

type SyncRecord = {
    id: number;
    direction: string;
    reference_key: string;
    accurate_id: string | null;
    summary_text: string;
    amount: number;
    status: string;
    error_message: string | null;
    synced_at: string | null;
};

type CashBankAccount = {
    id: string;
    no: string;
    name: string;
    balance: number;
};

export function AccurateApiPanel() {
    const [clientConfigured, setClientConfigured] = useState(false);
    const [connected, setConnected] = useState(false);
    const [dbName, setDbName] = useState("");
    const [records, setRecords] = useState<SyncRecord[]>([]);
    const [accounts, setAccounts] = useState<CashBankAccount[]>([]);
    const [totalBalance, setTotalBalance] = useState<number | null>(null);
    const [invoiceDate, setInvoiceDate] = useState(() =>
        new Date().toISOString().slice(0, 10),
    );
    const [pulling, setPulling] = useState(false);
    const [pushing, setPushing] = useState(false);
    const [notice, setNotice] = useState<string | null>(null);

    const loadStatus = useCallback(async () => {
        try {
            const res = await fetch("/accurate/api/status", {
                headers: { Accept: "application/json" },
                credentials: "same-origin",
            });
            const data = await res.json();
            if (data.ok) {
                setClientConfigured(Boolean(data.client_configured));
                setConnected(Boolean(data.connected));
                setDbName(String(data.db_name || ""));
                setRecords(Array.isArray(data.records) ? data.records : []);
            }
        } catch {
            // abaikan
        }
    }, []);

    useEffect(() => {
        void loadStatus();
    }, [loadStatus]);

    const handlePullCashBank = async () => {
        setPulling(true);
        setNotice(null);
        try {
            const res = await fetch("/accurate/api/cash-bank", {
                method: "POST",
                credentials: "same-origin",
                headers: { Accept: "application/json", ...csrfHeaders() },
            });
            const data = (await res.json().catch(() => ({}))) as {
                ok?: boolean;
                message?: string;
                accounts?: typeof accounts;
                total_balance?: number;
            };
            if (!res.ok) {
                setNotice(
                    String(
                        data.message ||
                            `Gagal menarik saldo Kas dan Bank Accurate (HTTP ${res.status}).`,
                    ),
                );
                return;
            }
            setNotice(String(data.message || "Tarik saldo selesai."));
            if (data.ok) {
                setAccounts(Array.isArray(data.accounts) ? data.accounts : []);
                setTotalBalance(Number(data.total_balance ?? 0));
                await loadStatus();
            }
        } catch {
            setNotice("Gagal menarik saldo Kas dan Bank Accurate.");
        } finally {
            setPulling(false);
        }
    };

    const handlePushInvoices = async (e: React.FormEvent) => {
        e.preventDefault();
        setPushing(true);
        setNotice(null);
        try {
            const res = await fetch("/accurate/api/push-invoices", {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    ...csrfHeaders(),
                },
                body: JSON.stringify({ date: invoiceDate }),
            });
            const data = (await res.json().catch(() => ({}))) as {
                message?: string;
            };
            if (!res.ok) {
                setNotice(
                    String(
                        data.message ||
                            `Gagal mengirim rekap faktur ke Accurate Online (HTTP ${res.status}).`,
                    ),
                );
                return;
            }
            setNotice(String(data.message || "Pengiriman faktur selesai."));
            await loadStatus();
        } catch {
            setNotice("Gagal mengirim rekap faktur ke Accurate Online.");
        } finally {
            setPushing(false);
        }
    };

    return (
        <SectionCard
            title="Sinkronisasi Langsung Accurate Online"
            subtitle={
                dbName
                    ? `Database aktif: ${dbName}`
                    : "Kirim rekap faktur penjualan harian dan tarik saldo kas/bank langsung tanpa unggah manual."
            }
            action={
                <div className="flex flex-wrap items-center gap-2">
                    {clientConfigured ? (
                        <a
                            href="/auth/accurate/redirect"
                            className={btn.secondary}
                        >
                            <Link2 className="h-3.5 w-3.5" />
                            {connected
                                ? "Otorisasi Ulang Accurate"
                                : "Sambungkan Akun Accurate"}
                        </a>
                    ) : (
                        <span className="inline-flex items-center rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-xs font-medium text-amber-900">
                            Minta Administrator menyambungkan akses Accurate di
                            pengaturan sistem.
                        </span>
                    )}
                    <button
                        type="button"
                        disabled={pulling}
                        onClick={() => void handlePullCashBank()}
                        className={btn.secondary}
                    >
                        <RefreshCw
                            className={`h-3.5 w-3.5 ${pulling ? "animate-spin" : ""}`}
                        />
                        {pulling ? "Menarik..." : "Tarik Saldo Kas dan Bank"}
                    </button>
                </div>
            }
        >
            <div className="space-y-4">
                {notice && (
                    <div className="rounded-xl border border-indigo-200 bg-indigo-50/70 px-3.5 py-2.5 text-xs text-navy">
                        {notice}
                    </div>
                )}

                <form
                    onSubmit={handlePushInvoices}
                    className="flex flex-wrap items-end gap-2.5 rounded-xl border border-border-subtle bg-surface-muted/40 p-3.5"
                >
                    <div>
                        <label className="mb-1 block text-[11px] font-semibold text-text-secondary">
                            Tanggal Rekap Penjualan
                        </label>
                        <input
                            type="date"
                            required
                            value={invoiceDate}
                            onChange={(e) => setInvoiceDate(e.target.value)}
                            className="h-9 rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px]"
                        />
                    </div>
                    <button
                        type="submit"
                        disabled={pushing}
                        className={btn.primary}
                    >
                        <Send className="h-3.5 w-3.5" />
                        {pushing
                            ? "Mengirim..."
                            : "Kirim Faktur Harian ke Accurate"}
                    </button>
                </form>

                {accounts.length > 0 && (
                    <div className="space-y-2">
                        <div className="flex items-center justify-between text-xs font-semibold text-text-primary">
                            <span className="inline-flex items-center gap-1.5">
                                <Landmark className="h-4 w-4 text-navy" />
                                Saldo Kas dan Bank Accurate
                            </span>
                            {totalBalance !== null && (
                                <span className="text-emerald-700 tabular-nums">
                                    Total {formatRupiah(totalBalance)}
                                </span>
                            )}
                        </div>
                        <div className="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-3">
                            {accounts.map((acc) => (
                                <div
                                    key={acc.id || acc.no}
                                    className="rounded-xl border border-border-subtle bg-surface p-3 text-xs"
                                >
                                    <p className="font-mono text-[10.5px] text-text-muted">
                                        {acc.no}
                                    </p>
                                    <p className="font-semibold text-text-primary">
                                        {acc.name}
                                    </p>
                                    <p className="mt-1 text-sm font-bold text-navy tabular-nums">
                                        {formatRupiah(acc.balance)}
                                    </p>
                                </div>
                            ))}
                        </div>
                    </div>
                )}

                {records.length > 0 && (
                    <div className="overflow-x-auto rounded-xl border border-border-subtle">
                        <table className="w-full text-left text-xs">
                            <thead className="border-b border-border-subtle bg-surface-muted/50 text-[11px] text-text-muted">
                                <tr>
                                    <th className="px-3 py-2">Aktivitas</th>
                                    <th className="px-3 py-2 text-right">
                                        Nominal
                                    </th>
                                    <th className="px-3 py-2">Status</th>
                                    <th className="px-3 py-2">Waktu</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-border-subtle">
                                {records.slice(0, 10).map((r) => (
                                    <tr key={r.id}>
                                        <td className="px-3 py-2">
                                            <p className="font-medium text-text-primary">
                                                {r.summary_text}
                                            </p>
                                            {r.error_message && (
                                                <p className="text-[10.5px] text-rose-600">
                                                    {r.error_message}
                                                </p>
                                            )}
                                        </td>
                                        <td className="px-3 py-2 text-right font-semibold tabular-nums">
                                            {formatRupiah(r.amount)}
                                        </td>
                                        <td className="px-3 py-2">
                                            <span
                                                className={`rounded-md px-2 py-0.5 text-[10.5px] font-semibold ${
                                                    r.status === "success"
                                                        ? "bg-emerald-50 text-emerald-700"
                                                        : "bg-rose-50 text-rose-700"
                                                }`}
                                            >
                                                {r.status === "success"
                                                    ? "Berhasil"
                                                    : "Gagal"}
                                            </span>
                                        </td>
                                        <td className="px-3 py-2 text-[11px] text-text-muted">
                                            {r.synced_at
                                                ? formatDateTime(r.synced_at)
                                                : "-"}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>
        </SectionCard>
    );
}
