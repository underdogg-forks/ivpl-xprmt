/**
 * Browser-side mirror of LogoRemovalTest::it_rejects_logo_removal_without_csrf, on the CSRF-enabled server (the
 * chromium-csrf project). The other LogoRemovalTest cases are in logo-removal.spec.js.
 */

import { test, expect } from '../test.js';
import { postWithToken, postWithoutToken } from '../support/csrf.js';
import { dbQuery } from '../support/db.js';
import { setSetting } from '../support/quotes.js';

const storedLogo = () => dbQuery("SELECT setting_value FROM ip_settings WHERE setting_key = 'invoice_logo'")[0]?.setting_value;

test.describe('Logo removal — with CSRF protection on', () => {
  test('it rejects logo removal without csrf', async ({ page }) => {
    /* Arrange */
    setSetting('invoice_logo', 'test_invoice_logo.png');

    /* Act */
    const refused = await postWithoutToken(page, '/settings/remove_logo/invoice');

    /* Assert */
    expect(refused.status()).toBe(403);
    expect(storedLogo()).toBe('test_invoice_logo.png');

    /* Positive control: the same request with a token is served, so the 403 was the missing token */
    const accepted = await postWithToken(page, '/settings/remove_logo/invoice');
    expect(accepted.status()).toBe(303);
    expect(storedLogo()).toBe('');
  });
});
