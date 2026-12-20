/**
 * Browser coverage for the PayPal buttons on the guest payment page
 * (/guest/payment_information/form/<key>/paypal). Mirrors
 * tests/Feature/Payments/PaypalGuestButtonsTest.php and tests/js/paypal-guest-requests.test.js.
 *
 * The buttons did nothing: paypal.js asked the order endpoints with a GET and no CSRF
 * token, and they answer 404 to anything but a POST. paypal-flow.spec.js drives those
 * endpoints directly and never runs the page's script, so it could not see it.
 *
 * PayPal's own script is served by a route stub here (the real one needs PayPal's network
 * and a live client id); the page, paypal.js and the app's endpoints are the real ones. The
 * app's call to PayPal's REST API cannot succeed from this environment, so the order answer
 * is a gateway error. What matters is that the request reaches the controller: a 404 or a
 * 403 means the request was refused before it got there.
 */

import { test, expect } from '../test.js';
import { createPayableGuestInvoice } from '../support/fixtures.js';
import { dbExec, dbInsert } from '../support/db.js';

const SDK_URL = 'https://www.paypal.com/sdk/js**';

// A stand-in for PayPal's script: one button per Buttons() call that runs the page's createOrder() on click.
const PAYPAL_SDK_STUB = `
window.paypal = {
  Buttons: function (options) {
    return {
      render: function (selector) {
        var button = document.createElement('button');
        button.id = 'stub-paypal-button';
        button.textContent = 'PayPal';
        button.onclick = function () { options.createOrder().catch(function () {}); };
        document.querySelector(selector).appendChild(button);
      },
    };
  },
};
`;

async function enablePayPal(clientId = 'e2e-client-id') {
  dbExec("DELETE FROM ip_settings WHERE setting_key LIKE 'gateway_paypal_%'");
  for (const [key, value] of Object.entries({
    gateway_paypal_enabled: '1',
    gateway_paypal_clientId: clientId,
    gateway_paypal_currency: 'EUR',
    gateway_paypal_payment_method: '0',
  })) {
    dbInsert('ip_settings', { setting_key: key, setting_value: value });
  }
}

test.describe('PayPal buttons on the guest payment page, with browser errors that are expected', () => {
  // The order call ends in a gateway error (PayPal is not reachable from here) and a blocked
  // PayPal script is a failed request: both reach the console, which the page fixture treats as a failure.
  test.use({ allowBrowserErrors: true });

  test('it posts the order request with the csrf token when the button is clicked', async ({ page }) => {
    /* Arrange */
    const invoice = await createPayableGuestInvoice(page);
    await enablePayPal();
    await page.route(SDK_URL, (route) => route.fulfill({ contentType: 'application/javascript', body: PAYPAL_SDK_STUB }));

    /* Act */
    await page.goto(`/guest/payment_information/form/${invoice.key}/paypal`);
    const orderRequest = page.waitForRequest((request) => request.url().includes('/guest/gateways/paypal/paypal_create_order/'));
    await page.locator('#stub-paypal-button').click();
    const request = await orderRequest;

    /* Assert: the shape the endpoint demands */
    expect(request.method()).toBe('POST');
    expect(request.url()).toContain(`/paypal_create_order/${invoice.key}`);
    // This server runs with CSRF_PROTECTION=false, so the page's pair is empty and nothing is expected on the
    // wire; the enforced case is covered by PaypalGuestButtonsTest.php and tests/js/paypal-guest-requests.test.js.
    const csrf = await page.evaluate(() => ({ name: window.PayPalConfig.csrfTokenName, value: window.PayPalConfig.csrfTokenValue }));
    expect(request.postData() ?? '').toBe(csrf.value ? new URLSearchParams({ [csrf.name]: csrf.value }).toString() : '');

    /* Assert: it got past the method and CSRF guards to the controller (not 404 / 403) */
    const response = await request.response();
    expect([404, 403]).not.toContain(response.status());
  });

  test('it never leaves the page silent when the PayPal script cannot be loaded', async ({ page }) => {
    /* Arrange */
    const invoice = await createPayableGuestInvoice(page);
    await enablePayPal();
    await page.route(SDK_URL, (route) => route.abort());

    /* Act */
    await page.goto(`/guest/payment_information/form/${invoice.key}/paypal`);

    /* Assert: a message where the buttons would be */
    await expect(page.locator('#paypal-buttons .alert-danger')).toBeVisible();
    await expect(page.locator('#paypal-buttons .alert-danger')).not.toHaveText('');
  });

});

test.describe('PayPal buttons on the guest payment page, with no PayPal script requested', () => {
  test('it explains an empty client id without asking PayPal for a script', async ({ page }) => {
    /* Arrange: the shape of an install upgraded from the old PayPal settings */
    const invoice = await createPayableGuestInvoice(page);
    await enablePayPal('');
    let sdkRequests = 0;
    await page.route(SDK_URL, (route) => { sdkRequests += 1; return route.abort(); });

    /* Act */
    await page.goto(`/guest/payment_information/form/${invoice.key}/paypal`);

    /* Assert */
    await expect(page.locator('#paypal-buttons .alert-danger')).toBeVisible();
    expect(sdkRequests).toBe(0);
  });
});
