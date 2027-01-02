import { ArrowLeft, X } from "lucide-react";
import { useEffect, useState } from "react";
import type { ReactNode } from "react";
import { useModalBehavior } from "@/hooks/use-modal-behavior";

let openPanels = 0;

/**
 * Panel input yang muncul di sisi kanan layar. Halaman tetap terlihat di
 * kiri dan panel tidak tertutup saat area lain diklik atau tombol Esc
 * ditekan. Panel hanya tertutup lewat tombol Tutup atau setelah Simpan.
 * Di layar HP panel tampil penuh dengan tombol kembali.
 */
export function SidePanel({
    title,
    description,
    onClose,
    children,
    width = "32rem",
}: {
    title?: ReactNode;
    description?: ReactNode;
    onClose: () => void;
    children: ReactNode;
    width?: string;
}) {
    const [isMobileSheet, setIsMobileSheet] = useState(
        typeof window !== "undefined" ? window.innerWidth < 1024 : false,
    );

    useEffect(() => {
        const mq = window.matchMedia("(max-width: 1023px)");
        const sync = () => setIsMobileSheet(mq.matches);
        sync();
        mq.addEventListener("change", sync);
        return () => mq.removeEventListener("change", sync);
    }, []);

    useModalBehavior(isMobileSheet, onClose, {
        lockScroll: true,
        closeOnEscape: isMobileSheet,
    });
    useEffect(() => {
        const body = document.body;
        openPanels += 1;
        body.dataset.sidePanel = "open";
        body.style.setProperty("--side-panel-width", width);

        return () => {
            openPanels = Math.max(0, openPanels - 1);

            if (openPanels === 0) {
                delete body.dataset.sidePanel;
                body.style.removeProperty("--side-panel-width");
            }
        };
    }, [width]);

    return (
        <aside
            role="dialog"
            aria-modal={isMobileSheet ? "true" : undefined}
            data-side-panel-sheet="1"
            aria-label={typeof title === "string" ? title : "Panel input"}
            style={{ ["--panel-w" as string]: width }}
            className="fixed inset-0 z-[60] flex flex-col bg-surface lg:top-[60px] lg:right-0 lg:bottom-0 lg:left-auto lg:w-[var(--panel-w)] lg:max-w-[calc(100vw-20rem)] lg:border-l lg:border-border-subtle lg:shadow-xl"
        >
            <header className="pt-safe flex min-h-14 items-center gap-2 border-b border-border-subtle bg-surface px-3 py-2 sm:px-5">
                <button
                    type="button"
                    onClick={onClose}
                    aria-label="Kembali"
                    className="-ml-1 inline-flex h-12 min-w-12 items-center justify-center gap-1.5 rounded-lg px-2 text-[14.5px] font-medium text-text-primary transition-colors duration-150 hover:bg-surface-muted lg:hidden"
                >
                    <ArrowLeft className="h-5 w-5" />
                    {title ? null : "Kembali"}
                </button>
                <div className="min-w-0 flex-1">
                    {title ? (
                        <h2 className="truncate text-[16px] font-semibold tracking-[-0.015em] text-text-primary">
                            {title}
                        </h2>
                    ) : (
                        <span className="hidden text-[12px] font-medium text-text-muted lg:inline">
                            Panel input
                        </span>
                    )}
                    {description ? (
                        <p className="mt-0.5 text-[12.5px] text-text-muted">
                            {description}
                        </p>
                    ) : null}
                </div>
                <button
                    type="button"
                    onClick={onClose}
                    className="hidden h-9 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3 text-[13px] font-medium text-text-primary transition-colors duration-150 hover:bg-surface-muted lg:inline-flex"
                >
                    <X className="h-4 w-4" />
                    Tutup
                </button>
            </header>
            <div className="min-h-0 flex-1 overflow-y-auto px-4 pt-4 pb-[max(2rem,env(safe-area-inset-bottom))] sm:px-5 sm:pt-5">
                {children}
            </div>
        </aside>
    );
}
