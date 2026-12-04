<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\Oidc\OidcLoginService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Browser login through an OpenID Connect provider (authorization-code flow
 * with PKCE). The protocol work lives in OidcLoginService; this controller
 * only owns the per-login session state and the redirects.
 */
class OidcController extends Controller
{
    private const SESSION_KEY = 'oidc_login';

    public function __construct(protected OidcLoginService $oidc) {}

    /**
     * Send the browser to the provider's sign-in page.
     */
    public function redirect(Request $request): RedirectResponse
    {
        if (! $this->oidc->isEnabled()) {
            return $this->loginFailed();
        }

        $state = Str::random(40);
        $nonce = Str::random(40);
        $codeVerifier = Str::random(64);

        try {
            $authorizationUrl = $this->oidc->authorizationUrl($state, $nonce, $codeVerifier);
        } catch (\Throwable $e) {
            Log::warning('[OIDC] Could not start login', ['error' => $e->getMessage()]);

            return $this->loginFailed();
        }

        $request->session()->put(self::SESSION_KEY, [
            'state' => $state,
            'nonce' => $nonce,
            'code_verifier' => $codeVerifier,
        ]);

        return redirect()->away($authorizationUrl);
    }

    /**
     * Handle the provider's redirect back and sign the user in.
     */
    public function callback(Request $request): RedirectResponse
    {
        // Single use: a replayed or second callback finds nothing to match.
        $pending = $request->session()->pull(self::SESSION_KEY);

        if (! $this->oidc->isEnabled()) {
            return $this->loginFailed();
        }

        $state = $request->query('state');
        $code = $request->query('code');

        if (! is_array($pending) || ! is_string($state) || ! hash_equals((string) $pending['state'], $state)) {
            Log::debug('[OIDC] Callback rejected: missing or mismatched state');

            return $this->loginFailed();
        }

        if ($request->has('error') || ! is_string($code) || $code === '') {
            Log::debug('[OIDC] Callback hit without a code', ['error' => $request->query('error')]);

            return $this->loginFailed();
        }

        $user = $this->oidc->userFromAuthorizationCode($code, $pending['nonce'], $pending['code_verifier']);

        if ($user === null) {
            return $this->loginFailed();
        }

        Auth::login($user);

        $user->last_login = now();
        $user->saveQuietly();

        return redirect()->route('home');
    }

    private function loginFailed(): RedirectResponse
    {
        return redirect()->route('login')
            ->withErrors(['username' => [trans('auth/general.oidc_login_failed')]]);
    }
}
