<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tombol Studio Editor AI di CRM. Studio ada di dalam CRM di /studio dengan halaman sendiri,
 * jadi tidak perlu tiket masuk atau token. Halaman dibuka penuh karena Studio memakai file tampilan sendiri.
 */
class EditorBridgeController extends Controller
{
    public function open(Request $request): Response
    {
        // Tombol Produksi di Studio Editor dari Tim AI Marketing membawa nomor pekerjaan dan kontennya.
        $job = (int) $request->query('job', 0);
        $konten = (int) $request->query('k', 0);
        if ($job > 0 && $konten >= 0 && $konten <= 20) {
            $url = route('studio.tim-ai.open', ['job' => $job, 'konten' => $konten]);
        } elseif ($request->query('to') === 'tim-ai') {
            // Tombol Buka Studio Editor AI dari AI Marketing Konten langsung ke daftar skrip siap produksi.
            $url = route('studio.tim-ai.index');
        } else {
            $url = route('studio.home');
        }

        return Inertia::location($url);
    }
}
