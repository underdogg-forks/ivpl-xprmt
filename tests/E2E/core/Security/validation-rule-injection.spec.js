/**
 * Browser coverage for the validation-rule injection fix on invoices/ajax/save and quotes/ajax/save.
 * Mirrors tests/Feature/Core/Security/ValidationRuleInjectionTest.php — the posted invoice_id / quote_id used
 * to be concatenated into `is_unique[ip_invoices.invoice_number.invoice_id.<id>]`, so `<id>]|strtoupper|trim[`
 * made CodeIgniter's Form_validation call strtoupper() on the submitted number (CWE-94). strtoupper is a
 * harmless stand-in: an upper-cased stored number proves an attacker-named function ran.
 */

import { test, expect } from '../../test.js';
import { invoiceRow, saveItems, seedInvoiceRow, seedInvoiceSettings } from '../../support/invoices.js';
import { quoteRow, savePayload, seedClientRow, seedQuote, seedQuoteSettings } from '../../support/quotes.js';

const XHR = { 'X-Requested-With': 'XMLHttpRequest' };
const INJECTION = ']|strtoupper|trim[';

test.describe('Validation rule injection — invoices/ajax/save', () => {
  test.beforeEach(() => seedInvoiceSettings());

  test('it does not let the posted invoice id inject an extra validation rule', async ({ page }) => {
    /* Arrange: a real invoice so is_unique's companion id lookup has a row to compare against */
    const invoiceId = seedInvoiceRow(seedClientRow(), { invoice_number: 'baseline' });

    /* Act: the id breaks out of the is_unique[...] rule and appends a harmless function call */
    const json = await saveItems(page, invoiceId, [], { invoice_id: `${invoiceId}${INJECTION}`, invoice_number: 'injected-marker' });

    /* Assert: the (int) cast reads this as a plain update of the invoice, stored exactly as submitted */
    const stored = invoiceRow(invoiceId).invoice_number;
    expect(json.success, JSON.stringify(json)).toBe(1);
    expect(stored, 'a function named by the attacker must not run on the posted field value').not.toBe('INJECTED-MARKER');
    expect(stored).toBe('injected-marker');
  });
});

test.describe('Validation rule injection — quotes/ajax/save', () => {
  test.beforeEach(() => seedQuoteSettings());

  test('it does not let the posted quote id inject an extra validation rule', async ({ page }) => {
    /* Arrange */
    const quoteId = seedQuote(seedClientRow(), { quote_number: 'qbaseline' });
    const form = { ...savePayload(quoteId), quote_id: `${quoteId}${INJECTION}`, quote_number: 'qinjected-marker' };

    /* Act */
    const json = await (await page.request.post('/quotes/ajax/save', { headers: XHR, form })).json();

    /* Assert: same reasoning as the invoice test above */
    const stored = quoteRow(quoteId).quote_number;
    expect(json.success, JSON.stringify(json)).toBe(1);
    expect(stored, 'a function named by the attacker must not run on the posted field value').not.toBe('QINJECTED-MARKER');
    expect(stored).toBe('qinjected-marker');
  });
});
