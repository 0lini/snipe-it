<?php

namespace App\Services\Oidc;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Interactive (browser) login against a single OpenID Connect provider using
 * the authorization-code flow with PKCE. Configured from Admin Settings, not
 * from config/oidc.php -- that file only governs API bearer tokens.
 *
 * Endpoints come from the issuer's discovery document. The returned ID token
 * is verified by OidcTokenValidator (signature, issuer, audience, expiry) and
 * mapped to an existing user by OidcUserResolver; users are never created.
 */
class OidcLoginService
{
    public const DEFAULT_USERNAME_CLAIM = 'preferred_username';

    public function __construct(
        protected OidcTokenValidator $validator,
        protected OidcUserResolver $resolver,
    ) {}

    public function isEnabled(): bool
    {
        $settings = Setting::getSettings();

        return $settings !== null
            && $settings->oidc_login == '1'
            && ! empty($settings->oidc_issuer)
            && ! empty($settings->oidc_client_id)
            && ! empty($settings->oidc_client_secret);
    }

    public function redirectUri(): string
    {
        return rtrim((string) config('app.url'), '/').'/oidc/callback';
    }

    /**
     * Build the provider's authorization URL.
     *
     * @throws \Throwable when the discovery document cannot be loaded
     */
    public function authorizationUrl(string $state, string $nonce, string $codeVerifier): string
    {
        $endpoint = $this->discovery()['authorization_endpoint'];

        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => Setting::getSettings()->oidc_client_id,
            'redirect_uri' => $this->redirectUri(),
            'scope' => 'openid profile email',
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => $this->codeChallenge($codeVerifier),
            'code_challenge_method' => 'S256',
        ]);

        return $endpoint.(str_contains($endpoint, '?') ? '&' : '?').$query;
    }

    /**
     * Complete the flow: swap the authorization code for an ID token, verify
     * it, and return the matching Snipe-IT user. Returns null on any failure;
     * the reason is logged, never shown to the browser.
     */
    public function userFromAuthorizationCode(string $code, string $nonce, string $codeVerifier): ?User
    {
        $settings = Setting::getSettings();

        try {
            $issuer = $this->issuer();
            $idToken = $this->exchangeCodeForIdToken($code, $codeVerifier);
        } catch (\Throwable $e) {
            Log::warning('[OIDC] Authorization code exchange failed', ['error' => $e->getMessage()]);

            return null;
        }

        $claims = $this->validator->validateAgainst($idToken, [$issuer], [$settings->oidc_client_id]);
        if ($claims === null) {
            return null;
        }

        if (! is_string($claims['nonce'] ?? null) || ! hash_equals($nonce, $claims['nonce'])) {
            Log::warning('[OIDC] Rejected ID token: nonce mismatch');

            return null;
        }

        // With several audiences the token must say which client it was issued to.
        if (is_array($claims['aud'] ?? null) && count($claims['aud']) > 1
            && ($claims['azp'] ?? null) !== $settings->oidc_client_id) {
            Log::warning('[OIDC] Rejected ID token: authorized party mismatch');

            return null;
        }

        return $this->resolver->resolveForLogin(
            $claims,
            $settings->oidc_username_claim ?: self::DEFAULT_USERNAME_CLAIM
        );
    }

    protected function exchangeCodeForIdToken(string $code, string $codeVerifier): string
    {
        $settings = Setting::getSettings();
        $discovery = $this->discovery();
        $clientSecret = $this->clientSecret();

        $form = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->redirectUri(),
            'code_verifier' => $codeVerifier,
        ];

        $request = Http::timeout(10)->asForm()->acceptJson();

        // client_secret_basic is the OIDC default; only fall back to sending
        // the secret in the body when the provider says it does not offer it.
        $authMethods = (array) ($discovery['token_endpoint_auth_methods_supported'] ?? ['client_secret_basic']);
        if (in_array('client_secret_basic', $authMethods, true) || ! in_array('client_secret_post', $authMethods, true)) {
            $request = $request->withBasicAuth(rawurlencode($settings->oidc_client_id), rawurlencode($clientSecret));
        } else {
            $form['client_id'] = $settings->oidc_client_id;
            $form['client_secret'] = $clientSecret;
        }

        $idToken = $request->post($discovery['token_endpoint'], $form)->throw()->json('id_token');

        if (! is_string($idToken) || $idToken === '') {
            throw new \RuntimeException('Token response did not include an id_token');
        }

        return $idToken;
    }

    /**
     * The provider's discovery document. Shares its cache entry with
     * OidcTokenValidator, so the JWKS lookup does not fetch it a second time.
     *
     * @return array<string, mixed>
     */
    protected function discovery(): array
    {
        $configured = rtrim((string) Setting::getSettings()->oidc_issuer, '/');
        $wellKnown = $configured.'/.well-known/openid-configuration';

        $document = Cache::remember('oidc_disco_'.md5($configured), 3600, function () use ($wellKnown) {
            return Http::timeout(5)->get($wellKnown)->throw()->json();
        });

        foreach (['issuer', 'authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $required) {
            if (! is_array($document) || empty($document[$required]) || ! is_string($document[$required])) {
                throw new \RuntimeException('OIDC discovery for '.$configured.' has no '.$required);
            }
        }

        if (rtrim($document['issuer'], '/') !== $configured) {
            throw new \RuntimeException('OIDC discovery issuer does not match the configured issuer');
        }

        return $document;
    }

    /**
     * The issuer exactly as the provider puts it in the `iss` claim. Taken
     * from the discovery document because providers disagree on a trailing
     * slash (Auth0 has one, most do not) and `iss` must match byte for byte.
     */
    protected function issuer(): string
    {
        return $this->discovery()['issuer'];
    }

    protected function clientSecret(): string
    {
        try {
            return Crypt::decryptString((string) Setting::getSettings()->oidc_client_secret);
        } catch (DecryptException $e) {
            throw new \RuntimeException('The stored OIDC client secret could not be decrypted; re-enter it in Admin Settings');
        }
    }

    protected function codeChallenge(string $codeVerifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');
    }
}
