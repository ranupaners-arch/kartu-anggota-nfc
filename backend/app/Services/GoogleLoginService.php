<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Login dengan Google (OpenID Connect, authorization code + PKCE).
 * Hanya mencocokkan ke akun yang sudah ada berdasarkan email Google yang terverifikasi; tidak membuat akun baru.
 */
class GoogleLoginService
{
    private const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const SESSION_KEY = 'google_sso';

    public static function enabled(): bool
    {
        return (bool) (config('services.google.client_id') && config('services.google.client_secret'));
    }

    /** Alamat tujuan ke Google; state, nonce, dan PKCE verifier disimpan di sesi. */
    public function authorizationUrl(Request $r): string
    {
        $state = Str::random(40);
        $nonce = Str::random(40);
        $verifier = Str::random(64);
        $r->session()->put(self::SESSION_KEY, ['state' => $state, 'nonce' => $nonce, 'verifier' => $verifier, 'until' => now()->addMinutes(10)->timestamp]);

        return self::AUTH_URL.'?'.http_build_query(array_filter([
            'client_id' => config('services.google.client_id'),
            'redirect_uri' => route('login.google.callback'),
            'response_type' => 'code',
            'scope' => 'openid email',
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
            'hd' => config('services.google.allowed_domain'),
        ]));
    }

    /**
     * Tukar kode dengan ID token lalu validasi. Mengembalikan akun yang cocok (identitas Google sudah ditautkan).
     *
     * @throws \RuntimeException pesan aman ditampilkan ke pengguna
     */
    public function resolveUser(Request $r): User
    {
        $saved = $r->session()->pull(self::SESSION_KEY);
        if (! $saved || $saved['until'] < now()->timestamp
            || ! is_string($r->query('state')) || ! hash_equals($saved['state'], $r->query('state'))) {
            throw new \RuntimeException('Sesi login Google kedaluwarsa. Coba lagi.');
        }
        if ($r->query('error') || ! is_string($r->query('code'))) {
            throw new \RuntimeException('Login Google dibatalkan.');
        }

        $res = Http::asForm()->timeout(10)->post(self::TOKEN_URL, [
            'code' => $r->query('code'),
            'client_id' => config('services.google.client_id'),
            'client_secret' => config('services.google.client_secret'),
            'redirect_uri' => route('login.google.callback'),
            'grant_type' => 'authorization_code',
            'code_verifier' => $saved['verifier'],
        ]);
        $claims = $res->successful() ? $this->claims((string) $res->json('id_token')) : null;
        if (! $claims) {
            throw new \RuntimeException('Login Google gagal. Coba lagi.');
        }
        $this->validate($claims, $saved['nonce']);

        return $this->link($claims['sub'], strtolower($claims['email']));
    }

    /** Isi (payload) ID token. Token diterima langsung dari endpoint token Google lewat TLS, sehingga tanda tangannya tidak diperiksa ulang (OIDC Core 3.1.3.7). */
    private function claims(string $jwt): ?array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return null;
        }
        $json = base64_decode(strtr($parts[1], '-_', '+/'), true);
        $claims = $json ? json_decode($json, true) : null;

        return is_array($claims) ? $claims : null;
    }

    private function validate(array $c, string $nonce): void
    {
        $domain = strtolower((string) config('services.google.allowed_domain'));
        $email = strtolower((string) ($c['email'] ?? ''));
        $valid = in_array($c['iss'] ?? '', ['https://accounts.google.com', 'accounts.google.com'], true)
            && ($c['aud'] ?? null) === config('services.google.client_id')
            && ($c['exp'] ?? 0) > time()
            && hash_equals($nonce, (string) ($c['nonce'] ?? ''))
            && ! empty($c['sub']) && filter_var($email, FILTER_VALIDATE_EMAIL)
            && filter_var($c['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (! $valid) {
            throw new \RuntimeException('Login Google gagal. Coba lagi.');
        }
        if ($domain !== '' && (strtolower((string) ($c['hd'] ?? '')) !== $domain || ! str_ends_with($email, '@'.$domain))) {
            throw new \RuntimeException("Gunakan akun Google @$domain.");
        }
    }

    /** Cocokkan email ke akun; tautkan identitas Google pada login pertama dan tolak bila sudah tertaut ke Google lain. */
    private function link(string $sub, string $email): User
    {
        $user = User::whereRaw('lower(email) = ?', [$email])->first();
        if (! $user) {
            throw new \RuntimeException('Email Google ini belum terdaftar. Hubungi pengurus.');
        }
        if ($user->google_id && ! hash_equals($user->google_id, $sub)) {
            throw new \RuntimeException('Akun ini tertaut ke akun Google lain. Hubungi pengurus.');
        }
        if (! $user->google_id) {
            $user->update(['google_id' => $sub]);
            AuditLogger::log('auth.google_linked', 'user', $user->id, [], $user->id);
        }

        return $user;
    }
}
