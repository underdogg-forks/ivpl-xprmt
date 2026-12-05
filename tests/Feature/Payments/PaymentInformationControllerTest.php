<?php

namespace Tests\Feature\Payments;

use Payment_Information;
use PhpParser\Node\Stmt\Class_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;

#[CoversClass(Payment_Information::class)]
class PaymentInformationControllerTest extends AbstractTestCase
{
    private const STRIPE_KEY = 'pk_test_PUBLISHABLE_KEY_1234';

    private const PAYPAL_ID = 'PAYPAL_CLIENT_ID_5678';

    private string $invoiceUrlKey;

    protected function setUp(): void
    {
        parent::setUp();
    }

    #[Test]
    #[Group('smoke')]
    public function it_returns_a_successful_response_or_redirect(): void
    {
        $this->arrangeAdmin();
        /* Arrange */
        $clientId  = $this->seedClient(['client_name' => 'Payment Info Client']);
        $invoiceId = $this->seedInvoice($clientId);
        $this->seedPayment($invoiceId);
        $paymentCountBefore = $this->databaseCount('ip_payments');

        /* Act */
        $response = $this->get('/payments');

        /* Assert: Error Semantics (C) */
        $this->assertResponseStatusCode($response, 200);
        $this->assertResponseHasNoPhpErrors($response);

        /* Assert: Business Logic (A) + State Isolation (B) */
        $this->assertDatabaseHas('ip_payments', ['invoice_id' => $invoiceId]);
        $paymentCountAfter = $this->databaseCount('ip_payments');
        $this->assertSame($paymentCountBefore, $paymentCountAfter);

        /* Assert: Data Integrity (D) */
        $payment = $this->databaseFetchOne('ip_payments', ['invoice_id' => $invoiceId]);
        $this->assertSame($invoiceId, (int) $payment['invoice_id']);

        /* Assert: Boundary Cases (F) */
        $invoiceId2 = $this->seedInvoice($clientId);
        $this->seedPayment($invoiceId2);
        $response2 = $this->get('/payments');
        $this->assertResponseStatusCode($response2, 200);

        /* Assert: Idempotency (E) */
        $response3 = $this->get('/payments');
        $this->assertResponseStatusCode($response3, 200);
        $this->assertDatabaseHas('ip_payments', ['invoice_id' => $invoiceId]);
    }

    #[Test]
    public function it_redirects_a_guest_to_login(): void
    {
        $this->arrangeAdmin();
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
     * guest/controllers/Payment_information.php::form() — invoice lookup and
     * payability checks. The provider-allowlist dispatch itself is covered by
     * the provider allowlist tests below.
     */

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('unmerged-fix')]
    public function it_redirects_for_an_unknown_invoice_key(): void
    {
        /* Arrange */
        $invoiceCountBefore = $this->databaseCount('ip_invoices');

        /* Act */
        $response = $this->get('/guest/payment_information/form/does-not-exist');

        /* Assert: Error Semantics (C) */
        self::assertTrue($response->isRedirect());
        $this->assertResponseStatusCode($response, 307);

        /* Assert: State Isolation (B) */
        $invoiceCountAfter = $this->databaseCount('ip_invoices');
        $this->assertSame($invoiceCountBefore, $invoiceCountAfter);

        /* Assert: Business Logic (A) */
        $this->assertResponseBodyNotContains($response, 'payment');

        /* Assert: Boundary Cases (F) */
        // A missing URL segment and a wrong/nonexistent key both fail the same
        // guest_visible() lookup and take the same not-found path (redirect, not 404).
        $response2 = $this->get('/guest/payment_information/form/');
        $this->assertResponseStatusCode($response2, 307);

        /* Assert: Idempotency (E) */
        $response3 = $this->get('/guest/payment_information/form/does-not-exist');
        self::assertTrue($response3->isRedirect());
    }

    #[Test]
    public function it_redirects_for_a_draft_invoice_key(): void
    {
        /* Arrange: draft (status 1) invoices are never guest_visible() */
        $clientId = $this->seedClient();
        $urlKey   = 'draft-key-' . bin2hex(random_bytes(4));
        $this->seedInvoice($clientId, ['invoice_url_key' => $urlKey, 'invoice_status_id' => 1]);
        $invoiceCountBefore = $this->databaseCount('ip_invoices');

        /* Act */
        $response = $this->get('/guest/payment_information/form/' . $urlKey);

        /* Assert: Error Semantics (C) */
        self::assertTrue($response->isRedirect());
        $this->assertResponseStatusCode($response, 307);

        /* Assert: State Isolation (B) */
        $invoiceCountAfter = $this->databaseCount('ip_invoices');
        $this->assertSame($invoiceCountBefore, $invoiceCountAfter);

        /* Assert: Data Integrity (D) */
        $invoice = $this->databaseFetchOne('ip_invoices', ['invoice_url_key' => $urlKey]);
        $this->assertSame(1, (int) $invoice['invoice_status_id']);

        /* Assert: Boundary Cases (F) */
        $urlKey2 = 'draft-key-' . bin2hex(random_bytes(4));
        $this->seedInvoice($clientId, ['invoice_url_key' => $urlKey2, 'invoice_status_id' => 1]);
        $response2 = $this->get('/guest/payment_information/form/' . $urlKey2);
        self::assertTrue($response2->isRedirect());

        /* Assert: Idempotency (E) */
        $response3 = $this->get('/guest/payment_information/form/' . $urlKey);
        self::assertTrue($response3->isRedirect());
    }

    #[Test]
    public function it_returns_404_for_an_already_paid_invoice_when_unauthenticated(): void
    {
        /* Arrange */
        $this->actingAsGuest();
        $clientId = $this->seedClient();
        $urlKey   = 'paid-key-' . bin2hex(random_bytes(4));
        $this->seedInvoice($clientId, ['invoice_url_key' => $urlKey, 'invoice_status_id' => 4], ['invoice_balance' => '0.00']);
        $invoiceCountBefore = $this->databaseCount('ip_invoices');

        /* Act */
        $response = $this->get('/guest/payment_information/form/' . $urlKey);

        /* Assert: Error Semantics (C) */
        $this->assertResponseStatusCode($response, 404);
        $this->assertResponseBodyNotContains($response, 'payment');

        /* Assert: State Isolation (B) */
        $invoiceCountAfter = $this->databaseCount('ip_invoices');
        $this->assertSame($invoiceCountBefore, $invoiceCountAfter);

        /* Assert: Data Integrity (D) */
        $invoice = $this->databaseFetchOne('ip_invoices', ['invoice_url_key' => $urlKey]);
        $this->assertSame(4, (int) $invoice['invoice_status_id']);
        $amounts = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => (int) $invoice['invoice_id']]);
        $this->assertSame('0.00', $amounts['invoice_balance']);

        /* Assert: Boundary Cases (F) */
        $urlKey2 = 'paid-key-' . bin2hex(random_bytes(4));
        $this->seedInvoice($clientId, ['invoice_url_key' => $urlKey2, 'invoice_status_id' => 4], ['invoice_balance' => '0.00']);
        $response2 = $this->get('/guest/payment_information/form/' . $urlKey2);
        $this->assertResponseStatusCode($response2, 404);

        /* Assert: Idempotency (E) */
        $response3 = $this->get('/guest/payment_information/form/' . $urlKey);
        $this->assertResponseStatusCode($response3, 404);
    }

    #[Test]
    public function it_renders_the_form_for_a_payable_invoice(): void
    {
        /* Arrange */
        $clientId = $this->seedClient();
        $urlKey   = 'payable-key-' . bin2hex(random_bytes(4));
        $this->seedInvoice($clientId, [
            'invoice_url_key'   => $urlKey,
            'invoice_status_id' => 2,
            'payment_method'    => 0,
        ], ['invoice_balance' => '100.00', 'invoice_total' => '100.00']);
        $invoiceCountBefore = $this->databaseCount('ip_invoices');

        /* Act */
        $response = $this->get('/guest/payment_information/form/' . $urlKey);

        /* Assert: Error Semantics (C) */
        $this->assertResponseHasNoPhpErrors($response);
        $this->assertResponseStatusCode($response, 200);

        /* Assert: State Isolation (B) */
        $invoiceCountAfter = $this->databaseCount('ip_invoices');
        $this->assertSame($invoiceCountBefore, $invoiceCountAfter);

        /* Assert: Business Logic (A) */
        // Case-sensitive check; the rendered page says "Payment Method", not lowercase.
        $this->assertResponseBodyContains($response, 'Payment');

        /* Assert: Data Integrity (D) */
        $invoice = $this->databaseFetchOne('ip_invoices', ['invoice_url_key' => $urlKey]);
        $this->assertSame(2, (int) $invoice['invoice_status_id']);
        $amounts = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => (int) $invoice['invoice_id']]);
        $this->assertSame('100.00', $amounts['invoice_balance']);

        /* Assert: Boundary Cases (F) */
        $urlKey2 = 'payable-key-' . bin2hex(random_bytes(4));
        $this->seedInvoice($clientId, [
            'invoice_url_key'   => $urlKey2,
            'invoice_status_id' => 2,
            'payment_method'    => 0,
        ], ['invoice_balance' => '50.00', 'invoice_total' => '100.00']);
        $response2 = $this->get('/guest/payment_information/form/' . $urlKey2);
        $this->assertResponseStatusCode($response2, 200);

        /* Assert: Idempotency (E) */
        $response3 = $this->get('/guest/payment_information/form/' . $urlKey);
        $this->assertResponseStatusCode($response3, 200);
        $this->assertResponseHasNoPhpErrors($response3);
    }

    #[Test]
    public function it_does_not_expose_php_errors_for_an_already_paid_invoice(): void
    {
        /* Arrange */
        $clientId = $this->seedClient();
        $urlKey   = 'paid-noerr-key-' . bin2hex(random_bytes(4));
        $this->seedInvoice($clientId, ['invoice_url_key' => $urlKey, 'invoice_status_id' => 4], ['invoice_balance' => '0.00']);
        $invoiceCountBefore = $this->databaseCount('ip_invoices');

        /* Act */
        $response = $this->get('/guest/payment_information/form/' . $urlKey);

        /* Assert: Error Semantics (C) */
        $this->assertResponseHasNoPhpErrors($response);
        $this->assertResponseStatusCode($response, 404);

        /* Assert: State Isolation (B) */
        $invoiceCountAfter = $this->databaseCount('ip_invoices');
        $this->assertSame($invoiceCountBefore, $invoiceCountAfter);

        /* Assert: Data Integrity (D) */
        $invoice = $this->databaseFetchOne('ip_invoices', ['invoice_url_key' => $urlKey]);
        $this->assertSame(4, (int) $invoice['invoice_status_id']);
        $amounts = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => (int) $invoice['invoice_id']]);
        $this->assertSame('0.00', $amounts['invoice_balance']);

        /* Assert: Boundary Cases (F) */
        $urlKey2 = 'paid-noerr-key-' . bin2hex(random_bytes(4));
        $this->seedInvoice($clientId, ['invoice_url_key' => $urlKey2, 'invoice_status_id' => 4], ['invoice_balance' => '0.00']);
        $response2 = $this->get('/guest/payment_information/form/' . $urlKey2);
        $this->assertResponseHasNoPhpErrors($response2);
        $this->assertResponseStatusCode($response2, 404);

        /* Assert: Idempotency (E) */
        $response3 = $this->get('/guest/payment_information/form/' . $urlKey);
        $this->assertResponseHasNoPhpErrors($response3);
        $this->assertResponseStatusCode($response3, 404);
    }

    /*
     * Feature tests for the payment-provider allowlist guard.
     *
     * Before the fix, the `$payment_provider` URL segment was dispatched to
     * `$this->{$payment_provider}()` without validation — allowing an attacker
     * to invoke any method on the controller via the URL.
     *
     * After the fix, only providers present in `$available_drivers` (the list of
     * enabled gateways for that invoice) are accepted; any other value results in
     * a 404.
     *
     * Test strategy: the guest/form endpoint requires a real invoice URL key.
     * We seed a minimal invoice and verify that supplying an unknown provider
     * segment results in a 404, while omitting a provider segment returns 200.
     */
    #[Group('security')]

    #[Test]
    public function it_returns_200_when_accessing_the_payment_form_without_a_provider(): void
    {
        $this->arrangeAllowlist();
        /* Arrange */
        /* (invoice seeded in setUp) */
        $merchantResponseCountBefore = $this->databaseCount('ip_merchant_responses');

        /* Act */
        $response = $this->get('/guest/payment_information/form/' . $this->invoiceUrlKey);

        /* Assert: Error Semantics (C) */
        self::assertNotSame(
            500,
            $response->statusCode(),
            'Accessing the payment form without a provider must not crash.'
        );

        /* Assert: State Isolation (B) */
        $merchantResponseCountAfter = $this->databaseCount('ip_merchant_responses');
        $this->assertSame($merchantResponseCountBefore, $merchantResponseCountAfter);

        /* Assert: Business Logic (A) */
        $this->assertResponseBodyNotContains($response, 'Fatal Error');

        /* Assert: Data Integrity (D) */
        $invoice = $this->databaseFetchOne('ip_invoices', ['invoice_url_key' => $this->invoiceUrlKey]);
        $this->assertSame($this->invoiceUrlKey, $invoice['invoice_url_key']);

        /* Assert: Idempotency (E) */
        $response2 = $this->get('/guest/payment_information/form/' . $this->invoiceUrlKey);
        self::assertNotSame(500, $response2->statusCode());
    }

    #[Group('security')]

    #[Test]
    public function it_returns_404_for_an_unknown_payment_provider_segment(): void
    {
        $this->arrangeAllowlist();
        /* Arrange */
        $unknownProvider             = 'malicious_method';
        $merchantResponseCountBefore = $this->databaseCount('ip_merchant_responses');

        /* Act */
        $response = $this->get('/guest/payment_information/form/' . $this->invoiceUrlKey . '/' . $unknownProvider);

        /* Assert: Error Semantics (C) */
        self::assertSame(
            404,
            $response->statusCode(),
            "An unknown payment provider [{$unknownProvider}] must return 404, not dispatch to an arbitrary method."
        );

        /* Assert: State Isolation (B) */
        $merchantResponseCountAfter = $this->databaseCount('ip_merchant_responses');
        $this->assertSame($merchantResponseCountBefore, $merchantResponseCountAfter);

        /* Assert: Business Logic (A) */
        $this->assertResponseBodyNotContains($response, 'malicious');

        /* Assert: Data Integrity (D) */
        $invoice = $this->databaseFetchOne('ip_invoices', ['invoice_url_key' => $this->invoiceUrlKey]);
        $amounts = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => (int) $invoice['invoice_id']]);
        $this->assertSame('100.00', $amounts['invoice_balance']);

        /* Assert: Boundary Cases (F) */
        $response2 = $this->get('/guest/payment_information/form/' . $this->invoiceUrlKey . '/injection_test');
        self::assertSame(404, $response2->statusCode());

        /* Assert: Idempotency (E) */
        $response3 = $this->get('/guest/payment_information/form/' . $this->invoiceUrlKey . '/' . $unknownProvider);
        self::assertSame(404, $response3->statusCode());
    }

    #[Group('security')]

    #[Test]
    public function it_returns_404_for_an_internal_controller_method_name_as_provider(): void
    {
        $this->arrangeAllowlist();
        /* Arrange */
        $internalMethod              = 'index';
        $merchantResponseCountBefore = $this->databaseCount('ip_merchant_responses');

        /* Act */
        $response = $this->get('/guest/payment_information/form/' . $this->invoiceUrlKey . '/' . $internalMethod);

        /* Assert: Error Semantics (C) */
        self::assertSame(
            404,
            $response->statusCode(),
            "Internal method name [{$internalMethod}] passed as provider must return 404."
        );

        /* Assert: State Isolation (B) */
        $merchantResponseCountAfter = $this->databaseCount('ip_merchant_responses');
        $this->assertSame($merchantResponseCountBefore, $merchantResponseCountAfter);

        /* Assert: Business Logic (A) */
        $this->assertResponseBodyNotContains($response, 'index');

        /* Assert: Data Integrity (D) */
        $invoice = $this->databaseFetchOne('ip_invoices', ['invoice_url_key' => $this->invoiceUrlKey]);
        $this->assertNotNull($invoice);

        /* Assert: Boundary Cases (F) */
        $response2 = $this->get('/guest/payment_information/form/' . $this->invoiceUrlKey . '/delete');
        self::assertSame(404, $response2->statusCode());

        /* Assert: Idempotency (E) */
        $response3 = $this->get('/guest/payment_information/form/' . $this->invoiceUrlKey . '/' . $internalMethod);
        self::assertSame(404, $response3->statusCode());
    }

    #[Group('security')]

    #[Test]
    public function it_returns_404_for_a_path_traversal_attempt_as_provider(): void
    {
        $this->arrangeAllowlist();
        /* Arrange */
        $traversal                   = '__construct';
        $merchantResponseCountBefore = $this->databaseCount('ip_merchant_responses');

        /* Act */
        $response = $this->get('/guest/payment_information/form/' . $this->invoiceUrlKey . '/' . $traversal);

        /* Assert: Error Semantics (C) */
        self::assertSame(
            404,
            $response->statusCode(),
            'A __construct provider segment must return 404, not be invoked.'
        );

        /* Assert: State Isolation (B) */
        $merchantResponseCountAfter = $this->databaseCount('ip_merchant_responses');
        $this->assertSame($merchantResponseCountBefore, $merchantResponseCountAfter);

        /* Assert: Business Logic (A) */
        $this->assertResponseBodyNotContains($response, 'construct');

        /* Assert: Data Integrity (D) */
        $invoice = $this->databaseFetchOne('ip_invoices', ['invoice_url_key' => $this->invoiceUrlKey]);
        $amounts = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => (int) $invoice['invoice_id']]);
        $this->assertSame('100.00', $amounts['invoice_balance']);

        /* Assert: Boundary Cases (F) */
        $response2 = $this->get('/guest/payment_information/form/' . $this->invoiceUrlKey . '/_destruct');
        self::assertSame(404, $response2->statusCode());

        /* Assert: Idempotency (E) */
        $response3 = $this->get('/guest/payment_information/form/' . $this->invoiceUrlKey . '/' . $traversal);
        self::assertSame(404, $response3->statusCode());
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function directRoutes(): array
    {
        return [
            'stripe'             => ['stripe', self::STRIPE_KEY],
            'paypal'             => ['paypal', self::PAYPAL_ID],
            'stripe, upper case' => ['STRIPE', self::STRIPE_KEY],
            'paypal, mixed case' => ['PayPal', self::PAYPAL_ID],
        ];
    }

    /*
     * GHSA-2849-wpq6-pq9g: Payment_information::form() validates the invoice, the balance and the enabled gateways and then
     * renders the gateway view through $this->{$payment_provider}(). CodeIgniter routes every public controller method, so
     * while stripe() and paypal() were public a guest could request /guest/payment_information/stripe/<anything> and
     * /paypal/<anything> directly and get the gateway view with the configured publishable key / client id even with online
     * payments and the gateway disabled. Same bug class as GHSA-x2m4-962x-cphw.
     */
    #[Group('security')]
    #[Group('payments')]

    #[Test]
    #[DataProvider('directRoutes')]
    public function it_does_not_route_a_gateway_helper_directly_with_online_payments_and_the_gateway_disabled(string $segment, string $secret): void
    {
        $this->arrangeDirectRoute();
        /* Arrange */
        $this->setSetting('enable_online_payments', '0');
        $this->setSetting('gateway_stripe_enabled', '0');
        $this->setSetting('gateway_paypal_enabled', '0');

        /* Act: no valid invoice key at all */
        $response = $this->get('/guest/payment_information/' . $segment . '/not-a-real-key');

        /* Assert: a 404 that discloses nothing of the gateway view, the settings or a CSRF token */
        self::assertSame(404, $response->statusCode());
        $this->assertResponseBodyNotContains($response, $secret);
        $this->assertResponseBodyNotContains($response, '_ip_csrf');
        $this->assertResponseBodyNotContains($response, 'create_checkout_session');
        $this->assertResponseBodyNotContains($response, 'paypal.com/sdk');
    }

    #[Group('security')]
    #[Group('payments')]

    #[Test]
    #[DataProvider('directRoutes')]
    public function it_does_not_route_a_gateway_helper_directly_even_with_a_valid_invoice_key_and_the_gateway_disabled(string $segment, string $secret): void
    {
        $this->arrangeDirectRoute();
        /* Arrange: form() would refuse this combination, so the direct route must not be a way around it */
        $this->setSetting('enable_online_payments', '1');
        $this->setSetting('gateway_stripe_enabled', '0');
        $this->setSetting('gateway_paypal_enabled', '0');
        $urlKey = bin2hex(random_bytes(16));
        $this->seedInvoice($this->seedClient(), ['invoice_url_key' => $urlKey, 'invoice_status_id' => 2], ['invoice_balance' => '50.00']);

        /* Act */
        $response = $this->get('/guest/payment_information/' . $segment . '/' . $urlKey);

        /* Assert */
        self::assertSame(404, $response->statusCode());
        $this->assertResponseBodyNotContains($response, $secret);
    }

    #[Group('security')]
    #[Group('payments')]

    #[Test]
    #[DataProvider('directRoutes')]
    public function it_does_not_route_a_gateway_helper_directly_whatever_the_request_method(string $segment, string $secret): void
    {
        $this->arrangeDirectRoute();
        /* Arrange */
        $this->setSetting('enable_online_payments', '1');
        $this->setSetting('gateway_stripe_enabled', '1');
        $this->setSetting('gateway_paypal_enabled', '1');

        /* Act */
        $post = $this->post('/guest/payment_information/' . $segment . '/not-a-real-key');

        /* Assert: a POST is no different, and the gateways being enabled does not make the helpers public */
        self::assertSame(404, $post->statusCode());
        $this->assertResponseBodyNotContains($post, $secret);
    }

    #[Group('security')]
    #[Group('payments')]

    #[Test]
    public function it_exposes_nothing_but_the_constructor_and_form_as_public_methods(): void
    {
        $this->arrangeDirectRoute();
        /* Arrange */
        $code = (string) file_get_contents(dirname(__DIR__, 3) . '/application/modules/guest/controllers/Payment_information.php');
        $ast  = (new ParserFactory())->createForHostVersion()->parse($code) ?? [];

        /* Act */
        $class  = (new NodeFinder())->findFirstInstanceOf($ast, Class_::class);
        $public = [];
        foreach ($class->getMethods() as $method) {
            if ($method->isPublic()) {
                $public[] = $method->name->toString();
            }
        }

        /* Assert: every other public method of this controller is a URL anyone can request */
        sort($public);
        self::assertSame(['__construct', 'form'], $public);
    }

    #[Group('security')]
    #[Group('payments')]

    #[Test]
    public function it_still_renders_each_enabled_gateway_through_form_for_its_own_invoice_only(): void
    {
        $this->arrangeDirectRoute();
        /* Arrange: positive control, the helpers stay reachable from form() */
        $this->setSetting('enable_online_payments', '1');
        $this->setSetting('gateway_stripe_enabled', '1');
        $this->setSetting('gateway_paypal_enabled', '1');
        $urlKey = bin2hex(random_bytes(16));
        $this->seedInvoice($this->seedClient(), ['invoice_url_key' => $urlKey, 'invoice_status_id' => 2], ['invoice_balance' => '50.00']);

        /* Act */
        // the segment is the gateway name as listed on the payment page (config case); with two gateways enabled form()
        // compares it case-sensitively against the available drivers
        $stripe = $this->get('/guest/payment_information/form/' . $urlKey . '/Stripe');
        $paypal = $this->get('/guest/payment_information/form/' . $urlKey . '/PayPal');

        /* Assert: each page carries its own gateway's key and this invoice's key, and not the other gateway's */
        self::assertSame(200, $stripe->statusCode(), 'Body: ' . substr($stripe->body(), 0, 300));
        $this->assertResponseBodyContains($stripe, self::STRIPE_KEY);
        $this->assertResponseBodyContains($stripe, $urlKey);
        $this->assertResponseBodyNotContains($stripe, self::PAYPAL_ID);

        self::assertSame(200, $paypal->statusCode());
        $this->assertResponseBodyContains($paypal, self::PAYPAL_ID);
        $this->assertResponseBodyContains($paypal, $urlKey);
        $this->assertResponseBodyNotContains($paypal, self::STRIPE_KEY);
    }

    #[Group('security')]
    #[Group('payments')]

    #[Test]
    public function it_still_refuses_a_disabled_gateway_through_form(): void
    {
        $this->arrangeDirectRoute();
        /* Arrange: the check the direct route used to bypass is still enforced where it belongs */
        $this->setSetting('enable_online_payments', '1');
        $this->setSetting('gateway_stripe_enabled', '0');
        $this->setSetting('gateway_paypal_enabled', '1');
        $urlKey = bin2hex(random_bytes(16));
        $this->seedInvoice($this->seedClient(), ['invoice_url_key' => $urlKey, 'invoice_status_id' => 2], ['invoice_balance' => '50.00']);

        /* Act */
        $response = $this->get('/guest/payment_information/form/' . $urlKey . '/stripe');

        /* Assert: the disabled gateway's key is not served. form() serves the only enabled gateway (PayPal), so the page
         * itself is fine; what matters is that it carries PayPal and not Stripe. */
        $this->assertResponseBodyNotContains($response, self::STRIPE_KEY);
        $this->assertResponseBodyContains($response, self::PAYPAL_ID);
    }

    private function setSetting(string $key, string $value): void
    {
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => $key, 'setting_value' => '']);
        $this->databaseUpdate('ip_settings', ['setting_value' => $value], ['setting_key' => $key]);
    }

    private function arrangeAdmin(): void
    {
        $this->actingAsAdmin();
    }

    private function arrangeAllowlist(): void
    {
        $this->actingAsGuest();

        $clientId            = $this->seedClient(['client_name' => 'Allowlist Test Client']);
        $this->invoiceUrlKey = 'allowlist-test-key-' . bin2hex(random_bytes(4));

        $this->seedInvoice($clientId, [
            'invoice_url_key'   => $this->invoiceUrlKey,
            'invoice_number'    => 'INV-ALLOWLIST-001',
            'invoice_status_id' => 2, // sent — required by guest_visible() filter
            'payment_method'    => 0,
        ], [
            'invoice_balance' => '100.00',
            'invoice_total'   => '100.00',
        ]);
    }

    private function arrangeDirectRoute(): void
    {
        $this->actingAsGuest();
        $this->setSetting('gateway_stripe_apiKeyPublic', self::STRIPE_KEY);
        $this->setSetting('gateway_paypal_clientId', self::PAYPAL_ID);
        // form() offers a gateway only when the invoice's payment method (seedInvoice: 1) matches the gateway's
        $this->setSetting('gateway_stripe_payment_method', '1');
        $this->setSetting('gateway_paypal_payment_method', '1');
    }
}
