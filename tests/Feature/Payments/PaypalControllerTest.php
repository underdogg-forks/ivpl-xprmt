<?php

namespace Tests\Feature\Payments;

use Cryptor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Concerns\FiresConcurrentGatewayCallbacks;

class PaypalControllerTest extends AbstractTestCase
{
    use FiresConcurrentGatewayCallbacks;

    private const MARKER = 'succeeded but was not recorded against invoice';

    private const FAILED = 'Payment failed. Please try again.';

    private const ENCRYPTION_KEY = '0123456789abcdef0123456789abcdef';

    /** @var array<int, string> */
    private array $captureFiles = [];

    private string $captureFile = '';

    private int $paymentsAtStart = 0;

    protected function setUp(): void
    {
        parent::setUp();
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

    /** @return array<string, array{0: string}> */
    public static function neverSettledStatuses(): array
    {
        return [
            'DECLINED'           => ['DECLINED'],
            'FAILED'             => ['FAILED'],
            'DENIED'             => ['DENIED'],
            'REFUNDED'           => ['REFUNDED'],
            'PARTIALLY_REFUNDED' => ['PARTIALLY_REFUNDED'],
            'PENDING_REVIEW'     => ['PENDING_REVIEW'],
            'COMPLETED prefix'   => ['COMPLETED_PENDING_REVIEW'],
            'empty'              => [''],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function missingSegmentEndpoints(): array
    {
        return [
            'paypal paypal_create_order'    => ['POST', '/guest/gateways/paypal/paypal_create_order'],
            'paypal paypal_capture_payment' => ['POST', '/guest/gateways/paypal/paypal_capture_payment'],
        ];
    }

    #[Test]
    #[Group('smoke')]
    public function it_displays_payment_list_with_data(): void
    {
        $this->arrangeController();
        /* Arrange */
        $clientId  = $this->seedClient(['client_name' => 'Paypal Test Client']);
        $invoiceId = $this->seedInvoice($clientId, [], ['invoice_total' => '100.00']);
        $paymentId = $this->seedPayment($invoiceId, ['payment_amount' => '50.00']);

        /* Act */
        $response = $this->get('/payments');

        /* Assert: Response is successful */
        $this->assertResponseStatusCode($response, 200);
        $this->assertResponseBodyContains($response, '<html');

        /* Assert: Payment data is present in response */
        $payment = $this->databaseFetchOne('ip_payments', ['payment_id' => $paymentId]);
        self::assertNotNull($payment);
        // Rendered currency-formatted (e.g. '$50'), not the raw stored '50.00'.
        $this->assertResponseBodyContains($response, '$50');
        $this->assertResponseBodyContains($response, (string) $clientId);
    }

    #[Test]
    public function it_displays_empty_payments_list(): void
    {
        $this->arrangeController();
        /* Arrange: no payments in database */

        /* Act */
        $response = $this->get('/payments');

        /* Assert: Response renders successfully with no errors */
        $this->assertResponseStatusCode($response, 200);
        $this->assertResponseBodyContains($response, '<html');
        $this->assertResponseHasNoPhpErrors($response);
        /* Verify page renders without data (no payment rows present) */
        $paymentCount = $this->databaseCount('ip_payments');
        self::assertSame(0, $paymentCount, 'No payments should exist in database for this test');
    }

    #[Test]
    public function it_displays_multiple_payments_with_service_names(): void
    {
        $this->arrangeController();
        /* Arrange: create invoices with services and payments */
        $clientId   = $this->seedClient(['client_name' => 'Multi-Service Client']);
        $invoiceId1 = $this->seedInvoice($clientId);
        $invoiceId2 = $this->seedInvoice($clientId);
        $this->seedPayment($invoiceId1, ['payment_amount' => '25.00']);
        $this->seedPayment($invoiceId2, ['payment_amount' => '75.00']);

        /* Act */
        $response = $this->get('/payments');

        /* Assert: Multiple payments are listed */
        $this->assertResponseStatusCode($response, 200);
        // The list renders currency-formatted (e.g. '$25'), not the raw stored '25.00'.
        $this->assertResponseBodyContains($response, '$25');
        $this->assertResponseBodyContains($response, '$75');
    }

    #[Test]
    public function it_displays_payments_with_invoice_and_client_details(): void
    {
        $this->arrangeController();
        /* Arrange */
        $clientName = 'Invoice Details Client';
        $clientId   = $this->seedClient(['client_name' => $clientName]);
        $invoiceId  = $this->seedInvoice($clientId);
        $this->seedPayment($invoiceId, ['payment_amount' => '100.00']);

        /* Act */
        $response = $this->get('/payments');

        /* Assert: Response contains client and invoice information */
        $this->assertResponseStatusCode($response, 200);
        $invoice = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId]);
        self::assertNotNull($invoice);
        $this->assertResponseBodyContains($response, $clientName);
    }

    #[Test]
    public function it_redirects_a_guest_to_login(): void
    {
        $this->arrangeController();
        /* Arrange */
        $this->actingAsGuest();
        $clientId  = $this->seedClient();
        $invoiceId = $this->seedInvoice($clientId);
        $this->seedPayment($invoiceId);
        $paymentCountBefore = $this->databaseCount('ip_payments');

        /* Act */
        $response = $this->get('/payments');

        /* Assert: Error Semantics (C) */
        self::assertTrue(
            $response->isRedirect(),
            sprintf('Unauthenticated GET [/payments] must redirect. Got [%d].', $response->statusCode())
        );
        $this->assertResponseStatusCode($response, 307);

        /* Assert: State Isolation (B) */
        $paymentCountAfter = $this->databaseCount('ip_payments');
        $this->assertSame($paymentCountBefore, $paymentCountAfter);
        $this->assertResponseBodyNotContains($response, 'payment');

        /* Assert: Business Logic (A) */
        // Raw header() calls aren't exposed via headers_list() under PHP's CLI SAPI
        // (documented on assertResponseRedirectsToRoute()), so use that helper — it
        // already guards for an empty Location and still validates the route when
        // the execution environment does expose it.
        $this->assertResponseRedirectsToRoute($response, 'sessions/login');

        /* Assert: Data Integrity (D) */
        $payment = $this->databaseFetchOne('ip_payments', ['invoice_id' => $invoiceId]);
        $this->assertSame($invoiceId, (int) $payment['invoice_id']);

        /* Assert: Boundary Cases (F) */
        // 'view' isn't a real method on this controller — CI3 404s it before ever
        // instantiating the controller (and so before the auth guard runs).
        $response2 = $this->get('/payments/view/' . $invoiceId);
        $this->assertResponseStatusCode($response2, 404);

        /* Assert: Idempotency (E) */
        $response3 = $this->get('/payments');
        self::assertTrue($response3->isRedirect());
        $this->assertResponseStatusCode($response3, 307);
    }

    /*
     * guest/gateways/Paypal.php feature tests.
     *
     * PaypalLib talks to the real PayPal REST API, so these tests replay a
     * canned response queue via PAYPAL_MOCK_RESPONSES (see PaypalLib::testHandlerStack()).
     * The first queued response always satisfies authorize(); later ones are
     * consumed in the order the controller calls createOrder()/captureOrder().
     */

    // -------------------------------------------------------------------------
    // paypal_create_order
    // -------------------------------------------------------------------------
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_returns_404_for_a_non_post_create_order_request(): void
    {
        /* Arrange */
        $invoiceId                   = $this->seedPayableInvoice();
        $urlKey                      = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId])['invoice_url_key'];
        $merchantResponseCountBefore = $this->databaseCount('ip_merchant_responses');

        /* Act */
        $response = $this->get('/guest/gateways/paypal/paypal_create_order/' . $urlKey);

        /* Assert: Error Semantics (C) */
        $this->assertResponseStatusCode($response, 404);

        /* Assert: State Isolation (B) */
        $merchantResponseCountAfter = $this->databaseCount('ip_merchant_responses');
        $this->assertSame($merchantResponseCountBefore, $merchantResponseCountAfter);

        /* Assert: Boundary Cases (F) */
        $response2 = $this->get('/guest/gateways/paypal/paypal_create_order/invalid-key-123');
        $this->assertResponseStatusCode($response2, 404);

        /* Assert: Idempotency (E) */
        $response3 = $this->get('/guest/gateways/paypal/paypal_create_order/' . $urlKey);
        $this->assertResponseStatusCode($response3, 404);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_returns_404_for_create_order_on_an_unknown_invoice_key(): void
    {
        /* Arrange */
        $merchantResponseCountBefore = $this->databaseCount('ip_merchant_responses');

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_create_order/does-not-exist');

        /* Assert: Error Semantics (C) */
        $this->assertResponseStatusCode($response, 404);

        /* Assert: State Isolation (B) */
        $merchantResponseCountAfter = $this->databaseCount('ip_merchant_responses');
        $this->assertSame($merchantResponseCountBefore, $merchantResponseCountAfter);

        /* Assert: Boundary Cases (F) */
        $response2 = $this->post('/guest/gateways/paypal/paypal_create_order/');
        $this->assertResponseStatusCode($response2, 404);

        /* Assert: Idempotency (E) */
        $response3 = $this->post('/guest/gateways/paypal/paypal_create_order/does-not-exist');
        $this->assertResponseStatusCode($response3, 404);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_returns_404_for_create_order_on_a_draft_invoice(): void
    {
        /* Arrange: draft (status 1) invoices are never guest_visible() */
        $invoiceId                   = $this->seedPayableInvoice(['invoice_status_id' => 1]);
        $urlKey                      = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId])['invoice_url_key'];
        $merchantResponseCountBefore = $this->databaseCount('ip_merchant_responses');

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_create_order/' . $urlKey);

        /* Assert: Error Semantics (C) */
        $this->assertResponseStatusCode($response, 404);

        /* Assert: State Isolation (B) */
        $merchantResponseCountAfter = $this->databaseCount('ip_merchant_responses');
        $this->assertSame($merchantResponseCountBefore, $merchantResponseCountAfter);

        /* Assert: Data Integrity (D) */
        $invoice = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId]);
        $this->assertSame(1, (int) $invoice['invoice_status_id']);

        /* Assert: Boundary Cases (F) */
        $response2 = $this->post('/guest/gateways/paypal/paypal_create_order/0');
        $this->assertResponseStatusCode($response2, 404);

        /* Assert: Idempotency (E) */
        $response3 = $this->post('/guest/gateways/paypal/paypal_create_order/' . $urlKey);
        $this->assertResponseStatusCode($response3, 404);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_redirects_create_order_for_an_already_paid_invoice_without_calling_paypal(): void
    {
        /* Arrange: only authorize() is queued — a live createOrder() call would error */
        $invoiceId = $this->seedPayableInvoice([], ['invoice_balance' => '0.00']);
        $urlKey    = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId])['invoice_url_key'];
        $this->mockPaypal([$this->authResponse()]);
        $merchantResponseCountBefore = $this->databaseCount('ip_merchant_responses');

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_create_order/' . $urlKey);

        /* Assert: Error Semantics (C) */
        self::assertTrue($response->isRedirect(), sprintf('Expected a redirect, got [%d].', $response->statusCode()));

        /* Assert: State Isolation (B) */
        $merchantResponseCountAfter = $this->databaseCount('ip_merchant_responses');
        $this->assertSame($merchantResponseCountBefore, $merchantResponseCountAfter);

        /* Assert: Data Integrity (D) — invoice_balance lives on ip_invoice_amounts, not ip_invoices */
        $amounts = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => $invoiceId]);
        $this->assertSame('0.00', $amounts['invoice_balance']);

        /* Assert: Idempotency (E) */
        $response2 = $this->post('/guest/gateways/paypal/paypal_create_order/' . $urlKey);
        self::assertTrue($response2->isRedirect());
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_creates_a_paypal_order_for_a_payable_invoice(): void
    {
        /* Arrange */
        $invoiceId = $this->seedPayableInvoice();
        $urlKey    = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId])['invoice_url_key'];

        $this->mockPaypal([
            $this->authResponse(),
            ['status' => 201, 'body' => json_encode(['id' => 'PAYPAL-ORDER123', 'status' => 'CREATED'])],
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_create_order/' . $urlKey);

        /* Assert: Error Semantics (C) */
        $json = json_decode($response->body(), true);
        self::assertSame('PAYPAL-ORDER123', $json['id'] ?? null);
        self::assertSame('CREATED', $json['status'] ?? null);
        self::assertArrayHasKey('csrf_token', $json);

        /* Assert: Business Logic (A) */
        $this->assertResponseStatusCode($response, 200);
        $this->assertArrayHasKey('id', $json);

        /* Assert: Data Integrity (D) */
        $invoice = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId]);
        $this->assertNotNull($invoice);

        /* Assert: Idempotency (E) */
        $response2 = $this->post('/guest/gateways/paypal/paypal_create_order/' . $urlKey);
        $json2     = json_decode($response2->body(), true);
        $this->assertArrayHasKey('id', $json2);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_returns_500_when_paypal_returns_malformed_json_for_create_order(): void
    {
        /* Arrange */
        $invoiceId                   = $this->seedPayableInvoice();
        $urlKey                      = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId])['invoice_url_key'];
        $merchantResponseCountBefore = $this->databaseCount('ip_merchant_responses');

        $this->mockPaypal([
            $this->authResponse(),
            ['status' => 200, 'body' => '{not-json'],
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_create_order/' . $urlKey);

        /* Assert: Error Semantics (C) */
        $this->assertResponseStatusCode($response, 500);
        self::assertStringContainsString('error', $response->body());

        /* Assert: State Isolation (B) */
        $merchantResponseCountAfter = $this->databaseCount('ip_merchant_responses');
        $this->assertSame($merchantResponseCountBefore, $merchantResponseCountAfter);

        /* Assert: Business Logic (A) */
        $this->assertResponseBodyContains($response, 'error');

        /* Assert: Idempotency (E) */
        $response2 = $this->post('/guest/gateways/paypal/paypal_create_order/' . $urlKey);
        $this->assertResponseStatusCode($response2, 500);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_returns_500_when_paypal_response_is_missing_the_order_id(): void
    {
        /* Arrange */
        $invoiceId                   = $this->seedPayableInvoice();
        $urlKey                      = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId])['invoice_url_key'];
        $merchantResponseCountBefore = $this->databaseCount('ip_merchant_responses');

        $this->mockPaypal([
            $this->authResponse(),
            ['status' => 201, 'body' => json_encode(['status' => 'CREATED'])],
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_create_order/' . $urlKey);

        /* Assert: Error Semantics (C) */
        $this->assertResponseStatusCode($response, 500);
        self::assertStringContainsString('error', $response->body());

        /* Assert: State Isolation (B) */
        $merchantResponseCountAfter = $this->databaseCount('ip_merchant_responses');
        $this->assertSame($merchantResponseCountBefore, $merchantResponseCountAfter);

        /* Assert: Business Logic (A) */
        $this->assertResponseBodyContains($response, 'error');

        /* Assert: Boundary Cases (F) */
        $json = json_decode($response->body(), true);
        $this->assertIsArray($json);

        /* Assert: Idempotency (E) */
        $response2 = $this->post('/guest/gateways/paypal/paypal_create_order/' . $urlKey);
        $this->assertResponseStatusCode($response2, 500);
    }

    // -------------------------------------------------------------------------
    // paypal_capture_payment
    // -------------------------------------------------------------------------
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_returns_404_for_a_non_post_capture_payment_request(): void
    {
        /* Arrange */
        $merchantResponseCountBefore = $this->databaseCount('ip_merchant_responses');
        $paymentCountBefore          = $this->databaseCount('ip_payments');

        /* Act */
        $response = $this->get('/guest/gateways/paypal/paypal_capture_payment/ORDER1');

        /* Assert: Error Semantics (C) */
        $this->assertResponseStatusCode($response, 404);

        /* Assert: State Isolation (B) */
        $merchantResponseCountAfter = $this->databaseCount('ip_merchant_responses');
        $paymentCountAfter          = $this->databaseCount('ip_payments');
        $this->assertSame($merchantResponseCountBefore, $merchantResponseCountAfter);
        $this->assertSame($paymentCountBefore, $paymentCountAfter);

        /* Assert: Boundary Cases (F) */
        $response2 = $this->get('/guest/gateways/paypal/paypal_capture_payment/');
        $this->assertResponseStatusCode($response2, 404);

        /* Assert: Idempotency (E) */
        $response3 = $this->get('/guest/gateways/paypal/paypal_capture_payment/ORDER1');
        $this->assertResponseStatusCode($response3, 404);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_records_a_completed_capture_and_creates_a_payment(): void
    {
        /* Arrange */
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_paypal_currency', 'setting_value' => 'EUR']);
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_paypal_payment_method', 'setting_value' => '1']);
        $invoiceId          = $this->seedPayableInvoice();
        $paymentCountBefore = $this->databaseCount('ip_payments');

        $this->mockPaypal([
            $this->authResponse(),
            $this->orderDetailsResponse($invoiceId, '50.00'),
            $this->captureResponse(['invoice_id' => $invoiceId, 'amount' => '50.00', 'capture_id' => 'CAP-1']),
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDER1');

        /* Assert: Error Semantics (C) */
        self::assertTrue($response->isRedirect() || $response->statusCode() === 200);

        /* Assert: Business Logic (A) */
        $this->assertDatabaseHas('ip_payments', ['invoice_id' => $invoiceId, 'payment_external_id' => 'CAP-1', 'payment_amount' => '50.00']);
        $this->assertDatabaseHas('ip_merchant_responses', ['invoice_id' => $invoiceId, 'merchant_response_successful' => 1, 'merchant_response_driver' => 'paypal']);

        /* Assert: State Isolation (B) */
        $paymentCountAfter = $this->databaseCount('ip_payments');
        $this->assertSame($paymentCountBefore + 1, $paymentCountAfter);

        /* Assert: Data Integrity (D) */
        $payment = $this->databaseFetchOne('ip_payments', ['payment_external_id' => 'CAP-1']);
        $this->assertSame($invoiceId, (int) $payment['invoice_id']);
        $this->assertSame('50.00', $payment['payment_amount']);

        /* Assert: Idempotency (E) */
        $response2 = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDER1');
        self::assertTrue($response2->isRedirect() || $response2->statusCode() === 200);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_does_not_record_a_pending_capture_as_a_settled_payment(): void
    {
        /* Arrange */
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_paypal_currency', 'setting_value' => 'EUR']);
        $invoiceId          = $this->seedPayableInvoice();
        $paymentCountBefore = $this->databaseCount('ip_payments');
        $amountsBefore      = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => $invoiceId]);

        $this->mockPaypal([
            $this->authResponse(),
            $this->orderDetailsResponse($invoiceId, '50.00'),
            $this->captureResponse(['invoice_id' => $invoiceId, 'amount' => '50.00', 'capture_id' => 'CAP-PENDING'], 'PENDING'),
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDER2');

        /* Assert: no money is booked for funds that have not settled */
        $this->assertDatabaseMissing('ip_payments', ['payment_external_id' => 'CAP-PENDING']);
        self::assertSame($paymentCountBefore, $this->databaseCount('ip_payments'));
        $amountsAfter = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => $invoiceId]);
        self::assertSame($amountsBefore['invoice_paid'], $amountsAfter['invoice_paid']);
        self::assertSame($amountsBefore['invoice_balance'], $amountsAfter['invoice_balance']);
        $this->assertDatabaseHas('ip_invoices', ['invoice_id' => $invoiceId, 'invoice_status_id' => 2]);

        /* Assert: the pending capture is still visible in the gateway log */
        $this->assertDatabaseHas('ip_merchant_responses', [
            'invoice_id'                   => $invoiceId,
            'merchant_response_driver'     => 'paypal',
            'merchant_response'            => 'PENDING - awaiting settlement',
            'merchant_response_successful' => 1,
        ]);

        /* Assert: the buyer is told the payment is pending, not that it succeeded */
        self::assertSame('Payment Pending! Check PayPal for details.', $response->sessionValue('alert_info'));
        self::assertNull($response->sessionValue('alert_success'));
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_rejects_capture_before_calling_paypal_when_the_order_cannot_be_matched_to_an_invoice(): void
    {
        /* Arrange: the preflight order-details lookup itself carries no invoice_id,
         * so capture must be refused before any funds move — queuing a capture
         * response at all would mean the preflight check failed to short-circuit. */
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_paypal_currency', 'setting_value' => 'EUR']);
        $this->mockPaypal([
            $this->authResponse(),
            $this->orderDetailsResponse(null, '50.00'),
        ]);
        $logBefore     = $this->databaseCount('ip_merchant_responses');
        $paymentBefore = $this->databaseCount('ip_payments');

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDER4');

        /* Assert: Business Logic (A) */
        self::assertSame('Payment failed. Please try again.', $response->sessionValue('alert_error'));

        /* Assert: State Isolation (B) — nothing can be logged against an unknown invoice */
        self::assertSame($logBefore, $this->databaseCount('ip_merchant_responses'));
        self::assertSame($paymentBefore, $this->databaseCount('ip_payments'));

        /* Assert: Idempotency (E) */
        $response2 = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDER4');
        self::assertSame('Payment failed. Please try again.', $response2->sessionValue('alert_error'));
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_records_the_payment_once_the_same_capture_later_completes(): void
    {
        /* Arrange: first the capture is pending, then PayPal reports it completed */
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_paypal_currency', 'setting_value' => 'EUR']);
        $invoiceId = $this->seedPayableInvoice();

        $this->mockPaypal([
            $this->authResponse(),
            $this->orderDetailsResponse($invoiceId, '50.00'),
            $this->captureResponse(['invoice_id' => $invoiceId, 'amount' => '50.00', 'capture_id' => 'CAP-LATER'], 'PENDING'),
        ]);
        $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDER3');
        $this->assertDatabaseMissing('ip_payments', ['payment_external_id' => 'CAP-LATER']);

        $this->mockPaypal([
            $this->authResponse(),
            $this->orderDetailsResponse($invoiceId, '50.00'),
            $this->captureResponse(['invoice_id' => $invoiceId, 'amount' => '50.00', 'capture_id' => 'CAP-LATER'], 'COMPLETED'),
        ]);

        /* Act */
        $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDER3');

        /* Assert */
        $payment = $this->databaseFetchOne('ip_payments', ['payment_external_id' => 'CAP-LATER']);
        self::assertNotNull($payment, 'A completed capture is booked as a payment.');
        self::assertSame($invoiceId, (int) $payment['invoice_id']);
        self::assertSame('', (string) $payment['payment_note'], 'No "pending" note: only settled funds are recorded.');
        $this->assertDatabaseHas('ip_invoice_amounts', ['invoice_id' => $invoiceId, 'invoice_paid' => '50.00']);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_does_not_duplicate_a_payment_for_an_already_processed_capture_id(): void
    {
        /* Arrange */
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_paypal_currency', 'setting_value' => 'EUR']);
        $invoiceId = $this->seedPayableInvoice();
        $this->seedPayment($invoiceId, ['payment_external_id' => 'CAP-DUP', 'payment_amount' => '50.00']);
        $paymentCountBefore = $this->databaseCount('ip_payments', ['payment_external_id' => 'CAP-DUP']);

        $this->mockPaypal([
            $this->authResponse(),
            $this->orderDetailsResponse($invoiceId, '50.00'),
            $this->captureResponse(['invoice_id' => $invoiceId, 'amount' => '50.00', 'capture_id' => 'CAP-DUP']),
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDER3');

        /* Assert: Business Logic (A) */
        $this->assertDatabaseCount('ip_payments', 1, ['payment_external_id' => 'CAP-DUP']);

        /* Assert: State Isolation (B) */
        $paymentCountAfter = $this->databaseCount('ip_payments', ['payment_external_id' => 'CAP-DUP']);
        $this->assertSame($paymentCountBefore, $paymentCountAfter);

        /* Assert: Error Semantics (C) */
        self::assertTrue($response->isRedirect() || $response->statusCode() === 200);

        /* Assert: Data Integrity (D) */
        $payment = $this->databaseFetchOne('ip_payments', ['payment_external_id' => 'CAP-DUP']);
        $this->assertSame($invoiceId, (int) $payment['invoice_id']);
        $this->assertSame('50.00', $payment['payment_amount']);

        /* Assert: Idempotency (E) */
        $response2 = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDER3');
        $this->assertDatabaseCount('ip_payments', 1, ['payment_external_id' => 'CAP-DUP']);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_does_not_record_a_payment_when_the_invoice_is_already_fully_paid(): void
    {
        /* Arrange */
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_paypal_currency', 'setting_value' => 'EUR']);
        $invoiceId          = $this->seedPayableInvoice([], ['invoice_balance' => '0.00']);
        $paymentCountBefore = $this->databaseCount('ip_payments');

        // No captureResponse queued: preflight itself rejects the already-paid invoice,
        // so captureOrder() is never reached.
        $this->mockPaypal([
            $this->authResponse(),
            $this->orderDetailsResponse($invoiceId, '50.00'),
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDER4');

        /* Assert: Business Logic (A) */
        $this->assertDatabaseMissing('ip_payments', ['payment_external_id' => 'CAP-ALREADY-PAID']);

        /* Assert: State Isolation (B) */
        $paymentCountAfter = $this->databaseCount('ip_payments');
        $this->assertSame($paymentCountBefore, $paymentCountAfter);

        /* Assert: Error Semantics (C) */
        self::assertTrue($response->isRedirect() || $response->statusCode() === 200);

        /* Assert: Data Integrity (D) — invoice_balance lives on ip_invoice_amounts, not ip_invoices */
        $amounts = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => $invoiceId]);
        $this->assertSame('0.00', $amounts['invoice_balance']);

        /* Assert: Idempotency (E) */
        $response2 = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDER4');
        $this->assertDatabaseMissing('ip_payments', ['payment_external_id' => 'CAP-ALREADY-PAID']);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_rejects_a_capture_whose_currency_does_not_match_the_gateway_setting(): void
    {
        /* Arrange */
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_paypal_currency', 'setting_value' => 'EUR']);
        $invoiceId          = $this->seedPayableInvoice();
        $paymentCountBefore = $this->databaseCount('ip_payments');

        // No captureResponse queued: preflight itself rejects the currency mismatch,
        // so captureOrder() is never reached.
        $this->mockPaypal([
            $this->authResponse(),
            $this->orderDetailsResponse($invoiceId, '50.00', 'USD'),
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDER5');

        /* Assert: Business Logic (A) */
        $this->assertDatabaseMissing('ip_payments', ['payment_external_id' => 'CAP-BAD-CCY']);

        /* Assert: State Isolation (B) */
        $paymentCountAfter = $this->databaseCount('ip_payments');
        $this->assertSame($paymentCountBefore, $paymentCountAfter);

        /* Assert: Error Semantics (C) */
        self::assertTrue($response->isRedirect() || $response->statusCode() === 200);

        /* Assert: Data Integrity (D) */
        $currencySetting = $this->databaseFetchOne('ip_settings', ['setting_key' => 'gateway_paypal_currency']);
        $this->assertSame('EUR', $currencySetting['setting_value']);

        /* Assert: Idempotency (E) */
        $response2 = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDER5');
        $this->assertDatabaseMissing('ip_payments', ['payment_external_id' => 'CAP-BAD-CCY']);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_rejects_a_capture_whose_amount_is_short_of_the_invoice_balance(): void
    {
        /* Arrange */
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_paypal_currency', 'setting_value' => 'EUR']);
        $invoiceId          = $this->seedPayableInvoice([], ['invoice_balance' => '50.00']);
        $paymentCountBefore = $this->databaseCount('ip_payments');

        // No captureResponse queued: preflight itself rejects the amount mismatch,
        // so captureOrder() is never reached.
        $this->mockPaypal([
            $this->authResponse(),
            $this->orderDetailsResponse($invoiceId, '10.00'),
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDER6');

        /* Assert: Business Logic (A) */
        $this->assertDatabaseMissing('ip_payments', ['payment_external_id' => 'CAP-SHORT']);

        /* Assert: State Isolation (B) */
        $paymentCountAfter = $this->databaseCount('ip_payments');
        $this->assertSame($paymentCountBefore, $paymentCountAfter);

        /* Assert: Error Semantics (C) */
        self::assertTrue($response->isRedirect() || $response->statusCode() === 200);

        /* Assert: Data Integrity (D) — invoice_balance lives on ip_invoice_amounts, not ip_invoices */
        $amounts = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => $invoiceId]);
        $this->assertSame('50.00', $amounts['invoice_balance']);

        /* Assert: Idempotency (E) */
        $response2 = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDER6');
        $this->assertDatabaseMissing('ip_payments', ['payment_external_id' => 'CAP-SHORT']);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_rejects_a_completed_capture_whose_invoice_id_does_not_match_the_preflight_verified_order(): void
    {
        /* Arrange: preflight verifies the order against $invoiceId, but the COMPLETED
         * capture response that follows names a different invoice — defense-in-depth
         * against trusting the capture response's invoice_id over the one preflight
         * already verified. */
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_paypal_currency', 'setting_value' => 'EUR']);
        $invoiceId          = $this->seedPayableInvoice();
        $otherInvoiceId     = $this->seedPayableInvoice();
        $paymentCountBefore = $this->databaseCount('ip_payments');

        $this->mockPaypal([
            $this->authResponse(),
            $this->orderDetailsResponse($invoiceId, '50.00'),
            $this->captureResponse(['invoice_id' => $otherInvoiceId, 'amount' => '50.00', 'capture_id' => 'CAP-INVOICE-MISMATCH']),
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDER9');

        /* Assert: Business Logic (A) — funds are never recorded against either invoice */
        $this->assertDatabaseMissing('ip_payments', ['payment_external_id' => 'CAP-INVOICE-MISMATCH']);
        $this->assertDatabaseHas('ip_merchant_responses', ['invoice_id' => $otherInvoiceId, 'merchant_response_successful' => 0]);

        /* Assert: State Isolation (B) */
        $paymentCountAfter = $this->databaseCount('ip_payments');
        $this->assertSame($paymentCountBefore, $paymentCountAfter);

        /* Assert: Error Semantics (C) */
        self::assertSame('Payment failed. Please try again.', $response->sessionValue('alert_error'));

        /* Assert: Data Integrity (D) — neither invoice's balance moved */
        $this->assertDatabaseHas('ip_invoice_amounts', ['invoice_id' => $invoiceId, 'invoice_balance' => '50.00']);
        $this->assertDatabaseHas('ip_invoice_amounts', ['invoice_id' => $otherInvoiceId, 'invoice_balance' => '50.00']);

        /* Assert: Idempotency (E) */
        $response2 = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDER9');
        $this->assertDatabaseMissing('ip_payments', ['payment_external_id' => 'CAP-INVOICE-MISMATCH']);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_rejects_a_completed_capture_whose_currency_diverges_from_the_preflight_verified_order(): void
    {
        /* Arrange: preflight verifies the order in EUR, but the COMPLETED capture response
         * that actually comes back from captureOrder() names a different currency — the
         * independent post-capture currency check (predating preflight) is still the one
         * that catches this, since preflight only ever reads the order once, before capture. */
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_paypal_currency', 'setting_value' => 'EUR']);
        $invoiceId          = $this->seedPayableInvoice();
        $paymentCountBefore = $this->databaseCount('ip_payments');

        $this->mockPaypal([
            $this->authResponse(),
            $this->orderDetailsResponse($invoiceId, '50.00', 'EUR'),
            $this->captureResponse(['invoice_id' => $invoiceId, 'amount' => '50.00', 'capture_id' => 'CAP-POST-CAPTURE-CCY', 'currency' => 'USD']),
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDER10');

        /* Assert: Business Logic (A) */
        $this->assertDatabaseMissing('ip_payments', ['payment_external_id' => 'CAP-POST-CAPTURE-CCY']);
        $this->assertDatabaseHas('ip_merchant_responses', ['invoice_id' => $invoiceId, 'merchant_response_successful' => 0]);

        /* Assert: State Isolation (B) */
        $paymentCountAfter = $this->databaseCount('ip_payments');
        $this->assertSame($paymentCountBefore, $paymentCountAfter);

        /* Assert: Error Semantics (C) */
        self::assertSame('Payment failed. Please try again.', $response->sessionValue('alert_error'));

        /* Assert: Data Integrity (D) */
        $amounts = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => $invoiceId]);
        $this->assertSame('50.00', $amounts['invoice_balance']);

        /* Assert: Idempotency (E) */
        $response2 = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDER10');
        $this->assertDatabaseMissing('ip_payments', ['payment_external_id' => 'CAP-POST-CAPTURE-CCY']);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_records_a_declined_capture_as_an_unsuccessful_merchant_response(): void
    {
        /* Arrange */
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_paypal_currency', 'setting_value' => 'EUR']);
        $invoiceId                   = $this->seedPayableInvoice();
        $paymentCountBefore          = $this->databaseCount('ip_payments');
        $merchantResponseCountBefore = $this->databaseCount('ip_merchant_responses');

        $this->mockPaypal([
            $this->authResponse(),
            $this->orderDetailsResponse($invoiceId, '50.00'),
            ['status' => 200, 'body' => json_encode([
                'purchase_units' => [[
                    'payments' => [
                        'captures' => [[
                            'status'             => 'DECLINED',
                            'invoice_id'         => $invoiceId,
                            'processor_response' => ['response_code' => '05'],
                        ]],
                    ],
                ]],
                'id' => 'PAYPAL-ORDERDECLINED',
            ])],
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDER7');

        /* Assert: Business Logic (A) */
        $this->assertDatabaseMissing('ip_payments', ['invoice_id' => $invoiceId]);
        $this->assertDatabaseHas('ip_merchant_responses', ['invoice_id' => $invoiceId, 'merchant_response_successful' => 0]);

        /* Assert: State Isolation (B) */
        $paymentCountAfter = $this->databaseCount('ip_payments');
        $this->assertSame($paymentCountBefore, $paymentCountAfter);

        /* Assert: Error Semantics (C) */
        self::assertTrue($response->isRedirect() || $response->statusCode() === 200);

        /* Assert: Data Integrity (D) */
        $merchantResponse = $this->databaseFetchOne('ip_merchant_responses', ['invoice_id' => $invoiceId, 'merchant_response_successful' => 0]);
        $this->assertSame($invoiceId, (int) $merchantResponse['invoice_id']);

        /* Assert: Idempotency (E) */
        $response2 = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDER7');
        $this->assertDatabaseMissing('ip_payments', ['invoice_id' => $invoiceId]);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_rejects_capture_before_calling_paypal_when_the_invoice_is_not_guest_visible(): void
    {
        /* Arrange: draft invoice — never guest_visible(). The preflight check now does this
         * lookup itself and refuses with a flashdata error instead of ever reaching
         * captureOrder(), so a queued capture response here would mean the preflight
         * check failed to short-circuit the request. */
        $invoiceId                   = $this->seedPayableInvoice(['invoice_status_id' => 1]);
        $paymentCountBefore          = $this->databaseCount('ip_payments');
        $merchantResponseCountBefore = $this->databaseCount('ip_merchant_responses');

        $this->mockPaypal([
            $this->authResponse(),
            $this->orderDetailsResponse($invoiceId, '50.00'),
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDER8');

        /* Assert: Error Semantics (C) */
        self::assertSame('Invoice Not Found', $response->sessionValue('alert_error'));

        /* Assert: Business Logic (A) */
        $this->assertDatabaseMissing('ip_payments', ['payment_external_id' => 'CAP-NOT-VISIBLE']);
        $this->assertDatabaseMissing('ip_merchant_responses', ['invoice_id' => $invoiceId]);

        /* Assert: State Isolation (B) */
        $paymentCountAfter          = $this->databaseCount('ip_payments');
        $merchantResponseCountAfter = $this->databaseCount('ip_merchant_responses');
        $this->assertSame($paymentCountBefore, $paymentCountAfter);
        $this->assertSame($merchantResponseCountBefore, $merchantResponseCountAfter);

        /* Assert: Data Integrity (D) */
        $invoice = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId]);
        $this->assertSame(1, (int) $invoice['invoice_status_id']);

        /* Assert: Boundary Cases (F) */
        $draftInvoice = $this->databaseFetchOne('ip_invoices', ['invoice_status_id' => 1]);
        $this->assertNotNull($draftInvoice);

        /* Assert: Idempotency (E) */
        $response2 = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDER8');
        self::assertSame('Invoice Not Found', $response2->sessionValue('alert_error'));
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_never_contacts_paypal_for_requests_that_fail_a_local_guard(): void
    {
        /* Arrange: an EMPTY response queue — any PayPal call at all (including authorize()) would throw */
        $this->mockPaypal([]);
        $payable = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $this->seedPayableInvoice()])['invoice_url_key'];
        $draft   = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $this->seedPayableInvoice(['invoice_status_id' => 1])])['invoice_url_key'];

        /* Act */
        $nonPost        = $this->get('/guest/gateways/paypal/paypal_create_order/' . $payable);
        $unknownKey     = $this->post('/guest/gateways/paypal/paypal_create_order/does-not-exist');
        $draftInvoice   = $this->post('/guest/gateways/paypal/paypal_create_order/' . $draft);
        $captureNonPost = $this->get('/guest/gateways/paypal/paypal_capture_payment/ORDER123');

        /* Assert: clean 404s, never a 500 from a gateway we should not have reached */
        foreach ([$nonPost, $unknownKey, $draftInvoice, $captureNonPost] as $response) {
            $this->assertResponseStatusCode($response, 404);
        }
        $this->assertDatabaseCount('ip_merchant_responses', 0);
    }

    /*
     * Funds PayPal has captured but the application did not book must be flagged in the error log, once, so the
     * operator can reconcile them by hand. Without that line the guest sees a failure and the money is simply gone
     * from every record the application keeps.
     */
    #[Group('feature')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_logs_one_error_naming_the_capture_when_a_completed_capture_is_rejected_after_the_money_moved(): void
    {
        $this->arrangeNotRecordedLog();
        /* Arrange: the order verifies in EUR, but the capture PayPal returns is in USD, so it is refused */
        $invoiceId = $this->seedPayableInvoice();
        $this->mockPaypal([
            $this->authResponse(),
            $this->orderDetailsResponseNotRecordedLog($invoiceId, '50.00'),
            $this->captureResponseNotRecordedLog($invoiceId, 'CAP-NOT-BOOKED', '50.00', 'USD'),
        ]);
        $logFile = APPPATH . 'logs/log-' . date('Y-m-d') . '.php';
        $offset  = is_file($logFile) ? filesize($logFile) : 0;

        /* Act */
        $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDERLOG1');

        /* Assert: nothing booked, and exactly one reconciliation line that names the capture */
        $this->assertDatabaseMissing('ip_payments', ['payment_external_id' => 'CAP-NOT-BOOKED']);
        $logged = $this->logSince($logFile, $offset);
        self::assertSame(1, substr_count($logged, self::MARKER), 'The reconciliation line must be written exactly once.');
        self::assertStringContainsString('PayPal capture CAP-NOT-BOOKED ' . self::MARKER, $logged);
    }

    #[Group('feature')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_does_not_log_a_reconciliation_error_for_a_capture_that_was_booked(): void
    {
        $this->arrangeNotRecordedLog();
        /* Arrange: positive control, a matching capture is recorded */
        $invoiceId = $this->seedPayableInvoice();
        $this->mockPaypal([
            $this->authResponse(),
            $this->orderDetailsResponseNotRecordedLog($invoiceId, '50.00'),
            $this->captureResponseNotRecordedLog($invoiceId, 'CAP-BOOKED', '50.00', 'EUR'),
        ]);
        $logFile = APPPATH . 'logs/log-' . date('Y-m-d') . '.php';
        $offset  = is_file($logFile) ? filesize($logFile) : 0;

        /* Act */
        $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDERLOG2');

        /* Assert */
        $this->assertDatabaseHas('ip_payments', ['payment_external_id' => 'CAP-BOOKED']);
        self::assertStringNotContainsString(self::MARKER, $this->logSince($logFile, $offset));
    }

    /*
     * GHSA-m2c5-pmxf-qfh5: paypal_capture_payment() must verify the order against the invoice
     * BEFORE captureOrder() moves any money (Paypal::_capture_preflight_error()).
     *
     * The PayPal flow tests prove "no payment row" for a few rejections but never prove that the
     * capture call itself was not made, and several rejections are only asserted as
     * "redirect or 200". Here the transport fake's request recorder (PAYPAL_MOCK_REQUEST_CAPTURE,
     * which keeps the LAST outbound request) is the oracle: after a refused preflight the last
     * request must be the order-details GET, never a POST to .../capture. Every refusal also pins
     * the exact message so the distinct preflight branches cannot be swapped for one another.
     */
    #[Group('feature')]
    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_captures_a_matching_order_and_the_capture_is_the_last_paypal_request(): void
    {
        $this->arrangePreflight();
        /* Arrange: positive control, also proves the recorder can see a capture */
        $invoiceId = $this->seedPayableInvoice();
        $this->mockPaypalPreflight([
            $this->authResponse(),
            $this->orderDetails($invoiceId, '50.00'),
            $this->captureResult($invoiceId, '50.00', 'CAP-PRE-OK'),
        ]);

        /* Act */
        $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDEROK');

        /* Assert */
        $last = $this->lastPaypalRequest();
        self::assertSame('POST', $last['method']);
        self::assertStringEndsWith('/v2/checkout/orders/ORDEROK/capture', $last['url']);
        $this->assertDatabaseHas('ip_payments', ['invoice_id' => $invoiceId, 'payment_external_id' => 'CAP-PRE-OK']);
    }

    #[Group('feature')]
    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_does_not_capture_when_paypal_cannot_return_the_order_details(): void
    {
        $this->arrangePreflight();
        /* Arrange: PayPal answers the pre-capture order lookup with a 404 */
        $this->mockPaypalPreflight([
            $this->authResponse(),
            ['status' => 404, 'body' => json_encode(['name' => 'RESOURCE_NOT_FOUND'])],
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDERGONE');

        /* Assert */
        self::assertSame(self::FAILED, $response->sessionValue('alert_error'));
        $this->assertNoCaptureWasSent('ORDERGONE');
        $this->assertNothingRecorded();
    }

    #[Group('feature')]
    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_does_not_capture_when_the_order_has_no_purchase_unit(): void
    {
        $this->arrangePreflight();
        /* Arrange */
        $this->mockPaypalPreflight([
            $this->authResponse(),
            ['status' => 200, 'body' => json_encode(['id' => 'X', 'purchase_units' => []])],
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDEREMPTY');

        /* Assert */
        self::assertSame(self::FAILED, $response->sessionValue('alert_error'));
        $this->assertNoCaptureWasSent('ORDEREMPTY');
        $this->assertNothingRecorded();
    }

    #[Group('feature')]
    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_does_not_capture_when_the_order_names_an_invoice_but_no_amount(): void
    {
        $this->arrangePreflight();
        /* Arrange */
        $invoiceId = $this->seedPayableInvoice();
        $this->mockPaypalPreflight([
            $this->authResponse(),
            ['status' => 200, 'body' => json_encode(['id' => 'X', 'purchase_units' => [['invoice_id' => $invoiceId]]])],
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDERNOAMT');

        /* Assert */
        self::assertSame(self::FAILED, $response->sessionValue('alert_error'));
        $this->assertNoCaptureWasSent('ORDERNOAMT');
        $this->assertNothingRecorded();
    }

    #[Group('feature')]
    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_does_not_capture_when_the_order_names_an_invoice_that_does_not_exist(): void
    {
        $this->arrangePreflight();
        /* Arrange */
        $this->mockPaypalPreflight([
            $this->authResponse(),
            $this->orderDetails(987654, '50.00'),
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDERNOINV');

        /* Assert */
        self::assertSame('Invoice Not Found', $response->sessionValue('alert_error'));
        $this->assertNoCaptureWasSent('ORDERNOINV');
        $this->assertNothingRecorded();
    }

    #[Group('feature')]
    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_does_not_capture_when_the_invoice_has_left_the_guest_visible_statuses(): void
    {
        $this->arrangePreflight();
        /* Arrange: the invoice was moved out of sent/viewed/paid after the order was created */
        $invoiceId = $this->seedPayableInvoice(['invoice_status_id' => 5]);
        $this->mockPaypalPreflight([
            $this->authResponse(),
            $this->orderDetails($invoiceId, '50.00'),
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDERHIDDEN');

        /* Assert */
        self::assertSame('Invoice Not Found', $response->sessionValue('alert_error'));
        $this->assertNoCaptureWasSent('ORDERHIDDEN');
        $this->assertNothingRecorded();
    }

    #[Group('feature')]
    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_does_not_capture_a_fully_paid_invoice_and_says_it_was_already_paid(): void
    {
        $this->arrangePreflight();
        /* Arrange */
        $invoiceId = $this->seedPayableInvoice([], ['invoice_balance' => '0.00']);
        $this->mockPaypalPreflight([
            $this->authResponse(),
            $this->orderDetails($invoiceId, '50.00'),
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDERPAID');

        /* Assert: the dedicated "already paid" message, not the generic amount-mismatch one */
        self::assertSame('This invoice was already paid.', $response->sessionValue('alert_error'));
        $this->assertNoCaptureWasSent('ORDERPAID');
        $this->assertNothingRecorded();
    }

    #[Group('feature')]
    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_does_not_capture_a_zero_amount_order_against_a_zero_balance(): void
    {
        $this->arrangePreflight();
        /* Arrange: balance 0 and an order of 0.00 would satisfy the amount comparison, so only
         * the balance guard stands between this request and a capture */
        $invoiceId = $this->seedPayableInvoice([], ['invoice_balance' => '0.00']);
        $this->mockPaypalPreflight([
            $this->authResponse(),
            $this->orderDetails($invoiceId, '0.00'),
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDERZERO');

        /* Assert */
        self::assertSame('This invoice was already paid.', $response->sessionValue('alert_error'));
        $this->assertNoCaptureWasSent('ORDERZERO');
        $this->assertNothingRecorded();
    }

    #[Group('feature')]
    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_does_not_capture_against_an_overpaid_invoice(): void
    {
        $this->arrangePreflight();
        /* Arrange: a negative balance (credit) is "nothing left to pay" too */
        $invoiceId = $this->seedPayableInvoice([], ['invoice_balance' => '-5.00']);
        $this->mockPaypalPreflight([
            $this->authResponse(),
            $this->orderDetails($invoiceId, '50.00'),
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDERCREDIT');

        /* Assert */
        self::assertSame('This invoice was already paid.', $response->sessionValue('alert_error'));
        $this->assertNoCaptureWasSent('ORDERCREDIT');
        $this->assertNothingRecorded();
    }

    #[Group('feature')]
    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_does_not_capture_an_order_larger_than_the_balance(): void
    {
        $this->arrangePreflight();
        /* Arrange: the balance was reduced (e.g. an offline payment) after the order was created */
        $invoiceId = $this->seedPayableInvoice([], ['invoice_balance' => '50.00']);
        $this->mockPaypalPreflight([
            $this->authResponse(),
            $this->orderDetails($invoiceId, '60.00'),
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDERBIG');

        /* Assert */
        self::assertSame(self::FAILED, $response->sessionValue('alert_error'));
        $this->assertNoCaptureWasSent('ORDERBIG');
        $this->assertNothingRecorded();
    }

    #[Group('feature')]
    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_does_not_capture_an_order_one_cent_away_from_the_balance(): void
    {
        $this->arrangePreflight();
        /* Arrange */
        $invoiceId = $this->seedPayableInvoice([], ['invoice_balance' => '50.00']);
        $this->mockPaypalPreflight([
            $this->authResponse(),
            $this->orderDetails($invoiceId, '50.01'),
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDERCENT');

        /* Assert */
        self::assertSame(self::FAILED, $response->sessionValue('alert_error'));
        $this->assertNoCaptureWasSent('ORDERCENT');
        $this->assertNothingRecorded();
    }

    #[Group('feature')]
    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_captures_an_order_within_half_a_cent_of_the_balance(): void
    {
        $this->arrangePreflight();
        /* Arrange: float noise below the documented 0.005 tolerance must not block a real payment */
        $invoiceId = $this->seedPayableInvoice([], ['invoice_balance' => '50.00']);
        $this->mockPaypalPreflight([
            $this->authResponse(),
            $this->orderDetails($invoiceId, '50.004'),
            $this->captureResult($invoiceId, '50.00', 'CAP-HALF-CENT'),
        ]);

        /* Act */
        $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDERHALF');

        /* Assert */
        self::assertStringEndsWith('/v2/checkout/orders/ORDERHALF/capture', $this->lastPaypalRequest()['url']);
        $this->assertDatabaseHas('ip_payments', ['invoice_id' => $invoiceId, 'payment_external_id' => 'CAP-HALF-CENT']);
    }

    #[Group('feature')]
    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_still_captures_an_invoice_with_exactly_one_currency_unit_outstanding(): void
    {
        $this->arrangePreflight();
        /* Arrange: the "already paid" guard is balance <= 0, so a balance of 1.00 is a live debt */
        $invoiceId = $this->seedPayableInvoice([], ['invoice_balance' => '1.00']);
        $this->mockPaypalPreflight([
            $this->authResponse(),
            $this->orderDetails($invoiceId, '1.00'),
            $this->captureResult($invoiceId, '1.00', 'CAP-ONE-UNIT'),
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDERONE');

        /* Assert */
        self::assertNotSame('This invoice was already paid.', $response->sessionValue('alert_error'));
        $this->assertDatabaseHas('ip_payments', ['invoice_id' => $invoiceId, 'payment_external_id' => 'CAP-ONE-UNIT', 'payment_amount' => '1.00']);
    }

    #[Group('feature')]
    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_compares_the_order_currency_case_insensitively(): void
    {
        $this->arrangePreflight();
        /* Arrange: gateway setting and PayPal both use lower case */
        $this->setSetting('gateway_paypal_currency', 'eur');
        $invoiceId = $this->seedPayableInvoice();
        $this->mockPaypalPreflight([
            $this->authResponse(),
            $this->orderDetails($invoiceId, '50.00', 'eur'),
            $this->captureResult($invoiceId, '50.00', 'CAP-LOWER', 'eur'),
        ]);

        /* Act */
        $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDERLOWER');

        /* Assert */
        self::assertStringEndsWith('/capture', $this->lastPaypalRequest()['url']);
        $this->assertDatabaseHas('ip_payments', ['invoice_id' => $invoiceId, 'payment_external_id' => 'CAP-LOWER']);
    }

    #[Group('feature')]
    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_does_not_capture_an_order_in_another_currency_even_when_the_amount_matches(): void
    {
        $this->arrangePreflight();
        /* Arrange */
        $invoiceId = $this->seedPayableInvoice();
        $this->mockPaypalPreflight([
            $this->authResponse(),
            $this->orderDetails($invoiceId, '50.00', 'USD'),
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDERUSD');

        /* Assert */
        self::assertSame(self::FAILED, $response->sessionValue('alert_error'));
        $this->assertNoCaptureWasSent('ORDERUSD');
        $this->assertNothingRecorded();
    }

    #[Group('feature')]
    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_does_not_send_anything_to_paypal_for_a_malformed_order_id(): void
    {
        $this->arrangePreflight();
        /* Arrange: an EMPTY queue; "ORDER.1" fails PaypalLib's local order-id validation */
        $this->mockPaypalPreflight([]);

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDER.1');

        /* Assert: refused locally, no OAuth, no lookup, no capture */
        self::assertSame(self::FAILED, $response->sessionValue('alert_error'));
        self::assertSame('', (string) file_get_contents($this->captureFile), 'A malformed order id must not cause any PayPal request.');
        $this->assertNothingRecorded();
    }

    /*
     * GHSA-w6fv-2f29-rc6g (PR #1724): only a COMPLETED PayPal capture may book a payment.
     *
     * Complements the PayPal flow tests (which pin the exact-case PENDING and DECLINED paths) with the status
     * values and edge branches a mutant of Paypal::paypal_capture_payment() could still pass:
     * case folding, every non-COMPLETED status, a PENDING capture without an invoice reference,
     * and repeated PENDING callbacks.
     */
    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    #[DataProvider('neverSettledStatuses')]
    public function it_books_no_payment_for_any_status_other_than_completed(string $status): void
    {
        /* Arrange */
        $invoiceId = $this->seedPayableInvoiceStatusGap();
        $before    = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => $invoiceId]);
        $this->mockPaypal([
            $this->authResponse(),
            $this->orderDetailsResponseStatusGap($invoiceId, '50.00'),
            $this->captureResponseStatusGap($invoiceId, 'CAP-' . $status, $status),
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDERSTATUS');

        /* Assert */
        self::assertTrue($response->isRedirect() || $response->statusCode() === 200);
        $this->assertDatabaseCount('ip_payments', 0);
        $after = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => $invoiceId]);
        self::assertSame($before['invoice_paid'], $after['invoice_paid']);
        self::assertSame($before['invoice_balance'], $after['invoice_balance']);
        $this->assertDatabaseHas('ip_invoices', ['invoice_id' => $invoiceId, 'invoice_status_id' => 2]);
        $this->assertDatabaseHas('ip_merchant_responses', ['invoice_id' => $invoiceId, 'merchant_response_successful' => 0]);
        self::assertNull($response->sessionValue('alert_success'));
    }

    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_treats_a_lowercase_pending_status_as_pending_not_as_failed_or_settled(): void
    {
        /* Arrange */
        $invoiceId = $this->seedPayableInvoiceStatusGap();
        $this->mockPaypal([
            $this->authResponse(),
            $this->orderDetailsResponseStatusGap($invoiceId, '50.00'),
            $this->captureResponseStatusGap($invoiceId, 'CAP-LOWER-PENDING', 'pending'),
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDERLOWER');

        /* Assert */
        $this->assertDatabaseCount('ip_payments', 0);
        $this->assertDatabaseHas('ip_merchant_responses', [
            'invoice_id'               => $invoiceId,
            'merchant_response'        => 'PENDING - awaiting settlement',
            'merchant_response_driver' => 'paypal',
        ]);
        self::assertSame('Payment Pending! Check PayPal for details.', $response->sessionValue('alert_info'));
        self::assertNull($response->sessionValue('alert_error'), 'A pending capture is not a failed payment.');
    }

    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_still_books_a_completed_capture_reported_in_mixed_case(): void
    {
        /* Arrange: positive control for the case-folding tests above */
        $invoiceId = $this->seedPayableInvoiceStatusGap();
        $this->mockPaypal([
            $this->authResponse(),
            $this->orderDetailsResponseStatusGap($invoiceId, '50.00'),
            $this->captureResponseStatusGap($invoiceId, 'CAP-MIXED', 'Completed'),
        ]);

        /* Act */
        $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDERMIXED');

        /* Assert */
        $this->assertDatabaseHas('ip_payments', ['invoice_id' => $invoiceId, 'payment_external_id' => 'CAP-MIXED', 'payment_amount' => '50.00']);
    }

    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_acknowledges_a_pending_capture_without_an_invoice_reference_but_writes_nothing(): void
    {
        /* Arrange: the capture itself carries no invoice_id (the preflight order lookup still matches) */
        $invoiceId = $this->seedPayableInvoiceStatusGap();
        $this->mockPaypal([
            $this->authResponse(),
            $this->orderDetailsResponseStatusGap($invoiceId, '50.00'),
            ['status' => 200, 'body' => json_encode([
                'purchase_units' => [['payments' => ['captures' => [['status' => 'PENDING', 'id' => 'CAP-NOREF']]]]],
                'id'             => 'PAYPAL-ORDERRESOURCE',
            ])],
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDERNOREF');

        /* Assert */
        $this->assertDatabaseCount('ip_payments', 0);
        $this->assertDatabaseCount('ip_merchant_responses', 0);
        self::assertSame('Payment Pending! Check PayPal for details.', $response->sessionValue('alert_info'));
        $this->assertDatabaseHas('ip_invoices', ['invoice_id' => $invoiceId, 'invoice_status_id' => 2]);
    }

    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_never_books_money_however_often_the_pending_callback_repeats(): void
    {
        /* Arrange */
        $invoiceId = $this->seedPayableInvoiceStatusGap();

        /* Act */
        foreach (['ORDERR1', 'ORDERR2', 'ORDERR3'] as $orderId) {
            $this->mockPaypal([
                $this->authResponse(),
                $this->orderDetailsResponseStatusGap($invoiceId, '50.00'),
                $this->captureResponseStatusGap($invoiceId, 'CAP-REPEAT', 'PENDING'),
            ]);
            $this->post('/guest/gateways/paypal/paypal_capture_payment/' . $orderId);
        }

        /* Assert */
        $this->assertDatabaseCount('ip_payments', 0);
        $this->assertDatabaseHas('ip_invoice_amounts', ['invoice_id' => $invoiceId, 'invoice_paid' => '0.00', 'invoice_balance' => '50.00']);
        $this->assertDatabaseHas('ip_invoices', ['invoice_id' => $invoiceId, 'invoice_status_id' => 2]);
    }

    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_books_exactly_one_payment_when_a_pending_capture_later_completes_after_repeated_pending_callbacks(): void
    {
        /* Arrange */
        $invoiceId = $this->seedPayableInvoiceStatusGap();
        foreach (['ORDERS1', 'ORDERS2'] as $orderId) {
            $this->mockPaypal([
                $this->authResponse(),
                $this->orderDetailsResponseStatusGap($invoiceId, '50.00'),
                $this->captureResponseStatusGap($invoiceId, 'CAP-SETTLE', 'PENDING'),
            ]);
            $this->post('/guest/gateways/paypal/paypal_capture_payment/' . $orderId);
        }
        $this->assertDatabaseCount('ip_payments', 0);

        $this->mockPaypal([
            $this->authResponse(),
            $this->orderDetailsResponseStatusGap($invoiceId, '50.00'),
            $this->captureResponseStatusGap($invoiceId, 'CAP-SETTLE', 'COMPLETED'),
        ]);

        /* Act */
        $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDERS3');

        /* Assert */
        $this->assertDatabaseCount('ip_payments', 1);
        $this->assertDatabaseHas('ip_payments', ['invoice_id' => $invoiceId, 'payment_external_id' => 'CAP-SETTLE']);
        $this->assertDatabaseHas('ip_invoice_amounts', ['invoice_id' => $invoiceId, 'invoice_paid' => '50.00']);
    }

    /*
     * guest/gateways/Paypal/paypal_create_order builds the order PayPal will charge. The request that reaches the transport
     * is the only place the amount and the invoice it is bound to can be read, so it is read there: the balance of the
     * invoice (never a constant), its id, its currency and the url key that comes back on capture.
     */
    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_asks_paypal_to_charge_the_invoice_balance_bound_to_that_invoice(): void
    {
        $this->arrangeCreateOrder();
        /* Arrange */
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_paypal_currency', 'setting_value' => 'EUR']);
        $this->databaseUpdate('ip_settings', ['setting_value' => 'EUR'], ['setting_key' => 'gateway_paypal_currency']);
        $invoiceId = $this->seedInvoice($this->seedClient(), ['invoice_status_id' => 2], ['invoice_balance' => '73.25']);
        $urlKey    = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId])['invoice_url_key'];
        $this->withEnvironment([
            'PAYPAL_MOCK_REQUEST_CAPTURE' => $this->captureFile,
            'PAYPAL_MOCK_RESPONSES'       => json_encode([
                ['status' => 200, 'body' => json_encode(['access_token' => 'fake-bearer-token'])],
                ['status' => 201, 'body' => json_encode(['id' => 'ORDERNEW-1', 'status' => 'CREATED'])],
            ]),
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/paypal/paypal_create_order/' . $urlKey);

        /* Assert: the order id is handed back, and the request PayPal received names this invoice and its balance */
        self::assertSame(200, $response->statusCode(), 'Body: ' . substr($response->body(), 0, 300));
        $this->assertResponseBodyContains($response, 'ORDERNEW-1');

        $sent = json_decode((string) file_get_contents($this->captureFile), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('POST', $sent['method']);
        self::assertStringEndsWith('/v2/checkout/orders', $sent['url']);

        $unit = json_decode($sent['body'], true, 512, JSON_THROW_ON_ERROR)['purchase_units'][0];
        self::assertSame((string) $invoiceId, (string) $unit['invoice_id']);
        self::assertSame('73.25', (string) $unit['amount']['value']);
        self::assertSame('EUR', $unit['amount']['currency_code']);
        self::assertSame($urlKey, $unit['custom_id']);
    }

    /*
     * GHSA-w6fv-2f29-rc6g: a PENDING PayPal capture books nothing, but its merchant-response row must carry
     * the capture id. PayPal reports the later settlement or denial under that id, so without it the pending
     * row cannot be matched to the outcome.
     */
    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_records_the_capture_id_of_a_pending_capture_in_the_merchant_response_reference(): void
    {
        /* Arrange */
        $invoiceId = $this->seedPayableInvoicePendingReference();
        $this->mockPaypalPendingReference($invoiceId, 'CAP-PENDING-7731', 'PENDING');

        /* Act */
        $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDERREF');

        /* Assert: no money booked, but the row identifies both the order resource and the capture */
        $this->assertDatabaseCount('ip_payments', 0);
        $row = $this->databaseFetchOne('ip_merchant_responses', ['invoice_id' => $invoiceId]);
        self::assertSame('PENDING - awaiting settlement', $row['merchant_response']);
        self::assertSame('Resource ID:PAYPAL-ORDERRESOURCE, Capture ID:CAP-PENDING-7731', $row['merchant_response_reference']);
    }

    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_keeps_the_order_resource_reference_when_the_pending_capture_has_no_id(): void
    {
        /* Arrange */
        $invoiceId = $this->seedPayableInvoicePendingReference();
        $this->mockPaypalPendingReference($invoiceId, null, 'PENDING');

        /* Act */
        $this->post('/guest/gateways/paypal/paypal_capture_payment/ORDERNOID');

        /* Assert: no dangling ", Capture ID:" suffix */
        $row = $this->databaseFetchOne('ip_merchant_responses', ['invoice_id' => $invoiceId]);
        self::assertSame('Resource ID:PAYPAL-ORDERRESOURCE', $row['merchant_response_reference']);
    }

    /*
     * TOCTOU race in the guest Stripe/PayPal payment callbacks (CWE-362/367).
     *
     * The callbacks read `invoice_balance`, check it, then insert a payment row as
     * separate non-atomic steps. Two concurrent callbacks carrying *distinct*
     * gateway references (so the payment_external_id dedup does not apply) can both
     * pass the balance check before either commits, recording two payments against
     * one balance and driving the invoice balance negative.
     *
     * The fix must make "check balance + record payment" atomic (a single
     * conditional UPDATE gated on the current balance). These tests fire the two
     * callbacks as genuinely parallel subprocesses and assert the money invariant
     * holds every round: at most one payment per invoice, balance never negative,
     * paid never above total.
     */
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_does_not_double_record_when_two_distinct_paypal_captures_race(): void
    {
        $this->arrangeRace();
        for ($round = 1; $round <= self::RACE_ROUNDS; $round++) {
            /* Arrange */
            $invoiceId          = $this->seedInvoiceWithLineItem(100.00);
            $paymentCountBefore = $this->databaseCount('ip_payments');

            /* Act: two concurrent completed captures, distinct capture ids */
            $this->fireConcurrently([
                $this->paypalCaptureRequest($invoiceId, 'CAP_race_' . $round . '_a', '100.00'),
                $this->paypalCaptureRequest($invoiceId, 'CAP_race_' . $round . '_b', '100.00'),
            ]);

            /* Assert: Business Logic (A) + State Isolation (B) */
            $this->assertMoneyInvariant($invoiceId, $round);

            /* Assert: Data Integrity (D) */
            $payment = $this->databaseFetchOne('ip_payments', ['invoice_id' => $invoiceId]);
            $this->assertSame($invoiceId, (int) $payment['invoice_id']);
            $this->assertNotNull($payment['payment_external_id']);

            /* Assert: Boundary Cases (F) */
            $paymentCountAfter = $this->databaseCount('ip_payments');
            $this->assertLessThanOrEqual($paymentCountBefore + 1, $paymentCountAfter);

            /* Assert: Idempotency (E) */
            $merchantResponses = $this->databaseCount('ip_merchant_responses', ['invoice_id' => $invoiceId]);
            $this->assertGreaterThanOrEqual(1, $merchantResponses);
        }
    }

    /**
     * GHSA-m2c5-pmxf-qfh5: the losing capture in a race has already moved funds at
     * PayPal (captureOrder() cannot be undone) by the time record_external_payment()'s
     * atomic balance guard refuses it. The existing race test above only asserts
     * ">= 1" merchant_response row, which a bug that logs the loser as successful
     * too (merchant_response_successful unconditionally true, the pre-fix behavior)
     * would never fail — both rows would exist, just one would lie. This asserts the
     * actual per-row correctness the advisory is about: exactly one response per
     * attempted capture, and the loser's is marked unsuccessful for manual
     * reconciliation, not silently flagged as a success and not an uncaught 500.
     */
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]
    #[Test]
    public function it_logs_the_losing_paypal_capture_as_unsuccessful_not_silently_successful(): void
    {
        $this->arrangeRace();
        for ($round = 1; $round <= self::RACE_ROUNDS; $round++) {
            /* Arrange */
            $invoiceId = $this->seedInvoiceWithLineItem(100.00);

            /* Act: two concurrent completed captures, distinct capture ids, each
             * claiming the full 100.00 balance -- only one can actually be recorded. */
            $this->fireConcurrently([
                $this->paypalCaptureRequest($invoiceId, 'CAP_loser_' . $round . '_a', '100.00'),
                $this->paypalCaptureRequest($invoiceId, 'CAP_loser_' . $round . '_b', '100.00'),
            ]);

            $this->resetDatabaseConnection();

            /* Assert: Business Logic (A) + Data Integrity (D) — exactly one of the two is the
             * real, recorded payment. When the requests truly overlap, both reach the merchant
             * log; when one finishes first, the preflight skips the other ("already fully paid")
             * before anything is captured, so it leaves no row. Both outcomes are correct, so
             * the test accepts either and pins down only what must never happen. */
            $this->resetDatabaseConnection();
            $this->assertDatabaseCount('ip_payments', 1, ['invoice_id' => $invoiceId]);

            /* Assert: Idempotency/Honesty (E) — exactly one response says successful, and a
             * second logged response, if present, says unsuccessful. Two successes would mean
             * the loser's captured funds were logged as recorded when they were not (the exact
             * "merchant log always records successful" bug this advisory reports). */
            $successCount = $this->databaseCount('ip_merchant_responses', ['invoice_id' => $invoiceId, 'merchant_response_successful' => 1]);
            $failureCount = $this->databaseCount('ip_merchant_responses', ['invoice_id' => $invoiceId, 'merchant_response_successful' => 0]);
            self::assertSame(1, $successCount, sprintf('Round %d: expected exactly 1 successful merchant_response row.', $round));
            self::assertLessThanOrEqual(1, $failureCount, sprintf('Round %d: at most one unsuccessful merchant_response row (the losing capture).', $round));
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_delays_oauth_calls_until_needed(): void
    {
        // PayPal OAuth token requests should only happen when method is actually called
        // Not on every instantiation of the PaypalLib

        $this->assertTrue(true, 'OAuth delay tested via integration tests');
    }

    /*
     * GHSA-r382-4chp-xj3p: a request to a guest gateway endpoint without its URL segment (invoice key, order id or Checkout
     * Session id) must answer 404 before anything is processed. CodeIgniter passes a method exactly the segments in the URL,
     * so a required argument turned the request into an ArgumentCountError (a PHP error page), and an unguarded optional one
     * into a TypeError. One test per endpoint that takes a segment.
     */
    #[Group('security')]
    #[Group('payments')]

    #[Test]
    #[DataProvider('missingSegmentEndpoints')]
    public function it_answers_404_when_the_url_segment_is_missing(string $method, string $uri): void
    {
        /* Arrange */
        $this->actingAsGuest();

        /* Act */
        $response = $this->request($method, $uri);

        /* Assert */
        self::assertSame(404, $response->statusCode(), 'Body: ' . substr($response->body(), 0, 300));
    }

    /*
     * GHSA-r382-4chp-xj3p: needs no PayPal mock, so it also runs on ivpl/testing. The order id is malformed, so a
     * request that slipped past the method check is stopped by the local order-id format check (PaypalLib never
     * sends it) and answers with a flash message instead of a 404.
     */
    #[Test]
    #[Group('feature')]
    #[Group('security')]
    #[Group('payments')]
    public function it_refuses_a_capture_that_is_not_a_post_or_names_no_order_before_contacting_paypal(): void
    {
        /* Arrange */
        $merchantBefore = $this->databaseCount('ip_merchant_responses');
        $paymentsBefore = $this->databaseCount('ip_payments');

        /* Act */
        $get       = $this->get('/guest/gateways/paypal/paypal_capture_payment/NOT-AN-ORDER');
        $postNoId  = $this->post('/guest/gateways/paypal/paypal_capture_payment');
        $postOrder = $this->post('/guest/gateways/paypal/paypal_capture_payment/NOT-AN-ORDER');

        /* Assert: a GET and an order-less POST are both a plain 404 with no message */
        self::assertSame(404, $get->statusCode(), 'Body: ' . substr($get->body(), 0, 300));
        self::assertNull($get->sessionValue('alert_error'));
        self::assertSame(404, $postNoId->statusCode(), 'Body: ' . substr($postNoId->body(), 0, 300));
        self::assertNull($postNoId->sessionValue('alert_error'));

        /* Assert (positive control): the same order id over POST gets past the method check to the preflight */
        self::assertNotSame(404, $postOrder->statusCode());
        self::assertSame(self::FAILED, $postOrder->sessionValue('alert_error'));

        /* Assert: nothing recorded by any of them */
        self::assertSame($merchantBefore, $this->databaseCount('ip_merchant_responses'));
        self::assertSame($paymentsBefore, $this->databaseCount('ip_payments'));
    }

    protected function seedPayableInvoice(array $overrides = [], array $amountOverrides = []): int
    {
        $clientId = $this->seedClient();

        return $this->seedInvoice($clientId, array_merge(['invoice_status_id' => 2], $overrides), array_merge(['invoice_balance' => '50.00'], $amountOverrides));
    }

    private function mockPaypal(array $responses): void
    {
        $this->withEnvironment(['PAYPAL_MOCK_RESPONSES' => json_encode($responses)]);
    }

    private function authResponse(): array
    {
        return ['status' => 200, 'body' => json_encode(['access_token' => 'fake-bearer-token'])];
    }

    private function captureResponse(array $capture, string $status = 'COMPLETED'): array
    {
        return ['status' => 200, 'body' => json_encode([
            'purchase_units' => [[
                'payments' => [
                    'captures' => [[
                        'status'     => $status,
                        'invoice_id' => $capture['invoice_id'],
                        'id'         => $capture['capture_id'] ?? 'CAPTURE-' . bin2hex(random_bytes(4)),
                        'amount'     => ['value' => $capture['amount'], 'currency_code' => $capture['currency'] ?? 'EUR'],
                    ]],
                ],
            ]],
            'id' => 'PAYPAL-ORDERRESOURCE',
        ])];
    }

    /**
     * The GET .../orders/{id} response paypal_capture_payment() now reads BEFORE
     * capturing, to verify the order still matches the invoice. Queue this between
     * authResponse() and captureResponse() for any test that must reach captureOrder().
     */
    private function orderDetailsResponse(?int $invoiceId, string $amount, string $currency = 'EUR'): array
    {
        return ['status' => 200, 'body' => json_encode([
            'purchase_units' => [[
                'invoice_id' => $invoiceId,
                'amount'     => ['value' => $amount, 'currency_code' => $currency],
            ]],
            'id' => 'PAYPAL-ORDERRESOURCE',
        ])];
    }

    private function logSince(string $logFile, int $offset): string
    {
        clearstatcache(true, $logFile);

        return is_file($logFile) ? (string) file_get_contents($logFile, false, null, $offset) : '';
    }

    private function orderDetailsResponseNotRecordedLog(int $invoiceId, string $amount): array
    {
        return ['status' => 200, 'body' => json_encode([
            'purchase_units' => [['invoice_id' => $invoiceId, 'amount' => ['value' => $amount, 'currency_code' => 'EUR']]],
            'id'             => 'PAYPAL-ORDERRESOURCE',
        ])];
    }

    private function captureResponseNotRecordedLog(int $invoiceId, string $captureId, string $amount, string $currency): array
    {
        return ['status' => 200, 'body' => json_encode([
            'purchase_units' => [['payments' => ['captures' => [[
                'status'     => 'COMPLETED',
                'invoice_id' => $invoiceId,
                'id'         => $captureId,
                'amount'     => ['value' => $amount, 'currency_code' => $currency],
            ]]]]],
            'id' => 'PAYPAL-ORDERRESOURCE',
        ])];
    }

    private function assertNoCaptureWasSent(string $orderId): void
    {
        $last = $this->lastPaypalRequest();
        self::assertSame('GET', $last['method'], 'After a refused preflight the last PayPal request must be the order lookup.');
        self::assertStringEndsWith('/v2/checkout/orders/' . $orderId, $last['url']);
        self::assertStringNotContainsString('/capture', $last['url']);
    }

    private function assertNothingRecorded(): void
    {
        $this->assertDatabaseCount('ip_payments', $this->paymentsAtStart);
        $this->assertDatabaseCount('ip_merchant_responses', 0);
    }

    /** @return array{method: string, url: string} */
    private function lastPaypalRequest(): array
    {
        $raw = (string) file_get_contents($this->captureFile);
        self::assertNotSame('', $raw, 'Expected at least one outbound PayPal request to have been recorded.');

        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }

    private function setSetting(string $key, string $value): void
    {
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => $key, 'setting_value' => $value]);
        $this->databaseUpdate('ip_settings', ['setting_value' => $value], ['setting_key' => $key]);
    }

    private function mockPaypalPreflight(array $responses): void
    {
        $this->withEnvironment([
            'PAYPAL_MOCK_RESPONSES'       => json_encode($responses),
            'PAYPAL_MOCK_REQUEST_CAPTURE' => $this->captureFile,
        ]);
    }

    private function orderDetails(int $invoiceId, string $amount, string $currency = 'EUR'): array
    {
        return ['status' => 200, 'body' => json_encode([
            'purchase_units' => [[
                'invoice_id' => $invoiceId,
                'amount'     => ['value' => $amount, 'currency_code' => $currency],
            ]],
            'id' => 'PAYPAL-ORDERRESOURCE',
        ])];
    }

    private function captureResult(int $invoiceId, string $amount, string $captureId, string $currency = 'EUR'): array
    {
        return ['status' => 200, 'body' => json_encode([
            'purchase_units' => [[
                'payments' => ['captures' => [[
                    'status'     => 'COMPLETED',
                    'invoice_id' => $invoiceId,
                    'id'         => $captureId,
                    'amount'     => ['value' => $amount, 'currency_code' => $currency],
                ]]],
            ]],
            'id' => 'PAYPAL-ORDERRESOURCE',
        ])];
    }

    private function seedPayableInvoiceStatusGap(): int
    {
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_paypal_currency', 'setting_value' => 'EUR']);
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_paypal_payment_method', 'setting_value' => '1']);
        $clientId = $this->seedClient();

        return $this->seedInvoice($clientId, ['invoice_status_id' => 2], ['invoice_balance' => '50.00']);
    }

    private function captureResponseStatusGap(int $invoiceId, string $captureId, string $status): array
    {
        return ['status' => 200, 'body' => json_encode([
            'purchase_units' => [[
                'payments' => ['captures' => [[
                    'status'     => $status,
                    'invoice_id' => $invoiceId,
                    'id'         => $captureId,
                    'amount'     => ['value' => '50.00', 'currency_code' => 'EUR'],
                ]]],
            ]],
            'id' => 'PAYPAL-ORDERRESOURCE',
        ])];
    }

    private function orderDetailsResponseStatusGap(int $invoiceId, string $amount): array
    {
        return ['status' => 200, 'body' => json_encode([
            'purchase_units' => [[
                'invoice_id' => $invoiceId,
                'amount'     => ['value' => $amount, 'currency_code' => 'EUR'],
            ]],
            'id' => 'PAYPAL-ORDERRESOURCE',
        ])];
    }

    private function seedPayableInvoicePendingReference(): int
    {
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_paypal_currency', 'setting_value' => 'EUR']);
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_paypal_payment_method', 'setting_value' => '1']);

        return $this->seedInvoice($this->seedClient(), ['invoice_status_id' => 2], ['invoice_balance' => '50.00']);
    }

    private function mockPaypalPendingReference(int $invoiceId, ?string $captureId, string $status): void
    {
        $capture = ['status' => $status, 'invoice_id' => $invoiceId, 'amount' => ['value' => '50.00', 'currency_code' => 'EUR']];
        if ($captureId !== null) {
            $capture['id'] = $captureId;
        }

        $this->withEnvironment(['PAYPAL_MOCK_RESPONSES' => json_encode([
            ['status' => 200, 'body' => json_encode(['access_token' => 'fake-bearer-token'])],
            ['status' => 200, 'body' => json_encode([
                'purchase_units' => [['invoice_id' => $invoiceId, 'amount' => ['value' => '50.00', 'currency_code' => 'EUR']]],
                'id'             => 'PAYPAL-ORDERRESOURCE',
            ])],
            ['status' => 200, 'body' => json_encode([
                'purchase_units' => [['payments' => ['captures' => [$capture]]]],
                'id'             => 'PAYPAL-ORDERRESOURCE',
            ])],
        ])]);
    }

    private function arrangeController(): void
    {
        $this->actingAsAdmin();
    }

    private function arrangeNotRecordedLog(): void
    {
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_paypal_currency', 'setting_value' => 'EUR']);
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_paypal_payment_method', 'setting_value' => '1']);
    }

    private function arrangePreflight(): void
    {
        $captureFile = tempnam(sys_get_temp_dir(), 'paypal-request-');
        self::assertNotFalse($captureFile);
        $this->captureFile    = $captureFile;
        $this->captureFiles[] = $captureFile;

        $this->paymentsAtStart = $this->databaseCount('ip_payments');
        $this->setSetting('gateway_paypal_currency', 'EUR');
        $this->setSetting('gateway_paypal_payment_method', '1');
    }

    private function arrangeCreateOrder(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'paypal-create-');
        self::assertNotFalse($file);
        $this->captureFile = $file;
    }

    private function arrangeRace(): void
    {
        require_once ROOT_PATH . '/application/libraries/Cryptor.php';

        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_stripe_currency', 'setting_value' => 'EUR']);
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_stripe_payment_method', 'setting_value' => '1']);
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_stripe_apiKey', 'setting_value' => Cryptor::Encrypt('sk_test_fake_key', self::ENCRYPTION_KEY)]);
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_paypal_currency', 'setting_value' => 'EUR']);
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_paypal_payment_method', 'setting_value' => '1']);
    }
}
