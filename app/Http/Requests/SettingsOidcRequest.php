<?php

namespace App\Http\Requests;

class SettingsOidcRequest extends Request
{
    protected $rules = [
        'oidc_login' => 'nullable|boolean',
        'oidc_issuer' => 'nullable|required_if:oidc_login,1|url:http,https|max:191',
        'oidc_client_id' => 'nullable|required_if:oidc_login,1|string|max:191',
        'oidc_client_secret' => 'nullable|string|max:1024',
        'oidc_username_claim' => 'nullable|string|max:191|regex:/^[A-Za-z0-9_.:\/-]+$/',
    ];

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }
}
