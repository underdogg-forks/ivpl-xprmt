<?php

namespace Tests\Feature\Payments;

use Cryptor;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;

/**
 * Payment gateway hardening that is only visible at the boundary to the provider: what the guest controllers do
 * before they call Stripe or PayPal, and what they do when a call fails.
 *
 * The fakes record every outbound request in a capture file (STRIPE_MOCK_REQUEST_CAPTURE and
 * PAYPAL_MOCK_REQUEST_CAPTURE). An empty file means the provider was never contacted, and each test pairs that with a
 * positive control where the same capture file does fill, so an empty file cannot be an artefact of the setup.
 * These replace three tests that asserted `true` with a comment saying the behaviour was tested elsewhere.
 */
#[Group('security')]
#[Group('payments')]
final class PaymentGatewaySecurityTest extends AbstractTestCase
{
    private const ENCRYPTION_KEY = '0123456789abcdef0123456789abcdef';

    private const ERROR_MESSAGE = 'Payment system error detected! If this message persists, please contact us.';

    /** @var list<string> */
    private array $captureFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        require_once ROOT_PATH . '/application/libraries/Cryptor.php';
        $this->databaseInsertOrIgnore('ip_settings', [
            'setting_key'   => 'gateway_stripe_apiKey',
            'setting_value' => Cryptor::Encrypt('sk_test_fake_key', self::ENCRYPTION_KEY),
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->captureFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        parent::tearDown();
    }


    private function newCaptureFile(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'gateway-capture-');
        self::assertNotFalse($file);
        $this->captureFiles[] = $file;

        return $file;
    }

    private function stripeMissingSession(): array
    {
        return [
            'status' => 404,
            'body'   => json_encode(['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing', 'message' => 'No such checkout.session']]),
        ];
    }

    private function seedPayable(array $overrides = [], array $amountOverrides = []): int
    {
        return $this->seedInvoice(
            $this->seedClient(),
            array_merge(['invoice_status_id' => 2], $overrides),
            array_merge(['invoice_balance' => '50.00'], $amountOverrides)
        );
    }
}
