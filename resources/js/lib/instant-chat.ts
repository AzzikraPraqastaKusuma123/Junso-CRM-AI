import type { TaskMessageRow } from "@/components/not/attachment-block";
import { formatFullDateTimeWib } from "@/components/not/attachment-block";
import { isVideoFile } from "@/components/not/file-rules";
import type { UserRoleCode } from "@/types";

export type InstantUser = {
    id: number;
    name: string;
    role: UserRoleCode;
    role_label: string;
    avatar_url?: string | null;
    avatar_preset?: string;
} | null;

export type InstantPostResult = {
    ok: boolean;
    status: number;
    messages?: TaskMessageRow[];
    routed_task_id?: number | null;
    task_id?: number;
    error?: string;
};

/**
 * Header CSRF. Cookie XSRF-TOKEN didahulukan karena selalu diperbarui server,
 * sedangkan meta tag masih berisi token lama setelah login tanpa muat ulang halaman.
 */
export function csrfHeaders(): Record<string, string> {
    if (typeof document === "undefined") return {};
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    if (match) return { "X-XSRF-TOKEN": decodeURIComponent(match[1]) };
    const meta = document
        .querySelector('meta[name="csrf-token"]')
        ?.getAttribute("content");
    return meta ? { "X-CSRF-TOKEN": meta } : {};
}

/** Kirim pesan/form via fetch JSON tanpa memicu layar loading global Inertia. */
export async function postInstantFormData(
    url: string,
    body: FormData,
): Promise<InstantPostResult> {
    try {
        const res = await fetch(url, {
            method: "POST",
            credentials: "same-origin",
            headers: {
                Accept: "application/json",
                "X-Requested-With": "XMLHttpRequest",
                ...csrfHeaders(),
            },
            body,
        });

        let json: Record<string, unknown> | null = null;
        try {
            json = (await res.json()) as Record<string, unknown>;
        } catch {
            json = null;
        }

        if (!res.ok) {
            if (res.status === 413) {
                return {
                    ok: false,
                    status: res.status,
                    error: "Ukuran file melebihi batas server.",
                };
            }
            if (res.status === 401 || res.status === 419) {
                return {
                    ok: false,
                    status: res.status,
                    error: "Sesi habis, silakan muat ulang halaman.",
                };
            }
            const errors = json?.errors as
                | Record<string, string[] | string>
                | undefined;
            const firstErr = errors
                ? Object.values(errors).flat()[0]
                : undefined;
            const msg =
                typeof firstErr === "string"
                    ? firstErr
                    : typeof json?.message === "string"
                      ? json.message
                      : `Gagal mengirim pesan (kode ${res.status}).`;
            return { ok: false, status: res.status, error: msg };
        }

        return {
            ok: true,
            status: res.status,
            messages: Array.isArray(json?.messages)
                ? (json.messages as TaskMessageRow[])
                : undefined,
            routed_task_id:
                typeof json?.routed_task_id === "number"
                    ? json.routed_task_id
                    : null,
            task_id: typeof json?.task_id === "number" ? json.task_id : undefined,
        };
    } catch {
        return {
            ok: false,
            status: 0,
            error: "Koneksi terputus saat mengirim pesan. Periksa internet lalu coba lagi.",
        };
    }
}

/** Buat gelembung pesan optimistis agar pesan langsung muncul di chat tanpa menunggu server. */
export function buildOptimisticMessages({
    user,
    text,
    files,
    replyTo,
    isProof,
    isDailyNote,
    tempBase,
}: {
    user: InstantUser;
    text: string;
    files: File[];
    replyTo?: TaskMessageRow | null;
    isProof?: boolean;
    isDailyNote?: boolean;
    tempBase: number;
}): { items: TaskMessageRow[]; blobUrls: string[] } {
    const items: TaskMessageRow[] = [];
    const blobUrls: string[] = [];
    const list: Array<File | null> = files.length > 0 ? files : [null];
    const nowIso = new Date().toISOString();
    const fullLabel = formatFullDateTimeWib(nowIso);

    list.forEach((file, idx) => {
        const isImg = Boolean(file && file.type.startsWith("image/"));
        const isVid = Boolean(file && isVideoFile(file));
        const blobUrl =
            file && (isImg || isVid) ? URL.createObjectURL(file) : null;
        if (blobUrl) blobUrls.push(blobUrl);

        const curText =
            idx === 0 && text !== ""
                ? text
                : file && isProof
                  ? `Bukti kerja: ${file.name}`
                  : file
                    ? `Lampiran: ${file.name}`
                    : text;

        items.push({
            id: -(tempBase + idx),
            user_id: user?.id ?? 0,
            sender_name: user?.name ?? "Anda",
            sender_role: user?.role ?? "karyawan",
            sender_role_label: user?.role_label ?? "Karyawan",
            sender_avatar_url: user?.avatar_url ?? null,
            sender_avatar_preset: user?.avatar_preset ?? "staff_casual",
            is_mine: true,
            can_delete: false,
            can_reply_private: false,
            message: curText,
            reply_to:
                idx === 0 && replyTo
                    ? {
                          id: replyTo.id,
                          sender_name: replyTo.sender_name,
                          excerpt: (
                              replyTo.message ||
                              (replyTo.attachment_name
                                  ? `Lampiran: ${replyTo.attachment_name}`
                                  : "")
                          ).slice(0, 120),
                          has_attachment: Boolean(replyTo.attachment_url),
                      }
                    : null,
            message_type: user?.role === "karyawan" ? "feedback" : "reply",
            routed_task_id: null,
            routed_scope: null,
            routed_category: null,
            routed_category_label: null,
            attachment_url: blobUrl,
            attachment_name: file?.name ?? null,
            attachment_mime: file?.type ?? null,
            attachment_size: file?.size ?? null,
            attachment_is_image: isImg,
            attachment_is_video: isVid,
            is_proof: Boolean(file && isProof),
            is_daily_note: Boolean(isDailyNote && idx === 0),
            created_at: nowIso,
            created_full_label: fullLabel,
        });
    });

    return { items, blobUrls };
}

/** Gabungkan pesan server, pesan terkonfirmasi yang belum tersinkron, dan pesan optimistis. */
export function mergeChatMessages(
    serverMessages: TaskMessageRow[],
    confirmedMessages: TaskMessageRow[],
    pendingMessages: TaskMessageRow[],
): TaskMessageRow[] {
    const seen = new Set(serverMessages.map((m) => m.id));
    const extras = confirmedMessages.filter((m) => !seen.has(m.id));
    return [...serverMessages, ...extras, ...pendingMessages];
}

/** Ringkas label "Diteruskan dari ..." agar bubble pendek seperti WhatsApp tidak melebar. */
export function formatForwardedLabel(origin: string): string {
    const cleaned = origin
        .replace(/,\s*dari\s+NOT\s+.+$/i, "")
        .replace(/,\s*dari\s+.+$/i, "")
        .trim();
    return cleaned || "Diteruskan";
}
