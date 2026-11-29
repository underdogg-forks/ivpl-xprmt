/**
 * Browser-side mirror of tests/Feature/Core/Security/MailerCcBccCronTest.php (GHSA-qw48-r3gw-gc45, cron path): the
 * recurring-invoice cron e-mails the new invoice with the CC/BCC of the configured e-mail template. A template copy
 * address outside the organisation domain is refused without aborting the cron run, and the domain that authorises
 * copies comes from smtp_mail_from, not from the template's own From address. The mail goes to a local recording
 * SMTP server, so the assertions read the envelope that was actually sent.
 */

import { test, expect } from '../../test.js';
import { dbInsert } from '../../support/db.js';
import { uniq } from '../../support/fixtures.js';
import { seedInvoiceRow } from '../../support/invoices.js';
import { count, seedClientRow, setSetting } from '../../support/quotes.js';
import { startSmtpRecorder } from '../../support/smtp.js';

const CRON = '/invoices/cron/recur/the-real-key';
const yesterday = () => new Date(Date.now() - 864e5).toISOString().slice(0, 10);
const lowerCase = (addresses) => addresses.map((address) => address.toLowerCase());

let recorder;

async function prepareCron(templateCc, templateFrom) {
  recorder = await startSmtpRecorder();
  const templateId = dbInsert('ip_email_templates', {
    email_template_title: 'Cron template',
    email_template_type: 'invoice',
    email_template_body: 'Please pay.',
    email_template_subject: 'Invoice',
    email_template_from_name: 'Billing',
    email_template_from_email: templateFrom,
    email_template_cc: templateCc,
    email_template_bcc: '',
  });
  setSetting('cron_key', 'the-real-key');
  setSetting('invoices_due_after', '30');
  setSetting('automatic_email_on_recur', '1');
  setSetting('email_invoice_template', String(templateId));
}

function seedRecurringInvoice(clientEmail = 'client@legit.test') {
  const clientId = seedClientRow({ client_name: uniq('Legit Client'), client_email: clientEmail });
  const invoiceId = seedInvoiceRow(clientId, { invoice_number: uniq('CRON-SRC') });
  dbInsert('ip_invoices_recurring', {
    invoice_id: invoiceId,
    recur_start_date: yesterday(),
    recur_end_date: null,
    recur_frequency: '1M',
    recur_next_date: yesterday(),
  });

  return clientId;
}

test.afterEach(() => {
  recorder?.stop();
  recorder = undefined;
});

test.describe('Mailer CC/BCC — recurring invoice cron', () => {
  test('it refuses an outside template copy without aborting the cron run', async ({ page }) => {
    /* Arrange: two recurring invoices are due; the template copies an outside address */
    await prepareCron('outsider@external.test', 'billing@company.test');
    const first = seedRecurringInvoice();
    const second = seedRecurringInvoice();

    /* Act */
    const response = await page.request.get(CRON);

    /* Assert: the run finished, both new invoices exist, nothing was sent */
    expect(response.status()).toBeLessThan(400);
    expect(await response.text()).not.toMatch(/A PHP Error was encountered|Fatal error|Uncaught/i);
    expect(count('ip_invoices', `client_id = ${first}`)).toBe(2);
    expect(count('ip_invoices', `client_id = ${second}`)).toBe(2);
    expect(recorder.envelope().to).toEqual([]);
  });

  test('it does not let the template sender domain authorise a copy', async ({ page }) => {
    /* Arrange: template From and CC are both on external.test, smtp_mail_from is company.test */
    await prepareCron('partner@external.test', 'tpl@external.test');
    const clientId = seedRecurringInvoice();

    /* Act */
    await page.request.get(CRON);

    /* Assert: the run reached the invoice, and the outside address is on no envelope */
    expect(count('ip_invoices', `client_id = ${clientId}`)).toBe(2);
    expect(lowerCase(recorder.envelope().to)).not.toContain('partner@external.test');
  });

  test('it delivers a template copy inside the organisation domain', async ({ page }) => {
    /* Arrange: positive control */
    await prepareCron('boss@company.test', 'tpl@external.test');
    seedRecurringInvoice();

    /* Act */
    await page.request.get(CRON);

    /* Assert */
    const to = lowerCase(recorder.envelope().to);
    expect(to).toContain('client@legit.test');
    expect(to).toContain('boss@company.test');
  });

  test('it does not abort the cron run for a recurring invoice with an invalid client address', async ({ page }) => {
    /* Arrange: one client address is not an e-mail address; the other invoice must still be processed */
    await prepareCron('boss@company.test', 'tpl@external.test');
    const bad = seedRecurringInvoice('not-an-email');
    const good = seedRecurringInvoice();

    /* Act */
    const response = await page.request.get(CRON);

    /* Assert: redirect() would have exited the run after the first failure */
    expect(await response.text()).not.toMatch(/A PHP Error was encountered|Fatal error|Uncaught/i);
    expect(count('ip_invoices', `client_id = ${bad}`)).toBe(2);
    expect(count('ip_invoices', `client_id = ${good}`)).toBe(2);
    expect(lowerCase(recorder.envelope().to)).toContain('client@legit.test');
  });
});
