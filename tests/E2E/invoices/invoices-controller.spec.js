/**
 * Browser coverage for application/modules/invoices/controllers/Invoices.php.
 * Mirrors tests/Feature/Invoices/InvoicesControllerTest.php.
 *
 * Delete rule: only draft invoices (status 1) are deletable unless the server
 * runs with ENABLE_INVOICE_DELETION=true. This E2E server uses the default
 * (off), so the "…when global deletion is enabled" case stays skipped, same as
 * the CSRF pair.
 */

import { test, expect } from '../test.js';
import { createClient, createInvoice, createTaxRate, uniq } from '../support/fixtures.js';
import { dbExec, dbInsert, dbQuery } from '../support/db.js';
import { postForm } from '../support/http.js';
import { expectSavedFlash } from '../support/forms.js';

function setStatus(invoiceId, statusId) {
  dbExec(`UPDATE ip_invoices SET invoice_status_id = ${statusId} WHERE invoice_id = ${invoiceId}`);
}

async function deleteViaRow(page, invoiceId) {
  await page.goto('/invoices/status/all');
  const row = page.locator('tr', { has: page.locator(`form[action*="invoices/delete/${invoiceId}"]`) });
  await row.locator('.dropdown-toggle').click();
  page.once('dialog', (dialog) => dialog.accept());
  await Promise.all([page.waitForLoadState('load'), row.locator('button.dropdown-button').click()]);
}

test.describe('Invoices — list', () => {
  test('it lists every invoice', async ({ page }) => {
    /* Arrange */
    const a = await createInvoice(page);
    const b = await createInvoice(page, { client_id: a.clientId });

    /* Act */
    await page.goto('/invoices/status/all');

    /* Assert */
    await expect(page.locator(`form[action*="invoices/delete/${a.id}"]`)).toHaveCount(1);
    await expect(page.locator(`form[action*="invoices/delete/${b.id}"]`)).toHaveCount(1);
    expect(a.number).not.toBe('');
  });
});

test.describe('Invoices — view', () => {
  test('it shows a single invoice', async ({ page }) => {
    /* Arrange */
    const invoice = await createInvoice(page);
    const [client] = dbQuery(`SELECT client_name FROM ip_clients WHERE client_id = ${invoice.clientId}`);

    /* Act */
    await page.goto(`/invoices/view/${invoice.id}`);

    /* Assert */
    await expect(page.locator('#invoice_number')).toHaveValue(invoice.number);
    await expect(page.locator('#content')).toContainText(client.client_name);
  });
});

test.describe('Invoices — delete', () => {
  test('it deletes a draft invoice', async ({ page }) => {
    /* Arrange */
    const doomed = await createInvoice(page);
    const kept = await createInvoice(page, { client_id: doomed.clientId });

    /* Act */
    await deleteViaRow(page, doomed.id);

    /* Assert: Flash message confirms deletion */
    await expectSavedFlash(page);

    /* Assert: UI shows deletion */
    await page.goto('/invoices/status/all');
    await expect(page.locator(`form[action*="invoices/delete/${doomed.id}"]`)).toHaveCount(0);
    await expect(page.locator(`form[action*="invoices/delete/${kept.id}"]`)).toHaveCount(1);

    /* Assert: Database confirms hard delete */
    expect(dbQuery(`SELECT invoice_id FROM ip_invoices WHERE invoice_id = ${doomed.id}`)).toEqual([]);

    /* Assert: Other invoice unaffected */
    expect(dbQuery(`SELECT invoice_id FROM ip_invoices WHERE invoice_id = ${kept.id}`)).toHaveLength(1);
  });

  test('it refuses to delete a sent invoice while deletion is disabled', async ({ page }) => {
    /* Arrange */
    const invoice = await createInvoice(page);
    setStatus(invoice.id, 2);

    /* Act */
    const response = await postForm(page, `/invoices/delete/${invoice.id}`, {});

    /* Assert */
    expect([301, 302, 303]).toContain(response.status());
    expect(dbQuery(`SELECT invoice_status_id FROM ip_invoices WHERE invoice_id = ${invoice.id}`))
      .toEqual([{ invoice_status_id: 2 }]);
  });

  test('it refuses to delete a paid invoice while deletion is disabled', async ({ page }) => {
    /* Arrange */
    const invoice = await createInvoice(page);
    setStatus(invoice.id, 4);

    /* Act */
    const response = await postForm(page, `/invoices/delete/${invoice.id}`, {});

    /* Assert */
    expect([301, 302, 303]).toContain(response.status());
    expect(dbQuery(`SELECT invoice_id FROM ip_invoices WHERE invoice_id = ${invoice.id}`)).toHaveLength(1);
  });
});

test.describe('Invoices — tax rates', () => {
  test('it removes a tax rate from an invoice', async ({ page }) => {
    /* Arrange */
    const invoice = await createInvoice(page);
    const removeId = dbInsert('ip_invoice_tax_rates', {
      invoice_id: invoice.id, tax_rate_id: 1, include_item_tax: 0, invoice_tax_rate_amount: '0.00',
    });
    const keepId = dbInsert('ip_invoice_tax_rates', {
      invoice_id: invoice.id, tax_rate_id: 1, include_item_tax: 0, invoice_tax_rate_amount: '0.00',
    });

    /* Act */
    const response = await postForm(page, `/invoices/delete_invoice_tax/${invoice.id}/${removeId}`, {});

    /* Assert */
    expect([301, 302, 303]).toContain(response.status());
    expect(dbQuery(`SELECT invoice_tax_rate_id FROM ip_invoice_tax_rates WHERE invoice_tax_rate_id = ${removeId}`)).toEqual([]);
    expect(dbQuery(`SELECT invoice_tax_rate_id FROM ip_invoice_tax_rates WHERE invoice_tax_rate_id = ${keepId}`)).toHaveLength(1);
  });
});

test.describe('Invoices — guest access', () => {
  test.use({ storageState: { cookies: [], origins: [] } });

  test('it redirects a guest to login and leaks no invoice', async ({ page }) => {
    /* Arrange + Act */
    const response = await page.goto('/invoices/status/all');

    /* Assert */
    await expect(page).toHaveURL(/\/sessions\/login/);
    expect(await response.text()).not.toContain('INV-SECRET');
  });
});

function enableEinvoicing(clientId) {
  dbExec(`UPDATE ip_clients SET client_einvoicing_active = 1, client_einvoicing_version = 'Ublexamv20' WHERE client_id = ${clientId}`);
  dbExec(`UPDATE ip_users SET user_tax_code = 'DE123456789', user_company = 'Test Company', user_vat_id = 'DE123456789' WHERE user_id = 1`);
  dbExec("INSERT IGNORE INTO ip_settings (setting_key, setting_value) VALUES ('einvoicing', '1')");
  dbExec("UPDATE ip_settings SET setting_value = '1' WHERE setting_key = 'einvoicing'");
}

async function clickGenerateXml(page) {
  await page.locator('.options .dropdown-toggle').click();
  await expect(page.locator('#btn_generate_xml')).toBeVisible();

  const responsePromise = page.context().waitForEvent('response', (response) => response.url().includes('/invoices/generate_xml/'));
  const [popup] = await Promise.all([
    page.waitForEvent('popup'),
    page.click('#btn_generate_xml'),
  ]);

  return { popup, response: await responsePromise };
}

test.describe('Invoices — e-invoice generation blocked by invoice-level taxes', () => {
  test('it refuses XML generation when invoice has invoice-level taxes', async ({ page }) => {
    /* Arrange: create an invoice with invoice-level tax */
    const client = await createClient(page, { client_name: uniq('E2E Tax Client') });
    const invoice = await createInvoice(page, { client_id: client.id });
    const taxRate = await createTaxRate(page, { tax_rate_name: uniq('VAT 21%'), tax_rate_percent: '21.00' });

    /* Add invoice-level tax rate (this is what invoice_has_invoice_level_taxes checks) */
    dbInsert('ip_invoice_tax_rates', {
      invoice_id: invoice.id,
      tax_rate_id: taxRate.id,
      include_item_tax: 0,
      invoice_tax_rate_amount: '21.00',
    });

    /* Enable e-invoicing for client (required for the XML button to appear) */
    enableEinvoicing(client.id);

    /* Act: Visit invoice view page and click Generate XML button */
    await page.goto(`/invoices/view/${invoice.id}`);
    await expect(page.locator('.invoice-properties .alert-warning'))
      .toContainText('Invoice-level taxes are not supported in e-invoices');
    await expect(page.locator('.invoice-properties .alert-warning')).toContainText('LEGACY_CALCULATION=false');
    const { popup, response } = await clickGenerateXml(page);

    /* Assert: the refused request is a 400 with the explanation shown in the popup */
    expect(response.status()).toBe(400);
    expect(await response.text()).not.toContain('<?xml');
    await popup.waitForLoadState('load');
    await expect(popup.locator('body')).toContainText('Invoice-level taxes are not supported in e-invoices');
    await expect(popup.locator('body')).toContainText('Please remove all invoice-level taxes from this invoice before generating the e-invoice file');
    await expect(popup.locator('body')).toContainText('use per-line VAT instead');
    await expect(popup.locator('body')).toContainText('LEGACY_CALCULATION=false');
    expect(popup.url()).toContain('generate_xml');
  });

  test('it generates XML successfully when no invoice-level taxes exist', async ({ page }) => {
    /* Arrange: create an invoice WITHOUT invoice-level tax */
    const clientName = uniq('E2E No Tax Client');
    const client = await createClient(page, { client_name: clientName });
    const invoice = await createInvoice(page, { client_id: client.id });
    const taxRate = await createTaxRate(page, { tax_rate_name: uniq('VAT 21%'), tax_rate_percent: '21.00' });

    /* Add a line item with tax */
    const itemId = dbInsert('ip_invoice_items', {
      invoice_id: invoice.id,
      item_tax_rate_id: taxRate.id,
      item_date_added: new Date().toISOString().slice(0, 10),
      item_name: 'Test Item',
      item_description: '',
      item_quantity: '1',
      item_price: '100.00',
      item_order: 1,
      item_discount_amount: '0.00',
    });

    /* Add item amount record */
    dbInsert('ip_invoice_item_amounts', {
      item_id: itemId,
      item_subtotal: '100.00',
      item_tax_total: '21.00',
      item_total: '121.00',
    });

    /* Update invoice amounts */
    dbExec(
      `UPDATE ip_invoice_amounts SET invoice_item_subtotal = 100.00, invoice_item_tax_total = 21.00,`
      + ` invoice_tax_total = 0.00, invoice_total = 121.00, invoice_balance = 121.00`
      + ` WHERE invoice_id = ${invoice.id}`,
    );

    /* Enable e-invoicing for client (required for the XML button to appear) */
    enableEinvoicing(client.id);

    /* Act: Visit invoice view page and click Generate XML button */
    await page.goto(`/invoices/view/${invoice.id}`);
    await expect(page.locator('#invoice_number')).toHaveValue(invoice.number);
    await expect(page.locator('.invoice-properties .alert-warning')).toHaveCount(0);
    const { popup, response } = await clickGenerateXml(page);

    /* Assert: the XML was generated and is rendered in the popup */
    expect(response.status()).toBe(200);
    expect(response.headers()['content-type']).toContain('text/xml');
    const xml = await response.text();
    expect(xml).toContain('<?xml');
    expect(xml).toContain(clientName);
    expect(xml).toContain('Test Item');
    await popup.waitForLoadState('load');
    expect(popup.url()).toContain('generate_xml');
    await expect(popup.locator('body')).toContainText('Test Item');
  });
});
