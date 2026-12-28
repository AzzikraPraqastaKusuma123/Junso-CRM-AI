import { distanceMeters, formatDistance } from "@/lib/attendance-geo";

export type StampOffice = {
    lat: number;
    lng: number;
    radius: number;
    address: string | null;
};

export type StampUserPoint = {
    lat: number;
    lng: number;
    accuracy: number;
};

export type PhotoStampData = {
    capturedAt: Date;
    userName: string;
    actionLabel: string;
    office: StampOffice | null;
    userPoint: StampUserPoint | null;
};

export type ZoneSummary = {
    status: "inside" | "edge" | "outside" | "unknown";
    distance: number | null;
    label: string;
    detail: string;
};

export function formatStampTime(date: Date): string {
    const t = date.toLocaleTimeString("id-ID", {
        timeZone: "Asia/Jakarta",
        hour: "2-digit",
        minute: "2-digit",
        second: "2-digit",
        hour12: false,
    });
    return `${t} WIB`;
}

export function formatStampDate(date: Date): string {
    return date.toLocaleDateString("id-ID", {
        timeZone: "Asia/Jakarta",
        weekday: "long",
        day: "numeric",
        month: "long",
        year: "numeric",
    });
}

export function computeZoneSummary(
    office: StampOffice | null,
    userPoint: StampUserPoint | null,
): ZoneSummary {
    if (!office) {
        return {
            status: "unknown",
            distance: null,
            label: "Zona belum diatur",
            detail: userPoint
                ? `GPS ±${Math.round(userPoint.accuracy)} m`
                : "Menunggu lokasi GPS",
        };
    }
    if (!userPoint) {
        return {
            status: "unknown",
            distance: null,
            label: `Radius ${office.radius.toLocaleString("id-ID")} m`,
            detail: "Membaca posisi GPS...",
        };
    }
    const d = distanceMeters(
        office.lat,
        office.lng,
        userPoint.lat,
        userPoint.lng,
    );
    const inside = d <= office.radius;
    const edge = !inside && d <= office.radius + userPoint.accuracy;
    const distText = formatDistance(d);
    const radText = `${office.radius.toLocaleString("id-ID")} m`;
    if (inside) {
        return {
            status: "inside",
            distance: d,
            label: "Dalam Zona",
            detail: `Dalam Zona · ${distText} (Radius ${radText})`,
        };
    }
    if (edge) {
        return {
            status: "edge",
            distance: d,
            label: "Tepi Zona",
            detail: `Tepi Zona · ${distText} (Radius ${radText})`,
        };
    }
    return {
        status: "outside",
        distance: d,
        label: "Di Luar Zona",
        detail: `Di Luar Zona · ${distText} (Radius ${radText})`,
    };
}

/** Proyeksi Web Mercator dari (lat, lng) ke koordinat piksel dunia pada zoom z. */
function projectWorld(lat: number, lng: number, z: number): { x: number; y: number } {
    const sin = Math.sin((lat * Math.PI) / 180);
    const clamped = Math.max(-0.9999, Math.min(0.9999, sin));
    const scale = 256 * Math.pow(2, z);
    const x = ((lng + 180) / 360) * scale;
    const y =
        (0.5 - Math.log((1 + clamped) / (1 - clamped)) / (4 * Math.PI)) * scale;
    return { x, y };
}

function metersPerPixel(lat: number, z: number): number {
    return (156543.03392 * Math.cos((lat * Math.PI) / 180)) / Math.pow(2, z);
}

function chooseMiniMapZoom(
    centerLat: number,
    spanMeters: number,
    boxPx: number,
): number {
    for (let z = 17; z >= 10; z--) {
        const covered = metersPerPixel(centerLat, z) * boxPx * 0.72;
        if (covered >= spanMeters) return z;
    }
    return 10;
}

function loadTile(z: number, x: number, y: number, timeoutMs = 1300): Promise<HTMLImageElement | null> {
    return new Promise((resolve) => {
        const maxTile = Math.pow(2, z);
        if (y < 0 || y >= maxTile) {
            resolve(null);
            return;
        }
        const wrappedX = ((x % maxTile) + maxTile) % maxTile;
        const img = new Image();
        img.crossOrigin = "anonymous";
        let settled = false;
        const done = (result: HTMLImageElement | null) => {
            if (settled) return;
            settled = true;
            window.clearTimeout(timer);
            resolve(result);
        };
        const timer = window.setTimeout(() => done(null), timeoutMs);
        img.onload = () => done(img);
        img.onerror = () => done(null);
        img.src = `https://tile.openstreetmap.org/${z}/${wrappedX}/${y}.png`;
    });
}

function roundRectPath(
    ctx: CanvasRenderingContext2D,
    x: number,
    y: number,
    w: number,
    h: number,
    r: number,
): void {
    const radius = Math.min(r, w / 2, h / 2);
    ctx.beginPath();
    ctx.moveTo(x + radius, y);
    ctx.arcTo(x + w, y, x + w, y + h, radius);
    ctx.arcTo(x + w, y + h, x, y + h, radius);
    ctx.arcTo(x, y + h, x, y, radius);
    ctx.arcTo(x, y, x + w, y, radius);
    ctx.closePath();
}

function truncateText(
    ctx: CanvasRenderingContext2D,
    text: string,
    maxWidth: number,
): string {
    if (ctx.measureText(text).width <= maxWidth) return text;
    let lo = 0;
    let hi = text.length;
    while (lo < hi) {
        const mid = Math.ceil((lo + hi) / 2);
        if (ctx.measureText(`${text.slice(0, mid)}…`).width <= maxWidth) {
            lo = mid;
        } else {
            hi = mid - 1;
        }
    }
    return `${text.slice(0, Math.max(0, lo))}…`;
}

function wrapLines(
    ctx: CanvasRenderingContext2D,
    text: string,
    maxWidth: number,
    maxLines: number,
): string[] {
    const words = text.trim().split(/\s+/).filter(Boolean);
    if (words.length === 0) return [];
    const lines: string[] = [];
    let current = "";
    for (let i = 0; i < words.length; i++) {
        const next = current ? `${current} ${words[i]}` : words[i];
        if (ctx.measureText(next).width <= maxWidth) {
            current = next;
        } else {
            if (lines.length === maxLines - 1) {
                const rest = current
                    ? `${current} ${words.slice(i).join(" ")}`
                    : words.slice(i).join(" ");
                lines.push(truncateText(ctx, rest, maxWidth));
                return lines;
            }
            if (current) lines.push(current);
            current = words[i];
        }
    }
    if (current) lines.push(truncateText(ctx, current, maxWidth));
    return lines.slice(0, maxLines);
}

/**
 * Gambar peta mini 2 titik (Titik 1 Kantor + Radius merah, Titik 2 User biru) ke kanvas.
 * Bila includeOsmTiles true, mencoba memuat tile OpenStreetMap secara CORS-aman dengan fallback grid bersih.
 */
async function drawZoneMiniMap(
    ctx: CanvasRenderingContext2D,
    x: number,
    y: number,
    size: number,
    office: StampOffice | null,
    userPoint: StampUserPoint | null,
    zone: ZoneSummary,
    includeOsmTiles: boolean,
): Promise<void> {
    ctx.save();
    roundRectPath(ctx, x, y, size, size, 8);
    ctx.clip();

    // Latar belakang kartografis terang sebagai fallback aman.
    ctx.fillStyle = "#e8edf4";
    ctx.fillRect(x, y, size, size);

    // Garis grid halus seperti peta.
    ctx.strokeStyle = "rgba(15, 23, 42, 0.08)";
    ctx.lineWidth = 1;
    const step = size / 4;
    for (let i = 1; i < 4; i++) {
        ctx.beginPath();
        ctx.moveTo(x + step * i, y);
        ctx.lineTo(x + step * i, y + size);
        ctx.stroke();
        ctx.beginPath();
        ctx.moveTo(x, y + step * i);
        ctx.lineTo(x + size, y + step * i);
        ctx.stroke();
    }

    const anchor = office ?? userPoint;
    if (anchor) {
        const centerLat =
            office && userPoint
                ? (office.lat + userPoint.lat) / 2
                : anchor.lat;
        const centerLng =
            office && userPoint
                ? (office.lng + userPoint.lng) / 2
                : anchor.lng;
        const dist =
            office && userPoint
                ? distanceMeters(
                      office.lat,
                      office.lng,
                      userPoint.lat,
                      userPoint.lng,
                  )
                : 0;
        const spanMeters = Math.max((office?.radius ?? 150) * 2.5, dist * 1.9, 180);
        const z = chooseMiniMapZoom(centerLat, spanMeters, size);
        const centerWorld = projectWorld(centerLat, centerLng, z);
        const toBox = (lat: number, lng: number) => {
            const p = projectWorld(lat, lng, z);
            return {
                px: x + size / 2 + (p.x - centerWorld.x),
                py: y + size / 2 + (p.y - centerWorld.y),
            };
        };

        if (includeOsmTiles) {
            const minTx = Math.floor((centerWorld.x - size / 2) / 256);
            const maxTx = Math.floor((centerWorld.x + size / 2) / 256);
            const minTy = Math.floor((centerWorld.y - size / 2) / 256);
            const maxTy = Math.floor((centerWorld.y + size / 2) / 256);
            const jobs: Promise<{
                tx: number;
                ty: number;
                img: HTMLImageElement | null;
            }>[] = [];
            for (let tx = minTx; tx <= maxTx; tx++) {
                for (let ty = minTy; ty <= maxTy; ty++) {
                    jobs.push(
                        loadTile(z, tx, ty).then((img) => ({ tx, ty, img })),
                    );
                }
            }
            const loaded = await Promise.all(jobs);
            for (const tile of loaded) {
                if (!tile.img) continue;
                const dx = x + size / 2 + (tile.tx * 256 - centerWorld.x);
                const dy = y + size / 2 + (tile.ty * 256 - centerWorld.y);
                try {
                    ctx.drawImage(tile.img, dx, dy, 256, 256);
                } catch {
                    // Abaikan bila tile gagal digambar.
                }
            }
        }

        const officePx = office ? toBox(office.lat, office.lng) : null;
        const userPx = userPoint ? toBox(userPoint.lat, userPoint.lng) : null;

        // Lingkaran merah radius kantor.
        if (office && officePx) {
            const rPx = Math.max(
                10,
                Math.min(
                    size * 0.44,
                    office.radius / metersPerPixel(office.lat, z),
                ),
            );
            ctx.beginPath();
            ctx.arc(officePx.px, officePx.py, rPx, 0, Math.PI * 2);
            ctx.fillStyle = "rgba(225, 29, 72, 0.22)";
            ctx.fill();
            ctx.lineWidth = 1.8;
            ctx.strokeStyle = "#e11d48";
            ctx.stroke();
        }

        // Garis penghubung putus-putus antara Titik 1 dan Titik 2.
        if (officePx && userPx && dist >= 3) {
            ctx.save();
            ctx.beginPath();
            ctx.setLineDash([4, 3]);
            ctx.moveTo(officePx.px, officePx.py);
            ctx.lineTo(userPx.px, userPx.py);
            ctx.lineWidth = 2;
            ctx.strokeStyle =
                zone.status === "inside"
                    ? "#059669"
                    : zone.status === "edge"
                      ? "#d97706"
                      : "#2563eb";
            ctx.stroke();
            ctx.restore();
        }

        // Titik 1: pin kantor merah.
        if (officePx) {
            ctx.beginPath();
            ctx.arc(officePx.px, officePx.py, 5.5, 0, Math.PI * 2);
            ctx.fillStyle = "#e11d48";
            ctx.fill();
            ctx.lineWidth = 2;
            ctx.strokeStyle = "#ffffff";
            ctx.stroke();
        }

        // Titik 2: titik GPS user biru.
        if (userPx) {
            ctx.beginPath();
            ctx.arc(userPx.px, userPx.py, 9, 0, Math.PI * 2);
            ctx.fillStyle = "rgba(37, 99, 235, 0.28)";
            ctx.fill();
            ctx.beginPath();
            ctx.arc(userPx.px, userPx.py, 5, 0, Math.PI * 2);
            ctx.fillStyle = "#2563eb";
            ctx.fill();
            ctx.lineWidth = 2;
            ctx.strokeStyle = "#ffffff";
            ctx.stroke();
        }
    }

    // Label kecil bawah peta mini.
    const barH = Math.round(size * 0.2);
    ctx.fillStyle = "rgba(9, 16, 58, 0.84)";
    ctx.fillRect(x, y + size - barH, size, barH);
    ctx.fillStyle = "#ffffff";
    ctx.font = `600 ${Math.max(9, Math.round(size * 0.1))}px system-ui, -apple-system, sans-serif`;
    ctx.textAlign = "center";
    ctx.textBaseline = "middle";
    const mapCaption =
        zone.distance !== null
            ? `PETA ZONA · ${formatDistance(zone.distance)}`
            : office
              ? `RADIUS ${office.radius} m`
              : "PETA LOKASI";
    ctx.fillText(
        truncateText(ctx, mapCaption, size - 8),
        x + size / 2,
        y + size - barH / 2,
    );

    ctx.restore();

    // Bingkai tipis peta mini.
    ctx.save();
    roundRectPath(ctx, x, y, size, size, 8);
    ctx.strokeStyle = "rgba(255, 255, 255, 0.35)";
    ctx.lineWidth = 1.25;
    ctx.stroke();
    ctx.restore();
}

/**
 * Gambar bilah stempel permanen di bagian bawah foto absen:
 * Peta mini zona 2 titik, jam server WIB, hari & tanggal, status zona & jarak, alamat, dan koordinat GPS.
 * Catatan: tidak menuliskan teks plang wajib secara mentah agar AI tetap menilai plang fisik asli di latar foto.
 */
async function paintStamp(
    ctx: CanvasRenderingContext2D,
    w: number,
    h: number,
    data: PhotoStampData,
    includeOsmTiles: boolean,
): Promise<void> {
    const zone = computeZoneSummary(data.office, data.userPoint);
    const pad = Math.round(Math.max(10, Math.min(20, w * 0.024)));
    const innerPad = Math.round(Math.max(10, Math.min(16, w * 0.018)));
    const mapSize = Math.round(Math.max(88, Math.min(132, w * 0.18)));
    const panelW = w - pad * 2;
    const panelH = mapSize + innerPad * 2;
    const panelX = pad;
    const panelY = h - pad - panelH;

    // Panel stempel gelap transparan bergaya profesional.
    ctx.save();
    roundRectPath(ctx, panelX, panelY, panelW, panelH, 12);
    ctx.fillStyle = "rgba(9, 16, 58, 0.82)";
    ctx.fill();
    ctx.strokeStyle = "rgba(255, 255, 255, 0.2)";
    ctx.lineWidth = 1;
    ctx.stroke();

    // Garis aksen emas tipis di sisi kiri panel.
    ctx.fillStyle = "#F2B544";
    roundRectPath(ctx, panelX, panelY + 12, 3.5, panelH - 24, 2);
    ctx.fill();
    ctx.restore();

    // Peta mini zona 2 titik di sisi kiri.
    const mapX = panelX + innerPad + 2;
    const mapY = panelY + innerPad;
    await drawZoneMiniMap(
        ctx,
        mapX,
        mapY,
        mapSize,
        data.office,
        data.userPoint,
        zone,
        includeOsmTiles,
    );

    // Kolom teks di sisi kanan peta mini.
    const textX = mapX + mapSize + Math.round(innerPad * 0.9);
    const textW = Math.max(120, panelX + panelW - innerPad - textX);
    const scale = Math.max(0.76, Math.min(1.06, w / 860));
    const fontFamily = "system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif";

    ctx.save();
    ctx.textAlign = "left";
    ctx.textBaseline = "top";

    let cursorY = mapY - 1;

    // Baris 1: Jam besar WIB + penanda LIVE FOTO.
    const timeText = formatStampTime(data.capturedAt);
    const timeFontPx = Math.round(24 * scale);
    ctx.font = `700 ${timeFontPx}px ${fontFamily}`;
    ctx.fillStyle = "#ffffff";
    ctx.fillText(timeText, textX, cursorY);

    const timeWidth = ctx.measureText(timeText).width;
    const tagFontPx = Math.round(11 * scale);
    ctx.font = `700 ${tagFontPx}px ${fontFamily}`;
    const liveLabel = `LIVE · ${data.actionLabel.toUpperCase()}`;
    const tagX = textX + timeWidth + Math.round(10 * scale);
    if (tagX + 70 < panelX + panelW - innerPad) {
        const maxTagW = panelX + panelW - innerPad - tagX;
        const badgeText = truncateText(ctx, liveLabel, maxTagW - 14);
        const bw = ctx.measureText(badgeText).width + 14;
        const bh = Math.round(18 * scale);
        const by = cursorY + Math.round((timeFontPx - bh) / 2);
        roundRectPath(ctx, tagX, by, bw, bh, 4);
        ctx.fillStyle = "rgba(242, 181, 68, 0.2)";
        ctx.fill();
        ctx.strokeStyle = "rgba(242, 181, 68, 0.55)";
        ctx.lineWidth = 1;
        ctx.stroke();
        ctx.fillStyle = "#F2B544";
        ctx.fillText(badgeText, tagX + 7, by + Math.round(3.5 * scale));
    }

    cursorY += Math.round(timeFontPx + 4 * scale);

    // Baris 2: Hari dan tanggal lengkap.
    const dateFontPx = Math.round(13.5 * scale);
    ctx.font = `600 ${dateFontPx}px ${fontFamily}`;
    ctx.fillStyle = "rgba(255, 255, 255, 0.94)";
    ctx.fillText(
        truncateText(ctx, formatStampDate(data.capturedAt), textW),
        textX,
        cursorY,
    );
    cursorY += Math.round(dateFontPx + 5 * scale);

    // Baris 3: Status zona + jarak (dengan titik indikator warna).
    const zoneFontPx = Math.round(12.5 * scale);
    const dotColor =
        zone.status === "inside"
            ? "#34d399"
            : zone.status === "edge"
              ? "#fbbf24"
              : zone.status === "outside"
                ? "#fb7185"
                : "#94a3b8";
    ctx.beginPath();
    ctx.arc(textX + 4, cursorY + Math.round(zoneFontPx * 0.55), 4, 0, Math.PI * 2);
    ctx.fillStyle = dotColor;
    ctx.fill();

    ctx.font = `600 ${zoneFontPx}px ${fontFamily}`;
    ctx.fillStyle = "#e2e8f0";
    ctx.fillText(
        truncateText(ctx, `Zona Kantor · ${zone.detail}`, textW - 14),
        textX + 13,
        cursorY,
    );
    cursorY += Math.round(zoneFontPx + 4 * scale);

    // Baris 4: Alamat kantor (hingga 2 baris bila cukup ruang).
    const metaFontPx = Math.round(11.5 * scale);
    ctx.font = `400 ${metaFontPx}px ${fontFamily}`;
    ctx.fillStyle = "rgba(226, 232, 240, 0.86)";
    const addr = (data.office?.address ?? "").trim();
    const bottomLimit = mapY + mapSize - Math.round(metaFontPx + 3 * scale);
    if (addr) {
        const maxAddrLines = cursorY + (metaFontPx + 4) * 2 <= bottomLimit ? 2 : 1;
        const lines = wrapLines(ctx, addr, textW, maxAddrLines);
        for (const line of lines) {
            ctx.fillText(line, textX, cursorY);
            cursorY += Math.round(metaFontPx + 3 * scale);
        }
    }

    // Baris 5 (paling bawah): Koordinat GPS + akurasi + nama karyawan.
    const coordText = data.userPoint
        ? `${data.userPoint.lat.toFixed(6)}, ${data.userPoint.lng.toFixed(6)} (±${Math.round(data.userPoint.accuracy)} m)`
        : "GPS belum terbaca";
    const footerLine = `${coordText} · ${data.userName} · JUNSO`;
    ctx.font = `500 ${Math.round(11 * scale)}px ${fontFamily}`;
    ctx.fillStyle = "rgba(203, 213, 225, 0.85)";
    ctx.fillText(
        truncateText(ctx, footerLine, textW),
        textX,
        Math.min(cursorY + 1, mapY + mapSize - Math.round(12 * scale)),
    );

    ctx.restore();
}

/**
 * Ambil satu frame live dari video kamera, bubuhkan stempel waktu + peta zona 2 titik,
 * dan kembalikan JPEG Blob. Aman terhadap kendala CORS tile OSM (otomatis fallback ke peta vektor bersih).
 */
export async function captureStampedPhoto(
    video: HTMLVideoElement,
    stamp: PhotoStampData | null,
    maxWidth = 960,
    quality = 0.8,
): Promise<Blob | null> {
    if (video.videoWidth === 0 || video.videoHeight === 0) return null;
    const scale = Math.min(1, maxWidth / video.videoWidth);
    const width = Math.round(video.videoWidth * scale);
    const height = Math.round(video.videoHeight * scale);

    const render = async (includeOsmTiles: boolean): Promise<Blob | null> => {
        const canvas = document.createElement("canvas");
        canvas.width = width;
        canvas.height = height;
        const ctx = canvas.getContext("2d");
        if (!ctx) return null;
        ctx.drawImage(video, 0, 0, width, height);
        if (stamp) {
            await paintStamp(ctx, width, height, stamp, includeOsmTiles);
        }
        return await new Promise<Blob | null>((resolve, reject) => {
            try {
                canvas.toBlob((blob) => resolve(blob), "image/jpeg", quality);
            } catch (err) {
                reject(err);
            }
        });
    };

    try {
        return await render(true);
    } catch {
        // Fallback aman bila tile OSM memicu taint canvas pada browser tertentu.
        return await render(false);
    }
}
