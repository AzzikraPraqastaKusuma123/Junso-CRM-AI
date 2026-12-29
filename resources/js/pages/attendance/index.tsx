import { Head, router } from "@inertiajs/react";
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

export default function AttendanceIndex(props: PageProps) {
    const { tab, tabs } = props;

    return (
        <>
            <Head title="Absensi" />
            <div className="space-y-5">
                {tab === "saya" && props.me ? (
                    <header className="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-2">
                        <h1 className="text-[26px] leading-tight font-semibold tracking-[-0.02em] text-text-primary">
                            Absensi
                        </h1>
                        <div className="flex flex-wrap items-center gap-3">
                            <p className="text-[14px] font-medium text-text-secondary">
                                {props.me.today_label}
                            </p>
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
                    </header>
                ) : (
                    <PageHeader
                        context="Kehadiran"
                        title="Absensi"
                        description="Presensi berbasis jam server WIB, zona GPS kantor, dan verifikasi foto AI."
                        actions={
                            tabs.length > 1 ? (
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
                            ) : undefined
                        }
                    />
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
