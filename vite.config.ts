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

export default defineConfig({
    plugins: [
        laravel({
            // Studio Editor AI punya pintu sendiri supaya mesin videonya tidak ikut dimuat di halaman CRM.
            input: ['resources/css/app.css', 'resources/js/app.tsx', 'resources/css/studio.css', 'resources/js/studio.tsx'],
            refresh: true,
        }),
        inertia(),
        react(),
        tailwindcss(),
        ocrAssets(),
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
