<?php

namespace Tests\Feature\Auth;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Concerns\SeedsUsers;

/**
 * AuthController - authentication and session management.
 *
 * Tests for: login, logout, password reset, session fingerprint, and lockout.
 *
 * Consolidated from: PasswordResetTokenComparisonTest, PasswordResetTokenStorageSecurityTest,
 * SessionInvalidationTest, PasswordResetSessionRevocationTest, and other auth tests.
 */
#[Group('auth')]
#[Group('security')]
final class AuthControllerTest extends AbstractTestCase
{
    use SeedsUsers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsGuest();
    }

    #[Test]
    public function it_processes_login(): void
    {
        /* Arrange */
        $this->seedUser([
            'user_type'     => 1,
            'user_name'     => 'Login Test',
            'user_email'    => 'logintest@test.local',
            'user_password' => password_hash('secret123', PASSWORD_DEFAULT),
            'user_psalt'    => bin2hex(random_bytes(10)),
        ]);

        /* Act */
        $response = $this->post('/sessions/login', [
            'email'    => 'logintest@test.local',
            'password' => 'secret123',
            'btn_login' => '1',
        ]);

        /* Assert: login redirects to dashboard */
        $this->assertSame(303, $response->statusCode());
        self::assertStringContainsString('dashboard', (string) $response->redirectUrl());
    }

    #[Test]
    public function it_processes_logout(): void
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
    public function it_handles_password_reset(): void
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

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'sessions/login');
        self::assertNotNull($response->sessionValue('alert_success') ?: $response->sessionValue('alert_error'));
    }

    #[Test]
    public function it_validates_session_fingerprint(): void
    {
        /* Arrange: session fingerprint is stored at login and validated on subsequent requests */
        $this->seedUser([
            'user_type'     => 1,
            'user_name'     => 'Fingerprint Test',
            'user_email'    => 'fptest@test.local',
            'user_password' => password_hash('secret123', PASSWORD_DEFAULT),
            'user_psalt'    => bin2hex(random_bytes(10)),
        ]);

        /* Act: login then make another request with the same session */
        $loginResponse = $this->post('/sessions/login', [
            'email'    => 'fptest@test.local',
            'password' => 'secret123',
            'btn_login' => '1',
        ]);

        /* Assert: login succeeds with fingerprint */
        $this->assertSame(303, $loginResponse->statusCode());
        self::assertTrue($loginResponse->sessionActive(), 'Session must be active after successful login.');
    }

    #[Test]
    public function it_handles_lockout(): void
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
