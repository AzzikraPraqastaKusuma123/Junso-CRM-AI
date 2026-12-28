<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Models\StudioClaudeKey;
use App\Models\StudioProject;
use App\Models\User;
use App\Services\Studio\Mcp\StudioTools;
use App\Services\Studio\Mcp\ToolError;
use App\Services\Studio\StudioMedia;
use App\Services\Studio\StudioOauth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Pintu connector Claude Desktop ke Studio Editor, memakai protokol MCP lewat HTTP biasa.
 * Setiap permintaan membawa kunci pribadi akun di header, jadi tidak perlu API key Claude
 * dan tidak ada token AI yang dibayar dari CRM: Claude memakai langganan pengguna sendiri.
 */
class McpController extends Controller
{
    private const VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    public function __construct(private StudioTools $tools, private StudioOauth $oauth, private StudioMedia $media) {}

    public function handle(Request $request): JsonResponse|Response
    {
        $key = (string) $this->key($request);
        $user = str_starts_with($key, 'jso_') ? $this->oauth->findUser($key) : StudioClaudeKey::findUser($key);
        if ($user === null) {
            // Header ini menunjukkan pintu login OAuth, jadi Claude bisa menyambung lewat tombol Connect.
            $metadata = rtrim(url('/'), '/').'/.well-known/oauth-protected-resource/studio/mcp';
            $challenge = 'Bearer resource_metadata="'.$metadata.'"'.($key !== '' ? ', error="invalid_token"' : '');

            return response()->json([
                'jsonrpc' => '2.0',
                'id' => null,
                'error' => ['code' => -32001, 'message' => 'Belum masuk atau sambungan sudah diputus. Sambungkan ulang connector Junso Studio Editor di Claude.'],
            ], 401, ['WWW-Authenticate' => $challenge]);
        }

        $payload = json_decode($request->getContent(), true);
        if (! is_array($payload) || $payload === []) {
            return response()->json(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Isi permintaan bukan JSON yang benar.']], 400);
        }

        $batch = array_is_list($payload);
        $messages = $batch ? array_slice($payload, 0, 20) : [$payload];
        $replies = [];
        foreach ($messages as $message) {
            $reply = is_array($message) ? $this->dispatch($user, $message) : $this->error(null, -32600, 'Permintaan tidak dikenali.');
            if ($reply !== null) {
                $replies[] = $reply;
            }
        }

        if ($replies === []) {
            return response()->noContent(202);
        }

        return response()->json($batch ? $replies : $replies[0], 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Server ini tidak membuka aliran SSE; Claude cukup memakai POST. */
    public function stream(): Response
    {
        return response('', 405, ['Allow' => 'POST']);
    }

    /**
     * Unggah potongan file media dari jembatan lokal Claude Desktop ke Media proyek pemilik akun.
     * Autentikasi memakai kunci pribadi (jse_...) atau token OAuth (jso_...) di header Authorization.
     */
    public function uploadChunk(Request $request): JsonResponse
    {
        $key = (string) $this->key($request);
        $user = str_starts_with($key, 'jso_') ? $this->oauth->findUser($key) : StudioClaudeKey::findUser($key);
        if ($user === null) {
            return response()->json([
                'ok' => false,
                'message' => 'Kunci sambungan Studio tidak valid atau sudah dicabut. Buat kunci baru di halaman Sambungkan Claude.',
            ], 401);
        }

        $data = $request->validate([
            'proyek_id' => ['required', 'string', 'max:200'],
            'asset_id' => ['required', 'string', 'regex:'.StudioMedia::ID_PATTERN],
            'index' => ['required', 'integer', 'min:0', 'max:999'],
            'total' => ['required', 'integer', 'min:1', 'max:1000'],
            'size' => ['required', 'integer', 'min:1'],
            'chunk' => ['required', 'file', 'max:4096'],
            'name' => ['nullable', 'string', 'max:200'],
            'kind' => ['nullable', 'in:video,image,audio'],
            'duration' => ['nullable', 'numeric', 'min:0', 'max:36000'],
            'width' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'height' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'attach' => ['nullable', 'boolean'],
        ]);

        $rawId = trim((string) $data['proyek_id']);
        if (preg_match('~/studio/proyek/([0-9A-Za-z]{26})~', $rawId, $m)) {
            $rawId = $m[1];
        }
        $project = StudioProject::query()
            ->where('user_id', $user->id)
            ->whereKey(strtolower($rawId))
            ->first();
        if ($project === null) {
            return response()->json([
                'ok' => false,
                'message' => 'Proyek tidak ditemukan atau bukan milik akun ini.',
            ], 404);
        }

        try {
            return response()->json($this->media->storeChunk(
                $user,
                $project,
                $data + ['attach' => array_key_exists('attach', $data) ? (bool) $data['attach'] : true],
                $request->file('chunk'),
            ));
        } catch (HttpException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], $e->getStatusCode());
        }
    }

    private function key(Request $request): ?string
    {
        // Kunci hanya diterima dari header, tidak pernah dari alamat URL.
        $header = (string) $request->header('Authorization', '');
        if (preg_match('/^Bearer\s+(\S+)$/i', trim($header), $m)) {
            return $m[1];
        }
        if (str_starts_with(trim($header), 'jse_')) {
            return trim($header);
        }

        return $request->header('X-Api-Key') ?: null;
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>|null null untuk notifikasi yang tidak perlu dijawab
     */
    private function dispatch(User $user, array $message): ?array
    {
        $id = $message['id'] ?? null;
        $method = (string) ($message['method'] ?? '');
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        $isNotification = ! array_key_exists('id', $message);

        if ($method === '' || ($message['jsonrpc'] ?? null) !== '2.0') {
            return $isNotification ? null : $this->error($id, -32600, 'Permintaan tidak dikenali.');
        }
        if ($isNotification) {
            return null;
        }

        return match ($method) {
            'initialize' => $this->result($id, $this->initialize($params)),
            'ping' => $this->result($id, new \stdClass),
            'tools/list' => $this->result($id, ['tools' => $this->tools->definitions()]),
            'tools/call' => $this->result($id, $this->callTool($user, $params)),
            'resources/list' => $this->result($id, ['resources' => []]),
            'prompts/list' => $this->result($id, ['prompts' => []]),
            default => $this->error($id, -32601, 'Metode '.$method.' tidak tersedia.'),
        };
    }

    /** @return array<string, mixed> */
    private function initialize(array $params): array
    {
        $asked = (string) ($params['protocolVersion'] ?? '');

        return [
            'protocolVersion' => in_array($asked, self::VERSIONS, true) ? $asked : self::VERSIONS[1],
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => 'junso-studio-editor', 'title' => 'Junso Studio Editor AI', 'version' => '1.0.0'],
            'instructions' => implode(' ', [
                'Studio Editor AI milik Junso untuk membuat video TikTok, Reels, dan Facebook.',
                'Alur: cari_produk, baca fakta_produk, tulis ide dan skrip bersama pengguna, lalu buat_proyek_video dan berikan link proyeknya.',
                'Skrip Tim AI Marketing dari CRM bisa dibaca dengan daftar_skrip_tim_ai dan lihat_skrip_tim_ai sebagai dasar.',
                'Klaim produk hanya boleh dari klaim_boleh di fakta_produk; jangan menjanjikan khasiat medis.',
                'Pakai bahasa Indonesia santai. Proyek yang dibuat masih draf: pengguna mengedit, mengekspor, lalu mengirim ke Upload Konten untuk disetujui sebelum tayang.',
                'Editor belum bisa menggambar tokoh kartun atau orang. Jangan menjanjikan animasi tokoh; tombol Susun ulang jadi slide teks hanya membuat slide teks dan foto produk.',
                'Connector web tidak menerima file lewat chat. Bila alat lokal unggah_file_laptop_ke_studio tersedia, pakai langsung untuk mengunggah otomatis dari laptop pengguna; bila tidak tersedia, berikan link dari tautan_unggah_media, lalu cek dengan lihat_proyek dan pasang dengan pasang_media.',
                'Untuk video yang sudah jadi di alat lain, pakai buat_proyek_kosong, bukan buat_proyek_video, supaya tidak tertutup teks dan latar.',
                'Bila mengendalikan browser, jangan menekan tombol yang menimpa isi proyek, menghapus, atau mengirim tanpa bertanya kepada pengguna lebih dulu.',
            ]),
        ];
    }

    /** @return array<string, mixed> */
    private function callTool(User $user, array $params): array
    {
        $name = (string) ($params['name'] ?? '');
        $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        try {
            $data = $this->tools->call($user, $name, $args);

            return ['content' => [['type' => 'text', 'text' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)]], 'isError' => false];
        } catch (ToolError $e) {
            return ['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true];
        } catch (Throwable $e) {
            return ['content' => [['type' => 'text', 'text' => StudioTools::unexpected($e)]], 'isError' => true];
        }
    }

    /** @return array<string, mixed> */
    private function result(mixed $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /** @return array<string, mixed> */
    private function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
