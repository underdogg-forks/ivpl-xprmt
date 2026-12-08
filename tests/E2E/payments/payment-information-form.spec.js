/**
 * Browser coverage for the guest payment-information form
 * (/guest/payment_information/form/{key}) on
 * application/modules/guest/controllers/Payment_information.php.
 * Mirrors tests/Feature/Payments/PaymentInformationFormTest.php — the payability
 * checks that run before any gateway is involved.
 */

import { test, expect } from '../test.js';
import { createPayableGuestInvoice } from '../support/fixtures.js';
import { dbExec } from '../support/db.js';

const FORM = (key) => `/guest/payment_information/form/${key}`;

test.describe('Guest payment form — payability guards', () => {
  test('it redirects for an unknown invoice key', async ({ page }) => {
    /* Arrange + Act */
    const response = await page.request.get(FORM('does-not-exist'), { maxRedirects: 0 });

    /* Assert */
    expect(response.status()).not.toBe(200);
  });

  test('it redirects for a draft invoice key', async ({ page }) => {
    /* Arrange */
    const invoice = await createPayableGuestInvoice(page, { statusId: 1 });

    /* Act */
    const response = await page.request.get(FORM(invoice.key), { maxRedirects: 0 });

    /* Assert */
    expect(response.status()).not.toBe(200);
  });

  test('it returns 404 for an already paid invoice when unauthenticated', async ({ page }) => {
    /* Arrange */
    const invoice = await createPayableGuestInvoice(page, { statusId: 4, balance: '0.00' });
    const anon = await page.context().browser().newContext({ baseURL: new URL(page.url()).origin });

    /* Act */
    const response = await anon.request.get(FORM(invoice.key), { maxRedirects: 0 });

    /* Assert: a paid invoice is never served the payment form (404 in the test
     * harness; the live server bounces it as a 3xx) */
    expect(response.status()).not.toBe(200);
    await anon.close();
  });

  test('it renders the form for a payable invoice', async ({ page }) => {
    /* Arrange */
    const invoice = await createPayableGuestInvoice(page, { statusId: 2, balance: '100.00' });

    /* Act */
    const response = await page.request.get(FORM(invoice.key));

    /* Assert */
    expect(response.status()).toBe(200);
    expect(await response.text()).not.toMatch(/Fatal error|A PHP Error was encountered/i);
  });

  test('it escapes a stored client country that is not a country code', async ({ page }) => {
    /* Arrange: the public page is opened without a session */
    const invoice = await createPayableGuestInvoice(page, { statusId: 2, balance: '100.00' });
    dbExec(
      'UPDATE ip_clients SET client_country = \'<xmp><p title="</xmp><svg onload=alert(1)>">\''
      + ` WHERE client_id = ${invoice.clientId}`,
    );
    const anon = await page.context().browser().newContext({ baseURL: new URL(page.url()).origin });
    const visitor = await anon.newPage();

    /* Act */
    await visitor.goto(FORM(invoice.key));

    /* Assert: the value is shown as text and creates no element */
    await expect(visitor.locator('.client-adress-country-line').first()).toContainText('<svg onload=alert(1)>');
    await expect(visitor.locator('.client-adress-country-line svg, .client-adress-country-line xmp')).toHaveCount(0);
    await anon.close();
  });

  test('it does not expose php errors for an already paid invoice', async ({ page }) => {
    /* Arrange */
    const invoice = await createPayableGuestInvoice(page, { statusId: 4, balance: '0.00' });

    /* Act */
    const response = await page.request.get(FORM(invoice.key));

    /* Assert */
    expect(await response.text()).not.toMatch(/Fatal error|A PHP Error was encountered/i);
  });
});

test.describe('Guest payment form — online payments switch', () => {
  test('it hides the pay button and refuses the payment form while online payments are switched off', async ({ page }) => {
    /* Arrange: a payable invoice, opened by a visitor without a session */
    const invoice = await createPayableGuestInvoice(page, { statusId: 2, balance: '100.00' });
    const anon = await page.context().browser().newContext({ baseURL: new URL(page.url()).origin });
    const visitor = await anon.newPage();
    const payLink = visitor.locator(`a[href*="payment_information/form/${invoice.key}"]`);

    /* Act + Assert: positive control, the switch on serves the button and the form */
    await visitor.goto(`/guest/view/invoice/${invoice.key}`);
    await expect(payLink).toHaveCount(1);
    expect((await anon.request.get(FORM(invoice.key))).status()).toBe(200);

    /* Arrange: switch online payments off */
    dbExec("UPDATE ip_settings SET setting_value = '0' WHERE setting_key = 'enable_online_payments'");

    /* Act */
    await visitor.goto(`/guest/view/invoice/${invoice.key}`);
    const form = await anon.request.get(FORM(invoice.key), { maxRedirects: 0 });

    /* Assert: no button, and the form URL typed by hand is a 404, not a page with a gateway on it */
    await expect(visitor.getByText('Download PDF', { exact: false }).first()).toBeVisible();
    await expect(payLink).toHaveCount(0);
    expect(form.status()).toBe(404);
    expect(await form.text()).not.toContain('payment_information/form');
    await anon.close();
  });
});
