import { Link, router, useForm, usePage } from "@inertiajs/react";
import {
    AlertCircle,
    Camera,
    CheckCircle2,
    Clock,
    LoaderCircle,
    LocateFixed,
    LogIn,
    LogOut,
    MapPinOff,
    Paperclip,
    Radio,
    Send,
    X,
} from "lucide-react";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { minutesLabel } from "@/components/attendance/badges";
import {
    CameraCapture,
    type CameraStampConfig,
} from "@/components/attendance/camera-capture";
import {
    GpsPrompt,
    issueFromError,
    useGpsGuard,
    type GpsIssue,
} from "@/components/attendance/gps-prompt";
import { MonthCalendarCard } from "@/components/attendance/month-calendar-card";
import {
    OfficeCard,
    altHint,
    altSign,
    markerLabel,
} from "@/components/attendance/office-card";
import { PetCard } from "@/components/attendance/pet-card";
import { useModalBehavior } from "@/hooks/use-modal-behavior";
import { PetFaceIcon } from "@/components/attendance/pet-face-icon";
import { CheckoutFixCard } from "@/components/attendance/security-cards";
import { MyStoryCard } from "@/components/attendance/story-panel";
import type { MeData, RequestView, Rules } from "@/components/attendance/types";
import { field, label } from "@/components/agents/agent-shell";
import { RolePersonAvatar } from "@/components/owner-note-widgets";
import { SectionCard, Segmented, btn } from "@/components/ui";
import {
    GeoError,
    distanceMeters,
    formatDistance,
    readLocation,
    type GeoFix,
} from "@/lib/attendance-geo";
import { refreshAttendanceStatus } from "@/lib/attendance-live";
import { attendanceDeviceId, fetchChallenge } from "@/lib/attendance-security";
import { csrfHeaders } from "@/lib/instant-chat";
import { safeLocalGet, safeLocalRemove, safeLocalSet } from "@/lib/safe-storage";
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

function wibParts(date: Date): { h: number; m: number; s: number } {
    const parts = new Intl.DateTimeFormat("en-GB", {
        timeZone: "Asia/Jakarta",
        hour: "2-digit",
        minute: "2-digit",
        second: "2-digit",
        hour12: false,
    }).formatToParts(date);
    return {
        h: Number(parts.find((p) => p.type === "hour")?.value ?? 0),
        m: Number(parts.find((p) => p.type === "minute")?.value ?? 0),
        s: Number(parts.find((p) => p.type === "second")?.value ?? 0),
    };
}

function parseHmSeconds(hmStr: string | null | undefined): number | null {
    if (!hmStr) return null;
    const clean = hmStr.replace(".", ":");
    const [h, m] = clean.split(":").map((n) => Number(n));
    if (!Number.isFinite(h) || !Number.isFinite(m)) return null;
    return h * 3600 + m * 60;
}

function dotHm(hmStr: string | null | undefined): string {
    if (!hmStr) return "—";
    return hmStr.replace(":", ".").slice(0, 5);
}

function durationText(totalMinutes: number): string {
    const mins = Math.max(1, Math.round(totalMinutes));
    const h = Math.floor(mins / 60);
    const m = mins % 60;
    if (h === 0) return `${m} menit`;
    return m === 0 ? `${h} jam` : `${h} jam ${m} menit`;
}

/** Garis waktu kerja tipis di dalam panel status navy. */
function WorkTimeline({
    startHm,
    endHm,
    nowSec,
    checkInHm,
    checkOutHm,
    isLate,
}: {
    startHm: string;
    endHm: string;
    nowSec: number;
    checkInHm: string | null;
    checkOutHm: string | null;
    isLate: boolean;
}) {
    const startSec = parseHmSeconds(startHm) ?? 9 * 3600;
    const endSec = Math.max(startSec + 3600, parseHmSeconds(endHm) ?? 17 * 3600);
    const checkInSec = parseHmSeconds(checkInHm);
    const checkOutSec = parseHmSeconds(checkOutHm);

    // Posisikan jam masuk di 8% dan jam pulang di 92% supaya datang lebih awal dan lembur tetap terbaca.
    const toPct = (sec: number): number => {
        const ratio = (sec - startSec) / (endSec - startSec);
        return Math.max(2, Math.min(98, 8 + ratio * 84));
    };

    const startPct = 8;
    const endPct = 92;
    const nowPct = toPct(nowSec);
    const inPct = checkInSec !== null ? toPct(checkInSec) : null;
    const outPct = checkOutSec !== null ? toPct(checkOutSec) : null;

    const fillFrom = inPct ?? startPct;
    const fillTo = outPct ?? Math.max(fillFrom, nowPct);
    const showFill = checkInSec !== null || (nowSec > startSec && !checkOutSec);

    const nowHm = `${String(Math.floor(nowSec / 3600)).padStart(2, "0")}.${String(
        Math.floor((nowSec % 3600) / 60),
    ).padStart(2, "0")}`;

    const ariaParts = [
        `Garis waktu kerja ${dotHm(startHm)} sampai ${dotHm(endHm)}.`,
        `Waktu sekarang ${nowHm}.`,
        checkInHm ? `Absen masuk pukul ${dotHm(checkInHm)}.` : "Belum absen masuk.",
        checkOutHm ? `Absen pulang pukul ${dotHm(checkOutHm)}.` : "",
    ].filter(Boolean);

    return (
        <div
            className="pt-1"
            role="img"
            aria-label={ariaParts.join(" ")}
        >
            <div className="relative h-6">
                {/* Rel dasar */}
                <div className="absolute inset-x-0 top-1/2 h-[3px] -translate-y-1/2 rounded-full bg-white/20" />

                {/* Rentang progres kerja atau keterlambatan */}
                {showFill && fillTo > fillFrom && (
                    <div
                        className={`absolute top-1/2 h-[3px] -translate-y-1/2 rounded-full ${
                            isLate && !checkInSec
                                ? "bg-on-navy-alert/80"
                                : "bg-white/75"
                        }`}
                        style={{
                            left: `${fillFrom}%`,
                            width: `${Math.max(1, fillTo - fillFrom)}%`,
                        }}
                    />
                )}

                {/* Tanda jam masuk */}
                <span
                    className="absolute top-1/2 h-3 w-[2px] -translate-x-1/2 -translate-y-1/2 bg-white/55"
                    style={{ left: `${startPct}%` }}
                />

                {/* Tanda jam pulang */}
                <span
                    className="absolute top-1/2 h-3 w-[2px] -translate-x-1/2 -translate-y-1/2 bg-white/55"
                    style={{ left: `${endPct}%` }}
                />

                {/* Titik absen masuk */}
                {inPct !== null && (
                    <span
                        title={`Masuk ${dotHm(checkInHm)}`}
                        className="absolute top-1/2 h-3 w-3 -translate-x-1/2 -translate-y-1/2 rounded-full border-2 border-navy bg-white"
                        style={{ left: `${inPct}%` }}
                    />
                )}

                {/* Titik absen pulang */}
                {outPct !== null && (
                    <span
                        title={`Pulang ${dotHm(checkOutHm)}`}
                        className="absolute top-1/2 h-3 w-3 -translate-x-1/2 -translate-y-1/2 rounded-full border-2 border-navy bg-white"
                        style={{ left: `${outPct}%` }}
                    />
                )}

                {/* Titik waktu sekarang */}
                {!checkOutSec && (
                    <span
                        title={`Sekarang ${nowHm}`}
                        className={`absolute top-1/2 h-3.5 w-3.5 -translate-x-1/2 -translate-y-1/2 rounded-full border-2 ${
                            isLate && !checkInSec
                                ? "border-on-navy-alert bg-navy"
                                : "border-white bg-navy"
                        }`}
                        style={{ left: `${nowPct}%` }}
                    />
                )}
            </div>

            <div className="relative mt-0.5 h-4 text-[13px] text-white/70 tabular-nums">
                <span
                    className="absolute -translate-x-1/2"
                    style={{ left: `${startPct}%` }}
                >
                    {dotHm(startHm)}
                </span>
                <span
                    className="absolute -translate-x-1/2"
                    style={{ left: `${endPct}%` }}
                >
                    {dotHm(endHm)}
                </span>
            </div>
        </div>
    );
}

export function MyPanel({
    me,
    rules,
    serverNow,
    month,
}: {
    me: MeData;
    rules: Rules;
    serverNow: string;
    month: string;
}) {
    const { auth } = usePage<SharedProps>().props;
    const userName = auth.user?.name ?? "Karyawan";
    const now = useServerClock(serverNow);
    const [step, setStep] = useState<Step>({ kind: "idle" });
    const [photoModal, setPhotoModal] = useState<string | null>(null);
    const closePhotoModal = useCallback(() => setPhotoModal(null), []);
    useModalBehavior(photoModal !== null, closePhotoModal);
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
    const [challenge, setChallenge] = useState<string | null>(null);
    const today = me.today;
    const gps = useGpsGuard(!today?.check_out);
    const primaryLoc = rules.locations[0];
    const textMode = !!primaryLoc?.text;

    const handleOfficeFix = useCallback((fix: GeoFix) => {
        setPreviewFix(fix);
    }, []);

    const nowTimeParts = wibParts(now);
    const nowSec =
        nowTimeParts.h * 3600 + nowTimeParts.m * 60 + nowTimeParts.s;
    const clockDisplay = `${String(nowTimeParts.h).padStart(2, "0")}.${String(nowTimeParts.m).padStart(2, "0")}`;

    const todayIso = useMemo(
        () =>
            new Intl.DateTimeFormat("en-CA", {
                timeZone: "Asia/Jakarta",
            }).format(now),
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [serverNow],
    );

    const startSec = parseHmSeconds(me.schedule.start) ?? 9 * 3600;
    const endSec = parseHmSeconds(me.schedule.end) ?? 17 * 3600;
    const deadlineSec = startSec + me.schedule.grace * 60;
    const isPastDeadline = nowSec > deadlineSec;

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

    const startCheckIn = () => {
        setNotice(null);
        setChallenge(null);
        void fetchChallenge().then(setChallenge);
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
        // Akun yang sedang tampil, supaya server menolak bila sesi HP ini sudah milik akun lain.
        if (auth.user?.id) body.append("as_user", String(auth.user.id));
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
            const device = attendanceDeviceId();
            if (device) body.append("device", device);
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
            if (!res.ok && data.reason === "akun_berganti") {
                setNotice({
                    tone: "bad",
                    text: data.message ?? "Akun di HP ini sudah berganti.",
                });
                setStep({ kind: "idle" });
                window.setTimeout(() => window.location.reload(), 2500);
                return;
            }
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
            try {
                navigator.vibrate?.(25);
            } catch {
                // Abaikan bila perangkat tidak mendukung getar.
            }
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

    const activeFix = previewFix ?? (geo?.kind === "ok" ? geo.fix : null);
    const liveNear = activeFix ? nearest(activeFix) : null;
    const isOutsideZone =
        liveNear !== null &&
        activeFix !== null &&
        liveNear.distance > liveNear.radius + activeFix.accuracy;

    const gpsBlocked =
        rules.require_gps &&
        (canCheckIn || canCheckOut) &&
        (gps.issue === "off" || gps.issue === "denied" || gps.issue === "prompt");

    // Seluruh 10 kondisi tabel Panel Status.
    const statusView = (() => {
        if (today?.check_out) {
            return {
                text: `Selesai, pulang pukul ${dotHm(today.check_out)}`,
                tone: "ok" as const,
                action: null as null | "in" | "out" | "gps",
            };
        }
        if (me.leave) {
            const isFieldLeave = me.leave.toLowerCase() === "dinas luar";
            return {
                text: isFieldLeave
                    ? "Dinas luar"
                    : `${me.leave} disetujui Owner`,
                tone: "neutral" as const,
                action: null,
            };
        }
        if (gpsBlocked) {
            return {
                text: "Lokasi belum aktif",
                tone: "alert" as const,
                action: "gps" as const,
            };
        }
        if (today?.check_in) {
            if (today.mode === "field" || today.status === "field") {
                return {
                    text: "Dinas luar",
                    tone: "ok" as const,
                    action: canCheckOut ? ("out" as const) : null,
                };
            }
            if (today.status === "late") {
                return {
                    text: `Sudah masuk, terlambat ${durationText(today.late_minutes)}`,
                    tone: "alert" as const,
                    action: canCheckOut ? ("out" as const) : null,
                };
            }
            return {
                text: "Sudah masuk, tepat waktu",
                tone: "ok" as const,
                action: canCheckOut ? ("out" as const) : null,
            };
        }
        if (me.holiday || !me.workday) {
            return {
                text: "Hari libur",
                tone: "neutral" as const,
                action: canCheckIn ? ("in" as const) : null,
            };
        }
        if (isOutsideZone && liveNear && !isPastDeadline) {
            return {
                text: `${formatDistance(liveNear.distance)} dari kantor, di luar zona`,
                tone: "alert" as const,
                action: canCheckIn ? ("in" as const) : null,
            };
        }
        if (isPastDeadline) {
            const lateMins = Math.max(1, Math.floor((nowSec - deadlineSec) / 60));
            return {
                text: `Terlambat ${durationText(lateMins)}`,
                tone: "alert" as const,
                action: canCheckIn ? ("in" as const) : null,
            };
        }
        const remainMins = Math.max(1, Math.ceil((deadlineSec - nowSec) / 60));
        return {
            text: `Belum absen, masih ada ${remainMins} menit`,
            tone: "neutral" as const,
            action: canCheckIn ? ("in" as const) : null,
        };
    })();

    // Nilai 4 info ringkas di bawah garis waktu kerja.
    const remainingWorkText = (() => {
        if (today?.check_out) {
            return today.work_minutes !== null
                ? minutesLabel(today.work_minutes)
                : "Selesai";
        }
        if (me.leave || me.holiday || !me.workday) return "—";
        const diffSec = endSec - nowSec;
        if (diffSec <= 0) return "Lewat jam pulang";
        return durationText(Math.ceil(diffSec / 60));
    })();

    const locationStatusText = (() => {
        if (gpsBlocked) return "Belum aktif";
        if (liveNear && activeFix) {
            const inside = liveNear.distance <= liveNear.radius;
            return `${formatDistance(liveNear.distance)}, ${inside ? "dalam zona" : "di luar zona"}`;
        }
        if (today?.distance !== null && today?.distance !== undefined) {
            return `${formatDistance(today.distance)} dari kantor`;
        }
        return primaryLoc?.name ?? "Belum diatur";
    })();

    const toneClass = {
        good: "border-emerald-200 bg-emerald-50 text-emerald-900",
        bad: "border-danger/30 bg-rose-50 text-danger",
        warn: "border-amber-200 bg-amber-50 text-amber-900",
    };

    const activeCameraStamp: CameraStampConfig | undefined = (() => {
        if (step.kind !== "camera") return undefined;
        const fixForStamp =
            step.fix ?? (geo?.kind === "ok" ? geo.fix : previewFix);
        const targetLoc =
            (fixForStamp ? nearest(fixForStamp)?.loc : null) ??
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
            userPoint: fixForStamp
                ? {
                      lat: fixForStamp.lat,
                      lng: fixForStamp.lng,
                      accuracy: fixForStamp.accuracy,
                  }
                : null,
            geoStatusText:
                geo?.kind === "error" && !fixForStamp
                    ? geo.text
                    : geo?.kind === "reading" && !fixForStamp
                      ? "Membaca koordinat GPS..."
                      : null,
        };
    })();

    const showCameraHint =
        statusView.action === "in" ||
        (statusView.action === "out" && rules.checkout_photo);

    return (
        <div className="space-y-5 pb-20 sm:pb-16">
            <GpsPrompt guard={gps} />

            {/* 1. PANEL STATUS (satu-satunya elemen kuat berlatar navy polos) */}
            <div className="space-y-2.5">
                <section
                    aria-label="Status absensi hari ini"
                    className="rounded-[10px] bg-navy p-4 text-white lg:p-6"
                >
                    <div className="flex flex-col gap-5 lg:flex-row lg:items-center lg:justify-between">
                        {/* Identitas + status + jam besar */}
                        <div className="min-w-0 flex-1 space-y-4">
                            <div className="flex items-center gap-3">
                                <Link
                                    href="/account/security"
                                    title="Buka Profil Akun dan ubah avatar"
                                    aria-label="Buka Profil Akun dan ubah avatar"
                                    className="relative inline-flex shrink-0 rounded-full transition-opacity hover:opacity-90 focus-visible:outline-2 focus-visible:outline-white"
                                >
                                    <RolePersonAvatar
                                        variant={
                                            auth.user?.role === "owner"
                                                ? "owner"
                                                : auth.user?.role ===
                                                    "administrator"
                                                  ? "admin"
                                                  : "karyawan"
                                        }
                                        avatarUrl={auth.user?.avatar_url}
                                        preset={auth.user?.avatar_preset}
                                        size="md"
                                        title={userName}
                                    />
                                    {me.pet?.hatched && (
                                        <PetFaceIcon
                                            species={me.pet.species}
                                            accessory={me.pet.accessory}
                                            size={20}
                                            title={`${me.pet.pet_name} (${me.pet.species_label})`}
                                            className="absolute -right-1 -bottom-1 ring-2 ring-navy"
                                        />
                                    )}
                                </Link>
                                <div className="min-w-0">
                                    <p className="truncate text-[14px] font-medium text-white/80">
                                        {userName}
                                    </p>
                                    <p
                                        className={`mt-0.5 flex items-center gap-1.5 text-[16px] font-semibold ${
                                            statusView.tone === "alert"
                                                ? "text-on-navy-alert"
                                                : "text-white"
                                        }`}
                                    >
                                        {statusView.tone === "alert" ? (
                                            <AlertCircle
                                                className="h-4 w-4 shrink-0"
                                                aria-hidden
                                            />
                                        ) : statusView.tone === "ok" ? (
                                            <CheckCircle2
                                                className="h-4 w-4 shrink-0 text-emerald-300"
                                                aria-hidden
                                            />
                                        ) : (
                                            <Clock
                                                className="h-4 w-4 shrink-0 text-white/75"
                                                aria-hidden
                                            />
                                        )}
                                        <span>{statusView.text}</span>
                                    </p>
                                </div>
                            </div>

                            <div className="flex items-baseline gap-2.5">
                                <p className="text-[44px] leading-none font-semibold tracking-[-0.03em] text-white tabular-nums lg:text-[56px]">
                                    {clockDisplay}
                                </p>
                                <span className="text-[14px] font-medium text-white/75">
                                    WIB
                                </span>
                            </div>
                        </div>

                        {/* Tombol aksi tunggal berlatar putih */}
                        {statusView.action !== null && (
                            <div className="flex w-full shrink-0 flex-col gap-2 lg:w-[250px]">
                                {statusView.action === "gps" && (
                                    <button
                                        type="button"
                                        onClick={() =>
                                            gps.show(
                                                (gps.issue ?? "off") as GpsIssue,
                                            )
                                        }
                                        className="inline-flex min-h-[48px] w-full cursor-pointer items-center justify-center gap-2 rounded-lg bg-surface px-4 text-[16px] font-semibold text-navy transition-colors hover:bg-surface-muted"
                                    >
                                        <LocateFixed className="h-4 w-4" />
                                        Aktifkan lokasi
                                    </button>
                                )}

                                {statusView.action === "in" && (
                                    <button
                                        type="button"
                                        disabled={busy}
                                        onClick={() => void startCheckIn()}
                                        className="inline-flex min-h-[48px] w-full cursor-pointer items-center justify-center gap-2 rounded-lg bg-surface px-4 text-[16px] font-semibold text-navy transition-colors hover:bg-surface-muted disabled:pointer-events-none disabled:opacity-60"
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

                                {statusView.action === "out" && (
                                    <button
                                        type="button"
                                        disabled={busy}
                                        onClick={() => void startCheckOut()}
                                        className="inline-flex min-h-[48px] w-full cursor-pointer items-center justify-center gap-2 rounded-lg bg-surface px-4 text-[16px] font-semibold text-navy transition-colors hover:bg-surface-muted disabled:pointer-events-none disabled:opacity-60"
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

                                {showCameraHint && (
                                    <p className="text-center text-[13px] text-white/75 lg:text-left">
                                        Foto langsung dari kamera
                                    </p>
                                )}
                            </div>
                        )}
                    </div>

                    {/* Garis waktu kerja + 4 ringkasan datar */}
                    <div className="mt-5 space-y-4">
                        <WorkTimeline
                            startHm={me.schedule.start}
                            endHm={me.schedule.end}
                            nowSec={nowSec}
                            checkInHm={today?.check_in ?? null}
                            checkOutHm={today?.check_out ?? null}
                            isLate={
                                statusView.tone === "alert" && !gpsBlocked
                            }
                        />

                        <dl className="grid grid-cols-2 gap-x-4 gap-y-3 border-t border-white/15 pt-4 sm:grid-cols-4">
                            <div className="min-w-0">
                                <dt className="text-[13px] text-white/70">
                                    Masuk
                                </dt>
                                <dd className="mt-0.5 text-[14px] font-semibold text-white tabular-nums">
                                    {today?.check_in
                                        ? dotHm(today.check_in)
                                        : "Belum"}
                                </dd>
                            </div>
                            <div className="min-w-0">
                                <dt className="text-[13px] text-white/70">
                                    Pulang
                                </dt>
                                <dd className="mt-0.5 text-[14px] font-semibold text-white tabular-nums">
                                    {today?.check_out
                                        ? dotHm(today.check_out)
                                        : "Belum"}
                                </dd>
                            </div>
                            <div className="min-w-0">
                                <dt className="text-[13px] text-white/70">
                                    {today?.check_out
                                        ? "Jam kerja"
                                        : "Sisa jam kerja"}
                                </dt>
                                <dd className="mt-0.5 text-[14px] font-semibold text-white tabular-nums">
                                    {remainingWorkText}
                                </dd>
                            </div>
                            <div className="min-w-0">
                                <dt className="text-[13px] text-white/70">
                                    Lokasi
                                </dt>
                                <dd className="mt-0.5 break-words text-[14px] leading-snug font-semibold text-white tabular-nums">
                                    {locationStatusText}
                                </dd>
                            </div>
                        </dl>
                    </div>
                </section>

                {/* Pemberitahuan privasi berbagi lokasi ke Owner (1 baris tepat di bawah panel) */}
                {me.live && (
                    <p className="flex items-center gap-2 px-1 text-[13px] text-text-secondary">
                        <Radio
                            className="h-3.5 w-3.5 shrink-0 text-success"
                            aria-hidden
                        />
                        <span>
                            Lokasi kerja Anda sedang dibagikan ke Owner sampai
                            Anda absen pulang, lalu berhenti otomatis.
                        </span>
                    </p>
                )}

                {me.holiday && (
                    <p className="px-1 text-[13px] text-text-secondary">
                        Keterangan hari libur: {me.holiday}. Absen tetap bisa
                        dipakai bila Anda masuk.
                    </p>
                )}

                {me.warnings.length > 0 && (
                    <p className="px-1 text-[13px] text-danger">
                        Peringatan keterlambatan bulan ini: terlambat ke-
                        {me.warnings[0].count} dari batas{" "}
                        {me.warnings[0].threshold} kali (total{" "}
                        {me.warnings[0].total_minutes} menit).
                    </p>
                )}
            </div>

            {/* Pesan operasional: lokasi belum diatur / umpan balik absen / luar zona */}
            {canCheckIn &&
                rules.require_gps &&
                rules.locations.length === 0 && (
                    <p className="rounded-[10px] border border-amber-200 bg-amber-50 px-4 py-3 text-[13px] text-amber-900">
                        Lokasi kantor belum diatur Administrator, jadi lokasi
                        dan kamera absen belum bisa dipakai. Minta Administrator
                        mengisi lokasi kantor di tab Kontrol.
                    </p>
                )}

            {notice && (
                <p
                    role="status"
                    className={`rounded-[10px] border px-4 py-3 text-[13px] leading-relaxed ${toneClass[notice.tone]}`}
                >
                    {notice.text}
                </p>
            )}

            {step.kind === "outside" && (
                <div className="space-y-3 rounded-[10px] border border-danger/30 bg-surface p-4 lg:p-6">
                    <p className="flex items-start gap-2 text-[14px] leading-relaxed text-danger">
                        <MapPinOff className="mt-0.5 h-4 w-4 shrink-0" />
                        <span>
                            Anda berada {step.distance.toLocaleString("id-ID")}{" "}
                            m dari {step.office}, batas zona {step.radius} m.
                            Absen dari dalam zona kantor.
                        </span>
                    </p>
                    {rules.allow_field_mode ? (
                        <div className="space-y-3">
                            <p className="text-[14px] font-medium text-text-primary">
                                Sedang Dinas Luar atau WFH?
                            </p>
                            <Segmented
                                label="Mode luar kantor"
                                value={fieldMode}
                                onChange={(next) => setFieldMode(next)}
                                options={[
                                    { key: "field", label: "Dinas Luar" },
                                    { key: "wfh", label: "WFH" },
                                ]}
                            />
                            <textarea
                                className={`${field} h-20 py-2`}
                                placeholder="Tulis alasan, misalnya ambil stok di gudang Bekasi"
                                value={fieldReason}
                                maxLength={300}
                                onChange={(e) => setFieldReason(e.target.value)}
                            />
                            <div className="flex flex-wrap items-center gap-2">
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
                                {fieldReason.trim().length < 5 && (
                                    <span className="text-[13px] text-text-muted">
                                        Tulis alasan minimal 5 huruf
                                    </span>
                                )}
                            </div>
                            <p className="text-[13px] text-text-muted">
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

            {/* 2. BARIS LOKASI (7/12 kiri) DAN STORY HARI INI (5/12 kanan) — di HP: Story dulu, lalu Lokasi */}
            <div className="grid gap-5 lg:grid-cols-12 lg:items-stretch">
                <div
                    className={`order-1 min-w-0 lg:order-2 ${rules.locations.length > 0 ? "lg:col-span-5" : "lg:col-span-12"}`}
                >
                    <MyStoryCard
                        key={`${today?.check_in ?? "-"}-${today?.check_out ?? "-"}`}
                        today={today}
                        scheduleStart={me.schedule.start}
                        scheduleEnd={me.schedule.end}
                        leave={me.leave}
                        workday={me.workday}
                        onPhoto={(src) => setPhotoModal(src)}
                    />
                </div>

                {rules.locations.length > 0 && (
                    <div className="order-2 min-w-0 lg:order-1 lg:col-span-7">
                        <OfficeCard
                            rules={rules}
                            today={today}
                            todayPoint={today?.point ?? null}
                            todayAccuracy={today?.accuracy ?? null}
                            liveFix={geo?.kind === "ok" ? geo.fix : null}
                            onLocationRead={handleOfficeFix}
                            onPhoto={(src) => setPhotoModal(src)}
                        />
                    </div>
                )}
            </div>

            {/* 3. BARIS BULAN INI (7/12 kiri) DAN TEMAN KERJA (5/12 kanan) — di HP: Teman Kerja dulu, lalu Bulan ini */}
            <div className="grid gap-5 lg:grid-cols-12 lg:items-stretch">
                {me.pet && (
                    <div className="order-1 min-w-0 lg:order-2 lg:col-span-5">
                        <PetCard
                            pet={me.pet}
                            leaderboard={me.leaderboard}
                            className="h-full"
                        />
                    </div>
                )}

                <div
                    className={`order-2 min-w-0 lg:order-1 ${me.pet ? "lg:col-span-7" : "lg:col-span-12"}`}
                >
                    <MonthCalendarCard
                        month={month}
                        stats={me.stats}
                        history={me.history}
                        todayDate={todayIso}
                        excelExport={me.excel_export}
                        onPhoto={(src) => setPhotoModal(src)}
                    />
                </div>
            </div>

            {/* 4. PENGAJUAN: form kiri, riwayat pengajuan kanan */}
            <CheckoutFixCard items={me.checkout_fixes ?? []} />
            <RequestCard requests={me.requests} />

            {/* Modal Kamera Live (tanpa galeri) */}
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
                        (step.mode === "office"
                            ? (step.location?.text ?? rules.locations[0]?.text)
                                ? `Selfie dengan wajah Anda terlihat jelas, dan ${markerLabel(step.location ?? rules.locations[0])} terbaca di belakang Anda${altHint(step.location ?? rules.locations[0])}.`
                                : `Pastikan wajah Anda dan ${markerLabel(step.location ?? rules.locations[0])} terlihat jelas.`
                            : "Foto langsung wajah Anda dengan latar lokasi saat ini.") +
                        (step.action === "in" &&
                        step.mode === "office" &&
                        challenge
                            ? ` WAJIB GERAKAN: ${challenge}.`
                            : "")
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

            {/* Modal perbesar foto bukti absen */}
            {photoModal && (
                <div
                    className="fixed inset-0 z-[95] flex items-center justify-center bg-black/80 p-4"
                    role="dialog"
                    aria-modal="true"
                    aria-label="Foto bukti absen"
                    onClick={() => setPhotoModal(null)}
                >
                    <div
                        className="relative max-h-[90dvh] max-w-2xl overflow-hidden rounded-[10px] bg-black"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <button
                            type="button"
                            onClick={() => setPhotoModal(null)}
                            className="absolute top-2.5 right-2.5 inline-flex h-10 w-10 items-center justify-center rounded-full bg-black/65 text-white hover:bg-black/85 sm:h-8 sm:w-8"
                            aria-label="Tutup foto"
                        >
                            <X className="h-4 w-4" />
                        </button>
                        <img
                            src={photoModal}
                            alt="Foto bukti absen berstempel"
                            className="max-h-[88dvh] w-auto object-contain"
                        />
                    </div>
                </div>
            )}
        </div>
    );
}

const REQUEST_OPTIONS = [
    { key: "excused", label: "Izin" },
    { key: "sick", label: "Sakit" },
    { key: "leave", label: "Cuti" },
    { key: "field", label: "Dinas Luar" },
] as const;

type RequestTypeKey = (typeof REQUEST_OPTIONS)[number]["key"];

function RequestCard({ requests }: { requests: RequestView[] }) {
    const today = new Date().toLocaleDateString("en-CA", {
        timeZone: "Asia/Jakarta",
    });
    const draftKey = "junso_attendance_req_draft";
    const form = useForm<{
        type: RequestTypeKey;
        start_date: string;
        end_date: string;
        reason: string;
        attachment: File | null;
    }>({
        type: "excused",
        start_date: today,
        end_date: today,
        reason: safeLocalGet(draftKey) ?? "",
        attachment: null,
    });

    useEffect(() => {
        const text = form.data.reason;
        if (text.trim() === "") {
            safeLocalRemove(draftKey);
        } else {
            safeLocalSet(draftKey, text);
        }
    }, [form.data.reason]);

    const statusText = {
        pending: "Menunggu",
        approved: "Disetujui",
        rejected: "Ditolak",
    } as const;
    const statusTone = {
        pending: "text-amber-700",
        approved: "text-success",
        rejected: "text-danger",
    } as const;

    const isSick = form.data.type === "sick";
    const reasonTooShort = form.data.reason.trim().length < 5;
    const missingSickFile = isSick && !form.data.attachment;
    const submitDisabled = form.processing || reasonTooShort || missingSickFile;

    const disabledReason = (() => {
        if (form.processing) return "Mengirim pengajuan...";
        if (reasonTooShort && missingSickFile) {
            return "Isi alasan minimal 5 huruf dan lampirkan surat sakit";
        }
        if (missingSickFile) {
            return "Lampirkan surat sakit terlebih dahulu";
        }
        if (reasonTooShort) {
            return `Tulis alasan minimal 5 huruf (${form.data.reason.trim().length}/5)`;
        }
        return null;
    })();

    return (
        <SectionCard title="Pengajuan">
            <div className="grid gap-6 lg:grid-cols-12">
                <form
                    className="space-y-4 lg:col-span-7"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post("/absensi/pengajuan", {
                            forceFormData: true,
                            preserveScroll: true,
                            onSuccess: () => {
                                safeLocalRemove(draftKey);
                                form.reset("reason", "attachment");
                            },
                        });
                    }}
                >
                    <div className="space-y-3">
                        <div>
                            <p className={label}>Jenis</p>
                            <Segmented<RequestTypeKey>
                                label="Jenis pengajuan"
                                options={REQUEST_OPTIONS}
                                value={form.data.type}
                                onChange={(next) => form.setData("type", next)}
                                stretch
                            />
                        </div>

                        <div className="grid grid-cols-1 gap-3 min-[380px]:grid-cols-2">
                            <div className="min-w-0">
                                <label className={label} htmlFor="req-start">
                                    Mulai
                                </label>
                                <input
                                    id="req-start"
                                    type="date"
                                    className={`${field} min-w-0`}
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
                            <div className="min-w-0">
                                <label className={label} htmlFor="req-end">
                                    Sampai
                                </label>
                                <input
                                    id="req-end"
                                    type="date"
                                    className={`${field} min-w-0`}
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
                        <label className={label} htmlFor="req-reason">
                            Alasan
                        </label>
                        <textarea
                            id="req-reason"
                            className={`${field} h-20 py-2`}
                            maxLength={1000}
                            placeholder={
                                isSick
                                    ? "Contoh: Demam dan perlu istirahat sesuai saran dokter"
                                    : form.data.type === "field"
                                      ? "Contoh: Kunjungan gudang atau acara luar kantor"
                                      : "Tulis alasan pengajuan secara singkat"
                            }
                            value={form.data.reason}
                            onChange={(e) =>
                                form.setData("reason", e.target.value)
                            }
                        />
                        {form.errors.reason && (
                            <p className="mt-1 text-[13px] text-danger">
                                {form.errors.reason}
                            </p>
                        )}
                    </div>

                    <div className="space-y-2">
                        <p className={label}>
                            {isSick
                                ? "Lampirkan surat sakit (wajib)"
                                : "Lampiran"}
                        </p>
                        <div className="flex flex-wrap items-center gap-2">
                            <label className={`${btn.secondary} cursor-pointer`}>
                                <Paperclip className="h-4 w-4" />
                                {form.data.attachment
                                    ? form.data.attachment.name.slice(0, 24)
                                    : isSick
                                      ? "Lampirkan surat sakit (wajib)"
                                      : "Pilih file, boleh kosong"}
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
                            {isSick && !form.data.attachment && (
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
                                                e.target.files?.[0] ?? null,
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
                                    className="inline-flex h-9 w-9 items-center justify-center rounded-lg border border-border-subtle text-text-muted hover:bg-surface-muted hover:text-danger"
                                    aria-label="Hapus lampiran"
                                >
                                    <X className="h-4 w-4" />
                                </button>
                            )}
                        </div>
                        {form.errors.attachment && (
                            <p className="text-[13px] text-danger">
                                {form.errors.attachment}
                            </p>
                        )}
                    </div>

                    <div className="flex flex-wrap items-center gap-3 pt-1">
                        <button
                            type="submit"
                            className={btn.primary}
                            disabled={submitDisabled}
                        >
                            <Send className="h-4 w-4" />
                            Kirim
                        </button>
                        {disabledReason && (
                            <p className="text-[13px] text-text-muted">
                                {disabledReason}
                            </p>
                        )}
                    </div>
                </form>

                {/* Kanan: Riwayat pengajuan */}
                <div className="border-t border-border-subtle pt-4 lg:col-span-5 lg:border-t-0 lg:border-l lg:pt-0 lg:pl-6">
                    <div className="mb-3 flex items-baseline justify-between gap-2">
                        <p className="text-[14px] font-semibold text-text-primary">
                            Riwayat pengajuan
                        </p>
                        <span className="text-[13px] text-text-muted tabular-nums">
                            {requests.length} catatan
                        </span>
                    </div>

                    {requests.length === 0 ? (
                        <p className="text-[14px] leading-relaxed text-text-muted">
                            Belum ada pengajuan. Status persetujuan Owner tampil
                            di sini.
                        </p>
                    ) : (
                        <ul className="max-h-[280px] divide-y divide-border-subtle overflow-y-auto pr-1">
                            {requests.map((r) => (
                                <li
                                    key={r.id}
                                    className="flex items-start justify-between gap-3 py-3 first:pt-0 last:pb-0"
                                >
                                    <div className="min-w-0 flex-1 space-y-0.5">
                                        <p className="truncate text-[14px] font-medium text-text-primary">
                                            {r.type_label}, {r.range_label}
                                        </p>
                                        <p className="line-clamp-2 text-[13px] text-text-muted">
                                            {r.reason}
                                        </p>
                                        {r.decision_note && (
                                            <p className="text-[13px] text-text-secondary">
                                                Catatan {r.decider}:{" "}
                                                {r.decision_note}
                                            </p>
                                        )}
                                    </div>
                                    <span
                                        className={`shrink-0 text-[13px] font-semibold ${statusTone[r.status]}`}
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
