<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Services\Studio\OauthError;
use App\Services\Studio\StudioOauth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * Login OAuth untuk connector Claude. Claude menemukan pintu login lewat alamat /.well-known,
 * mendaftar sendiri, membuka halaman Izinkan untuk pengguna, lalu menukar kode dengan token.
 */
class OauthController extends Controller
{
    public function __construct(private StudioOauth $oauth) {}

    /** Keterangan sumber yang dilindungi: alamat connector dan server login-nya. RFC 9728. */
    public function protectedResource(Request $request): JsonResponse
    {
        $root = $this->root($request);

        return $this->json([
            'resource' => $root.'/studio/mcp',
            'authorization_servers' => [$root],
            'scopes_supported' => [StudioOauth::SCOPE],
            'bearer_methods_supported' => ['header'],
            'resource_name' => 'Junso Studio Editor AI',
        ]);
    }

    /** Keterangan server login. RFC 8414. */
    public function authorizationServer(Request $request): JsonResponse
    {
        $root = $this->root($request);

        return $this->json([
            'issuer' => $root,
            'authorization_endpoint' => $root.'/studio/oauth/authorize',
            'token_endpoint' => $root.'/studio/oauth/token',
            'registration_endpoint' => $root.'/studio/oauth/register',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => [StudioOauth::SCOPE],
            'service_documentation' => $root.'/studio/claude',
        ]);
    }

    /** Pendaftaran aplikasi dinamis untuk Claude. RFC 7591. */
    public function register(Request $request): JsonResponse
    {
        try {
            return $this->json($this->oauth->register($request->json()->all() ?: $request->all()), 201);
        } catch (OauthError $e) {
            return $this->json(['error' => $e->error, 'error_description' => $e->getMessage()], 400);
        }
    }

    /** Halaman Izinkan. Pengguna harus sudah masuk ke CRM; bila belum, login dulu lalu kembali ke sini. */
    public function authorize(Request $request): Response|BaseResponse
    {
        $clientId = (string) $request->query('client_id', '');
        $redirect = (string) $request->query('redirect_uri', '');
        $state = (string) $request->query('state', '');
        $client = $this->oauth->client($clientId);

        // Aplikasi atau alamat kembali yang tidak dikenal tidak pernah diberi redirect, supaya tidak dipakai menipu.
        if ($client === null || $redirect === '' || ! $this->oauth->redirectMatches($redirect, $client['redirect_uris'])) {
            return $this->page(null, 'Permintaan sambungan ini tidak dikenali. Hapus connector di Claude, lalu tambahkan lagi.');
        }

        $problem = match (true) {
            $request->query('response_type') !== 'code' => 'unsupported_response_type',
            $request->query('code_challenge_method') !== 'S256' || ! preg_match('/^[A-Za-z0-9\-_]{43,128}$/', (string) $request->query('code_challenge')) => 'invalid_request',
            $request->filled('resource') && rtrim((string) $request->query('resource'), '/') !== $this->root($request).'/studio/mcp' => 'invalid_target',
            default => null,
        };
        if ($problem !== null) {
            return Inertia::location($this->back($redirect, ['error' => $problem, 'state' => $state]));
        }

        $rid = Str::random(40);
        $request->session()->put('studio_oauth.'.$rid, [
            'client_id' => $client['id'],
            'redirect_uri' => $redirect,
            'state' => $state,
            'challenge' => (string) $request->query('code_challenge'),
            'expires' => now()->addMinutes(15)->getTimestamp(),
        ]);

        return $this->page([
            'rid' => $rid,
            'client' => $client['name'],
            'host' => (string) parse_url($redirect, PHP_URL_HOST),
            'user' => (string) $request->user()->name,
            'email' => (string) $request->user()->email,
        ]);
    }

    /** Pengguna klik Izinkan atau Tolak. */
    public function decide(Request $request): Response|BaseResponse
    {
        $data = $request->validate([
            'rid' => ['required', 'string', 'size:40'],
            'decision' => ['required', 'in:izinkan,tolak'],
        ]);
        $pending = $request->session()->pull('studio_oauth.'.$data['rid']);
        if (! is_array($pending) || ($pending['expires'] ?? 0) < now()->getTimestamp()) {
            return $this->page(null, 'Halaman izin sudah kedaluwarsa. Klik Connect lagi di Claude.');
        }

        if ($data['decision'] === 'tolak') {
            return Inertia::location($this->back($pending['redirect_uri'], ['error' => 'access_denied', 'state' => $pending['state']]));
        }

        $code = $this->oauth->issueCode($request->user(), $pending['client_id'], $pending['redirect_uri'], $pending['challenge']);

        return Inertia::location($this->back($pending['redirect_uri'], ['code' => $code, 'state' => $pending['state']]));
    }

    /** Tukar kode atau token pembaruan dengan token akses. */
    public function token(Request $request): JsonResponse
    {
        $grant = (string) $request->input('grant_type', '');
        $clientId = (string) $request->input('client_id', '');
        try {
            if ($this->oauth->client($clientId) === null) {
                throw new OauthError('invalid_client', 'Aplikasi tidak dikenal. Hapus connector di Claude, lalu tambahkan lagi.');
            }
            $tokens = match ($grant) {
                'authorization_code' => $this->oauth->exchangeCode(
                    (string) $request->input('code', ''),
                    $clientId,
                    (string) $request->input('redirect_uri', ''),
                    (string) $request->input('code_verifier', ''),
                ),
                'refresh_token' => $this->oauth->refresh((string) $request->input('refresh_token', ''), $clientId),
                default => throw new OauthError('unsupported_grant_type', 'grant_type tidak didukung.'),
            };

            return $this->json($tokens);
        } catch (OauthError $e) {
            return $this->json(['error' => $e->error, 'error_description' => $e->getMessage()], $e->error === 'invalid_client' ? 401 : 400);
        }
    }

    private function page(?array $request, ?string $error = null): Response
    {
        return Inertia::render('izinkan', ['request' => $request, 'error' => $error]);
    }

    private function back(string $uri, array $params): string
    {
        $params = array_filter($params, fn ($v) => $v !== '' && $v !== null);

        return $uri.(str_contains($uri, '?') ? '&' : '?').http_build_query($params);
    }

    private function root(Request $request): string
    {
        // url() mengikuti https yang dipaksa AppServiceProvider di balik proxy hosting, jadi alamat untuk Claude selalu https.
        return rtrim(url('/'), '/');
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
