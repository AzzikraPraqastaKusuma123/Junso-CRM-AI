import { Check, Lock, Search, Users } from "lucide-react";
import { useMemo, useState } from "react";
import { RolePersonAvatar } from "@/components/owner-note-widgets";
import type { QuickAssigneeOption, QuickGroupOption } from "@/types";

/**
 * Pilih penerima NOT. Kosong berarti untuk semua tim (masuk ke grup Chat Semua Orang).
 * Bisa juga memilih grup chat yang sudah dibuat Admin agar langsung masuk ke grup itu.
 */
export function RecipientPicker({
    people,
    value,
    onChange,
    groups = [],
    selectedGroupId = null,
    onSelectGroup,
    currentUserId,
    label = "Untuk siapa?",
    allowMulti = false,
}: {
    people: QuickAssigneeOption[];
    value: number[];
    onChange: (ids: number[]) => void;
    groups?: QuickGroupOption[];
    selectedGroupId?: number | null;
    onSelectGroup?: (groupId: number | null) => void;
    currentUserId?: number | null;
    label?: string;
    allowMulti?: boolean;
}) {
    const [search, setSearch] = useState("");
    const options = useMemo(
        () => people.filter((p) => p.id !== currentUserId),
        [people, currentUserId],
    );
    const q = search.trim().toLowerCase();
    const shown = q
        ? options.filter(
              (p) =>
                  p.name.toLowerCase().includes(q) ||
                  p.role_label.toLowerCase().includes(q) ||
                  (p.email ?? "").toLowerCase().includes(q),
          )
        : options;
    const activeGroup =
        selectedGroupId != null
            ? (groups.find((g) => g.id === selectedGroupId) ?? null)
            : null;
    const isTeam = value.length === 0 && activeGroup === null;
    const picked = options.filter((p) => value.includes(p.id));

    const toggle = (id: number) => {
        onSelectGroup?.(null);
        if (!allowMulti) {
            onChange(value.includes(id) ? [] : [id]);
            return;
        }
        onChange(
            value.includes(id) ? value.filter((v) => v !== id) : [...value, id],
        );
    };

    const pickTeam = () => {
        onSelectGroup?.(null);
        onChange([]);
    };

    const pickGroup = (groupId: number) => {
        onChange([]);
        onSelectGroup?.(selectedGroupId === groupId ? null : groupId);
    };

    return (
        <div className="space-y-2">
            <div className="flex items-center justify-between gap-2">
                <p className="text-xs font-semibold text-text-primary">
                    {label}
                </p>
                <span
                    className={`inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-semibold ${
                        isTeam || activeGroup
                            ? "bg-sky-50 text-sky-800"
                            : "bg-violet-50 text-violet-800"
                    }`}
                >
                    {activeGroup ? (
                        <>
                            <Users className="h-3 w-3" />
                            Masuk Grup · {activeGroup.title}
                        </>
                    ) : isTeam ? (
                        <>
                            <Users className="h-3 w-3" />
                            Masuk Chat Semua Orang
                        </>
                    ) : (
                        <>
                            <Lock className="h-3 w-3" />
                            {allowMulti
                                ? `Pribadi, ${picked.length} penerima`
                                : picked[0]
                                  ? picked[0].name
                                  : "Pribadi 1-ke-1"}
                        </>
                    )}
                </span>
            </div>

            <div className="space-y-1.5">
                <button
                    type="button"
                    onClick={pickTeam}
                    aria-pressed={isTeam}
                    className={`flex w-full items-center gap-2.5 rounded-xl border px-3 py-2 text-left transition-colors ${
                        isTeam
                            ? "border-sky-300 bg-sky-50/70"
                            : "border-border-subtle bg-surface hover:border-sky-300"
                    }`}
                >
                    <RolePersonAvatar variant="team" size="sm" />
                    <span className="min-w-0 flex-1">
                        <span className="block text-xs font-semibold text-text-primary">
                            Semua tim (Chat Bersama)
                        </span>
                        <span className="block text-[11px] text-text-muted">
                            Langsung masuk ke Chat Semua Orang · Update Terbaru (tanpa buat grup baru)
                        </span>
                    </span>
                    <CheckBox on={isTeam} />
                </button>

                {groups.length > 0 && onSelectGroup && (
                    <div className="space-y-1">
                        {groups.map((g) => {
                            const selected = activeGroup?.id === g.id;
                            return (
                                <button
                                    key={g.id}
                                    type="button"
                                    onClick={() => pickGroup(g.id)}
                                    aria-pressed={selected}
                                    className={`flex w-full items-center gap-2.5 rounded-xl border px-3 py-2 text-left transition-colors ${
                                        selected
                                            ? "border-sky-300 bg-sky-50/70"
                                            : "border-border-subtle bg-surface hover:border-sky-300"
                                    }`}
                                >
                                    <RolePersonAvatar variant="team" size="sm" />
                                    <span className="min-w-0 flex-1">
                                        <span className="block truncate text-xs font-semibold text-text-primary">
                                            {g.title}
                                        </span>
                                        <span className="block text-[11px] text-text-muted">
                                            Grup chat yang sudah ada
                                            {g.member_count
                                                ? ` · ${g.member_count} anggota`
                                                : ""}
                                        </span>
                                    </span>
                                    <CheckBox on={selected} />
                                </button>
                            );
                        })}
                    </div>
                )}
            </div>

            <div className="rounded-xl border border-border-subtle bg-surface">
                <div className="flex items-center gap-2 border-b border-border-subtle px-3 py-2">
                    <Lock className="h-3.5 w-3.5 shrink-0 text-violet-700" />
                    <p className="min-w-0 flex-1 text-[11px] text-text-muted">
                        {allowMulti
                            ? "Atau centang satu atau beberapa orang. Pesan masuk ke chat personal masing-masing, tanpa membuat grup baru."
                            : "Atau pilih 1 orang untuk chat personal (otomatis lanjut di ruang yang sudah ada). Grup baru hanya dibuat oleh Admin."}
                    </p>
                </div>
                {options.length > 6 && (
                    <div className="relative border-b border-border-subtle p-2">
                        <Search className="pointer-events-none absolute top-1/2 left-4 h-3.5 w-3.5 -translate-y-1/2 text-text-muted" />
                        <input
                            type="search"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder="Cari nama..."
                            className="h-8 w-full rounded-lg border border-border-subtle bg-surface-muted/60 pr-2 pl-7 text-xs outline-none focus:border-navy focus:bg-surface"
                        />
                    </div>
                )}
                <ul className="max-h-52 overflow-y-auto p-1">
                    {shown.length === 0 && (
                        <li className="px-3 py-3 text-center text-[11px] text-text-muted">
                            Nama tidak ditemukan.
                        </li>
                    )}
                    {shown.map((p) => {
                        const on = value.includes(p.id);
                        return (
                            <li key={p.id}>
                                <button
                                    type="button"
                                    onClick={() => toggle(p.id)}
                                    aria-pressed={on}
                                    className={`flex w-full items-center gap-2.5 rounded-lg px-2.5 py-1.5 text-left ${
                                        on
                                            ? "bg-violet-50"
                                            : "hover:bg-surface-muted/70"
                                    }`}
                                >
                                    <RolePersonAvatar
                                        variant={
                                            p.role_label === "Owner"
                                                ? "owner"
                                                : "karyawan"
                                        }
                                        avatarUrl={p.avatar_url}
                                        preset={p.avatar_preset}
                                        size="sm"
                                    />
                                    <span className="min-w-0 flex-1">
                                        <span className="block truncate text-xs font-semibold text-text-primary">
                                            {p.name}
                                        </span>
                                        <span className="block truncate text-[11px] text-text-muted">
                                            {p.role_label}
                                        </span>
                                    </span>
                                    <CheckBox on={on} tone="violet" />
                                </button>
                            </li>
                        );
                    })}
                </ul>
            </div>
        </div>
    );
}

function CheckBox({
    on,
    tone = "sky",
}: {
    on: boolean;
    tone?: "sky" | "violet";
}) {
    const onClass =
        tone === "violet"
            ? "border-violet-600 bg-violet-600 text-white"
            : "border-sky-600 bg-sky-600 text-white";
    return (
        <span
            aria-hidden
            className={`flex h-5 w-5 shrink-0 items-center justify-center rounded-md border ${
                on ? onClass : "border-border-subtle bg-surface"
            }`}
        >
            {on && <Check className="h-3.5 w-3.5" />}
        </span>
    );
}
