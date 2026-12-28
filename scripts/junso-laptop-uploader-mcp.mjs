#!/usr/bin/env node
/**
 * Jembatan MCP lokal ringan untuk Claude Desktop di laptop Windows:
 * Membaca daftar video/foto/audio HANYA dari folder yang diizinkan (default: Videos & Downloads)
 * lalu mengunggahnya secara otomatis (chunk 2 MB) ke Studio Editor AI di https://crm.junso.id.
 *
 * Tanpa dependency npm eksternal (murni Node.js 18+ bawaan).
 */

import crypto from "node:crypto";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import readline from "node:readline";
import { execFileSync } from "node:child_process";

const PROTOCOL_VERSIONS = ["2025-11-25", "2025-06-18", "2025-03-26", "2024-11-05"];
const CHUNK_BYTES = 2 * 1024 * 1024; // 2 MB per potongan (aman di bawah batas 4 MB server)
const MAX_FILE_BYTES = 200 * 1024 * 1024; // 200 MB per file

const EXT_KIND = new Map([
    [".mp4", "video"],
    [".mov", "video"],
    [".webm", "video"],
    [".m4v", "video"],
    [".jpg", "image"],
    [".jpeg", "image"],
    [".png", "image"],
    [".webp", "image"],
    [".gif", "image"],
    [".mp3", "audio"],
    [".m4a", "audio"],
    [".wav", "audio"],
    [".ogg", "audio"],
    [".aac", "audio"],
]);

const ENV_FILE =
    process.env.JUNSO_UPLOADER_ENV ||
    path.join(os.homedir(), ".junso-studio-uploader.env");

function loadConfig() {
    const fileCfg = {};
    try {
        if (fs.existsSync(ENV_FILE)) {
            const raw = fs.readFileSync(ENV_FILE, "utf8");
            for (const line of raw.split(/\r?\n/)) {
                const trimmed = line.trim();
                if (!trimmed || trimmed.startsWith("#")) continue;
                const eq = trimmed.indexOf("=");
                if (eq < 1) continue;
                const k = trimmed.slice(0, eq).trim();
                let v = trimmed.slice(eq + 1).trim();
                if (
                    (v.startsWith('"') && v.endsWith('"')) ||
                    (v.startsWith("'") && v.endsWith("'"))
                ) {
                    v = v.slice(1, -1);
                }
                fileCfg[k] = v;
            }
        }
    } catch {
        // Gunakan fallback env process jika gagal baca file.
    }

    const crmUrl = (
        process.env.JUNSO_CRM_URL ||
        fileCfg.JUNSO_CRM_URL ||
        "https://crm.junso.id"
    )
        .trim()
        .replace(/\/+$/, "");

    const studioKey = (
        process.env.JUNSO_STUDIO_KEY ||
        fileCfg.JUNSO_STUDIO_KEY ||
        ""
    ).trim();

    const rawDirs = (
        process.env.JUNSO_ALLOWED_DIRS ||
        fileCfg.JUNSO_ALLOWED_DIRS ||
        `${path.join(os.homedir(), "Videos")};${path.join(os.homedir(), "Downloads")}`
    ).trim();

    const allowedDirs = [];
    for (const d of rawDirs.split(";")) {
        const clean = d.trim();
        if (!clean) continue;
        try {
            if (fs.existsSync(clean) && fs.statSync(clean).isDirectory()) {
                allowedDirs.push(fs.realpathSync(clean));
            }
        } catch {
            // Abaikan folder yang tidak ada.
        }
    }

    return { crmUrl, studioKey, allowedDirs };
}

function isInsideDir(targetReal, rootReal) {
    const normTarget = process.platform === "win32" ? targetReal.toLowerCase() : targetReal;
    const normRoot = process.platform === "win32" ? rootReal.toLowerCase() : rootReal;
    const prefix = normRoot.endsWith(path.sep) ? normRoot : normRoot + path.sep;
    return normTarget === normRoot || normTarget.startsWith(prefix);
}

function scanMediaFiles(roots, maxDepth = 2) {
    const results = [];
    const seen = new Set();

    function walk(dir, rootLabel, depth) {
        let entries;
        try {
            entries = fs.readdirSync(dir, { withFileTypes: true });
        } catch {
            return;
        }
        for (const entry of entries) {
            if (entry.name.startsWith(".")) continue;
            const full = path.join(dir, entry.name);
            if (entry.isDirectory()) {
                if (depth < maxDepth) {
                    walk(full, rootLabel, depth + 1);
                }
                continue;
            }
            if (!entry.isFile()) continue;
            const ext = path.extname(entry.name).toLowerCase();
            const kind = EXT_KIND.get(ext);
            if (!kind) continue;
            try {
                const real = fs.realpathSync(full);
                if (seen.has(real.toLowerCase())) continue;
                if (!roots.some((r) => isInsideDir(real, r))) continue;
                const st = fs.statSync(real);
                if (st.size <= 0) continue;
                seen.add(real.toLowerCase());
                results.push({
                    nama: entry.name,
                    folder: rootLabel,
                    file_path: real,
                    jenis: kind,
                    ukuran_mb: Number((st.size / 1048576).toFixed(2)),
                    size_bytes: st.size,
                    terlalu_besar: st.size > MAX_FILE_BYTES,
                    diubah_ms: st.mtimeMs,
                    diubah_wib: new Date(st.mtimeMs).toLocaleString("id-ID", {
                        timeZone: "Asia/Jakarta",
                        dateStyle: "medium",
                        timeStyle: "short",
                    }),
                });
            } catch {
                // Lewati file yang terkunci/tidak terbaca.
            }
        }
    }

    for (const root of roots) {
        walk(root, path.basename(root), 0);
    }
    results.sort((a, b) => b.diubah_ms - a.diubah_ms);
    return results;
}

function resolveAllowedFile(requestedPath, allowedDirs) {
    const input = String(requestedPath || "").trim();
    if (!input) {
        throw new Error("Parameter file_path wajib diisi.");
    }

    // 1. Jika path absolut/relatif langsung ada di salah satu folder yang diizinkan
    let candidate = null;
    if (path.isAbsolute(input) && fs.existsSync(input)) {
        candidate = input;
    } else {
        for (const dir of allowedDirs) {
            const joined = path.join(dir, input);
            if (fs.existsSync(joined)) {
                candidate = joined;
                break;
            }
        }
        // 2. Fallback: cari berdasarkan nama file persis di dalam folder yang diizinkan
        if (!candidate) {
            const lower = input.toLowerCase();
            const all = scanMediaFiles(allowedDirs, 2);
            const exact = all.find((f) => f.nama.toLowerCase() === lower);
            if (exact) {
                candidate = exact.file_path;
            }
        }
    }

    if (!candidate) {
        throw new Error(
            `File "${input}" tidak ditemukan di folder yang diizinkan (${allowedDirs.join(", ")}). Panggil daftar_file_laptop dulu untuk melihat nama file yang tepat.`
        );
    }

    const real = fs.realpathSync(candidate);
    if (!allowedDirs.some((r) => isInsideDir(real, r))) {
        throw new Error(
            "Akses ditolak: file berada di luar folder yang diizinkan (Videos dan Downloads)."
        );
    }

    const st = fs.statSync(real);
    if (!st.isFile() || st.size <= 0) {
        throw new Error("Target bukan file media yang valid atau ukurannya 0 byte.");
    }
    if (st.size > MAX_FILE_BYTES) {
        throw new Error(
            `Ukuran file ${(st.size / 1048576).toFixed(1)} MB melebihi batas maksimal 200 MB.`
        );
    }

    const ext = path.extname(real).toLowerCase();
    const kind = EXT_KIND.get(ext);
    if (!kind) {
        throw new Error(
            `Tipe file "${ext}" tidak didukung. Hanya video (mp4/mov/webm/m4v), foto (jpg/png/webp/gif), atau audio (mp3/m4a/wav/ogg/aac).`
        );
    }

    return { real, name: path.basename(real), size: st.size, kind };
}

function probeMedia(filePath, kind) {
    if (kind === "image") {
        return { duration: 3, width: 0, height: 0 };
    }
    try {
        const out = execFileSync(
            "ffprobe",
            [
                "-v",
                "error",
                "-show_entries",
                "format=duration:stream=width,height,codec_type",
                "-of",
                "json",
                filePath,
            ],
            { encoding: "utf8", timeout: 15000, windowsHide: true }
        );
        const json = JSON.parse(out);
        const duration = Number(json?.format?.duration || 0);
        const vStream = (json?.streams || []).find(
            (s) => s.codec_type === "video"
        );
        return {
            duration: Number.isFinite(duration) && duration > 0 ? Number(duration.toFixed(3)) : 0,
            width: Number(vStream?.width || 0),
            height: Number(vStream?.height || 0),
        };
    } catch {
        return { duration: 0, width: 0, height: 0 };
    }
}

async function uploadToStudio({
    crmUrl,
    studioKey,
    projectId,
    fileInfo,
    meta,
}) {
    if (!studioKey) {
        throw new Error(
            `JUNSO_STUDIO_KEY belum diisi di ${ENV_FILE}. Buka ${crmUrl}/studio/claude, klik "Pakai kunci, cara lain", salin kunci (jse_...), lalu tempel ke JUNSO_STUDIO_KEY= di file tersebut.`
        );
    }

    const assetId = crypto
        .randomBytes(8)
        .toString("hex")
        .toLowerCase(); // 16 hex chars, cocok pola /^[a-z0-9]{4,40}$/
    const totalChunks = Math.max(1, Math.ceil(fileInfo.size / CHUNK_BYTES));
    const fd = fs.openSync(fileInfo.real, "r");
    let lastJson = null;

    try {
        for (let i = 0; i < totalChunks; i++) {
            const offset = i * CHUNK_BYTES;
            const len = Math.min(CHUNK_BYTES, fileInfo.size - offset);
            const buf = Buffer.allocUnsafe(len);
            fs.readSync(fd, buf, 0, len, offset);

            let sent = false;
            let lastErr = null;
            for (let attempt = 1; attempt <= 3; attempt++) {
                try {
                    const form = new FormData();
                    form.append("proyek_id", projectId);
                    form.append("asset_id", assetId);
                    form.append("index", String(i));
                    form.append("total", String(totalChunks));
                    form.append("size", String(fileInfo.size));
                    form.append("name", fileInfo.name);
                    form.append("kind", fileInfo.kind);
                    form.append("attach", "1");
                    if (meta.duration > 0) {
                        form.append("duration", String(meta.duration));
                    }
                    if (meta.width > 0) {
                        form.append("width", String(meta.width));
                    }
                    if (meta.height > 0) {
                        form.append("height", String(meta.height));
                    }
                    form.append(
                        "chunk",
                        new Blob([buf], { type: "application/octet-stream" }),
                        `chunk-${i}.bin`
                    );

                    const res = await fetch(`${crmUrl}/studio/mcp/media/chunk`, {
                        method: "POST",
                        headers: {
                            Authorization: `Bearer ${studioKey}`,
                            Accept: "application/json",
                        },
                        body: form,
                    });
                    const text = await res.text();
                    let body = {};
                    try {
                        body = JSON.parse(text);
                    } catch {
                        body = { message: text.slice(0, 200) };
                    }
                    if (!res.ok) {
                        const msg =
                            body?.message ||
                            `Server menolak potongan ${i + 1}/${totalChunks} (HTTP ${res.status}).`;
                        // Jangan retry jika error 401/403/404/422
                        if (res.status >= 400 && res.status < 500 && res.status !== 408 && res.status !== 429) {
                            throw new Error(msg);
                        }
                        throw new Error(msg);
                    }
                    lastJson = body;
                    sent = true;
                    break;
                } catch (err) {
                    lastErr = err;
                    if (
                        attempt < 3 &&
                        !/HTTP 401|HTTP 403|HTTP 404|HTTP 422|tidak valid|tidak ditemukan|bukan milik|lebih dari/i.test(
                            String(err?.message || "")
                        )
                    ) {
                        await new Promise((r) => setTimeout(r, 1200 * attempt));
                        continue;
                    }
                    break;
                }
            }
            if (!sent) {
                throw lastErr || new Error("Gagal mengunggah file ke server CRM.");
            }
        }
    } finally {
        fs.closeSync(fd);
    }

    return lastJson;
}

async function callRemotePlaceMedia({
    crmUrl,
    studioKey,
    projectId,
    mediaId,
    startSec,
    durationSec,
}) {
    const args = {
        proyek_id: projectId,
        media_id: mediaId,
    };
    if (typeof startSec === "number" && Number.isFinite(startSec) && startSec >= 0) {
        args.mulai_detik = startSec;
    }
    if (
        typeof durationSec === "number" &&
        Number.isFinite(durationSec) &&
        durationSec >= 0.1
    ) {
        args.durasi_detik = durationSec;
    }

    const res = await fetch(`${crmUrl}/studio/mcp`, {
        method: "POST",
        headers: {
            Authorization: `Bearer ${studioKey}`,
            "Content-Type": "application/json",
            Accept: "application/json",
        },
        body: JSON.stringify({
            jsonrpc: "2.0",
            id: 1,
            method: "tools/call",
            params: { name: "pasang_media", arguments: args },
        }),
    });
    const json = await res.json().catch(() => null);
    const text = json?.result?.content?.[0]?.text;
    const isErr = Boolean(json?.result?.isError) || !res.ok;
    if (isErr) {
        return { ok: false, error: text || `HTTP ${res.status}` };
    }
    try {
        return { ok: true, data: JSON.parse(text) };
    } catch {
        return { ok: true, data: text };
    }
}

const TOOLS = [
    {
        name: "daftar_file_laptop",
        title: "Lihat daftar video, foto, dan audio di laptop",
        description:
            "Menampilkan daftar file video, foto, dan audio terbaru di folder Videos dan Downloads laptop pengguna (termasuk subfolder hingga 2 tingkat). Gunakan sebelum memanggil unggah_file_laptop_ke_studio.",
        inputSchema: {
            type: "object",
            properties: {
                folder: {
                    type: "string",
                    enum: ["semua", "videos", "downloads"],
                    description: 'Pilih "semua", "videos", atau "downloads". Default "semua".',
                },
                cari: {
                    type: "string",
                    description: "Kata kunci nama file (opsional).",
                },
                batas: {
                    type: "integer",
                    minimum: 1,
                    maximum: 50,
                    description: "Jumlah maksimal file terbaru yang ditampilkan (default 20).",
                },
            },
        },
        annotations: { readOnlyHint: true, destructiveHint: false, openWorldHint: false },
    },
    {
        name: "unggah_file_laptop_ke_studio",
        title: "Unggah otomatis file laptop ke Studio Editor AI",
        description:
            "Mengunggah file video, foto, atau audio langsung dari folder Videos/Downloads laptop pengguna ke Media proyek Studio Editor AI di crm.junso.id tanpa perlu membuka browser. Durasi dan resolusi otomatis dibaca via ffprobe. Bisa langsung dipasang ke timeline bila pasang_ke_timeline bernilai true.",
        inputSchema: {
            type: "object",
            properties: {
                proyek_id: {
                    type: "string",
                    description: "ID proyek Studio (ULID 26 karakter) atau link proyek lengkap dari daftar_proyek / buat_proyek_kosong / buat_proyek_video.",
                },
                file_path: {
                    type: "string",
                    description: "Path lengkap atau nama file dari hasil daftar_file_laptop.",
                },
                pasang_ke_timeline: {
                    type: "boolean",
                    description: "Jika true, file langsung dipasang otomatis ke timeline setelah selesai diunggah.",
                },
                mulai_detik: {
                    type: "number",
                    minimum: 0,
                    description: "Detik mulai di timeline bila pasang_ke_timeline true (default 0).",
                },
                durasi_detik: {
                    type: "number",
                    minimum: 0.1,
                    description: "Durasi klip di timeline (opsional, kosong berarti panjang penuh).",
                },
            },
            required: ["proyek_id", "file_path"],
        },
        annotations: { readOnlyHint: false, destructiveHint: false, openWorldHint: false },
    },
];

async function handleToolCall(name, args) {
    const cfg = loadConfig();
    if (cfg.allowedDirs.length === 0) {
        throw new Error(
            "Tidak ada folder laptop yang valid di JUNSO_ALLOWED_DIRS."
        );
    }

    if (name === "daftar_file_laptop") {
        const folderFilter = String(args?.folder || "semua").toLowerCase();
        const cari = String(args?.cari || "").trim().toLowerCase();
        const batas = Math.min(50, Math.max(1, Number(args?.batas || 20)));

        let roots = cfg.allowedDirs;
        if (folderFilter === "videos") {
            roots = cfg.allowedDirs.filter((d) =>
                path.basename(d).toLowerCase().includes("video")
            );
        } else if (folderFilter === "downloads") {
            roots = cfg.allowedDirs.filter((d) =>
                path.basename(d).toLowerCase().includes("download")
            );
        }
        if (roots.length === 0) roots = cfg.allowedDirs;

        let files = scanMediaFiles(roots, 2);
        if (cari) {
            files = files.filter(
                (f) =>
                    f.nama.toLowerCase().includes(cari) ||
                    f.file_path.toLowerCase().includes(cari)
            );
        }

        return {
            folder_diizinkan: cfg.allowedDirs,
            kunci_studio_siap: cfg.studioKey !== "",
            total_ditemukan: files.length,
            files: files.slice(0, batas).map(({ diubah_ms, size_bytes, ...rest }) => rest),
        };
    }

    if (name === "unggah_file_laptop_ke_studio") {
        const projectId = String(args?.proyek_id || "").trim();
        if (!projectId) {
            throw new Error("proyek_id wajib diisi.");
        }
        const fileInfo = resolveAllowedFile(args?.file_path, cfg.allowedDirs);
        const meta = probeMedia(fileInfo.real, fileInfo.kind);
        const uploaded = await uploadToStudio({
            crmUrl: cfg.crmUrl,
            studioKey: cfg.studioKey,
            projectId,
            fileInfo,
            meta,
        });

        const asset = uploaded?.asset || {};
        const result = {
            ok: true,
            proyek_id: projectId,
            media_id: asset.id || null,
            nama: asset.name || fileInfo.name,
            jenis: asset.kind || fileInfo.kind,
            ukuran_mb: Number((fileInfo.size / 1048576).toFixed(2)),
            durasi_detik: asset.duration ?? meta.duration,
            resolusi:
                meta.width > 0 && meta.height > 0
                    ? `${meta.width}x${meta.height}`
                    : null,
            di_server: true,
        };

        if (args?.pasang_ke_timeline && asset.id) {
            const placed = await callRemotePlaceMedia({
                crmUrl: cfg.crmUrl,
                studioKey: cfg.studioKey,
                projectId,
                mediaId: asset.id,
                startSec:
                    typeof args.mulai_detik === "number" ? args.mulai_detik : 0,
                durationSec:
                    typeof args.durasi_detik === "number"
                        ? args.durasi_detik
                        : undefined,
            });
            result.dipasang_di_timeline = placed.ok;
            if (placed.ok) {
                result.timeline = placed.data;
            } else {
                result.catatan_timeline = `File sudah diunggah ke server, tetapi gagal dipasang otomatis (${placed.error}). Panggil pasang_media secara terpisah.`;
            }
        }

        return result;
    }

    throw new Error(`Alat ${name} tidak dikenal.`);
}

function send(obj) {
    process.stdout.write(JSON.stringify(obj) + "\n");
}

async function handleMessage(msg) {
    if (!msg || typeof msg !== "object") return;
    const isNotification = !Object.prototype.hasOwnProperty.call(msg, "id");
    const id = msg.id ?? null;
    const method = String(msg.method || "");
    const params = msg.params && typeof msg.params === "object" ? msg.params : {};

    if (isNotification) return;

    if (method === "initialize") {
        const asked = String(params.protocolVersion || "");
        send({
            jsonrpc: "2.0",
            id,
            result: {
                protocolVersion: PROTOCOL_VERSIONS.includes(asked)
                    ? asked
                    : PROTOCOL_VERSIONS[1],
                capabilities: { tools: { listChanged: false } },
                serverInfo: {
                    name: "junso-laptop-uploader",
                    title: "Junso Auto-Upload Video Laptop",
                    version: "1.0.0",
                },
                instructions:
                    "Alat lokal di laptop pengguna untuk membaca daftar file video/foto/audio di folder Videos dan Downloads lalu mengunggahnya otomatis ke Studio Editor AI di crm.junso.id. Selalu panggil daftar_file_laptop dulu jika nama file belum pasti, lalu unggah_file_laptop_ke_studio dengan proyek_id dari Junso Studio Editor AI.",
            },
        });
        return;
    }

    if (method === "ping") {
        send({ jsonrpc: "2.0", id, result: {} });
        return;
    }

    if (method === "tools/list") {
        send({ jsonrpc: "2.0", id, result: { tools: TOOLS } });
        return;
    }

    if (method === "resources/list") {
        send({ jsonrpc: "2.0", id, result: { resources: [] } });
        return;
    }

    if (method === "prompts/list") {
        send({ jsonrpc: "2.0", id, result: { prompts: [] } });
        return;
    }

    if (method === "tools/call") {
        const toolName = String(params.name || "");
        const toolArgs =
            params.arguments && typeof params.arguments === "object"
                ? params.arguments
                : {};
        try {
            const data = await handleToolCall(toolName, toolArgs);
            send({
                jsonrpc: "2.0",
                id,
                result: {
                    content: [
                        { type: "text", text: JSON.stringify(data, null, 2) },
                    ],
                    isError: false,
                },
            });
        } catch (err) {
            send({
                jsonrpc: "2.0",
                id,
                result: {
                    content: [
                        {
                            type: "text",
                            text: String(err?.message || "Gagal menjalankan alat."),
                        },
                    ],
                    isError: true,
                },
            });
        }
        return;
    }

    send({
        jsonrpc: "2.0",
        id,
        error: { code: -32601, message: `Metode ${method} tidak tersedia.` },
    });
}

const rl = readline.createInterface({
    input: process.stdin,
    crlfDelay: Infinity,
});

rl.on("line", (line) => {
    const trimmed = line.trim();
    if (!trimmed) return;
    let parsed;
    try {
        parsed = JSON.parse(trimmed);
    } catch {
        send({
            jsonrpc: "2.0",
            id: null,
            error: { code: -32700, message: "JSON tidak valid." },
        });
        return;
    }
    void handleMessage(parsed);
});
