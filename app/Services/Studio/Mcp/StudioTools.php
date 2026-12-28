<?php

namespace App\Services\Studio\Mcp;

use App\Models\SocialPost;
use App\Models\StudioProject;
use App\Models\User;
use App\Services\Social\UploadRules;
use App\Services\Studio\ScriptTimeline;
use App\Services\Studio\StudioCrm;
use App\Services\Studio\StudioMedia;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Alat yang bisa dipakai Claude Desktop lewat connector Studio Editor.
 * Claude bisa membaca produk dan skrip, membuat dan menyusun proyek video, memberi tautan unggah media,
 * dan mengirim video jadi ke Upload Konten sebagai draf yang tetap harus disetujui manusia.
 * Tidak ada alat untuk menayangkan langsung, melihat HPP, atau data pelanggan.
 */
class StudioTools
{
    public function __construct(private ScriptTimeline $timeline, private StudioCrm $crm, private StudioMedia $media) {}

    /** @return list<array<string, mixed>> */
    public function definitions(): array
    {
        $read = ['readOnlyHint' => true, 'destructiveHint' => false, 'openWorldHint' => false];

        return [
            [
                'name' => 'cari_produk',
                'title' => 'Cari produk Junso',
                'description' => 'Cari produk Junso yang aktif dijual di CRM. Hasilnya id, nama, varian, kategori, harga, ketersediaan stok, dan apakah fakta produknya sudah ada. Pakai sebelum menulis ide atau skrip.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'kata' => ['type' => 'string', 'description' => 'Kata kunci nama atau SKU. Kosongkan untuk semua produk.'],
                        'halaman' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Halaman hasil, 24 produk per halaman.'],
                    ],
                ],
                'annotations' => $read,
            ],
            [
                'name' => 'fakta_produk',
                'title' => 'Fakta dan klaim aman produk',
                'description' => 'Fakta resmi satu produk: nomor BPOM, bahan, klaim yang boleh disebut, dan kata yang dilarang. Wajib dibaca sebelum menulis skrip. Jangan menulis klaim di luar daftar boleh; bila daftar kosong, tulis manfaat secara umum dan tandai perlu dicek manusia.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['produk_id' => ['type' => 'integer', 'description' => 'Id dari cari_produk.']],
                    'required' => ['produk_id'],
                ],
                'annotations' => $read,
            ],
            [
                'name' => 'daftar_skrip_tim_ai',
                'title' => 'Daftar skrip Tim AI Marketing',
                'description' => 'Skrip dari AI Marketing Konten di CRM yang sudah lolos audit dan siap diproduksi, beserta status produksinya.',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass],
                'annotations' => $read,
            ],
            [
                'name' => 'lihat_skrip_tim_ai',
                'title' => 'Isi skrip Tim AI Marketing',
                'description' => 'Isi lengkap satu pekerjaan Tim AI: setiap konten dengan hook, adegan, ajakan, caption, dan hashtag. Bisa dijadikan dasar lalu diperbaiki sebelum dibuat proyek video.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['pekerjaan_id' => ['type' => 'integer', 'description' => 'Id dari daftar_skrip_tim_ai.']],
                    'required' => ['pekerjaan_id'],
                ],
                'annotations' => $read,
            ],
            [
                'name' => 'buat_proyek_video',
                'title' => 'Buat proyek video di Studio Editor',
                'description' => 'Buat proyek baru di Studio Editor AI dari skrip. Teks layar setiap adegan, hook, foto produk, latar warna bergerak, dan ajakan langsung tersusun di timeline. Editor belum bisa menggambar tokoh kartun atau orang; untuk itu pengguna perlu video dari alat lain. Untuk video yang sudah jadi, jangan pakai alat ini karena teks dan latarnya akan menutupi video: pakai buat_proyek_kosong lalu tautan_unggah_media. Hasilnya draf; alat ini tidak menayangkan apa pun. Berikan link proyek yang dikembalikan kepada pengguna.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'judul' => ['type' => 'string', 'description' => 'Judul proyek, maksimal 120 huruf.'],
                        'platform' => ['type' => 'string', 'description' => 'Misalnya TikTok, Instagram, atau Facebook.'],
                        'aspek' => ['type' => 'string', 'enum' => array_keys(StudioProject::ASPECTS), 'description' => 'Bentuk video. 9:16 untuk TikTok dan Reels.'],
                        'durasi_detik' => ['type' => 'integer', 'minimum' => 5, 'maximum' => 180],
                        'produk_id' => ['type' => 'integer', 'description' => 'Id produk agar fotonya ikut di timeline.'],
                        'hook' => ['type' => 'string', 'description' => 'Kalimat pembuka 3 detik pertama.'],
                        'adegan' => [
                            'type' => 'array',
                            'minItems' => 1,
                            'maxItems' => 20,
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'waktu' => ['type' => 'string', 'description' => 'Contoh "0-3 detik" atau "00:03 - 00:07".'],
                                    'visual' => ['type' => 'string', 'description' => 'Apa yang direkam atau ditampilkan.'],
                                    'naskah' => ['type' => 'string', 'description' => 'Kalimat yang diucapkan.'],
                                    'teks_layar' => ['type' => 'string', 'description' => 'Teks pendek yang tampil di layar.'],
                                ],
                            ],
                        ],
                        'cta' => ['type' => 'string', 'description' => 'Ajakan di akhir video.'],
                        'caption' => ['type' => 'string'],
                        'hashtag' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 30],
                    ],
                    'required' => ['judul', 'adegan'],
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false],
            ],
            [
                'name' => 'buat_proyek_kosong',
                'title' => 'Buat proyek kosong',
                'description' => 'Buat proyek kosong tanpa teks, latar, atau foto. Cocok untuk video yang sudah jadi di alat lain: setelah dibuat, berikan link_unggah kepada pengguna supaya videonya masuk ke Media proyek, lalu pasang dengan pasang_media.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'judul' => ['type' => 'string', 'description' => 'Judul proyek, maksimal 120 huruf.'],
                        'aspek' => ['type' => 'string', 'enum' => array_keys(StudioProject::ASPECTS), 'description' => '9:16 untuk TikTok dan Reels.'],
                    ],
                    'required' => ['judul'],
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false],
            ],
            [
                'name' => 'lihat_proyek',
                'title' => 'Lihat isi proyek',
                'description' => 'Isi satu proyek: daftar media beserta media_id dan apakah filenya sudah ada di server, lapisan, klip di timeline, dan adegan skrip. Pakai sebelum pasang_media atau kirim_ke_upload_konten. Media yang di_server false hanya ada di browser tempat diimpor, jadi belum bisa dikirim dari sini.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['proyek_id' => ['type' => 'string', 'description' => 'Id dari daftar_proyek atau dari link proyek.']],
                    'required' => ['proyek_id'],
                ],
                'annotations' => $read,
            ],
            [
                'name' => 'tautan_unggah_media',
                'title' => 'Tautan unggah media',
                'description' => 'Link halaman unggah untuk satu proyek. Connector tidak bisa menerima file lewat chat, jadi berikan link ini kepada pengguna: dibuka di browser mana pun yang sudah login CRM sebagai pemilik proyek, file diseret ke halaman itu, dan langsung masuk ke Media proyek di server. Setelah pengguna bilang sudah, cek dengan lihat_proyek.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['proyek_id' => ['type' => 'string']],
                    'required' => ['proyek_id'],
                ],
                'annotations' => $read,
            ],
            [
                'name' => 'pasang_media',
                'title' => 'Pasang media ke timeline',
                'description' => 'Pasang satu media dari Media proyek ke timeline. Video dan foto masuk lapisan Video, audio masuk lapisan Musik. Bila waktunya bertabrakan dengan klip lain, dibuat lapisan baru sehingga tidak ada klip yang tertimpa. Editor yang sedang terbuka memuat perubahan ini otomatis.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'proyek_id' => ['type' => 'string'],
                        'media_id' => ['type' => 'string', 'description' => 'Dari daftar media di lihat_proyek.'],
                        'mulai_detik' => ['type' => 'number', 'minimum' => 0, 'description' => 'Detik mulai di timeline. Kosong berarti 0.'],
                        'durasi_detik' => ['type' => 'number', 'minimum' => 0.1, 'description' => 'Kosong berarti seluruh panjang video atau audio, dan 3 detik untuk foto.'],
                    ],
                    'required' => ['proyek_id', 'media_id'],
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false],
            ],
            [
                'name' => 'kirim_ke_upload_konten',
                'title' => 'Kirim video jadi ke Upload Konten',
                'description' => 'Kirim satu video MP4 yang sudah jadi dan sudah ada di server ke Upload Konten CRM sebagai draf, lengkap dengan caption dan jadwal per platform. Draf tetap harus disetujui di CRM sebelum tayang. Hanya jalankan bila pengguna memintanya, dan tanyakan caption serta jadwal dulu bila belum jelas. Video yang masih berupa susunan timeline harus diekspor dulu oleh pengguna dengan Ekspor MP4 di editor.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'proyek_id' => ['type' => 'string'],
                        'media_id' => ['type' => 'string', 'description' => 'Video MP4 dengan di_server true dari lihat_proyek.'],
                        'platform' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'string', 'enum' => SocialPost::PLATFORMS]],
                        'judul' => ['type' => 'string'],
                        'caption' => ['type' => 'string', 'description' => 'Caption beserta hashtag.'],
                        'jadwal' => ['type' => 'object', 'description' => 'Jam tayang WIB per platform, format "2026-12-30 19:00". Kosong berarti diisi usulan jam terbaik.', 'additionalProperties' => ['type' => 'string']],
                    ],
                    'required' => ['proyek_id', 'media_id', 'platform'],
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false],
            ],
            [
                'name' => 'daftar_proyek',
                'title' => 'Daftar proyek video saya',
                'description' => 'Proyek video terbaru milik pengguna di Studio Editor, dengan link, durasi, dan asalnya.',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass],
                'annotations' => $read,
            ],
        ];
    }

    /**
     * Jalankan satu alat. Hasilnya data untuk Claude; kesalahan yang bisa dijelaskan dilempar sebagai ToolError.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function call(User $user, string $name, array $args): array
    {
        try {
            return match ($name) {
                'cari_produk' => $this->products($user, $args),
                'fakta_produk' => $this->facts($user, $args),
                'daftar_skrip_tim_ai' => $this->scripts($user),
                'lihat_skrip_tim_ai' => $this->script($user, $args),
                'buat_proyek_video' => $this->createProject($user, $args),
                'daftar_proyek' => $this->projects($user),
                'buat_proyek_kosong' => $this->createEmpty($user, $args),
                'lihat_proyek' => $this->showProject($user, $args),
                'tautan_unggah_media' => $this->uploadLink($user, $args),
                'pasang_media' => $this->placeMedia($user, $args),
                'kirim_ke_upload_konten' => $this->sendVideo($user, $args),
                default => throw new ToolError('Alat '.$name.' tidak ada.'),
            };
        } catch (HttpException $e) {
            throw new ToolError($e->getMessage() !== '' ? $e->getMessage() : 'Data tidak ditemukan atau akun ini tidak punya akses.');
        }
    }

    /** @return array<string, mixed> */
    private function products(User $user, array $args): array
    {
        $v = $this->validate($args, ['kata' => ['nullable', 'string', 'max:80'], 'halaman' => ['nullable', 'integer', 'min:1', 'max:50']]);
        $res = $this->crm->products((string) ($v['kata'] ?? ''), (int) ($v['halaman'] ?? 1));

        return [
            'produk' => array_map(fn (array $p): array => [
                'id' => $p['id'] ?? null,
                'nama' => $p['name'] ?? '',
                'varian' => $p['variant'] ?? null,
                'kategori' => $p['category'] ?? null,
                'harga' => $p['price'] ?? null,
                'stok_ada' => (bool) ($p['in_stock'] ?? false),
                'punya_foto' => ! empty($p['image_url']),
                'fakta_ada' => (bool) ($p['has_facts'] ?? false),
            ], array_values(array_filter((array) ($res['data'] ?? []), 'is_array'))),
            'halaman' => $res['page'] ?? ($v['halaman'] ?? 1),
            'halaman_terakhir' => $res['last_page'] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    private function facts(User $user, array $args): array
    {
        $v = $this->validate($args, ['produk_id' => ['required', 'integer', 'min:1']]);
        $data = (array) ($this->crm->product((int) $v['produk_id'])['data'] ?? []);
        $facts = (array) ($data['facts'] ?? []);

        return [
            'produk' => ['id' => $data['id'] ?? $v['produk_id'], 'nama' => $data['name'] ?? '', 'varian' => $data['variant'] ?? null],
            'bpom' => $facts['bpom'] ?? null,
            'bahan' => $facts['ingredients'] ?? null,
            'klaim_boleh' => array_values((array) ($facts['claims'] ?? [])),
            'kata_dilarang' => array_values((array) ($facts['forbidden'] ?? [])),
            'fakta_lengkap' => (bool) ($facts['complete'] ?? false),
            'aturan' => 'Hanya pakai klaim dari klaim_boleh. Hindari kata_dilarang. Bila fakta belum lengkap, jangan menulis klaim khasiat medis dan tandai skrip perlu dicek manusia.',
        ];
    }

    /** @return array<string, mixed> */
    private function scripts(User $user): array
    {
        $jobs = $this->crm->jobs($user);

        return ['pekerjaan' => array_values($jobs)];
    }

    /** @return array<string, mixed> */
    private function script(User $user, array $args): array
    {
        $v = $this->validate($args, ['pekerjaan_id' => ['required', 'integer', 'min:1']]);
        $data = $this->crm->job($user, (int) $v['pekerjaan_id']);
        unset($data['video_name']);

        return $data;
    }

    /** @return array<string, mixed> */
    private function createProject(User $user, array $args): array
    {
        $v = $this->validate($args, [
            'judul' => ['required', 'string', 'max:120'],
            'platform' => ['nullable', 'string', 'max:30'],
            'aspek' => ['nullable', Rule::in(array_keys(StudioProject::ASPECTS))],
            'durasi_detik' => ['nullable', 'integer', 'min:5', 'max:180'],
            'produk_id' => ['nullable', 'integer', 'min:1'],
            'hook' => ['nullable', 'string', 'max:300'],
            'adegan' => ['required', 'array', 'min:1', 'max:20'],
            'adegan.*' => ['array'],
            'adegan.*.waktu' => ['nullable', 'string', 'max:40'],
            'adegan.*.visual' => ['nullable', 'string', 'max:600'],
            'adegan.*.naskah' => ['nullable', 'string', 'max:1200'],
            'adegan.*.teks_layar' => ['nullable', 'string', 'max:200'],
            'cta' => ['nullable', 'string', 'max:200'],
            'caption' => ['nullable', 'string', 'max:2200'],
            'hashtag' => ['nullable', 'array', 'max:30'],
            'hashtag.*' => ['string', 'max:60'],
        ]);

        $product = null;
        if (! empty($v['produk_id'])) {
            $p = (array) ($this->crm->product((int) $v['produk_id'])['data'] ?? []);
            if (! empty($p['id'])) {
                $product = ['id' => (int) $p['id'], 'name' => (string) ($p['name'] ?? ''), 'image_url' => $p['image_url'] ?? null];
            }
        }

        $adegan = array_map(fn (array $a): array => [
            'waktu' => (string) ($a['waktu'] ?? ''),
            'visual' => (string) ($a['visual'] ?? ''),
            'naskah' => (string) ($a['naskah'] ?? ''),
            'teks_layar' => (string) ($a['teks_layar'] ?? ''),
        ], $v['adegan']);

        $konten = [
            'judul' => $v['judul'],
            'platform' => $v['platform'] ?? 'TikTok',
            'durasi_detik' => $v['durasi_detik'] ?? 30,
            'hook' => $v['hook'] ?? '',
            'adegan' => $adegan,
            'cta' => $v['cta'] ?? '',
            'caption' => $v['caption'] ?? '',
            'hashtag' => $v['hashtag'] ?? [],
        ];
        $built = $this->timeline->build($konten, $product, null, null, null, 'claude');

        $project = StudioProject::query()->create([
            'user_id' => $user->id,
            'title' => mb_substr(trim($v['judul']), 0, 120),
            'aspect' => $v['aspek'] ?? '9:16',
            'data' => $built['data'],
            'meta' => StudioProject::withInitialAudit(
                $user,
                'claude_ai',
                'Membuat proyek video lewat Claude AI',
                is_array($built['meta'] ?? null) ? $built['meta'] : [],
            ),
            'duration' => $built['duration'],
        ]);

        return [
            'proyek_id' => $project->id,
            'judul' => $project->title,
            'durasi_detik' => $built['duration'],
            'jumlah_adegan' => count($built['meta']['adegan']),
            'foto_produk' => $product !== null && ! empty($product['image_url']),
            'link' => route('studio.projects.show', $project),
            'link_unggah' => route('studio.projects.upload', $project),
            'langkah_berikutnya' => 'Buka link, ganti atau tambah video rekaman sesuai kolom visual, rapikan, ekspor MP4, lalu klik Kirim ke Upload Konten untuk disetujui. Rekaman bisa diunggah lewat link_unggah dari browser mana pun.',
        ];
    }

    /** @return array<string, mixed> */
    private function createEmpty(User $user, array $args): array
    {
        $v = $this->validate($args, [
            'judul' => ['required', 'string', 'max:120'],
            'aspek' => ['nullable', Rule::in(array_keys(StudioProject::ASPECTS))],
        ]);
        $track = fn (string $kind, string $name): array => ['id' => Str::lower(Str::random(10)), 'kind' => $kind, 'name' => $name, 'muted' => false, 'hidden' => false];

        $project = StudioProject::query()->create([
            'user_id' => $user->id,
            'title' => mb_substr(trim($v['judul']), 0, 120),
            'aspect' => $v['aspek'] ?? '9:16',
            'data' => ['version' => 1, 'tracks' => [$track('visual', 'Teks'), $track('visual', 'Video'), $track('audio', 'Musik')], 'clips' => [], 'assets' => []],
            'meta' => StudioProject::withInitialAudit($user, 'claude_ai', 'Membuat proyek kosong lewat Claude AI'),
            'duration' => 0,
        ]);

        return [
            'proyek_id' => $project->id,
            'judul' => $project->title,
            'link' => route('studio.projects.show', $project),
            'link_unggah' => route('studio.projects.upload', $project),
            'langkah_berikutnya' => 'Berikan link_unggah kepada pengguna. Setelah file masuk, cek dengan lihat_proyek lalu pasang dengan pasang_media.',
        ];
    }

    /** @return array<string, mixed> */
    private function showProject(User $user, array $args): array
    {
        $project = $this->ownProject($user, $args);
        $data = is_array($project->data) ? $project->data : [];
        $assets = array_values(array_filter((array) ($data['assets'] ?? []), 'is_array'));
        $tracks = array_values(array_filter((array) ($data['tracks'] ?? []), 'is_array'));
        $clips = array_values(array_filter((array) ($data['clips'] ?? []), 'is_array'));
        $trackName = array_column($tracks, 'name', 'id');
        $assetName = array_column($assets, 'name', 'id');
        $used = array_flip(array_filter(array_column($clips, 'assetId')));
        $meta = is_array($project->meta) ? $project->meta : [];

        return [
            'proyek_id' => $project->id,
            'judul' => $project->title,
            'aspek' => $project->aspect,
            'durasi_detik' => round((float) $project->duration, 2),
            'link' => route('studio.projects.show', $project),
            'link_unggah' => route('studio.projects.upload', $project),
            'media' => array_map(fn (array $a): array => [
                'media_id' => (string) ($a['id'] ?? ''),
                'nama' => (string) ($a['name'] ?? ''),
                'jenis' => (string) ($a['kind'] ?? ''),
                'durasi_detik' => round((float) ($a['duration'] ?? 0), 2),
                'ukuran_mb' => round(((int) ($a['size'] ?? 0)) / 1048576, 1),
                'di_server' => str_starts_with((string) ($a['src'] ?? ''), '/studio/media/') && $this->media->path($project, (string) ($a['id'] ?? '')) !== null,
                'foto_produk' => ! empty($a['productId']),
                'dipakai_di_timeline' => isset($used[$a['id'] ?? '']),
            ], $assets),
            'lapisan' => array_map(fn (array $t): array => [
                'nama' => (string) ($t['name'] ?? ''),
                'jenis' => ($t['kind'] ?? '') === 'audio' ? 'audio' : 'visual',
                'jumlah_klip' => count(array_filter($clips, fn (array $c): bool => ($c['trackId'] ?? null) === ($t['id'] ?? null))),
            ], $tracks),
            'klip' => array_map(fn (array $c): array => array_filter([
                'lapisan' => $trackName[$c['trackId'] ?? ''] ?? '',
                'jenis' => (string) ($c['kind'] ?? ''),
                'mulai_detik' => round((float) ($c['start'] ?? 0), 2),
                'durasi_detik' => round((float) ($c['duration'] ?? 0), 2),
                'media' => isset($c['assetId']) ? ($assetName[$c['assetId']] ?? $c['assetId']) : null,
                'teks' => isset($c['text']) ? mb_substr((string) $c['text'], 0, 80) : null,
            ], fn ($v): bool => $v !== null), array_slice($clips, 0, 80)),
            'jumlah_klip' => count($clips),
            'adegan' => array_map(fn ($s): array => [
                'mulai_detik' => (float) ($s['start'] ?? 0),
                'selesai_detik' => (float) ($s['end'] ?? 0),
                'naskah' => (string) ($s['naskah'] ?? ''),
            ], array_values(array_filter((array) ($meta['adegan'] ?? []), 'is_array'))),
        ];
    }

    /** @return array<string, mixed> */
    private function uploadLink(User $user, array $args): array
    {
        $project = $this->ownProject($user, $args);

        return [
            'proyek_id' => $project->id,
            'link_unggah' => route('studio.projects.upload', $project),
            'petunjuk' => 'Buka link ini di browser mana pun yang sudah login CRM dengan akun pemilik proyek, lalu seret file video, foto, atau musik ke halaman itu. Maksimal '.StudioMedia::MAX_FILE_MB.' MB per file. Setelah selesai, file langsung ada di Media proyek di server.',
        ];
    }

    /** @return array<string, mixed> */
    private function placeMedia(User $user, array $args): array
    {
        $project = $this->ownProject($user, $args);
        $v = $this->validate($args, [
            'media_id' => ['required', 'string', 'max:40'],
            'mulai_detik' => ['nullable', 'numeric', 'min:0', 'max:3600'],
            'durasi_detik' => ['nullable', 'numeric', 'min:0.1', 'max:3600'],
        ]);
        $placed = $this->media->place($user, $project, $v['media_id'], (float) ($v['mulai_detik'] ?? 0), isset($v['durasi_detik']) ? (float) $v['durasi_detik'] : null);

        return $placed + [
            'durasi_proyek_detik' => round((float) $project->duration, 2),
            'link' => route('studio.projects.show', $project),
            'catatan' => 'Editor yang sedang terbuka memuat perubahan ini otomatis dalam beberapa detik.',
        ];
    }

    /** @return array<string, mixed> */
    private function sendVideo(User $user, array $args): array
    {
        $project = $this->ownProject($user, $args);
        $v = $this->validate($args, [
            'media_id' => ['required', 'string', 'max:40'],
            'platform' => ['required', 'array', 'min:1'],
            'platform.*' => [Rule::in(SocialPost::PLATFORMS)],
            'judul' => ['nullable', 'string', 'max:200'],
            'caption' => ['nullable', 'string', 'max:5000'],
            'jadwal' => ['nullable', 'array'],
            'jadwal.*' => ['nullable', 'date_format:Y-m-d H:i'],
        ]);
        $asset = collect((array) ($project->data['assets'] ?? []))->first(fn ($a): bool => is_array($a) && ($a['id'] ?? null) === $v['media_id']);
        $path = $asset !== null ? $this->media->path($project, $v['media_id']) : null;
        if ($path === null) {
            throw new ToolError('Video ini belum ada di server. Minta pengguna mengunggahnya lewat tautan_unggah_media, atau mengekspor lalu mengirim dari editor.');
        }
        if (($asset['kind'] ?? null) !== 'video' || $this->media->mime($path) !== 'video/mp4') {
            throw new ToolError('Upload Konten hanya menerima video MP4. Media ini bukan MP4.');
        }
        $disk = Storage::disk('local');
        if ($disk->size($path) > UploadRules::VIDEO_MAX_MB * 1024 * 1024) {
            throw new ToolError('Video lebih dari '.UploadRules::VIDEO_MAX_MB.' MB, terlalu besar untuk Upload Konten.');
        }

        // Salinan untuk Upload Konten, supaya video di Media proyek tetap utuh.
        $copy = "social-uploads/{$user->id}/".now()->format('Ym').'/'.Str::random(32).'.mp4';
        $disk->copy($path, $copy);
        try {
            $result = $this->crm->send($user, [
                'path' => $copy,
                'title' => $v['judul'] ?? $project->title,
                'caption' => $v['caption'] ?? '',
                'platforms' => $v['platform'],
                'times' => $v['jadwal'] ?? [],
                'duration' => $asset['duration'] ?? null,
                'width' => $asset['width'] ?? null,
                'height' => $asset['height'] ?? null,
                'name' => mb_substr((string) ($asset['name'] ?? $project->title), 0, 150),
                'job_id' => $project->crm_job_id,
                'konten' => $project->crm_konten,
            ]);
        } catch (RuntimeException $e) {
            $disk->delete($copy);
            throw new ToolError($e->getMessage());
        }

        $project->forceFill([
            'meta' => $project->buildAuditMetaForEvent($user, 'kirim_crm', 'Mengirim video jadi ke Upload Konten lewat Claude AI ('.implode(', ', array_map('strtoupper', $v['platform'])).')', (int) $project->revision),
        ])->saveQuietly();

        return $result + ['catatan' => 'Draf sudah masuk Upload Konten dan menunggu persetujuan di CRM sebelum tayang.'];
    }

    private function ownProject(User $user, array $args): StudioProject
    {
        $id = trim((string) ($args['proyek_id'] ?? ''));
        // Link proyek lengkap juga diterima.
        if (preg_match('~/studio/proyek/([0-9A-Za-z]{26})~', $id, $m)) {
            $id = $m[1];
        }
        $project = $id === '' ? null : StudioProject::query()->where('user_id', $user->id)->whereKey(strtolower($id))->first();
        if ($project === null) {
            throw new ToolError('Proyek tidak ditemukan atau bukan milik akun ini. Lihat daftar dengan daftar_proyek.');
        }

        return $project;
    }

    /** @return array<string, mixed> */
    private function projects(User $user): array
    {
        return [
            'proyek' => StudioProject::query()->where('user_id', $user->id)->latest('updated_at')->limit(20)->get()->map(fn (StudioProject $p): array => [
                'id' => $p->id,
                'judul' => $p->title,
                'durasi_detik' => round((float) $p->duration, 1),
                'asal' => match ($p->meta['source'] ?? null) {
                    'claude' => 'Claude',
                    'tim-ai' => 'Tim AI Marketing',
                    default => 'Dibuat manual',
                },
                'diubah' => $p->updated_at?->timezone('Asia/Jakarta')->format('d M Y H.i'),
                'link' => route('studio.projects.show', $p),
            ])->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function validate(array $args, array $rules): array
    {
        $validator = Validator::make($args, $rules);
        if ($validator->fails()) {
            throw new ToolError('Isian belum benar: '.implode(' ', $validator->errors()->all()));
        }

        return $validator->validated();
    }

    /** Pesan aman untuk kesalahan tak terduga, tanpa membocorkan detail server. */
    public static function unexpected(Throwable $e): string
    {
        report($e);

        return 'Studio Editor sedang bermasalah. Coba lagi sebentar lagi.';
    }
}
