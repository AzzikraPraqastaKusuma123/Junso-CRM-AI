import { router, useForm, usePage } from "@inertiajs/react";
import {
    Camera,
    CheckCircle2,
    LoaderCircle,
    LogIn,
    LogOut,
    MapPin,
    MapPinOff,
    Paperclip,
    Send,
    X,
} from "lucide-react";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import {
    AiBadge,
    ReviewBadge,
    StatusBadge,
    hm,
    minutesLabel,
    zoneLabel,
} from "@/components/attendance/badges";
import {
    CameraCapture,
    type CameraStampConfig,
} from "@/components/attendance/camera-capture";
import {
    EvidenceMeter,
    OfficeCard,
    TextReadLine,
    altHint,
    altSign,
    markerLabel,
} from "@/components/attendance/office-card";
import {
    GpsBanner,
    GpsPrompt,
    issueFromError,
    useGpsGuard,
} from "@/components/attendance/gps-prompt";
import { MyAlerts } from "@/components/attendance/my-alerts";
import { MapToggle } from "@/components/attendance/points-map";
import { MyStoryCard } from "@/components/attendance/story-panel";
import type { MeData, RequestView, Rules } from "@/components/attendance/types";
import { field, label } from "@/components/agents/agent-shell";
import { SectionCard, btn } from "@/components/ui";
import {
    GeoError,
    distanceMeters,
    readLocation,
    type GeoFix,
} from "@/lib/attendance-geo";
import { refreshAttendanceStatus } from "@/lib/attendance-live";
import { csrfHeaders } from "@/lib/instant-chat";
import type { SharedProps } from "@/types";

type Step =
    | { kind: "idle" }
    | { kind: "locating"; action: "in" | "out" }
    | {
          kind: "outside";
          fix: GeoFix;
          distance: number;
          office: string;
          radius: number;
          /** Foto yang sudah diambil, dipakai lagi bila memilih Dinas Luar atau WFH. */
          photo?: Blob;
      }
    | {
          kind: "camera";
          action: "in" | "out";
          fix: GeoFix | null;
          mode: "office" | "field" | "wfh";
          reason: string;
          location?: Rules["locations"][number];
      }
    | { kind: "sending"; action: "in" | "out" };

function useServerClock(serverNow: string): Date {
    const offset = useMemo(
        () => new Date(serverNow).getTime() - Date.now(),
        [serverNow],
    );
    const [now, setNow] = useState(() => new Date(Date.now() + offset));
    useEffect(() => {
        const id = window.setInterval(
            () => setNow(new Date(Date.now() + offset)),
            1000,
        );
        return () => window.clearInterval(id);
    }, [offset]);
    return now;
}

function wibSecondsOfDay(date: Date): number {
    const parts = new Intl.DateTimeFormat("en-GB", {
        timeZone: "Asia/Jakarta",
        hour: "2-digit",
        minute: "2-digit",
        second: "2-digit",
        hour12: false,
    }).formatToParts(date);
    const h = Number(parts.find((p) => p.type === "hour")?.value ?? 0);
    const m = Number(parts.find((p) => p.type === "minute")?.value ?? 0);
    const s = Number(parts.find((p) => p.type === "second")?.value ?? 0);
    return h * 3600 + m * 60 + s;
}

function parseHmSeconds(hmStr: string): number {
    const [h, m] = hmStr.split(":").map((n) => Number(n) || 0);
    return h * 3600 + m * 60;
}

export function MyPanel({
    me,
    rules,
    serverNow,
}: {
    me: MeData;
    rules: Rules;
    serverNow: string;
}) {
    const { auth } = usePage<SharedProps>().props;
    const userName = auth.user?.name ?? "Karyawan";
    const now = useServerClock(serverNow);
    const [step, setStep] = useState<Step>({ kind: "idle" });
    const [photoModal, setPhotoModal] = useState<string | null>(null);
    const [notice, setNotice] = useState<{
        tone: "good" | "bad" | "warn";
        text: string;
    } | null>(null);
    const [fieldReason, setFieldReason] = useState("");
    const [justDone, setJustDone] = useState<"in" | "out" | null>(null);
    const geoRef = useRef<Promise<GeoFix> | null>(null);
    const [previewFix, setPreviewFix] = useState<GeoFix | null>(null);
    const [geo, setGeo] = useState<
        | { kind: "reading" }
        | { kind: "ok"; fix: GeoFix }
        | { kind: "error"; text: string }
        | null
    >(null);
    const [fieldMode, setFieldMode] = useState<"field" | "wfh">("field");
    const today = me.today;
    // Pop up "Aktifkan lokasi GPS" dicek otomatis selama masih ada absen yang perlu lokasi hari ini.
    const gps = useGpsGuard(!today?.check_out);
    const primaryLoc = rules.locations[0];
    const marker = markerLabel(primaryLoc);
    const textMode = !!primaryLoc?.text;

    const handleOfficeFix = useCallback((fix: GeoFix) => {
        setPreviewFix(fix);
    }, []);

    const clock = now.toLocaleTimeString("id-ID", {
        timeZone: "Asia/Jakarta",
        hour: "2-digit",
        minute: "2-digit",
        second: "2-digit",
    });

    const deadlineSec =
        parseHmSeconds(me.schedule.start) + me.schedule.grace * 60;
    const isPastDeadline = wibSecondsOfDay(now) > deadlineSec;

    const nearest = (fix: GeoFix) => {
        let best: {
            loc: Rules["locations"][number];
            name: string;
            radius: number;
            distance: number;
        } | null = null;
        for (const loc of rules.locations) {
            const d = distanceMeters(fix.lat, fix.lng, loc.lat, loc.lng);
            if (!best || d < best.distance) {
                best = { loc, name: loc.name, radius: loc.radius, distance: d };
            }
        }
        return best;
    };

    /**
     * Kamera langsung terbuka saat Absen Masuk ditekan (tanpa galeri), lokasi dibaca bersamaan.
     * Setelah foto berstempel waktu dan peta zona diambil, zona dicek lalu absen dikirim.
     */
    const startCheckIn = () => {
        setNotice(null);
        const reading = readLocation();
        reading.catch(() => undefined);
        geoRef.current = reading;
        setGeo({ kind: "reading" });
        reading.then(
            (fix) => {
                setPreviewFix(fix);
                setGeo({ kind: "ok", fix });
            },
            (e) => {
                setGeo({
                    kind: "error",
                    text:
                        e instanceof GeoError
                            ? e.message
                            : "Lokasi belum terbaca.",
                });
                const issue = issueFromError(e);
                if (issue) gps.show(issue);
            },
        );
        setStep({
            kind: "camera",
            action: "in",
            fix: null,
            mode: "office",
            reason: "",
            location: rules.locations[0],
        });
    };

    const finishCheckIn = async (photo: Blob) => {
        setStep({ kind: "locating", action: "in" });
        let fix: GeoFix | null = null;
        try {
            fix = await (geoRef.current ?? readLocation());
        } catch (e) {
            setStep({ kind: "idle" });
            if (rules.require_gps) {
                setNotice({
                    tone: "bad",
                    text:
                        e instanceof GeoError
                            ? e.message
                            : "Lokasi belum terbaca. Coba lagi.",
                });
                return;
            }
        }
        const near = fix ? nearest(fix) : null;
        if (fix && rules.require_gps) {
            if (fix.accuracy > rules.max_accuracy_m) {
                setStep({ kind: "idle" });
                setNotice({
                    tone: "warn",
                    text: `Sinyal GPS kurang akurat, sekitar ${fix.accuracy} m. Batasnya ${rules.max_accuracy_m} m. Pindah ke dekat pintu atau jendela lalu coba lagi.`,
                });
                return;
            }
            if (!near) {
                setStep({ kind: "idle" });
                setNotice({
                    tone: "bad",
                    text: "Lokasi kantor belum diatur Administrator, jadi absen belum bisa dipakai.",
                });
                return;
            }
            if (near.distance > near.radius + fix.accuracy) {
                setStep({
                    kind: "outside",
                    fix,
                    distance: Math.round(near.distance),
                    office: near.name,
                    radius: near.radius,
                    photo,
                });
                return;
            }
        }
        await send("in", fix, photo, "office", "");
    };

    const startCheckOut = async () => {
        setNotice(null);
        setStep({ kind: "locating", action: "out" });
        let fix: GeoFix | null = null;
        try {
            fix = await readLocation();
            setPreviewFix(fix);
        } catch (e) {
            fix = null;
            const issue = issueFromError(e);
            if (issue) gps.show(issue);
        }
        if (rules.checkout_photo) {
            setStep({
                kind: "camera",
                action: "out",
                fix,
                mode: "office",
                reason: "",
                location: rules.locations[0],
            });
            return;
        }
        await send("out", fix, null, "office", "");
    };

    const send = async (
        action: "in" | "out",
        fix: GeoFix | null,
        photo: Blob | null,
        mode: "office" | "field" | "wfh",
        reason: string,
    ) => {
        setStep({ kind: "sending", action });
        const body = new FormData();
        if (photo) body.append("photo", photo, `absen-${action}.jpg`);
        if (fix) {
            body.append("lat", String(fix.lat));
            body.append("lng", String(fix.lng));
            body.append("accuracy", String(fix.accuracy));
            body.append("source", fix.source);
            if (fix.mock !== null) body.append("mock", fix.mock ? "1" : "0");
        }
        if (action === "in") {
            body.append("mode", mode);
            if (reason) body.append("reason", reason);
        }
        try {
            const res = await fetch(
                action === "in" ? "/absensi/masuk" : "/absensi/pulang",
                {
                    method: "POST",
                    body,
                    credentials: "same-origin",
                    headers: { Accept: "application/json", ...csrfHeaders() },
                },
            );
            const data = (await res.json().catch(() => ({}))) as {
                message?: string;
                errors?: Record<string, string[]>;
                reason?: string;
            };
            if (!res.ok) {
                const first = data.errors
                    ? Object.values(data.errors)[0]?.[0]
                    : null;
                setNotice({
                    tone: data.reason === "foto_ditolak" ? "warn" : "bad",
                    text:
                        first ??
                        data.message ??
                        "Absen gagal tersimpan. Coba lagi.",
                });
                setStep({ kind: "idle" });
                return;
            }
            setNotice({
                tone: "good",
                text: data.message ?? "Absen tersimpan.",
            });
            setStep({ kind: "idle" });
            setJustDone(action);
            refreshAttendanceStatus();
            router.reload({
                only: ["me", "serverNow"],
                onFinish: () => setJustDone(null),
            });
        } catch {
            setNotice({
                tone: "bad",
                text: "Koneksi internet terputus. Absen belum tersimpan, coba lagi.",
            });
            setStep({ kind: "idle" });
        }
    };

    const busy = step.kind === "locating" || step.kind === "sending";
    const canCheckIn = !today && !me.leave && justDone !== "in";
    const canCheckOut =
        !!today?.check_in && !today.check_out && justDone !== "out";
    const toneClass = {
        good: "border-emerald-200 bg-emerald-50 text-emerald-800",
        bad: "border-rose-200 bg-rose-50 text-rose-800",
        warn: "border-amber-200 bg-amber-50 text-amber-900",
    };

    const statusLine = (() => {
        if (me.leave) {
            return { text: `Tercatat ${me.leave}`, dot: "bg-sky-600", cls: "text-sky-700" };
        }
        if (today?.check_out) {
            return { text: "Absen hari ini lengkap", dot: "bg-emerald-600", cls: "text-emerald-700" };
        }
        if (today?.check_in) {
            return today.status === "late"
                ? {
                      text: `Sudah masuk · terlambat ${today.late_minutes} menit`,
                      dot: "bg-amber-500",
                      cls: "text-amber-800",
                  }
                : { text: "Sudah masuk · tepat waktu", dot: "bg-emerald-600", cls: "text-emerald-700" };
        }
        if (me.holiday) {
            return { text: `Libur · ${me.holiday}`, dot: "bg-sky-600", cls: "text-sky-700" };
        }
        if (!me.workday) {
            return { text: "Bukan hari kerja", dot: "bg-slate-400", cls: "text-text-secondary" };
        }
        if (isPastDeadline) {
            return {
                text: `Lewat batas masuk ${me.schedule.start} WIB`,
                dot: "bg-rose-600",
                cls: "text-rose-700",
            };
        }
        return { text: "Dalam jam masuk", dot: "bg-emerald-600", cls: "text-emerald-700" };
    })();

    // Susun data stempel live untuk kamera saat modal terbuka.
    const activeCameraStamp: CameraStampConfig | undefined = (() => {
        if (step.kind !== "camera") return undefined;
        const activeFix =
            step.fix ?? (geo?.kind === "ok" ? geo.fix : previewFix);
        const targetLoc =
            (activeFix ? nearest(activeFix)?.loc : null) ??
            step.location ??
            primaryLoc ??
            null;
        return {
            serverNow,
            userName,
            actionLabel:
                step.action === "out"
                    ? "Absen Pulang"
                    : step.mode === "wfh"
                      ? "WFH"
                      : step.mode === "field"
                        ? "Dinas Luar"
                        : "Absen Masuk",
            office: targetLoc
                ? {
                      lat: targetLoc.lat,
                      lng: targetLoc.lng,
                      radius: targetLoc.radius,
                      address: targetLoc.address,
                  }
                : null,
            userPoint: activeFix
                ? {
                      lat: activeFix.lat,
                      lng: activeFix.lng,
                      accuracy: activeFix.accuracy,
                  }
                : null,
            geoStatusText:
                geo?.kind === "error" && !activeFix
                    ? geo.text
                    : geo?.kind === "reading" && !activeFix
                      ? "Membaca koordinat GPS..."
                      : null,
        };
    })();

    return (
        <div className="space-y-4">
            <GpsBanner guard={gps} />
            <GpsPrompt guard={gps} />
            {/* Baris utama absen hari ini: permukaan putih bersih dengan aksen navy tipis */}
            <section className="rounded-[10px] border border-border-subtle border-l-[3px] border-l-navy bg-surface">
                <div className="flex flex-col gap-4 p-5 sm:flex-row sm:items-center sm:justify-between">
                    <div className="min-w-0 space-y-1.5">
                        <div className="flex flex-wrap items-center gap-x-2.5 gap-y-1 text-[12.5px]">
                            <span className="font-medium text-text-secondary">
                                {me.today_label}
                            </span>
                            <span className="text-border-strong" aria-hidden>
                                ·
                            </span>
                            <span
                                className={`inline-flex items-center gap-1.5 font-medium ${statusLine.cls}`}
                            >
                                <span
                                    className={`h-1.5 w-1.5 rounded-full ${statusLine.dot}`}
                                />
                                {statusLine.text}
                            </span>
                        </div>

                        <div className="flex items-baseline gap-2">
                            <p className="text-[32px] leading-none font-semibold tracking-[-0.03em] text-navy tabular-nums sm:text-[38px]">
                                {clock}
                            </p>
                            <span className="text-[12.5px] font-semibold tracking-wide text-text-muted">
                                WIB
                            </span>
                        </div>

                        <p className="text-[12.5px] text-text-muted">
                            Jam kerja {me.schedule.start} – {me.schedule.end}
                            {me.schedule.grace > 0
                                ? ` (toleransi ${me.schedule.grace} menit)`
                                : ""}
                            {primaryLoc
                                ? ` · ${primaryLoc.name} (radius ${primaryLoc.radius} m)`
                                : ""}
                        </p>
                    </div>

                    <div className="flex w-full shrink-0 flex-col gap-1.5 sm:w-[270px]">
                        {canCheckIn && (
                            <button
                                type="button"
                                className={`${btn.primary} h-11 w-full text-[14px]`}
                                disabled={busy}
                                onClick={() => void startCheckIn()}
                            >
                                {busy ? (
                                    <LoaderCircle className="h-4 w-4 animate-spin" />
                                ) : (
                                    <LogIn className="h-4 w-4" />
                                )}
                                {step.kind === "locating"
                                    ? "Membaca lokasi..."
                                    : step.kind === "sending"
                                      ? "Mengirim absen..."
                                      : "Absen Masuk"}
                            </button>
                        )}
                        {canCheckOut && (
                            <button
                                type="button"
                                className={`${btn.primary} h-11 w-full text-[14px]`}
                                disabled={busy}
                                onClick={() => void startCheckOut()}
                            >
                                {busy ? (
                                    <LoaderCircle className="h-4 w-4 animate-spin" />
                                ) : (
                                    <LogOut className="h-4 w-4" />
                                )}
                                {step.kind === "locating"
                                    ? "Membaca lokasi..."
                                    : step.kind === "sending"
                                      ? "Mengirim absen..."
                                      : "Absen Pulang"}
                            </button>
                        )}
                        {!canCheckIn && !canCheckOut && today?.check_out && (
                            <div className="flex items-center justify-center gap-2 rounded-[8px] border border-emerald-200 bg-emerald-50/70 px-3.5 py-2.5 text-[13px] font-medium text-emerald-800">
                                <CheckCircle2 className="h-4 w-4 text-emerald-600" />
                                Masuk {hm(today.check_in)} · Pulang{" "}
                                {hm(today.check_out)} WIB
                            </div>
                        )}
                        {(canCheckIn || (canCheckOut && rules.checkout_photo)) && (
                            <p className="flex items-start gap-1.5 text-[11.5px] leading-snug text-text-muted">
                                <Camera className="mt-0.5 h-3.5 w-3.5 shrink-0 text-text-secondary" />
                                <span>
                                    Kamera langsung (tanpa galeri). Foto
                                    otomatis berstempel jam, tanggal, dan peta
                                    zona.
                                </span>
                            </p>
                        )}
                    </div>
                </div>
            </section>

            {/* Peringatan / Notice / Status Luar Zona / Detail Absen Hari Ini */}
            {canCheckIn &&
                rules.require_gps &&
                rules.locations.length === 0 && (
                    <p className="rounded-[10px] border border-amber-200 bg-amber-50 px-4 py-3 text-[13px] text-amber-900">
                        Lokasi kantor belum diatur Administrator, jadi lokasi
                        dan kamera absen belum bisa dipakai. Minta Admin mengisi
                        lokasi kantor di Absensi, bagian Kontrol.
                    </p>
                )}

            {(me.holiday || !me.workday || me.leave) && (
                <p className="rounded-[10px] border border-border-subtle bg-surface px-4 py-2.5 text-[13px] text-text-secondary">
                    {me.leave
                        ? `Hari ini Anda tercatat ${me.leave} yang sudah disetujui. Tidak perlu absen.`
                        : me.holiday
                          ? `Hari ini libur: ${me.holiday}. Absen tetap bisa dipakai bila Anda masuk.`
                          : "Hari ini bukan hari kerja. Absen tetap bisa dipakai bila Anda masuk."}
                </p>
            )}

            <MyAlerts me={me} canCheckIn={canCheckIn} />

            {notice && (
                <p
                    role="status"
                    className={`rounded-[10px] border px-4 py-3 text-[13px] leading-relaxed ${toneClass[notice.tone]}`}
                >
                    {notice.text}
                </p>
            )}

            {step.kind === "outside" && (
                <div className="space-y-3 rounded-[10px] border border-rose-200 bg-rose-50/70 p-4">
                    <p className="flex items-start gap-2 text-[13px] leading-relaxed text-rose-800">
                        <MapPinOff className="mt-0.5 h-4 w-4 shrink-0" />
                        Anda berada {step.distance.toLocaleString("id-ID")} m
                        dari {step.office}, batas zona {step.radius} m. Absen
                        dari dalam zona kantor.
                    </p>
                    {rules.allow_field_mode ? (
                        <div className="space-y-2.5">
                            <p className="text-[13px] font-medium text-text-primary">
                                Sedang Dinas Luar atau WFH?
                            </p>
                            <div className="flex gap-2">
                                {(["field", "wfh"] as const).map((m) => (
                                    <button
                                        key={m}
                                        type="button"
                                        onClick={() => setFieldMode(m)}
                                        className={`rounded-lg border px-3 py-1.5 text-[13px] font-medium ${fieldMode === m ? "border-navy bg-navy text-white" : "border-border-subtle bg-surface text-text-primary"}`}
                                    >
                                        {m === "field" ? "Dinas Luar" : "WFH"}
                                    </button>
                                ))}
                            </div>
                            <textarea
                                className={`${field} h-20 py-2`}
                                placeholder="Tulis alasan, misalnya ambil stok di gudang Bekasi"
                                value={fieldReason}
                                maxLength={300}
                                onChange={(e) => setFieldReason(e.target.value)}
                            />
                            <div className="flex flex-wrap gap-2">
                                <button
                                    type="button"
                                    className={btn.secondary}
                                    onClick={() => setStep({ kind: "idle" })}
                                >
                                    Batal
                                </button>
                                <button
                                    type="button"
                                    className={btn.primary}
                                    disabled={fieldReason.trim().length < 5}
                                    onClick={() =>
                                        step.photo
                                            ? void send(
                                                  "in",
                                                  step.fix,
                                                  step.photo,
                                                  fieldMode,
                                                  fieldReason.trim(),
                                              )
                                            : setStep({
                                                  kind: "camera",
                                                  action: "in",
                                                  fix: step.fix,
                                                  mode: fieldMode,
                                                  reason: fieldReason.trim(),
                                              })
                                    }
                                >
                                    {step.photo
                                        ? "Kirim absen dengan foto tadi"
                                        : "Lanjut foto lokasi"}
                                </button>
                            </div>
                            <p className="text-[12px] text-text-muted">
                                Absen Dinas Luar atau WFH menunggu persetujuan
                                Owner.
                            </p>
                        </div>
                    ) : (
                        <button
                            type="button"
                            className={btn.secondary}
                            onClick={() => setStep({ kind: "idle" })}
                        >
                            Tutup
                        </button>
                    )}
                </div>
            )}

            {today && (
                <SectionCard
                    title="Catatan Absen Hari Ini"
                    subtitle={
                        today.check_in
                            ? `Masuk ${hm(today.check_in)} WIB · Pulang ${hm(today.check_out)} WIB${today.work_minutes !== null ? ` · ${minutesLabel(today.work_minutes)} kerja` : ""}`
                            : (today.note ?? "Tercatat hari ini")
                    }
                    action={
                        <div className="flex flex-wrap items-center gap-1.5">
                            <StatusBadge record={today} />
                            <ReviewBadge status={today.review_status} />
                            <AiBadge record={today} />
                        </div>
                    }
                >
                    <div className="grid gap-4 sm:grid-cols-[1fr_auto]">
                        <div className="space-y-2.5">
                            {zoneLabel(today) && (
                                <p className="flex items-center gap-1.5 text-[12.5px] text-text-secondary">
                                    <MapPin className="h-3.5 w-3.5 text-navy" />{" "}
                                    {zoneLabel(today)}
                                </p>
                            )}
                            {today.evidence && (
                                <EvidenceMeter
                                    evidence={today.evidence}
                                    text={today.ai_text_required}
                                    unchecked={
                                        !today.ai_status ||
                                        today.ai_status === "manual_fallback"
                                    }
                                />
                            )}
                            <TextReadLine record={today} />
                            {today.point && today.office && (
                                <MapToggle
                                    office={today.office}
                                    radius={today.office.radius}
                                    user={today.point}
                                    userAccuracy={today.accuracy}
                                    officeName={today.office.name}
                                    userLabel="Titik absen Anda"
                                />
                            )}
                            {today.review_status === "pending" &&
                                today.review_reasons.length > 0 && (
                                    <p className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-[12.5px] text-amber-900">
                                        {today.review_reasons.join(" ")}
                                    </p>
                                )}
                            {today.review_note && (
                                <p className="text-[12.5px] text-text-muted">
                                    Catatan: {today.review_note}
                                </p>
                            )}
                        </div>
                        {today.photo_in && (
                            <button
                                type="button"
                                onClick={() => setPhotoModal(today.photo_in)}
                                className="group relative h-36 w-36 overflow-hidden rounded-[8px] ring-1 ring-border-subtle sm:justify-self-end"
                                aria-label="Perbesar foto absen masuk"
                            >
                                <img
                                    src={today.photo_in}
                                    alt="Foto absen masuk"
                                    className="h-full w-full object-cover transition-transform duration-150 group-hover:scale-[1.03]"
                                    loading="lazy"
                                />
                                <span className="absolute inset-x-0 bottom-0 bg-black/60 py-1 text-center text-[10.5px] font-medium text-white">
                                    Perbesar foto
                                </span>
                            </button>
                        )}
                    </div>
                </SectionCard>
            )}

            {/* Strip ringkasan 5 metrik datar menyatu (tanpa kotak ikon pastel) */}
            {me.stats && (
                <section
                    aria-label="Ringkasan absensi bulan ini"
                    className="grid grid-cols-2 divide-y divide-border-subtle overflow-hidden rounded-[10px] border border-border-subtle bg-surface sm:grid-cols-5 sm:divide-x sm:divide-y-0"
                >
                    <div className="px-4 py-3.5">
                        <p className="text-[12px] text-text-muted">
                            Skor Disiplin
                        </p>
                        <p
                            className={`mt-1 text-[22px] leading-tight font-semibold tabular-nums ${
                                me.stats.score === null
                                    ? "text-text-muted"
                                    : me.stats.score >= 85
                                      ? "text-emerald-700"
                                      : me.stats.score >= 65
                                        ? "text-amber-700"
                                        : "text-rose-700"
                            }`}
                        >
                            {me.stats.score !== null ? (
                                <>
                                    {me.stats.score}
                                    <span className="text-[12.5px] font-normal text-text-muted">
                                        /100
                                    </span>
                                </>
                            ) : (
                                "—"
                            )}
                        </p>
                        <p className="mt-0.5 text-[11.5px] text-text-muted">
                            {me.stats.score === null
                                ? "Belum ada data"
                                : "Bulan ini"}
                        </p>
                    </div>

                    <div className="border-l border-border-subtle px-4 py-3.5 sm:border-l-0">
                        <p className="text-[12px] text-text-muted">
                            Tepat Waktu
                        </p>
                        <p className="mt-1 text-[22px] leading-tight font-semibold text-emerald-700 tabular-nums">
                            {me.stats.on_time + me.stats.field}
                        </p>
                        <p className="mt-0.5 text-[11.5px] text-text-muted">
                            hari hadir
                        </p>
                    </div>

                    <div className="px-4 py-3.5">
                        <p className="text-[12px] text-text-muted">Terlambat</p>
                        <p
                            className={`mt-1 text-[22px] leading-tight font-semibold tabular-nums ${me.stats.late > 0 ? "text-rose-700" : "text-text-primary"}`}
                        >
                            {me.stats.late}
                        </p>
                        <p className="mt-0.5 text-[11.5px] text-text-muted">
                            {me.stats.late > 0
                                ? `rata-rata ${me.stats.avg_late_minutes} mnt`
                                : "hari"}
                        </p>
                    </div>

                    <div className="border-l border-border-subtle px-4 py-3.5 sm:border-l-0">
                        <p className="text-[12px] text-text-muted">Alpha</p>
                        <p
                            className={`mt-1 text-[22px] leading-tight font-semibold tabular-nums ${me.stats.absent > 0 ? "text-rose-700" : "text-text-primary"}`}
                        >
                            {me.stats.absent}
                        </p>
                        <p className="mt-0.5 text-[11.5px] text-text-muted">
                            tanpa keterangan
                        </p>
                    </div>

                    <div className="col-span-2 px-4 py-3.5 sm:col-span-1">
                        <p className="text-[12px] text-text-muted">Beruntun</p>
                        <p className="mt-1 text-[22px] leading-tight font-semibold text-text-primary tabular-nums">
                            {me.stats.streak}
                        </p>
                        <p className="mt-0.5 text-[11.5px] text-text-muted">
                            hari tepat waktu
                        </p>
                    </div>
                </section>
            )}

            {/* Grid 2 Kolom Seimbang: Peta Zona Kantor (7) + Riwayat Bulan Ini (5) */}
            <div className="grid items-start gap-4 lg:grid-cols-12">
                {rules.locations.length > 0 && (
                    <div className="min-w-0 lg:col-span-7">
                        <OfficeCard
                            rules={rules}
                            todayPoint={today?.point ?? null}
                            todayAccuracy={today?.accuracy ?? null}
                            liveFix={geo?.kind === "ok" ? geo.fix : null}
                            onLocationRead={handleOfficeFix}
                        />
                    </div>
                )}

                <div
                    className={`min-w-0 ${rules.locations.length > 0 ? "lg:col-span-5" : "lg:col-span-12"}`}
                >
                    <SectionCard
                        title="Riwayat Bulan Ini"
                        subtitle="Catatan jam masuk, pulang, dan foto bukti absen."
                        action={
                            <span className="text-[12px] font-medium text-text-muted tabular-nums">
                                {me.history.length} catatan
                            </span>
                        }
                    >
                        {me.history.length === 0 ? (
                            <p className="py-4 text-[13px] leading-relaxed text-text-muted">
                                Belum ada catatan absen pada bulan ini. Setelah
                                Anda melakukan absen masuk, jam kehadiran dan
                                foto bukti berstempel akan tampil di sini.
                            </p>
                        ) : (
                            <ul className="max-h-[430px] divide-y divide-border-subtle overflow-y-auto pr-1">
                                {me.history.map((r) => (
                                    <li
                                        key={r.id}
                                        className="flex items-center justify-between gap-3 py-2.5 first:pt-0 last:pb-0"
                                    >
                                        <div className="flex min-w-0 items-center gap-2.5">
                                            {r.photo_in && (
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setPhotoModal(
                                                            r.photo_in,
                                                        )
                                                    }
                                                    className="h-10 w-10 shrink-0 overflow-hidden rounded-md ring-1 ring-border-subtle"
                                                    aria-label={`Lihat foto absen ${r.date_label}`}
                                                >
                                                    <img
                                                        src={r.photo_in}
                                                        alt={`Foto absen ${r.date_label}`}
                                                        className="h-full w-full object-cover"
                                                        loading="lazy"
                                                    />
                                                </button>
                                            )}
                                            <div className="min-w-0">
                                                <p className="truncate text-[13px] font-medium text-text-primary">
                                                    {r.date_label}
                                                </p>
                                                <p className="text-[12px] text-text-muted tabular-nums">
                                                    {r.check_in
                                                        ? `Masuk ${hm(r.check_in)} · Pulang ${hm(r.check_out)}`
                                                        : (r.note ?? "-")}
                                                </p>
                                            </div>
                                        </div>
                                        <div className="flex shrink-0 flex-wrap items-center justify-end gap-1.5">
                                            <StatusBadge record={r} />
                                            <ReviewBadge
                                                status={r.review_status}
                                            />
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </SectionCard>
                </div>
            </div>

            <MyStoryCard
                key={`${today?.check_in ?? "-"}-${today?.check_out ?? "-"}`}
            />

            {/* Pengajuan Izin, Sakit, Cuti, dan Dinas Luar */}
            <RequestCard requests={me.requests} />

            {step.kind === "camera" && (
                <CameraCapture
                    title={
                        step.action === "in"
                            ? step.mode === "office"
                                ? "Foto Live Absen Masuk"
                                : "Foto Live Dinas Luar"
                            : "Foto Live Absen Pulang"
                    }
                    hint={
                        step.mode === "office"
                            ? (step.location?.text ?? rules.locations[0]?.text)
                                ? `Selfie dengan wajah Anda terlihat jelas, dan ${markerLabel(step.location ?? rules.locations[0])} terbaca di belakang Anda${altHint(step.location ?? rules.locations[0])}.`
                                : `Pastikan wajah Anda dan ${markerLabel(step.location ?? rules.locations[0])} terlihat jelas.`
                            : "Foto langsung wajah Anda dengan latar lokasi saat ini."
                    }
                    startFacing={
                        step.mode === "office" &&
                        textMode &&
                        !rules.require_face
                            ? "environment"
                            : "user"
                    }
                    stamp={activeCameraStamp}
                    signText={
                        step.action === "in" && step.mode === "office"
                            ? (step.location?.text ??
                              rules.locations[0]?.text ??
                              null)
                            : null
                    }
                    signAlt={
                        step.action === "in" && step.mode === "office"
                            ? altSign(step.location ?? rules.locations[0])
                            : null
                    }
                    onClose={() => setStep({ kind: "idle" })}
                    onCapture={(photo) =>
                        step.action === "in" && step.mode === "office"
                            ? void finishCheckIn(photo)
                            : void send(
                                  step.action,
                                  step.fix,
                                  photo,
                                  step.mode,
                                  step.reason,
                              )
                    }
                />
            )}

            {photoModal && (
                <div
                    className="fixed inset-0 z-[95] flex items-center justify-center bg-black/80 p-4"
                    role="dialog"
                    aria-modal="true"
                    aria-label="Foto bukti absen"
                    onClick={() => setPhotoModal(null)}
                >
                    <div
                        className="relative max-h-[90vh] max-w-2xl overflow-hidden rounded-[10px] bg-black"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <button
                            type="button"
                            onClick={() => setPhotoModal(null)}
                            className="absolute top-2.5 right-2.5 rounded-full bg-black/65 p-1.5 text-white hover:bg-black/85"
                            aria-label="Tutup foto"
                        >
                            <X className="h-4 w-4" />
                        </button>
                        <img
                            src={photoModal}
                            alt="Foto bukti absen berstempel"
                            className="max-h-[88vh] w-auto object-contain"
                        />
                    </div>
                </div>
            )}
        </div>
    );
}

const REQUEST_TYPES = [
    { value: "excused", label: "Izin" },
    { value: "sick", label: "Sakit" },
    { value: "leave", label: "Cuti" },
    { value: "field", label: "Dinas Luar" },
] as const;

function RequestCard({ requests }: { requests: RequestView[] }) {
    const today = new Date().toLocaleDateString("en-CA", {
        timeZone: "Asia/Jakarta",
    });
    const form = useForm<{
        type: string;
        start_date: string;
        end_date: string;
        reason: string;
        attachment: File | null;
    }>({
        type: "excused",
        start_date: today,
        end_date: today,
        reason: "",
        attachment: null,
    });
    const statusText = {
        pending: "Menunggu",
        approved: "Disetujui",
        rejected: "Ditolak",
    } as const;
    const statusTone = {
        pending: "text-amber-700",
        approved: "text-emerald-700",
        rejected: "text-rose-700",
    } as const;

    return (
        <SectionCard
            title="Pengajuan Izin, Sakit, Cuti, dan Dinas Luar"
            subtitle="Pengajuan langsung masuk ke Owner untuk disetujui. Sakit wajib melampirkan surat sakit. Hari yang disetujui tidak dihitung Alpha."
        >
            <div className="grid gap-6 lg:grid-cols-12">
                <form
                    className="space-y-3.5 lg:col-span-7"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post("/absensi/pengajuan", {
                            forceFormData: true,
                            preserveScroll: true,
                            onSuccess: () =>
                                form.reset("reason", "attachment"),
                        });
                    }}
                >
                    <div className="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                        <div>
                            <p className={label}>Jenis</p>
                            <div
                                className="flex flex-wrap gap-1.5"
                                role="radiogroup"
                                aria-label="Jenis pengajuan"
                            >
                                {REQUEST_TYPES.map((opt) => {
                                    const active = form.data.type === opt.value;
                                    return (
                                        <button
                                            key={opt.value}
                                            type="button"
                                            role="radio"
                                            aria-checked={active}
                                            onClick={() =>
                                                form.setData("type", opt.value)
                                            }
                                            className={`h-9 rounded-lg border px-3.5 text-[13px] font-medium whitespace-nowrap transition-colors ${
                                                active
                                                    ? "border-navy bg-navy text-white"
                                                    : "border-border-subtle bg-surface text-text-secondary hover:bg-surface-muted hover:text-text-primary"
                                            }`}
                                        >
                                            {opt.label}
                                        </button>
                                    );
                                })}
                            </div>
                        </div>

                        <div className="grid grid-cols-2 gap-2.5 sm:w-[290px]">
                            <div>
                                <label className={label} htmlFor="req-start">
                                    Mulai
                                </label>
                                <input
                                    id="req-start"
                                    type="date"
                                    className={field}
                                    value={form.data.start_date}
                                    onChange={(e) => {
                                        const val = e.target.value;
                                        form.setData((prev) => ({
                                            ...prev,
                                            start_date: val,
                                            end_date:
                                                prev.end_date < val
                                                    ? val
                                                    : prev.end_date,
                                        }));
                                    }}
                                />
                            </div>
                            <div>
                                <label className={label} htmlFor="req-end">
                                    Sampai
                                </label>
                                <input
                                    id="req-end"
                                    type="date"
                                    className={field}
                                    value={form.data.end_date}
                                    min={form.data.start_date}
                                    onChange={(e) =>
                                        form.setData("end_date", e.target.value)
                                    }
                                />
                            </div>
                        </div>
                    </div>

                    <div>
                        <div className="flex items-center justify-between">
                            <label className={label} htmlFor="req-reason">
                                Alasan
                            </label>
                            <span className="text-[11.5px] text-text-muted tabular-nums">
                                {form.data.reason.trim().length < 5
                                    ? `Minimal 5 huruf (${form.data.reason.trim().length}/5)`
                                    : `${form.data.reason.length}/1000`}
                            </span>
                        </div>
                        <textarea
                            id="req-reason"
                            className={`${field} h-20 py-2`}
                            maxLength={1000}
                            placeholder={
                                form.data.type === "sick"
                                    ? "Contoh: Demam dan perlu istirahat sesuai saran dokter"
                                    : form.data.type === "field"
                                      ? "Contoh: Kunjungan gudang atau acara luar kantor"
                                      : "Tulis alasan pengajuan secara singkat dan jelas"
                            }
                            value={form.data.reason}
                            onChange={(e) =>
                                form.setData("reason", e.target.value)
                            }
                        />
                        {form.errors.reason && (
                            <p className="mt-1 text-[12px] text-danger">
                                {form.errors.reason}
                            </p>
                        )}
                    </div>

                    <div className="flex flex-wrap items-center justify-between gap-2.5 pt-0.5">
                        <div className="flex flex-wrap items-center gap-2">
                            <label className={`${btn.secondary} cursor-pointer`}>
                                <Paperclip className="h-4 w-4" />
                                {form.data.attachment
                                    ? form.data.attachment.name.slice(0, 22)
                                    : form.data.type === "sick"
                                      ? "Pilih file surat sakit"
                                      : "Lampiran, boleh kosong"}
                                <input
                                    type="file"
                                    accept="image/*,application/pdf"
                                    className="sr-only"
                                    onChange={(e) =>
                                        form.setData(
                                            "attachment",
                                            e.target.files?.[0] ?? null,
                                        )
                                    }
                                />
                            </label>
                            {form.data.type === "sick" &&
                                !form.data.attachment && (
                                    <label
                                        className={`${btn.secondary} cursor-pointer`}
                                    >
                                        <Camera className="h-4 w-4" />
                                        Foto surat sakit
                                        <input
                                            type="file"
                                            accept="image/*"
                                            capture="environment"
                                            className="sr-only"
                                            onChange={(e) =>
                                                form.setData(
                                                    "attachment",
                                                    e.target.files?.[0] ??
                                                        null,
                                                )
                                            }
                                        />
                                    </label>
                                )}
                            {form.data.attachment && (
                                <button
                                    type="button"
                                    onClick={() =>
                                        form.setData("attachment", null)
                                    }
                                    className="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-border-subtle text-text-muted hover:bg-surface-muted hover:text-danger"
                                    aria-label="Hapus lampiran"
                                >
                                    <X className="h-3.5 w-3.5" />
                                </button>
                            )}
                        </div>
                        {(form.errors.attachment ||
                            (form.data.type === "sick" &&
                                !form.data.attachment)) && (
                            <p
                                className={`w-full text-[12px] ${form.errors.attachment ? "text-danger" : "text-rose-700"}`}
                            >
                                {form.errors.attachment ??
                                    "Surat sakit dari dokter atau klinik wajib dilampirkan, berupa foto atau PDF."}
                            </p>
                        )}
                        <button
                            type="submit"
                            className={btn.primary}
                            disabled={
                                form.processing ||
                                form.data.reason.trim().length < 5 ||
                                (form.data.type === "sick" &&
                                    !form.data.attachment)
                            }
                        >
                            <Send className="h-4 w-4" /> Kirim pengajuan
                        </button>
                    </div>
                </form>

                {/* Status Pengajuan: bersih dengan pembatas garis tipis, tanpa kotak berlapis */}
                <div className="border-t border-border-subtle pt-4 lg:col-span-5 lg:border-t-0 lg:border-l lg:pt-0 lg:pl-6">
                    <div className="mb-2.5 flex items-center justify-between gap-2">
                        <p className="text-[13px] font-semibold text-text-primary">
                            Riwayat Pengajuan
                        </p>
                        <span className="text-[12px] text-text-muted tabular-nums">
                            {requests.length} pengajuan
                        </span>
                    </div>

                    {requests.length === 0 ? (
                        <p className="py-2 text-[13px] leading-relaxed text-text-muted">
                            Belum ada pengajuan. Status persetujuan dari Owner
                            akan tampil di sini.
                        </p>
                    ) : (
                        <ul className="max-h-[250px] divide-y divide-border-subtle overflow-y-auto pr-1">
                            {requests.map((r) => (
                                <li
                                    key={r.id}
                                    className="flex items-start justify-between gap-3 py-2.5 first:pt-0 last:pb-0"
                                >
                                    <div className="min-w-0 flex-1">
                                        <p className="truncate text-[13px] font-medium text-text-primary">
                                            {r.type_label} · {r.range_label}
                                        </p>
                                        <p className="mt-0.5 line-clamp-2 text-[12px] text-text-muted">
                                            {r.reason}
                                        </p>
                                        {r.decision_note && (
                                            <p className="mt-0.5 text-[11.5px] text-text-secondary">
                                                Catatan {r.decider}:{" "}
                                                {r.decision_note}
                                            </p>
                                        )}
                                    </div>
                                    <span
                                        className={`shrink-0 text-[12px] font-semibold ${statusTone[r.status]}`}
                                    >
                                        {statusText[r.status]}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            </div>
        </SectionCard>
    );
}
