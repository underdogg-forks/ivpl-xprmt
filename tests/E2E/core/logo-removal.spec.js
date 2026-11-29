/**
 * Browser-side mirror of tests/Feature/Core/LogoRemovalTest.php: removing the invoice and the login logo through
 * settings/remove_logo/<type>. The "without a CSRF token" case needs the CSRF-enabled server and lives in
 * logo-removal.csrf.spec.js.
 */

import { test, expect } from '../test.js';
import { E2E_BASE_URL } from '../config.js';
import { postForm } from '../support/http.js';
import { dbQuery } from '../support/db.js';
import { setSetting } from '../support/quotes.js';

const storedLogo = (type) => dbQuery(`SELECT setting_value FROM ip_settings WHERE setting_key = '${type}_logo'`)[0]?.setting_value;

test.describe('Logo removal', () => {
  test('it removes invoice logo as admin', async ({ page }) => {
    /* Arrange */
    setSetting('invoice_logo', 'test_invoice_logo.png');

    /* Act */
    const response = await postForm(page, '/settings/remove_logo/invoice');

    /* Assert */
    expect(response.status()).toBe(303);
    expect(response.headers().location).toContain('/settings');
    expect(storedLogo('invoice')).toBe('');
  });

  test('it removes login logo as admin', async ({ page }) => {
    /* Arrange */
    setSetting('login_logo', 'test_login_logo.png');

    /* Act */
    const response = await postForm(page, '/settings/remove_logo/login');

    /* Assert */
    expect(response.status()).toBe(303);
    expect(response.headers().location).toContain('/settings');
    expect(storedLogo('login')).toBe('');
  });

  test('it rejects logo removal without auth', async ({ browser }) => {
    /* Arrange */
    setSetting('invoice_logo', 'test_invoice_logo.png');
    const anonymous = await browser.newContext({ baseURL: E2E_BASE_URL, storageState: { cookies: [], origins: [] } });

    /* Act */
    const response = await anonymous.request.post('/settings/remove_logo/invoice', { maxRedirects: 0 });

    /* Assert */
    expect(response.status()).toBe(303);
    expect(response.headers().location).toContain('/sessions/login');
    expect(storedLogo('invoice')).toBe('test_invoice_logo.png');
    await anonymous.close();
  });

  test('it handles missing logo gracefully', async ({ page }) => {
    /* Arrange: no logo is configured */
    expect(storedLogo('invoice')).toBeUndefined();

    /* Act */
    const response = await postForm(page, '/settings/remove_logo/invoice');

    /* Assert */
    expect(response.status()).toBe(303);
    expect(response.headers().location).toContain('/settings');
  });

  test('it works with site url routing', async ({ page }) => {
    /* Arrange: the e2e servers run with REMOVE_INDEXPHP=true (PHPUnit switches it off for this request), so the URL
     * the button carries has no index.php here; what is checked is that the rendered URL is one the router serves */
    setSetting('invoice_logo', 'logo.png');

    /* Act: read the removal URL from the button on the settings page and post to it */
    const settings = await page.request.get('/settings');
    expect(settings.status()).toBe(200);
    const formaction = (await settings.text()).match(/formaction="([^"]*settings\/remove_logo\/invoice[^"]*)"/);
    expect(formaction, 'the settings page should carry a remove_logo button').not.toBeNull();
    const response = await postForm(page, new URL(formaction[1], E2E_BASE_URL).pathname);

    /* Assert */
    expect(response.status()).toBe(303);
    expect(storedLogo('invoice')).toBe('');

    /* Also the direct route */
    setSetting('invoice_logo', 'logo2.png');
    expect((await postForm(page, '/settings/remove_logo/invoice')).status()).toBe(303);
    expect(storedLogo('invoice')).toBe('');
  });
});
