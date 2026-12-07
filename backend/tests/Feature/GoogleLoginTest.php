<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Login dengan Google: hanya untuk akun yang sudah ada, dengan validasi state, nonce, audience, dan domain. */
class GoogleLoginTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    private mixed $tokenResponse = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['services.google.client_id' => 'cid.apps.googleusercontent.com', 'services.google.client_secret' => 'sec', 'services.google.allowed_domain' => null]);
        // Satu stub yang membaca respons terkini: Http::fake kedua kalinya tidak menimpa stub pertama.
        Http::fake(['oauth2.googleapis.com/*' => fn () => $this->tokenResponse]);
        $this->org = Organization::create(['name' => 'HMPS', 'slug' => 'hmps']);
        $this->admin = User::factory()->create(['organization_id' => $this->org->id, 'role' => 'super_admin', 'email' => 'Admin@Kampus.ac.id']);
    }

    private function jwt(array $claims): string
    {
        $b64 = fn (array $a) => rtrim(strtr(base64_encode(json_encode($a)), '+/', '-_'), '=');

        return $b64(['alg' => 'RS256']).'.'.$b64($claims).'.sig';
    }

    /** Mulai login (mengisi sesi), balas token endpoint dengan klaim, lalu panggil callback. */
    private function loginViaGoogle(array $override = [], ?string $state = null, bool $tokenOk = true)
    {
        $this->get('/masuk/google')->assertRedirect();
        $s = session('google_sso');
        $claims = array_merge([
            'iss' => 'https://accounts.google.com', 'aud' => 'cid.apps.googleusercontent.com', 'exp' => time() + 600,
            'nonce' => $s['nonce'], 'sub' => 'g-123', 'email' => 'admin@kampus.ac.id', 'email_verified' => true, 'hd' => 'kampus.ac.id',
        ], $override);
        $this->tokenResponse = $tokenOk ? Http::response(['id_token' => $this->jwt($claims)]) : Http::response([], 400);

        return $this->get('/masuk/google/callback?'.http_build_query(['code' => 'abc', 'state' => $state ?? $s['state']]));
    }

    public function test_disabled_without_credentials(): void
    {
        config(['services.google.client_id' => null]);
        $this->get('/masuk')->assertInertia(fn ($p) => $p->where('googleEnabled', false));
        $this->get('/masuk/google')->assertNotFound();
    }

    public function test_redirects_to_google_with_state_nonce_and_pkce(): void
    {
        $this->get('/masuk')->assertInertia(fn ($p) => $p->where('googleEnabled', true));
        $url = $this->get('/masuk/google')->assertRedirectContains('https://accounts.google.com/o/oauth2/v2/auth')->headers->get('Location');
        parse_str(parse_url($url, PHP_URL_QUERY), $q);

        $this->assertSame(session('google_sso.state'), $q['state']);
        $this->assertSame(session('google_sso.nonce'), $q['nonce']);
        $this->assertSame('S256', $q['code_challenge_method']);
        $this->assertSame(url('/masuk/google/callback'), $q['redirect_uri']);
    }

    public function test_existing_user_logs_in_and_google_id_is_linked(): void
    {
        $this->loginViaGoogle()->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($this->admin);
        $this->assertSame('g-123', $this->admin->fresh()->google_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.google_linked', 'entity_id' => $this->admin->id]);
    }

    public function test_unknown_email_is_rejected_and_no_account_is_created(): void
    {
        $this->loginViaGoogle(['email' => 'orang@kampus.ac.id'])->assertRedirect(route('login'))->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertDatabaseCount('users', 1);
    }

    public function test_user_linked_to_another_google_account_is_rejected(): void
    {
        $this->admin->update(['google_id' => 'g-lain']);

        $this->loginViaGoogle()->assertRedirect(route('login'))->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_invalid_state_and_failed_token_exchange_are_rejected(): void
    {
        $this->loginViaGoogle(state: 'palsu')->assertRedirect(route('login'))->assertSessionHasErrors('email');
        $this->assertGuest();
        Http::assertNothingSent();

        $this->loginViaGoogle(tokenOk: false)->assertRedirect(route('login'))->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_token_with_wrong_audience_nonce_expiry_or_unverified_email_is_rejected(): void
    {
        foreach ([['aud' => 'lain'], ['nonce' => 'lain'], ['exp' => time() - 10], ['email_verified' => false], ['iss' => 'https://evil.test']] as $bad) {
            $this->loginViaGoogle($bad)->assertRedirect(route('login'))->assertSessionHasErrors('email');
            $this->assertGuest();
        }
        $this->assertNull($this->admin->fresh()->google_id);
    }

    public function test_allowed_domain_is_enforced(): void
    {
        config(['services.google.allowed_domain' => 'kampus.ac.id']);
        $this->loginViaGoogle(['hd' => 'lain.id'])->assertRedirect(route('login'))->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->loginViaGoogle()->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($this->admin);
    }

    public function test_disabled_account_is_rejected(): void
    {
        $this->admin->update(['disabled_at' => now()]);

        $this->loginViaGoogle()->assertRedirect(route('login'))->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_two_factor_is_still_required(): void
    {
        $this->admin->update(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()]);

        $this->loginViaGoogle()->assertRedirect(route('login.2fa'));
        $this->assertGuest();
    }
}
