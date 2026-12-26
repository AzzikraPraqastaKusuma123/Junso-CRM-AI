import { router } from "@inertiajs/react";
import {
    AlertTriangle,
    CheckCircle2,
    ChevronDown,
    Circle,
    Send,
} from "lucide-react";
import { useState } from "react";
import { SectionCard, btn } from "@/components/ui";

export type WaSetupStep = {
    key: string;
    title: string;
    body: string;
    ok: boolean;
    warn: string | null;
};

export type WaSetup = {
    steps: WaSetupStep[];
    last_webhook: {
        at: string;
        result: string;
        provider: string | null;
        fields: string[];
    } | null;
};

const RESULT_LABEL: Record<string, string> = {
    received: "Pesan grup diterima dan dibaca dengan benar",
    duplicate: "Pesan grup diterima, kiriman ulang diabaikan",
    not_group: "Pesan masuk, tapi bukan dari grup",
    private_check: "Chat pribadi CEK diterima dan dijawab",
    disabled: "Pesan masuk, tapi bot sedang mati",
    secret_wrong: "Ditolak: kunci pengaman tidak cocok",
    secret_missing: "Ditolak: kunci pengaman belum disimpan di CRM",
    error: "Pesan masuk, tapi gagal dibaca",
};

function formatWib(iso: string): string {
    try {
        return (
            new Date(iso).toLocaleString("id-ID", {
                timeZone: "Asia/Jakarta",
                dateStyle: "medium",
                timeStyle: "short",
            }) + " WIB"
        );
    } catch {
        return iso;
    }
}

/**
 * Langkah menyambungkan bot grup komunitas setelah CRM diunggah ke hosting.
 * Setiap langkah berubah hijau sendiri saat syaratnya terpenuhi.
 */
export function WaGroupSetupCard({
    setup,
    groups,
    canConfigure,
}: {
    setup: WaSetup;
    groups: Array<{ id: number; name: string }>;
    canConfigure: boolean;
}) {
    const done = setup.steps.filter((s) => s.ok).length;
    const total = setup.steps.length;
    const allDone = done === total;
    const [open, setOpen] = useState(!allDone);
    const [groupId, setGroupId] = useState<number | "">(groups[0]?.id ?? "");
    const [sending, setSending] = useState(false);
    const nextKey = setup.steps.find((s) => !s.ok)?.key;

    const sendTest = () => {
        if (groupId === "") return;
        router.post(
            `/admin/wa-groups/${groupId}/test`,
            {},
            {
                preserveScroll: true,
                onStart: () => setSending(true),
                onFinish: () => setSending(false),
            },
        );
    };

    return (
        <SectionCard
            title="Langkah sambung di hosting"
            subtitle={
                allDone
                    ? "Semua langkah beres. Bot grup komunitas siap dipakai."
                    : `${done} dari ${total} langkah beres. Ikuti urutannya dari atas.`
            }
            action={
                <button
                    type="button"
                    onClick={() => setOpen((v) => !v)}
                    className={btn.secondary}
                    aria-expanded={open}
                >
                    {open ? "Sembunyikan" : "Tampilkan"}
                    <ChevronDown
                        className={`h-4 w-4 transition-transform ${open ? "rotate-180" : ""}`}
                    />
                </button>
            }
        >
            <div className="mb-4 h-2 overflow-hidden rounded-full bg-surface-muted">
                <div
                    className={`h-full rounded-full transition-all ${allDone ? "bg-emerald-500" : "bg-navy"}`}
                    style={{ width: `${(done / total) * 100}%` }}
                />
            </div>

            {open && (
                <>
                    <ol className="space-y-2">
                        {setup.steps.map((step, i) => {
                            const isNext = step.key === nextKey;
                            return (
                                <li
                                    key={step.key}
                                    className={`flex gap-3 rounded-xl border p-3.5 ${
                                        step.ok
                                            ? "border-emerald-200 bg-emerald-50/40"
                                            : isNext
                                              ? "border-navy/40 bg-surface shadow-sm"
                                              : "border-border-subtle bg-surface"
                                    }`}
                                >
                                    <span className="mt-0.5 shrink-0">
                                        {step.ok ? (
                                            <CheckCircle2 className="h-5 w-5 text-emerald-600" />
                                        ) : (
                                            <Circle
                                                className={`h-5 w-5 ${isNext ? "text-navy" : "text-text-muted"}`}
                                            />
                                        )}
                                    </span>
                                    <div className="min-w-0 flex-1">
                                        <p className="text-[13.5px] font-semibold text-text-primary">
                                            {i + 1}. {step.title}
                                            {isNext && (
                                                <span className="ml-2 rounded-full bg-navy px-2 py-0.5 text-[10.5px] font-semibold text-white">
                                                    Berikutnya
                                                </span>
                                            )}
                                        </p>
                                        <p className="mt-0.5 text-[12.5px] leading-relaxed text-text-muted">
                                            {step.body}
                                        </p>
                                        {step.warn && (
                                            <p className="mt-1.5 flex items-start gap-1.5 rounded-lg bg-amber-50 px-2.5 py-1.5 text-[12px] text-amber-800">
                                                <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0" />{" "}
                                                {step.warn}
                                            </p>
                                        )}
                                        {step.key === "test" &&
                                            canConfigure && (
                                                <div className="mt-2.5 flex flex-wrap items-center gap-2">
                                                    {groups.length === 0 ? (
                                                        <span className="text-[12px] text-text-muted">
                                                            Belum ada grup yang
                                                            disetujui.
                                                        </span>
                                                    ) : (
                                                        <>
                                                            <select
                                                                value={groupId}
                                                                onChange={(e) =>
                                                                    setGroupId(
                                                                        Number(
                                                                            e
                                                                                .target
                                                                                .value,
                                                                        ),
                                                                    )
                                                                }
                                                                aria-label="Grup untuk pesan uji"
                                                                className="h-9 rounded-lg border border-border-subtle bg-surface px-2.5 text-[12.5px]"
                                                            >
                                                                {groups.map(
                                                                    (g) => (
                                                                        <option
                                                                            key={
                                                                                g.id
                                                                            }
                                                                            value={
                                                                                g.id
                                                                            }
                                                                        >
                                                                            {
                                                                                g.name
                                                                            }
                                                                        </option>
                                                                    ),
                                                                )}
                                                            </select>
                                                            <button
                                                                type="button"
                                                                onClick={
                                                                    sendTest
                                                                }
                                                                disabled={
                                                                    sending
                                                                }
                                                                className={
                                                                    btn.primary
                                                                }
                                                            >
                                                                <Send className="h-4 w-4" />{" "}
                                                                {sending
                                                                    ? "Mengirim..."
                                                                    : "Kirim pesan uji"}
                                                            </button>
                                                        </>
                                                    )}
                                                </div>
                                            )}
                                    </div>
                                </li>
                            );
                        })}
                    </ol>

                    <div className="mt-4 rounded-xl border border-border-subtle bg-surface-muted/50 p-3.5">
                        <p className="text-[12.5px] font-semibold text-text-primary">
                            Pesan terakhir dari gerbang
                        </p>
                        {setup.last_webhook ? (
                            <div className="mt-1 space-y-1 text-[12px] text-text-muted">
                                <p>
                                    {formatWib(setup.last_webhook.at)} ·{" "}
                                    <span className="font-medium text-text-primary">
                                        {RESULT_LABEL[
                                            setup.last_webhook.result
                                        ] ?? setup.last_webhook.result}
                                    </span>
                                </p>
                                {setup.last_webhook.fields.length > 0 && (
                                    <p className="break-all">
                                        Nama data yang diterima:{" "}
                                        {setup.last_webhook.fields.join(", ")}
                                    </p>
                                )}
                                <p>Isi pesan tidak disimpan di catatan ini.</p>
                            </div>
                        ) : (
                            <p className="mt-1 text-[12px] text-text-muted">
                                Belum ada pesan dari gerbang. Setelah alamat
                                webhook dipasang, kirim satu pesan di grup lalu
                                muat ulang halaman ini.
                            </p>
                        )}
                    </div>
                </>
            )}
        </SectionCard>
    );
}
