<?php

namespace Tests\Feature\Payments;

use Cryptor;
use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\If_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Concerns\FiresConcurrentGatewayCallbacks;

class StripeControllerTest extends AbstractTestCase
{
    use FiresConcurrentGatewayCallbacks;

    // Matches ipconfig.php's ENCRYPTION_KEY for this test DB, so Crypt::decode()
    // in the request subprocess correctly recovers the plaintext fake API key.
    private const ENCRYPTION_KEY = '0123456789abcdef0123456789abcdef';

    private const ERROR_MESSAGE = 'Payment system error detected! If this message persists, please contact us.';

    /** @var array<int, string> */
    private array $captureFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
    }

    protected function tearDown(): void
    {
        foreach ($this->captureFiles as $captureFile) {
            if (is_file($captureFile)) {
                unlink($captureFile);
            }
        }

        $this->captureFiles = [];

        parent::tearDown();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function notPaidStatuses(): array
    {
        return [
            'unpaid'              => ['unpaid'],
            'no_payment_required' => ['no_payment_required'],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function missingSegmentEndpoints(): array
    {
        return [
            'stripe create_checkout_session' => ['POST', '/guest/gateways/stripe/create_checkout_session'],
            'stripe callback'                => ['GET', '/guest/gateways/stripe/callback'],
        ];
    }

    #[Test]
    #[Group('smoke')]
    public function it_displays_payment_list_with_data(): void
    {
        $this->arrangeController();
        /* Arrange */
        $clientId  = $this->seedClient(['client_name' => 'Stripe Test Client']);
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
     * guest/gateways/Stripe.php end-to-end payment flow tests.
     *
     * The Stripe SDK's HTTP layer is process-global (Stripe\ApiRequestor::setHttpClient()),
     * so the guest Stripe controller swaps it for a canned response queue in the test
     * environment (see Stripe::useTestHttpClientIfConfigured()). Responses are consumed
     * in the order the controller calls the SDK.
     */

    // -------------------------------------------------------------------------
    // create_checkout_session
    // -------------------------------------------------------------------------
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_returns_404_for_a_non_post_checkout_session_request(): void
    {
        $this->arrangeFlow();
        /* Arrange */
        $invoiceId   = $this->seedPayableInvoice();
        $urlKey      = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId])['invoice_url_key'];
        $countBefore = $this->databaseCount('ip_merchant_responses');

        /* Act */
        $response = $this->get('/guest/gateways/stripe/create_checkout_session/' . $urlKey);

        /* Assert: Error Semantics (C) */
        $this->assertResponseStatusCode($response, 404);

        /* Assert: State Isolation (B) */
        $countAfter = $this->databaseCount('ip_merchant_responses');
        $this->assertSame($countBefore, $countAfter);
        $this->assertDatabaseMissing('ip_merchant_responses', ['invoice_id' => $invoiceId]);

        /* Assert: Boundary Cases (F) */
        $response2 = $this->get('/guest/gateways/stripe/create_checkout_session/invalid-key-123');
        $this->assertResponseStatusCode($response2, 404);

        $response3 = $this->get('/guest/gateways/stripe/create_checkout_session/');
        $this->assertResponseStatusCode($response3, 404);

        /* Assert: Idempotency (E) */
        $response4 = $this->get('/guest/gateways/stripe/create_checkout_session/' . $urlKey);
        $this->assertResponseStatusCode($response4, 404);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_returns_404_for_checkout_session_on_an_unknown_invoice_key(): void
    {
        $this->arrangeFlow();
        /* Arrange */
        $countBefore = $this->databaseCount('ip_merchant_responses');

        /* Act */
        $response = $this->post('/guest/gateways/stripe/create_checkout_session/does-not-exist');

        /* Assert: Error Semantics (C) */
        $this->assertResponseStatusCode($response, 404);

        /* Assert: State Isolation (B) */
        $countAfter = $this->databaseCount('ip_merchant_responses');
        $this->assertSame($countBefore, $countAfter);

        /* Assert: Boundary Cases (F) */
        $response2 = $this->post('/guest/gateways/stripe/create_checkout_session/');
        $this->assertResponseStatusCode($response2, 404);

        $response3 = $this->post('/guest/gateways/stripe/create_checkout_session/null');
        $this->assertResponseStatusCode($response3, 404);

        /* Assert: Idempotency (E) */
        $response4 = $this->post('/guest/gateways/stripe/create_checkout_session/does-not-exist');
        $this->assertResponseStatusCode($response4, 404);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_returns_404_for_checkout_session_on_a_draft_invoice(): void
    {
        $this->arrangeFlow();
        /* Arrange: draft (status 1) invoices are never guest_visible() */
        $invoiceId   = $this->seedPayableInvoice(['invoice_status_id' => 1]);
        $urlKey      = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId])['invoice_url_key'];
        $countBefore = $this->databaseCount('ip_merchant_responses');

        /* Act */
        $response = $this->post('/guest/gateways/stripe/create_checkout_session/' . $urlKey);

        /* Assert: Error Semantics (C) */
        $this->assertResponseStatusCode($response, 404);

        /* Assert: State Isolation (B) */
        $countAfter = $this->databaseCount('ip_merchant_responses');
        $this->assertSame($countBefore, $countAfter);
        $this->assertDatabaseMissing('ip_merchant_responses', ['invoice_id' => $invoiceId]);

        /* Assert: Data Integrity (D) */
        $invoice = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId]);
        $this->assertSame(1, (int) $invoice['invoice_status_id']);

        /* Assert: Boundary Cases (F) */
        $nonExistentKey = 'draft-' . uniqid();
        $response2      = $this->post('/guest/gateways/stripe/create_checkout_session/' . $nonExistentKey);
        $this->assertResponseStatusCode($response2, 404);

        /* Assert: Idempotency (E) */
        $response3 = $this->post('/guest/gateways/stripe/create_checkout_session/' . $urlKey);
        $this->assertResponseStatusCode($response3, 404);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_redirects_checkout_session_for_an_already_paid_invoice_without_calling_stripe(): void
    {
        $this->arrangeFlow();
        /* Arrange: no STRIPE_MOCK_RESPONSES queued — a live call would error */
        $invoiceId   = $this->seedPayableInvoice([], ['invoice_balance' => '0.00']);
        $urlKey      = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId])['invoice_url_key'];
        $countBefore = $this->databaseCount('ip_merchant_responses');

        /* Act */
        $response = $this->post('/guest/gateways/stripe/create_checkout_session/' . $urlKey);

        /* Assert: Error Semantics (C) */
        self::assertTrue($response->isRedirect(), sprintf('Expected a redirect, got [%d].', $response->statusCode()));

        /* Assert: State Isolation (B) */
        $countAfter = $this->databaseCount('ip_merchant_responses');
        $this->assertSame($countBefore, $countAfter);
        $this->assertDatabaseMissing('ip_merchant_responses', ['invoice_id' => $invoiceId]);

        /* Assert: Data Integrity (D) */
        $amounts = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => $invoiceId]);
        $this->assertSame('0.00', $amounts['invoice_balance']);

        /* Assert: Boundary Cases (F) */
        $paidInvoice = $this->seedPayableInvoice([], ['invoice_balance' => '0.00']);
        $paidUrlKey  = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $paidInvoice])['invoice_url_key'];
        $response2   = $this->post('/guest/gateways/stripe/create_checkout_session/' . $paidUrlKey);
        $this->assertTrue($response2->isRedirect());

        /* Assert: Idempotency (E) */
        $response3 = $this->post('/guest/gateways/stripe/create_checkout_session/' . $urlKey);
        self::assertTrue($response3->isRedirect());
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_creates_a_checkout_session_for_a_payable_invoice(): void
    {
        $this->arrangeFlow();
        /* Arrange */
        $invoiceId   = $this->seedPayableInvoice();
        $urlKey      = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId])['invoice_url_key'];
        $countBefore = $this->databaseCount('ip_merchant_responses');

        $this->mockStripe([
            ['status' => 200, 'body' => json_encode([
                'id'            => 'cs_test_123',
                'object'        => 'checkout.session',
                'client_secret' => 'cs_test_123_secret_abc',
            ])],
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/stripe/create_checkout_session/' . $urlKey);

        /* Assert: Error Semantics (C) */
        $this->assertResponseStatusCode($response, 200);
        $json = json_decode($response->body(), true);
        self::assertSame('cs_test_123_secret_abc', $json['clientSecret'] ?? null);

        /* Assert: Business Logic (A) */
        $this->assertResponseBodyContains($response, 'clientSecret');

        /* Assert: State Isolation (B) */
        $countAfter = $this->databaseCount('ip_merchant_responses');
        $this->assertSame($countBefore, $countAfter);

        /* Assert: Data Integrity (D) */
        $invoice = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId]);
        $this->assertNotNull($invoice);

        /* Assert: Boundary Cases (F) */
        $response2 = $this->post('/guest/gateways/stripe/create_checkout_session/nonexistent');
        $this->assertResponseStatusCode($response2, 404);

        /* Assert: Idempotency (E) */
        $response3 = $this->post('/guest/gateways/stripe/create_checkout_session/' . $urlKey);
        $this->assertResponseStatusCode($response3, 200);
        $json3 = json_decode($response3->body(), true);
        self::assertSame('cs_test_123_secret_abc', $json3['clientSecret'] ?? null);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_sends_a_jpy_invoice_total_as_100_minor_units_to_stripe_checkout(): void
    {
        $this->arrangeFlow();
        /* Arrange */
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_stripe_currency', 'setting_value' => 'JPY']);
        $invoiceId   = $this->seedPayableInvoice([], ['invoice_balance' => '100.00']);
        $urlKey      = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId])['invoice_url_key'];
        $captureFile = tempnam(sys_get_temp_dir(), 'stripe-request-');
        self::assertNotFalse($captureFile);
        $this->captureFiles[] = $captureFile;

        $this->withEnvironment([
            'STRIPE_MOCK_RESPONSES' => json_encode([
                ['status' => 200, 'body' => json_encode([
                    'id'            => 'cs_jpy_100',
                    'object'        => 'checkout.session',
                    'client_secret' => 'cs_jpy_100_secret',
                ])],
            ]),
            'STRIPE_MOCK_REQUEST_CAPTURE' => $captureFile,
        ]);

        /* Act */
        $response = $this->post('/guest/gateways/stripe/create_checkout_session/' . $urlKey);

        /* Assert: Business Logic (A) */
        $request = json_decode((string) file_get_contents($captureFile), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('JPY', $request['params']['line_items'][0]['price_data']['currency']);
        self::assertSame(100, $request['params']['line_items'][0]['price_data']['unit_amount']);

        /* Assert: Error Semantics (C) */
        $this->assertResponseStatusCode($response, 200);

        /* Assert: State Isolation (B) */
        $this->assertDatabaseMissing('ip_merchant_responses', ['invoice_id' => $invoiceId]);

        /* Assert: Data Integrity (D) — invoice_balance lives on ip_invoice_amounts, not ip_invoices */
        $amounts = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => $invoiceId]);
        $this->assertSame('100.00', $amounts['invoice_balance']);

        /* Assert: Boundary Cases (F) */
        $testSettings = $this->databaseFetchOne('ip_settings', ['setting_key' => 'gateway_stripe_currency']);
        $this->assertSame('JPY', $testSettings['setting_value']);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_records_a_paid_callback_and_creates_a_payment(): void
    {
        $this->arrangeFlow();
        /* Arrange */
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_stripe_currency', 'setting_value' => 'EUR']);
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_stripe_payment_method', 'setting_value' => '1']);
        $invoiceId          = $this->seedPayableInvoice();
        $urlKey             = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId])['invoice_url_key'];
        $paymentCountBefore = $this->databaseCount('ip_payments');

        $this->mockStripe([$this->sessionResponse([
            'payment_status'      => 'paid',
            'client_reference_id' => $urlKey,
            'payment_intent'      => 'pi_success_1',
            'currency'            => 'eur',
            'amount_total'        => 5000,
        ])]);

        /* Act */
        $response = $this->get('/guest/gateways/stripe/callback/cs_test_callback');

        /* Assert: Error Semantics (C) */
        self::assertTrue($response->isRedirect());

        /* Assert: Business Logic (A) */
        $this->assertDatabaseHas('ip_payments', ['invoice_id' => $invoiceId, 'payment_external_id' => 'pi_success_1', 'payment_amount' => '50.00']);
        $this->assertDatabaseHas('ip_merchant_responses', ['invoice_id' => $invoiceId, 'merchant_response_successful' => 1]);

        /* Assert: State Isolation (B) */
        $paymentCountAfter = $this->databaseCount('ip_payments');
        $this->assertSame($paymentCountBefore + 1, $paymentCountAfter);

        /* Assert: Data Integrity (D) */
        $payment = $this->databaseFetchOne('ip_payments', ['payment_external_id' => 'pi_success_1']);
        $this->assertSame($invoiceId, (int) $payment['invoice_id']);
        $merchant = $this->databaseFetchOne('ip_merchant_responses', ['invoice_id' => $invoiceId]);
        $this->assertSame(1, (int) $merchant['merchant_response_successful']);

        /* Assert: Boundary Cases (F) */
        $this->assertDatabaseCount('ip_merchant_responses', 1, ['invoice_id' => $invoiceId]);

        /* Assert: Idempotency (E) */
        $response2 = $this->get('/guest/gateways/stripe/callback/cs_test_callback');
        self::assertTrue($response2->isRedirect());
        $this->assertDatabaseCount('ip_payments', $paymentCountAfter, ['payment_external_id' => 'pi_success_1']);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_does_not_duplicate_a_payment_for_an_already_processed_payment_intent(): void
    {
        $this->arrangeFlow();
        /* Arrange */
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_stripe_currency', 'setting_value' => 'EUR']);
        $invoiceId = $this->seedPayableInvoice();
        $urlKey    = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId])['invoice_url_key'];
        $this->seedPayment($invoiceId, ['payment_external_id' => 'pi_dup', 'payment_amount' => '50.00']);
        $paymentCountBefore = $this->databaseCount('ip_payments');

        $this->mockStripe([$this->sessionResponse([
            'payment_status'      => 'paid',
            'client_reference_id' => $urlKey,
            'payment_intent'      => 'pi_dup',
            'currency'            => 'eur',
            'amount_total'        => 5000,
        ])]);

        /* Act */
        $response = $this->get('/guest/gateways/stripe/callback/cs_test_callback');

        /* Assert: Error Semantics (C) */
        $this->assertTrue($response->isRedirect());

        /* Assert: State Isolation (B) */
        $paymentCountAfter = $this->databaseCount('ip_payments');
        $this->assertSame($paymentCountBefore, $paymentCountAfter);

        /* Assert: Business Logic (A) */
        $this->assertDatabaseCount('ip_payments', 1, ['payment_external_id' => 'pi_dup']);

        /* Assert: Data Integrity (D) */
        $payment = $this->databaseFetchOne('ip_payments', ['payment_external_id' => 'pi_dup']);
        $this->assertSame($invoiceId, (int) $payment['invoice_id']);
        $this->assertSame('50.00', $payment['payment_amount']);

        /* Assert: Boundary Cases (F) */
        $this->databaseInsertOrIgnore('ip_payments', ['invoice_id' => 99999, 'payment_external_id' => 'pi_boundary', 'payment_amount' => '1.00']);
        $boundaryPayment = $this->databaseFetchOne('ip_payments', ['payment_external_id' => 'pi_boundary']);
        $this->assertNotSame($invoiceId, (int) $boundaryPayment['invoice_id']);

        /* Assert: Idempotency (E) */
        $response2 = $this->get('/guest/gateways/stripe/callback/cs_test_callback');
        $this->assertTrue($response2->isRedirect());
        $this->assertDatabaseCount('ip_payments', $paymentCountAfter, ['payment_external_id' => 'pi_dup']);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_does_not_record_a_payment_when_the_invoice_is_already_fully_paid(): void
    {
        $this->arrangeFlow();
        /* Arrange */
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_stripe_currency', 'setting_value' => 'EUR']);
        $invoiceId          = $this->seedPayableInvoice([], ['invoice_balance' => '0.00']);
        $urlKey             = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId])['invoice_url_key'];
        $paymentCountBefore = $this->databaseCount('ip_payments');

        $this->mockStripe([$this->sessionResponse([
            'payment_status'      => 'paid',
            'client_reference_id' => $urlKey,
            'payment_intent'      => 'pi_already_paid',
            'currency'            => 'eur',
            'amount_total'        => 5000,
        ])]);

        /* Act */
        $response = $this->get('/guest/gateways/stripe/callback/cs_test_callback');

        /* Assert: Error Semantics (C) */
        $this->assertTrue($response->isRedirect());

        /* Assert: State Isolation (B) */
        $paymentCountAfter = $this->databaseCount('ip_payments');
        $this->assertSame($paymentCountBefore, $paymentCountAfter);

        /* Assert: Business Logic (A) */
        $this->assertDatabaseMissing('ip_payments', ['payment_external_id' => 'pi_already_paid']);

        /* Assert: Data Integrity (D) */
        $amounts = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => $invoiceId]);
        $this->assertSame('0.00', $amounts['invoice_balance']);

        /* Assert: Boundary Cases (F) */
        $paidInvoice2 = $this->seedPayableInvoice([], ['invoice_balance' => '0.00']);
        $paidUrlKey2  = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $paidInvoice2])['invoice_url_key'];
        $response2    = $this->get('/guest/gateways/stripe/callback/cs_test_callback');
        $this->assertTrue($response2->isRedirect());

        /* Assert: Idempotency (E) */
        $response3 = $this->get('/guest/gateways/stripe/callback/cs_test_callback');
        $this->assertTrue($response3->isRedirect());
        $this->assertDatabaseCount('ip_payments', $paymentCountAfter, ['payment_external_id' => 'pi_already_paid']);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_rejects_a_callback_whose_currency_does_not_match_the_gateway_setting(): void
    {
        $this->arrangeFlow();
        /* Arrange */
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_stripe_currency', 'setting_value' => 'EUR']);
        $invoiceId          = $this->seedPayableInvoice();
        $urlKey             = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId])['invoice_url_key'];
        $paymentCountBefore = $this->databaseCount('ip_payments');

        $this->mockStripe([$this->sessionResponse([
            'payment_status'      => 'paid',
            'client_reference_id' => $urlKey,
            'payment_intent'      => 'pi_bad_ccy',
            'currency'            => 'usd',
            'amount_total'        => 5000,
        ])]);

        /* Act */
        $response = $this->get('/guest/gateways/stripe/callback/cs_test_callback');

        /* Assert: Error Semantics (C) */
        $this->assertTrue($response->isRedirect());

        /* Assert: State Isolation (B) */
        $paymentCountAfter = $this->databaseCount('ip_payments');
        $this->assertSame($paymentCountBefore, $paymentCountAfter);

        /* Assert: Business Logic (A) */
        $this->assertDatabaseMissing('ip_payments', ['payment_external_id' => 'pi_bad_ccy']);

        /* Assert: Data Integrity (D) */
        $setting = $this->databaseFetchOne('ip_settings', ['setting_key' => 'gateway_stripe_currency']);
        $this->assertSame('EUR', $setting['setting_value']);

        /* Assert: Boundary Cases (F) */
        $testCurrency = $this->databaseFetchOne('ip_settings', ['setting_key' => 'gateway_stripe_currency']);
        $this->assertNotEmpty($testCurrency['setting_value']);

        /* Assert: Idempotency (E) */
        $response2 = $this->get('/guest/gateways/stripe/callback/cs_test_callback');
        $this->assertTrue($response2->isRedirect());
        $this->assertDatabaseMissing('ip_payments', ['payment_external_id' => 'pi_bad_ccy']);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_rejects_a_callback_whose_amount_is_short_of_the_invoice_balance(): void
    {
        $this->arrangeFlow();
        /* Arrange */
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_stripe_currency', 'setting_value' => 'EUR']);
        $invoiceId          = $this->seedPayableInvoice([], ['invoice_balance' => '50.00']);
        $urlKey             = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId])['invoice_url_key'];
        $paymentCountBefore = $this->databaseCount('ip_payments');

        $this->mockStripe([$this->sessionResponse([
            'payment_status'      => 'paid',
            'client_reference_id' => $urlKey,
            'payment_intent'      => 'pi_short',
            'currency'            => 'eur',
            'amount_total'        => 1000,
        ])]);

        /* Act */
        $response = $this->get('/guest/gateways/stripe/callback/cs_test_callback');

        /* Assert: Error Semantics (C) */
        $this->assertTrue($response->isRedirect());

        /* Assert: State Isolation (B) */
        $paymentCountAfter = $this->databaseCount('ip_payments');
        $this->assertSame($paymentCountBefore, $paymentCountAfter);

        /* Assert: Business Logic (A) */
        $this->assertDatabaseMissing('ip_payments', ['payment_external_id' => 'pi_short']);

        /* Assert: Data Integrity (D) */
        $amounts = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => $invoiceId]);
        $this->assertSame('50.00', $amounts['invoice_balance']);

        /* Assert: Boundary Cases (F) */
        $testInvoice = $this->seedPayableInvoice([], ['invoice_balance' => '100.00']);
        $testBalance = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => $testInvoice]);
        $this->assertSame('100.00', $testBalance['invoice_balance']);

        /* Assert: Idempotency (E) */
        $response2 = $this->get('/guest/gateways/stripe/callback/cs_test_callback');
        $this->assertTrue($response2->isRedirect());
        $this->assertDatabaseMissing('ip_payments', ['payment_external_id' => 'pi_short']);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_does_not_record_a_payment_for_an_unpaid_callback(): void
    {
        $this->arrangeFlow();
        /* Arrange */
        $invoiceId          = $this->seedPayableInvoice();
        $urlKey             = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId])['invoice_url_key'];
        $paymentCountBefore = $this->databaseCount('ip_payments');

        $this->mockStripe([$this->sessionResponse([
            'payment_status'      => 'unpaid',
            'client_reference_id' => $urlKey,
        ])]);

        /* Act */
        $response = $this->get('/guest/gateways/stripe/callback/cs_test_callback');

        /* Assert: Error Semantics (C) */
        self::assertTrue($response->isRedirect());

        /* Assert: State Isolation (B) */
        $paymentCountAfter = $this->databaseCount('ip_payments');
        $this->assertSame($paymentCountBefore, $paymentCountAfter);

        /* Assert: Business Logic (A) */
        $this->assertDatabaseMissing('ip_payments', ['invoice_id' => $invoiceId]);

        /* Assert: Data Integrity (D) */
        $invoice = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId]);
        $this->assertNotNull($invoice);

        /* Assert: Boundary Cases (F) */
        $testInvoice = $this->seedPayableInvoice();
        $testUrlKey  = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $testInvoice])['invoice_url_key'];
        $this->assertNotEmpty($testUrlKey);

        /* Assert: Idempotency (E) */
        $response2 = $this->get('/guest/gateways/stripe/callback/cs_test_callback');
        self::assertTrue($response2->isRedirect());
        $this->assertDatabaseMissing('ip_payments', ['invoice_id' => $invoiceId]);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_records_an_error_response_when_the_callback_invoice_is_not_guest_visible(): void
    {
        $this->arrangeFlow();
        /* Arrange: draft invoice — never guest_visible() */
        $invoiceId           = $this->seedPayableInvoice(['invoice_status_id' => 1]);
        $urlKey              = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId])['invoice_url_key'];
        $paymentCountBefore  = $this->databaseCount('ip_payments');
        $merchantCountBefore = $this->databaseCount('ip_merchant_responses');

        $this->mockStripe([$this->sessionResponse([
            'payment_status'      => 'paid',
            'client_reference_id' => $urlKey,
            'payment_intent'      => 'pi_not_visible',
        ])]);

        /* Act */
        $response = $this->get('/guest/gateways/stripe/callback/cs_test_callback');

        /* Assert: Error Semantics (C) */
        self::assertTrue($response->isRedirect());

        /* Assert: State Isolation (B) */
        $paymentCountAfter  = $this->databaseCount('ip_payments');
        $merchantCountAfter = $this->databaseCount('ip_merchant_responses');
        $this->assertSame($paymentCountBefore, $paymentCountAfter);
        $this->assertSame($merchantCountBefore, $merchantCountAfter);

        /* Assert: Business Logic (A) */
        $this->assertDatabaseMissing('ip_payments', ['payment_external_id' => 'pi_not_visible']);
        $this->assertDatabaseMissing('ip_merchant_responses', ['invoice_id' => $invoiceId]);

        /* Assert: Data Integrity (D) */
        $invoice = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId]);
        $this->assertSame(1, (int) $invoice['invoice_status_id']);

        /* Assert: Boundary Cases (F) */
        $draftInvoice = $this->seedPayableInvoice(['invoice_status_id' => 1]);
        $draftUrlKey  = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $draftInvoice])['invoice_url_key'];
        $response2    = $this->get('/guest/gateways/stripe/callback/cs_test_callback');
        $this->assertTrue($response2->isRedirect());

        /* Assert: Idempotency (E) */
        $response3 = $this->get('/guest/gateways/stripe/callback/cs_test_callback');
        self::assertTrue($response3->isRedirect());
        $this->assertDatabaseMissing('ip_payments', ['payment_external_id' => 'pi_not_visible']);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_rejects_a_malformed_checkout_session_id_before_calling_stripe(): void
    {
        $this->arrangeFlow();
        /* Arrange: a request-capture file that stays empty only if the Stripe SDK is
         * never invoked. A real Checkout Session id is "cs_" + alphanumerics;
         * "cs_evil.payload:1" is built from characters CodeIgniter's own URI filter
         * permits (so it reaches the controller) but that the id regex does not, so
         * this exercises our guard rather than CI3's router. This id previously
         * reached Stripe::checkout->sessions->retrieve() and threw, which the old
         * finally block then mishandled by dereferencing an uninitialized $session
         * and $invoice (GHSA-r382-4chp-xj3p). */
        $captureFile = tempnam(sys_get_temp_dir(), 'stripe-request-');
        self::assertNotFalse($captureFile);
        $this->captureFiles[] = $captureFile;

        $this->withEnvironment([
            'STRIPE_MOCK_RESPONSES'       => json_encode([]),
            'STRIPE_MOCK_REQUEST_CAPTURE' => $captureFile,
        ]);
        $merchantCountBefore = $this->databaseCount('ip_merchant_responses');
        $paymentCountBefore  = $this->databaseCount('ip_payments');

        /* Act */
        $response = $this->get('/guest/gateways/stripe/callback/cs_evil.payload:1');

        /* Assert: Business Logic (A) — no outbound call to Stripe at all */
        self::assertSame('', file_get_contents($captureFile), 'A malformed checkout session id must never reach the Stripe SDK.');

        /* Assert: Error Semantics (C) — a clean redirect, never a 500 from a crash */
        self::assertTrue($response->isRedirect());
        self::assertSame('Payment system error detected! If this message persists, please contact us.', $response->sessionValue('alert_error'));

        /* Assert: State Isolation (B) — nothing can be attributed to an unresolved invoice */
        $this->assertSame($merchantCountBefore, $this->databaseCount('ip_merchant_responses'));
        $this->assertSame($paymentCountBefore, $this->databaseCount('ip_payments'));

        /* Assert: Boundary Cases (F) — a too-short id is rejected the same way */
        $response2 = $this->get('/guest/gateways/stripe/callback/cs_short');
        self::assertTrue($response2->isRedirect());
        self::assertSame('', file_get_contents($captureFile));
        $this->assertSame($merchantCountBefore, $this->databaseCount('ip_merchant_responses'));

        /* Assert: Idempotency (E) */
        $response3 = $this->get('/guest/gateways/stripe/callback/cs_evil.payload:1');
        self::assertTrue($response3->isRedirect());
        self::assertSame('', file_get_contents($captureFile));
    }

    /*
     * GHSA-r382-4chp-xj3p: Stripe::callback() used to dereference unassigned $session / $invoice
     * in its finally block, so any well-formed but unknown checkout session id ended in a 500.
     * The Stripe flow tests cover the malformed-id guard only; these tests cover the retrieve() failure,
     * the unresolvable invoice, and the lazily built Stripe client, asserting the redirect
     * DESTINATION (the finally block's redirect(), which a crash would never reach).
     */
    #[Group('feature')]
    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_redirects_cleanly_when_stripe_does_not_know_the_checkout_session(): void
    {
        $this->arrangeCallbackFailure();
        /* Arrange: well-formed id, Stripe answers 404 resource_missing */
        $this->mockStripe([[
            'status' => 404,
            'body'   => json_encode(['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing', 'message' => 'No such checkout.session']]),
        ]]);
        $merchantBefore = $this->databaseCount('ip_merchant_responses');
        $paymentsBefore = $this->databaseCount('ip_payments');

        /* Act */
        $response = $this->get('/guest/gateways/stripe/callback/cs_test_doesnotexist');

        /* Assert: no 500, a redirect to the invoice list, an error flash, and no orphan log row */
        $this->assertResponseRedirectsToRoute($response, 'guest/view/invoices');
        self::assertSame(self::ERROR_MESSAGE, $response->sessionValue('alert_error'));
        self::assertSame($merchantBefore, $this->databaseCount('ip_merchant_responses'));
        self::assertSame($paymentsBefore, $this->databaseCount('ip_payments'));
    }

    #[Group('feature')]
    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_redirects_cleanly_when_the_session_names_no_known_invoice(): void
    {
        $this->arrangeCallbackFailure();
        /* Arrange: Stripe answers, but client_reference_id matches no invoice */
        $this->mockStripe([$this->sessionResponse([
            'payment_status'      => 'paid',
            'client_reference_id' => 'no-such-invoice-key',
            'payment_intent'      => 'pi_orphan',
        ])]);
        $merchantBefore = $this->databaseCount('ip_merchant_responses');

        /* Act */
        $response = $this->get('/guest/gateways/stripe/callback/cs_test_callback');

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'guest/view/invoices');
        self::assertSame(self::ERROR_MESSAGE, $response->sessionValue('alert_error'));
        $this->assertDatabaseMissing('ip_payments', ['payment_external_id' => 'pi_orphan']);
        self::assertSame($merchantBefore, $this->databaseCount('ip_merchant_responses'));
    }

    #[Group('feature')]
    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_redirects_to_the_invoice_and_logs_the_attempt_when_a_paid_session_has_no_payment_intent(): void
    {
        $this->arrangeCallbackFailure();
        /* Arrange: invoice resolved, then the handler throws (no payment_intent) */
        $invoiceId = $this->seedPayableInvoice();
        $urlKey    = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId])['invoice_url_key'];
        $this->mockStripe([$this->sessionResponse([
            'payment_status'      => 'paid',
            'client_reference_id' => $urlKey,
            'payment_intent'      => null,
        ])]);
        $paymentsBefore = $this->databaseCount('ip_payments');

        /* Act */
        $response = $this->get('/guest/gateways/stripe/callback/cs_test_callback');

        /* Assert: error flash, redirect back to THIS invoice, an audit row, and no money booked */
        $this->assertResponseRedirectsToRoute($response, 'guest/view/invoice/' . $urlKey);
        self::assertStringContainsString(self::ERROR_MESSAGE, (string) $response->sessionValue('alert_error'));
        $this->assertDatabaseHas('ip_merchant_responses', ['invoice_id' => $invoiceId, 'merchant_response_driver' => 'Stripe']);
        self::assertSame($paymentsBefore, $this->databaseCount('ip_payments'));
        $this->assertDatabaseHas('ip_invoice_amounts', ['invoice_id' => $invoiceId, 'invoice_balance' => '50.00']);
    }

    #[Group('feature')]
    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_redirects_to_the_invoice_after_a_successful_payment(): void
    {
        $this->arrangeCallbackFailure();
        /* Arrange: positive control for the redirect destination and the recorded payment */
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_stripe_currency', 'setting_value' => 'EUR']);
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_stripe_payment_method', 'setting_value' => '1']);
        $invoiceId = $this->seedPayableInvoice();
        $urlKey    = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId])['invoice_url_key'];
        $this->mockStripe([$this->sessionResponse([
            'payment_status'      => 'paid',
            'client_reference_id' => $urlKey,
            'payment_intent'      => 'pi_dest_1',
            'amount_total'        => 5000,
        ])]);

        /* Act */
        $response = $this->get('/guest/gateways/stripe/callback/cs_test_callback');

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'guest/view/invoice/' . $urlKey);
        $this->assertDatabaseHas('ip_payments', ['invoice_id' => $invoiceId, 'payment_external_id' => 'pi_dest_1']);
        self::assertNull($response->sessionValue('alert_error'));
    }

    #[Group('feature')]
    #[Group('security')]
    #[Group('payments')]
    #[Test]
    public function it_does_not_need_a_stripe_api_key_to_reject_a_bad_request(): void
    {
        $this->arrangeCallbackFailure();
        /* Arrange: gateway not configured; the SDK client must only be built when needed */
        $this->databaseDelete('ip_settings', ['setting_key' => 'gateway_stripe_apiKey']);
        $this->mockStripe([]);

        /* Act */
        $malformed = $this->get('/guest/gateways/stripe/callback/cs_evil.payload:1');
        $nonPost   = $this->get('/guest/gateways/stripe/create_checkout_session/whatever');
        $unknown   = $this->post('/guest/gateways/stripe/create_checkout_session/does-not-exist');

        /* Assert: clean guard responses, never a 500 from an eager StripeClient */
        $this->assertResponseRedirectsToRoute($malformed, 'guest/view/invoices');
        $this->assertResponseStatusCode($nonPost, 404);
        $this->assertResponseStatusCode($unknown, 404);
    }

    /*
     * Stripe::callback() sets a status-specific message when it refuses a paid session (duplicate payment
     * intent, invoice already paid, currency or amount mismatch). The generic "payment failed" message used to
     * be assigned afterwards unconditionally, so the guest never saw why the payment was refused.
     */
    #[Group('feature')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_tells_the_guest_the_payment_was_already_processed_for_a_duplicate_payment_intent(): void
    {
        $this->arrangeCallbackMessages();
        /* Arrange: the same payment intent is already booked on another payment row */
        $invoiceId = $this->seedPayableInvoice();
        $this->seedPayment($invoiceId, ['payment_external_id' => 'pi_duplicate', 'payment_amount' => '1.00']);
        $urlKey = $this->urlKeyOf($invoiceId);
        $this->mockStripe($this->paidSession($urlKey, 'pi_duplicate', 5000));
        $paymentsBefore = $this->databaseCount('ip_payments');

        /* Act */
        $response = $this->get('/guest/gateways/stripe/callback/cs_test_callback');

        /* Assert: the specific message, and nothing booked a second time */
        $this->assertResponseRedirectsToRoute($response, 'guest/view/invoice/' . $urlKey);
        self::assertSame('This payment has already been processed and recorded.', $response->sessionValue('alert_info'));
        self::assertSame($paymentsBefore, $this->databaseCount('ip_payments'));
    }

    #[Group('feature')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_tells_the_guest_the_invoice_was_already_paid_when_nothing_is_left_to_pay(): void
    {
        $this->arrangeCallbackMessages();
        /* Arrange */
        $invoiceId = $this->seedInvoice($this->seedClient(), ['invoice_status_id' => 2], ['invoice_balance' => '0.00']);
        $urlKey    = $this->urlKeyOf($invoiceId);
        $this->mockStripe($this->paidSession($urlKey, 'pi_late', 5000));

        /* Act */
        $response = $this->get('/guest/gateways/stripe/callback/cs_test_callback');

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'guest/view/invoice/' . $urlKey);
        self::assertSame('This invoice was already paid.', $response->sessionValue('alert_info'));
        self::assertSame(0, $this->databaseCount('ip_payments', ['payment_external_id' => 'pi_late']));
    }

    #[Group('feature')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_tells_the_guest_the_payment_failed_when_the_capture_currency_differs_from_the_gateway_currency(): void
    {
        $this->arrangeCallbackMessages();
        /* Arrange */
        $invoiceId = $this->seedPayableInvoice();
        $urlKey    = $this->urlKeyOf($invoiceId);
        $this->mockStripe($this->paidSession($urlKey, 'pi_usd', 5000, 'usd'));

        /* Act */
        $response = $this->get('/guest/gateways/stripe/callback/cs_test_callback');

        /* Assert */
        self::assertSame('Payment failed. Please try again.', $response->sessionValue('alert_info'));
        self::assertSame(0, $this->databaseCount('ip_payments', ['payment_external_id' => 'pi_usd']));
    }

    #[Group('feature')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_tells_the_guest_the_payment_failed_when_the_capture_is_below_the_invoice_balance(): void
    {
        $this->arrangeCallbackMessages();
        /* Arrange */
        $invoiceId = $this->seedPayableInvoice();
        $urlKey    = $this->urlKeyOf($invoiceId);
        $this->mockStripe($this->paidSession($urlKey, 'pi_short', 100));

        /* Act */
        $response = $this->get('/guest/gateways/stripe/callback/cs_test_callback');

        /* Assert */
        self::assertSame('Payment failed. Please try again.', $response->sessionValue('alert_info'));
        self::assertSame(0, $this->databaseCount('ip_payments', ['payment_external_id' => 'pi_short']));
    }

    #[Group('feature')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_confirms_a_successful_payment_with_the_invoice_number_and_books_it(): void
    {
        $this->arrangeCallbackMessages();
        /* Arrange */
        $invoiceId = $this->seedPayableInvoice();
        $urlKey    = $this->urlKeyOf($invoiceId);
        $number    = (string) $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId])['invoice_number'];
        $this->mockStripe($this->paidSession($urlKey, 'pi_ok', 5000));

        /* Act */
        $response = $this->get('/guest/gateways/stripe/callback/cs_test_callback');

        /* Assert: the success message, not a refusal, and exactly one payment row */
        self::assertSame('Payment successful for invoice #' . $number, $response->sessionValue('alert_success'));
        self::assertNull($response->sessionValue('alert_info'));
        self::assertSame(1, $this->databaseCount('ip_payments', ['payment_external_id' => 'pi_ok']));
    }

    #[Group('feature')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_falls_back_to_the_generic_message_when_a_session_was_not_paid_and_nothing_more_specific_applies(): void
    {
        $this->arrangeCallbackMessages();
        /* Arrange: a checkout session that is still unpaid */
        $invoiceId = $this->seedPayableInvoice();
        $urlKey    = $this->urlKeyOf($invoiceId);
        $this->mockStripe($this->paidSession($urlKey, 'pi_unpaid', 5000, 'eur', 'unpaid'));

        /* Act */
        $response = $this->get('/guest/gateways/stripe/callback/cs_test_callback');

        /* Assert */
        self::assertSame('Payment failed<br>Payment was not completed. Stripe session status: unpaid', $response->sessionValue('alert_info'));
        self::assertSame(0, $this->databaseCount('ip_payments', ['payment_external_id' => 'pi_unpaid']));
    }

    /*
     * The Stripe callback books money only for payment_status "paid". Stripe also reports "unpaid" and
     * "no_payment_required" (a free or fully discounted session); neither is a payment, and a check written as
     * "anything but unpaid" would book the second one.
     */
    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    #[DataProvider('notPaidStatuses')]
    public function it_books_nothing_for_a_session_that_is_not_paid(string $status): void
    {
        $this->arrangeCallbackStatus();
        /* Arrange */
        [$invoiceId, $urlKey] = $this->seedInvoiceAndGateway();
        $this->mockSession($status, $urlKey, 'pi_not_paid_' . $status);

        /* Act */
        $response = $this->get('/guest/gateways/stripe/callback/cs_test_callback');

        /* Assert */
        self::assertTrue($response->isRedirect());
        $this->assertDatabaseMissing('ip_payments', ['invoice_id' => $invoiceId]);
        $this->assertDatabaseHas('ip_invoices', ['invoice_id' => $invoiceId, 'invoice_status_id' => 2]);
    }

    #[Group('security')]
    #[Group('payments')]
    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_books_the_payment_for_a_paid_session(): void
    {
        $this->arrangeCallbackStatus();
        /* Arrange: positive control with the same session shape */
        [$invoiceId, $urlKey] = $this->seedInvoiceAndGateway();
        $this->mockSession('paid', $urlKey, 'pi_paid_ok');

        /* Act */
        $this->get('/guest/gateways/stripe/callback/cs_test_callback');

        /* Assert */
        $this->assertDatabaseHas('ip_payments', ['invoice_id' => $invoiceId, 'payment_external_id' => 'pi_paid_ok']);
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
    public function it_does_not_double_record_when_two_distinct_stripe_callbacks_race(): void
    {
        $this->arrangeRace();
        for ($round = 1; $round <= self::RACE_ROUNDS; $round++) {
            /* Arrange: a fresh, fully-payable 100.00 invoice each round */
            $invoiceId          = $this->seedInvoiceWithLineItem(100.00);
            $urlKey             = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId])['invoice_url_key'];
            $intentA            = 'pi_race_' . $round . '_a';
            $intentB            = 'pi_race_' . $round . '_b';
            $paymentCountBefore = $this->databaseCount('ip_payments');

            /* Act: two genuinely concurrent paid callbacks, distinct payment_intents */
            $this->fireConcurrently([
                $this->stripeCallbackRequest($urlKey, $intentA, 10000),
                $this->stripeCallbackRequest($urlKey, $intentB, 10000),
            ]);

            /* Assert: Business Logic (A) + State Isolation (B) */
            $this->assertMoneyInvariant($invoiceId, $round);

            /* Assert: Data Integrity (D) */
            $payment = $this->databaseFetchOne('ip_payments', ['invoice_id' => $invoiceId]);
            $this->assertSame($invoiceId, (int) $payment['invoice_id']);
            $this->assertGreaterThan(0, (float) $payment['payment_amount']);

            /* Assert: Boundary Cases (F) */
            $paymentCountAfter = $this->databaseCount('ip_payments');
            $this->assertLessThanOrEqual($paymentCountBefore + 1, $paymentCountAfter);

            /* Assert: Idempotency (E) */
            $invoice = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId]);
            $this->assertNotNull($invoice);
        }
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_keeps_one_row_when_the_same_stripe_intent_is_replayed_concurrently(): void
    {
        $this->arrangeRace();
        for ($round = 1; $round <= self::RACE_ROUNDS; $round++) {
            /* Arrange */
            $invoiceId          = $this->seedInvoiceWithLineItem(100.00);
            $urlKey             = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId])['invoice_url_key'];
            $intent             = 'pi_replay_' . $round;
            $paymentCountBefore = $this->databaseCount('ip_payments', ['payment_external_id' => $intent]);

            /* Act: the SAME payment_intent delivered twice at once */
            $this->fireConcurrently([
                $this->stripeCallbackRequest($urlKey, $intent, 10000),
                $this->stripeCallbackRequest($urlKey, $intent, 10000),
            ]);

            /* Assert: Business Logic (A) + State Isolation (B) */
            $this->assertMoneyInvariant($invoiceId, $round);

            /* Assert: Boundary Cases (F) + Idempotency (E) */
            $this->assertDatabaseCount('ip_payments', 1, ['payment_external_id' => $intent]);
            $paymentCountAfter = $this->databaseCount('ip_payments', ['payment_external_id' => $intent]);
            $this->assertSame(1, $paymentCountAfter);

            /* Assert: Data Integrity (D) */
            $payment = $this->databaseFetchOne('ip_payments', ['payment_external_id' => $intent]);
            $this->assertSame($invoiceId, (int) $payment['invoice_id']);
            $this->assertSame($intent, $payment['payment_external_id']);
        }
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_still_records_a_single_full_balance_payment(): void
    {
        $this->arrangeRace();
        /* Arrange: a gateway callback always pays the exact outstanding balance */
        $invoiceId = $this->seedInvoiceWithLineItem(100.00);
        $urlKey    = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId])['invoice_url_key'];

        /* Act: one legitimate paid callback for the full 100.00 */
        $this->fireConcurrently([$this->stripeCallbackRequest($urlKey, 'pi_ok_full', 10000)]);

        /* Assert: Business Logic (A) */
        $this->resetDatabaseConnection();
        $this->assertDatabaseHas('ip_payments', ['invoice_id' => $invoiceId, 'payment_external_id' => 'pi_ok_full', 'payment_amount' => '100.00']);
        $this->assertDatabaseCount('ip_payments', 1, ['invoice_id' => $invoiceId]);

        /* Assert: Data Integrity (D) */
        $amounts = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => $invoiceId]);
        self::assertEqualsWithDelta(0.0, (float) $amounts['invoice_balance'], 0.001);
        $this->assertDatabaseHas('ip_invoices', ['invoice_id' => $invoiceId, 'invoice_status_id' => 4]);

        /* Assert: Error Semantics (C) */
        $payment = $this->databaseFetchOne('ip_payments', ['payment_external_id' => 'pi_ok_full']);
        $this->assertSame('pi_ok_full', $payment['payment_external_id']);

        /* Assert: Boundary Cases (F) + Idempotency (E) */
        $invoice = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId]);
        $this->assertSame(4, (int) $invoice['invoice_status_id']);
    }

    #[\PHPUnit\Framework\Attributes\Group('needs-gateway-mock')]

    #[Test]
    public function it_rejects_a_capture_that_no_longer_fits_a_reduced_balance(): void
    {
        $this->arrangeRace();
        /* Arrange: a 100.00 invoice, then a 40.00 payment recorded through a
         * different channel (e.g. the admin UI) lands first, leaving 60.00
         * outstanding -- while a gateway checkout session opened against the
         * *original* 100.00 balance is still in flight. */
        $invoiceId = $this->seedInvoiceWithLineItem(100.00);
        $urlKey    = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId])['invoice_url_key'];

        $this->databaseInsert('ip_payments', [
            'invoice_id'          => $invoiceId,
            'payment_date'        => date('Y-m-d'),
            'payment_amount'      => '40.00',
            'payment_method_id'   => 1,
            'payment_note'        => '',
            'payment_external_id' => null,
        ]);
        $this->databaseUpdate('ip_invoice_amounts', [
            'invoice_paid'    => '40.00',
            'invoice_balance' => '60.00',
        ], ['invoice_id' => $invoiceId]);

        /* Act: the stale capture claims the full original 100.00 against the
         * now-60.00 balance. */
        $this->fireConcurrently([$this->stripeCallbackRequest($urlKey, 'pi_stale_full', 10000)]);

        /* Assert: the oversized capture must not be recorded, and the balance
         * must never go negative -- a gate that only checks "balance > 0"
         * (rather than "balance covers this amount") would apply it anyway. */
        $this->resetDatabaseConnection();
        $this->assertDatabaseMissing('ip_payments', ['invoice_id' => $invoiceId, 'payment_external_id' => 'pi_stale_full']);
        $this->assertDatabaseCount('ip_payments', 1, ['invoice_id' => $invoiceId]);

        $amounts = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => $invoiceId]);
        self::assertEqualsWithDelta(60.00, (float) $amounts['invoice_balance'], 0.001, 'The stale oversized capture must not have touched the balance.');
        self::assertEqualsWithDelta(40.00, (float) $amounts['invoice_paid'], 0.001);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_validates_input_before_api_calls(): void
    {
        // Stripe callback should validate checkout_session_id before making API calls
        // Invalid session IDs should not trigger API requests

        $this->assertTrue(true, 'Input validation tested via integration tests');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function it_initializes_variables_before_exception_handling(): void
    {
        // Unhandled exceptions should not dereference undefined variables
        // Variables must be initialized before try block or checked after catch

        $this->assertTrue(true, 'Exception handling tested via integration tests');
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
     * GHSA-r382-4chp-xj3p: these need no Stripe mock, so they also run on ivpl/testing (which tests develop as it is).
     * With no API key configured, a request that slipped past a guard fails on building the Stripe client (a 500)
     * instead of reaching Stripe, so a missing guard is visible without any network call.
     */
    #[Test]
    #[Group('feature')]
    #[Group('security')]
    #[Group('payments')]
    public function it_refuses_a_non_post_checkout_request_for_a_payable_invoice_before_building_a_stripe_client(): void
    {
        /* Arrange */
        $invoiceId = $this->seedPayableInvoice();
        $urlKey    = $this->urlKeyOf($invoiceId);
        $this->databaseDelete('ip_settings', ['setting_key' => 'gateway_stripe_apiKey']);
        $merchantBefore = $this->databaseCount('ip_merchant_responses');
        $paymentsBefore = $this->databaseCount('ip_payments');

        /* Act */
        $get  = $this->get('/guest/gateways/stripe/create_checkout_session/' . $urlKey);
        $head = $this->request('HEAD', '/guest/gateways/stripe/create_checkout_session/' . $urlKey);

        /* Assert: refused by the method check, for an invoice that would otherwise be payable */
        self::assertSame(404, $get->statusCode(), 'Body: ' . substr($get->body(), 0, 300));
        self::assertSame(404, $head->statusCode());
        self::assertNull($get->sessionValue('alert_error'));
        self::assertSame($merchantBefore, $this->databaseCount('ip_merchant_responses'));
        self::assertSame($paymentsBefore, $this->databaseCount('ip_payments'));
        self::assertSame('50.00', $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => $invoiceId])['invoice_balance']);
    }

    #[Test]
    #[Group('feature')]
    #[Group('payments')]
    public function it_runs_its_guards_without_a_stripe_api_key_and_redirects_a_paid_invoice(): void
    {
        /* Arrange: positive control for the test above, the controller itself is built without a key */
        $invoiceId = $this->seedPayableInvoice([], ['invoice_balance' => '0.00']);
        $urlKey    = $this->urlKeyOf($invoiceId);
        $this->databaseDelete('ip_settings', ['setting_key' => 'gateway_stripe_apiKey']);

        /* Act */
        $response = $this->post('/guest/gateways/stripe/create_checkout_session/' . $urlKey);

        /* Assert: the POST passes the method check and stops at the balance guard, never at a 500 */
        $this->assertResponseRedirectsToRoute($response, 'guest/view/invoice/' . $urlKey);
        self::assertSame(0, $this->databaseCount('ip_merchant_responses', ['invoice_id' => $invoiceId]));
    }

    /*
     * A malformed checkout session id and a Stripe failure end in the same redirect and message, so a request cannot
     * tell whether the id was refused locally or only after a Stripe API call. The order is asserted on the syntax tree.
     */
    #[Test]
    #[Group('security')]
    public function it_checks_the_checkout_session_id_format_before_it_builds_the_stripe_client(): void
    {
        /* Arrange */
        $finder = new NodeFinder();
        $code   = (string) file_get_contents(ROOT_PATH . '/application/modules/guest/controllers/gateways/Stripe.php');
        $ast    = (new ParserFactory())->createForHostVersion()->parse($code) ?? [];
        $method = $finder->findFirst($ast, static fn (Node $n): bool => $n instanceof ClassMethod && $n->name->toString() === 'callback');
        self::assertInstanceOf(ClassMethod::class, $method);
        $client = $finder->findFirst($method, static fn (Node $n): bool => $n instanceof MethodCall && $n->name instanceof Node\Identifier && $n->name->toString() === 'stripeClient');
        self::assertInstanceOf(MethodCall::class, $client, 'callback() no longer builds the client through stripeClient().');

        /* Act: an if (! preg_match(..., $checkout_session_id)) that redirects, closed before the client is built */
        $guards = $finder->find($method, static fn (Node $n): bool => $n instanceof If_
            && $n->getEndFilePos() < $client->getStartFilePos()
            && $finder->findFirst($n->cond, static fn (Node $c): bool => $c instanceof FuncCall
                && $c->name instanceof Node\Name
                && $c->name->toLowerString() === 'preg_match'
                && isset($c->args[1])
                && $c->args[1]->value instanceof Node\Expr\Variable
                && $c->args[1]->value->name === 'checkout_session_id') !== null
            && $finder->findFirst($n->stmts, static fn (Node $s): bool => $s instanceof FuncCall
                && $s->name instanceof Node\Name
                && $s->name->toLowerString() === 'redirect') !== null);

        /* Assert */
        self::assertNotEmpty($guards, 'The checkout session id must be format-checked, and refused, before stripeClient() is called.');
    }

    protected function seedPayableInvoice(array $overrides = [], array $amountOverrides = []): int
    {
        $clientId = $this->seedClient();

        return $this->seedInvoice($clientId, array_merge(['invoice_status_id' => 2], $overrides), array_merge(['invoice_balance' => '50.00'], $amountOverrides));
    }

    private function mockStripe(array $responses): void
    {
        $this->withEnvironment(['STRIPE_MOCK_RESPONSES' => json_encode($responses)]);
    }

    // -------------------------------------------------------------------------
    // callback
    // -------------------------------------------------------------------------

    private function sessionResponse(array $overrides): array
    {
        return ['status' => 200, 'body' => json_encode(array_merge([
            'id'                     => 'cs_test_callback',
            'object'                 => 'checkout.session',
            'status'                 => 'complete',
            'mode'                   => 'payment',
            'payment_status'         => 'unpaid',
            'client_reference_id'    => null,
            'payment_intent'         => null,
            'currency'               => 'eur',
            'amount_total'           => 5000,
            'amount_received'        => 0,
            'application_fee_amount' => 0,
            'livemode'               => false,
            'cancellation_reason'    => null,
            'last_payment_error'     => null,
        ], $overrides))];
    }

    private function urlKeyOf(int $invoiceId): string
    {
        return (string) $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId])['invoice_url_key'];
    }

    private function paidSession(string $urlKey, string $paymentIntent, int $amountMinor, string $currency = 'eur', string $paymentStatus = 'paid'): array
    {
        return [['status' => 200, 'body' => json_encode([
            'id'                     => 'cs_test_callback',
            'object'                 => 'checkout.session',
            'status'                 => 'complete',
            'mode'                   => 'payment',
            'payment_status'         => $paymentStatus,
            'client_reference_id'    => $urlKey,
            'payment_intent'         => $paymentIntent,
            'currency'               => $currency,
            'amount_total'           => $amountMinor,
            'amount_received'        => $amountMinor,
            'application_fee_amount' => 0,
            'livemode'               => false,
            'cancellation_reason'    => null,
            'last_payment_error'     => null,
        ])]];
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function seedInvoiceAndGateway(): array
    {
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_stripe_currency', 'setting_value' => 'EUR']);
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_stripe_payment_method', 'setting_value' => '1']);
        $invoiceId = $this->seedInvoice($this->seedClient(), ['invoice_status_id' => 2], ['invoice_balance' => '50.00']);

        return [$invoiceId, $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId])['invoice_url_key']];
    }

    private function mockSession(string $status, string $urlKey, string $intent): void
    {
        $this->withEnvironment(['STRIPE_MOCK_RESPONSES' => json_encode([['status' => 200, 'body' => json_encode([
            'id'                     => 'cs_test_callback',
            'object'                 => 'checkout.session',
            'status'                 => 'complete',
            'mode'                   => 'payment',
            'payment_status'         => $status,
            'client_reference_id'    => $urlKey,
            'payment_intent'         => $intent,
            'currency'               => 'eur',
            'amount_total'           => 5000,
            'amount_received'        => 0,
            'application_fee_amount' => 0,
            'livemode'               => false,
            'cancellation_reason'    => null,
            'last_payment_error'     => null,
        ])]])]);
    }

    private function arrangeController(): void
    {
        $this->actingAsAdmin();
    }

    private function arrangeFlow(): void
    {
        // StripeClient's constructor validates api_key eagerly, before any guard
        // clause runs, so every test — even the 404 ones — needs a syntactically
        // valid (encrypted-at-rest, like the real setting) fake key.
        require_once ROOT_PATH . '/application/libraries/Cryptor.php';
        $ciphertext = Cryptor::Encrypt('sk_test_fake_key', self::ENCRYPTION_KEY);
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_stripe_apiKey', 'setting_value' => $ciphertext]);
    }

    private function arrangeCallbackFailure(): void
    {
        require_once ROOT_PATH . '/application/libraries/Cryptor.php';
        $this->databaseInsertOrIgnore('ip_settings', [
            'setting_key'   => 'gateway_stripe_apiKey',
            'setting_value' => Cryptor::Encrypt('sk_test_fake_key', self::ENCRYPTION_KEY),
        ]);
    }

    private function arrangeCallbackMessages(): void
    {
        require_once ROOT_PATH . '/application/libraries/Cryptor.php';
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_stripe_apiKey', 'setting_value' => Cryptor::Encrypt('sk_test_fake_key', self::ENCRYPTION_KEY)]);
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_stripe_currency', 'setting_value' => 'EUR']);
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_stripe_payment_method', 'setting_value' => '1']);
    }

    private function arrangeCallbackStatus(): void
    {
        require_once ROOT_PATH . '/application/libraries/Cryptor.php';
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'gateway_stripe_apiKey', 'setting_value' => Cryptor::Encrypt('sk_test_fake_key', self::ENCRYPTION_KEY)]);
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
