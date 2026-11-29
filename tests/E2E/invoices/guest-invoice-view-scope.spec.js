/**
 * Browser-side mirror of tests/Feature/Invoices/GuestInvoiceViewScopeTest.php: guest/invoices/view/<id> serves a
 * portal user only the invoices of the clients assigned to the account, even for an invoice that is otherwise visible
 * (sent, not a draft) (CWE-639 / CWE-862). The portal user logs in for real in a context of their own.
 */

import { test, expect } from '../test.js';
import { dbExec } from '../support/db.js';
import { invoiceRow, seedInvoiceRow } from '../support/invoices.js';
import { guestSession, seedClientRow } from '../support/quotes.js';

const SENT = 2;

/** Two clients with a sent invoice each, and a logged-in portal user assigned to the first. */
async function portal(browser) {
  const own = seedClientRow({ client_name: 'Own Client' });
  const foreign = seedClientRow({ client_name: 'Foreign Client Ltd' });
  const ownInvoice = seedInvoiceRow(own, { invoice_number: 'INV-OWN-VIEW', invoice_status_id: SENT });
  const foreignInvoice = seedInvoiceRow(foreign, { invoice_number: 'INV-FOREIGN-VIEW', invoice_status_id: SENT });
  dbExec(`UPDATE ip_invoice_amounts SET invoice_balance = 10 WHERE invoice_id IN (${ownInvoice}, ${foreignInvoice})`);
  const { context } = await guestSession(browser, own);

  return { ownInvoice, foreignInvoice, api: context.request, context };
}

test.describe('Guest invoices — view scope', () => {
  test('it serves a guest the invoice of an assigned client', async ({ browser }) => {
    /* Arrange */
    const { ownInvoice, api, context } = await portal(browser);

    /* Act */
    const response = await api.get(`/guest/invoices/view/${ownInvoice}`);

    /* Assert: positive control, the page is the right invoice */
    expect(response.status()).toBe(200);
    expect(await response.text()).toContain('INV-OWN-VIEW');
    await context.close();
  });

  test('it answers 404 for an invoice of another client and leaks nothing', async ({ browser }) => {
    /* Arrange */
    const { foreignInvoice, api, context } = await portal(browser);

    /* Act */
    const response = await api.get(`/guest/invoices/view/${foreignInvoice}`);
    const body = await response.text();

    /* Assert */
    expect(response.status()).toBe(404);
    expect(body).not.toContain('INV-FOREIGN-VIEW');
    expect(body).not.toContain('Foreign Client Ltd');
    await context.close();
  });

  test('it does not mark the foreign invoice as viewed', async ({ browser }) => {
    /* Arrange */
    const { foreignInvoice, api, context } = await portal(browser);

    /* Act */
    await api.get(`/guest/invoices/view/${foreignInvoice}`);

    /* Assert */
    expect(Number(invoiceRow(foreignInvoice).invoice_status_id)).toBe(SENT);
    await context.close();
  });
});
