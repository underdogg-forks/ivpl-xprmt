<?php

namespace Tests\Feature\Settings;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Concerns\SeedsUsers;

/**
 * SettingsController - application/modules/settings/controllers/Settings.php.
 *
 * Tests for settings management: general, invoices, quotes, etc.
 *
 * @see application/modules/settings/controllers/Settings.php
 */
#[Group('settings')]
#[Group('security')]
final class SettingsControllerTest extends AbstractTestCase
{
    use SeedsUsers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsAdmin(1);
    }

    #[Test]
    public function it_shows_general_settings(): void
    {
        /* Act */
        $response = $this->get('/settings');

        /* Assert */
        $this->assertResponseStatusCode($response, 200);
        $this->assertResponseBodyContains($response, 'settings');
    }

    #[Test]
    public function it_updates_general_settings(): void
    {
        /* Act */
        $response = $this->post('/settings', [
            'settings' => ['cron_key' => 'updated-cron-key-123'],
            'btn_submit' => '1',
        ]);

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'settings');
        $this->assertDatabaseHas('ip_settings', ['setting_key' => 'cron_key', 'setting_value' => 'updated-cron-key-123']);
    }

    #[Test]
    public function it_manages_logos(): void
    {
        /* Act: remove a logo that doesn't exist - should not crash */
        $response = $this->post('/settings/remove_logo/invoice', []);

        /* Assert: graceful handling of missing logo */
        $this->assertResponseRedirectsToRoute($response, 'settings');
    }
}
