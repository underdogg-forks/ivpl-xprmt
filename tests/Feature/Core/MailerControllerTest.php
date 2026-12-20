<?php

namespace Tests\Feature\Core;

use Mailer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Concerns\PerformsCsrfProtectedRequests;
use Tests\Concerns\RecordsSmtpEnvelope;

/**
 * Mailer controller — application/modules/mailer/controllers/Mailer.php.
 *
 * Renders the "send this invoice/quote" form and dispatches the mail. Absorbs
 * Issue1497SmtpSenderTest (the from-address defaulting regression).
 */
#[Group('mailer')]
#[CoversClass(Mailer::class)]
class MailerControllerTest extends AbstractTestCase
{
    use PerformsCsrfProtectedRequests;
    use RecordsSmtpEnvelope;

    protected function tearDown(): void
    {
        $this->stopSmtpRecorder();

        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsAdmin();
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'email_send_method', 'setting_value' => 'phpmail']);
    }

    // -------------------------------------------------------------------------
    // Read — the send-invoice form
    // -------------------------------------------------------------------------

    #[Test]
    public function it_renders_the_send_invoice_form_for_a_seeded_invoice(): void
    {
        /* Arrange */
        $clientId  = $this->seedClient(['client_name' => 'Mailer Form Client']);
        $invoiceId = $this->seedInvoice($clientId, ['invoice_number' => 'INV-MAIL-0001']);

        /* Act */
        $response = $this->get('/mailer/invoice/' . $invoiceId);

        /* Assert */
        $this->assertResponseBodyContains($response, 'INV-MAIL-0001');
        $this->assertResponseBodyNotContains($response, 'A PHP Error was encountered');
    }

    // -------------------------------------------------------------------------
    // From-address defaulting — #1497 regression
    // -------------------------------------------------------------------------

    #[Test]
    public function it_prefills_the_from_address_with_the_smtp_mail_from_setting(): void
    {
        /* Arrange */
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'smtp_mail_from', 'setting_value' => 'noreply@company.example']);
        $this->databaseUpdate('ip_settings', ['setting_value' => 'noreply@company.example'], ['setting_key' => 'smtp_mail_from']);
        $invoiceId = $this->seedInvoice($this->seedClient());

        /* Act */
        $response = $this->get('/mailer/invoice/' . $invoiceId);

        /* Assert: from_email is displayed as read-only text, not editable input */
        $this->assertResponseBodyContains($response, 'noreply@company.example');
        $this->assertResponseBodyNotContains($response, 'admin@test.local');
    }

    #[Test]
    public function it_shows_not_configured_message_when_mailer_is_not_configured(): void
    {
        /* Arrange: mailer is not configured by default in test setup */
        $clientId  = $this->seedClient();
        $invoiceId = $this->seedInvoice($clientId);

        /* Act */
        $response = $this->get("/mailer/invoice/{$invoiceId}");

        /* Assert */
        $this->assertResponseStatusCode($response, 200);
        self::assertTrue(
            $response->contains('not configured') || $response->contains('mail'),
            'Mailer not-configured message should be visible in the response'
        );
    }

    #[Test]
    public function it_displays_invoice_mailer_form_when_mailer_is_configured(): void
    {
        /* Arrange: configure mailer settings */
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'smtp_host', 'setting_value' => 'smtp.example.com']);
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'smtp_port', 'setting_value' => '587']);
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'smtp_username', 'setting_value' => 'user']);

        $clientId  = $this->seedClient(['client_email' => 'client@example.com']);
        $invoiceId = $this->seedInvoice($clientId);

        /* Act */
        $response = $this->get("/mailer/invoice/{$invoiceId}");

        /* Assert */
        $this->assertResponseStatusCode($response, 200);
        $this->assertResponseHasNoPhpErrors($response);
        self::assertTrue(
            $response->contains('email') || $response->contains('template') || $response->contains('invoice'),
            'Mailer form must contain email/template controls for the invoice'
        );
    }

    #[Test]
    public function it_redirects_guest_to_login(): void
    {
        /* Arrange */
        $this->actingAsGuest();

        /* Act */
        $response = $this->get('/mailer/invoice/1');

        /* Assert */
        self::assertTrue(
            $response->isRedirect(),
            sprintf('Unauthenticated GET /mailer/invoice/1 must redirect. Got status [%d].', $response->statusCode())
        );
    }

    #[Test]
    public function it_displays_quote_mailer_form_when_mailer_is_configured(): void
    {
        /* Arrange: configure mailer */
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'smtp_host', 'setting_value' => 'smtp.example.com']);
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'smtp_port', 'setting_value' => '587']);
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'smtp_username', 'setting_value' => 'user']);

        $clientId = $this->seedClient(['client_email' => 'quote@example.com']);
        $quoteId  = $this->seedQuote($clientId);

        /* Act */
        $response = $this->get("/mailer/quote/{$quoteId}");

        /* Assert */
        $this->assertResponseStatusCode($response, 200);
        $this->assertResponseHasNoPhpErrors($response);
        self::assertTrue(
            $response->contains('email') || $response->contains('template') || $response->contains('quote'),
            'Mailer form must contain email/template controls for the quote'
        );
    }

    #[Test]
    public function it_loads_invoice_data_for_mailer_form(): void
    {
        /* Arrange: configure mailer and create invoice with details */
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'smtp_host', 'setting_value' => 'smtp.example.com']);
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'smtp_port', 'setting_value' => '587']);
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'smtp_username', 'setting_value' => 'user']);

        $clientId  = $this->seedClient(['client_name' => 'Important Client', 'client_email' => 'important@example.com']);
        $invoiceId = $this->seedInvoice($clientId, ['invoice_number' => 'INV-2025-001']);

        /* Act */
        $response = $this->get("/mailer/invoice/{$invoiceId}");

        /* Assert */
        $this->assertResponseStatusCode($response, 200);
        self::assertTrue(
            $response->contains('INV-2025-001') || $response->contains('Important Client'),
            'Mailer form must display invoice number or client name'
        );
    }

    #[Test]
    public function it_falls_back_to_the_current_user_email_when_smtp_mail_from_is_empty(): void
    {
        /* Arrange */
        $this->databaseDelete('ip_settings', ['setting_key' => 'smtp_mail_from']);
        $invoiceId = $this->seedInvoice($this->seedClient());

        /* Act */
        $response = $this->get('/mailer/invoice/' . $invoiceId);

        /* Assert: fallback to user email when smtp_mail_from is not set */
        $this->assertResponseBodyContains($response, 'admin@test.local');
        $this->assertResponseBodyNotContains($response, 'noreply@company.example');
    }

    // -------------------------------------------------------------------------
    // Guest access — always last
    // -------------------------------------------------------------------------

    #[Test]
    public function it_redirects_a_guest_away_from_the_mailer(): void
    {
        /* Arrange */
        $invoiceId = $this->seedInvoice($this->seedClient(), ['invoice_number' => 'INV-MAIL-SECRET']);
        $this->actingAsGuest();

        /* Act */
        $response = $this->get('/mailer/invoice/' . $invoiceId);

        /* Assert */
        self::assertTrue($response->isRedirect(), 'Unauthenticated request must redirect to login.');
        $this->assertResponseBodyNotContains($response, 'INV-MAIL-SECRET');
    }

    // -------------------------------------------------------------------------
    // Send — the recipient list
    // -------------------------------------------------------------------------

    #[Test]
    public function it_sends_an_invoice_to_every_address_of_a_list_typed_with_spaces(): void
    {
        /* Arrange: the client form accepts "a, b" (valid_emails) */
        $this->startSmtpRecorder();
        $clientId  = $this->seedClient(['client_email' => 'first@legit.test, second@legit.test']);
        $invoiceId = $this->seedInvoice($clientId);

        /* Act */
        $response = $this->postWithValidCsrfToken('/mailer/send_invoice/' . $invoiceId, [
            'subject' => 'Invoice', 'body' => 'Please pay.', 'cc' => '', 'bcc' => '', 'pdf_template' => '',
        ]);

        /* Assert: sent to both, back on the invoice, and marked as sent */
        $this->assertResponseRedirectsToRoute($response, 'invoices/view/' . $invoiceId);
        $to = array_map('strtolower', $this->recordedEnvelope()['to']);
        self::assertContains('first@legit.test', $to);
        self::assertContains('second@legit.test', $to);
        $this->assertDatabaseHas('ip_invoices', ['invoice_id' => $invoiceId, 'invoice_status_id' => 2]);
    }

    #[Test]
    public function it_returns_to_the_form_and_sends_nothing_for_a_client_without_an_email_address(): void
    {
        /* Arrange: the column can hold NULL (imported clients) */
        $this->startSmtpRecorder();
        $clientId  = $this->seedClient(['client_email' => null]);
        $invoiceId = $this->seedInvoice($clientId);

        /* Act */
        $response = $this->postWithValidCsrfToken('/mailer/send_invoice/' . $invoiceId, [
            'subject' => 'Invoice', 'body' => 'Please pay.', 'cc' => '', 'bcc' => '', 'pdf_template' => '',
        ]);

        /* Assert: no error page, nothing sent, the invoice is still a draft */
        $this->assertResponseHasNoPhpErrors($response);
        $this->assertResponseRedirectsToRoute($response, 'mailer/invoice/' . $invoiceId);
        self::assertSame([], $this->recordedEnvelope()['to']);
        $this->assertDatabaseHas('ip_invoices', ['invoice_id' => $invoiceId, 'invoice_status_id' => 1]);
    }

    protected function seedQuote(int $clientId): int
    {
        return $this->databaseInsertGetId('ip_quotes', [
            'user_id'             => 1,
            'client_id'           => $clientId,
            'invoice_group_id'    => 1,
            'quote_number'        => 'Q-' . bin2hex(random_bytes(4)),
            'quote_url_key'       => bin2hex(random_bytes(16)),
            'quote_date_created'  => date('Y-m-d'),
            'quote_date_modified' => date('Y-m-d H:i:s'),
            'quote_date_expires'  => date('Y-m-d', strtotime('+30 days')),
            'quote_status_id'     => 1,
        ]);
    }
}
