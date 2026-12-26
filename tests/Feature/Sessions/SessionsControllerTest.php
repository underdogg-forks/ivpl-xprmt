<?php

namespace Tests\Feature\Sessions;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Concerns\SeedsUsers;

/**
 * SessionsController - application/modules/sessions/controllers/Sessions.php.
 *
 * Tests for session management: login, logout, password reset, and lockout.
 *
 * @see application/modules/sessions/controllers/Sessions.php
 */
#[Group('sessions')]
#[Group('security')]
final class SessionsControllerTest extends AbstractTestCase
{
    use SeedsUsers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsGuest();
    }

    #[Test]
    public function it_shows_the_login_form(): void
    {
        /* Act */
        $response = $this->get('/sessions/login');

        /* Assert */
        $this->assertResponseStatusCode($response, 200);
        $this->assertResponseBodyContains($response, 'email');
        $this->assertResponseBodyContains($response, 'password');
    }

    #[Test]
    public function it_refuses_login_with_wrong_password(): void
    {
        /* Arrange */
        $this->seedUser([
            'user_type'     => 1,
            'user_name'     => 'Test Admin',
            'user_email'    => 'admin@test.local',
            'user_password' => password_hash('secret123', PASSWORD_DEFAULT),
            'user_psalt'    => bin2hex(random_bytes(10)),
        ]);

        /* Act */
        $response = $this->post('/sessions/login', [
            'email'    => 'admin@test.local',
            'password' => 'wrongpassword',
            'btn_login' => '1',
        ]);

        /* Assert: bounced back to login, never to dashboard */
        $this->assertResponseRedirectsToRoute($response, 'sessions/login');
        self::assertFalse($response->contains('dashboard'), 'A failed login must never redirect to the dashboard.');
    }

    #[Test]
    public function it_processes_logout_and_destroys_the_session(): void
    {
        /* Arrange */
        $this->actingAsAdmin(1);

        /* Act */
        $response = $this->post('/sessions/logout');

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'sessions/login');
        self::assertFalse($response->sessionActive(), 'Logout must destroy the session.');
    }

    #[Test]
    public function it_handles_a_password_reset_request_for_an_existing_active_user(): void
    {
        /* Arrange */
        $this->seedUser([
            'user_type'     => 1,
            'user_name'     => 'Test Admin',
            'user_email'    => 'admin@test.local',
            'user_active'   => 1,
            'user_password' => password_hash('secret123', PASSWORD_DEFAULT),
            'user_psalt'    => bin2hex(random_bytes(10)),
        ]);

        /* Act */
        $response = $this->post('/sessions/passwordreset', [
            'email'    => 'admin@test.local',
            'btn_reset' => '1',
        ]);

        /* Assert: enumeration-safe redirect with some flash message set */
        $this->assertResponseRedirectsToRoute($response, 'sessions/login');
        self::assertNotNull(
            $response->sessionValue('alert_success') ?: $response->sessionValue('alert_error'),
            'A flash message must be set after a password reset request.'
        );
        // A reset token is issued to the active account (cleared only when the new
        // password is actually set, not at request time).
        $this->assertDatabaseHas('ip_users', [
            'user_email'             => 'admin@test.local',
        ]);
        $user = $this->databaseFetchOne('ip_users', ['user_email' => 'admin@test.local']);
        self::assertNotEmpty($user['user_passwordreset_token'], 'A reset token must be stored for the active account.');
    }

    #[Test]
    public function it_refuses_a_password_reset_for_a_nonexistent_email(): void
    {
        /* Act */
        $response = $this->post('/sessions/passwordreset', [
            'email'    => 'nonexistent@test.local',
            'btn_reset' => '1',
        ]);

        /* Assert: same success message to prevent enumeration */
        $this->assertResponseRedirectsToRoute($response, 'sessions/login');
        self::assertSame(
            'Email successfully sent',
            $response->sessionValue('alert_success')
        );
    }

    #[Test]
    public function it_handles_lockout_after_multiple_failed_logins(): void
    {
        /* Arrange */
        $this->seedUser([
            'user_type'     => 1,
            'user_name'     => 'Locked User',
            'user_email'    => 'locked@test.local',
            'user_password' => password_hash('secret123', PASSWORD_DEFAULT),
            'user_psalt'    => bin2hex(random_bytes(10)),
        ]);

        /* Act: 10 failed login attempts */
        for ($i = 0; $i < 10; $i++) {
            $this->post('/sessions/login', [
                'email'    => 'locked@test.local',
                'password' => 'wrongpassword',
                'btn_login' => '1',
            ]);
        }

        /* Assert: the 11th attempt should still redirect (rate limited) */
        $response = $this->post('/sessions/login', [
            'email'    => 'locked@test.local',
            'password' => 'wrongpassword',
            'btn_login' => '1',
        ]);

        $this->assertResponseRedirectsToRoute($response, 'sessions/login');
    }
}
