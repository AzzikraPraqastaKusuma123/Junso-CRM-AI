import { Link, router, useForm, usePage } from "@inertiajs/react";
import {
    Camera,
    Check,
    CheckCircle2,
    ChevronDown,
    ChevronUp,
    ExternalLink,
    FileText,
    Film,
    MapPin,
    MessageSquare,
    Paperclip,
    Pin,
    PinOff,
    Plus,
    Search,
    Send,
    StickyNote,
    User,
    Users,
    X,
} from "lucide-react";
import { useEffect, useRef, useState } from "react";
import { LiveCameraModal } from "@/components/live-camera-modal";
import {
    attachmentProblem,
    formatBytes,
    isVideoFile,
    MAX_FILES,
} from "@/components/not/file-rules";
import { RecipientPicker } from "@/components/not/recipient-picker";
import type {
    PinnedNoteItem,
    QuickAssigneeOption,
    SharedProps,
    TaskPriorityCode,
    UserRoleCode,
} from "@/types";

const TASK_CATEGORIES = [
    { value: "operasional", label: "Operasional Harian" },
    { value: "packing_order", label: "Kirim Pesanan" },
    { value: "cek_stok", label: "Cek Stok Gudang" },
    { value: "crm_followup", label: "Follow-up Pelanggan" },
    { value: "lainnya", label: "Lainnya" },
] as const;

const TASK_PRIORITIES: Array<{ value: TaskPriorityCode; label: string }> = [
    { value: "normal", label: "Normal" },
    { value: "high", label: "Tinggi" },
    { value: "urgent", label: "Urgent" },
];

function getTodayWib(): string {
    try {
        return new Intl.DateTimeFormat("en-CA", {
            timeZone: "Asia/Jakarta",
        }).format(new Date());
    } catch {
        return new Date().toISOString().slice(0, 10);
    }
}

export type AvatarPresetKey =
    | "owner_female"
    | "owner_hijab"
    | "staff_casual"
    | "staff_cap"
    | "staff_female"
    | "admin_ops";

export const AVATAR_PRESETS: Array<{
    key: AvatarPresetKey;
    label: string;
    roleHint: string;
}> = [
    { key: "owner_female", label: "Owner Perempuan", roleHint: "Owner" },
    { key: "owner_hijab", label: "Owner Hijab", roleHint: "Owner" },
    { key: "staff_casual", label: "Karyawan Santai", roleHint: "Staf" },
    { key: "staff_cap", label: "Karyawan Gudang", roleHint: "Staf" },
    { key: "staff_female", label: "Karyawan Perempuan", roleHint: "Staf" },
    { key: "admin_ops", label: "Admin Sistem", roleHint: "Admin" },
];

function HumanPortraitSvg({
    preset,
    className = "h-full w-full",
}: {
    preset: AvatarPresetKey;
    className?: string;
}) {
    const isOwnerLook = preset === "owner_female" || preset === "owner_hijab";
    const isAdminLook = preset === "admin_ops";
    const bgSolid = isOwnerLook
        ? "bg-[#2C3B7E]"
        : isAdminLook
          ? "bg-slate-700"
          : "bg-teal-700";

    if (preset === "owner_female" || preset === "staff_female") {
        const shirtColor = preset === "owner_female" ? "#FDE68A" : "#CCFBF1";
        const hairColor = preset === "owner_female" ? "#2E1065" : "#1E293B";
        return (
            <div
                className={`flex items-center justify-center rounded-full ${bgSolid} ${className}`}
            >
                <svg
                    viewBox="0 0 40 40"
                    className="h-[88%] w-[88%]"
                    fill="none"
                >
                    {/* Rambut panjang perempuan */}
                    <path
                        d="M11 18c0-6.2 4-10.5 9-10.5s9 4.3 9 10.5v7.5c0 1.4-1.2 2.5-2.5 2.5h-13C12.2 28 11 26.9 11 25.5V18Z"
                        fill={hairColor}
                    />
                    {/* Bahu / blazer */}
                    <path
                        d="M8.5 36.5c1-5.6 5.2-8.5 11.5-8.5s10.5 2.9 11.5 8.5"
                        fill={shirtColor}
                    />
                    {/* Wajah */}
                    <circle cx="20" cy="18.2" r="6.3" fill="#FCD5B5" />
                    {/* Poni rapi */}
                    <path
                        d="M13.8 17c1.6-3.2 4.3-4.6 7.5-4.3 2.5.2 4.1 1.6 4.9 4-.8-3.8-3.3-6.1-6.5-6.1-3.4 0-5.8 2.4-5.9 6.4Z"
                        fill={hairColor}
                    />
                    {/* Mata dan senyum */}
                    <circle cx="17.8" cy="18.4" r="0.8" fill="#1E1B4B" />
                    <circle cx="22.2" cy="18.4" r="0.8" fill="#1E1B4B" />
                    <path
                        d="M18 21.1c1.1.9 2.9.9 4 0"
                        stroke="#BE185D"
                        strokeWidth="1.2"
                        strokeLinecap="round"
                    />
                </svg>
            </div>
        );
    }

    if (preset === "owner_hijab") {
        return (
            <div
                className={`flex items-center justify-center rounded-full ${bgSolid} ${className}`}
            >
                <svg
                    viewBox="0 0 40 40"
                    className="h-[88%] w-[88%]"
                    fill="none"
                >
                    <path
                        d="M10.5 19.5c0-6.5 4.2-11.2 9.5-11.2s9.5 4.7 9.5 11.2V31c-2.5 2.4-5.9 3.6-9.5 3.6s-7-1.2-9.5-3.6V19.5Z"
                        fill="#FDF2F8"
                    />
                    <path
                        d="M8.5 36.5c1.2-5.2 5.4-7.8 11.5-7.8s10.3 2.6 11.5 7.8"
                        fill="#FBCFE8"
                    />
                    <circle cx="20" cy="18.4" r="5.9" fill="#FCD5B5" />
                    <circle cx="17.9" cy="18.3" r="0.8" fill="#1E1B4B" />
                    <circle cx="22.1" cy="18.3" r="0.8" fill="#1E1B4B" />
                    <path
                        d="M18.1 21c1 .9 2.8.9 3.8 0"
                        stroke="#BE185D"
                        strokeWidth="1.2"
                        strokeLinecap="round"
                    />
                </svg>
            </div>
        );
    }

    const shirtColor =
        preset === "admin_ops"
            ? "#CBD5E1"
            : preset === "staff_cap"
              ? "#99F6E4"
              : "#E2E8F0";
    return (
        <div
            className={`flex items-center justify-center rounded-full ${bgSolid} ${className}`}
        >
            <svg viewBox="0 0 40 40" className="h-[88%] w-[88%]" fill="none">
                <path
                    d="M8.5 36.5c1-5.6 5.2-8.5 11.5-8.5s10.5 2.9 11.5 8.5"
                    fill={shirtColor}
                />
                <circle cx="20" cy="18.2" r="6.3" fill="#FCD5B5" />
                {preset === "staff_cap" ? (
                    <>
                        <path
                            d="M13.3 15.5c.8-4 3.5-6 6.8-6 3.5 0 6.2 2 6.8 6H13.3Z"
                            fill="#0F766E"
                        />
                        <path
                            d="M12.5 15.5h17"
                            stroke="#115E59"
                            strokeWidth="2"
                            strokeLinecap="round"
                        />
                    </>
                ) : (
                    <path
                        d="M13.7 16.4c.5-4.3 3.1-6.5 6.4-6.5 3.4 0 5.9 2.1 6.2 6.5-1.7-1.6-3.9-2.4-6.2-2.4-2.4 0-4.6.8-6.4 2.4Z"
                        fill="#0F172A"
                    />
                )}
                <circle cx="17.8" cy="18.6" r="0.8" fill="#0F172A" />
                <circle cx="22.2" cy="18.6" r="0.8" fill="#0F172A" />
                <path
                    d="M18 21.3c1.1.8 2.9.8 4 0"
                    stroke="#0F766E"
                    strokeWidth="1.2"
                    strokeLinecap="round"
                />
            </svg>
        </div>
    );
}

export function RolePersonAvatar({
    variant,
    avatarUrl,
    preset,
    size = "md",
    dotClass,
    title,
}: {
    variant: "owner" | "karyawan" | "admin" | "team";
    avatarUrl?: string | null;
    preset?: string | null;
    size?: "xs" | "sm" | "md" | "lg";
    dotClass?: string;
    title?: string;
}) {
    const sizeBox =
        size === "xs"
            ? "h-5 w-5"
            : size === "sm"
              ? "h-7 w-7"
              : size === "lg"
                ? "h-12 w-12"
                : "h-10 w-10";
    const sizeIcon =
        size === "xs"
            ? "h-3 w-3"
            : size === "sm"
              ? "h-3.5 w-3.5"
              : size === "lg"
                ? "h-6 w-6"
                : "h-4 w-4";

    const [imgFailed, setImgFailed] = useState(false);

    useEffect(() => {
        setImgFailed(false);
    }, [avatarUrl]);

    const resolvedPreset: AvatarPresetKey =
        preset === "owner_female" ||
        preset === "owner_hijab" ||
        preset === "staff_casual" ||
        preset === "staff_cap" ||
        preset === "staff_female" ||
        preset === "admin_ops"
            ? preset
            : variant === "owner"
              ? "owner_female"
              : variant === "admin"
                ? "admin_ops"
                : "staff_casual";

    return (
        <div
            title={title}
            className="relative inline-flex shrink-0 items-center justify-center"
        >
            {variant === "team" ? (
                <div
                    className={`flex items-center justify-center rounded-full bg-indigo-600 text-white shadow-xs ${sizeBox}`}
                >
                    <Users className={sizeIcon} />
                </div>
            ) : avatarUrl && !imgFailed ? (
                <img
                    src={avatarUrl}
                    alt={title ?? "Avatar"}
                    onError={() => setImgFailed(true)}
                    className={`rounded-full border border-border-subtle object-cover shadow-xs ${sizeBox}`}
                />
            ) : (
                <HumanPortraitSvg preset={resolvedPreset} className={sizeBox} />
            )}
            {dotClass && (
                <span
                    className={`absolute -right-0.5 -bottom-0.5 h-2.5 w-2.5 rounded-full ring-2 ring-surface ${dotClass}`}
                />
            )}
        </div>
    );
}

export function resolvePageContext(currentUrl: string): {
    path: string;
    label: string;
    defaultCategory: string;
} {
    const rawPath = (currentUrl || "/owner").split("#")[0] || "/owner";
    const pathname = rawPath.split("?")[0] || "/owner";

    if (pathname === "/owner/audit") {
        return {
            path: rawPath,
            label: "Audit Keamanan",
            defaultCategory: "operasional",
        };
    }
    if (pathname === "/owner") {
        return {
            path: rawPath,
            label: "Laporan Toko",
            defaultCategory: "operasional",
        };
    }
    if (/^\/orders\/\d+/.test(pathname)) {
        return {
            path: rawPath,
            label: "Detail Pesanan",
            defaultCategory: "packing_order",
        };
    }
    if (pathname.startsWith("/orders")) {
        return {
            path: rawPath,
            label: "Pesanan",
            defaultCategory: "packing_order",
        };
    }
    if (pathname.startsWith("/inventory")) {
        return {
            path: rawPath,
            label: "Stok Produk",
            defaultCategory: "cek_stok",
        };
    }
    if (/^\/customers\/\d+/.test(pathname)) {
        return {
            path: rawPath,
            label: "Detail Pelanggan",
            defaultCategory: "crm_followup",
        };
    }
    if (pathname.startsWith("/customers")) {
        return {
            path: rawPath,
            label: "Pelanggan",
            defaultCategory: "crm_followup",
        };
    }
    if (pathname.startsWith("/finance")) {
        return {
            path: rawPath,
            label: "Keuangan",
            defaultCategory: "operasional",
        };
    }
    if (pathname.startsWith("/warehouse")) {
        return {
            path: rawPath,
            label: "Gudang",
            defaultCategory: "cek_stok",
        };
    }
    if (pathname.startsWith("/tasks")) {
        return {
            path: rawPath,
            label: "Catatan Tim",
            defaultCategory: "operasional",
        };
    }
    if (pathname === "/karyawan") {
        return {
            path: rawPath,
            label: "Beranda Karyawan",
            defaultCategory: "operasional",
        };
    }
    if (pathname.startsWith("/live")) {
        return {
            path: rawPath,
            label: "LIVE dan Konten",
            defaultCategory: "konten_live",
        };
    }
    if (pathname.startsWith("/sales-analytics")) {
        return {
            path: rawPath,
            label: "Analisis Penjualan",
            defaultCategory: "konten_live",
        };
    }
    if (pathname.startsWith("/affiliates")) {
        return {
            path: rawPath,
            label: "Data Affiliate",
            defaultCategory: "operasional",
        };
    }
    if (pathname.startsWith("/account/security")) {
        return {
            path: rawPath,
            label: "Keamanan Akun",
            defaultCategory: "lainnya",
        };
    }

    return {
        path: rawPath,
        label: "Halaman Kerja",
        defaultCategory: "operasional",
    };
}

export function isStaffNavigablePath(path: string | null | undefined): boolean {
    if (!path || !path.startsWith("/") || path.startsWith("//")) {
        return false;
    }

    return (
        !path.startsWith("/owner") &&
        !path.startsWith("/admin") &&
        !path.startsWith("/finance")
    );
}

export function AssigneePicker({
    assignees,
    value,
    onChange,
}: {
    assignees: QuickAssigneeOption[];
    value: string;
    onChange: (value: string) => void;
}) {
    const [open, setOpen] = useState(false);
    const [search, setSearch] = useState("");
    const q = search.trim().toLowerCase();

    const selected = assignees.find((emp) => String(emp.id) === value) ?? null;

    const filtered = assignees.filter((emp) => {
        if (!q) return true;
        return (
            emp.name.toLowerCase().includes(q) ||
            (emp.email ?? "").toLowerCase().includes(q) ||
            emp.role_label.toLowerCase().includes(q)
        );
    });

    const handlePick = (nextVal: string) => {
        onChange(nextVal);
        setOpen(false);
        setSearch("");
    };

    return (
        <div className="space-y-1.5">
            <div className="flex items-center justify-between gap-2">
                <p className="text-xs font-semibold text-text-primary">
                    Untuk siapa?
                </p>
                <span className="text-[11px] text-text-muted">
                    {assignees.length} akun
                </span>
            </div>

            <button
                type="button"
                onClick={() => setOpen((prev) => !prev)}
                className="flex w-full items-center justify-between gap-2 rounded-xl border border-border-subtle bg-surface-muted/45 px-3 py-2 text-left transition-colors hover:border-navy"
            >
                <span className="flex min-w-0 items-center gap-2.5">
                    {selected ? (
                        <RolePersonAvatar
                            variant={
                                selected.role_label === "Owner"
                                    ? "owner"
                                    : "karyawan"
                            }
                            avatarUrl={selected.avatar_url}
                            preset={selected.avatar_preset}
                            size="xs"
                        />
                    ) : (
                        <RolePersonAvatar variant="team" size="xs" />
                    )}
                    {selected ? (
                        <span className="truncate text-xs text-text-primary">
                            <strong className="font-semibold">
                                {selected.name}
                            </strong>
                            <span className="ml-1.5 text-[11px] text-text-muted">
                                {selected.role_label}
                                {selected.email ? ` · ${selected.email}` : ""}
                            </span>
                        </span>
                    ) : (
                        <span className="truncate text-xs font-semibold text-text-primary">
                            Semua Tim
                        </span>
                    )}
                </span>
                <span className="inline-flex shrink-0 items-center gap-1 text-[11px] font-semibold text-navy">
                    Ganti
                    {open ? (
                        <ChevronUp className="h-3.5 w-3.5" />
                    ) : (
                        <ChevronDown className="h-3.5 w-3.5" />
                    )}
                </span>
            </button>

            {open && (
                <div className="rounded-xl border border-border-subtle bg-surface p-2 shadow-lg">
                    <button
                        type="button"
                        onClick={() => handlePick("")}
                        className={`flex w-full items-center justify-between gap-2 rounded-lg border px-2.5 py-2 text-left text-xs font-semibold transition-colors ${
                            value === ""
                                ? "border-navy bg-indigo-50 text-navy"
                                : "border-transparent text-text-primary hover:bg-surface-muted/70"
                        }`}
                    >
                        <span className="flex items-center gap-2.5">
                            <RolePersonAvatar variant="team" size="xs" />
                            <span>Semua Karyawan</span>
                        </span>
                        {value === "" && (
                            <Check className="h-3.5 w-3.5 shrink-0 text-navy" />
                        )}
                    </button>

                    <div className="relative mt-1.5">
                        <Search className="pointer-events-none absolute top-1/2 left-2.5 h-3.5 w-3.5 -translate-y-1/2 text-text-muted" />
                        <input
                            type="search"
                            autoFocus
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder="Cari nama atau email karyawan..."
                            className="w-full rounded-lg border border-border-subtle bg-surface-muted/40 py-1.5 pr-7 pl-8 text-[14px] sm:text-[13px] text-text-primary outline-none focus:border-navy focus:bg-surface"
                        />
                        {search && (
                            <button
                                type="button"
                                onClick={() => setSearch("")}
                                aria-label="Hapus pencarian"
                                className="absolute top-1/2 right-2 -translate-y-1/2 text-text-muted hover:text-text-primary"
                            >
                                <X className="h-3 w-3" />
                            </button>
                        )}
                    </div>

                    <div className="mt-1.5 max-h-40 space-y-0.5 overflow-y-auto pr-0.5">
                        {filtered.length === 0 ? (
                            <p className="py-2.5 text-center text-[11px] text-text-muted">
                                Akun tidak ditemukan.
                            </p>
                        ) : (
                            filtered.map((emp) => {
                                const isSelected = value === String(emp.id);
                                return (
                                    <button
                                        key={emp.id}
                                        type="button"
                                        onClick={() =>
                                            handlePick(String(emp.id))
                                        }
                                        className={`flex w-full items-center justify-between gap-2 rounded-lg px-2.5 py-1.5 text-left transition-colors ${
                                            isSelected
                                                ? "bg-indigo-50 text-navy"
                                                : "text-text-primary hover:bg-surface-muted/60"
                                        }`}
                                    >
                                        <div className="flex min-w-0 items-center gap-2.5">
                                            <RolePersonAvatar
                                                variant={
                                                    emp.role_label === "Owner"
                                                        ? "owner"
                                                        : "karyawan"
                                                }
                                                avatarUrl={emp.avatar_url}
                                                preset={emp.avatar_preset}
                                                size="sm"
                                            />
                                            <div className="min-w-0">
                                                <p className="truncate text-xs font-semibold">
                                                    {emp.name}
                                                    {emp.role_label ===
                                                        "Owner" && (
                                                        <span className="ml-1.5 rounded bg-indigo-50 px-1.5 py-0.5 text-[10px] font-semibold text-navy">
                                                            Owner
                                                        </span>
                                                    )}
                                                </p>
                                                <p className="truncate text-[11px] text-text-muted">
                                                    {emp.email ||
                                                        emp.role_label}
                                                </p>
                                            </div>
                                        </div>
                                        {isSelected && (
                                            <Check className="h-3.5 w-3.5 shrink-0 text-navy" />
                                        )}
                                    </button>
                                );
                            })
                        )}
                    </div>
                </div>
            )}
        </div>
    );
}

export function OwnerQuickNoteModal({
    open,
    onClose,
    currentUrl,
    assignees,
    currentUserId = null,
    canPin = true,
}: {
    open: boolean;
    onClose: () => void;
    currentUrl: string;
    assignees: QuickAssigneeOption[];
    currentUserId?: number | null;
    canPin?: boolean;
}) {
    const context = resolvePageContext(currentUrl);
    const page = usePage<SharedProps>();
    const quickChatGroups = page.props.quickChatGroups ?? [];

    const form = useForm({
        title: "",
        description: "",
        group_id: null as number | null,
        recipient_ids: [] as number[],
        category: context.defaultCategory,
        priority: (canPin ? "high" : "normal") as TaskPriorityCode,
        task_date: getTodayWib(),
        due_time: "17:00",
        is_pinned_note: canPin,
        source_path: context.path,
        source_label: context.label,
        attachments: [] as File[],
    });
    const [cameraOpen, setCameraOpen] = useState(false);
    const [showOptions, setShowOptions] = useState(false);
    const noteFileRef = useRef<HTMLInputElement | null>(null);
    const [fileNotice, setFileNotice] = useState<string | null>(null);
    const [sendError, setSendError] = useState<string | null>(null);
    const [dragOver, setDragOver] = useState(false);
    /** Status kirim per file: file ke berapa, dari berapa, dan persen unggahnya. */
    const [sending, setSending] = useState<{
        index: number;
        total: number;
        name: string;
        pct: number;
    } | null>(null);
    /** NOT sudah dibuat tetapi sebagian file belum terkirim. Kirim lagi meneruskan ke ruang NOT ini. */
    const [pendingTaskIds, setPendingTaskIds] = useState<number[]>([]);
    const cancelledRef = useRef(false);
    const cancelRef = useRef<(() => void) | null>(null);

    /** Tambah file ke Note, sampai MAX_FILES file. File bermasalah dilewati dan disebutkan. */
    const addFiles = (picked: File[]) => {
        const problems: string[] = [];
        const ok = picked.filter((f) => {
            const problem = attachmentProblem(f);
            if (problem) problems.push(problem);
            return !problem;
        });
        const room = Math.max(0, MAX_FILES - form.data.attachments.length);
        if (ok.length > room) {
            problems.push(
                `Maksimal ${MAX_FILES} file sekali kirim. ${ok.length - room} file tidak ditambahkan.`,
            );
        }
        const next = [...form.data.attachments, ...ok.slice(0, room)];
        const totalMb =
            next.reduce((sum, f) => sum + f.size, 0) / (1024 * 1024);
        if (totalMb > 250) {
            problems.push(
                "Total file lebih dari 250 MB. Kirim sebagian dulu, sisanya lewat chat NOT.",
            );
            setFileNotice(problems.join(" "));
            return;
        }
        setFileNotice(problems.length > 0 ? problems.join(" ") : null);
        form.setData("attachments", next);
    };

    useEffect(() => {
        if (!open) {
            setPendingTaskIds([]);
            setSendError(null);
            setDragOver(false);
            return;
        }
        const ctx = resolvePageContext(currentUrl);
        const today = getTodayWib();
        setShowOptions(false);
        form.setData((prev) => ({
            ...prev,
            category: ctx.defaultCategory,
            task_date: today,
            source_path: ctx.path,
            source_label: ctx.label,
        }));
    }, [open, currentUrl]);

    useEffect(() => {
        if (!open) {
            return;
        }
        const onKeyDown = (e: KeyboardEvent) => {
            if (e.key === "Escape") {
                onClose();
            }
        };
        window.addEventListener("keydown", onKeyDown);
        return () => window.removeEventListener("keydown", onKeyDown);
    }, [open, onClose]);

    if (!open) {
        return null;
    }

    const finishSend = () => {
        setSending(null);
        setPendingTaskIds([]);
        setSendError(null);
        setFileNotice(null);
        form.reset("title", "description", "attachments", "group_id");
        if (noteFileRef.current) noteFileRef.current.value = "";
        onClose();
    };

    const httpProblem = (status: number) =>
        status === 413
            ? "Ukuran file melebihi batas server. Naikkan batas unggah PHP di hPanel, atau kirim file yang lebih kecil."
            : status === 419
              ? "Sesi login sudah habis. Muat ulang halaman lalu kirim lagi."
              : `Server menolak kiriman, kode ${status}. Coba kirim lagi sebentar lagi.`;

    /** Kirim satu file ke NOT yang sudah ada. Hasilnya null bila berhasil, atau pesan masalahnya. */
    const uploadOne = (taskId: number, file: File) =>
        new Promise<string | null>((resolve) => {
            router.post(
                `/tasks/${taskId}/messages`,
                { message: "", attachment: file },
                {
                    forceFormData: true,
                    preserveState: true,
                    preserveScroll: true,
                    showProgress: false,
                    onCancelToken: (token) => {
                        cancelRef.current = () => token.cancel();
                    },
                    onProgress: (p) =>
                        setSending((cur) =>
                            cur
                                ? {
                                      ...cur,
                                      pct: Math.round(p?.percentage ?? 0),
                                  }
                                : cur,
                        ),
                    onSuccess: () => resolve(null),
                    onError: (errs) =>
                        resolve(
                            Object.values(errs)[0] ?? "File gagal dikirim.",
                        ),
                    onCancel: () => resolve("cancel"),
                    onHttpException: (res) => {
                        resolve(httpProblem(res.status));
                        return false;
                    },
                    onNetworkError: () => {
                        resolve("Koneksi internet terputus.");
                        return false;
                    },
                    onFinish: () => resolve("Server tidak memberi jawaban."),
                },
            );
        });

    /** Kirim sisa file satu per satu ke ruang NOT tujuan (termasuk multi-japri). Berhenti di file yang gagal. */
    const runQueue = async (taskIds: number[], files: File[], done: number) => {
        const total = done + files.length;
        for (let i = 0; i < files.length; i++) {
            if (cancelledRef.current) {
                break;
            }
            setSending({
                index: done + i + 1,
                total,
                name: files[i].name,
                pct: 0,
            });
            let problem: string | null = null;
            for (const tid of taskIds) {
                if (cancelledRef.current) {
                    problem = "cancel";
                    break;
                }
                problem = await uploadOne(tid, files[i]);
                if (problem !== null) {
                    break;
                }
            }
            if (problem !== null || cancelledRef.current) {
                const left = files.slice(i);
                setSending(null);
                setPendingTaskIds(taskIds);
                form.setData("attachments", left);
                setSendError(
                    problem === "cancel" || problem === null
                        ? `Pengiriman dihentikan. NOT sudah terkirim, ${left.length} file belum. Tekan Kirim untuk melanjutkan.`
                        : `${files[i].name}: ${problem} NOT sudah terkirim, ${left.length} file belum. Tekan Kirim untuk mencoba lagi.`,
                );
                return;
            }
        }
        finishSend();
    };

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        if (sending) {
            return;
        }
        const files = form.data.attachments;
        cancelledRef.current = false;
        setSendError(null);

        // NOT sudah dibuat sebelumnya, tinggal lanjutkan file yang tersisa.
        if (pendingTaskIds.length > 0) {
            if (files.length === 0) {
                finishSend();
                return;
            }
            void runQueue(pendingTaskIds, files, 0);
            return;
        }

        if (
            !form.data.description.trim() &&
            !form.data.title.trim() &&
            files.length === 0
        ) {
            return;
        }
        const [first, ...rest] = files;
        form.transform((data) => ({
            ...data,
            title: data.title,
            due_time: showOptions ? data.due_time : "",
            attachments: first ? [first] : [],
        }));
        if (first) {
            setSending({
                index: 1,
                total: files.length,
                name: first.name,
                pct: 0,
            });
        }
        form.post("/tasks", {
            forceFormData: Boolean(first),
            preserveState: true,
            preserveScroll: true,
            showProgress: false,
            onCancelToken: (token) => {
                cancelRef.current = () => token.cancel();
            },
            onProgress: (p) =>
                setSending((cur) =>
                    cur ? { ...cur, pct: Math.round(p?.percentage ?? 0) } : cur,
                ),
            onSuccess: (page) => {
                const flash = (
                    page.props as {
                        flash?: {
                            created_task_id?: number | null;
                            created_task_ids?: number[] | null;
                        };
                    }
                ).flash;
                const taskIds =
                    flash?.created_task_ids && flash.created_task_ids.length > 0
                        ? flash.created_task_ids
                        : flash?.created_task_id
                          ? [flash.created_task_id]
                          : [];
                if (rest.length > 0 && taskIds.length > 0) {
                    void runQueue(taskIds, rest, 1);
                    return;
                }
                finishSend();
            },
            onError: () => setSending(null),
            onCancel: () => {
                setSending(null);
                setSendError(
                    "Pengiriman dibatalkan. Semua file masih terpilih, bisa dikirim ulang.",
                );
            },
            onHttpException: (res) => {
                setSending(null);
                setSendError(httpProblem(res.status));
                return false;
            },
            onNetworkError: () => {
                setSending(null);
                setSendError(
                    "Koneksi internet terputus. Semua file masih terpilih, bisa dikirim ulang.",
                );
                return false;
            },
        });
    };

    const cancelSend = () => {
        cancelledRef.current = true;
        cancelRef.current?.();
        form.cancel();
    };

    const onDropFiles = (e: React.DragEvent) => {
        if (e.dataTransfer.files.length === 0) {
            return;
        }
        e.preventDefault();
        setDragOver(false);
        if (!sending) {
            addFiles(Array.from(e.dataTransfer.files));
        }
    };

    const noteError = form.errors.title || form.errors.description;
    const allErrors = form.errors as Record<string, string | undefined>;
    const attachmentError =
        allErrors.attachments ??
        allErrors.attachment ??
        Object.entries(allErrors).find(([k]) =>
            k.startsWith("attachments."),
        )?.[1];
    const recipientError = Object.entries(allErrors).find(([k]) =>
        k.startsWith("recipient_ids"),
    )?.[1];
    const otherError = Object.entries(allErrors).find(
        ([k]) =>
            !["title", "description"].includes(k) &&
            !k.startsWith("attachment") &&
            !k.startsWith("recipient_ids"),
    )?.[1];
    const pct = sending?.pct ?? 0;

    return (
        <div
            className="fixed inset-0 z-50 flex items-end justify-center bg-slate-950/45 p-0 sm:items-center sm:p-4"
            role="dialog"
            aria-modal="true"
            aria-labelledby="owner-quick-note-title"
            onDragOver={(e) => {
                if (Array.from(e.dataTransfer.types).includes("Files")) {
                    e.preventDefault();
                    e.dataTransfer.dropEffect = sending ? "none" : "copy";
                    if (!sending) setDragOver(true);
                }
            }}
            onDragLeave={(e) => {
                if (!e.currentTarget.contains(e.relatedTarget as Node | null)) {
                    setDragOver(false);
                }
            }}
            onDrop={onDropFiles}
        >
            <div className="fixed inset-0" onClick={onClose} />
            <div className="relative z-10 max-h-[92dvh] w-full max-w-md overflow-y-auto rounded-t-[12px] border border-border-subtle bg-surface p-5 pb-[max(1.25rem,env(safe-area-inset-bottom))] shadow-xl sm:rounded-[12px] sm:p-6">
                {dragOver && (
                    <div className="pointer-events-none absolute inset-2 z-20 flex flex-col items-center justify-center gap-2 rounded-[10px] border-2 border-dashed border-navy bg-surface/95 text-center">
                        <Paperclip className="h-6 w-6 text-navy" />
                        <p className="text-sm font-semibold text-navy">
                            Lepas file di sini
                        </p>
                        <p className="text-[11px] text-text-muted">
                            Sampai {MAX_FILES} file sekali kirim
                        </p>
                    </div>
                )}
                <div className="flex items-start justify-between gap-3">
                    <div>
                        <h2
                            id="owner-quick-note-title"
                            className="text-base font-semibold text-text-primary"
                        >
                            Kirim Note
                        </h2>
                        <p className="mt-0.5 text-xs text-text-muted">
                            Halaman: <strong>{context.label}</strong>
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Tutup modal catatan"
                        className="rounded-xl p-1.5 text-text-muted hover:bg-surface-muted hover:text-text-primary"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>

                <form
                    onSubmit={handleSubmit}
                    onPaste={(e) => {
                        const pasted = Array.from(e.clipboardData.files);
                        if (pasted.length > 0 && !sending) {
                            e.preventDefault();
                            addFiles(pasted);
                        }
                    }}
                    className="mt-4 space-y-3.5"
                >
                    {pendingTaskIds.length > 0 && (
                        <p className="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-[11px] font-semibold text-amber-900">
                            NOT sudah terkirim. File yang tersisa akan masuk ke
                            ruang NOT yang sama.
                        </p>
                    )}
                    <RecipientPicker
                        people={assignees}
                        value={form.data.recipient_ids}
                        groups={quickChatGroups}
                        selectedGroupId={form.data.group_id}
                        onSelectGroup={(groupId) =>
                            form.setData("group_id", groupId)
                        }
                        currentUserId={currentUserId}
                        allowMulti
                        onChange={(ids) => form.setData("recipient_ids", ids)}
                    />
                    {recipientError && (
                        <p className="-mt-2 text-[11px] text-rose-600">
                            {recipientError}
                        </p>
                    )}

                    <div>
                        <label
                            htmlFor="quick-note-text"
                            className="mb-1 block text-xs font-semibold text-text-primary"
                        >
                            Tulis Note *
                        </label>
                        <textarea
                            id="quick-note-text"
                            rows={3}
                            autoFocus
                            value={form.data.description}
                            onChange={(e) =>
                                form.setData("description", e.target.value)
                            }
                            placeholder={
                                canPin
                                    ? "Contoh: Cek order Shopee dan foto paket sebelum jam 3 sore..."
                                    : "Contoh: Laporan stok, koordinasi packing, atau pertanyaan ke Owner dan tim..."
                            }
                            className="w-full rounded-lg border border-border-subtle px-3.5 py-2.5 text-[14px] sm:text-[13px] text-text-primary outline-none focus:border-navy"
                        />
                        {noteError && (
                            <p className="mt-1 text-[11px] text-rose-600">
                                {noteError}
                            </p>
                        )}
                    </div>

                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div className="flex flex-wrap items-center gap-1">
                            {TASK_PRIORITIES.map((p) => {
                                const active = form.data.priority === p.value;
                                return (
                                    <button
                                        key={p.value}
                                        type="button"
                                        onClick={() =>
                                            form.setData("priority", p.value)
                                        }
                                        className={`rounded-lg border px-2.5 py-1 text-[11px] font-semibold transition-colors ${
                                            active
                                                ? p.value === "urgent"
                                                    ? "border-rose-600 bg-rose-600 text-white"
                                                    : p.value === "high"
                                                      ? "border-amber-600 bg-amber-600 text-white"
                                                      : "border-navy bg-navy text-white"
                                                : "border-border-subtle bg-surface-muted/50 text-text-muted hover:text-text-primary"
                                        }`}
                                    >
                                        {p.label}
                                    </button>
                                );
                            })}
                        </div>

                        {canPin &&
                            form.data.group_id === null &&
                            form.data.recipient_ids.length > 0 && (
                            <label className="flex cursor-pointer items-center gap-1.5 rounded-lg border border-indigo-200 bg-indigo-50/70 px-2.5 py-1 text-[11px] font-semibold text-navy">
                                <input
                                    type="checkbox"
                                    checked={form.data.is_pinned_note}
                                    onChange={(e) =>
                                        form.setData(
                                            "is_pinned_note",
                                            e.target.checked,
                                        )
                                    }
                                    className="h-3.5 w-3.5 accent-navy"
                                />
                                Tempel di layar staf
                            </label>
                        )}
                    </div>

                    <div>
                        <input
                            ref={noteFileRef}
                            type="file"
                            multiple
                            onChange={(e) => {
                                addFiles(Array.from(e.target.files ?? []));
                                e.target.value = "";
                            }}
                            className="hidden"
                        />
                        <div className="flex flex-wrap items-center gap-2">
                            <button
                                type="button"
                                onClick={() => setCameraOpen(true)}
                                className="inline-flex items-center gap-1.5 rounded-xl border border-border-subtle bg-surface px-3 py-1.5 text-xs font-semibold text-text-primary hover:border-navy hover:text-navy"
                            >
                                <Camera className="h-3.5 w-3.5" />
                                Kamera Live
                            </button>
                            <button
                                type="button"
                                onClick={() => noteFileRef.current?.click()}
                                className="inline-flex items-center gap-1.5 rounded-xl border border-border-subtle bg-surface-muted/60 px-3 py-1.5 text-xs font-semibold text-text-primary hover:border-navy hover:text-navy"
                            >
                                <Paperclip className="h-3.5 w-3.5" />
                                Pilih File
                            </button>
                            <span className="text-[11px] text-text-muted">
                                Boleh banyak, sampai {MAX_FILES} file. Bisa juga
                                tarik file ke sini.
                            </span>
                        </div>
                        {form.data.attachments.length > 0 && (
                            <ul className="mt-2 flex flex-wrap gap-1.5">
                                {form.data.attachments.map((f, i) => (
                                    <li
                                        key={`${f.name}-${f.size}-${i}`}
                                        className="inline-flex max-w-full items-center gap-1.5 rounded-lg border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-[11px] font-semibold text-navy"
                                    >
                                        {isVideoFile(f) ? (
                                            <Film className="h-3 w-3 shrink-0" />
                                        ) : (
                                            <FileText className="h-3 w-3 shrink-0" />
                                        )}
                                        <span className="max-w-[150px] truncate">
                                            {f.name}
                                        </span>
                                        <span className="font-normal text-text-muted">
                                            {formatBytes(f.size)}
                                        </span>
                                        {!sending && (
                                            <button
                                                type="button"
                                                aria-label={`Hapus ${f.name}`}
                                                onClick={() =>
                                                    form.setData(
                                                        "attachments",
                                                        form.data.attachments.filter(
                                                            (_, j) => j !== i,
                                                        ),
                                                    )
                                                }
                                                className="text-rose-600 hover:text-rose-800"
                                            >
                                                <X className="h-3 w-3" />
                                            </button>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        )}
                        {(sendError ||
                            fileNotice ||
                            attachmentError ||
                            otherError) && (
                            <p className="mt-1 text-[11px] text-rose-600">
                                {sendError ||
                                    fileNotice ||
                                    attachmentError ||
                                    otherError}
                            </p>
                        )}
                        {sending && (
                            <div className="mt-2 flex items-center gap-2.5 rounded-xl border border-border-subtle p-2.5">
                                <div className="min-w-0 flex-1">
                                    <div className="flex justify-between text-[11px] font-semibold text-text-primary">
                                        <span className="min-w-0 truncate">
                                            {pct >= 100
                                                ? "Menyimpan di server..."
                                                : sending.total > 1
                                                  ? `File ${sending.index} dari ${sending.total}: ${sending.name}`
                                                  : `Mengirim ${sending.name}`}
                                        </span>
                                        <span className="text-text-muted tabular-nums">
                                            {pct}%
                                        </span>
                                    </div>
                                    <div className="mt-1.5 h-1.5 overflow-hidden rounded-full bg-surface-muted">
                                        <div
                                            className="h-full rounded-full bg-navy transition-[width]"
                                            style={{ width: `${pct}%` }}
                                        />
                                    </div>
                                </div>
                                <button
                                    type="button"
                                    onClick={cancelSend}
                                    className="inline-flex h-8 shrink-0 items-center gap-1 rounded-lg border border-rose-200 bg-rose-50 px-3 text-xs font-semibold text-rose-700 hover:bg-rose-100"
                                >
                                    <X className="h-3.5 w-3.5" />
                                    Batal kirim
                                </button>
                            </div>
                        )}
                    </div>

                    <div>
                        <button
                            type="button"
                            onClick={() => setShowOptions((prev) => !prev)}
                            className="inline-flex items-center gap-1 text-[11px] font-semibold text-text-muted hover:text-navy"
                        >
                            {showOptions ? (
                                <ChevronUp className="h-3.5 w-3.5" />
                            ) : (
                                <ChevronDown className="h-3.5 w-3.5" />
                            )}
                            {showOptions
                                ? "Sembunyikan jam dan kategori"
                                : "Atur tanggal, jam, atau kategori (opsional)"}
                        </button>

                        {showOptions && (
                            <div className="mt-2.5 space-y-2.5 rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                                {!(
                                    form.data.group_id === null &&
                                    form.data.recipient_ids.length === 1
                                ) && (
                                    <div>
                                        <label className="mb-1 block text-[11px] font-semibold text-text-muted">
                                            Judul Singkat (Opsional)
                                        </label>
                                        <input
                                            type="text"
                                            value={form.data.title}
                                            onChange={(e) =>
                                                form.setData(
                                                    "title",
                                                    e.target.value,
                                                )
                                            }
                                            placeholder="Otomatis dari baris pertama note"
                                            className="w-full rounded-lg border border-border-subtle bg-surface px-3 py-1.5 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                        />
                                    </div>
                                )}
                                <div className="grid grid-cols-1 gap-2 sm:grid-cols-3">
                                    <div>
                                        <label className="mb-1 block text-[11px] font-semibold text-text-muted">
                                            Kategori
                                        </label>
                                        <select
                                            value={form.data.category}
                                            onChange={(e) =>
                                                form.setData(
                                                    "category",
                                                    e.target.value,
                                                )
                                            }
                                            className="w-full rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                        >
                                            {TASK_CATEGORIES.map((c) => (
                                                <option
                                                    key={c.value}
                                                    value={c.value}
                                                >
                                                    {c.label}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                    <div>
                                        <label className="mb-1 block text-[11px] font-semibold text-text-muted">
                                            Tanggal
                                        </label>
                                        <input
                                            type="date"
                                            value={form.data.task_date}
                                            onChange={(e) =>
                                                form.setData(
                                                    "task_date",
                                                    e.target.value,
                                                )
                                            }
                                            className="w-full rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                        />
                                    </div>
                                    <div>
                                        <label className="mb-1 block text-[11px] font-semibold text-text-muted">
                                            Batas Jam (WIB)
                                        </label>
                                        <input
                                            type="time"
                                            value={form.data.due_time}
                                            onChange={(e) =>
                                                form.setData(
                                                    "due_time",
                                                    e.target.value,
                                                )
                                            }
                                            className="w-full rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                        />
                                    </div>
                                </div>
                            </div>
                        )}
                    </div>

                    <div className="flex flex-wrap items-center justify-between gap-2 pt-1">
                        <Link
                            href="/tasks"
                            onClick={onClose}
                            className="text-xs font-semibold text-navy hover:underline"
                        >
                            Buka Chat →
                        </Link>
                        <div className="flex items-center gap-2">
                            <button
                                type="button"
                                onClick={onClose}
                                className="rounded-xl border border-border-subtle px-3.5 py-2 text-xs font-semibold text-text-muted hover:text-text-primary"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                disabled={
                                    form.processing ||
                                    sending !== null ||
                                    (pendingTaskIds.length === 0 &&
                                        !form.data.description.trim() &&
                                        !form.data.title.trim() &&
                                        form.data.attachments.length === 0)
                                }
                                className="inline-flex justify-center items-center gap-1.5 rounded-lg bg-navy px-3.5 h-9 text-[13px] font-medium text-white hover:bg-navy-hover disabled:opacity-60"
                            >
                                <Send className="h-3.5 w-3.5" />
                                {pendingTaskIds.length > 0
                                    ? "Kirim sisa file"
                                    : "Kirim Note"}
                            </button>
                        </div>
                    </div>
                </form>
            </div>

            <LiveCameraModal
                open={cameraOpen}
                onClose={() => setCameraOpen(false)}
                title="Kamera Lampiran Note"
                onCapture={(file) => addFiles([file])}
            />
        </div>
    );
}

function InlineNoteReplyBar({
    role,
    noteId,
    noteStatus,
    replyText,
    onReplyTextChange,
    replyFile,
    onReplyFileChange,
    onOpenCamera,
    submitting,
    attachmentError,
    onSend,
}: {
    role: UserRoleCode;
    noteId: number;
    noteStatus: string;
    replyText: string;
    onReplyTextChange: (val: string) => void;
    replyFile: File | null;
    onReplyFileChange: (file: File | null) => void;
    onOpenCamera: () => void;
    submitting: boolean;
    attachmentError?: string;
    onSend: (noteId: number, markSubmitted?: boolean) => void;
}) {
    const fileInputRef = useRef<HTMLInputElement | null>(null);
    const isOwner = role === "owner";

    return (
        <div className="mt-2.5 space-y-2 border-t border-border-subtle pt-2.5">
            <input
                ref={fileInputRef}
                type="file"
                accept=".pdf,.doc,.docx,.xls,.xlsx,.csv,.txt,image/jpeg,image/png,image/webp"
                onChange={(e) => onReplyFileChange(e.target.files?.[0] ?? null)}
                className="hidden"
            />
            <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
                <div className="flex flex-wrap items-center gap-1.5 sm:shrink-0">
                    <button
                        type="button"
                        onClick={onOpenCamera}
                        className="inline-flex shrink-0 items-center justify-center gap-1 rounded-xl border border-teal-200 bg-teal-50 px-2.5 py-1.5 text-[11px] font-semibold text-teal-800 hover:bg-teal-100"
                    >
                        <Camera className="h-3.5 w-3.5" />
                        Kamera
                    </button>
                    <button
                        type="button"
                        onClick={() => fileInputRef.current?.click()}
                        className="inline-flex shrink-0 items-center justify-center gap-1 rounded-xl border border-border-subtle bg-surface-muted/60 px-2.5 py-1.5 text-[11px] font-semibold text-text-primary hover:border-navy hover:text-navy"
                    >
                        <Paperclip className="h-3.5 w-3.5" />
                        <span className="max-w-[120px] truncate">
                            {replyFile ? replyFile.name : "File"}
                        </span>
                    </button>
                    {replyFile && (
                        <button
                            type="button"
                            onClick={() => {
                                onReplyFileChange(null);
                                if (fileInputRef.current) {
                                    fileInputRef.current.value = "";
                                }
                            }}
                            aria-label="Hapus file"
                            className="rounded-lg p-1 text-rose-600 hover:bg-rose-50"
                        >
                            <X className="h-3.5 w-3.5" />
                        </button>
                    )}
                </div>
                <input
                    type="text"
                    value={replyText}
                    onChange={(e) => onReplyTextChange(e.target.value)}
                    onKeyDown={(e) => {
                        if (
                            e.key === "Enter" &&
                            (replyText.trim() || replyFile)
                        ) {
                            e.preventDefault();
                            onSend(noteId, false);
                        }
                    }}
                    placeholder={
                        isOwner
                            ? "Tulis balasan atau arahan lanjutan..."
                            : "Tulis balasan untuk Owner..."
                    }
                    className="min-w-0 flex-1 rounded-xl border border-border-subtle px-3 py-1.5 text-xs outline-none focus:border-navy"
                />
                <div className="flex flex-wrap gap-1.5">
                    <button
                        type="button"
                        disabled={
                            submitting || (!replyText.trim() && !replyFile)
                        }
                        onClick={() => onSend(noteId, false)}
                        className={`inline-flex items-center gap-1 rounded-xl px-3 py-1.5 text-[11px] font-semibold disabled:opacity-50 ${
                            isOwner
                                ? "bg-navy text-white hover:bg-navy-hover"
                                : "border border-teal-200 bg-teal-50 text-teal-800 hover:bg-teal-100"
                        }`}
                    >
                        <Send className="h-3 w-3" />
                        Kirim
                    </button>
                    {!isOwner && noteStatus !== "submitted" && (
                        <button
                            type="button"
                            disabled={submitting}
                            onClick={() => onSend(noteId, true)}
                            className="inline-flex items-center gap-1 rounded-xl bg-teal-700 px-3 py-1.5 text-[11px] font-semibold text-white hover:bg-teal-800 disabled:opacity-50"
                        >
                            <CheckCircle2 className="h-3 w-3" />
                            Selesai
                        </button>
                    )}
                </div>
            </div>
            {attachmentError && (
                <p className="text-[11px] font-medium text-rose-600">
                    {attachmentError}
                </p>
            )}
        </div>
    );
}

function PinnedNoteRow({
    role,
    note,
    cleanCurrentPath,
    isReplying,
    onToggleReply,
    replyText,
    onReplyTextChange,
    replyFile,
    onReplyFileChange,
    onOpenCamera,
    submitting,
    attachmentError,
    onSend,
}: {
    role: UserRoleCode;
    note: PinnedNoteItem;
    cleanCurrentPath: string;
    isReplying: boolean;
    onToggleReply: () => void;
    replyText: string;
    onReplyTextChange: (val: string) => void;
    replyFile: File | null;
    onReplyFileChange: (file: File | null) => void;
    onOpenCamera: () => void;
    submitting: boolean;
    attachmentError?: string;
    onSend: (noteId: number, markSubmitted?: boolean) => void;
}) {
    const isOwner = role === "owner";
    const noteUnread = note.unread_count ?? 0;
    const [rowBusy, setRowBusy] = useState(false);

    const dotClass =
        note.priority === "urgent"
            ? "bg-rose-500"
            : note.priority === "high"
              ? "bg-amber-500"
              : "bg-emerald-500";

    const statusBadge =
        note.status === "submitted"
            ? {
                  label: "Menunggu Dicek",
                  cls: "bg-indigo-50 text-navy border-indigo-200",
              }
            : note.status === "revision"
              ? {
                    label: "Perlu Revisi",
                    cls: "bg-rose-50 text-rose-700 border-rose-200",
                }
              : note.status === "in_progress"
                ? {
                      label: "Dikerjakan",
                      cls: "bg-sky-50 text-sky-700 border-sky-200",
                  }
                : null;

    const showSourceLink =
        !isOwner &&
        isStaffNavigablePath(note.source_path) &&
        note.source_path !== cleanCurrentPath;

    const hasRedundantPreview =
        Boolean(note.latest_attachment_name) &&
        Boolean(
            note.latest_message_preview?.includes(
                note.latest_attachment_name ?? "",
            ),
        );

    const visiblePreview = hasRedundantPreview
        ? null
        : note.latest_message_preview;

    const previewIsMine = Boolean(visiblePreview?.startsWith("Anda:"));
    const previewSenderVariant: "owner" | "karyawan" = isOwner
        ? previewIsMine
            ? "owner"
            : "karyawan"
        : previewIsMine
          ? "karyawan"
          : "owner";

    const avatarVariant: "owner" | "karyawan" | "team" = isOwner
        ? note.is_team
            ? "team"
            : "karyawan"
        : "owner";

    return (
        <div className="px-4 py-3 transition-colors hover:bg-surface-muted/30">
            <div className="flex flex-col gap-2.5 sm:flex-row sm:items-start sm:justify-between">
                <div className="flex min-w-0 flex-1 items-start gap-3">
                    <RolePersonAvatar
                        variant={avatarVariant}
                        avatarUrl={
                            isOwner
                                ? note.is_team
                                    ? null
                                    : note.assignee_avatar_url
                                : note.creator_avatar_url
                        }
                        preset={
                            isOwner
                                ? note.assignee_avatar_preset
                                : note.creator_avatar_preset
                        }
                        size="md"
                        dotClass={dotClass}
                        title={
                            isOwner
                                ? `${note.assignee_name} · Prioritas ${note.priority_label}`
                                : `Dari ${note.creator_name} · Prioritas ${note.priority_label}`
                        }
                    />
                    <div className="min-w-0 flex-1 space-y-1">
                        <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                            <p className="text-xs font-semibold text-text-primary sm:text-[13px]">
                                {note.title}
                            </p>
                            {statusBadge && (
                                <span
                                    className={`rounded-md border px-1.5 py-0.5 text-[11px] font-semibold ${statusBadge.cls}`}
                                >
                                    {statusBadge.label}
                                </span>
                            )}
                        </div>

                        <div className="flex flex-wrap items-center gap-x-2 gap-y-1 text-[11px] text-text-muted">
                            <span className="inline-flex items-center gap-1.5">
                                {isOwner ? (
                                    <>
                                        <span className="rounded bg-indigo-50 px-1.5 py-0.5 text-[11px] font-semibold text-navy">
                                            Owner →{" "}
                                            {note.is_team ? "Tim" : "Karyawan"}
                                        </span>
                                        <strong className="font-semibold text-text-primary">
                                            {note.assignee_name}
                                        </strong>
                                        {note.assignee_email
                                            ? ` (${note.assignee_email})`
                                            : ""}
                                    </>
                                ) : (
                                    <>
                                        <span className="rounded bg-indigo-50 px-1.5 py-0.5 text-[11px] font-semibold text-navy">
                                            Owner →{" "}
                                            {note.is_team
                                                ? "Semua Staf"
                                                : "Anda"}
                                        </span>
                                        <span>Dari {note.creator_name}</span>
                                    </>
                                )}
                            </span>
                            {note.due_time && (
                                <span>· Batas {note.due_time} WIB</span>
                            )}
                            {showSourceLink &&
                                note.source_path &&
                                note.source_label && (
                                    <Link
                                        href={note.source_path}
                                        className="inline-flex items-center gap-1 font-semibold text-teal-700 hover:underline"
                                    >
                                        · <MapPin className="h-3 w-3" />
                                        {note.source_label}
                                    </Link>
                                )}
                        </div>

                        {(note.description ||
                            visiblePreview ||
                            note.latest_attachment_url) && (
                            <div className="flex flex-wrap items-center gap-x-3 gap-y-1 pt-0.5 text-[11px] text-text-muted">
                                {note.description && (
                                    <p className="line-clamp-1 max-w-2xl">
                                        {note.description}
                                    </p>
                                )}
                                {visiblePreview && (
                                    <span className="inline-flex max-w-full items-center gap-1.5 rounded-lg bg-surface-muted px-2 py-0.5 text-[11px] text-text-primary">
                                        <RolePersonAvatar
                                            variant={previewSenderVariant}
                                            avatarUrl={
                                                previewSenderVariant === "owner"
                                                    ? note.creator_avatar_url
                                                    : note.assignee_avatar_url
                                            }
                                            preset={
                                                previewSenderVariant === "owner"
                                                    ? note.creator_avatar_preset
                                                    : note.assignee_avatar_preset
                                            }
                                            size="xs"
                                        />
                                        <span className="truncate">
                                            {visiblePreview}
                                        </span>
                                    </span>
                                )}
                                {note.latest_attachment_url && (
                                    <a
                                        href={note.latest_attachment_url}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="inline-flex max-w-full items-center gap-1 rounded-md border border-border-subtle bg-surface-muted/60 px-2 py-0.5 text-[11px] font-medium text-navy hover:border-navy"
                                    >
                                        <FileText className="h-3 w-3 shrink-0" />
                                        <span className="max-w-[180px] truncate">
                                            {note.latest_attachment_name ||
                                                "Lampiran"}
                                        </span>
                                    </a>
                                )}
                            </div>
                        )}
                    </div>
                </div>

                <div className="flex shrink-0 items-center gap-1.5 pl-4 sm:pl-0">
                    {!isOwner &&
                        (note.status === "pending" ||
                            note.status === "revision") && (
                            <button
                                type="button"
                                disabled={rowBusy}
                                onClick={() =>
                                    router.patch(
                                        `/tasks/${note.id}/status`,
                                        { status: "in_progress" },
                                        {
                                            preserveScroll: true,
                                            onStart: () => setRowBusy(true),
                                            onFinish: () => setRowBusy(false),
                                        },
                                    )
                                }
                                className="inline-flex min-h-[38px] items-center rounded-lg border border-sky-200 bg-sky-50 px-2.5 py-1 text-[11px] font-semibold text-sky-700 hover:bg-sky-100 disabled:opacity-50 sm:min-h-0"
                            >
                                {rowBusy ? "..." : "Kerjakan"}
                            </button>
                        )}

                    <button
                        type="button"
                        onClick={onToggleReply}
                        className={`inline-flex min-h-[38px] items-center gap-1 rounded-lg border px-2.5 py-1 text-[11px] font-semibold transition-colors sm:min-h-0 ${
                            isReplying
                                ? "border-navy bg-navy text-white"
                                : "border-border-subtle bg-surface text-text-primary hover:border-navy hover:text-navy"
                        }`}
                    >
                        <MessageSquare className="h-3 w-3" />
                        <span>{isReplying ? "Tutup" : "Balas"}</span>
                        {noteUnread > 0 && !isReplying && (
                            <span className="tabular-nums rounded-full bg-navy px-1.5 py-0.5 text-[11px] font-semibold text-white">
                                {noteUnread}
                            </span>
                        )}
                    </button>

                    {isOwner && (
                        <>
                            <button
                                type="button"
                                disabled={rowBusy}
                                onClick={() =>
                                    router.patch(
                                        `/tasks/${note.id}/status`,
                                        { status: "completed" },
                                        {
                                            preserveScroll: true,
                                            onStart: () => setRowBusy(true),
                                            onFinish: () => setRowBusy(false),
                                        },
                                    )
                                }
                                title="Tandai Selesai"
                                aria-label="Tandai selesai"
                                className="inline-flex min-h-[38px] min-w-[38px] items-center justify-center rounded-lg border border-border-subtle p-1.5 text-emerald-700 hover:border-emerald-300 hover:bg-emerald-50 disabled:opacity-50 sm:min-h-0 sm:min-w-0"
                            >
                                <CheckCircle2 className="h-3.5 w-3.5" />
                            </button>
                            <button
                                type="button"
                                disabled={rowBusy}
                                onClick={() =>
                                    router.patch(
                                        `/tasks/${note.id}/pin`,
                                        {},
                                        {
                                            preserveScroll: true,
                                            onStart: () => setRowBusy(true),
                                            onFinish: () => setRowBusy(false),
                                        },
                                    )
                                }
                                title="Lepas dari banner"
                                aria-label="Lepas pin Note"
                                className="inline-flex min-h-[38px] min-w-[38px] items-center justify-center rounded-lg border border-border-subtle p-1.5 text-text-muted hover:border-rose-200 hover:bg-rose-50 hover:text-rose-700 disabled:opacity-50 sm:min-h-0 sm:min-w-0"
                            >
                                <PinOff className="h-3.5 w-3.5" />
                            </button>
                        </>
                    )}

                    <Link
                        href={`/tasks?task=${note.id}`}
                        title="Buka di ruang Chat"
                        aria-label="Buka di ruang Chat"
                        className="inline-flex min-h-[38px] min-w-[38px] items-center justify-center rounded-lg border border-border-subtle p-1.5 text-text-muted hover:border-navy hover:text-navy sm:min-h-0 sm:min-w-0"
                    >
                        <ExternalLink className="h-3.5 w-3.5" />
                    </Link>
                </div>
            </div>

            {isReplying && (
                <InlineNoteReplyBar
                    role={role}
                    noteId={note.id}
                    noteStatus={note.status}
                    replyText={replyText}
                    onReplyTextChange={onReplyTextChange}
                    replyFile={replyFile}
                    onReplyFileChange={onReplyFileChange}
                    onOpenCamera={onOpenCamera}
                    submitting={submitting}
                    attachmentError={attachmentError}
                    onSend={onSend}
                />
            )}
        </div>
    );
}

export function PinnedNotesBanner({
    role,
    pinnedNotes,
    currentUrl,
    onOpenQuickNote,
}: {
    role: UserRoleCode;
    pinnedNotes: PinnedNoteItem[];
    currentUrl: string;
    onOpenQuickNote?: () => void;
}) {
    const [ownerExpanded, setOwnerExpanded] = useState(false);
    const [staffMinimized, setStaffMinimized] = useState(false);
    const [replyTaskId, setReplyTaskId] = useState<number | null>(null);
    const [replyText, setReplyText] = useState("");
    const [replyFile, setReplyFile] = useState<File | null>(null);
    const [cameraOpen, setCameraOpen] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const { errors } = usePage<
        SharedProps & { errors?: Record<string, string> }
    >().props;
    const attachmentError = errors?.attachment;

    // Halaman NOT sudah menampilkan semua catatan; banner di sana hanya mengulang.
    const onTasksPage = currentUrl.split("?")[0].startsWith("/tasks");

    if (
        pinnedNotes.length === 0 ||
        onTasksPage ||
        (role !== "owner" && role !== "karyawan")
    ) {
        return null;
    }

    const isOwner = role === "owner";
    const isExpanded = isOwner ? ownerExpanded : !staffMinimized;
    const cleanCurrentPath = currentUrl.split("#")[0];
    const totalUnreadNotes = pinnedNotes.reduce(
        (sum, note) => sum + (note.unread_count ?? 0),
        0,
    );

    const sendNoteMessage = (noteId: number, markSubmitted = false) => {
        const msg = replyText.trim();
        if (!msg && !replyFile && !markSubmitted) {
            return;
        }
        setSubmitting(true);
        if (markSubmitted) {
            if (replyFile) {
                router.post(
                    `/tasks/${noteId}/status`,
                    {
                        _method: "patch",
                        status: "submitted",
                        note: msg || null,
                        attachment: replyFile,
                    },
                    {
                        forceFormData: true,
                        preserveScroll: true,
                        onSuccess: () => {
                            setReplyText("");
                            setReplyFile(null);
                            setReplyTaskId(null);
                        },
                        onFinish: () => setSubmitting(false),
                    },
                );
                return;
            }
            router.patch(
                `/tasks/${noteId}/status`,
                { status: "submitted", note: msg || null },
                {
                    preserveScroll: true,
                    onSuccess: () => {
                        setReplyText("");
                        setReplyFile(null);
                        setReplyTaskId(null);
                    },
                    onFinish: () => setSubmitting(false),
                },
            );
            return;
        }

        router.post(
            `/tasks/${noteId}/messages`,
            {
                message: msg,
                attachment: replyFile,
                is_proof: !isOwner && Boolean(replyFile),
                is_daily_note: isOwner,
            },
            {
                forceFormData: Boolean(replyFile),
                preserveScroll: true,
                onSuccess: () => {
                    setReplyText("");
                    setReplyFile(null);
                    setReplyTaskId(null);
                },
                onFinish: () => setSubmitting(false),
            },
        );
    };

    return (
        <section
            aria-label="Catatan Tim"
            className="mb-3.5 overflow-hidden rounded-[10px] border border-border-subtle bg-surface shadow-xs"
        >
            <div
                className={`flex items-center justify-between gap-2 px-3 py-2 sm:px-4 sm:py-2.5 ${
                    isExpanded
                        ? "border-b border-border-subtle bg-surface-muted/35"
                        : ""
                }`}
            >
                <div className="flex min-w-0 items-center gap-2 text-xs">
                    <RolePersonAvatar
                        variant={isOwner ? "karyawan" : "owner"}
                        avatarUrl={
                            !isOwner
                                ? pinnedNotes[0]?.creator_avatar_url
                                : undefined
                        }
                        preset={
                            !isOwner
                                ? (pinnedNotes[0]?.creator_avatar_preset ??
                                  "owner_female")
                                : "staff_casual"
                        }
                        size="sm"
                    />
                    <span className="truncate font-semibold text-text-primary">
                        {isOwner ? "Catatan untuk Staf" : "Catatan dari Owner"}
                    </span>
                    <span className="tabular-nums rounded-md bg-surface-muted px-1.5 py-0.5 text-[11px] font-semibold text-text-muted">
                        {pinnedNotes.length}
                    </span>
                    {totalUnreadNotes > 0 && (
                        <span
                            className={`inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-semibold text-white ${
                                isOwner ? "bg-navy" : "bg-teal-700"
                            }`}
                        >
                            <MessageSquare className="h-3 w-3" />
                            {totalUnreadNotes} masuk
                        </span>
                    )}
                </div>

                <div className="flex shrink-0 items-center gap-1.5">
                    {isOwner ? (
                        <>
                            {onOpenQuickNote && (
                                <button
                                    type="button"
                                    onClick={onOpenQuickNote}
                                    aria-label="Catatan baru"
                                    className="inline-flex h-7 items-center gap-1 rounded-lg bg-navy px-2 text-[11px] font-semibold text-white hover:bg-navy-hover sm:px-2.5"
                                >
                                    <Plus className="h-3.5 w-3.5" />
                                    <span className="hidden sm:inline">
                                        Catatan Baru
                                    </span>
                                </button>
                            )}
                            <button
                                type="button"
                                onClick={() =>
                                    setOwnerExpanded((prev) => !prev)
                                }
                                className="inline-flex h-7 items-center gap-1 rounded-lg border border-border-subtle bg-surface px-2.5 text-[11px] font-semibold text-text-muted hover:border-navy hover:text-navy"
                            >
                                {ownerExpanded ? (
                                    <>
                                        Tutup
                                        <ChevronUp className="h-3 w-3" />
                                    </>
                                ) : (
                                    <>
                                        Lihat
                                        <ChevronDown className="h-3 w-3" />
                                    </>
                                )}
                            </button>
                        </>
                    ) : (
                        <>
                            <Link
                                href="/tasks"
                                className="hidden text-[11px] font-semibold text-teal-700 hover:underline sm:inline"
                            >
                                Semua Chat →
                            </Link>
                            <button
                                type="button"
                                onClick={() =>
                                    setStaffMinimized((prev) => !prev)
                                }
                                className="inline-flex items-center gap-1 rounded-lg border border-border-subtle bg-surface px-2.5 py-1 text-[11px] font-semibold text-text-muted hover:text-text-primary"
                            >
                                {staffMinimized ? (
                                    <>
                                        Tampilkan
                                        <ChevronDown className="h-3 w-3" />
                                    </>
                                ) : (
                                    <>
                                        Lipat
                                        <ChevronUp className="h-3 w-3" />
                                    </>
                                )}
                            </button>
                        </>
                    )}
                </div>
            </div>

            {isExpanded && (
                <div className="divide-y divide-border-subtle">
                    {pinnedNotes.map((note) => {
                        const isReplying = replyTaskId === note.id;
                        return (
                            <PinnedNoteRow
                                key={note.id}
                                role={role}
                                note={note}
                                cleanCurrentPath={cleanCurrentPath}
                                isReplying={isReplying}
                                onToggleReply={() => {
                                    setReplyTaskId(isReplying ? null : note.id);
                                    setReplyText("");
                                    setReplyFile(null);
                                }}
                                replyText={replyText}
                                onReplyTextChange={setReplyText}
                                replyFile={replyFile}
                                onReplyFileChange={setReplyFile}
                                onOpenCamera={() => setCameraOpen(true)}
                                submitting={submitting}
                                attachmentError={attachmentError}
                                onSend={sendNoteMessage}
                            />
                        );
                    })}
                </div>
            )}

            <LiveCameraModal
                open={cameraOpen}
                onClose={() => setCameraOpen(false)}
                title={isOwner ? "Kamera Lampiran Note" : "Kamera Bukti Note"}
                onCapture={(file) => setReplyFile(file)}
            />
        </section>
    );
}
