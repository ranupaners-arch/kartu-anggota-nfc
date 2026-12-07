<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\GoogleLoginService;
use App\Services\MailStatus;
use App\Services\TwoFactorService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class AuthController extends Controller
{
    public function show()
    {
        return Inertia::render('auth/login', ['canResetPassword' => MailStatus::enabled(), 'googleEnabled' => GoogleLoginService::enabled()]);
    }

    public function login(Request $r)
    {
        $cred = $r->validate(['email' => 'required|email', 'password' => 'required']);

        if (! Auth::guard('web')->attempt($cred, $r->boolean('remember'))) {
            throw ValidationException::withMessages(['email' => 'Email atau password salah.']);
        }

        return $this->proceed($r, Auth::guard('web')->user(), $r->boolean('remember'));
    }

    /** Alihkan ke Google untuk login. */
    public function google(Request $r, GoogleLoginService $google)
    {
        abort_unless(GoogleLoginService::enabled(), 404);

        return redirect()->away($google->authorizationUrl($r));
    }

    public function googleCallback(Request $r, GoogleLoginService $google)
    {
        abort_unless(GoogleLoginService::enabled(), 404);
        try {
            $user = $google->resolveUser($r);
        } catch (\RuntimeException $e) {
            return redirect()->route('login')->withErrors(['email' => $e->getMessage()]);
        }
        Auth::guard('web')->login($user);
        try {
            return $this->proceed($r, $user, false);
        } catch (ValidationException $e) {
            // Permintaan GET dari Google: kembali ke halaman masuk, bukan ke halaman sebelumnya (Google).
            return redirect()->route('login')->withErrors($e->errors());
        }
    }

    /**
     * Setelah identitas terbukti (password atau Google): tolak akun nonaktif atau tanpa peran,
     * minta kode 2FA bila aktif, lalu selesaikan login. Pengguna sudah login di guard saat dipanggil.
     */
    private function proceed(Request $r, User $user, bool $remember)
    {
        // Pengurus → dashboard; anggota (akun tertaut) → portal anggota /saya. Petugas scan memakai app.
        $member = $user->role === User::MEMBER; // termasuk yang belum mengisi e-profil (kartu kosong)
        if ($user->disabled_at || (! $user->isAdmin() && ! $member && $user->role !== User::SCANNER)) {
            Auth::guard('web')->logout();
            throw ValidationException::withMessages(['email' => $user->disabled_at
                ? 'Akun dinonaktifkan. Hubungi pengurus.'
                : 'Akun ini belum terhubung ke data anggota. Hubungi pengurus.']);
        }

        if (app(TwoFactorService::class)->enabled($user)) {
            // Identitas terbukti, tapi belum login penuh: minta kode 2FA dulu.
            Auth::guard('web')->logout();
            $r->session()->put('2fa.pending', ['id' => $user->id, 'remember' => $remember, 'until' => now()->addMinutes(5)->timestamp]);

            return redirect()->route('login.2fa');
        }

        return $this->completeLogin($r, $user, $remember);
    }

    public function showTwoFactor(Request $r)
    {
        return $this->pending($r) ? Inertia::render('auth/two-factor') : redirect()->route('login');
    }

    public function twoFactor(Request $r, TwoFactorService $twoFactor)
    {
        $r->validate(['code' => 'required|string|max:20']);
        $pending = $this->pending($r);
        if (! $pending) {
            return redirect()->route('login')->withErrors(['email' => 'Sesi login kedaluwarsa. Masuk lagi.']);
        }
        $user = User::find($pending['id']);
        if (! $user || $user->disabled_at || ! $twoFactor->verify($user, $r->input('code'))) {
            throw ValidationException::withMessages(['code' => 'Kode tidak valid.']);
        }
        $r->session()->forget('2fa.pending');

        return $this->completeLogin($r, $user, $pending['remember']);
    }

    private function pending(Request $r): ?array
    {
        $p = $r->session()->get('2fa.pending');
        if (! $p || $p['until'] < now()->timestamp) {
            $r->session()->forget('2fa.pending');

            return null;
        }

        return $p;
    }

    private function completeLogin(Request $r, User $user, bool $remember)
    {
        Auth::guard('web')->login($user, $remember);
        $r->session()->regenerate();
        AuditLogger::log('auth.dashboard_login', 'user', $user->id, [], $user->id);

        return match (true) {
            $user->isAdmin() => redirect()->intended(route('home')),
            $user->role === User::SCANNER => redirect()->route('scanner.index'),
            default => redirect()->route('portal.qr'),
        };
    }

    public function logout(Request $r)
    {
        Auth::guard('web')->logout();
        $r->session()->invalidate();
        $r->session()->regenerateToken();

        return redirect()->route('login');
    }
}
