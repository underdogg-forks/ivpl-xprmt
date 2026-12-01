/**
 * Browser coverage for the recurring-invoice cron endpoint
 * (/invoices/cron/recur/{key}) on application/modules/invoices/controllers/Cron.php.
 * Mirrors tests/Feature/Invoices/CronRecurControllerTest.php. This route is
 * unauthenticated and gated purely by the `cron_key` setting.
 */

import { test, expect } from '../test.js';
import { createInvoice } from '../support/fixtures.js';
import { dbExec, dbInsert, dbQuery } from '../support/db.js';
import { seedInvoiceRow } from '../support/invoices.js';
import { seedClientRow, setSetting } from '../support/quotes.js';
import { startSmtpRecorder } from '../support/smtp.js';

const CRON_KEY = 'the-real-key';
const daysAgo = (n) => new Date(Date.now() - n * 864e5).toISOString().slice(0, 10);
const daysAhead = (n) => new Date(Date.now() + n * 864e5).toISOString().slice(0, 10);

test.beforeEach(() => {
  dbExec(
    `INSERT INTO ip_settings (setting_key, setting_value) VALUES ('cron_key', '${CRON_KEY}')`
    + ' ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
  );
});

async function seedRecurringInvoice(page, overrides = {}) {
  const invoice = await createInvoice(page);
  const recurringId = dbInsert('ip_invoices_recurring', {
    invoice_id: invoice.id,
    recur_start_date: daysAgo(1),
    recur_frequency: '1M',
    recur_next_date: daysAgo(1),
    ...overrides,
  });

  return { clientId: invoice.clientId, invoiceId: invoice.id, recurringId };
}

const invoiceCount = (clientId) =>
  Number(dbQuery(`SELECT COUNT(*) AS n FROM ip_invoices WHERE client_id = ${clientId}`)[0].n);

test.describe('Cron recur — key auth', () => {
  test('it returns 500 for a wrong cron key', async ({ page }) => {
    /* Arrange */
    const seeded = await seedRecurringInvoice(page);

    /* Act */
    const response = await page.request.get('/invoices/cron/recur/wrong-key');

    /* Assert */
    expect(response.status()).toBe(500);
    expect(invoiceCount(seeded.clientId)).toBe(1);
  });

  test('it returns 500 for a missing cron key', async ({ page }) => {
    /* Arrange + Act */
    const response = await page.request.get('/invoices/cron/recur');

    /* Assert */
    expect(response.status()).toBe(500);
  });
});

test.describe('Cron recur — generation', () => {
  test('it generates a due recurring invoice with the correct cron key', async ({ page }) => {
    /* Arrange */
    const seeded = await seedRecurringInvoice(page);

    /* Act */
    const response = await page.request.get(`/invoices/cron/recur/${CRON_KEY}`);

    /* Assert */
    expect(response.status()).toBeLessThan(400);
    expect(invoiceCount(seeded.clientId)).toBe(2);
    expect(dbQuery(`SELECT recur_next_date FROM ip_invoices_recurring WHERE invoice_recurring_id = ${seeded.recurringId}`)[0].recur_next_date)
      .not.toBe(daysAgo(1));
  });

  test('it does not generate an invoice for a not yet due recurring invoice', async ({ page }) => {
    /* Arrange */
    const seeded = await seedRecurringInvoice(page, { recur_next_date: daysAhead(10) });

    /* Act */
    await page.request.get(`/invoices/cron/recur/${CRON_KEY}`);

    /* Assert */
    expect(invoiceCount(seeded.clientId)).toBe(1);
  });

  test('it does not generate an invoice for an expired recurring series', async ({ page }) => {
    /* Arrange */
    const seeded = await seedRecurringInvoice(page, { recur_end_date: daysAgo(1) });

    /* Act */
    await page.request.get(`/invoices/cron/recur/${CRON_KEY}`);

    /* Assert */
    expect(invoiceCount(seeded.clientId)).toBe(1);
  });
});

test.describe('Cron recur — e-mailing the new invoice', () => {
  let recorder;

  /** A due recurring invoice of a client with the given address; returns the client id. */
  const seedDueInvoiceFor = (clientEmail) => {
    const clientId = seedClientRow({ client_email: clientEmail ?? '' });
    if (clientEmail === null) dbExec(`UPDATE ip_clients SET client_email = NULL WHERE client_id = ${clientId}`);
    const invoiceId = seedInvoiceRow(clientId);
    dbInsert('ip_invoices_recurring', {
      invoice_id: invoiceId,
      recur_start_date: daysAgo(1),
      recur_frequency: '1M',
      recur_next_date: daysAgo(1),
    });

    return clientId;
  };
  const invoicesWithStatus = (clientId, statusId) =>
    Number(dbQuery(`SELECT COUNT(*) AS n FROM ip_invoices WHERE client_id = ${clientId} AND invoice_status_id = ${statusId}`)[0].n);
  const lowerCase = (addresses) => addresses.map((address) => address.toLowerCase());

  test.beforeEach(async () => {
    recorder = await startSmtpRecorder();
    const templateId = dbInsert('ip_email_templates', {
      email_template_title: 'Recurring invoice',
      email_template_type: 'invoice',
      email_template_body: 'Please pay.',
      email_template_subject: 'Invoice',
      email_template_from_name: 'Billing',
      email_template_from_email: 'billing@company.test',
      email_template_cc: '',
      email_template_bcc: '',
    });
    setSetting('invoices_due_after', '30');
    setSetting('automatic_email_on_recur', '1');
    setSetting('email_invoice_template', String(templateId));
  });

  test.afterEach(() => {
    recorder?.stop();
    recorder = undefined;
    setSetting('automatic_email_on_recur', '0');
  });

  test('it emails the new invoice to every address of a list typed with spaces', async ({ page }) => {
    /* Arrange: the client form accepts "a, b"; the cron must be able to send to it */
    const clientId = seedDueInvoiceFor('first@legit.test, second@legit.test');

    /* Act */
    const response = await page.request.get(`/invoices/cron/recur/${CRON_KEY}`);

    /* Assert: both addresses are in the envelope and the new invoice is marked as sent */
    expect(await response.text()).not.toMatch(/A PHP Error was encountered|Fatal error|Uncaught/i);
    const to = lowerCase(recorder.envelope().to);
    expect(to).toContain('first@legit.test');
    expect(to).toContain('second@legit.test');
    expect(invoicesWithStatus(clientId, 2)).toBe(1);
  });

  for (const [label, clientEmail] of [['no address stored', null], ['empty address', ''], ['only spaces', '  ']]) {
    test(`it finishes the run when a client has no email address (${label})`, async ({ page }) => {
      /* Arrange: the first due invoice belongs to a client without an address, the second to one with */
      const without = seedDueInvoiceFor(clientEmail);
      const withAddress = seedDueInvoiceFor('client@legit.test');

      /* Act */
      const response = await page.request.get(`/invoices/cron/recur/${CRON_KEY}`);

      /* Assert: both invoices were generated; the one without an address stays a draft, the other was sent */
      expect(await response.text()).not.toMatch(/A PHP Error was encountered|Fatal error|Uncaught/i);
      expect(invoiceCount(without)).toBe(2);
      expect(invoicesWithStatus(without, 1)).toBe(2);
      expect(invoicesWithStatus(withAddress, 2)).toBe(1);
      expect(lowerCase(recorder.envelope().to)).toContain('client@legit.test');
    });
  }
});
