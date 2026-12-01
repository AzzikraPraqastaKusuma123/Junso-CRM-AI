<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateHeroBannersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->is_admin === true;
    }

    /**
     * Tiap baris banner punya gambar (file baru ATAU image_path lama) dan link
     * tujuan opsional. Urutan baris di payload = urutan tampil di carousel.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'banners' => ['nullable', 'array', 'max:10'],
            // SVG ditolak (sama seperti branding): file diserve langsung dari
            // disk publik. Banner besar, izinkan sampai 4 MB sebelum dioptimasi.
            'banners.*.image' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:4096'],
            'banners.*.image_path' => ['nullable', 'string', 'max:255'],
            // Link bisa URL absolut (https://...) atau path internal (/katalog).
            'banners.*.link' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'banners.max' => 'Maksimal 10 banner.',
            'banners.*.image.mimes' => 'Banner harus PNG, JPG, atau WEBP (SVG tidak didukung).',
            'banners.*.image.max' => 'Ukuran tiap banner maksimal 4 MB.',
            'banners.*.link.max' => 'Link banner maksimal 500 karakter.',
        ];
    }
}
