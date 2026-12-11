<?php

namespace Tests\Feature\Payments;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Concerns\PerformsCsrfProtectedRequests;

/**
 * The PayPal buttons on the guest payment page do nothing when the script and the
 * endpoints disagree on how the order is requested.
 *
 * paypal_create_order() and paypal_capture_payment() answer 404 to everything but a POST,
 * and CodeIgniter's CSRF filter answers 403 to a POST without the token. paypal.js has to
 * send both, or PayPal's createOrder() callback gets an HTML error page and the buttons
 * never open a checkout. The request subprocess runs with CSRF_PROTECTION=false by default,
 * so these tests switch it on: that is how a production install behaves.
 */
#[Group('security')]
class PaypalGuestButtonsTest extends AbstractTestCase
{
    use PerformsCsrfProtectedRequests;

    private string $urlKey;

    private int $invoiceId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsGuest();
        $this->enableCsrfProtection();

        foreach ([
            'gateway_paypal_enabled'        => '1',
            'gateway_paypal_clientId'       => 'test-client-id',
            'gateway_paypal_currency'       => 'EUR',
            'gateway_paypal_payment_method' => '0',
        ] as $key => $value) {
            $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => $key, 'setting_value' => $value]);
        }

        $clientId        = $this->seedClient();
        $this->invoiceId = $this->seedInvoice($clientId, [
            'invoice_url_key'   => $this->urlKey = 'paypal-buttons-' . bin2hex(random_bytes(4)),
            'invoice_status_id' => 2,
            'payment_method'    => 0,
        ], ['invoice_balance' => '50.00', 'invoice_total' => '50.00']);
    }

    #[Test]
    public function it_hands_the_script_the_csrf_pair_and_the_order_urls_it_has_to_post_to(): void
    {
        /* Act */
        $response = $this->get('/guest/payment_information/form/' . $this->urlKey . '/paypal');

        /* Assert: the page the buttons live on carries what a POST needs */
        $this->assertResponseStatusCode($response, 200);
        $this->assertResponseBodyContains($response, 'window.PayPalConfig');
        $this->assertResponseBodyContains($response, 'csrfTokenName: "_ip_csrf"');
        $this->assertResponseBodyContains($response, 'paypal_create_order\/' . $this->urlKey);
        $this->assertResponseBodyContains($response, 'paypal_capture_payment\/');
        $this->assertResponseBodyContains($response, 'js/paypal.js');
    }

    #[Test]
    public function it_creates_the_order_for_a_post_that_carries_the_csrf_token(): void
    {
        /* Arrange */
        $this->mockPaypal([
            $this->authResponse(),
            ['status' => 201, 'body' => json_encode(['id' => 'ORDER-POST-1', 'status' => 'CREATED'])],
        ]);

        /* Act */
        $response = $this->postWithValidCsrfToken('/guest/gateways/paypal/paypal_create_order/' . $this->urlKey);

        /* Assert: the positive control, the order of this invoice and nothing else */
        $this->assertResponseStatusCode($response, 200);
        $json = json_decode($response->body(), true);
        self::assertSame('ORDER-POST-1', $json['id'] ?? null);
        self::assertSame('CREATED', $json['status'] ?? null);
        self::assertArrayHasKey('csrf_token', $json);
    }

    #[Test]
    public function it_refuses_the_order_post_that_has_no_csrf_token_before_any_paypal_call(): void
    {
        /* Arrange: only authorize() is queued, a createOrder() call would fail loudly */
        $this->mockPaypal([$this->authResponse()]);
        $before = $this->databaseCount('ip_merchant_responses');

        /* Act */
        $response = $this->postWithoutCsrfToken('/guest/gateways/paypal/paypal_create_order/' . $this->urlKey);

        /* Assert: 403 from the CSRF filter, not the controller's 404, and nothing stored */
        $this->assertResponseStatusCode($response, 403);
        self::assertSame($before, $this->databaseCount('ip_merchant_responses'));
    }

    #[Test]
    public function it_answers_a_get_for_either_endpoint_with_a_404_and_stores_nothing(): void
    {
        /* Arrange */
        $before = $this->databaseCount('ip_merchant_responses');

        /* Act + Assert: the request shape the old script used */
        $this->assertResponseStatusCode($this->get('/guest/gateways/paypal/paypal_create_order/' . $this->urlKey), 404);
        $this->assertResponseStatusCode($this->get('/guest/gateways/paypal/paypal_capture_payment/ORDER-GET-1'), 404);
        self::assertSame($before, $this->databaseCount('ip_merchant_responses'));
        self::assertSame(0, $this->databaseCount('ip_payments'));
    }

    #[Test]
    public function it_has_a_script_that_posts_every_request_with_the_csrf_field(): void
    {
        /* Arrange: the property a request cannot show, the script's own calls */
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/resources/assets/core/js/paypal.js');

        /* Assert: no GET to an endpoint that answers 404 to it */
        self::assertDoesNotMatchRegularExpression('/method\s*:\s*[\'"]GET[\'"]/i', $script);

        /* Assert: one request helper, and it is a POST that carries the token */
        self::assertSame(1, substr_count($script, 'fetch('), 'Every request must go through the one helper that sets the method and the CSRF field.');
        self::assertMatchesRegularExpression('/method\s*:\s*[\'"]POST[\'"]/', $script);
        self::assertStringContainsString('csrfTokenName', $script);
        self::assertStringContainsString('csrfTokenValue', $script);
    }

    private function mockPaypal(array $responses): void
    {
        $this->withEnvironment(['PAYPAL_MOCK_RESPONSES' => json_encode($responses)]);
    }

    /**
     * @return array{status: int, body: string}
     */
    private function authResponse(): array
    {
        return ['status' => 200, 'body' => json_encode(['access_token' => 'fake-bearer-token'])];
    }
}
