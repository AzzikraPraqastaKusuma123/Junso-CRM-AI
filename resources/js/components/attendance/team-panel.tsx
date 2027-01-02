import { router } from "@inertiajs/react";
import {
    AlertTriangle,
    Check,
    Download,
    FileSpreadsheet,
    LoaderCircle,
    MapPin,
    Sparkles,
    Wifi,
    X,
} from "lucide-react";
import { useCallback, useEffect, useRef, useState } from "react";
import {
    AiBadge,
    ReviewBadge,
    StatusBadge,
    hm,
    zoneLabel,
} from "@/components/attendance/badges";
import { AccumulationPanel } from "@/components/attendance/accumulation-panel";
import { EvidenceCompare } from "@/components/attendance/evidence-compare";
import { LiveMapPanel } from "@/components/attendance/live-map-panel";
import { MapToggle } from "@/components/attendance/points-map";
import { PetFaceIcon } from "@/components/attendance/pet-face-icon";
import { TopDisciplineStrip } from "@/components/attendance/pet-card";
import {
    CheckoutFixQueue,
    ReviewSecurityActions,
} from "@/components/attendance/security-cards";
import { StoryPanel } from "@/components/attendance/story-panel";
import { RolePersonAvatar } from "@/components/owner-note-widgets";
import { useModalBehavior } from "@/hooks/use-modal-behavior";
import {
    EvidenceBadge,
    EvidenceMeter,
    TextReadLine,
} from "@/components/attendance/office-card";
import type {
    RecordView,
    RequestView,
    TeamData,
} from "@/components/attendance/types";
import { field } from "@/components/agents/agent-shell";
import { SectionCard, btn } from "@/components/ui";
import { csrfHeaders } from "@/lib/instant-chat";

function PhotoThumb({
    src,
    alt,
    onOpen,
}: {
    src: string | null;
    alt: string;
    onOpen: (src: string) => void;
}) {
    if (!src)
        return (
            <div
                className="h-16 w-16 shrink-0 rounded-lg bg-surface-muted"
                aria-hidden
            />
        );
    return (
        <button
            type="button"
            onClick={() => onOpen(src)}
            className="shrink-0 overflow-hidden rounded-lg ring-1 ring-border-subtle"
            aria-label={`Perbesar ${alt}`}
        >
            <img
                src={src}
                alt={alt}
                className="h-16 w-16 object-cover"
                loading="lazy"
            />
        </button>
    );
}

function Signals({ r }: { r: RecordView }) {
    return (
        <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-[12px] text-text-muted">
            {zoneLabel(r) && (
                <span className="inline-flex items-center gap-1">
                    <MapPin className="h-3.5 w-3.5" /> {zoneLabel(r)}
                    {r.accuracy !== null ? `, akurasi ${r.accuracy} m` : ""}
                </span>
            )}
            {r.office_network !== null && (
                <span
                    className={`inline-flex items-center gap-1 ${r.office_network ? "text-emerald-700" : ""}`}
                >
                    <Wifi className="h-3.5 w-3.5" />{" "}
                    {r.office_network ? "Wi-Fi kantor" : "Bukan Wi-Fi kantor"}
                </span>
            )}
            {r.mock && (
                <span className="inline-flex items-center gap-1 font-medium text-rose-700">
                    <AlertTriangle className="h-3.5 w-3.5" /> Lokasi palsu
                    terdeteksi
                </span>
            )}
            {r.source && (
                <span>
                    {r.source === "android" ? "Aplikasi Android" : "Browser"}
                </span>
            )}
            {r.failed_attempts > 0 && (
                <span className="text-amber-800">
                    {r.failed_attempts} kali foto ditolak AI sebelum lolos
                </span>
            )}
        </div>
    );
}

function DecideButtons({
    url,
    needNoteToReject,
}: {
    url: string;
    needNoteToReject: boolean;
}) {
    const [note, setNote] = useState("");
    const [busy, setBusy] = useState(false);
    const decide = (decision: "approve" | "reject") => {
        setBusy(true);
        router.post(
            url,
            { decision, note: note.trim() || null },
            { preserveScroll: true, onFinish: () => setBusy(false) },
        );
    };
    return (
        <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
            <input
                className={`${field} sm:max-w-xs`}
                placeholder={
                    needNoteToReject
                        ? "Catatan, wajib bila menolak"
                        : "Catatan, boleh kosong"
                }
                value={note}
                maxLength={500}
                onChange={(e) => setNote(e.target.value)}
            />
            <div className="flex gap-2">
                <button
                    type="button"
                    className={btn.primary}
                    disabled={busy}
                    onClick={() => decide("approve")}
                >
                    <Check className="h-4 w-4" /> Setujui
                </button>
                <button
                    type="button"
                    className={btn.danger}
                    disabled={busy || (needNoteToReject && note.trim() === "")}
                    onClick={() => decide("reject")}
                >
                    <X className="h-4 w-4" /> Tolak
                </button>
            </div>
        </div>
    );
}

export function TeamPanel({ team, month }: { team: TeamData; month: string }) {
    const [photo, setPhoto] = useState<string | null>(null);
    const closePhoto = useCallback(() => setPhoto(null), []);
    useModalBehavior(photo !== null, closePhoto);
    const [ai, setAi] = useState(team.ai_summary);
    const [aiBusy, setAiBusy] = useState(false);
    const [aiError, setAiError] = useState("");
    const [storyUser, setStoryUser] = useState<number | null>(team.focus_user);
    const storyRef = useRef<HTMLDivElement>(null);
    const openStory = (userId: number) => {
        setStoryUser(userId);
        storyRef.current?.scrollIntoView({
            behavior: "smooth",
            block: "start",
        });
    };
    const todayWib = new Date().toLocaleDateString("en-CA", {
        timeZone: "Asia/Jakarta",
    });
    const isToday = team.date === todayWib;
    useEffect(() => {
        setAi(team.ai_summary);
        setAiError("");
    }, [month, team.ai_summary]);
    const maxWeekday = Math.max(
        1,
        ...team.patterns.weekday_late.map((w) => w.count),
    );

    const runAi = async () => {
        setAiBusy(true);
        setAiError("");
        try {
            const res = await fetch("/absensi/analisis-ai", {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    Accept: "application/json",
                    "Content-Type": "application/json",
                    ...csrfHeaders(),
                },
                body: JSON.stringify({ bulan: month, fresh: ai !== null }),
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok) {
                setAiError(
                    data.message ?? "Analisis AI gagal. Coba lagi nanti.",
                );
            } else {
                setAi(data);
            }
        } catch {
            setAiError("Koneksi terputus. Coba lagi.");
        } finally {
            setAiBusy(false);
        }
    };

    const visit = (params: Record<string, string>) =>
        router.get(
            "/absensi",
            { tab: "tim", tanggal: team.date, bulan: month, ...params },
            { preserveScroll: true, preserveState: true },
        );

    const onTimeCount = team.board.filter(
        (r) => r.status === "on_time" || r.status === "field",
    ).length;
    const lateCount = team.board.filter((r) => r.status === "late").length;
    const missingCount = team.board.filter((r) => r.status === null).length;

    return (
        <div className="space-y-4">
            {/* Strip ringkasan harian tim menyatu */}
            <section
                aria-label="Ringkasan kehadiran tim hari ini"
                className="grid grid-cols-2 gap-px overflow-hidden rounded-[10px] border border-border-subtle bg-border-subtle sm:grid-cols-5"
            >
                <div className="bg-surface px-4 py-3.5">
                    <p className="text-[12px] text-text-muted">Tepat Waktu</p>
                    <p className="mt-1 text-[18px] leading-tight font-semibold text-emerald-700 tabular-nums sm:text-[19px]">
                        {onTimeCount}
                    </p>
                    <p className="mt-0.5 text-[11.5px] text-text-muted">
                        dari {team.board.length} karyawan
                    </p>
                </div>
                <div className="bg-surface px-4 py-3.5">
                    <p className="text-[12px] text-text-muted">Terlambat</p>
                    <p
                        className={`mt-1 text-[18px] leading-tight font-semibold tabular-nums sm:text-[19px] ${lateCount > 0 ? "text-rose-700" : "text-text-primary"}`}
                    >
                        {lateCount}
                    </p>
                    <p className="mt-0.5 text-[11.5px] text-text-muted">
                        karyawan hari ini
                    </p>
                </div>
                <div className="bg-surface px-4 py-3.5">
                    <p className="text-[12px] text-text-muted">Perlu Review</p>
                    <p
                        className={`mt-1 text-[18px] leading-tight font-semibold tabular-nums sm:text-[19px] ${team.pending.length > 0 ? "text-amber-700" : "text-text-primary"}`}
                    >
                        {team.pending.length}
                    </p>
                    <p className="mt-0.5 text-[11.5px] text-text-muted">
                        foto atau lokasi
                    </p>
                </div>
                <div className="bg-surface px-4 py-3.5">
                    <p className="text-[12px] text-text-muted">Pengajuan</p>
                    <p
                        className={`mt-1 text-[18px] leading-tight font-semibold tabular-nums sm:text-[19px] ${team.requests.length > 0 ? "text-sky-700" : "text-text-primary"}`}
                    >
                        {team.requests.length}
                    </p>
                    <p className="mt-0.5 text-[11.5px] text-text-muted">
                        menunggu keputusan
                    </p>
                </div>
                <div className="col-span-2 bg-surface px-4 py-3.5 sm:col-span-1">
                    <p className="text-[12px] text-text-muted">Belum Absen</p>
                    <p
                        className={`mt-1 text-[18px] leading-tight font-semibold tabular-nums sm:text-[19px] ${missingCount > 0 ? "text-amber-800" : "text-text-primary"}`}
                    >
                        {missingCount}
                    </p>
                    <p className="mt-0.5 text-[11.5px] text-text-muted">
                        belum masuk hari ini
                    </p>
                </div>
            </section>

            {isToday && <LiveMapPanel onOpenStory={openStory} />}

            {team.leaderboard && team.leaderboard.length > 0 && (
                <TopDisciplineStrip leaderboard={team.leaderboard} />
            )}

            <SectionCard
                title="Kehadiran"
                subtitle={
                    team.date_label +
                    (team.holiday
                        ? ` · Libur: ${team.holiday}`
                        : !team.workday
                          ? " · Bukan hari kerja"
                          : "")
                }
                action={
                    <input
                        type="date"
                        aria-label="Pilih tanggal"
                        className={`${field} w-auto`}
                        value={team.date}
                        onChange={(e) =>
                            e.target.value && visit({ tanggal: e.target.value })
                        }
                    />
                }
            >
                <p className="mb-4 rounded-lg bg-surface-muted px-3 py-2.5 text-[13px] leading-relaxed text-text-secondary">
                    {team.recap}
                </p>
                {team.board.length === 0 ? (
                    <p className="text-[13px] text-text-muted">
                        Belum ada akun yang wajib absen.
                    </p>
                ) : (
                    <ul className="divide-y divide-border-subtle">
                        {team.board.map((row) => (
                            <li
                                key={row.user_id}
                                className="flex items-start gap-3 py-3"
                            >
                                <PhotoThumb
                                    src={row.record?.photo_in ?? null}
                                    alt={`foto absen ${row.name}`}
                                    onOpen={setPhoto}
                                />
                                <div className="min-w-0 flex-1 space-y-1">
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        <span className="relative inline-flex shrink-0">
                                            <RolePersonAvatar
                                                variant="karyawan"
                                                avatarUrl={row.avatar_url}
                                                preset={row.avatar_preset}
                                                size="sm"
                                                title={row.name}
                                            />
                                            {row.pet_badge && (
                                                <PetFaceIcon
                                                    species={row.pet_badge.species}
                                                    accessory={row.pet_badge.accessory}
                                                    size={16}
                                                    title={`Teman Kerja: ${row.pet_badge.pet_name} (${row.pet_badge.species_label})`}
                                                    className="absolute -right-1 -bottom-1 ring-2 ring-surface"
                                                />
                                            )}
                                        </span>
                                        <p className="mr-1 text-[14px] font-semibold text-text-primary">
                                            {row.name}
                                        </p>
                                        {row.record ? (
                                            <>
                                                <StatusBadge
                                                    record={row.record}
                                                />
                                                <ReviewBadge
                                                    status={
                                                        row.record.review_status
                                                    }
                                                />
                                                <AiBadge record={row.record} />
                                                {row.record.evidence && (
                                                    <EvidenceBadge
                                                        evidence={
                                                            row.record.evidence
                                                        }
                                                    />
                                                )}
                                                {row.record.mode !==
                                                    "office" && (
                                                    <span className="text-[12px] font-medium text-violet-700">
                                                        {row.record.mode ===
                                                        "wfh"
                                                            ? "WFH"
                                                            : "Dinas Luar"}
                                                    </span>
                                                )}
                                                {row.record.is_manual && (
                                                    <span className="text-[12px] text-text-muted">
                                                        Koreksi manual
                                                    </span>
                                                )}
                                                {row.record.late_heavy && (
                                                    <span className="rounded-full bg-rose-600 px-2 py-0.5 text-[11px] font-bold text-white">
                                                        Telat berat
                                                    </span>
                                                )}
                                            </>
                                        ) : (
                                            <span
                                                className={`inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-[11.5px] font-semibold ring-1 ring-inset ${row.alert === "late_missing" ? "bg-rose-600 text-white ring-rose-600" : row.alert === "late" ? "bg-amber-50 text-amber-800 ring-amber-200" : "bg-slate-100 text-slate-600 ring-slate-300"}`}
                                            >
                                                {row.alert === "late_missing" && (
                                                    <span className="h-2 w-2 animate-pulse rounded-full bg-white motion-reduce:animate-none" />
                                                )}
                                                {row.alert === "late_missing"
                                                    ? `Belum absen, lewat ${team.late_alert_minutes} menit`
                                                    : row.alert === "late"
                                                      ? "Belum absen, sudah telat"
                                                      : "Belum absen"}
                                            </span>
                                        )}
                                    </div>
                                    {row.record && (
                                        <>
                                            <p className="text-[12.5px] text-text-secondary">
                                                {row.record.check_in
                                                    ? `Masuk ${row.record.check_in} · Pulang ${row.record.check_out ?? "-"}`
                                                    : (row.record.note ?? "")}
                                            </p>
                                            <Signals r={row.record} />
                                            <EvidenceCompare
                                                record={row.record}
                                                onPhoto={setPhoto}
                                            />
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    openStory(row.user_id)
                                                }
                                                className="text-[12.5px] font-medium text-navy underline"
                                            >
                                                Lihat story
                                            </button>
                                            {row.record.point &&
                                                row.record.office && (
                                                    <MapToggle
                                                        office={
                                                            row.record.office
                                                        }
                                                        radius={
                                                            row.record.office
                                                                .radius
                                                        }
                                                        user={row.record.point}
                                                        userAccuracy={
                                                            row.record.accuracy
                                                        }
                                                        officeName={
                                                            row.record.office
                                                                .name
                                                        }
                                                        userLabel={`Titik ${row.name}`}
                                                        label="Lihat peta 2 titik (kantor dan karyawan)"
                                                    />
                                                )}
                                        </>
                                    )}
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
            </SectionCard>

            {/* Antrean review dan pengajuan hanya untuk peninjau; izin Lihat absensi tim hanya melihat. */}
            {team.can_review !== false && (
            <div className="grid items-start gap-4 lg:grid-cols-2">
                <SectionCard
                    title={`Perlu review (${team.pending.length})`}
                    subtitle="Tinjau foto, absen di tepi zona, lokasi palsu, serta Dinas Luar atau WFH."
                >
                {team.pending.length === 0 ? (
                    <p className="text-[13px] text-text-muted">
                        Tidak ada yang perlu dicek.
                    </p>
                ) : (
                    <ul className="space-y-4">
                        {team.pending.map((r) => (
                            <li
                                key={r.id}
                                className="rounded-[10px] border border-border-subtle p-3.5"
                            >
                                <div className="flex items-start gap-3">
                                    <PhotoThumb
                                        src={r.photo_in}
                                        alt={`foto absen ${r.user}`}
                                        onOpen={setPhoto}
                                    />
                                    <div className="min-w-0 flex-1 space-y-1.5">
                                        <div className="flex flex-wrap items-center gap-1.5">
                                            <p className="mr-1 text-[14px] font-semibold text-text-primary">
                                                {r.user}
                                            </p>
                                            <span className="text-[12.5px] text-text-muted">
                                                {r.date_label} ·{" "}
                                                {hm(r.check_in)}
                                            </span>
                                            <StatusBadge record={r} />
                                            <AiBadge record={r} />
                                        </div>
                                        <ul className="list-disc space-y-0.5 pl-4 text-[12.5px] text-amber-900">
                                            {r.review_reasons.map((reason) => (
                                                <li key={reason}>{reason}</li>
                                            ))}
                                        </ul>
                                        {r.ai_status &&
                                            r.ai_status !==
                                                "manual_fallback" && (
                                                <p className="text-[12px] text-text-muted">
                                                    AI: wajah{" "}
                                                    {r.ai_face
                                                        ? "terlihat"
                                                        : "tidak terlihat"}
                                                    , logo{" "}
                                                    {r.ai_logo
                                                        ? "terlihat"
                                                        : "tidak terlihat"}
                                                    {r.ai_spoof
                                                        ? ", curiga foto dari layar atau kertas"
                                                        : ""}
                                                    .
                                                </p>
                                            )}
                                        {r.evidence && (
                                            <EvidenceMeter
                                                evidence={r.evidence}
                                                text={r.ai_text_required}
                                                unchecked={
                                                    !r.ai_status ||
                                                    r.ai_status ===
                                                        "manual_fallback"
                                                }
                                            />
                                        )}
                                        <TextReadLine record={r} />
                                        <Signals r={r} />
                                        <ReviewSecurityActions
                                            record={r}
                                            canSecure={team.can_secure ?? false}
                                        />
                                        <EvidenceCompare
                                            record={r}
                                            onPhoto={setPhoto}
                                        />
                                        {r.point && r.office && (
                                            <MapToggle
                                                office={r.office}
                                                radius={r.office.radius}
                                                user={r.point}
                                                userAccuracy={r.accuracy}
                                                officeName={r.office.name}
                                                userLabel={`Titik ${r.user ?? "karyawan"}`}
                                                label="Lihat peta 2 titik (kantor dan karyawan)"
                                            />
                                        )}
                                    </div>
                                </div>
                                <div className="mt-3">
                                    <DecideButtons
                                        url={`/absensi/review/${r.id}`}
                                        needNoteToReject
                                    />
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
            </SectionCard>

            <SectionCard title={`Pengajuan menunggu (${team.requests.length})`}>
                {team.requests.length === 0 ? (
                    <p className="text-[13px] text-text-muted">
                        Tidak ada pengajuan yang menunggu.
                    </p>
                ) : (
                    <ul className="space-y-4">
                        {team.requests.map((r: RequestView) => (
                            <li
                                key={r.id}
                                className="rounded-[10px] border border-border-subtle p-3.5"
                            >
                                <p className="text-[14px] font-semibold text-text-primary">
                                    {r.user} · {r.type_label} ·{" "}
                                    <span className="font-normal text-text-secondary">
                                        {r.range_label}
                                    </span>
                                </p>
                                <p className="mt-1 text-[13px] text-text-secondary">
                                    {r.reason}
                                </p>
                                {r.created_at && (
                                    <p className="mt-0.5 text-[11.5px] text-text-muted">
                                        Diajukan {r.created_at} WIB
                                    </p>
                                )}
                                {r.attachment_url &&
                                    r.attachment_kind === "image" && (
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setPhoto(r.attachment_url)
                                            }
                                            className="mt-2 block overflow-hidden rounded-lg ring-1 ring-border-subtle"
                                            aria-label={`Perbesar ${r.type === "sick" ? "surat sakit" : "lampiran"}`}
                                        >
                                            <img
                                                src={r.attachment_url}
                                                alt={
                                                    r.type === "sick"
                                                        ? "Surat sakit"
                                                        : "Lampiran"
                                                }
                                                className="h-32 w-auto max-w-full object-cover"
                                                loading="lazy"
                                            />
                                        </button>
                                    )}
                                {r.attachment_url && (
                                    <a
                                        href={r.attachment_url}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="mt-1 inline-block text-[12.5px] font-medium text-navy underline"
                                    >
                                        {r.type === "sick"
                                            ? "Buka surat sakit"
                                            : "Lihat lampiran"}
                                    </a>
                                )}
                                {r.type === "sick" && !r.attachment_url && (
                                    <p className="mt-1 text-[12px] font-medium text-rose-700">
                                        Surat sakit belum dilampirkan.
                                    </p>
                                )}
                                <div className="mt-3">
                                    {team.can_decide ? (
                                        <DecideButtons
                                            url={`/absensi/pengajuan/${r.id}/putuskan`}
                                            needNoteToReject={false}
                                        />
                                    ) : (
                                        <p className="rounded-lg bg-sky-50 px-3 py-2 text-[12.5px] text-sky-800">
                                            Menunggu keputusan Owner.
                                        </p>
                                    )}
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
                {team.recent_requests.length > 0 && (
                    <details className="mt-4">
                        <summary className="cursor-pointer text-[13px] font-medium text-text-secondary">
                            Keputusan terakhir
                        </summary>
                        <ul className="mt-2 divide-y divide-border-subtle text-[12.5px]">
                            {team.recent_requests.map((r) => (
                                <li
                                    key={r.id}
                                    className="py-2 text-text-secondary"
                                >
                                    {r.user} · {r.type_label} · {r.range_label}{" "}
                                    ·{" "}
                                    {r.status === "approved"
                                        ? "disetujui"
                                        : "ditolak"}{" "}
                                    oleh {r.decider}
                                </li>
                            ))}
                        </ul>
                    </details>
                )}
            </SectionCard>
            </div>
            )}

            <CheckoutFixQueue
                items={team.checkout_fixes ?? []}
                canDecide={team.can_decide}
            />

            <div ref={storyRef} className="scroll-mt-20">
                <StoryPanel
                    team={team}
                    onPhoto={setPhoto}
                    focusUser={storyUser}
                />
            </div>

            <AccumulationPanel
                team={team}
                month={month}
                onOpenStory={openStory}
            />

            <SectionCard
                title="Rekap dan skor disiplin"
                subtitle={`Skor 0 sampai 100: tepat waktu ${team.weights.tepat_waktu}%, kehadiran ${team.weights.hadir}%, absen pulang ${team.weights.absen_pulang}%, dan sedikitnya menit telat ${team.weights.menit_telat}%. Hanya hari yang tercatat yang dihitung.`}
                action={
                    <div className="flex flex-wrap gap-2">
                        <input
                            type="month"
                            aria-label="Pilih bulan"
                            className={`${field} w-auto`}
                            value={month}
                            onChange={(e) =>
                                e.target.value &&
                                visit({ bulan: e.target.value })
                            }
                        />
                        {team.excel_export?.enabled && (
                            <a
                                href={`/absensi/ekspor-excel?bulan=${month}`}
                                title={`Unduh Excel 3 sheet (${team.excel_export.period_label})`}
                                className={btn.primary}
                            >
                                <FileSpreadsheet className="h-4 w-4" /> Ekspor
                                Excel (.xlsx)
                            </a>
                        )}
                        <a
                            href={`/absensi/ekspor?bulan=${month}`}
                            className={btn.secondary}
                        >
                            <Download className="h-4 w-4" /> Ekspor CSV
                        </a>
                    </div>
                }
            >
                {team.excel_export?.enabled && (
                    <p className="mb-3 rounded-lg border border-border-subtle bg-surface-muted/50 px-3 py-2 text-[12.5px] text-text-secondary">
                        Periode Ekspor Excel aktif:{" "}
                        <strong className="font-semibold text-text-primary">
                            {team.excel_export.period_label}
                        </strong>{" "}
                        (berisi sheet ABSEN, REKAP ABSEN, dan MASTER DATA).
                    </p>
                )}
                {/* HP: daftar kartu rekap per karyawan */}
                <ul className="space-y-2.5 md:hidden">
                    {team.stats.map((s) => (
                        <li
                            key={s.user_id}
                            className="rounded-[10px] border border-border-subtle p-3"
                        >
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <p className="font-semibold text-[14px] text-text-primary">
                                    {s.name}
                                </p>
                                <span
                                    className={`text-[13px] font-semibold tabular-nums ${s.score === null ? "text-text-muted" : s.score >= 85 ? "text-success" : s.score >= 65 ? "text-amber-700" : "text-danger"}`}
                                >
                                    Skor {s.score ?? "-"}
                                </span>
                            </div>
                            <dl className="mt-2 grid grid-cols-2 gap-x-3 gap-y-1.5 text-[12px] min-[380px]:grid-cols-3">
                                <div>
                                    <dt className="text-text-muted">Tepat waktu</dt>
                                    <dd className="font-semibold tabular-nums text-text-primary">{s.on_time + s.field}</dd>
                                </div>
                                <div>
                                    <dt className="text-text-muted">Terlambat</dt>
                                    <dd className="font-semibold tabular-nums text-text-primary">
                                        {s.late}
                                        {s.late > 0 ? ` (${s.avg_late_minutes}m)` : ""}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-text-muted">Alpha</dt>
                                    <dd className="font-semibold tabular-nums text-text-primary">{s.absent}</dd>
                                </div>
                                <div>
                                    <dt className="text-text-muted">Izin/sakit/cuti</dt>
                                    <dd className="font-semibold tabular-nums text-text-primary">{s.off}</dd>
                                </div>
                                <div>
                                    <dt className="text-text-muted">Lupa pulang</dt>
                                    <dd className="font-semibold tabular-nums text-text-primary">{s.missing_checkout}</dd>
                                </div>
                                <div>
                                    <dt className="text-text-muted">Beruntun</dt>
                                    <dd className="font-semibold tabular-nums text-text-primary">{s.streak} hari</dd>
                                </div>
                            </dl>
                            <div className="mt-2.5 flex flex-wrap items-center gap-3 border-t border-border-subtle pt-2">
                                {team.excel_export?.enabled && (
                                    <a
                                        href={`/absensi/ekspor-excel?bulan=${month}&user=${s.user_id}`}
                                        className="text-[12.5px] font-semibold text-navy underline"
                                    >
                                        Unduh Excel
                                    </a>
                                )}
                                <a
                                    href={`/absensi/ekspor?bulan=${month}&user=${s.user_id}`}
                                    className="text-[12.5px] font-medium text-text-secondary underline"
                                >
                                    Unduh CSV
                                </a>
                            </div>
                        </li>
                    ))}
                </ul>

                <div className="-mx-4 hidden overflow-x-auto px-4 sm:mx-0 sm:px-0 md:block">
                    <table className="w-full min-w-[720px] text-left text-[13px]">
                        <thead className="text-[12px] text-text-muted">
                            <tr className="border-b border-border-subtle">
                                <th className="py-2 pr-3 font-medium">Nama</th>
                                <th className="py-2 pr-3 font-medium">Skor</th>
                                <th className="py-2 pr-3 font-medium">
                                    Tepat waktu
                                </th>
                                <th className="py-2 pr-3 font-medium">
                                    Terlambat
                                </th>
                                <th className="py-2 pr-3 font-medium">Alpha</th>
                                <th className="py-2 pr-3 font-medium">
                                    Izin, sakit, cuti
                                </th>
                                <th className="py-2 pr-3 font-medium">
                                    Lupa pulang
                                </th>
                                <th className="py-2 pr-3 font-medium">
                                    Beruntun
                                </th>
                                <th
                                    className="py-2 font-medium"
                                    aria-label="Ekspor per orang"
                                />
                            </tr>
                        </thead>
                        <tbody>
                            {team.stats.map((s) => (
                                <tr
                                    key={s.user_id}
                                    className="border-b border-border-subtle last:border-0"
                                >
                                    <td className="py-2.5 pr-3 font-medium text-text-primary">
                                        {s.name}
                                    </td>
                                    <td
                                        className={`py-2.5 pr-3 font-semibold tabular-nums ${s.score === null ? "text-text-muted" : s.score >= 85 ? "text-success" : s.score >= 65 ? "text-amber-700" : "text-danger"}`}
                                    >
                                        {s.score ?? "-"}
                                    </td>
                                    <td className="py-2.5 pr-3 tabular-nums">
                                        {s.on_time + s.field}
                                    </td>
                                    <td className="py-2.5 pr-3 tabular-nums">
                                        {s.late}
                                        {s.late > 0 && (
                                            <span className="text-text-muted">
                                                {" "}
                                                · rata-rata {
                                                    s.avg_late_minutes
                                                }{" "}
                                                menit
                                            </span>
                                        )}
                                    </td>
                                    <td className="py-2.5 pr-3 tabular-nums">
                                        {s.absent}
                                    </td>
                                    <td className="py-2.5 pr-3 tabular-nums">
                                        {s.off}
                                    </td>
                                    <td className="py-2.5 pr-3 tabular-nums">
                                        {s.missing_checkout}
                                    </td>
                                    <td className="py-2.5 pr-3 tabular-nums">
                                        {s.streak} hari
                                    </td>
                                    <td className="py-2.5">
                                        <div className="flex items-center gap-2.5">
                                            {team.excel_export?.enabled && (
                                                <a
                                                    href={`/absensi/ekspor-excel?bulan=${month}&user=${s.user_id}`}
                                                    className="text-[12px] font-semibold text-navy underline"
                                                >
                                                    Excel
                                                </a>
                                            )}
                                            <a
                                                href={`/absensi/ekspor?bulan=${month}&user=${s.user_id}`}
                                                className="text-[12px] font-medium text-text-secondary underline"
                                            >
                                                CSV
                                            </a>
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </SectionCard>

            <SectionCard
                title="Pola dan Analisis AI"
                subtitle="Dihitung otomatis; analisis AI hanya memproses nama dan angka saat tombol ditekan."
            >
                <div className="grid gap-5 lg:grid-cols-2">
                    <div>
                        <p className="mb-2 text-[13px] font-semibold text-text-primary">
                            Terlambat per hari
                        </p>
                        <ul className="space-y-1.5">
                            {team.patterns.weekday_late.map((w) => (
                                <li
                                    key={w.day}
                                    className="flex items-center gap-2 text-[12.5px]"
                                >
                                    <span className="w-14 text-text-secondary">
                                        {w.day}
                                    </span>
                                    <span className="h-2.5 flex-1 overflow-hidden rounded-full bg-surface-muted">
                                        <span
                                            className="block h-full rounded-full bg-rose-400"
                                            style={{
                                                width: `${(w.count / maxWeekday) * 100}%`,
                                            }}
                                        />
                                    </span>
                                    <span className="w-6 text-right tabular-nums text-text-secondary">
                                        {w.count}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </div>
                    <div className="space-y-3">
                        <div>
                            <p className="mb-1.5 text-[13px] font-semibold text-text-primary">
                                Perubahan skor dari bulan lalu
                            </p>
                            {team.patterns.trends.length === 0 ? (
                                <p className="text-[12.5px] text-text-muted">
                                    Belum ada data bulan lalu.
                                </p>
                            ) : (
                                <ul className="space-y-1 text-[12.5px]">
                                    {team.patterns.trends.map((t) => (
                                        <li
                                            key={t.name}
                                            className="text-text-secondary"
                                        >
                                            {t.name}: {t.before} ke {t.score}{" "}
                                            <span
                                                className={
                                                    t.change > 0
                                                        ? "text-success"
                                                        : t.change < 0
                                                          ? "text-danger"
                                                          : "text-text-muted"
                                                }
                                            >
                                                {t.change > 0
                                                    ? `naik ${t.change}`
                                                    : t.change < 0
                                                      ? `turun ${Math.abs(t.change)}`
                                                      : "tetap"}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                        <div>
                            <p className="mb-1.5 text-[13px] font-semibold text-text-primary">
                                Anomali
                            </p>
                            {team.patterns.anomalies.length === 0 ? (
                                <p className="text-[12.5px] text-text-muted">
                                    Tidak ada anomali.
                                </p>
                            ) : (
                                <ul className="list-disc space-y-1 pl-4 text-[12.5px] text-amber-900">
                                    {team.patterns.anomalies.map((a) => (
                                        <li key={a}>{a}</li>
                                    ))}
                                </ul>
                            )}
                        </div>
                    </div>
                </div>

                <div className="mt-5 border-t border-border-subtle pt-4">
                    {ai && (
                        <div className="mb-3 space-y-2">
                            <p className="text-[13.5px] leading-relaxed text-text-primary">
                                {ai.ringkasan}
                            </p>
                            {Array.isArray(ai.poin) && ai.poin.length > 0 && (
                                <ul className="list-disc space-y-1 pl-4 text-[13px] text-text-secondary">
                                    {ai.poin.map((p, idx) => (
                                        <li key={`${idx}-${p}`}>{p}</li>
                                    ))}
                                </ul>
                            )}
                            <p className="text-[11.5px] text-text-muted">
                                Dibuat {ai.at}
                            </p>
                        </div>
                    )}
                    {aiError && (
                        <p className="mb-2 text-[12.5px] text-danger">
                            {aiError}
                        </p>
                    )}
                    {team.can_review !== false && (
                    <button
                        type="button"
                        className={btn.secondary}
                        disabled={aiBusy || !team.ai_ready}
                        onClick={() => void runAi()}
                    >
                        {aiBusy ? (
                            <LoaderCircle className="h-4 w-4 animate-spin" />
                        ) : (
                            <Sparkles className="h-4 w-4" />
                        )}
                        {ai ? "Perbarui Analisis AI" : "Buat Analisis AI"}
                    </button>
                    )}
                    {team.can_review !== false && !team.ai_ready && (
                        <p className="mt-1.5 text-[12px] text-text-muted">
                            Layanan AI belum diaktifkan Administrator.
                        </p>
                    )}
                </div>
            </SectionCard>

            {photo && (
                <div
                    className="fixed inset-0 z-[90] flex items-center justify-center bg-black/80 p-4"
                    role="dialog"
                    aria-modal="true"
                    aria-label="Foto absen"
                    onClick={() => setPhoto(null)}
                >
                    <img
                        src={photo}
                        alt="Foto absen ukuran besar"
                        className="max-h-[88dvh] max-w-full rounded-lg"
                    />
                    <button
                        type="button"
                        className="absolute top-[max(1rem,env(safe-area-inset-top))] right-4 rounded-full bg-black/60 p-2 text-white"
                        aria-label="Tutup foto"
                        onClick={() => setPhoto(null)}
                    >
                        <X className="h-5 w-5" />
                    </button>
                </div>
            )}
        </div>
    );
}
