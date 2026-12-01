<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Validasi simpan/ubah halaman statis kustom. Konten berupa blok terstruktur
 * (heading/paragraph/image/button). Gambar (banner & blok) diunggah sebagai
 * file multipart, file lama disimpan via *_path. Slug dibatasi agar tidak
 * menabrak route lain (lihat RESERVED).
 */
class SavePageRequest extends FormRequest
{
    /**
     * Segmen URL yang sudah dipakai route lain — tidak boleh jadi slug halaman
     * (kalau dipakai, route asli yang menang dan halaman tak pernah tampil).
     *
     * @var array<int, string>
     */
    private const RESERVED = [
        'admin', 'shop', 'cart', 'club', 'checkout', 'akun', 'products',
        'halaman', 'login', 'register', 'dashboard', 'storage', 'webhooks',
        'sitemap', 'forgot-password', 'reset-password', 'verify-email',
        'two-factor-challenge', 'confirm-password', 'api', 'build', 'up',
    ];

    public function authorize(): bool
    {
        return $this->user()?->is_admin === true;
    }

    protected function prepareForValidation(): void
    {
        // Slug kosong → turunkan dari judul. Selalu normalkan ke bentuk slug.
        $slug = (string) $this->input('slug', '');
        $slug = $slug !== '' ? $slug : (string) $this->input('title', '');

        $this->merge(['slug' => Str::slug($slug)]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $pageId = $this->route('page')?->id;

        return [
            'title' => ['required', 'string', 'max:150'],
            'slug' => [
                'required', 'string', 'max:150',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::notIn(self::RESERVED),
                Rule::unique('pages', 'slug')->ignore($pageId),
            ],
            'meta_title' => ['nullable', 'string', 'max:255'],
            'meta_description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['boolean'],

            // Banner opsional. File baru menggantikan; remove_banner menghapus.
            'banner' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:4096'],
            'banner_path' => ['nullable', 'string', 'max:255'],
            'remove_banner' => ['boolean'],

            // Blok konten. Urutan array = urutan tampil.
            'blocks' => ['nullable', 'array', 'max:50'],
            'blocks.*.type' => ['required', 'string', Rule::in(['heading', 'paragraph', 'image', 'button'])],
            'blocks.*.text' => ['nullable', 'string', 'max:5000'],
            'blocks.*.level' => ['nullable', 'integer', 'in:2,3'],
            'blocks.*.alt' => ['nullable', 'string', 'max:255'],
            'blocks.*.label' => ['nullable', 'string', 'max:120'],
            'blocks.*.url' => ['nullable', 'string', 'max:500'],
            'blocks.*.path' => ['nullable', 'string', 'max:255'],
            'blocks.*.file' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:4096'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'slug.regex' => 'Slug hanya boleh huruf kecil, angka, dan tanda hubung.',
            'slug.not_in' => 'Slug ini sudah dipakai sistem. Pilih kata lain.',
            'slug.unique' => 'Slug sudah dipakai halaman lain.',
            'banner.mimes' => 'Banner harus PNG, JPG, atau WEBP.',
            'banner.max' => 'Ukuran banner maksimal 4 MB.',
            'blocks.*.file.mimes' => 'Gambar blok harus PNG, JPG, atau WEBP.',
            'blocks.*.file.max' => 'Ukuran gambar blok maksimal 4 MB.',
        ];
    }
}
