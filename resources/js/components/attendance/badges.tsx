import type {
    AttendanceStatus,
    RecordView,
} from "@/components/attendance/types";

const STATUS_TONE: Record<AttendanceStatus, string> = {
    on_time: "bg-emerald-50 text-emerald-700 ring-emerald-200",
    late: "bg-rose-50 text-rose-700 ring-rose-200",
    excused: "bg-sky-50 text-sky-700 ring-sky-200",
    sick: "bg-sky-50 text-sky-700 ring-sky-200",
    leave: "bg-sky-50 text-sky-700 ring-sky-200",
    field: "bg-violet-50 text-violet-700 ring-violet-200",
    absent: "bg-slate-100 text-slate-700 ring-slate-300",
};

const pill =
    "inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11.5px] font-semibold ring-1 ring-inset whitespace-nowrap";

export function StatusBadge({
    record,
}: {
    record: Pick<RecordView, "status" | "status_label" | "late_minutes">;
}) {
    return (
        <span className={`${pill} ${STATUS_TONE[record.status]}`}>
            {record.status_label}
            {record.status === "late" && record.late_minutes > 0
                ? ` ${record.late_minutes} menit`
                : ""}
        </span>
    );
}

export function ReviewBadge({
    status,
}: {
    status: RecordView["review_status"];
}) {
    if (status === "approved") return null;
    return status === "pending" ? (
        <span className={`${pill} bg-amber-50 text-amber-800 ring-amber-200`}>
            Perlu review
        </span>
    ) : (
        <span className={`${pill} bg-rose-50 text-rose-700 ring-rose-200`}>
            Ditolak
        </span>
    );
}

export function AiBadge({ record }: { record: RecordView }) {
    if (!record.ai_status) return null;
    const map = {
        verified: [
            "Terverifikasi AI",
            "bg-emerald-50 text-emerald-700 ring-emerald-200",
        ],
        needs_review: [
            "AI: perlu dicek",
            "bg-amber-50 text-amber-800 ring-amber-200",
        ],
        rejected: ["AI: tidak lolos", "bg-rose-50 text-rose-700 ring-rose-200"],
        manual_fallback: [
            "AI tidak tersedia",
            "bg-slate-100 text-slate-600 ring-slate-300",
        ],
    } as const;
    const [text, tone] = map[record.ai_status];
    return (
        <span className={`${pill} ${tone}`}>
            {text}
            {record.ai_score !== null ? ` · ${record.ai_score}` : ""}
        </span>
    );
}

export function minutesLabel(total: number | null): string {
    if (total === null) return "-";
    const h = Math.floor(total / 60);
    const m = total % 60;
    if (h === 0) return `${m} menit`;
    return m === 0 ? `${h} jam` : `${h} jam ${m} menit`;
}

export function hm(value: string | null): string {
    return value ? value.slice(0, 5) : "-";
}

export function zoneLabel(record: RecordView): string | null {
    if (record.distance === null) return null;
    const base = `${record.distance.toLocaleString("id-ID")} m dari ${record.location ?? "kantor"}`;
    if (record.zone === "gray") return `${base}, di tepi zona`;
    if (record.zone === "out") return `${base}, di luar zona`;
    return base;
}
