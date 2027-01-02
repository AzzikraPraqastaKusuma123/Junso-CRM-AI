/**
 * Studio Editor AI hanya untuk komputer: timeline, potong klip, dan ekspor video butuh layar lebar,
 * mouse, dan keyboard. Semua tombol menuju editor memakai /editor/buka, jadi satu penjaga di sini
 * menangkap menu samping, tombol AI Marketing Konten, dan tombol produksi sekaligus.
 *
 * Hanya HP, tablet, aplikasi HP NOT, dan mode responsif HP di DevTools yang dihentikan dengan pemberitahuan.
 * Di laptop dan komputer, tombol tetap langsung membuka Studio.
 */

const EDITOR_PATH = "/editor/buka";
/** Lebar di bawah ini dianggap layar HP, termasuk mode responsif HP di DevTools. */
const PHONE_WIDTH = 768;

export function isPhoneDevice(): boolean {
    const hasFinePointer = window.matchMedia("(any-pointer: fine)").matches;
    const touchOnly =
        window.matchMedia("(pointer: coarse)").matches && !hasFinePointer;
    const phone = /Android|iPhone|iPad|iPod|Mobile/i.test(navigator.userAgent);
    return touchOnly || phone || (!hasFinePointer && window.innerWidth < PHONE_WIDTH);
}

const ICON_MONITOR = `<svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="3" width="20" height="14" rx="2"/><path d="M8 21h8M12 17v4"/></svg>`;

function copyText(text: string): Promise<boolean> {
    if (navigator.clipboard?.writeText) {
        return navigator.clipboard
            .writeText(text)
            .then(() => true)
            .catch(() => fallbackCopy(text));
    }
    return Promise.resolve(fallbackCopy(text));
}

function fallbackCopy(text: string): boolean {
    const area = document.createElement("textarea");
    area.value = text;
    area.setAttribute("readonly", "");
    area.style.position = "fixed";
    area.style.opacity = "0";
    document.body.appendChild(area);
    area.select();
    let ok = false;
    try {
        ok = document.execCommand("copy");
    } catch {
        ok = false;
    }
    area.remove();
    return ok;
}

function el<K extends keyof HTMLElementTagNameMap>(
    tag: K,
    className: string,
    text?: string,
): HTMLElementTagNameMap[K] {
    const node = document.createElement(tag);
    node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
}

let open: HTMLElement | null = null;

function showNotice(link: string) {
    open?.remove();
    const previousFocus = document.activeElement as HTMLElement | null;

    const backdrop = el(
        "div",
        "fixed inset-0 z-[9999] flex items-end justify-center bg-slate-950/60 p-3 backdrop-blur-sm sm:items-center sm:p-6",
    );
    const card = el(
        "div",
        "w-full max-w-md rounded-2xl bg-white p-5 shadow-2xl ring-1 ring-black/5 sm:p-6",
    );
    card.setAttribute("role", "dialog");
    card.setAttribute("aria-modal", "true");
    card.setAttribute("aria-labelledby", "editor-guard-title");

    const icon = el(
        "div",
        "flex h-12 w-12 items-center justify-center rounded-xl bg-navy/10 text-navy",
    );
    icon.innerHTML = ICON_MONITOR;

    const title = el(
        "h2",
        "mt-4 text-[17px] font-semibold text-text-primary",
        "Studio Editor AI hanya bisa di komputer",
    );
    title.id = "editor-guard-title";

    const body = el(
        "p",
        "mt-1.5 text-sm leading-relaxed text-text-muted",
        "Mengedit video butuh layar lebar, mouse, dan keyboard supaya timeline, potong klip, dan ekspor video berjalan lancar. Fitur ini tidak tersedia di HP. Buka dari laptop atau komputer dengan Chrome atau Edge.",
    );

    card.append(icon, title, body);

    const steps = el(
        "ol",
        "mt-4 space-y-2 rounded-xl bg-surface-muted p-3.5 text-[13px] text-text-secondary",
    );
    [
        "Buka CRM di laptop atau komputer.",
        "Masuk dengan akun yang sama.",
        "Klik menu Studio Editor AI, atau buka link yang Anda salin.",
    ].forEach((text, i) => {
        const li = el("li", "flex gap-2.5");
        const n = el(
            "span",
            "flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-navy text-[11px] font-semibold text-white",
            String(i + 1),
        );
        li.append(n, el("span", "", text));
        steps.appendChild(li);
    });
    card.appendChild(steps);

    const actions = el("div", "mt-5 flex flex-col gap-2 sm:flex-row-reverse");
    const primary = el(
        "button",
        "inline-flex flex-1 items-center justify-center rounded-lg bg-navy px-4 py-2.5 text-sm font-semibold text-white hover:bg-navy-hover",
        "Salin link untuk komputer",
    );
    primary.type = "button";
    const secondary = el(
        "button",
        "inline-flex flex-1 items-center justify-center rounded-lg border border-border-subtle px-4 py-2.5 text-sm font-semibold text-text-secondary hover:bg-surface-muted",
        "Mengerti",
    );
    secondary.type = "button";
    actions.append(primary, secondary);
    card.appendChild(actions);

    const close = () => {
        backdrop.remove();
        document.removeEventListener("keydown", onKey, true);
        if (open === backdrop) open = null;
        previousFocus?.focus?.();
    };
    const onKey = (e: KeyboardEvent) => {
        if (e.key === "Escape") {
            e.preventDefault();
            close();
        }
    };

    primary.addEventListener("click", () => {
        void copyText(link).then((ok) => {
            primary.textContent = ok
                ? "Link tersalin"
                : "Gagal menyalin, buka CRM di komputer";
            window.setTimeout(() => {
                primary.textContent = "Salin link untuk komputer";
            }, 2500);
        });
    });
    secondary.addEventListener("click", close);
    backdrop.addEventListener("click", (e) => {
        if (e.target === backdrop) close();
    });
    document.addEventListener("keydown", onKey, true);

    backdrop.appendChild(card);
    document.body.appendChild(backdrop);
    open = backdrop;
    primary.focus();
}

/** Pasang sekali saat aplikasi dimuat. */
export function installEditorDeviceGuard() {
    if (typeof window === "undefined") return;
    document.addEventListener(
        "click",
        (e) => {
            if (
                e.defaultPrevented ||
                e.button !== 0 ||
                e.metaKey ||
                e.ctrlKey ||
                e.shiftKey ||
                e.altKey
            )
                return;
            const anchor = (e.target as Element | null)?.closest?.(
                "a[href]",
            ) as HTMLAnchorElement | null;
            if (!anchor) return;
            let url: URL;
            try {
                url = new URL(anchor.href, window.location.href);
            } catch {
                return;
            }
            if (
                url.origin !== window.location.origin ||
                url.pathname !== EDITOR_PATH
            )
                return;
            if (!isPhoneDevice()) return;
            e.preventDefault();
            e.stopImmediatePropagation();
            showNotice(url.href);
        },
        true,
    );
}
