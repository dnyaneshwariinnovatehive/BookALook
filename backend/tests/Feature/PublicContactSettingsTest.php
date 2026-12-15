<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicContactSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_contact_uses_only_the_settings_saved_by_superadmin(): void
    {
        $admin = User::create([
            'name' => 'Super Admin', 'role' => 'superadmin', 'phone' => '9000000023',
            'password_hash' => bcrypt('test-password'),
        ]);
        $path = '/api/superadmin/settings/policy';
        $this->putJson($path, ['privacy_contact_email' => 'privacy@example.com'])->assertUnauthorized();
        $this->actingAs($admin, 'sanctum')->putJson($path, [
            'privacy_contact_email' => 'privacy@example.com',
            'social_instagram_url' => 'https://www.instagram.com/bookalook-test',
            'social_facebook_url' => '',
        ])->assertOk();
        $this->putJson($path, ['social_x_url' => 'javascript:alert(1)'])->assertUnprocessable();

        $this->getJson('/api/public/contact-details')
            ->assertOk()
            ->assertJsonCount(4)
            ->assertJsonPath('privacy_contact_email', 'privacy@example.com')
            ->assertJsonPath('social_instagram_url', 'https://www.instagram.com/bookalook-test')
            ->assertJsonPath('social_facebook_url', '');
    }
}
