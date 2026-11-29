/**
 * Browser-side mirror of tests/Feature/Payments/PaymentInformationDirectRouteTest.php (GHSA-2849-wpq6-pq9g):
 * Payment_information::form() validates the invoice, the balance and the enabled gateways and then renders the gateway
 * view. The gateway helpers themselves must not be routable, or a guest could request
 * /guest/payment_information/stripe/<anything> and get the gateway view with the configured publishable key / client id
 * even with online payments and the gateway disabled.
 */

import { test, expect } from '../test.js';
import { dbExec } from '../support/db.js';
import { uniq } from '../support/fixtures.js';
import { seedInvoiceRow } from '../support/invoices.js';
import { seedClientRow, setSetting } from '../support/quotes.js';

test.use({ storageState: { cookies: [], origins: [] } });

const STRIPE_KEY = 'pk_test_PUBLISHABLE_KEY_1234';
const PAYPAL_ID = 'PAYPAL_CLIENT_ID_5678';

const DIRECT_ROUTES = {
  stripe: ['stripe', STRIPE_KEY],
  paypal: ['paypal', PAYPAL_ID],
  'stripe, upper case': ['STRIPE', STRIPE_KEY],
  'paypal, mixed case': ['PayPal', PAYPAL_ID],
};

function gateways({ online, stripe, paypal }) {
  setSetting('enable_online_payments', online);
  setSetting('gateway_stripe_enabled', stripe);
  setSetting('gateway_paypal_enabled', paypal);
}

/** A sent invoice with a balance of 50.00; returns its url key. */
function payableInvoice() {
  const urlKey = uniq('paykey').toLowerCase().padEnd(32, '0');
  const invoiceId = seedInvoiceRow(seedClientRow(), { invoice_url_key: urlKey, invoice_status_id: 2 });
  dbExec(`UPDATE ip_invoice_amounts SET invoice_total = 50, invoice_balance = 50 WHERE invoice_id = ${invoiceId}`);

  return urlKey;
}

test.beforeEach(() => {
  setSetting('gateway_stripe_apiKeyPublic', STRIPE_KEY);
  setSetting('gateway_paypal_clientId', PAYPAL_ID);
  // form() offers a gateway only when the invoice's payment method (seedInvoiceRow: 1) matches the gateway's
  setSetting('gateway_stripe_payment_method', '1');
  setSetting('gateway_paypal_payment_method', '1');
});

test.describe('Payment information — gateway helpers are not routes', () => {
  for (const [label, [segment, secret]] of Object.entries(DIRECT_ROUTES)) {
    test(`it does not route a gateway helper directly with online payments and the gateway disabled (${label})`, async ({ page }) => {
      /* Arrange */
      gateways({ online: '0', stripe: '0', paypal: '0' });

      /* Act: no valid invoice key at all */
      const response = await page.request.get(`/guest/payment_information/${segment}/not-a-real-key`, { maxRedirects: 0 });
      const body = await response.text();

      /* Assert: a 404 that discloses nothing of the gateway view, the settings or a CSRF token */
      expect(response.status()).toBe(404);
      expect(body).not.toContain(secret);
      expect(body).not.toContain('_ip_csrf');
      expect(body).not.toContain('create_checkout_session');
      expect(body).not.toContain('paypal.com/sdk');
    });

    test(`it does not route a gateway helper directly even with a valid invoice key and the gateway disabled (${label})`, async ({ page }) => {
      /* Arrange: form() would refuse this combination, so the direct route must not be a way around it */
      gateways({ online: '1', stripe: '0', paypal: '0' });
      const urlKey = payableInvoice();

      /* Act */
      const response = await page.request.get(`/guest/payment_information/${segment}/${urlKey}`, { maxRedirects: 0 });

      /* Assert */
      expect(response.status()).toBe(404);
      expect(await response.text()).not.toContain(secret);
    });

    test(`it does not route a gateway helper directly whatever the request method (${label})`, async ({ page }) => {
      /* Arrange */
      gateways({ online: '1', stripe: '1', paypal: '1' });

      /* Act */
      const response = await page.request.post(`/guest/payment_information/${segment}/not-a-real-key`, { maxRedirects: 0 });

      /* Assert: a POST is no different, and the gateways being enabled does not make the helpers public */
      expect(response.status()).toBe(404);
      expect(await response.text()).not.toContain(secret);
    });
  }
});

test.describe('Payment information — gateways through form()', () => {
  test('it still renders each enabled gateway through form for its own invoice only', async ({ page }) => {
    /* Arrange: positive control, the helpers stay reachable from form() */
    gateways({ online: '1', stripe: '1', paypal: '1' });
    const urlKey = payableInvoice();

    /* Act: the segment is the gateway name as listed on the payment page (config case) */
    const stripe = await page.request.get(`/guest/payment_information/form/${urlKey}/Stripe`);
    const paypal = await page.request.get(`/guest/payment_information/form/${urlKey}/PayPal`);
    const stripeBody = await stripe.text();
    const paypalBody = await paypal.text();

    /* Assert: each page carries its own gateway's key and this invoice's key, and not the other gateway's */
    expect(stripe.status()).toBe(200);
    expect(stripeBody).toContain(STRIPE_KEY);
    expect(stripeBody).toContain(urlKey);
    expect(stripeBody).not.toContain(PAYPAL_ID);

    expect(paypal.status()).toBe(200);
    expect(paypalBody).toContain(PAYPAL_ID);
    expect(paypalBody).toContain(urlKey);
    expect(paypalBody).not.toContain(STRIPE_KEY);
  });

  test('it still refuses a disabled gateway through form', async ({ page }) => {
    /* Arrange: the check the direct route used to bypass is still enforced where it belongs */
    gateways({ online: '1', stripe: '0', paypal: '1' });
    const urlKey = payableInvoice();

    /* Act */
    const response = await page.request.get(`/guest/payment_information/form/${urlKey}/stripe`);
    const body = await response.text();

    /* Assert: the disabled gateway's key is not served. form() serves the only enabled gateway (PayPal), so the page
     * itself is fine; what matters is that it carries PayPal and not Stripe. */
    expect(body).not.toContain(STRIPE_KEY);
    expect(body).toContain(PAYPAL_ID);
  });
});
