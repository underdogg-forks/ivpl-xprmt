/**
 * Browser-side mirror of tests/Feature/Core/Security/JavascriptStringContextEscapingTest.php (GHSA-2849-wpq6-pq9g):
 * values fed by the request or by settings that land inside a JavaScript string are encoded with json_encode and the
 * hex flags; a quote must reach the page encoded, never raw.
 */

import { test, expect } from '../../test.js';
import { dbExec } from '../../support/db.js';
import { uniq } from '../../support/fixtures.js';
import { seedInvoiceRow } from '../../support/invoices.js';
import { seedClientRow, setSetting } from '../../support/quotes.js';

const XHR = { 'X-Requested-With': 'XMLHttpRequest' };

test.describe('JavaScript string context — guest payment page', () => {
  test.use({ storageState: { cookies: [], origins: [] } });

  test('it encodes the public key in the stripe checkout script', async ({ page }) => {
    /* Arrange: the key is a setting, an administrator-controlled value that lands inside a JavaScript string */
    setSetting('enable_online_payments', '1');
    setSetting('gateway_stripe_enabled', '1');
    setSetting('gateway_stripe_payment_method', '1');
    setSetting('gateway_stripe_apiKeyPublic', "pk_test_ab'cd");
    const urlKey = uniq('urlkey').toLowerCase();
    const invoiceId = seedInvoiceRow(seedClientRow(), { invoice_url_key: urlKey, invoice_status_id: 2 });
    dbExec(`UPDATE ip_invoice_amounts SET invoice_total = 50, invoice_balance = 50 WHERE invoice_id = ${invoiceId}`);

    /* Act */
    const response = await page.request.get(`/guest/payment_information/form/${urlKey}/stripe`);
    const body = await response.text();

    /* Assert: the raw quote never ends a JavaScript string, the encoded one is there */
    expect(response.status()).toBe(200);
    expect(body).not.toContain("pk_test_ab'cd");
    expect(body).toContain('pk_test_ab\\u0027cd');
  });
});

test.describe('JavaScript string context — user client modal', () => {
  test('it encodes the user id in the user client modal', async ({ page }) => {
    /* Arrange + Act: the administrator's own id, a digit string, as the real page requests it */
    const response = await page.request.get('/users/ajax/modal_add_user_client/1', { headers: XHR });
    const body = await response.text();

    /* Assert: emitted as an encoded JSON string, not inside single quotes */
    expect(response.status()).toBe(200);
    expect(body).not.toContain("user_id: '1'");
    expect(body).toContain('user_id: "1"');
  });

  test('it refuses a hostile user id for the user client modal and does not echo it', async ({ page }) => {
    /* Arrange + Act */
    const response = await page.request.get('/users/ajax/modal_add_user_client/ab%27cd', { headers: XHR });
    const body = await response.text();

    /* Assert: the id guard refuses before any view is rendered */
    expect(response.status()).toBe(403);
    expect(body).not.toContain("ab'cd");
    expect(body).not.toContain('user_id:');
  });
});
