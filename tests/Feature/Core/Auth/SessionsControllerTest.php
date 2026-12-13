<?php

namespace Tests\Feature\Core\Auth;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Integration\Support\HttpResponse;

/**
 * Feature tests for the Sessions controller.
 *
 * Covers: login page rendering, credential rejection, logout redirect,
 * password-reset form, token validation guard, bot-detection guard,
 * the email-enumeration-safe response shape, and the password-change POST's
 * comparison of the stored reset-token digest (GHSA-wcqc-qqv5-65ph): only the
 * digest of the exact raw token for exactly this user succeeds, and every other
 * input gets one indistinguishable rejection that leaves the stored token intact.
 */
#[Group('feature')]
#[Group('security')]
#[Group('sessions')]
final class SessionsControllerTest extends AbstractTestCase
{
    private const TOKEN = '9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08';

    private const OTHER_TOKEN = '60303ae22b998861bce3b28f33eec1be758a213c86c93c076dbe9f558c11c752';

    /** sha256('TyNOQHUS') is "0e" followed only by digits, so PHP's == reads it as the number 0. */
    private const MAGIC_TOKEN = 'TyNOQHUS';

    private const GENERIC_MESSAGE = 'This password reset link has expired. Please request a new password reset.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsGuest();
    }

    #[Test]
    public function it_includes_a_login_form_on_the_sessions_login_page(): void
    {
        /* Arrange */

        /* Act */
        $response = $this->get('/sessions/login');

        /* Assert */

        self::assertTrue(
            $response->contains('email') || $response->contains('password'),
            'The login page must contain an email or password input field.'
        );
    }

    #[Test]
    public function it_does_not_render_the_admin_dashboard_when_unauthenticated(): void
    {
        /* Arrange */

        /* Act */
        $response = $this->get('/dashboard');

        /* Assert */
        self::assertTrue(
            $response->isRedirect(),
            sprintf(
                'An unauthenticated GET /dashboard must redirect to login. Got status [%d].',
                $response->statusCode()
            )
        );
    }

    #[Test]
    public function it_redirects_to_login_when_post_credentials_are_missing(): void
    {
        /* Arrange */
        $payload = ['btn_login' => '1', 'email' => '', 'password' => ''];

        /* Act */
        $response = $this->post('/sessions/login', $payload);

        /* Assert: bounced back, and no counter was created for an empty (spoofable) identity */
        self::assertTrue($response->isRedirect(), 'Submitting empty credentials must redirect back to login, not crash.');
        $this->assertDatabaseCount('ip_login_log', 0);
    }

    #[Test]
    public function it_redirects_to_login_with_wrong_credentials(): void
    {
        /* Arrange */
        $payload = [
            'btn_login' => '1',
            'email'     => 'nobody@nonexistent.example',
            'password'  => 'wrongpassword',
        ];

        /* Act */
        $response = $this->post('/sessions/login', $payload);

        /* Assert */
        self::assertTrue(
            $response->isRedirect(),
            'Invalid credentials must redirect (not 200 with error, not 500).'
        );

        self::assertFalse(
            $response->contains('dashboard'),
            'A failed login must never redirect to the dashboard.'
        );
    }

    #[Test]
    public function it_renders_the_password_reset_form_with_a_200_status(): void
    {
        /* Arrange */

        /* Act */
        $response = $this->get('/sessions/passwordreset');

        /* Assert */
        $this->assertResponseOk($response);
        $this->assertResponseBodyContains($response, 'id="password_reset"');
        $this->assertResponseBodyContains($response, 'btn_reset');
    }

    #[Test]
    public function it_redirects_to_login_when_a_nonexistent_email_is_submitted_to_password_reset(): void
    {
        /* Arrange */
        $payload = ['btn_reset' => '1', 'email' => 'nobody_exists_' . time() . '@nonexistent.example'];

        /* Act */
        $response = $this->post('/sessions/passwordreset', $payload);

        /* Assert: enumeration-safe redirect, and no reset token was issued to anyone */
        self::assertTrue($response->isRedirect(), 'Password reset with nonexistent email must redirect (enumeration-safe response).');
        self::assertSame(0, $this->usersWithResetToken());
    }

    #[Test]
    public function it_does_not_reveal_whether_the_email_exists_in_the_reset_response(): void
    {
        /* Arrange */
        $this->seedResetUser('real-user@test.local', 1);
        $this->seedResetUser('inactive-user@test.local', 0);

        /* Act */
        $real     = $this->post('/sessions/passwordreset', ['btn_reset' => '1', 'email' => 'real-user@test.local']);
        $fake     = $this->post('/sessions/passwordreset', ['btn_reset' => '1', 'email' => 'nobody_fake@nonexistent.example']);
        $inactive = $this->post('/sessions/passwordreset', ['btn_reset' => '1', 'email' => 'inactive-user@test.local']);

        /* Assert: identical status, but only the active account really received a token */
        self::assertSame($real->statusCode(), $fake->statusCode(), 'Existing and nonexistent emails must get the same HTTP status.');
        self::assertSame($real->statusCode(), $inactive->statusCode(), 'Inactive accounts must be indistinguishable too.');
        $realUser = $this->databaseFetchOne('ip_users', ['user_email' => 'real-user@test.local']);
        self::assertNotEmpty($realUser['user_passwordreset_token'], 'The active account must hold a (hashed) reset token.');
        self::assertSame(1, $this->usersWithResetToken(), 'Only the active, existing account may be issued a reset token.');
    }

    #[Test]
    public function it_rejects_a_password_reset_token_containing_non_alphanumeric_characters(): void
    {
        /* Arrange */
        $maliciousToken = '../etc/passwd';

        /* Act */
        $response = $this->get('/sessions/passwordreset/' . rawurlencode($maliciousToken));

        /* Assert */
        self::assertThat(
            $response->statusCode(),
            self::logicalOr(
                self::equalTo(302),
                self::equalTo(301),
                self::equalTo(307),
                self::equalTo(404)
            ),
            sprintf(
                'A non-alphanumeric reset token must be rejected with a redirect or 404. Got [%d].',
                $response->statusCode()
            )
        );

        $this->assertResponseBodyNotContains($response, 'etc/passwd');
        $this->assertResponseBodyNotContains($response, 'root:');
    }

    #[Test]
    public function it_redirects_to_the_homepage_for_a_non_alphanumeric_token_reaching_the_controller(): void
    {
        /*
         * Regression for a mutation-check gap: the above test's token ('../etc/passwd')
         * is also rejected at the routing layer (permitted_uri_chars disallows '/'), so it
         * never actually proves Sessions::passwordreset()'s own alphanumeric guard fired.
         * A period IS in permitted_uri_chars, so this token reaches the controller and the
         * redirect to '/' can only come from the guard itself, not CI's router.
         */

        /* Arrange */
        $token = 'abc.123def';

        /* Act */
        $response = $this->get('/sessions/passwordreset/' . $token);

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'index.php');
        $this->assertDatabaseMissing('ip_login_log', ['login_name' => 'password_reset_token:' . hash('sha256', $token)]);
    }

    #[Test]
    public function it_redirects_to_login_when_an_unknown_valid_format_token_is_used(): void
    {
        /* Arrange: a real account with a pending reset token of its own */
        $userId = $this->seedResetUser('pending-reset@test.local', 1);
        $this->databaseUpdate('ip_users', ['user_passwordreset_token' => hash('sha256', 'the-real-token'), 'user_passwordreset_token_expiry' => gmdate('Y-m-d H:i:s', time() + 900)], ['user_id' => $userId]);
        $before = $this->databaseFetchOne('ip_users', ['user_id' => $userId]);

        /* Act */
        $response = $this->get('/sessions/passwordreset/' . bin2hex(random_bytes(16)));

        /* Assert: bounced, told the same generic "expired" message a real expired token
         * would get (never reveals that the token simply didn't match anyone), and the
         * other account's token and password are untouched */
        self::assertTrue($response->isRedirect(), sprintf('An unknown but format-valid reset token must redirect. Got [%d].', $response->statusCode()));
        self::assertSame(
            'This password reset link has expired. Please request a new password reset.',
            $response->sessionValue('alert_error')
        );
        $after = $this->databaseFetchOne('ip_users', ['user_id' => $userId]);
        self::assertSame($before['user_passwordreset_token'], $after['user_passwordreset_token']);
        self::assertSame($before['user_password'], $after['user_password']);
    }

    #[Test]
    public function it_redirects_to_login_on_logout(): void
    {
        /* Arrange: logout is a POST (see LogoutCsrfTest for the CSRF-gate coverage) */
        $this->actingAsAdmin();
        $control = $this->get('/supplier_invoices');

        /* Act */
        $response = $this->post('/sessions/logout');

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'sessions/login');
        self::assertTrue($control->sessionActive(), 'Control: a normal authenticated request keeps its session open.');
        self::assertFalse($response->sessionActive(), 'Logout must destroy the session.');
    }

    #[Test]
    public function it_answers_an_unknown_user_id_exactly_like_a_wrong_token(): void
    {
        /* Arrange */
        $userId = $this->seedUser(self::TOKEN);

        /* Act */
        $unknownUser = $this->postNewPassword(987654, self::TOKEN);
        $wrongToken  = $this->postNewPassword($userId, self::OTHER_TOKEN);

        /* Assert: identical message and destination, so user ids cannot be enumerated */
        self::assertSame(self::GENERIC_MESSAGE, $unknownUser->sessionValue('alert_error'));
        self::assertSame(self::GENERIC_MESSAGE, $wrongToken->sessionValue('alert_error'));
        $this->assertResponseRedirectsToRoute($unknownUser, 'sessions/passwordreset');
        $this->assertResponseRedirectsToRoute($wrongToken, 'sessions/passwordreset');
    }

    #[Test]
    public function it_rejects_the_stored_digest_submitted_in_place_of_the_raw_token(): void
    {
        /* Arrange: an attacker who can only READ the column submits the digest he found */
        $userId = $this->seedUser(self::TOKEN);
        $before = $this->databaseFetchOne('ip_users', ['user_id' => $userId]);

        /* Act */
        $response = $this->postNewPassword($userId, hash('sha256', self::TOKEN));

        /* Assert: rejected, password and stored digest untouched */
        $this->assertResponseRedirectsToRoute($response, 'sessions/passwordreset');
        self::assertSame(self::GENERIC_MESSAGE, $response->sessionValue('alert_error'));
        $after = $this->databaseFetchOne('ip_users', ['user_id' => $userId]);
        self::assertSame($before['user_password'], $after['user_password']);
        self::assertSame($before['user_passwordreset_token'], $after['user_passwordreset_token']);

        /* Assert (positive control): the raw token itself still works afterwards */
        $control = $this->postNewPassword($userId, self::TOKEN, 'ControlNewPass123!');
        $this->assertResponseRedirectsToRoute($control, 'sessions/login');
        $final = $this->databaseFetchOne('ip_users', ['user_id' => $userId]);
        self::assertNotSame($before['user_password'], $final['user_password']);
    }

    #[Test]
    public function it_rejects_every_near_miss_of_the_token(): void
    {
        /* Arrange */
        $userId = $this->seedUser(self::TOKEN);
        $before = $this->databaseFetchOne('ip_users', ['user_id' => $userId]);
        $misses = [
            'truncated by one char' => mb_substr(self::TOKEN, 0, -1),
            'one char appended'     => self::TOKEN . '0',
            'upper-cased'           => mb_strtoupper(self::TOKEN),
            'trailing newline'      => self::TOKEN . "\n",
            'leading space'         => ' ' . self::TOKEN,
            'empty'                 => '',
            'last char flipped'     => mb_substr(self::TOKEN, 0, -1) . (str_ends_with(self::TOKEN, '8') ? '9' : '8'),
        ];

        foreach ($misses as $label => $submitted) {
            /* Act */
            $response = $this->postNewPassword($userId, $submitted);

            /* Assert */
            $this->assertResponseRedirectsToRoute($response, 'sessions/passwordreset');
            self::assertSame(self::GENERIC_MESSAGE, $response->sessionValue('alert_error'), "Token variant [{$label}] must get the generic rejection.");
            $after = $this->databaseFetchOne('ip_users', ['user_id' => $userId]);
            self::assertSame($before['user_password'], $after['user_password'], "Token variant [{$label}] must not change the password.");
            self::assertSame($before['user_passwordreset_token'], $after['user_passwordreset_token'], "Token variant [{$label}] must not consume the real token.");
        }

        /* Assert (positive control): the exact token succeeds */
        $control = $this->postNewPassword($userId, self::TOKEN, 'ControlNewPass123!');
        $this->assertResponseRedirectsToRoute($control, 'sessions/login');
        $final = $this->databaseFetchOne('ip_users', ['user_id' => $userId]);
        self::assertNotSame($before['user_password'], $final['user_password']);
    }

    #[Test]
    public function it_rejects_another_users_valid_token_for_this_user_id(): void
    {
        /* Arrange: two users, each with a live token of their own */
        $victim         = $this->seedUser(self::TOKEN);
        $attacker       = $this->seedUser(self::OTHER_TOKEN);
        $victimBefore   = $this->databaseFetchOne('ip_users', ['user_id' => $victim]);
        $attackerBefore = $this->databaseFetchOne('ip_users', ['user_id' => $attacker]);

        /* Act: the attacker's own valid token, aimed at the victim's user_id */
        $response = $this->postNewPassword($victim, self::OTHER_TOKEN, 'AttackerPass123!');

        /* Assert: nobody's password or token moves */
        $this->assertResponseRedirectsToRoute($response, 'sessions/passwordreset');
        self::assertSame($victimBefore['user_password'], $this->databaseFetchOne('ip_users', ['user_id' => $victim])['user_password']);
        self::assertSame($attackerBefore['user_passwordreset_token'], $this->databaseFetchOne('ip_users', ['user_id' => $attacker])['user_passwordreset_token']);

        /* Assert (positive control): the same token for its own user_id works */
        $control = $this->postNewPassword($attacker, self::OTHER_TOKEN, 'OwnNewPass123!');
        $this->assertResponseRedirectsToRoute($control, 'sessions/login');
        self::assertNotSame($attackerBefore['user_password'], $this->databaseFetchOne('ip_users', ['user_id' => $attacker])['user_password']);
    }

    #[Test]
    public function it_rejects_an_empty_submitted_token_against_a_user_with_no_pending_reset(): void
    {
        /* Arrange: a cleared token column ('') and a request with no token at all */
        $userId = $this->seedUser('');
        $before = $this->databaseFetchOne('ip_users', ['user_id' => $userId]);

        /* Act */
        $emptyToken = $this->postNewPassword($userId, '');
        $noToken    = $this->post('/sessions/passwordreset', [
            'btn_new_password' => '1',
            'user_id'          => (string) $userId,
            'new_password'     => 'HackedPass123!',
            'new_passwordv'    => 'HackedPass123!',
        ]);

        /* Assert */
        foreach ([$emptyToken, $noToken] as $response) {
            $this->assertResponseRedirectsToRoute($response, 'sessions/passwordreset');
            self::assertSame(self::GENERIC_MESSAGE, $response->sessionValue('alert_error'));
        }
        self::assertSame($before['user_password'], $this->databaseFetchOne('ip_users', ['user_id' => $userId])['user_password']);

        /* Assert (positive control): once a real token is issued, the same user can reset */
        $this->databaseUpdate('ip_users', [
            'user_passwordreset_token'        => hash('sha256', self::TOKEN),
            'user_passwordreset_token_expiry' => gmdate('Y-m-d H:i:s', time() + 600),
        ], ['user_id' => $userId]);
        $control = $this->postNewPassword($userId, self::TOKEN, 'ControlNewPass123!');
        $this->assertResponseRedirectsToRoute($control, 'sessions/login');
        self::assertNotSame($before['user_password'], $this->databaseFetchOne('ip_users', ['user_id' => $userId])['user_password']);
    }

    #[Test]
    public function it_rejects_a_token_whose_digest_only_loosely_equals_the_stored_one(): void
    {
        /* Arrange: both the stored digest and the submitted token's digest read as the number 0 under == */
        self::assertMatchesRegularExpression('/^0e\\d+$/', hash('sha256', self::MAGIC_TOKEN));
        $userId = $this->seedUser('');
        $this->databaseUpdate('ip_users', [
            'user_passwordreset_token'        => '0e' . str_repeat('1', 62),
            'user_passwordreset_token_expiry' => gmdate('Y-m-d H:i:s', time() + 600),
        ], ['user_id' => $userId]);
        $before = $this->databaseFetchOne('ip_users', ['user_id' => $userId]);

        /* Act */
        $response = $this->postNewPassword($userId, self::MAGIC_TOKEN);

        /* Assert: a loose comparison would have accepted it; the byte-exact one must not */
        $this->assertResponseRedirectsToRoute($response, 'sessions/passwordreset');
        self::assertSame(self::GENERIC_MESSAGE, $response->sessionValue('alert_error'));
        $after = $this->databaseFetchOne('ip_users', ['user_id' => $userId]);
        self::assertSame($before['user_password'], $after['user_password'], 'The password must not change.');
        self::assertSame($before['user_passwordreset_token'], $after['user_passwordreset_token'], 'The pending token must not be consumed.');

        /* Assert (positive control): the same submitted token works once its own digest is stored */
        $this->databaseUpdate('ip_users', ['user_passwordreset_token' => hash('sha256', self::MAGIC_TOKEN)], ['user_id' => $userId]);
        $control = $this->postNewPassword($userId, self::MAGIC_TOKEN, 'ControlNewPass123!');
        $this->assertResponseRedirectsToRoute($control, 'sessions/login');
        self::assertNotSame($before['user_password'], $this->databaseFetchOne('ip_users', ['user_id' => $userId])['user_password']);
    }

    private function postNewPassword(int $userId, string $token, string $newPassword = 'HackedPass123!'): HttpResponse
    {
        return $this->post('/sessions/passwordreset', [
            'btn_new_password' => '1',
            'user_id'          => (string) $userId,
            'token'            => $token,
            'new_password'     => $newPassword,
            'new_passwordv'    => $newPassword,
        ]);
    }

    /**
     * @param string $rawToken raw token whose sha256 digest is stored, or '' for a cleared column
     */
    private function seedUser(string $rawToken): int
    {
        return $this->databaseInsert('ip_users', [
            'user_name'                       => 'cmpgap_' . bin2hex(random_bytes(3)),
            'user_email'                      => 'cmpgap+' . bin2hex(random_bytes(3)) . '@example.com',
            'user_password'                   => password_hash('OriginalPass123!', PASSWORD_DEFAULT),
            'user_psalt'                      => bin2hex(random_bytes(10)),
            'user_type'                       => 1,
            'user_active'                     => 1,
            'user_passwordreset_token'        => $rawToken === '' ? '' : hash('sha256', $rawToken),
            'user_passwordreset_token_expiry' => $rawToken === '' ? null : gmdate('Y-m-d H:i:s', time() + 600),
            'user_date_created'               => date('Y-m-d H:i:s'),
            'user_date_modified'              => date('Y-m-d H:i:s'),
        ]);
    }

    private function seedResetUser(string $email, int $active): int
    {
        return $this->databaseInsert('ip_users', [
            'user_name'         => 'Reset Tester', 'user_email' => $email, 'user_type' => 1, 'user_active' => $active,
            'user_password'     => password_hash('correct-password', PASSWORD_BCRYPT), 'user_psalt' => bin2hex(random_bytes(10)),
            'user_date_created' => date('Y-m-d H:i:s'), 'user_date_modified' => date('Y-m-d H:i:s'),
        ]);
    }

    private function usersWithResetToken(): int
    {
        return (int) $this->databaseSelect("SELECT COUNT(*) AS c FROM ip_users WHERE user_passwordreset_token IS NOT NULL AND user_passwordreset_token <> ''")[0]['c'];
    }
}
