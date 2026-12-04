@extends('layouts/default')

{{-- Page title --}}
@section('title')
    {{ trans('admin/settings/general.oidc_login') }}
    @parent
@stop

{{-- Page content --}}
@section('content')

    <x-container class="col-sm-10 col-sm-offset-1 col-md-8 col-md-offset-2">
        <x-form :route="route('settings.oidc.save')">
            <x-box>
                <x-slot:header>
                    <x-icon type="oidc"/> {{ trans('admin/settings/general.oidc_login') }}
                </x-slot:header>

                {{-- Single demo-mode banner. Renders nothing outside demo mode. --}}
                <x-demo-callout />

                <div class="col-md-12">

                    {{-- Read-only display of the callback URL to register at the
                         identity provider — not a form input. --}}
                    <div class="form-group">
                        <div class="col-md-3 control-label">
                            <strong>{{ trans('admin/settings/general.redirect_url') }}</strong>
                        </div>
                        <div class="col-md-8">
                            <p class="form-control-static"><code>{{ rtrim(config('app.url'), '/') }}/oidc/callback</code></p>
                            <p class="help-block">{{ trans('admin/settings/general.oidc_callback_help') }}</p>
                        </div>
                    </div>

                    <x-form.checkbox-row
                        name="oidc_login"
                        :label="trans('admin/settings/general.enable_oidc_login')"
                        :help_text="trans('admin/settings/general.enable_oidc_login_help')"
                        :item="$setting"
                        :disabled="config('app.lock_passwords') === true"
                    />

                    <x-form.row
                        :label="trans('admin/settings/general.oidc_issuer')"
                        name="oidc_issuer"
                        input_div_class="col-md-8"
                        :help_html="trans('admin/settings/general.oidc_issuer_help')"
                    >
                        <x-slot:input>
                            <x-input.text
                                name="oidc_issuer"
                                :value="old('oidc_issuer', $setting->oidc_issuer)"
                                :placeholder="trans('general.example') . 'https://login.example.com/realms/company'"
                                :disabled="config('app.lock_passwords') === true"
                            />
                        </x-slot:input>
                    </x-form.row>

                    <x-form.row
                        :label="trans('admin/settings/general.client_id')"
                        name="oidc_client_id"
                        input_div_class="col-md-8"
                    >
                        <x-slot:input>
                            <x-input.text
                                name="oidc_client_id"
                                :value="old('oidc_client_id', $setting->oidc_client_id)"
                                :disabled="config('app.lock_passwords') === true"
                            />
                        </x-slot:input>
                    </x-form.row>

                    {{-- The stored secret is never rendered back into the page. --}}
                    <x-form.row
                        :label="trans('admin/settings/general.client_secret')"
                        name="oidc_client_secret"
                        input_div_class="col-md-8"
                        :help_text="trans('admin/settings/general.oidc_client_secret_help')"
                    >
                        <x-slot:input>
                            <x-input.text
                                type="password"
                                name="oidc_client_secret"
                                value=""
                                autocomplete="off"
                                :placeholder="$setting->oidc_client_secret ? '••••••••••••' : ''"
                                :disabled="config('app.lock_passwords') === true"
                            />
                        </x-slot:input>
                    </x-form.row>

                    <x-form.row
                        :label="trans('admin/settings/general.oidc_username_claim')"
                        name="oidc_username_claim"
                        input_div_class="col-md-8"
                        :help_html="trans('admin/settings/general.oidc_username_claim_help')"
                    >
                        <x-slot:input>
                            <x-input.text
                                name="oidc_username_claim"
                                :value="old('oidc_username_claim', $setting->oidc_username_claim)"
                                placeholder="preferred_username"
                                :disabled="config('app.lock_passwords') === true"
                            />
                        </x-slot:input>
                    </x-form.row>

                </div>

                {{-- Explicit footer preserves the demo-mode-disabled save state
                     that the default x-box.footer doesn't offer. --}}
                <x-slot:customfooter>
                    <div class="box-footer">
                        <div class="text-left col-md-6">
                            <a class="btn btn-link text-left" href="{{ route('settings.index') }}">{{ trans('button.cancel') }}</a>
                        </div>
                        <div class="text-right col-md-6">
                            <x-button.submit class="btn-success" :disabled="config('app.lock_passwords') === true" />
                        </div>
                    </div>
                </x-slot:customfooter>
            </x-box>
        </x-form>
    </x-container>

@stop
