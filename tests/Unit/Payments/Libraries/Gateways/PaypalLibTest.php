<?php

namespace Tests\Unit\Payments\Libraries\Gateways;

use GuzzleHttp\Exception\ClientException;
use InvalidArgumentException;
use PaypalLib;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * PaypalLib against the fake HTTP transport (PAYPAL_MOCK_RESPONSES / PAYPAL_MOCK_REQUEST_CAPTURE).
 *
 * - GHSA-rf9w-hm5h-4gr2: the order id was concatenated into the REST path, so an id such as ../../v1/payments/...
 *   redirected the authenticated call to another PayPal endpoint. captureOrder() and showOrderDetails() reject
 *   anything outside [A-Za-z0-9-_]; the hostile-id tests read what, if anything, reached the transport.
 * - GHSA-r382-4chp-xj3p / #1749: constructing the library must not authorize against PayPal, because every request
 *   that reaches the guest Paypal controller constructs it, including those that 404 on a local guard first.
 */
final class PaypalLibTest extends TestCase
{
    private string $captureFile;

    protected function setUp(): void
    {
        parent::setUp();
        $file = tempnam(sys_get_temp_dir(), 'paypal-capture-');
        self::assertNotFalse($file);
        $this->captureFile = $file;
        putenv('PAYPAL_MOCK_REQUEST_CAPTURE=' . $this->captureFile);
        putenv('PAYPAL_MOCK_RESPONSES=' . json_encode([
            ['status' => 200, 'body' => json_encode(['access_token' => 'fake-token'])],
            ['status' => 200, 'body' => json_encode(['id' => 'ORDER1', 'purchase_units' => []])],
        ]));
    }

    protected function tearDown(): void
    {
        putenv('PAYPAL_MOCK_REQUEST_CAPTURE');
        putenv('PAYPAL_MOCK_RESPONSES');
        @unlink($this->captureFile);
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function hostileOrderIds(): array
    {
        return [
            'path traversal'      => ['../../v1/payments/payouts'],
            'embedded traversal'  => ['ORDER/../../x'],
            'query string'        => ['ORDER1?fields=all'],
            'fragment'            => ['ORDER1#x'],
            'crlf injection'      => ["ORDER1\r\nX-Evil: 1"],
            'space'               => ['ORDER 1'],
            'percent encoded dot' => ['%2e%2e%2fx'],
            'extra path segment'  => ['ORDER1/capture'],
            'backslash'           => ['ORDER1\\x'],
            'hyphen'              => ['ORDER-1'],
            'underscore'          => ['ORDER_1'],
            'empty'               => [''],
        ];
    }

    #[Test]
    #[DataProvider('hostileOrderIds')]
    public function it_refuses_to_capture_a_hostile_order_id_without_any_http_request(string $orderId): void
    {
        /* Act */
        $result = $this->lib()->captureOrder($orderId);

        /* Assert */
        self::assertFalse($result['status']);
        self::assertInstanceOf(InvalidArgumentException::class, $result['error']);
        self::assertSame('', (string) file_get_contents($this->captureFile), 'No request may reach PayPal for a malformed order id.');
    }

    #[Test]
    #[DataProvider('hostileOrderIds')]
    public function it_refuses_to_show_a_hostile_order_id_without_any_http_request(string $orderId): void
    {
        /* Act */
        $result = $this->lib()->showOrderDetails($orderId);

        /* Assert */
        self::assertFalse($result['status']);
        self::assertInstanceOf(InvalidArgumentException::class, $result['error']);
        self::assertSame('', (string) file_get_contents($this->captureFile));
    }

    #[Test]
    public function it_sends_a_well_formed_order_id_to_exactly_the_capture_path(): void
    {
        /* Act: positive control, so the refusals above are not simply "everything fails" */
        $result = $this->lib()->showOrderDetails('ORDER1a');

        /* Assert */
        self::assertTrue($result['status']);
        $sent = json_decode((string) file_get_contents($this->captureFile), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('GET', $sent['method']);
        self::assertStringEndsWith('/v2/checkout/orders/ORDER1a', $sent['url']);
    }

    #[Test]
    public function it_does_not_authorize_when_constructed(): void
    {
        // Empty queue: ANY PayPal call at all, including authorize(), throws
        // out of Guzzle's MockHandler once the queue is exhausted.
        putenv('PAYPAL_MOCK_RESPONSES=' . json_encode([]));

        $lib = new PaypalLib(['client_id' => 'id', 'client_secret' => 'secret', 'demo' => true]);

        $bearerToken = new ReflectionProperty(PaypalLib::class, 'bearer_token');
        $bearerToken->setAccessible(true);
        self::assertFalse(
            $bearerToken->isInitialized($lib),
            'Constructing PaypalLib must not authorize against PayPal.'
        );
    }

    #[Test]
    public function it_authorizes_lazily_on_the_first_real_api_call(): void
    {
        putenv('PAYPAL_MOCK_RESPONSES=' . json_encode([
            ['status' => 200, 'body' => json_encode(['access_token' => 'fake-token'])],
            ['status' => 200, 'body' => json_encode(['id' => 'ORDER1', 'purchase_units' => []])],
        ]));

        $lib    = new PaypalLib(['client_id' => 'id', 'client_secret' => 'secret', 'demo' => true]);
        $result = $lib->showOrderDetails('ORDER1');

        self::assertTrue($result['status']);

        $bearerToken = new ReflectionProperty(PaypalLib::class, 'bearer_token');
        $bearerToken->setAccessible(true);
        self::assertTrue($bearerToken->isInitialized($lib));
        self::assertSame('fake-token', $bearerToken->getValue($lib));
    }

    #[Test]
    public function it_authorizes_only_once_across_multiple_api_calls(): void
    {
        // Only one access_token response queued: a second authorize() attempt
        // would consume the next (order-details) response instead and break.
        putenv('PAYPAL_MOCK_RESPONSES=' . json_encode([
            ['status' => 200, 'body' => json_encode(['access_token' => 'fake-token'])],
            ['status' => 200, 'body' => json_encode(['id' => 'ORDER1', 'purchase_units' => []])],
            ['status' => 200, 'body' => json_encode(['id' => 'ORDER2', 'purchase_units' => []])],
        ]));

        $lib = new PaypalLib(['client_id' => 'id', 'client_secret' => 'secret', 'demo' => true]);

        $first  = $lib->showOrderDetails('ORDER1');
        $second = $lib->showOrderDetails('ORDER2');

        self::assertTrue($first['status']);
        self::assertTrue($second['status']);
    }

    #[Test]
    public function it_fails_cleanly_instead_of_crashing_when_authorization_is_rejected(): void
    {
        // A 401 here makes Guzzle itself throw a ClientException out of authorize().
        // If that exception were swallowed instead of rethrown, bearer_token would stay
        // uninitialized and the very next line in buildHeaders() — reading it into the
        // Authorization header — would throw an uncatchable-by-PaypalRequestExecutor
        // \Error, crashing the request instead of returning a clean failure.
        putenv('PAYPAL_MOCK_RESPONSES=' . json_encode([
            ['status' => 401, 'body' => json_encode(['error' => 'invalid_client'])],
        ]));

        $lib    = new PaypalLib(['client_id' => 'id', 'client_secret' => 'secret', 'demo' => true]);
        $result = $lib->showOrderDetails('ORDER1');

        self::assertFalse($result['status']);
        self::assertInstanceOf(ClientException::class, $result['error']);
    }

    private function lib(): PaypalLib
    {
        return new PaypalLib(['client_id' => 'id', 'client_secret' => 'secret', 'demo' => true]);
    }
}
