<?php

namespace Tests\Feature\Settings;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

class OidcSettingsTest extends TestCase
{
    public function test_page_renders()
    {
        $this->settings->set(['oidc_client_secret' => Crypt::encryptString('stored-secret')]);

        $this->actingAs(User::factory()->superuser()->create())
            ->get(route('settings.oidc.index'))
            ->assertOk()
            ->assertDontSee('stored-secret')
            ->assertDontSee(Setting::getSettings()->oidc_client_secret);
    }

    public function test_requires_permission()
    {
        $this->actingAs(User::factory()->create())
            ->get(route('settings.oidc.index'))
            ->assertForbidden();

        $this->actingAs(User::factory()->create())
            ->post(route('settings.oidc.save'), ['oidc_login' => '1'])
            ->assertForbidden();
    }

    public function test_settings_can_be_saved_with_encrypted_client_secret()
    {
        $this->actingAs(User::factory()->superuser()->create())
            ->post(route('settings.oidc.save'), [
                'oidc_login' => '1',
                'oidc_issuer' => 'https://idp.example.com/realms/company',
                'oidc_client_id' => 'snipe-it',
                'oidc_client_secret' => 'plain-secret',
                'oidc_username_claim' => 'email',
            ])
            ->assertRedirect(route('settings.index'))
            ->assertSessionHasNoErrors();

        $setting = Setting::first();
        $this->assertEquals(1, $setting->oidc_login);
        $this->assertSame('https://idp.example.com/realms/company', $setting->oidc_issuer);
        $this->assertSame('snipe-it', $setting->oidc_client_id);
        $this->assertSame('email', $setting->oidc_username_claim);
        $this->assertNotSame('plain-secret', $setting->oidc_client_secret);
        $this->assertSame('plain-secret', Crypt::decryptString($setting->oidc_client_secret));
    }

    public function test_blank_client_secret_keeps_the_stored_one()
    {
        $stored = Crypt::encryptString('stored-secret');
        $this->settings->set(['oidc_client_secret' => $stored]);

        $this->actingAs(User::factory()->superuser()->create())
            ->post(route('settings.oidc.save'), [
                'oidc_login' => '1',
                'oidc_issuer' => 'https://idp.example.com',
                'oidc_client_id' => 'snipe-it',
                'oidc_client_secret' => '',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame($stored, Setting::first()->oidc_client_secret);
    }

    public function test_enabling_requires_issuer_client_id_and_secret()
    {
        $this->actingAs(User::factory()->superuser()->create())
            ->post(route('settings.oidc.save'), ['oidc_login' => '1'])
            ->assertSessionHasErrors(['oidc_issuer', 'oidc_client_id']);

        $this->actingAs(User::factory()->superuser()->create())
            ->post(route('settings.oidc.save'), [
                'oidc_login' => '1',
                'oidc_issuer' => 'https://idp.example.com',
                'oidc_client_id' => 'snipe-it',
            ])
            ->assertSessionHasErrors('oidc_client_secret');

        $this->assertEquals(0, Setting::first()->oidc_login);
    }

    public function test_issuer_must_be_a_url()
    {
        $this->actingAs(User::factory()->superuser()->create())
            ->post(route('settings.oidc.save'), [
                'oidc_issuer' => 'not a url',
            ])
            ->assertSessionHasErrors('oidc_issuer');
    }
}
