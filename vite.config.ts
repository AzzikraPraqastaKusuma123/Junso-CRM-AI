import inertia from '@inertiajs/vite';
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import { createReadStream, readFileSync } from 'node:fs';
import { defineConfig, type Plugin } from 'vite';

// Mesin pembaca tulisan kamera absen dikemas di build/ocr dengan nama tetap,
// supaya HP tidak mengambil apa pun dari CDN luar dan foto tidak keluar dari HP.
const OCR_FILES: Record<string, string> = {
    'worker.min.js': 'node_modules/tesseract.js/dist/worker.min.js',
    'tesseract-core-simd-lstm.wasm.js': 'node_modules/tesseract.js-core/tesseract-core-simd-lstm.wasm.js',
    'tesseract-core-lstm.wasm.js': 'node_modules/tesseract.js-core/tesseract-core-lstm.wasm.js',
    'eng.traineddata.gz': 'node_modules/@tesseract.js-data/eng/4.0.0_best_int/eng.traineddata.gz',
};

function ocrAssets(): Plugin {
    return {
        name: 'junso-ocr-assets',
        configureServer(server) {
            server.middlewares.use((req, res, next) => {
                const name = req.url?.split('?')[0].match(/\/ocr\/([\w.-]+)$/)?.[1];
                const src = name ? OCR_FILES[name] : undefined;
                if (!src) {
                    return next();
                }
                res.setHeader('Content-Type', src.endsWith('.gz') ? 'application/octet-stream' : 'text/javascript');
                createReadStream(src).pipe(res);
            });
        },
        generateBundle() {
            for (const [name, src] of Object.entries(OCR_FILES)) {
                this.emitFile({ type: 'asset', fileName: `ocr/${name}`, source: readFileSync(src) });
            }
        },
    };
}

/**
 * Hapus deklarasi CSS usang (IE6-8/Safari lama/vendor prefix yang ditolak Firefox)
 * dan perbaiki "transition: all 0 linear" bawaan NProgress (@inertiajs/core) menjadi "all 0s linear"
 * agar konsol browser bersih tanpa peringatan parser CSS.
 */
function stripLegacyCss(css: string): string {
    return css
        .replace(/(?<![a-zA-Z0-9-])-(?:webkit|moz)-text-size-adjust\s*:\s*[^;}]+;?/gi, '')
        .replace(/(?<![a-zA-Z0-9-])text-size-adjust\s*:\s*[^;}]+;?/gi, '')
        .replace(/(?<![a-zA-Z0-9-])-moz-osx-font-smoothing\s*:\s*[^;}]+;?/gi, '')
        .replace(/(?<![a-zA-Z0-9-])image-rendering\s*:\s*-webkit-optimize-contrast\s*;?/gi, '')
        .replace(/(?<![a-zA-Z0-9-])behavior\s*:\s*url\([^)]*#VML[^)]*\)\s*;?/gi, '')
        .replace(/(?<![a-zA-Z0-9-])(?:-ms-)?filter\s*:\s*["']?progid:DXImageTransform\.Microsoft\.[^;}]+;?/gi, '')
        .replace(/;{2,}/g, ';')
        .replace(/;\}/g, '}');
}

function cleanLegacyCssPre(): Plugin {
    return {
        name: 'junso-clean-legacy-css-pre',
        enforce: 'pre',
        transform(code, id) {
            if (!/\.css(?:$|\?)/i.test(id)) {
                return null;
            }
            const cleaned = stripLegacyCss(code);
            return cleaned !== code ? { code: cleaned, map: null } : null;
        },
    };
}

function cleanConsoleWarnings(): Plugin {
    return {
        name: 'junso-clean-console-warnings',
        enforce: 'post',
        transform(code, id) {
            if (/\.css(?:$|\?)/i.test(id) || id.includes('?direct')) {
                const cleaned = stripLegacyCss(code);
                if (cleaned !== code) {
                    return { code: cleaned, map: null };
                }
            }
            if (code.includes('all 0 linear')) {
                return { code: code.replaceAll('all 0 linear', 'all 0s linear'), map: null };
            }
            return null;
        },
        generateBundle(_options, bundle) {
            for (const item of Object.values(bundle)) {
                if (item.type === 'asset' && item.fileName.endsWith('.css')) {
                    if (typeof item.source === 'string') {
                        item.source = stripLegacyCss(item.source);
                    } else if (item.source instanceof Uint8Array) {
                        const raw = Buffer.from(item.source).toString('utf8');
                        const cleaned = stripLegacyCss(raw);
                        if (cleaned !== raw) {
                            item.source = Buffer.from(cleaned, 'utf8');
                        }
                    }
                } else if (item.type === 'chunk' && item.code.includes('all 0 linear')) {
                    item.code = item.code.replaceAll('all 0 linear', 'all 0s linear');
                }
            }
        },
    };
}

export default defineConfig({
    plugins: [
        cleanLegacyCssPre(),
        laravel({
            // Studio Editor AI punya pintu sendiri supaya mesin videonya tidak ikut dimuat di halaman CRM.
            input: ['resources/css/app.css', 'resources/js/app.tsx', 'resources/css/studio.css', 'resources/js/studio.tsx'],
            refresh: true,
        }),
        inertia(),
        react(),
        tailwindcss(),
        ocrAssets(),
        cleanConsoleWarnings(),
    ],
    resolve: {
        alias: {
            '@': '/resources/js',
        },
    },
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
