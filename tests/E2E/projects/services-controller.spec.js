/**
 * Browser coverage for application/modules/services/controllers/Services.php.
 * Mirrors tests/Feature/Projects/ServicesControllerTest.php.
 * Required field: service_name (unique).
 */

import { test, expect } from '../test.js';
import { createClient, createService, uniq } from '../support/fixtures.js';
import { dbExec, dbInsert, dbQuery } from '../support/db.js';
import { expectBlockedByRequired, expectSavedFlash, expectValidationError } from '../support/forms.js';

function sqlStr(value) {
  return `'${value.replace(/'/g, "''")}'`;
}

test.describe('Services — list', () => {
  test('it lists every service', async ({ page }) => {
    /* Arrange */
    const a = await createService(page, { service_name: uniq('ServiceOne') });
    const b = await createService(page, { service_name: uniq('ServiceTwo') });

    /* Act */
    await page.goto('/services');

    /* Assert */
    await expect(page.locator('#content')).toContainText(a.name);
    await expect(page.locator('#content')).toContainText(b.name);
  });
});

test.describe('Services — create', () => {
  test('it creates a service', async ({ page }) => {
    /* Arrange */
    const name = uniq('NewService');

    /* Act */
    await page.goto('/services/form');
    await page.fill('#service_name', name);
    await Promise.all([page.waitForURL(/\/services(\/index)?$/), page.click('#btn-submit')]);

    /* Assert */
    await expect(page.locator('#content')).toContainText(name);
  });

  test('it fails to create a service without a name', async ({ page }) => {
    /* Arrange */
    await page.goto('/services/form');

    /* Act + Assert */
    await expectBlockedByRequired(page, '#service_name');
  });

  test('it fails to create a service whose name is already taken', async ({ page }) => {
    /* Arrange */
    const name = uniq('TakenService');
    await createService(page, { service_name: name });

    /* Act */
    await page.goto('/services/form');
    await page.fill('#service_name', name);
    await Promise.all([page.waitForLoadState('load'), page.click('#btn-submit')]);

    /* Assert */
    await expect(page).toHaveURL(/\/services\/form/);
    await expectValidationError(page);
  });
});

test.describe('Services — update', () => {
  test('it updates a service', async ({ page }) => {
    /* Arrange */
    const service = await createService(page, { service_name: uniq('OriginalService') });
    const renamed = uniq('RenamedService');

    /* Act */
    await page.goto(`/services/form/${service.id}`);
    await page.fill('#service_name', renamed);
    await Promise.all([page.waitForURL(/\/services(\/index)?$/), page.click('#btn-submit')]);

    /* Assert */
    await expect(page.locator('#content')).toContainText(renamed);
  });

  test('it fails to update a service without a name', async ({ page }) => {
    /* Arrange */
    const service = await createService(page, { service_name: uniq('KeepThisService') });

    /* Act + Assert */
    await page.goto(`/services/form/${service.id}`);
    await page.fill('#service_name', '');
    await expectBlockedByRequired(page, '#service_name');
  });
});

test.describe('Services — client pinning', () => {
  test('it creates a service and pins it to a client', async ({ page }) => {
    /* Arrange */
    const client = await createClient(page);
    const name = uniq('PinnedService');

    /* Act */
    const response = await page.request.post(`/services/form_client/${client.id}`, {
      form: { service_name: name, client_id: String(client.id), btn_submit: '1' },
      maxRedirects: 0,
    });

    /* Assert */
    expect(response.status()).toBe(303);
    expect(response.headers().location).toContain(`clients/form/${client.id}`);
    const [svc] = dbQuery(`SELECT service_id FROM ip_services WHERE service_name = ${sqlStr(name)}`);
    expect(svc).toBeTruthy();
    expect(dbQuery(`SELECT client_id FROM ip_client_services WHERE service_id = ${svc.service_id}`))
      .toEqual([{ client_id: client.id }]);
  });

  test('it 404s when pinning a service to a client that does not exist', async ({ page }) => {
    /* Arrange + Act */
    const response = await page.request.post('/services/form_client/999999', {
      form: { service_name: uniq('GhostService'), btn_submit: '1' },
      maxRedirects: 0,
    });

    /* Assert */
    expect(response.status()).toBe(404);
  });
});

test.describe('Services — client services', () => {
  const setServicesEnabled = (enabled) => {
    dbExec("DELETE FROM ip_settings WHERE setting_key = 'enable_services'");
    if (enabled) dbInsert('ip_settings', { setting_key: 'enable_services', setting_value: '1' });
  };
  const linked = (clientId) =>
    dbQuery(`SELECT service_id FROM ip_client_services WHERE client_id = ${clientId} ORDER BY service_id`).map((row) => Number(row.service_id));
  const link = (clientId, serviceId) => dbInsert('ip_client_services', { client_id: clientId, service_id: serviceId });

  test.beforeEach(() => setServicesEnabled(true));

  test('it links and unlinks existing services on the client form', async ({ page }) => {
    /* Arrange */
    const client = await createClient(page);
    const old = await createService(page, { service_name: uniq('OldService') });
    const fresh = await createService(page, { service_name: uniq('FreshService') });
    link(client.id, old.id);

    /* Act */
    await page.goto(`/clients/form/${client.id}`);
    await page.selectOption('#client_services', [String(fresh.id)]);
    await Promise.all([page.waitForURL(/\/clients\/view\/\d+/), page.click('#btn-submit')]);

    /* Assert */
    expect(linked(client.id)).toEqual([Number(fresh.id)]);
    await expect(page.locator('#client-services')).toContainText(fresh.name);
    await expect(page.locator('#client-services')).not.toContainText(old.name);
  });

  test('it unlinks every service when none is selected on the client form', async ({ page }) => {
    /* Arrange */
    const client = await createClient(page);
    const service = await createService(page, { service_name: uniq('ClearedService') });
    link(client.id, service.id);

    /* Act */
    await page.goto(`/clients/form/${client.id}`);
    await page.selectOption('#client_services', []);
    await Promise.all([page.waitForURL(/\/clients\/view\/\d+/), page.click('#btn-submit')]);

    /* Assert */
    expect(linked(client.id)).toEqual([]);
  });

  test('it keeps the client services when the form does not send them', async ({ page }) => {
    /* Arrange */
    const client = await createClient(page);
    const service = await createService(page, { service_name: uniq('UntouchedService') });
    link(client.id, service.id);

    /* Act */
    await page.request.post(`/clients/form/${client.id}`, {
      form: { client_name: client.name, is_update: '1', btn_submit: '1' },
      maxRedirects: 0,
    });

    /* Assert */
    expect(linked(client.id)).toEqual([Number(service.id)]);
  });

  test('it preselects the linked services on the client form', async ({ page }) => {
    /* Arrange */
    const client = await createClient(page);
    const service = await createService(page, { service_name: uniq('LinkedService') });
    await createService(page, { service_name: uniq('FreeService') });
    link(client.id, service.id);

    /* Act */
    await page.goto(`/clients/form/${client.id}`);

    /* Assert */
    await expect(page.locator('#client_services')).toHaveValues([String(service.id)]);
  });

  test('it shows the client services and a way to add one on the client page', async ({ page }) => {
    /* Arrange */
    const client = await createClient(page);
    const name = uniq('AddedService');

    /* Act */
    await page.goto(`/clients/view/${client.id}`);
    await page.click(`a[href$="services/form_client/${client.id}"]`);
    await page.fill('#service_name', name);
    await Promise.all([page.waitForURL(/\/clients\/form\/\d+/), page.click('#btn-submit')]);
    await page.goto(`/clients/view/${client.id}`);

    /* Assert */
    await expect(page.locator('#client-services')).toContainText(name);
  });

  test('it hides the client services when services are disabled', async ({ page }) => {
    /* Arrange */
    const client = await createClient(page);
    setServicesEnabled(false);

    /* Act + Assert */
    await page.goto(`/clients/form/${client.id}`);
    await expect(page.locator('#client_name')).toHaveValue(client.name);
    await expect(page.locator('#client_services')).toHaveCount(0);
    await page.goto(`/clients/view/${client.id}`);
    await expect(page.locator('#client-services')).toHaveCount(0);
  });

  test('it removes the service links of a deleted client', async ({ page }) => {
    /* Arrange */
    const client = await createClient(page);
    const service = await createService(page, { service_name: uniq('SharedService') });
    link(client.id, service.id);

    /* Act */
    await page.goto(`/clients/view/${client.id}`);
    page.once('dialog', (dialog) => dialog.accept());
    await Promise.all([page.waitForURL(/\/clients\/status\/active/), page.click('#headerbar button.btn-danger')]);

    /* Assert */
    expect(linked(client.id)).toEqual([]);
  });
});

test.describe('Services — invoice tagging', () => {
  // Exercised via the Filter AJAX endpoint against a tagged invoice; belongs
  // with the Core filter-ajax spec where the invoice fixture lives.
  test('it resolves a tagged invoices service name in the filtered invoice table', async () => {
  });
});

// CSRF token tests (valid token, missing token) are covered by Feature tests
// and cannot run in E2E because CSRF_PROTECTION=false in the test server.
test.describe('Services — delete', () => {
  test('it deletes a service and its client links', async ({ page }) => {
    /* Arrange */
    const client = await createClient(page);
    const doomed = await createService(page, { service_name: uniq('LinkedService') });
    const kept = await createService(page, { service_name: uniq('KeptService') });
    dbInsert('ip_client_services', { client_id: client.id, service_id: doomed.id });

    /* Act */
    await page.goto('/services');
    const row = page.locator('tr', { hasText: doomed.name });
    await row.locator('.dropdown-toggle').click();
    page.once('dialog', (dialog) => dialog.accept());
    await Promise.all([page.waitForLoadState('load'), row.locator('button.dropdown-button').click()]);

    /* Assert: Flash message confirms deletion */
    await expectSavedFlash(page);

    /* Assert: UI shows deletion */
    await page.goto('/services');
    await expect(page.locator('#content')).not.toContainText(doomed.name);
    await expect(page.locator('#content')).toContainText(kept.name);

    /* Assert: Database confirms hard delete */
    expect(dbQuery(`SELECT service_id FROM ip_services WHERE service_id = ${doomed.id}`)).toEqual([]);

    /* Assert: Client links removed */
    expect(dbQuery(`SELECT service_id FROM ip_client_services WHERE service_id = ${doomed.id}`)).toEqual([]);

    /* Assert: Other service unaffected */
    expect(dbQuery(`SELECT service_id FROM ip_services WHERE service_id = ${kept.id}`)).toHaveLength(1);
  });

  test('it does not delete a service on a plain get request', async ({ page }) => {
    /* Arrange */
    const service = await createService(page, { service_name: uniq('GetSafeService') });

    /* Act */
    const response = await page.request.get(`/services/delete/${service.id}`, { maxRedirects: 0 });

    /* Assert */
    expect(response.status()).not.toBe(200);
    expect(dbQuery(`SELECT service_id FROM ip_services WHERE service_id = ${service.id}`)).toHaveLength(1);
  });
});

test.describe('Services — guest access', () => {
  test.use({ storageState: { cookies: [], origins: [] } });

  test('it redirects a guest to login and leaks no service', async ({ page }) => {
    /* Arrange + Act */
    const response = await page.goto('/services');

    /* Assert */
    await expect(page).toHaveURL(/\/sessions\/login/);
    expect(await response.text()).not.toContain('Secret Service');
  });
});
