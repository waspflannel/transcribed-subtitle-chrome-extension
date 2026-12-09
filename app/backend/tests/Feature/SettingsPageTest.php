<?php

namespace Tests\Feature;

use App\Support\WebsiteLocale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SettingsPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_page_renders_sections_versioned_assets_security_headers_and_guide_link(): void
    {
        $response = $this->get('/settings');

        $response
            ->assertOk()
            ->assertCookieMissing(config('session.cookie'))
            ->assertCookieMissing('XSRF-TOKEN')
            ->assertSee('<meta name="robots" content="noindex,nofollow">', false)
            ->assertSee(
                asset('css/site/settings.css').'?v='.filemtime(public_path('css/site/settings.css')),
                false,
            )
            ->assertSee(
                asset('js/settings-page.js').'?v='.filemtime(public_path('js/settings-page.js')),
                false,
            )
            ->assertSee('Audio transcription')
            ->assertSee('Speech-to-text providers')
            ->assertSee('Text analysis')
            ->assertSee('Translation, tokenization & readings')
            ->assertSee('Subscriptions')
            ->assertSee('Claude subscription')
            ->assertSee('Codex')
            ->assertSee('Storage')
            ->assertSee('Saved track retention')
            ->assertSee(
                '<a class="text-link" href="'.WebsiteLocale::route('marketing.home').'">How To Use</a>',
                false,
            );

        $this->assertStringContainsString(
            "script-src 'self'",
            (string) $response->headers->get('Content-Security-Policy'),
        );
    }

    public function test_home_page_links_to_settings_page(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee(
                '<a class="text-link" href="'.route('settings').'">Models &amp; API</a>',
                false,
            );
    }

    public function test_settings_page_rejects_public_ips_and_untrusted_hosts(): void
    {
        $this->get('http://untrusted.example/settings')
            ->assertForbidden();

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.8'])
            ->get('/settings')
            ->assertForbidden();
    }

    public function test_same_origin_web_client_can_save_and_read_sanitized_settings(): void
    {
        $origin = rtrim((string) config('app.url'), '/');
        $installId = 'web_'.str_repeat('a', 32);

        $this->withHeader('Origin', $origin)
            ->withExtensionInstall($installId)
            ->putJson('/v1/settings', [
                'providers' => [
                    'openrouter' => [
                        'apiKey' => 'web-client-secret-key',
                        'model' => 'anthropic/claude-sonnet-4',
                    ],
                ],
                'retentionDays' => 30,
            ])
            ->assertOk()
            ->assertJsonPath('providers.openrouter.configured', true)
            ->assertJsonPath('providers.openrouter.model', 'anthropic/claude-sonnet-4')
            ->assertJsonPath('retentionDays', 30)
            ->assertDontSee('web-client-secret-key');

        $stored = (string) DB::table('instance_settings')->value('values');
        $this->assertStringNotContainsString('web-client-secret-key', $stored);

        $this->withHeader('Origin', $origin)
            ->withExtensionInstall($installId)
            ->getJson('/v1/settings')
            ->assertOk()
            ->assertJsonPath('providers.openrouter.configured', true)
            ->assertJsonPath('providers.openrouter.model', 'anthropic/claude-sonnet-4')
            ->assertJsonPath('retentionDays', 30)
            ->assertDontSee('web-client-secret-key');
    }
}
