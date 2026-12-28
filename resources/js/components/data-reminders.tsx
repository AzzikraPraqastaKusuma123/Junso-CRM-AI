import { Link } from "@inertiajs/react";
import { ArrowRight, X } from "lucide-react";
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
        <section className="overflow-hidden rounded-[10px] border border-border-subtle bg-surface" aria-label="Pengingat isi data">
            <div className="flex items-center justify-between gap-3 border-b border-border-subtle px-4 py-3 sm:px-5">
                <div className="flex items-center gap-2">
                    <span className="h-2 w-2 shrink-0 rounded-full bg-amber-500" />
                    <h2 className="text-[14px] font-semibold text-text-primary">Kelengkapan data</h2>
                    <span className="text-[12.5px] text-text-muted">· {items.length} bagian belum terisi</span>
                </div>
                <button type="button" onClick={close} className="inline-flex h-8 w-8 items-center justify-center rounded-lg text-text-muted transition-colors duration-150 hover:bg-surface-muted hover:text-text-primary" aria-label="Sembunyikan sampai besok" title="Sembunyikan sampai besok">
                    <X className="h-4 w-4" />
                </button>
            </div>
            <ul className="grid gap-px bg-border-subtle sm:grid-cols-2 xl:grid-cols-4">
                {items.map((r) => (
                    <li key={r.key} className="flex flex-col bg-surface p-3.5 sm:px-4">
                        <p className="text-[13px] font-semibold text-text-primary">{r.title}</p>
                        <p className="mt-1 flex-1 text-[12.5px] leading-relaxed text-text-muted">{r.detail}</p>
                        <div className="mt-2.5 flex flex-wrap items-center justify-between gap-2 pt-1">
                            <span className="text-[11.5px] text-text-muted">PIC: {r.pic}</span>
                            <Link href={r.href} className="inline-flex items-center gap-1 text-[12.5px] font-medium text-navy hover:underline">
                                {r.action} <ArrowRight className="h-3.5 w-3.5" />
                            </Link>
                        </div>
                    </li>
                ))}
            </ul>
        </section>
    );
}
