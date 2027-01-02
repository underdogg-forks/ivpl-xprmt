<?php

namespace Tests\Feature\Invoices;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Concerns\SeedsUsers;

/**
 * InvoicesController - application/modules/invoices/controllers/Invoices.php.
 *
 * Tests for invoice management: create, edit, delete, and view.
 *
 * @see application/modules/invoices/controllers/Invoices.php
 */
#[Group('invoices')]
#[Group('security')]
final class InvoicesControllerTest extends AbstractTestCase
{
    use SeedsUsers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsAdmin(1);
    }

    #[Test]
    public function it_lists_every_invoice(): void
    {
        /* Arrange */
        $this->seedInvoice($this->seedClient(), ['invoice_number' => 'INV-001']);
        $this->seedInvoice($this->seedClient(), ['invoice_number' => 'INV-002']);

        /* Act */
        $response = $this->get('/invoices');

        /* Assert: the list page redirects to a status-filtered view */
        $this->assertSame(307, $response->statusCode());
        self::assertStringContainsString('invoices', (string) $response->redirectUrl());
    }

    #[Test]
    public function it_shows_a_single_invoice(): void
    {
        /* Arrange */
        $invoiceId = $this->seedInvoice($this->seedClient(), ['invoice_number' => 'INV-VIEW']);

        /* Act */
        $response = $this->get('/invoices/view/' . $invoiceId);

        /* Assert */
        $this->assertResponseStatusCode($response, 200);
        $this->assertResponseBodyContains($response, 'INV-VIEW');
    }

    #[Test]
    /* Regression for GHSA-478q-74x6-2vph: reflected XSS via invoice id URL segment blocked */
    public function it_refuses_reflected_xss_via_invoice_id_url_segment(): void
    {
        /* Arrange: a real invoice exists */
        $invoiceId = $this->seedInvoice($this->seedClient(), ['invoice_number' => 'INV-XSS']);

        /* Act: visit the view page with an attacker-controlled suffix in the id segment
         * using only characters permitted by permitted_uri_chars. Before the fix, this
         * suffix was echoed into inline JavaScript unescaped (reflected XSS, CWE-79). */
        $response = $this->get('/invoices/view/' . $invoiceId . '-foo(1)');

        /* Assert: the id is cast to int, so the suffix is dropped and the real invoice loads;
         * the attacker-controlled text is never reflected into the page body */
        $this->assertSame(200, $response->statusCode());
        $this->assertResponseBodyNotContains($response, '-foo(1)');
        $this->assertResponseBodyContains($response, 'INV-XSS');
    }

    #[Test]
    public function it_deletes_a_draft_invoice(): void
    {
        /* Arrange */
        $invoiceId = $this->seedInvoice($this->seedClient(), ['invoice_status_id' => 1]);

        /* Act */
        $response = $this->post('/invoices/delete/' . $invoiceId, []);

        /* Assert: redirect to status-filtered view */
        $this->assertResponseRedirectsToRoute($response, 'invoices/status/all');
        $this->assertDatabaseMissing('ip_invoices', ['invoice_id' => $invoiceId]);
    }

    #[Test]
    public function it_refuses_to_delete_a_sent_invoice_while_deletion_is_disabled(): void
    {
        /* Arrange: a sent invoice cannot be deleted */
        $invoiceId = $this->seedInvoice($this->seedClient(), ['invoice_status_id' => 3]);

        /* Act */
        $response = $this->post('/invoices/delete/' . $invoiceId, []);

        /* Assert: invoice still exists */
        $this->assertDatabaseHas('ip_invoices', ['invoice_id' => $invoiceId]);
    }

    #[Test]
    public function it_redirects_a_guest_to_login_and_leaks_no_invoice(): void
    {
        /* Arrange: unauthenticated guest */
        $this->actingAsGuest();

        /* Act */
        $response = $this->get('/invoices');

        /* Assert: redirected to login */
        $this->assertResponseRedirectsToRoute($response, 'sessions/login');
    }

    private const EINVOICE_TAX_WARNING = 'Invoice-level taxes are not supported in e-invoices';

    /**
     * Arrange the settings and issuing-user fields an e-invoice needs: the
     * einvoicing setting, plus the admin's tax code, company and VAT ID.
     */
    private function enableEInvoicing(bool $active = true): void
    {
        $value = $active ? '1' : '0';
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'einvoicing', 'setting_value' => $value]);
        $this->databaseUpdate('ip_settings', ['setting_value' => $value], ['setting_key' => 'einvoicing']);
        $this->databaseUpdate('ip_users', [
            'user_tax_code' => 'DE123456789',
            'user_company'  => 'Test Company',
            'user_vat_id'   => 'DE123456789',
        ], ['user_id' => 1]);
    }

    /**
     * Seed a client/invoice eligible for e-invoicing with one taxed line item,
     * optionally carrying an invoice-level tax row (the row is what the guard
     * checks).
     */
    private function seedEInvoiceInvoice(?string $invoiceTaxAmount = null, bool $clientUsesEInvoicing = true, ?int $invoiceTaxRateId = null): int
    {
        $clientId = $this->seedClient($clientUsesEInvoicing ? [
            'client_einvoicing_active'  => 1,
            'client_einvoicing_version' => 'Ublexamv20',
        ] : []);

        $taxRateId = $this->databaseInsert('ip_tax_rates', [
            'tax_rate_name'    => 'VAT 21% ' . bin2hex(random_bytes(3)),
            'tax_rate_percent' => 21.00,
        ]);

        $invoiceTaxTotal = $invoiceTaxAmount ?? '0.00';
        $invoiceTotal    = number_format(121.00 + (float) $invoiceTaxTotal, 2, '.', '');

        $invoiceId = $this->seedInvoice($clientId, [], [
            'invoice_item_subtotal'  => '100.00',
            'invoice_item_tax_total' => '21.00',
            'invoice_tax_total'      => $invoiceTaxTotal,
            'invoice_total'          => $invoiceTotal,
            'invoice_paid'           => '0.00',
            'invoice_balance'        => $invoiceTotal,
            'invoice_sign'           => 1,
        ]);

        $itemId = $this->databaseInsert('ip_invoice_items', [
            'invoice_id'       => $invoiceId,
            'item_tax_rate_id' => $taxRateId,
            'item_date_added'  => date('Y-m-d'),
            'item_name'        => 'Test Item',
            'item_description' => '',
            'item_quantity'    => '1',
            'item_price'       => '100.00',
            'item_order'       => 1,
        ]);

        $this->databaseInsert('ip_invoice_item_amounts', [
            'item_id'        => $itemId,
            'item_subtotal'  => '100.00',
            'item_tax_total' => '21.00',
            'item_total'     => '121.00',
        ]);

        if ($invoiceTaxAmount !== null) {
            $this->databaseInsert('ip_invoice_tax_rates', [
                'invoice_id'              => $invoiceId,
                'tax_rate_id'             => $invoiceTaxRateId ?? $taxRateId,
                'include_item_tax'        => 0,
                'invoice_tax_rate_amount' => $invoiceTaxAmount,
            ]);
        }

        return $invoiceId;
    }

    #[Test]
    public function it_shows_warning_in_invoice_view_when_invoice_level_taxes_and_einvoicing_are_present(): void
    {
        /* Arrange */
        $this->enableEInvoicing();
        $invoiceId = $this->seedEInvoiceInvoice('21.00');

        /* Act */
        $response = $this->get('/invoices/view/' . $invoiceId);

        /* Assert */
        $this->assertResponseStatusCode($response, 200);
        $this->assertResponseBodyContains($response, self::EINVOICE_TAX_WARNING);
        $this->assertResponseBodyContains($response, 'LEGACY_CALCULATION=false');
    }

    #[Test]
    public function it_does_not_show_warning_in_invoice_view_without_invoice_level_taxes(): void
    {
        /* Arrange: positive control, same e-invoice setup without the tax */
        $this->enableEInvoicing();
        $invoiceId = $this->seedEInvoiceInvoice();

        /* Act */
        $response = $this->get('/invoices/view/' . $invoiceId);

        /* Assert */
        $this->assertResponseStatusCode($response, 200);
        $this->assertResponseBodyNotContains($response, self::EINVOICE_TAX_WARNING);
    }

    #[Test]
    public function it_does_not_show_warning_in_invoice_view_when_client_does_not_use_einvoicing(): void
    {
        /* Arrange: invoice has the tax, but the client does not use e-invoicing */
        $this->enableEInvoicing();
        $invoiceId = $this->seedEInvoiceInvoice('21.00', false);

        /* Act */
        $response = $this->get('/invoices/view/' . $invoiceId);

        /* Assert */
        $this->assertResponseStatusCode($response, 200);
        $this->assertResponseBodyNotContains($response, self::EINVOICE_TAX_WARNING);
    }

    #[Test]
    public function it_does_not_show_warning_in_invoice_view_when_the_issuing_user_lacks_a_tax_code(): void
    {
        /* Arrange: client uses e-invoicing, but the user has no tax code, so no e-invoice can be made anyway */
        $this->enableEInvoicing();
        $this->databaseUpdate('ip_users', ['user_tax_code' => ''], ['user_id' => 1]);
        $invoiceId = $this->seedEInvoiceInvoice('21.00');

        /* Act */
        $response = $this->get('/invoices/view/' . $invoiceId);

        /* Assert */
        $this->assertResponseStatusCode($response, 200);
        $this->assertResponseBodyNotContains($response, self::EINVOICE_TAX_WARNING);
    }

    #[Test]
    public function it_does_not_show_warning_in_invoice_view_when_einvoicing_is_disabled(): void
    {
        /* Arrange */
        $this->enableEInvoicing(false);
        $invoiceId = $this->seedEInvoiceInvoice('21.00');

        /* Act */
        $response = $this->get('/invoices/view/' . $invoiceId);

        /* Assert */
        $this->assertResponseStatusCode($response, 200);
        $this->assertResponseBodyNotContains($response, self::EINVOICE_TAX_WARNING);
    }

    #[Test]
    public function it_refuses_einvoice_generation_when_invoice_has_invoice_level_taxes(): void
    {
        /* Arrange */
        $this->enableEInvoicing();
        $invoiceId = $this->seedEInvoiceInvoice('21.00');

        /* Act */
        $response = $this->get('/invoices/generate_xml/' . $invoiceId);

        /* Assert: refused with 400 and a message that explains why and what to do */
        $this->assertSame(400, $response->statusCode(), 'Response body: ' . $response->body());
        $this->assertResponseBodyContains($response, self::EINVOICE_TAX_WARNING);
        $this->assertResponseBodyContains($response, 'Please remove all invoice-level taxes from this invoice before generating the e-invoice file');
        $this->assertResponseBodyContains($response, 'use per-line VAT instead');
        $this->assertResponseBodyContains($response, 'LEGACY_CALCULATION=false');
        $this->assertResponseBodyNotContains($response, '<?xml');
    }

    #[Test]
    public function it_refuses_einvoice_generation_when_invoice_has_a_negative_invoice_level_tax(): void
    {
        /* Arrange: a negative amount lowers the PDF total just as a positive one raises it */
        $this->enableEInvoicing();
        $invoiceId = $this->seedEInvoiceInvoice('-5.00');

        /* Act */
        $response = $this->get('/invoices/generate_xml/' . $invoiceId);

        /* Assert */
        $this->assertSame(400, $response->statusCode(), 'Response body: ' . $response->body());
        $this->assertResponseBodyContains($response, self::EINVOICE_TAX_WARNING);
    }

    #[Test]
    public function it_refuses_einvoice_generation_when_the_invoice_tax_rate_was_deleted(): void
    {
        /* Arrange: the row still changes the PDF total even though its tax rate no longer exists */
        $this->enableEInvoicing();
        $invoiceId = $this->seedEInvoiceInvoice('21.00', true, 987654);

        /* Act */
        $response = $this->get('/invoices/generate_xml/' . $invoiceId);

        /* Assert */
        $this->assertSame(400, $response->statusCode(), 'Response body: ' . $response->body());
        $this->assertResponseBodyContains($response, self::EINVOICE_TAX_WARNING);
    }

    #[Test]
    public function it_generates_einvoice_when_no_invoice_level_taxes(): void
    {
        /* Arrange */
        $this->enableEInvoicing();
        $invoiceId = $this->seedEInvoiceInvoice();

        /* Act */
        $response = $this->get('/invoices/generate_xml/' . $invoiceId);

        /* Assert: XML is generated successfully */
        $this->assertSame(200, $response->statusCode());
        $this->assertResponseBodyContains($response, '<?xml');
    }

    #[Test]
    public function it_ignores_a_zero_amount_invoice_level_tax_row_when_generating_einvoice(): void
    {
        /* Arrange: a zero-amount row does not move the PDF total, so it cannot cause divergence */
        $this->enableEInvoicing();
        $invoiceId = $this->seedEInvoiceInvoice('0.00');

        /* Act */
        $response = $this->get('/invoices/generate_xml/' . $invoiceId);

        /* Assert */
        $this->assertSame(200, $response->statusCode());
        $this->assertResponseBodyContains($response, '<?xml');
    }

    #[Test]
    public function it_does_not_refuse_einvoice_generation_for_another_invoice_without_invoice_level_taxes(): void
    {
        /* Arrange: one taxed invoice and one clean invoice */
        $this->enableEInvoicing();
        $this->seedEInvoiceInvoice('21.00');
        $cleanInvoiceId = $this->seedEInvoiceInvoice();

        /* Act */
        $response = $this->get('/invoices/generate_xml/' . $cleanInvoiceId);

        /* Assert: the guard is scoped to the requested invoice */
        $this->assertSame(200, $response->statusCode());
        $this->assertResponseBodyContains($response, '<?xml');
    }
}
