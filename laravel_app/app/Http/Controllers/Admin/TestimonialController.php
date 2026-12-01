<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveTestimonialRequest;
use App\Models\Testimonial;
use App\Services\TestimonialService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

/**
 * CRUD testimoni pelanggan (before/after) yang tampil di home & halaman Club.
 */
class TestimonialController extends Controller
{
    public function __construct(private TestimonialService $testimonials) {}

    public function index(): Response
    {
        $testimonials = Testimonial::query()
            ->ordered()
            ->get()
            ->map(fn (Testimonial $t): array => [
                'id' => $t->id,
                'author' => $t->author,
                'product_caption' => $t->product_caption,
                'is_active' => $t->is_active,
                'sort_order' => $t->sort_order,
                'has_photos' => $t->before_path !== null && $t->after_path !== null,
                'updated_at' => $t->updated_at?->format('d M Y'),
            ]);

        return Inertia::render('admin/testimonials/index', [
            'testimonials' => $testimonials,
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('admin/testimonials/form', ['testimonial' => null]);
    }

    public function store(SaveTestimonialRequest $request): RedirectResponse
    {
        $this->testimonials->save($request);

        return redirect()
            ->route('admin.testimonials.index')
            ->with('success', 'Testimoni berhasil dibuat.');
    }

    public function edit(Testimonial $testimonial): Response
    {
        return Inertia::render('admin/testimonials/form', [
            'testimonial' => $this->payload($testimonial),
        ]);
    }

    public function update(SaveTestimonialRequest $request, Testimonial $testimonial): RedirectResponse
    {
        $this->testimonials->save($request, $testimonial);

        return redirect()
            ->route('admin.testimonials.index')
            ->with('success', 'Testimoni berhasil diperbarui.');
    }

    public function destroy(Testimonial $testimonial): RedirectResponse
    {
        $this->testimonials->delete($testimonial);

        return back()->with('success', 'Testimoni dihapus.');
    }

    /**
     * Bentuk testimoni untuk form edit — sertakan URL foto before & after.
     *
     * @return array<string, mixed>
     */
    private function payload(Testimonial $testimonial): array
    {
        return [
            'id' => $testimonial->id,
            'author' => $testimonial->author,
            'product_caption' => $testimonial->product_caption,
            'quote' => $testimonial->quote,
            'sort_order' => $testimonial->sort_order,
            'is_active' => $testimonial->is_active,
            'before_path' => $testimonial->before_path,
            'before_url' => $testimonial->before_path
                ? Storage::disk('public')->url($testimonial->before_path)
                : null,
            'after_path' => $testimonial->after_path,
            'after_url' => $testimonial->after_path
                ? Storage::disk('public')->url($testimonial->after_path)
                : null,
        ];
    }
}
