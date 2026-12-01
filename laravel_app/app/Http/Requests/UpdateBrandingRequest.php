<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateBrandingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->is_admin === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'brand_name' => ['required', 'string', 'max:60'],
            // SVG sengaja TIDAK diterima: file diserve langsung dari disk publik
            // (/storage/...), dan SVG bisa memuat <script> (stored XSS bila URL
            // dibuka langsung). Pakai raster saja agar aman.
            'logo' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
            'favicon' => ['nullable', 'file', 'mimes:png,ico', 'max:512'],
            'remove_logo' => ['boolean'],
            'remove_favicon' => ['boolean'],

            // SEO & pratinjau share. Judul ringkas, deskripsi ~2 kalimat, gambar
            // share ideal 1200×630 (rasio 1.91:1). SVG ditolak (alasan sama: file
            // diserve langsung dari disk publik).
            'seo_title' => ['nullable', 'string', 'max:70'],
            'seo_meta_description' => ['nullable', 'string', 'max:200'],
            'share_image' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
            'remove_share_image' => ['boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'brand_name.required' => 'Nama brand wajib diisi.',
            'logo.mimes' => 'Logo harus PNG, JPG, atau WEBP (SVG tidak didukung).',
            'logo.max' => 'Ukuran logo maksimal 2 MB.',
            'favicon.mimes' => 'Favicon harus PNG atau ICO (SVG tidak didukung).',
            'favicon.max' => 'Ukuran favicon maksimal 512 KB.',
            'seo_title.max' => 'Judul share maksimal 70 karakter.',
            'seo_meta_description.max' => 'Deskripsi share maksimal 200 karakter.',
            'share_image.mimes' => 'Gambar share harus PNG, JPG, atau WEBP.',
            'share_image.max' => 'Ukuran gambar share maksimal 2 MB.',
        ];
    }
}
