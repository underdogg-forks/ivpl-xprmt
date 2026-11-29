/**
 * Browser-side mirror of tests/Feature/Payments/GatewayMissingUrlSegmentTest.php (GHSA-r382-4chp-xj3p): a request to a
 * guest gateway endpoint without its URL segment (invoice key, order id or Checkout Session id) answers 404 before
 * anything is processed, instead of a PHP error page.
 */

import { test, expect } from '../test.js';

test.use({ storageState: { cookies: [], origins: [] } });

const ENDPOINTS = {
  'stripe create_checkout_session': ['post', '/guest/gateways/stripe/create_checkout_session'],
  'stripe callback': ['get', '/guest/gateways/stripe/callback'],
  'paypal paypal_create_order': ['post', '/guest/gateways/paypal/paypal_create_order'],
  'paypal paypal_capture_payment': ['post', '/guest/gateways/paypal/paypal_capture_payment'],
};

test.describe('Guest gateways — missing URL segment', () => {
  for (const [label, [method, uri]] of Object.entries(ENDPOINTS)) {
    test(`it answers 404 when the url segment is missing (${label})`, async ({ page }) => {
      /* Arrange + Act */
      const response = await page.request[method](uri, { maxRedirects: 0 });

      /* Assert */
      expect(response.status()).toBe(404);
      expect(await response.text()).not.toMatch(/A PHP Error was encountered|Fatal error|Uncaught/i);
    });
  }
});
