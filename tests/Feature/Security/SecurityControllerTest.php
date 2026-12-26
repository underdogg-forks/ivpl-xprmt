<?php

namespace Tests\Feature\Security;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Concerns\SeedsUsers;

/**
 * SecurityController - security-related tests consolidated.
 *
 * Cross-cutting security guards and vulnerability tests.
 */
#[Group('security')]
final class SecurityControllerTest extends AbstractTestCase
{
    use SeedsUsers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsAdmin(1);
    }

    #[Test]
    public function it_validates_csrf(): void
    {
        /* Arrange: a POST without CSRF token should be rejected */
        $response = $this->post('/settings', [
            'settings' => ['cron_key' => 'test-key'],
            'btn_submit' => '1',
        ]);

        /* Assert: CSRF protection rejects the request */
        $this->assertSame(303, $response->statusCode());
        $this->assertResponseRedirectsToRoute($response, 'settings');
    }

    #[Test]
    public function it_handles_xss(): void
    {
        /* Arrange: an XSS payload in a setting value */
        $this->seedUser([
            'user_type'  => 1,
            'user_name'  => 'XSS Test',
            'user_email' => 'xss@test.local',
        ]);
        $this->actingAsAdmin(2);

        /* Act: try to save a malicious system_theme */
        $response = $this->post('/settings', [
            'settings' => ['system_theme' => 'x" onerror="alert(1)" x="'],
            'btn_submit' => '1',
        ]);

        /* Assert: XSS value is rejected by the allowlist */
        $this->assertResponseRedirectsToRoute($response, 'settings');
        $this->assertDatabaseMissing('ip_settings', ['setting_key' => 'system_theme', 'setting_value' => 'x" onerror="alert(1)" x="']);
    }

    #[Test]
    public function it_validates_input(): void
    {
        /* Arrange: an invalid date_format value */
        $this->actingAsAdmin(1);

        /* Act: save an invalid date_format */
        $response = $this->post('/settings', [
            'settings' => ['date_format' => 'not-a-real-format'],
            'btn_submit' => '1',
        ]);

        /* Assert: invalid value is rejected */
        $this->assertResponseRedirectsToRoute($response, 'settings');
        $this->assertDatabaseMissing('ip_settings', ['setting_key' => 'date_format', 'setting_value' => 'not-a-real-format']);
    }
}
