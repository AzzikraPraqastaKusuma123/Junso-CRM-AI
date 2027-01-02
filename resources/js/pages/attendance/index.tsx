import { Head, router } from "@inertiajs/react";
import { useEffect, useRef } from "react";
import { ControlPanel } from "@/components/attendance/control-panel";
import { MyPanel } from "@/components/attendance/my-panel";
import { TeamPanel } from "@/components/attendance/team-panel";
import type { PageProps } from "@/components/attendance/types";
import { PageHeader, Tabs } from "@/components/ui";

const TAB_LABELS = {
    saya: "Absen Saya",
    tim: "Absensi Tim",
    kontrol: "Kontrol Absensi",
} as const;

/** Data absen di layar dianggap basi setelah 1 menit tidak dibuka. */
const STALE_MS = 60_000;

export default function AttendanceIndex(props: PageProps) {
    const { tab, tabs } = props;

    // Saat aplikasi HP atau tab browser dibuka lagi, baca ulang absen dari server
    // supaya yang tampil selalu data terbaru milik akun yang sedang masuk.
    const loadedAt = useRef(0);
    useEffect(() => {
        loadedAt.current = Date.now();
    }, [props.serverNow]);
    useEffect(() => {
        const only =
            tab === "saya"
                ? ["me", "serverNow"]
                : tab === "tim"
                  ? ["team", "serverNow"]
                  : null;
        if (!only) return;
        const refresh = () => {
            if (document.visibilityState !== "visible") return;
            if (Date.now() - loadedAt.current < STALE_MS) return;
            loadedAt.current = Date.now();
            router.reload({ only });
        };
        const onShow = (e: PageTransitionEvent) => {
            if (e.persisted) {
                loadedAt.current = 0;
                refresh();
            }
        };
        document.addEventListener("visibilitychange", refresh);
        window.addEventListener("pageshow", onShow);
        return () => {
            document.removeEventListener("visibilitychange", refresh);
            window.removeEventListener("pageshow", onShow);
        };
    }, [tab]);

    return (
        <>
            <Head title="Absensi" />
            <div className="space-y-5">
                {tab === "saya" && props.me ? (
                    <header className="space-y-2">
                        <div className="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1">
                            <h1 className="text-[18px] leading-tight font-semibold tracking-[-0.02em] text-text-primary sm:text-[21px]">
                                Absensi
                            </h1>
                            <p className="text-[13.5px] font-medium text-text-secondary sm:text-[14px]">
                                {props.me.today_label}
                            </p>
                        </div>
                        {tabs.length > 1 && (
                            <Tabs
                                label="Bagian absensi"
                                tabs={tabs.map((key) => ({
                                    key,
                                    label: TAB_LABELS[key],
                                }))}
                                value={tab}
                                onChange={(next) =>
                                    router.get(
                                        "/absensi",
                                        { tab: next },
                                        { preserveScroll: false },
                                    )
                                }
                            />
                        )}
                    </header>
                ) : (
                    <div className="space-y-2">
                        <PageHeader
                            context="Kehadiran"
                            title="Absensi"
                            description="Presensi berbasis jam server WIB, zona GPS kantor, dan verifikasi foto AI."
                        />
                        {tabs.length > 1 && (
                            <Tabs
                                label="Bagian absensi"
                                tabs={tabs.map((key) => ({
                                    key,
                                    label: TAB_LABELS[key],
                                }))}
                                value={tab}
                                onChange={(next) =>
                                    router.get(
                                        "/absensi",
                                        { tab: next },
                                        { preserveScroll: false },
                                    )
                                }
                            />
                        )}
                    </div>
                )}

                {tab === "saya" && props.me && (
                    <MyPanel
                        me={props.me}
                        rules={props.rules}
                        serverNow={props.serverNow}
                        month={props.month}
                    />
                )}
                {tab === "saya" && !props.me && (
                    <p className="rounded-[10px] border border-border-subtle bg-surface px-4 py-5 text-[13.5px] text-text-secondary">
                        Akun ini tidak termasuk daftar wajib absen. Hubungi
                        Administrator bila seharusnya ikut absen.
                    </p>
                )}
                {tab === "tim" && props.team && (
                    <TeamPanel team={props.team} month={props.month} />
                )}
                {tab === "kontrol" && props.control && (
                    <ControlPanel control={props.control} />
                )}
            </div>
        </>
    );
}
