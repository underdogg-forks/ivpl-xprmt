<?php

namespace Tests\Feature\Core\Security;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Concerns\PerformsCsrfProtectedRequests;

/**
 * csrf_expire must not be derived from SESS_EXPIRATION.
 *
 * With SESS_EXPIRATION=0 (session until the browser closes) csrf_expire used to become 0, so the CSRF cookie got
 * Max-Age=0, the browser dropped it at once, and every POST failed with a 403. The request harness cannot read
 * Set-Cookie attributes, so the lifetime is asserted on the booted config; the request tests then prove the
 * token check itself still accepts a valid token and still rejects a missing one under SESS_EXPIRATION=0.
 */
#[Group('security')]
final class CsrfExpirationIndependenceTest extends AbstractTestCase
{
    use PerformsCsrfProtectedRequests;

    /**
     * @return array<string, array{0: string}>
     */
    public static function sessionExpirations(): array
    {
        return [
            'session until browser closes' => ['0'],
            'short session'                => ['60'],
            'ten day session'              => ['864000'],
        ];
    }

    #[Test]
    #[DataProvider('sessionExpirations')]
    public function it_keeps_the_csrf_lifetime_at_one_hour_whatever_the_session_lifetime_is(string $sessExpiration): void
    {
        /* Arrange */
        $environment = ['SESS_EXPIRATION' => $sessExpiration];

        /* Act */
        $config = $this->bootConfig($environment);

        /* Assert */
        self::assertEquals($sessExpiration, $config['sess_expiration'], 'The probe must actually apply SESS_EXPIRATION.');
        self::assertEquals(3600, $config['csrf_expire']);
    }

    #[Test]
    public function it_lets_csrf_expire_be_overridden_independently_of_the_session(): void
    {
        /* Arrange */
        $environment = ['SESS_EXPIRATION' => '0', 'CSRF_EXPIRE' => '120'];

        /* Act */
        $config = $this->bootConfig($environment);

        /* Assert */
        self::assertEquals(120, $config['csrf_expire']);
        self::assertEquals(0, $config['sess_expiration']);
    }

    #[Test]
    public function it_accepts_a_post_with_a_valid_csrf_token_when_the_session_never_expires(): void
    {
        /* Arrange */
        $this->enableCsrfProtection();
        $this->withEnvironment(['SESS_EXPIRATION' => '0']);
        $this->actingAsAdmin();

        /* Act */
        $response = $this->postWithValidCsrfToken('/settings');

        /* Assert */
        self::assertNotSame(403, $response->statusCode(), 'A valid token must pass the CSRF check when SESS_EXPIRATION=0.');
    }

    #[Test]
    public function it_rejects_a_post_without_a_csrf_token_when_the_session_never_expires(): void
    {
        /* Arrange */
        $this->enableCsrfProtection();
        $this->withEnvironment(['SESS_EXPIRATION' => '0']);
        $this->actingAsAdmin();

        /* Act */
        $response = $this->postWithoutCsrfToken('/settings');

        /* Assert */
        self::assertSame(403, $response->statusCode());
    }

    /**
     * Loads config.php without ipconfig.php: that file pins CSRF_EXPIRE, which would hide the default the bug lived in.
     * env() is defined as bootstrap/kernel.php defines it (the $_ENV array only).
     *
     * @param array<string, string> $env
     *
     * @return array<string, mixed>
     */
    private function bootConfig(array $env): array
    {
        $code = 'foreach (' . var_export($env, true) . ' as $k => $v) { $_ENV[$k] = $v; }'
            . "define('BASEPATH', '/'); define('IP_DEBUG', false);"
            . 'function env(string $key, mixed $default = null): mixed { return $_ENV[$key] ?? $default; }'
            . 'function env_bool(string $key, bool $default = false): bool { return isset($_ENV[$key]) ? filter_var($_ENV[$key], FILTER_VALIDATE_BOOLEAN) : $default; }'
            . 'require ' . var_export(ROOT_PATH . '/bootstrap/session_path.php', true) . ';'
            . '$config = [];'
            . 'require ' . var_export(ROOT_PATH . '/application/config/config.php', true) . ';'
            . 'echo json_encode($config);';

        $output = [];
        $status = 1;
        exec(PHP_BINARY . ' -r ' . escapeshellarg($code), $output, $status);

        self::assertSame(0, $status, 'config boot probe must exit cleanly.');

        return json_decode(implode("\n", $output), true, 512, JSON_THROW_ON_ERROR);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_allows_login_with_sess_expiration_zero(): void
    {
        /* Arrange */
        $this->withEnvironment(['SESS_EXPIRATION' => '0']);

        /* Act: Get login form and extract CSRF token */
        $loginResponse = $this->request('GET', '/sessions/login');
        preg_match(
            '/<input[^>]*name="' . preg_quote(config_item('csrf_token_name')) . '"[^>]*value="([^"]*)"/',
            $loginResponse->body(),
            $matches
        );
        $csrfToken = $matches[1] ?? null;
        $this->assertNotNull($csrfToken, 'CSRF token should be in login form');

        /* Post login with SESS_EXPIRATION=0 */
        $response = $this->request('POST', '/sessions/login', [
            'post' => [
                config_item('csrf_token_name') => $csrfToken,
                'email'                        => 'admin@test.local',
                'password'                     => 'password',
            ],
        ]);

        /* Assert */
        self::assertContains(
            $response->statusCode(),
            [200, 302, 303],
            'Login should succeed (200/302/303 redirect) when SESS_EXPIRATION=0, not 403 CSRF error'
        );

        /* Positive control: Also verify login works with normal SESS_EXPIRATION */
        $normalLoginResponse = $this->request('GET', '/sessions/login', [], ['SESS_EXPIRATION' => '864000']);
        preg_match(
            '/<input[^>]*name="' . preg_quote(config_item('csrf_token_name')) . '"[^>]*value="([^"]*)"/',
            $normalLoginResponse->body(),
            $normalMatches
        );
        $normalCsrfToken = $normalMatches[1] ?? null;

        $normalResponse = $this->request('POST', '/sessions/login', [
            'post' => [
                config_item('csrf_token_name') => $normalCsrfToken,
                'email'                        => 'admin@test.local',
                'password'                     => 'password',
            ],
        ]);

        self::assertContains(
            $normalResponse->statusCode(),
            [200, 302, 303],
            'Login should also succeed with normal SESS_EXPIRATION (positive control)'
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_derives_the_csrf_lifetime_from_its_own_setting_and_not_from_sess_expiration(): void
    {
        /* Arrange: the CLI test harness cannot observe Set-Cookie, so assert on the configuration source */
        $config = (string) file_get_contents(dirname(__DIR__, 4) . '/application/config/config.php');

        /* Act */
        $found = preg_match('/\$config\[\'csrf_expire\'\]\s*=\s*([^;]+);/', $config, $matches);

        /* Assert */
        $this->assertSame(1, $found, 'csrf_expire must be configured.');
        $this->assertStringContainsString('CSRF_EXPIRE', $matches[1]);
        $this->assertStringNotContainsString('sess_expiration', mb_strtolower($matches[1]));
        $this->assertStringNotContainsString('SESS_EXPIRATION', $matches[1]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_rejects_posts_without_csrf_even_when_sess_expiration_is_zero(): void
    {
        /* Arrange */
        $this->actingAsAdmin();
        $this->withEnvironment(['SESS_EXPIRATION' => '0', 'CSRF_PROTECTION' => 'true']);

        /* Act */
        $response = $this->request('POST', '/settings');

        /* Assert */
        $this->assertEquals(
            403,
            $response->statusCode(),
            'POST without CSRF token should be rejected (403) regardless of SESS_EXPIRATION value'
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_validates_csrf_token_independently_of_session_expiration(): void
    {
        /* Arrange */
        $this->actingAsAdmin();
        $this->withEnvironment(['SESS_EXPIRATION' => '0']);

        /* Act: POST with SESS_EXPIRATION=0 */
        $response = $this->postWithValidCsrfToken('/settings');

        /* Assert */
        self::assertContains(
            $response->statusCode(),
            [200, 302, 303, 307],
            'POST with valid CSRF token should succeed (200/302/303/307) when SESS_EXPIRATION=0, not 403'
        );

        /* Positive control: Also verify POST works with normal SESS_EXPIRATION */
        $this->actingAsAdmin();
        $this->withEnvironment(['SESS_EXPIRATION' => '864000']);

        $normalResponse = $this->postWithValidCsrfToken('/settings');

        self::assertContains(
            $normalResponse->statusCode(),
            [200, 302, 303, 307],
            'POST with valid CSRF token should also succeed with normal SESS_EXPIRATION (positive control)'
        );
    }
}
