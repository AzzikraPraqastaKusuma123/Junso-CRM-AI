import { useEffect, useRef } from "react";

/**
 * Manajemen overlay terpusat untuk modal, drawer, dan lightbox:
 * - Mengunci scroll body dengan ref-counter agar modal bertumpuk tidak saling membuka kunci.
 * - Menangani tombol Escape secara LIFO (hanya overlay paling atas yang ditutup).
 */
let activeScrollLocks = 0;
let previousBodyOverflow = "";

type EscapeEntry = {
    id: number;
    close: () => void;
};

let nextEntryId = 1;
const escapeStack: EscapeEntry[] = [];
let globalKeyBound = false;

function handleGlobalEscape(e: KeyboardEvent) {
    if (e.key !== "Escape" || escapeStack.length === 0) return;
    const top = escapeStack[escapeStack.length - 1];
    if (top) {
        e.preventDefault();
        top.close();
    }
}

function bindGlobalEscape() {
    if (globalKeyBound || typeof window === "undefined") return;
    window.addEventListener("keydown", handleGlobalEscape);
    globalKeyBound = true;
}

function unbindGlobalEscapeIfEmpty() {
    if (!globalKeyBound || escapeStack.length > 0 || typeof window === "undefined") return;
    window.removeEventListener("keydown", handleGlobalEscape);
    globalKeyBound = false;
}

export function hasOpenOverlay(): boolean {
    return escapeStack.length > 0;
}

/** Tutup overlay paling atas (dipakai tombol Escape dan tombol Back Android WebView). */
export function closeTopOverlay(): boolean {
    if (escapeStack.length === 0) return false;
    const top = escapeStack[escapeStack.length - 1];
    if (!top) return false;
    top.close();
    return true;
}

if (typeof window !== "undefined") {
    (
        window as unknown as {
            __junsoHasOverlay?: () => boolean;
            __junsoCloseOverlay?: () => boolean;
        }
    ).__junsoHasOverlay = hasOpenOverlay;
    (
        window as unknown as {
            __junsoHasOverlay?: () => boolean;
            __junsoCloseOverlay?: () => boolean;
        }
    ).__junsoCloseOverlay = closeTopOverlay;
}

export function useModalBehavior(
    open: boolean,
    onClose: () => void,
    options: {
        lockScroll?: boolean;
        closeOnEscape?: boolean;
        restoreFocus?: boolean;
    } = {},
) {
    const {
        lockScroll = true,
        closeOnEscape = true,
        restoreFocus = true,
    } = options;
    const onCloseRef = useRef(onClose);
    onCloseRef.current = onClose;

    useEffect(() => {
        if (!open || typeof document === "undefined") return;

        const previouslyFocused =
            restoreFocus && document.activeElement instanceof HTMLElement
                ? document.activeElement
                : null;

        let locked = false;
        if (lockScroll) {
            if (activeScrollLocks === 0) {
                previousBodyOverflow = document.body.style.overflow;
                document.body.style.overflow = "hidden";
            }
            activeScrollLocks += 1;
            locked = true;
        }

        let entryId: number | null = null;
        if (closeOnEscape) {
            entryId = nextEntryId++;
            escapeStack.push({
                id: entryId,
                close: () => onCloseRef.current(),
            });
            bindGlobalEscape();
        }

        return () => {
            if (locked) {
                activeScrollLocks = Math.max(0, activeScrollLocks - 1);
                if (activeScrollLocks === 0) {
                    document.body.style.overflow = previousBodyOverflow;
                }
            }
            if (entryId !== null) {
                const idx = escapeStack.findIndex((e) => e.id === entryId);
                if (idx >= 0) escapeStack.splice(idx, 1);
                unbindGlobalEscapeIfEmpty();
            }
            if (
                previouslyFocused &&
                previouslyFocused.isConnected &&
                activeScrollLocks === 0
            ) {
                window.setTimeout(() => {
                    if (previouslyFocused.isConnected) {
                        previouslyFocused.focus({ preventScroll: true });
                    }
                }, 0);
            }
        };
    }, [open, lockScroll, closeOnEscape, restoreFocus]);
}
