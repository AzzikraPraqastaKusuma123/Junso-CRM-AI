import { Link } from "@inertiajs/react";
import { ArrowRight, ClipboardList, X } from "lucide-react";
import { useEffect, useState } from "react";

type Reminder = { key: string; title: string; detail: string; pic: string; href: string; action: string };

const HIDE_KEY = "junso-pengingat-data-tutup";

/** Kartu pengingat di Beranda: fitur yang sudah ada tetapi datanya masih kosong. */
export function DataReminders() {
    const [items, setItems] = useState<Reminder[]>([]);
    const [hidden, setHidden] = useState(() => {
        try {
            return window.localStorage.getItem(HIDE_KEY) === new Date().toDateString();
        } catch {
            return false;
        }
    });

    useEffect(() => {
        if (hidden) return;
        let alive = true;
        fetch("/agen/pengingat-data", { credentials: "same-origin", headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" } })
            .then((r) => (r.ok ? r.json() : { items: [] }))
            .then((d: { items?: Reminder[] }) => {
                if (alive) setItems(d.items ?? []);
            })
            .catch(() => undefined);
        return () => {
            alive = false;
        };
    }, [hidden]);

    if (hidden || items.length === 0) return null;

    const close = () => {
        try {
            window.localStorage.setItem(HIDE_KEY, new Date().toDateString());
        } catch {
            // Penyimpanan browser tidak tersedia, kartu cukup disembunyikan sementara.
        }
        setHidden(true);
    };

    return (
        <section className="rounded-2xl border border-amber-200 bg-amber-50/60 p-3 shadow-xs sm:p-4" aria-label="Pengingat isi data">
            <div className="flex items-start justify-between gap-2">
                <div className="flex items-start gap-2">
                    <span className="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-amber-100 text-amber-800">
                        <ClipboardList className="h-4 w-4" />
                    </span>
                    <div>
                        <h2 className="text-sm font-semibold text-amber-950">Data yang belum diisi</h2>
                        <p className="text-xs text-amber-900/80">Fiturnya sudah siap, tapi datanya masih kosong. Isi supaya laporan dan peringatan bisa jalan.</p>
                    </div>
                </div>
                <button type="button" onClick={close} className="rounded-lg p-1 text-amber-900/70 hover:bg-amber-100" aria-label="Sembunyikan sampai besok" title="Sembunyikan sampai besok">
                    <X className="h-4 w-4" />
                </button>
            </div>
            <ul className="mt-3 grid gap-2 md:grid-cols-2">
                {items.map((r) => (
                    <li key={r.key} className="flex flex-col rounded-xl border border-amber-200/80 bg-white p-3">
                        <p className="text-[13px] font-semibold text-text-primary">{r.title}</p>
                        <p className="mt-0.5 flex-1 text-xs text-text-secondary">{r.detail}</p>
                        <div className="mt-2 flex flex-wrap items-center justify-between gap-2">
                            <span className="text-[11px] text-text-muted">PIC: {r.pic}</span>
                            <Link href={r.href} className="inline-flex items-center gap-1 text-xs font-semibold text-navy hover:underline">
                                {r.action} <ArrowRight className="h-3.5 w-3.5" />
                            </Link>
                        </div>
                    </li>
                ))}
            </ul>
        </section>
    );
}
