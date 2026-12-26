import { Link, usePage } from "@inertiajs/react";
import {
    AlertTriangle,
    CheckCircle2,
    CircleDashed,
    PlugZap,
} from "lucide-react";
import { SectionCard } from "@/components/ui";
import type { ApiConnectionItem, SharedProps } from "@/types";

const STATUS_STYLE: Record<string, string> = {
    connected: "bg-emerald-50 text-emerald-800",
    sync_error: "bg-rose-50 text-rose-700",
    token_expired: "bg-rose-50 text-rose-700",
    needs_oauth: "bg-amber-50 text-amber-800",
    not_configured: "bg-surface-muted text-text-muted",
};

function StatusIcon({ status }: { status: string }) {
    if (status === "connected")
        return <CheckCircle2 className="h-4 w-4 shrink-0 text-emerald-600" />;
    if (status === "sync_error" || status === "token_expired")
        return <AlertTriangle className="h-4 w-4 shrink-0 text-rose-600" />;
    return <CircleDashed className="h-4 w-4 shrink-0 text-text-muted" />;
}

function Row({ item }: { item: ApiConnectionItem }) {
    return (
        <li className="flex flex-col gap-1.5 py-2.5 sm:flex-row sm:items-start sm:justify-between sm:gap-3">
            <div className="flex min-w-0 items-start gap-2">
                <StatusIcon status={item.status} />
                <div className="min-w-0">
                    <p className="text-[13px] font-semibold text-text-primary">
                        {item.name}
                    </p>
                    <p className="text-[12px] text-text-muted">{item.detail}</p>
                </div>
            </div>
            <div className="flex shrink-0 items-center gap-2 pl-6 sm:pl-0">
                <span
                    className={`rounded-md px-2 py-0.5 text-[11px] font-semibold ${STATUS_STYLE[item.status] ?? STATUS_STYLE.not_configured}`}
                >
                    {item.status_label}
                </span>
                {item.status !== "connected" && (
                    <Link
                        href={item.action_url}
                        className="text-[12px] font-medium text-navy hover:underline"
                    >
                        {item.action_label}
                    </Link>
                )}
            </div>
        </li>
    );
}

/**
 * Semua koneksi API dalam satu daftar: koneksi utama yang memicu peringatan,
 * lalu integrasi tambahan. Koneksi yang sinkronnya gagal terus tampil merah.
 */
export function ApiConnectionsCard() {
    const status = usePage<SharedProps>().props.apiConnectionStatus;
    if (!status) return null;

    const optional = status.optional_items ?? [];
    const optionalOn = optional.filter((i) => i.connected).length;
    const errors = status.items.filter(
        (i) => i.status === "sync_error" || i.status === "token_expired",
    ).length;

    return (
        <SectionCard
            title="Status semua koneksi API"
            subtitle={`Utama ${status.connected_count} dari ${status.total} tersambung${errors > 0 ? `, ${errors} bermasalah` : ""}. Tambahan ${optionalOn} dari ${optional.length} tersambung.`}
            action={<PlugZap className="h-4 w-4 text-text-muted" />}
        >
            <p className="text-[11px] font-semibold uppercase tracking-wide text-text-muted">
                Koneksi utama
            </p>
            <ul className="divide-y divide-border-subtle">
                {status.items.map((item) => (
                    <Row key={item.key} item={item} />
                ))}
            </ul>
            {optional.length > 0 && (
                <>
                    <p className="mt-4 text-[11px] font-semibold uppercase tracking-wide text-text-muted">
                        Integrasi tambahan, isi bila dipakai
                    </p>
                    <ul className="divide-y divide-border-subtle">
                        {optional.map((item) => (
                            <Row key={item.key} item={item} />
                        ))}
                    </ul>
                </>
            )}
        </SectionCard>
    );
}
