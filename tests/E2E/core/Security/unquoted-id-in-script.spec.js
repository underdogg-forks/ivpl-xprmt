/**
 * Mirrors tests/Feature/Core/Security/UnquotedIdInScriptTest.php: a record id taken from the URL or the request
 * body is printed into inline JavaScript and HTML attributes as a plain integer, never as the raw value.
 * `ipauditmarker` is an undefined name; it only proves the value would have been evaluated as code.
 */

import { test, expect } from '../../test.js';
import { postForm } from '../../support/http.js';
import { seedInvoiceRow } from '../../support/invoices.js';
import { seedClientRow, seedQuote, seedQuoteSettings } from '../../support/quotes.js';

const XHR = { 'X-Requested-With': 'XMLHttpRequest' };
const PHP_ERRORS = /A PHP Error was encountered|Fatal error|<b>(Warning|Notice|Deprecated)<\/b>/;

/* The modal endpoints take the id from the request body, so a cast in view() never reaches them. */
const MODALS_THAT_PRINT_A_POSTED_ID = [
  ['copy invoice', '/invoices/ajax/modal_copy_invoice', 'invoice', (id) => `invoice_id: ${id},`],
  ['create credit', '/invoices/ajax/modal_create_credit', 'invoice', (id) => `invoice_id: ${id},`],
  ['create recurring', '/invoices/ajax/modal_create_recurring', 'invoice', (id) => `invoice_id: ${id},`],
  ['change invoice user', '/invoices/ajax/modal_change_user', 'invoice', (id) => `id="invoice_id" value="${id}"`],
  ['change invoice client', '/invoices/ajax/modal_change_client', 'invoice', (id) => `id="invoice_id" value="${id}"`],
  ['add payment', '/payments/ajax/modal_add_payment', 'invoice', (id) => `id="invoice_id" value="${id}"`],
  ['copy quote', '/quotes/ajax/modal_copy_quote', 'quote', (id) => `quote_id: ${id},`],
  ['change quote user', '/quotes/ajax/modal_change_user', 'quote', (id) => `id="quote_id" value="${id}"`],
  ['change quote client', '/quotes/ajax/modal_change_client', 'quote', (id) => `id="quote_id" value="${id}"`],
];

test.describe('Unquoted id in script — view pages', () => {
  test('it does not write the raw invoice id segment into the page script', async ({ page }) => {
    /* Arrange */
    const invoiceId = seedInvoiceRow(seedClientRow(), { invoice_number: 'script-inv' });

    /* Act */
    const response = await page.request.get(`/invoices/view/${invoiceId}-ipauditmarker(1)`);
    const html = await response.text();

    /* Assert: the real invoice still renders (MySQL's numeric-prefix comparison still matches it), but the id
     * written into every inline script is the plain integer, not the attacker's expression */
    expect(response.status()).toBe(200);
    expect(html).toContain('script-inv');
    expect(html).not.toContain('ipauditmarker');
    expect(html).toContain(`invoice_id: ${invoiceId}`);
  });

  test('it does not write the raw quote id segment into the page script', async ({ page }) => {
    /* Arrange */
    seedQuoteSettings();
    const quoteId = seedQuote(seedClientRow(), { quote_number: 'script-quo' });

    /* Act */
    const response = await page.request.get(`/quotes/view/${quoteId}-ipauditmarker(1)`);
    const html = await response.text();

    /* Assert */
    expect(response.status()).toBe(200);
    expect(html).toContain('script-quo');
    expect(html).not.toContain('ipauditmarker');
  });
});

test.describe('Unquoted id in script — modals', () => {
  for (const [label, uri, type, expected] of MODALS_THAT_PRINT_A_POSTED_ID) {
    test(`it prints only the integer part of a posted id in a modal (${label})`, async ({ page }) => {
      /* Arrange */
      seedQuoteSettings();
      const clientId = seedClientRow();
      const id = type === 'invoice' ? seedInvoiceRow(clientId) : seedQuote(clientId);
      const form = (postedId) => ({ [`${type}_id`]: postedId, client_id: String(clientId), user_id: '1' });

      /* Act: once breaking out of script, once breaking out of an HTML attribute */
      const script = await page.request.post(uri, { headers: XHR, form: form(`${id}-ipauditmarker(1)`) });
      const attribute = await page.request.post(uri, { headers: XHR, form: form(`${id}" data-ipauditmarker="1`) });

      /* Assert */
      for (const response of [script, attribute]) {
        const html = await response.text();
        expect(response.status()).toBe(200);
        expect(html).not.toMatch(PHP_ERRORS);
        expect(html).not.toContain('ipauditmarker');
        expect(html).toContain(expected(id));
      }
    });
  }

  test('it prints only the integer part of the quote id segment in the quote to invoice modal', async ({ page }) => {
    /* Arrange */
    seedQuoteSettings();
    const quoteId = seedQuote(seedClientRow());

    /* Act */
    const response = await page.request.get(`/quotes/ajax/modal_quote_to_invoice/${quoteId}-ipauditmarker(1)`, { headers: XHR });
    const html = await response.text();

    /* Assert */
    expect(response.status()).toBe(200);
    expect(html).not.toContain('ipauditmarker');
    expect(html).toContain(`quote_id: ${quoteId},`);
  });
});

test.describe('Unquoted id in script — custom field form', () => {
  test('it keeps a posted custom field location out of the form script', async ({ page }) => {
    /* Arrange + Act: an empty label fails validation, so the form is shown again with the posted values */
    const response = await postForm(page, '/custom_fields/form', {
      custom_field_table: 'ip_client_custom',
      custom_field_type: 'TEXT',
      custom_field_label: '',
      custom_field_location: '0);ipauditmarker(1',
      btn_submit: '1',
    });
    const html = await response.text();

    /* Assert */
    expect(response.status()).toBe(200);
    expect(html).not.toContain('ipauditmarker');
    expect(html).toContain('updatePositions(optionIndex, 0);');
  });
});
