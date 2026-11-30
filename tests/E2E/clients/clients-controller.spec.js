/**
 * Browser coverage for application/modules/clients/controllers/Clients.php.
 *
 * Mirrors tests/Feature/Clients/ClientsControllerTest.php test-for-test: every
 * PHPUnit method that proves a rule server-side has a Playwright test here that
 * proves a real signed-in admin reaches the same outcome through the rendered
 * UI. Required field (Mdl_Clients::validation_rules): client_name.
 */

import { test, expect } from '../test.js';
import { createClient, uniq } from '../support/fixtures.js';
import { expectBlockedByRequired, expectErrorFlash, expectSavedFlash } from '../support/forms.js';
import { postForm, readCsrfToken } from '../support/http.js';
import { dbExec, dbQuery } from '../support/db.js';

test.describe('Clients — list', () => {
  test('it lists every active client', async ({ page }) => {
    /* Arrange */
    const a = await createClient(page, { client_name: uniq('Northwind') });
    const b = await createClient(page, { client_name: uniq('Acme') });

    /* Act */
    await page.goto('/clients/status/active');

    /* Assert */
    await expect(page.getByRole('link', { name: a.name })).toBeVisible();
    await expect(page.getByRole('link', { name: b.name })).toBeVisible();
  });
});

test.describe('Clients — create', () => {
  test('it creates a client', async ({ page }) => {
    /* Arrange */
    const name = uniq('Globex');

    /* Act */
    await page.goto('/clients/form');
    await page.fill('#client_name', name);
    await Promise.all([page.waitForURL(/\/clients\/view\/\d+/), page.click('#btn-submit')]);

    /* Assert */
    await expect(page.locator('#content')).toContainText(name);
  });

  test('it fails to create without client_name', async ({ page }) => {
    /* Arrange */
    await page.goto('/clients/form');
    await page.fill('#client_surname', 'Nameless');

    /* Act + Assert: the browser blocks the submit on the empty required field */
    await expectBlockedByRequired(page, '#client_name');

    /* Assert: nothing was persisted */
    await page.goto('/clients/status/all');
    await expect(page.getByRole('link', { name: 'Nameless' })).toHaveCount(0);
  });

  test('it rejects a duplicate client name and surname on create', async ({ page }) => {
    /* Arrange */
    const name = uniq('Duplicate');
    await createClient(page, { client_name: name, client_surname: 'Dup' });

    /* Act */
    await page.goto('/clients/form');
    await page.fill('#client_name', name);
    await page.fill('#client_surname', 'Dup');
    await Promise.all([page.waitForLoadState('load'), page.click('#btn-submit')]);

    /* Assert */
    await expect(page).toHaveURL(/\/clients\/form$/);
    await expectErrorFlash(page);
  });
});

test.describe('Clients — update', () => {
  test('it renders the edit form for the requested client only', async ({ page }) => {
    /* Arrange */
    const target = await createClient(page, { client_name: uniq('Editable') });
    const other = await createClient(page, { client_name: uniq('Other') });

    /* Act */
    await page.goto(`/clients/form/${target.id}`);

    /* Assert */
    await expect(page.locator('#client_name')).toHaveValue(target.name);
    await expect(page.locator('body')).not.toContainText(other.name);
  });

  test('it updates a client', async ({ page }) => {
    /* Arrange */
    const client = await createClient(page, { client_name: uniq('Original') });
    const renamed = uniq('Renamed');

    /* Act */
    await page.goto(`/clients/form/${client.id}`);
    await page.fill('#client_name', renamed);
    await Promise.all([page.waitForURL(/\/clients\/view\/\d+/), page.click('#btn-submit')]);

    /* Assert */
    await expect(page.locator('#content')).toContainText(renamed);
    await page.goto('/clients/status/all');
    await expect(page.getByRole('link', { name: client.name, exact: true })).toHaveCount(0);
  });

  test('it fails to update without client_name', async ({ page }) => {
    /* Arrange */
    const client = await createClient(page, { client_name: uniq('KeepThis') });

    /* Act + Assert */
    await page.goto(`/clients/form/${client.id}`);
    await page.fill('#client_name', '');
    await expectBlockedByRequired(page, '#client_name');

    /* Assert: the stored value is untouched */
    await page.goto(`/clients/form/${client.id}`);
    await expect(page.locator('#client_name')).toHaveValue(client.name);
  });
});

test.describe('Clients — delete', () => {
  test('it deletes a client', { tag: '@unmerged-fix' }, async ({ page }) => {
    /* Arrange */
    const doomed = await createClient(page, { client_name: uniq('Deletable') });
    const kept = await createClient(page, { client_name: uniq('Kept') });

    /* Act */
    await page.goto('/clients/status/all');
    const row = page.locator('tr', { has: page.getByRole('link', { name: doomed.name }) });
    await row.locator('.dropdown-toggle').click();
    page.once('dialog', (dialog) => dialog.accept());
    await Promise.all([
      page.waitForURL(/\/clients(\/status\/\w+)?$/),
      row.locator('button.dropdown-button').click(),
    ]);

    /* Assert: Flash message confirms deletion */
    await expectSavedFlash(page);

    /* Assert: UI shows deletion */
    await page.goto('/clients/status/all');
    await expect(page.getByRole('link', { name: doomed.name })).toHaveCount(0);
    await expect(page.getByRole('link', { name: kept.name })).toBeVisible();

    /* Assert: Database confirms hard delete */
    expect(dbQuery(`SELECT client_id FROM ip_clients WHERE client_id = ${doomed.id}`)).toEqual([]);

    /* Assert: Other client unaffected */
    expect(dbQuery(`SELECT client_id FROM ip_clients WHERE client_id = ${kept.id}`)).toHaveLength(1);
  });
});

const MARKUP = '<xmp><p title="</xmp><svg onload=alert(1)>">';
const sqlText = (value) => `'${value.replace(/\\/g, '\\\\').replace(/'/g, "\\'")}'`;

test.describe('Clients — country and assigned-user output', () => {
  test('it escapes a stored country that is not a country code on the client page', async ({ page }) => {
    /* Arrange: a value that reached the column without going through the form */
    const client = await createClient(page, { client_name: uniq('MarkupCountry') });
    dbExec(`UPDATE ip_clients SET client_country = ${sqlText(MARKUP)} WHERE client_id = ${client.id}`);

    /* Act */
    await page.goto(`/clients/view/${client.id}`);

    /* Assert: the value is shown as text and creates no element */
    await expect(page.locator('.client-adress-country-line').first()).toContainText('<svg onload=alert(1)>');
    await expect(page.locator('.client-adress-country-line svg, .client-adress-country-line xmp')).toHaveCount(0);
  });

  test('it shows the country name for a stored country code on the client page', async ({ page }) => {
    /* Arrange */
    const client = await createClient(page, { client_name: uniq('DutchClient') });
    dbExec(`UPDATE ip_clients SET client_country = 'NL' WHERE client_id = ${client.id}`);

    /* Act */
    await page.goto(`/clients/view/${client.id}`);

    /* Assert */
    await expect(page.locator('.client-adress-country-line').first()).toContainText('Netherlands');
  });

  test('it escapes the user name in the e invoicing user list on the client page', async ({ page }) => {
    /* Arrange: the user list is only rendered with e-invoicing switched on */
    const client = await createClient(page, { client_name: uniq('UserListClient') });
    const [admin] = dbQuery('SELECT user_name FROM ip_users WHERE user_id = 1');
    const before = dbQuery("SELECT setting_value FROM ip_settings WHERE setting_key = 'einvoicing'");
    dbExec("DELETE FROM ip_settings WHERE setting_key = 'einvoicing'");
    dbExec("INSERT INTO ip_settings (setting_key, setting_value) VALUES ('einvoicing', '1')");
    dbExec(`UPDATE ip_users SET user_name = ${sqlText(MARKUP)} WHERE user_id = 1`);

    try {
      /* Act */
      await page.goto(`/clients/view/${client.id}`);

      /* Assert: the link to the user is there and its text is the stored value, as text */
      const link = page.locator('.einvoice-user-check-lists a[href$="/users/form/1"]').first();
      await expect(link).toHaveText(MARKUP);
      await expect(page.locator('.einvoice-user-check-lists svg, .einvoice-user-check-lists xmp')).toHaveCount(0);
    } finally {
      dbExec(`UPDATE ip_users SET user_name = ${sqlText(admin.user_name)} WHERE user_id = 1`);
      dbExec("DELETE FROM ip_settings WHERE setting_key = 'einvoicing'");
      if (before.length > 0) {
        dbExec(`INSERT INTO ip_settings (setting_key, setting_value) VALUES ('einvoicing', ${sqlText(String(before[0].setting_value ?? ''))})`);
      }
    }
  });

  test('it saves a client with a country code from the country list', async ({ page }) => {
    /* Arrange */
    const name = uniq('ListedCountry');

    /* Act */
    const response = await postForm(page, '/clients/form', { client_name: name, client_country: 'DE', is_update: '0', btn_submit: '1' });

    /* Assert */
    expect(response.status()).toBeGreaterThanOrEqual(300);
    expect(response.status()).toBeLessThan(400);
    expect(dbQuery(`SELECT client_country FROM ip_clients WHERE client_name = '${name}'`)).toEqual([{ client_country: 'DE' }]);
  });

  test('it saves a client without a country', async ({ page }) => {
    /* Arrange */
    const name = uniq('NoCountry');

    /* Act */
    const response = await postForm(page, '/clients/form', { client_name: name, client_country: '', is_update: '0', btn_submit: '1' });

    /* Assert: the country stays optional */
    expect(response.status()).toBeGreaterThanOrEqual(300);
    expect(response.status()).toBeLessThan(400);
    expect(dbQuery(`SELECT client_id FROM ip_clients WHERE client_name = '${name}'`)).toHaveLength(1);
  });

  for (const [label, country] of [['free text', 'Atlantis'], ['markup', MARKUP], ['a listed code, lowercase', 'de'], ['a listed code and more', 'DE<b>']]) {
    test(`it refuses to save a client whose country is not in the country list (${label})`, async ({ page }) => {
      /* Arrange */
      const name = uniq('UnlistedCountry');

      /* Act */
      const response = await postForm(page, '/clients/form', { client_name: name, client_country: country, is_update: '0', btn_submit: '1' });

      /* Assert: the form comes back with the reason and nothing is stored */
      expect(response.status()).toBe(200);
      expect(await response.text()).toContain('The submitted value is not valid.');
      expect(dbQuery(`SELECT client_id FROM ip_clients WHERE client_name = '${name}'`)).toEqual([]);
    });
  }

  test('it refuses to update a client to a country that is not in the country list', async ({ page }) => {
    /* Arrange */
    const client = await createClient(page, { client_name: uniq('KeepsCountry') });
    dbExec(`UPDATE ip_clients SET client_country = 'NL' WHERE client_id = ${client.id}`);

    /* Act */
    const response = await postForm(page, `/clients/form/${client.id}`, { client_name: client.name, client_country: 'Atlantis', is_update: '1', btn_submit: '1' });

    /* Assert: the stored country is untouched */
    expect(response.status()).toBe(200);
    expect(dbQuery(`SELECT client_country FROM ip_clients WHERE client_id = ${client.id}`)).toEqual([{ client_country: 'NL' }]);
  });
});

test.describe('Clients — guest access', () => {
  test.use({ storageState: { cookies: [], origins: [] } });

  test('it redirects a guest to login and leaks no client', async ({ page }) => {
    /* Arrange + Act */
    const response = await page.goto('/clients/status/active');

    /* Assert */
    await expect(page).toHaveURL(/\/sessions\/login/);
    expect(await response.text()).not.toContain('Secret Client');
  });
});
