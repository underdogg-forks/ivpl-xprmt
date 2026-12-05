<?php

namespace Tests\Unit\Core\Integrations;

use InvalidArgumentException;
use IntegrationRetryPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * IntegrationRetryPolicy retries idempotent provider reads a bounded number of times. It must retry only what is
 * transient (no HTTP answer, 429, 5xx, a connection or timeout error), give up at once on anything else, and never
 * sleep after the last attempt.
 */
#[Group('unit')]
final class IntegrationRetryPolicyTest extends TestCase
{
    /** @var int[] */
    private array $sleeps = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->sleeps = [];
    }

    #[Test]
    #[DataProvider('attemptCountsOutsideTheAllowedRange')]
    public function it_refuses_a_number_of_attempts_outside_one_to_five(int $attempts): void
    {
        /* Assert */
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('between 1 and 5');

        /* Act */
        new IntegrationRetryPolicy($attempts);
    }

    #[Test]
    #[DataProvider('attemptCountsInsideTheAllowedRange')]
    public function it_accepts_every_number_of_attempts_from_one_to_five(int $attempts): void
    {
        /* Arrange */
        $policy = new IntegrationRetryPolicy($attempts, $this->recordSleep());

        /* Act */
        $result = $policy->execute(fn () => ['success' => true]);

        /* Assert: positive control for the boundary values above */
        self::assertSame(1, $result['attempts']);
    }

    #[Test]
    public function it_returns_the_first_successful_response_without_sleeping(): void
    {
        /* Arrange */
        $policy = new IntegrationRetryPolicy(3, $this->recordSleep());

        /* Act */
        $result = $policy->execute(fn () => ['success' => true, 'value' => 'kept']);

        /* Assert */
        self::assertSame(['response' => ['success' => true, 'value' => 'kept'], 'attempts' => 1], $result);
        self::assertSame(1, $policy->lastAttempts());
        self::assertSame([], $this->sleeps);
    }

    #[Test]
    public function it_retries_a_transient_failure_and_sleeps_between_attempts_only(): void
    {
        /* Arrange: two 503 answers, then success */
        $answers = [['success' => false, 'http_code' => 503], ['success' => false, 'http_code' => 503], ['success' => true]];
        $policy  = new IntegrationRetryPolicy(3, $this->recordSleep());

        /* Act */
        $result = $policy->execute(function () use (&$answers) {
            return array_shift($answers);
        });

        /* Assert: the delay doubles from 250 ms and there is one sleep per failed attempt that is followed by another */
        self::assertSame(3, $result['attempts']);
        self::assertSame([250_000, 500_000], $this->sleeps);
    }

    #[Test]
    #[DataProvider('retryableHttpCodes')]
    public function it_retries_a_response_with_a_retryable_http_code(int $httpCode): void
    {
        /* Arrange */
        $calls  = 0;
        $policy = new IntegrationRetryPolicy(2, $this->recordSleep());

        /* Act */
        $result = $policy->execute(function () use (&$calls, $httpCode) {
            return ++$calls === 1 ? ['success' => false, 'http_code' => $httpCode] : ['success' => true];
        });

        /* Assert */
        self::assertSame(2, $calls);
        self::assertSame(2, $result['attempts']);
    }

    #[Test]
    #[DataProvider('nonRetryableHttpCodes')]
    public function it_gives_up_at_once_on_a_response_whose_http_code_is_not_retryable(int $httpCode): void
    {
        /* Arrange */
        $calls  = 0;
        $policy = new IntegrationRetryPolicy(3, $this->recordSleep());

        /* Act */
        try {
            $policy->execute(function () use (&$calls, $httpCode) {
                $calls++;

                return ['success' => false, 'http_code' => $httpCode, 'message' => 'refused by the provider'];
            });
            self::fail('A non-retryable failure must be thrown.');
        } catch (RuntimeException $e) {
            /* Assert */
            self::assertSame('refused by the provider', $e->getMessage());
        }

        self::assertSame(1, $calls);
        self::assertSame(1, $policy->lastAttempts());
        self::assertSame([], $this->sleeps);
    }

    #[Test]
    #[DataProvider('httpErrorsWhoseMessageLooksTransient')]
    public function it_does_not_retry_an_http_error_because_its_message_looks_transient(int $httpCode, string $message): void
    {
        /* Arrange */
        $calls  = 0;
        $policy = new IntegrationRetryPolicy(3, $this->recordSleep());

        /* Act */
        try {
            $policy->execute(function () use (&$calls, $httpCode, $message) {
                $calls++;

                return ['success' => false, 'http_code' => $httpCode, 'message' => $message];
            });
            self::fail('A non-retryable failure must be thrown.');
        } catch (RuntimeException $e) {
            /* Assert: the status decides, so an authentication failure is not hammered three times */
            self::assertSame($message, $e->getMessage());
        }

        self::assertSame(1, $calls);
        self::assertSame(1, $policy->lastAttempts());
        self::assertSame([], $this->sleeps);
    }

    #[Test]
    public function it_throws_the_last_error_after_the_attempts_are_used_up_and_does_not_sleep_after_the_last_one(): void
    {
        /* Arrange */
        $calls  = 0;
        $policy = new IntegrationRetryPolicy(4, $this->recordSleep());

        /* Act */
        try {
            $policy->execute(function () use (&$calls) {
                $calls++;

                return ['success' => false, 'http_code' => 500, 'message' => 'attempt ' . $calls];
            });
            self::fail('The failure must be thrown once the attempts are used up.');
        } catch (RuntimeException $e) {
            /* Assert: the error of the final attempt, not the first */
            self::assertSame('attempt 4', $e->getMessage());
        }

        self::assertSame(4, $calls);
        self::assertSame(4, $policy->lastAttempts());
        self::assertSame([250_000, 500_000, 1_000_000], $this->sleeps);
    }

    #[Test]
    public function it_retries_an_exception_that_names_a_transient_cause(): void
    {
        /* Arrange */
        $calls  = 0;
        $policy = new IntegrationRetryPolicy(2, $this->recordSleep());

        /* Act */
        $result = $policy->execute(function () use (&$calls) {
            if (++$calls === 1) {
                throw new RuntimeException('Connection reset by peer');
            }

            return ['success' => true];
        });

        /* Assert */
        self::assertSame(2, $result['attempts']);
    }

    #[Test]
    public function it_does_not_retry_an_exception_that_names_no_transient_cause(): void
    {
        /* Arrange */
        $calls  = 0;
        $policy = new IntegrationRetryPolicy(3, $this->recordSleep());

        /* Act */
        try {
            $policy->execute(function () use (&$calls) {
                $calls++;

                throw new RuntimeException('Invalid credentials');
            });
            self::fail('The exception must propagate.');
        } catch (RuntimeException $e) {
            /* Assert */
            self::assertSame('Invalid credentials', $e->getMessage());
        }

        self::assertSame(1, $calls);
        self::assertSame([], $this->sleeps);
    }

    #[Test]
    public function it_rejects_a_response_that_is_not_an_array_without_retrying(): void
    {
        /* Arrange */
        $calls  = 0;
        $policy = new IntegrationRetryPolicy(3, $this->recordSleep());

        /* Act */
        try {
            $policy->execute(function () use (&$calls) {
                $calls++;

                return 'not an array';
            });
            self::fail('A non-array response must be rejected.');
        } catch (RuntimeException $e) {
            /* Assert */
            self::assertSame('Provider returned an invalid response type.', $e->getMessage());
        }

        self::assertSame(1, $calls);
    }

    #[Test]
    public function it_redacts_a_credential_in_the_failure_message_of_the_provider(): void
    {
        /* Arrange */
        $policy = new IntegrationRetryPolicy(1, $this->recordSleep());

        /* Act */
        try {
            $policy->execute(fn () => ['success' => false, 'http_code' => 401, 'message' => 'denied for Bearer sk_live_abc123']);
            self::fail('The failure must be thrown.');
        } catch (RuntimeException $e) {
            /* Assert: the exception can end up in a log or on screen, so it must not carry the token */
            self::assertStringNotContainsString('sk_live_abc123', $e->getMessage());
            self::assertSame('denied for Bearer [REDACTED]', $e->getMessage());
        }
    }

    #[Test]
    public function it_names_a_generic_failure_when_the_provider_gives_no_message(): void
    {
        /* Arrange */
        $policy = new IntegrationRetryPolicy(1, $this->recordSleep());

        /* Act */
        try {
            $policy->execute(fn () => ['success' => false, 'http_code' => 400]);
            self::fail('The failure must be thrown.');
        } catch (RuntimeException $e) {
            /* Assert */
            self::assertSame('Provider read operation failed.', $e->getMessage());
        }
    }

    #[Test]
    public function it_reports_the_attempts_of_the_latest_run(): void
    {
        /* Arrange */
        $policy = new IntegrationRetryPolicy(3, $this->recordSleep());
        $calls  = 0;
        $policy->execute(function () use (&$calls) {
            return ++$calls < 3 ? ['success' => false, 'http_code' => 502] : ['success' => true];
        });
        self::assertSame(3, $policy->lastAttempts());

        /* Act */
        $policy->execute(fn () => ['success' => true]);

        /* Assert */
        self::assertSame(1, $policy->lastAttempts());
    }

    public static function httpErrorsWhoseMessageLooksTransient(): array
    {
        return [
            'unauthorized, connection'  => [401, 'connection refused'],
            'not found, timeout'        => [404, 'request timeout'],
            'bad request, temporary'    => [400, 'temporary failure in the request'],
            'forbidden, rate limit'     => [403, 'rate limit policy rejects this key'],
        ];
    }

    public static function attemptCountsOutsideTheAllowedRange(): array
    {
        return ['zero' => [0], 'negative' => [-1], 'six' => [6], 'very large' => [1000]];
    }

    public static function attemptCountsInsideTheAllowedRange(): array
    {
        return ['one' => [1], 'two' => [2], 'three' => [3], 'four' => [4], 'five' => [5]];
    }

    public static function retryableHttpCodes(): array
    {
        return ['no answer' => [0], 'rate limited' => [429], 'server error' => [500], 'bad gateway' => [502], 'last 5xx' => [599]];
    }

    public static function nonRetryableHttpCodes(): array
    {
        return ['bad request' => [400], 'unauthorized' => [401], 'not found' => [404], 'last 4xx but 429' => [499], 'above 5xx' => [600]];
    }

    private function recordSleep(): callable
    {
        return function (int $microseconds): void {
            $this->sleeps[] = $microseconds;
        };
    }
}
