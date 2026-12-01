/**
 * Browser coverage for application/modules/mailer/controllers/Mailer.php.
 * Mirrors tests/Feature/Core/MailerControllerTest.php — the send-invoice form
 * renders for a seeded invoice and its "from" address defaults sensibly.
 */

import { test, expect } from '../test.js';
import { createInvoice } from '../support/fixtures.js';
import { dbExec, dbQuery } from '../support/db.js';
import { seedInvoiceRow } from '../support/invoices.js';
import { seedClientRow } from '../support/quotes.js';
import { startSmtpRecorder } from '../support/smtp.js';

test.describe('Mailer — send invoice form', () => {
  test('it renders the send invoice form for a seeded invoice', async ({ page }) => {
    /* Arrange */
    const invoice = await createInvoice(page);

    /* Act */
    const response = await page.goto(`/mailer/invoice/${invoice.id}`);

    /* Assert */
    expect(response.status()).toBe(200);
    expect(await response.text()).not.toMatch(/Fatal error|A PHP Error was encountered/i);
  });

  test('it prefills the from address with the smtp mail from setting', async ({ page }) => {
    /* Arrange */
    const invoice = await createInvoice(page);
    dbExec(
      "INSERT INTO ip_settings (setting_key, setting_value) VALUES ('smtp_mail_from', 'noreply@example.test')"
      + ' ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
    );

    /* Act */
    const body = await (await page.goto(`/mailer/invoice/${invoice.id}`)).text();

    /* Assert */
    expect(body).toContain('noreply@example.test');
  });

  test('it falls back to the current user email when smtp mail from is empty', async ({ page }) => {
    /* Arrange */
    const invoice = await createInvoice(page);
    dbExec("UPDATE ip_settings SET setting_value = '' WHERE setting_key = 'smtp_mail_from'");

    /* Act */
    const body = await (await page.goto(`/mailer/invoice/${invoice.id}`)).text();

    /* Assert */
    expect(body).toContain('admin@test.local');
  });
});

test.describe('Mailer — guest access', () => {
  test.use({ storageState: { cookies: [], origins: [] } });

  test('it redirects a guest away from the mailer', async ({ page }) => {
    /* Arrange + Act */
    await page.goto('/mailer/invoice/1');

    /* Assert */
    await expect(page).toHaveURL(/\/sessions\/login/);
  });
});

test.describe('Mailer — the recipient list', () => {
  let recorder;
  const FORM = { subject: 'Invoice', body: 'Please pay.', cc: '', bcc: '', pdf_template: '' };
  const statusOf = (invoiceId) => Number(dbQuery(`SELECT invoice_status_id FROM ip_invoices WHERE invoice_id = ${invoiceId}`)[0].invoice_status_id);

  test.beforeEach(async () => {
    recorder = await startSmtpRecorder();
  });

  test.afterEach(() => {
    recorder?.stop();
    recorder = undefined;
  });

  test('it sends an invoice to every address of a list typed with spaces', async ({ page }) => {
    /* Arrange: the client form accepts "a, b" */
    const invoiceId = seedInvoiceRow(seedClientRow({ client_email: 'first@legit.test, second@legit.test' }));

    /* Act */
    const response = await page.request.post(`/mailer/send_invoice/${invoiceId}`, { form: FORM, maxRedirects: 0 });

    /* Assert: sent to both, back on the invoice, and marked as sent */
    expect(response.headers().location ?? '').toContain(`invoices/view/${invoiceId}`);
    const to = recorder.envelope().to.map((address) => address.toLowerCase());
    expect(to).toContain('first@legit.test');
    expect(to).toContain('second@legit.test');
    expect(statusOf(invoiceId)).toBe(2);
  });

  test('it returns to the form and sends nothing for a client without an email address', async ({ page }) => {
    /* Arrange: the column can hold NULL (imported clients) */
    const clientId = seedClientRow({ client_email: '' });
    dbExec(`UPDATE ip_clients SET client_email = NULL WHERE client_id = ${clientId}`);
    const invoiceId = seedInvoiceRow(clientId);

    /* Act */
    const response = await page.request.post(`/mailer/send_invoice/${invoiceId}`, { form: FORM, maxRedirects: 0 });

    /* Assert: no error page, nothing sent, the invoice is still a draft */
    expect(await response.text()).not.toMatch(/A PHP Error was encountered|Fatal error|Uncaught/i);
    expect(response.headers().location ?? '').toContain(`mailer/invoice/${invoiceId}`);
    expect(recorder.envelope().to).toEqual([]);
    expect(statusOf(invoiceId)).toBe(1);
  });
});
