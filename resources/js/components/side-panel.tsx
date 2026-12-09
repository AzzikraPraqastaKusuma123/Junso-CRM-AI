import { ArrowLeft, X } from "lucide-react";
import { useEffect } from "react";
import type { ReactNode } from "react";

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
            aria-label={typeof title === "string" ? title : "Panel input"}
            style={{ ["--panel-w" as string]: width }}
            className="fixed inset-0 z-[60] flex flex-col bg-surface lg:top-0 lg:right-0 lg:bottom-0 lg:left-auto lg:w-[var(--panel-w)] lg:max-w-[calc(100vw-20rem)] lg:border-l lg:border-border-subtle lg:shadow-[-12px_0_40px_rgba(15,23,42,0.12)]"
        >
            <header className="flex items-center gap-2 border-b border-border-subtle px-3 py-2 sm:px-5">
                <button
                    type="button"
                    onClick={onClose}
                    className="inline-flex items-center gap-1.5 rounded-lg px-1.5 py-1.5 text-sm font-semibold text-text-primary hover:bg-surface-muted lg:hidden"
                >
                    <ArrowLeft className="h-5 w-5" />
                    {title ? null : "Kembali"}
                </button>
                <div className="min-w-0 flex-1">
                    {title ? (
                        <h2 className="truncate text-base font-semibold text-text-primary">
                            {title}
                        </h2>
                    ) : (
                        <span className="hidden text-[11px] font-semibold tracking-wide text-text-muted uppercase lg:inline">
                            Panel input
                        </span>
                    )}
                    {description ? (
                        <p className="mt-0.5 text-xs text-text-muted">
                            {description}
                        </p>
                    ) : null}
                </div>
                <button
                    type="button"
                    onClick={onClose}
                    className="hidden items-center gap-1 rounded-lg border border-border-subtle px-2.5 py-1.5 text-xs font-semibold text-text-primary hover:bg-surface-muted lg:inline-flex"
                >
                    <X className="h-3.5 w-3.5" />
                    Tutup
                </button>
            </header>
            <div className="min-h-0 flex-1 overflow-y-auto px-4 pt-4 pb-[max(1.5rem,env(safe-area-inset-bottom))] sm:px-5">
                {children}
            </div>
        </aside>
    );
}
