<?php

namespace Tests\Feature\Authentication;

use App\Models\User;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Interactive OIDC login (authorization-code flow with PKCE). The provider is
 * faked at the HTTP layer -- discovery, JWKS and token endpoint -- so the real
 * discovery, key parsing and ID-token validation code runs against ID tokens
 * signed with a throwaway RSA key.
 */
class OidcLoginTest extends TestCase
{
    private string $issuer = 'https://idp.test/realms/snipe';

    private string $clientId = 'snipe-it-client';

    private string $kid = 'test-key-1';

    private string $privatePem;

    /** @var array<string, string> */
    private array $jwk;

    protected function setUp(): void
    {
        parent::setUp();

        // The array cache outlives a single test, and every test signs with a
        // fresh key, so a cached JWKS from an earlier test must not leak in.
        Cache::flush();

        // Until a user exists every request is redirected to the setup wizard.
        User::factory()->create();

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $privatePem = '';
        openssl_pkey_export($key, $privatePem);
        $this->privatePem = $privatePem;
        $details = openssl_pkey_get_details($key);

        $this->jwk = [
            'kty' => 'RSA',
            'use' => 'sig',
            'alg' => 'RS256',
            'kid' => $this->kid,
            'n' => JWT::urlsafeB64Encode($details['rsa']['n']),
            'e' => JWT::urlsafeB64Encode($details['rsa']['e']),
        ];

        $this->settings->set([
            'oidc_login' => 1,
            'oidc_issuer' => $this->issuer,
            'oidc_client_id' => $this->clientId,
            'oidc_client_secret' => Crypt::encryptString('s3cret'),
            'oidc_username_claim' => null,
        ]);
    }

    private function fakeProvider(array $idTokenClaims = [], int $tokenStatus = 200): void
    {
        Http::fake([
            $this->issuer.'/.well-known/openid-configuration' => Http::response([
                'issuer' => $this->issuer,
                'authorization_endpoint' => $this->issuer.'/auth',
                'token_endpoint' => $this->issuer.'/token',
                'jwks_uri' => $this->issuer.'/certs',
            ]),
            $this->issuer.'/certs' => Http::response(['keys' => [$this->jwk]]),
            $this->issuer.'/token' => Http::response(['id_token' => $this->idToken($idTokenClaims)], $tokenStatus),
        ]);
    }

    private function idToken(array $overrides = []): string
    {
        $now = time();

        return JWT::encode(array_merge([
            'iss' => $this->issuer,
            'aud' => $this->clientId,
            'sub' => 'subject-123',
            'nonce' => 'expected-nonce',
            'preferred_username' => 'oidcuser',
            'iat' => $now,
            'exp' => $now + 300,
        ], $overrides), $this->privatePem, 'RS256', $this->kid);
    }

    private function callback(array $query = [])
    {
        return $this
            ->withSession(['oidc_login' => [
                'state' => 'expected-state',
                'nonce' => 'expected-nonce',
                'code_verifier' => 'expected-verifier',
            ]])
            ->get(route('oidc.callback', array_merge(['state' => 'expected-state', 'code' => 'auth-code'], $query)));
    }

    public function test_login_page_shows_oidc_button_only_when_enabled()
    {
        $this->get(route('login'))->assertOk()->assertSee(route('oidc.redirect'));

        $this->settings->set(['oidc_login' => 0]);

        $this->get(route('login'))->assertOk()->assertDontSee(route('oidc.redirect'));
    }

    public function test_redirect_sends_browser_to_provider_with_state_nonce_and_pkce()
    {
        $this->fakeProvider();

        $response = $this->get(route('oidc.redirect'));

        $response->assertRedirect();
        $location = $response->headers->get('Location');
        $this->assertStringStartsWith($this->issuer.'/auth?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $pending = session('oidc_login');
        $this->assertSame('code', $query['response_type']);
        $this->assertSame($this->clientId, $query['client_id']);
        $this->assertSame(config('app.url').'/oidc/callback', $query['redirect_uri']);
        $this->assertStringContainsString('openid', $query['scope']);
        $this->assertSame($pending['state'], $query['state']);
        $this->assertSame($pending['nonce'], $query['nonce']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame(
            JWT::urlsafeB64Encode(hash('sha256', $pending['code_verifier'], true)),
            $query['code_challenge']
        );
    }

    public function test_redirect_goes_back_to_login_when_oidc_is_disabled()
    {
        $this->settings->set(['oidc_login' => 0]);
        Http::fake();

        $this->get(route('oidc.redirect'))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('username');

        Http::assertNothingSent();
    }

    public function test_callback_logs_in_matching_user_and_pins_issuer_and_subject()
    {
        $this->fakeProvider();
        $user = User::factory()->create(['username' => 'oidcuser', 'activated' => 1]);

        $this->callback()->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($user);
        $user->refresh();
        $this->assertSame($this->issuer, $user->oidc_issuer);
        $this->assertSame('subject-123', $user->oidc_subject);
        $this->assertNotNull($user->last_login);

        Http::assertSent(function (Request $request) {
            return $request->url() === $this->issuer.'/token'
                && $request['grant_type'] === 'authorization_code'
                && $request['code'] === 'auth-code'
                && $request['code_verifier'] === 'expected-verifier'
                && $request->hasHeader('Authorization', 'Basic '.base64_encode($this->clientId.':s3cret'));
        });
    }

    public function test_callback_matches_pinned_user_even_after_username_changed_at_provider()
    {
        $this->fakeProvider(['preferred_username' => 'renamed']);
        $user = User::factory()->create([
            'username' => 'oidcuser',
            'activated' => 1,
            'oidc_issuer' => $this->issuer,
            'oidc_subject' => 'subject-123',
        ]);

        $this->callback()->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($user);
    }

    public function test_callback_uses_configured_username_claim()
    {
        $this->settings->set(['oidc_username_claim' => 'email']);
        $this->fakeProvider(['preferred_username' => 'someone-else', 'email' => 'ada@example.com']);
        $user = User::factory()->create(['username' => 'ada@example.com', 'activated' => 1]);
        User::factory()->create(['username' => 'someone-else', 'activated' => 1]);

        $this->callback()->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($user);
    }

    public function test_callback_rejects_mismatched_state_without_contacting_provider()
    {
        $this->fakeProvider();
        User::factory()->create(['username' => 'oidcuser', 'activated' => 1]);

        $this->callback(['state' => 'forged-state'])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('username');

        $this->assertGuest();
        Http::assertNothingSent();
    }

    public function test_callback_without_a_pending_login_is_rejected()
    {
        $this->fakeProvider();
        User::factory()->create(['username' => 'oidcuser', 'activated' => 1]);

        $this->get(route('oidc.callback', ['state' => 'expected-state', 'code' => 'auth-code']))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_callback_rejects_provider_error_response()
    {
        $this->fakeProvider();

        $this->callback(['error' => 'access_denied', 'code' => null])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('username');

        $this->assertGuest();
    }

    public function test_callback_rejects_id_token_with_wrong_nonce()
    {
        $this->fakeProvider(['nonce' => 'replayed-nonce']);
        User::factory()->create(['username' => 'oidcuser', 'activated' => 1]);

        $this->callback()->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_callback_rejects_id_token_issued_for_another_client()
    {
        $this->fakeProvider(['aud' => 'some-other-client']);
        User::factory()->create(['username' => 'oidcuser', 'activated' => 1]);

        $this->callback()->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_callback_rejects_id_token_from_another_issuer()
    {
        $this->fakeProvider(['iss' => 'https://evil.test']);
        User::factory()->create(['username' => 'oidcuser', 'activated' => 1]);

        $this->callback()->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_callback_rejects_expired_id_token()
    {
        $this->fakeProvider(['iat' => time() - 7200, 'exp' => time() - 3600]);
        User::factory()->create(['username' => 'oidcuser', 'activated' => 1]);

        $this->callback()->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_callback_rejects_failed_code_exchange()
    {
        $this->fakeProvider([], 400);
        User::factory()->create(['username' => 'oidcuser', 'activated' => 1]);

        $this->callback()->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_callback_does_not_create_unknown_users()
    {
        $this->fakeProvider();

        $this->callback()->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['username' => 'oidcuser']);
    }

    public function test_callback_rejects_deactivated_user()
    {
        $this->fakeProvider();
        User::factory()->create(['username' => 'oidcuser', 'activated' => 0]);

        $this->callback()->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_callback_does_not_repin_user_already_linked_to_another_subject()
    {
        $this->fakeProvider();
        $user = User::factory()->create([
            'username' => 'oidcuser',
            'activated' => 1,
            'oidc_issuer' => $this->issuer,
            'oidc_subject' => 'original-subject',
        ]);

        $this->callback()->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertSame('original-subject', $user->refresh()->oidc_subject);
    }
}
