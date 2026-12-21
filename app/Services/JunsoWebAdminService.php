<?php

namespace App\Services;

use App\Services\Channels\WebsiteJunsoAdapter;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use RuntimeException;
use Throwable;

/**
 * Panel admin junso.id di dalam CRM. Semua data dibaca dan diubah langsung
 * di website lewat Bridge bertanda tangan, tanpa menyentuh database toko.
 */
class JunsoWebAdminService
{
    public function __construct(private readonly WebsiteJunsoAdapter $adapter) {}

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function get(string $path, array $query = []): array
    {
        return $this->decode($this->send('GET', $path, $query));
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, UploadedFile>  $files  kunci bertitik, misalnya banners.0.image
     * @return array<string, mixed>
     */
    public function post(string $path, array $body = [], array $files = []): array
    {
        if ($files !== []) {
            $body['_uploads'] = [];
            foreach ($files as $field => $file) {
                $body['_uploads'][] = [
                    'field' => $field,
                    'name' => $file->getClientOriginalName(),
                    'data' => base64_encode((string) file_get_contents($file->getRealPath())),
                ];
            }
        }

        return $this->decode($this->send('POST', $path, [], $body, $files !== [] ? 60 : 20));
    }

    /** Untuk file: bukti transfer, label resi, ekspor CSV. */
    public function raw(string $path, array $query = []): Response
    {
        $response = $this->send('GET', $path, $query);
        if ($response->failed()) {
            throw new RuntimeException($this->errorMessage($response));
        }

        return $response;
    }

    /**
     * File unggahan dari form CRM, dengan kunci bertitik.
     *
     * @param  array<string, mixed>  $allFiles
     * @return array<string, UploadedFile>
     */
    public static function flattenFiles(array $allFiles): array
    {
        $files = [];
        foreach (Arr::dot($allFiles) as $key => $file) {
            if ($file instanceof UploadedFile && $file->isValid() && preg_match('/^[a-z_]+(\.[0-9]+\.[a-z_]+)?$/', (string) $key)) {
                $files[(string) $key] = $file;
            }
        }

        return $files;
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|null  $body
     */
    private function send(string $method, string $path, array $query = [], ?array $body = null, int $timeout = 20): Response
    {
        try {
            return $this->adapter->adminRequest($method, $path, $query, $body, $timeout);
        } catch (Throwable $e) {
            throw new RuntimeException('Tidak dapat menghubungi junso.id: '.$e->getMessage());
        }
    }

    /** @return array<string, mixed> */
    private function decode(Response $response): array
    {
        if ($response->failed()) {
            throw new RuntimeException($this->errorMessage($response));
        }

        $data = $response->json();

        return is_array($data) ? $data : [];
    }

    private function errorMessage(Response $response): string
    {
        $message = (string) ($response->json('message') ?? '');
        $errors = $response->json('errors');
        if ($response->status() === 422 && is_array($errors)) {
            $first = collect($errors)->flatten()->first();
            if (is_string($first) && $first !== '') {
                return $first;
            }
        }

        return match (true) {
            $response->status() === 401 => 'junso.id menolak permintaan. Cek URL Bridge dan Bridge Secret di Setelan.',
            $response->status() === 404 && str_contains($message, 'could not be found') => 'Fitur admin belum terpasang di junso.id. Unggah dulu file bridge terbaru ke hosting.',
            $response->status() === 404 => 'Data tidak ditemukan di junso.id.',
            $response->status() === 409 => $message !== '' ? $message : 'Akun admin toko belum ada.',
            $message !== '' => $message,
            default => 'junso.id menjawab HTTP '.$response->status().'.',
        };
    }
}
