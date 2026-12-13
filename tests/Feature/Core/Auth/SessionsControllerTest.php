<?php

namespace Tests\Feature\Core\Auth;

use PhpParser\Node;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;

/**
 * Sessions controller: application/modules/sessions/controllers/Sessions.php, with Mdl_sessions::auth() behind
 * POST /sessions/login. Covers who may sign in: the active flag, the legacy md5 route (accounts that have not
 * logged in since the salted-hash migration, user_psalt empty) and its hash comparison; and the password-change POST's
 * comparison of the stored reset-token digest (GHSA-wcqc-qqv5-65ph) and where the reset token is stored
 * (GHSA-wj5p-5jfj-vjxm).
 */
final class SessionsControllerTest extends AbstractTestCase
{
    /** sha256('TyNOQHUS') is "0e" followed only by digits, so PHP's == reads it as the number 0. */
    private const MAGIC_TOKEN = 'TyNOQHUS';

    private const RESET_EXPIRED = 'This password reset link has expired. Please request a new password reset.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsGuest();
    }

    #[Test]
    public function it_denies_a_deactivated_legacy_md5_account_even_with_the_correct_password(): void
    {
        /* Arrange */
        $email = 'legacy-inactive@test.local';
        $this->seedUser($email, ['user_active' => 0, 'user_psalt' => '', 'user_password' => md5('legacy-pass')]);

        /* Act */
        $response = $this->post('/sessions/login', ['btn_login' => '1', 'email' => $email, 'password' => 'legacy-pass']);

        /* Assert */
        self::assertTrue($response->isRedirect());
        self::assertFalse(str_contains($response->redirectUrl(), 'dashboard'), 'A deactivated legacy account must not reach the dashboard.');
        self::assertArrayNotHasKey('user_id', $response->session());
    }

    #[Test]
    public function it_denies_an_account_whose_active_flag_is_not_exactly_one(): void
    {
        /* Arrange: any value other than 1 is not "active" */
        $email = 'active-two@test.local';
        $this->seedUser($email, ['user_active' => 2]);

        /* Act */
        $response = $this->post('/sessions/login', ['btn_login' => '1', 'email' => $email, 'password' => 'correct-password']);

        /* Assert */
        self::assertFalse(str_contains($response->redirectUrl(), 'dashboard'));
        self::assertArrayNotHasKey('user_id', $response->session());
    }

    #[Test]
    public function it_logs_in_an_active_legacy_md5_account_and_upgrades_its_stored_hash(): void
    {
        /* Arrange */
        $email  = 'legacy-active@test.local';
        $userId = $this->seedUser($email, ['user_psalt' => '', 'user_password' => md5('legacy-pass')]);

        /* Act */
        $response = $this->post('/sessions/login', ['btn_login' => '1', 'email' => $email, 'password' => 'legacy-pass']);

        /* Assert: signed in, and the md5 hash was replaced by a salted one */
        $this->assertResponseRedirectsToRoute($response, 'dashboard');
        self::assertSame((string) $userId, (string) $response->sessionValue('user_id'));
        $row = $this->databaseFetchOne('ip_users', ['user_id' => $userId]);
        self::assertNotSame(md5('legacy-pass'), $row['user_password'], 'The legacy md5 hash must be upgraded on first login.');
        self::assertNotSame('', (string) $row['user_psalt']);
    }

    #[Test]
    public function it_refuses_a_different_password_whose_md5_is_also_a_magic_hash(): void
    {
        /* Arrange: GHSA-x66r-7wf6-wgv7. md5('240610708') and md5('QNKCDZO') both read "0e" followed only by digits,
           so a loose comparison takes them for the number zero and calls them equal */
        $email  = 'legacy-magic@test.local';
        $stored = md5('240610708');
        self::assertMatchesRegularExpression('/^0e\d+$/', $stored);
        self::assertMatchesRegularExpression('/^0e\d+$/', md5('QNKCDZO'));
        $userId = $this->seedUser($email, ['user_psalt' => '', 'user_password' => $stored]);

        /* Act */
        $response = $this->post('/sessions/login', ['btn_login' => '1', 'email' => $email, 'password' => 'QNKCDZO']);

        /* Assert: refused, no session, and the stored legacy hash is not upgraded to the attacker's password */
        self::assertTrue($response->isRedirect());
        self::assertFalse(str_contains($response->redirectUrl(), 'dashboard'));
        self::assertArrayNotHasKey('user_id', $response->session());
        $row = $this->databaseFetchOne('ip_users', ['user_id' => $userId]);
        self::assertSame($stored, $row['user_password']);
        self::assertSame('', (string) $row['user_psalt']);
    }

    #[Test]
    public function it_logs_in_the_owner_of_a_magic_hash_account_with_the_real_password(): void
    {
        /* Arrange: the positive control for the test above */
        $email  = 'legacy-magic-owner@test.local';
        $userId = $this->seedUser($email, ['user_psalt' => '', 'user_password' => md5('240610708')]);

        /* Act */
        $response = $this->post('/sessions/login', ['btn_login' => '1', 'email' => $email, 'password' => '240610708']);

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'dashboard');
        self::assertSame((string) $userId, (string) $response->sessionValue('user_id'));
    }

    #[Test]
    public function it_rejects_a_wrong_password_on_a_legacy_md5_account_and_leaves_it_untouched(): void
    {
        /* Arrange */
        $email  = 'legacy-wrong@test.local';
        $userId = $this->seedUser($email, ['user_psalt' => '', 'user_password' => md5('legacy-pass')]);

        /* Act */
        $response = $this->post('/sessions/login', ['btn_login' => '1', 'email' => $email, 'password' => 'not-the-password']);

        /* Assert */
        self::assertFalse(str_contains($response->redirectUrl(), 'dashboard'));
        $this->assertDatabaseHas('ip_users', ['user_id' => $userId, 'user_password' => md5('legacy-pass'), 'user_psalt' => '']);
    }

    #[Test]
    public function it_upgrades_only_the_signing_in_users_hash_not_every_legacy_account(): void
    {
        /* Arrange: two legacy md5 accounts; only the first signs in */
        $first  = $this->seedUser('legacy-one@test.local', ['user_psalt' => '', 'user_password' => md5('pass-one')]);
        $second = $this->seedUser('legacy-two@test.local', ['user_psalt' => '', 'user_password' => md5('pass-two')]);

        /* Act */
        $this->post('/sessions/login', ['btn_login' => '1', 'email' => 'legacy-one@test.local', 'password' => 'pass-one']);

        /* Assert: the other account keeps its md5 hash and its empty salt */
        $this->assertDatabaseHas('ip_users', ['user_id' => $second, 'user_password' => md5('pass-two'), 'user_psalt' => '']);
        self::assertNotSame(md5('pass-one'), $this->databaseFetchOne('ip_users', ['user_id' => $first])['user_password']);
    }

    #[Test]
    public function it_rejects_a_reset_token_whose_digest_only_loosely_equals_the_stored_one(): void
    {
        /* Arrange: the stored digest and the submitted token's digest both read as the number 0 under == */
        self::assertMatchesRegularExpression('/^0e\\d+$/', hash('sha256', self::MAGIC_TOKEN));
        $userId = $this->seedUser('magic-' . bin2hex(random_bytes(3)) . '@test.local', [
            'user_passwordreset_token'        => '0e' . str_repeat('1', 62),
            'user_passwordreset_token_expiry' => gmdate('Y-m-d H:i:s', time() + 600),
        ]);
        $before = $this->databaseFetchOne('ip_users', ['user_id' => $userId]);

        /* Act */
        $response = $this->postNewPassword($userId, self::MAGIC_TOKEN, 'HackedPass123!');

        /* Assert: a loose comparison would accept it; the byte-exact one must not */
        $this->assertResponseRedirectsToRoute($response, 'sessions/passwordreset');
        self::assertSame(self::RESET_EXPIRED, $response->sessionValue('alert_error'));
        $after = $this->databaseFetchOne('ip_users', ['user_id' => $userId]);
        self::assertSame($before['user_password'], $after['user_password'], 'The password must not change.');
        self::assertSame($before['user_passwordreset_token'], $after['user_passwordreset_token'], 'The pending token must not be consumed.');

        /* Assert (positive control): the same token works once its own digest is stored */
        $this->databaseUpdate('ip_users', ['user_passwordreset_token' => hash('sha256', self::MAGIC_TOKEN)], ['user_id' => $userId]);
        $control = $this->postNewPassword($userId, self::MAGIC_TOKEN, 'ControlNewPass123!');
        $this->assertResponseRedirectsToRoute($control, 'sessions/login');
        self::assertNotSame($before['user_password'], $this->databaseFetchOne('ip_users', ['user_id' => $userId])['user_password']);
    }

    /*
     * The reset request looks the account up by the submitted address and then stores the token with
     * WHERE user_id = ? AND BINARY user_email = <the address just read>. Within one request the two always name the
     * same row, so the BINARY only matters when the stored address changes to a collation-equal spelling between
     * the lookup and the write, which a test request cannot interleave. It is asserted on the syntax tree.
     */
    #[Test]
    public function it_stores_the_reset_token_only_where_the_stored_address_matches_byte_for_byte(): void
    {
        /* Arrange */
        $finder = new NodeFinder();
        $code   = (string) file_get_contents(ROOT_PATH . '/application/modules/sessions/controllers/Sessions.php');
        $ast    = (new ParserFactory())->createForHostVersion()->parse($code) ?? [];
        $method = $finder->findFirst($ast, static fn (Node $n): bool => $n instanceof ClassMethod && $n->name->toString() === 'passwordreset');
        self::assertInstanceOf(ClassMethod::class, $method);

        /* Act: ->where('BINARY user_email = ' . ..., null, false) */
        $wheres = $finder->find($method, static function (Node $n): bool {
            if ( ! $n instanceof MethodCall || ! $n->name instanceof Node\Identifier || $n->name->toString() !== 'where' || ! isset($n->args[0])) {
                return false;
            }
            $left = $n->args[0]->value;
            while ($left instanceof Concat) {
                $left = $left->left;
            }

            return $left instanceof String_ && str_starts_with($left->value, 'BINARY user_email = ');
        });

        /* Assert */
        self::assertCount(1, $wheres, 'The reset token must be written only where the stored address matches byte for byte.');
    }

    private function postNewPassword(int $userId, string $token, string $newPassword): \Tests\Integration\Support\HttpResponse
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
     * @param array<string, mixed> $overrides
     */
    private function seedUser(string $email, array $overrides = []): int
    {
        return $this->databaseInsert('ip_users', array_merge([
            'user_name'         => 'Legacy Tester', 'user_password' => password_hash('correct-password', PASSWORD_BCRYPT),
            'user_psalt'        => bin2hex(random_bytes(10)), 'user_email' => $email, 'user_type' => 1, 'user_active' => 1,
            'user_date_created' => date('Y-m-d H:i:s'), 'user_date_modified' => date('Y-m-d H:i:s'),
        ], $overrides));
    }
}
