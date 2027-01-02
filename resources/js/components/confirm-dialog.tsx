import { AlertTriangle, X } from "lucide-react";
import { useCallback, useRef, useState } from "react";
import { btn } from "@/components/ui";
import { useModalBehavior } from "@/hooks/use-modal-behavior";

export type ConfirmOptions = {
    title: string;
    message: string;
    confirmLabel?: string;
    cancelLabel?: string;
    danger?: boolean;
};

/**
 * Dialog konfirmasi resmi JUNSO CRM:
 * Menggantikan window.confirm() bawaan browser agar tampil rapi di desktop, HP, dan Android WebView.
 */
export function ConfirmDialog({
    open,
    title,
    message,
    confirmLabel = "Lanjutkan",
    cancelLabel = "Batal",
    danger = false,
    busy = false,
    onConfirm,
    onCancel,
}: {
    open: boolean;
    title: string;
    message: string;
    confirmLabel?: string;
    cancelLabel?: string;
    danger?: boolean;
    busy?: boolean;
    onConfirm: () => void;
    onCancel: () => void;
}) {
    const safeCancel = useCallback(() => {
        if (!busy) onCancel();
    }, [busy, onCancel]);

    useModalBehavior(open, safeCancel);

    if (!open) return null;

    return (
        <div
            role="dialog"
            aria-modal="true"
            aria-labelledby="junso-confirm-title"
            onClick={(e) => {
                if (e.target === e.currentTarget) safeCancel();
            }}
            className="fixed inset-0 z-[80] flex items-end justify-center bg-slate-950/50 p-0 sm:items-center sm:p-4"
        >
            <div className="pb-safe w-full max-w-md overflow-hidden rounded-t-[12px] border border-border-subtle bg-surface p-5 shadow-xl sm:rounded-[12px] sm:p-6">
                <div className="flex items-start gap-3">
                    <span
                        className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-lg ${
                            danger
                                ? "bg-rose-50 text-danger"
                                : "bg-navy/[0.08] text-navy"
                        }`}
                    >
                        <AlertTriangle className="h-5 w-5" />
                    </span>
                    <div className="min-w-0 flex-1">
                        <h3
                            id="junso-confirm-title"
                            className="text-[15px] font-semibold text-text-primary"
                        >
                            {title}
                        </h3>
                        <p className="mt-1 text-[13px] leading-relaxed text-text-secondary">
                            {message}
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={safeCancel}
                        disabled={busy}
                        aria-label="Tutup dialog konfirmasi"
                        className="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-text-muted hover:bg-surface-muted hover:text-text-primary disabled:opacity-50 sm:h-8 sm:w-8"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>

                <div className="mt-5 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <button
                        type="button"
                        onClick={safeCancel}
                        disabled={busy}
                        className={btn.secondary}
                    >
                        {cancelLabel}
                    </button>
                    <button
                        type="button"
                        onClick={onConfirm}
                        disabled={busy}
                        className={
                            danger
                                ? "inline-flex min-h-[40px] items-center justify-center gap-1.5 rounded-lg bg-danger px-4 text-[13px] font-medium text-white transition-colors hover:opacity-90 disabled:opacity-50 sm:min-h-0 sm:h-8 sm:text-[12.5px]"
                                : btn.primary
                        }
                    >
                        {busy ? "Memproses..." : confirmLabel}
                    </button>
                </div>
            </div>
        </div>
    );
}

/**
 * Hook helper untuk memanggil ConfirmDialog secara imperatif layaknya confirm() asinkron.
 */
export function useConfirmDialog() {
    const [state, setState] = useState<ConfirmOptions | null>(null);
    const resolverRef = useRef<((ok: boolean) => void) | null>(null);

    const ask = useCallback((options: ConfirmOptions): Promise<boolean> => {
        return new Promise((resolve) => {
            resolverRef.current = resolve;
            setState(options);
        });
    }, []);

    const close = useCallback((result: boolean) => {
        const resolve = resolverRef.current;
        resolverRef.current = null;
        setState(null);
        resolve?.(result);
    }, []);

    const dialog = (
        <ConfirmDialog
            open={state !== null}
            title={state?.title ?? ""}
            message={state?.message ?? ""}
            confirmLabel={state?.confirmLabel}
            cancelLabel={state?.cancelLabel}
            danger={state?.danger}
            onConfirm={() => close(true)}
            onCancel={() => close(false)}
        />
    );

    return { ask, dialog };
}
