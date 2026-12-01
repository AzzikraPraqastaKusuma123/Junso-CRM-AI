import { useEffect, useId, useRef, useState } from 'react';

/** Satu hasil pencarian area dari ShippingService (provider kurir). */
export type AreaResult = {
    id: string;
    label: string;
    province: string;
    city: string;
    district: string;
    postal_code: string;
};

const field =
    'mt-1 w-full border border-border-subtle bg-surface px-3 py-2 text-sm outline-none focus:border-navy';
const labelClass =
    'text-[11px] font-medium tracking-[0.14em] text-text-muted uppercase';

/**
 * Pencari area alamat: pengguna mengetik nama kecamatan/kota, memilih satu
 * hasil, lalu provinsi/kota/kecamatan/kode pos terisi sekaligus (dijamin
 * dikenali kurir). Memanggil endpoint JSON `account.addresses.areas`.
 *
 * `selected` adalah ringkasan area yang sudah terpilih (untuk mode ubah / setelah
 * memilih) — ditampilkan sebagai field terkunci di bawah kotak cari.
 */
export default function AreaSearch({
    selected,
    onSelect,
    error,
}: {
    selected: {
        province: string;
        city: string;
        district: string;
        postal_code: string;
    };
    onSelect: (area: AreaResult) => void;
    error?: string;
}) {
    const [query, setQuery] = useState('');
    const [results, setResults] = useState<AreaResult[]>([]);
    const [open, setOpen] = useState(false);
    const [loading, setLoading] = useState(false);
    const boxRef = useRef<HTMLDivElement>(null);
    const listId = useId();

    const hasSelection = selected.postal_code !== '';

    // Respons langsung atas input ada di handler (bukan effect): bersihkan hasil
    // saat kata kunci terlalu pendek — menghindari render berantai
    // (lihat react.dev "you might not need an effect").
    const updateQuery = (value: string) => {
        setQuery(value);

        if (value.trim().length < 3) {
            setResults([]);
            setLoading(false);
            setOpen(false);
        } else {
            // Tampilkan indikator segera; fetch sebenarnya berjalan di effect (debounce).
            setLoading(true);
        }
    };

    // Debounce: tunggu jeda ketik sebelum memanggil server (hemat panggilan API).
    // Semua perubahan state ada di callback async (bukan badan effect) agar tidak
    // memicu render berantai; effect hanya menjadwalkan & membatalkan fetch.
    useEffect(() => {
        const term = query.trim();

        if (term.length < 3) {
            return;
        }

        const controller = new AbortController();
        const timer = setTimeout(() => {
            fetch(`/akun/alamat/cari-area?q=${encodeURIComponent(term)}`, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                signal: controller.signal,
            })
                .then((res) => (res.ok ? res.json() : { areas: [] }))
                .then((data: { areas?: AreaResult[] }) => {
                    setResults(data.areas ?? []);
                    setOpen(true);
                })
                .catch(() => {
                    /* dibatalkan / gagal jaringan — biarkan daftar kosong */
                })
                .finally(() => {
                    // Fetch yang dibatalkan (tergantikan keystroke baru) tidak
                    // mematikan indikator milik permintaan terbaru.
                    if (!controller.signal.aborted) {
                        setLoading(false);
                    }
                });
        }, 350);

        return () => {
            controller.abort();
            clearTimeout(timer);
        };
    }, [query]);

    // Tutup dropdown saat klik di luar.
    useEffect(() => {
        const onClick = (e: MouseEvent) => {
            if (boxRef.current && !boxRef.current.contains(e.target as Node)) {
                setOpen(false);
            }
        };
        document.addEventListener('mousedown', onClick);

        return () => document.removeEventListener('mousedown', onClick);
    }, []);

    const choose = (area: AreaResult) => {
        onSelect(area);
        setQuery('');
        setResults([]);
        setOpen(false);
    };

    return (
        <div className="space-y-3">
            <div ref={boxRef} className="relative">
                <label className={labelClass}>
                    Cari Wilayah (Kecamatan / Kota)
                </label>
                <input
                    type="text"
                    value={query}
                    onChange={(e) => updateQuery(e.target.value)}
                    onFocus={() => results.length > 0 && setOpen(true)}
                    placeholder="mis. Gambir Jakarta Pusat"
                    className={field}
                    role="combobox"
                    aria-expanded={open}
                    aria-controls={listId}
                    aria-autocomplete="list"
                />

                {open && (
                    <ul
                        id={listId}
                        className="absolute z-20 mt-1 max-h-60 w-full overflow-auto border border-border-subtle bg-surface shadow-sm"
                    >
                        {loading && (
                            <li className="px-3 py-2 text-sm text-text-muted">
                                Mencari…
                            </li>
                        )}
                        {!loading && results.length === 0 && (
                            <li className="px-3 py-2 text-sm text-text-muted">
                                Tidak ada wilayah cocok. Coba kata kunci lain.
                            </li>
                        )}
                        {!loading &&
                            results.map((area) => (
                                <li key={area.id}>
                                    <button
                                        type="button"
                                        onClick={() => choose(area)}
                                        className="block w-full px-3 py-2 text-left text-sm hover:bg-navy hover:text-white"
                                    >
                                        {area.label}
                                    </button>
                                </li>
                            ))}
                    </ul>
                )}
            </div>

            {hasSelection && (
                <div className="grid gap-3 border border-border-subtle bg-surface-muted p-3 sm:grid-cols-2">
                    <Locked label="Provinsi" value={selected.province} />
                    <Locked label="Kota/Kabupaten" value={selected.city} />
                    <Locked label="Kecamatan" value={selected.district} />
                    <Locked label="Kode Pos" value={selected.postal_code} />
                </div>
            )}

            {error && <p className="text-xs text-red-600">{error}</p>}
        </div>
    );
}

function Locked({ label, value }: { label: string; value: string }) {
    return (
        <div>
            <span className={labelClass}>{label}</span>
            <p className="mt-1 text-sm text-text-primary">{value || '—'}</p>
        </div>
    );
}
