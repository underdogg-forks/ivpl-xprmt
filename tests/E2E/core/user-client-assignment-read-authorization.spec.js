/**
 * Browser-side mirror of tests/Feature/Core/Users/UserClientAssignmentReadAuthorizationTest.php (GHSA-5rqm-w9p8-gp7w
 * completion, GHSA-ppgp-rvmx-2wp5): the primary administrator may read anyone's client assignments, everybody else
 * only their own. Both endpoints that list them are checked:
 *
 *  - GET users/ajax/modal_add_user_client/<user_id>  (the complement: clients not yet assigned)
 *  - GET user_clients/user/<user_id>                 (the assignment page itself)
 *
 * A "secondary admin" is a second administrator who logs in for real in a context of their own.
 */

import { test, expect } from '../test.js';
import { loginAs } from '../support/auth.js';
import { dbInsert } from '../support/db.js';
import { count, seedAdminUser, seedClientRow } from '../support/quotes.js';

const XHR = { 'X-Requested-With': 'XMLHttpRequest' };
const SECRET_CLIENT = 'Confidential Client Ltd';

const ENDPOINTS = {
  modal: (api, userId) => api.get(`/users/ajax/modal_add_user_client/${userId}`, { headers: XHR, maxRedirects: 0 }),
  page: (api, userId) => api.get(`/user_clients/user/${userId}`, { maxRedirects: 0 }),
};

/** An administrator (not the primary one) with the secret client assigned. */
function adminWithOneClient() {
  const admin = seedAdminUser();
  const clientId = seedClientRow({ client_name: SECRET_CLIENT });
  dbInsert('ip_user_clients', { user_id: admin.userId, client_id: clientId });

  return { ...admin, clientId };
}

/** Log `admin` in; returns the request context of that session. The caller closes the context. */
async function sessionOf(browser, admin) {
  const { context } = await loginAs(browser, admin.email, 'password');

  return { api: context.request, context };
}

test.describe('User client assignments — reading as a secondary admin', () => {
  test('it refuses a secondary admin reading another users assignments', async ({ browser }) => {
    /* Arrange */
    const victim = adminWithOneClient();
    const { api, context } = await sessionOf(browser, seedAdminUser());

    for (const [endpoint, read] of Object.entries(ENDPOINTS)) {
      /* Act */
      const response = await read(api, victim.userId);
      const body = await response.text();

      /* Assert */
      expect(response.status(), endpoint).toBe(403);
      expect(body, endpoint).toContain('Access denied');
      expect(body, endpoint).not.toContain(SECRET_CLIENT);
    }
    await context.close();
  });

  test('it refuses a secondary admin reading the primary administrators assignments', async ({ browser }) => {
    /* Arrange */
    const clientId = seedClientRow({ client_name: SECRET_CLIENT });
    dbInsert('ip_user_clients', { user_id: 1, client_id: clientId });
    const { api, context } = await sessionOf(browser, seedAdminUser());

    for (const [endpoint, read] of Object.entries(ENDPOINTS)) {
      /* Act */
      const response = await read(api, 1);
      const body = await response.text();

      /* Assert: refused by the authorisation (a 403, not a redirect to the login page), with the reason shown and
       * nothing of the primary administrator's assignments in the body or changed in the database */
      expect(response.status(), endpoint).toBe(403);
      expect(body, endpoint).toContain('Access denied');
      expect(body, endpoint).not.toContain(SECRET_CLIENT);
      expect(count('ip_user_clients', `user_id = 1 AND client_id = ${clientId}`), endpoint).toBe(1);
    }
    await context.close();
  });

  test('it serves an admin their own assignments', async ({ browser }) => {
    /* Arrange */
    const own = adminWithOneClient();
    const { api, context } = await sessionOf(browser, own);

    /* Act */
    const modal = await ENDPOINTS.modal(api, own.userId);
    const page = await ENDPOINTS.page(api, own.userId);

    /* Assert: the modal lists the clients that are not assigned yet, the page the ones that are */
    expect(modal.status()).toBe(200);
    expect(await modal.text()).not.toContain(SECRET_CLIENT);
    expect(page.status()).toBe(200);
    expect(await page.text()).toContain(SECRET_CLIENT);
    await context.close();
  });

  test('it opens the new user client modal before any assignment is staged', async ({ browser }) => {
    /* Arrange: Users::form requests the modal without a user id while a user is being created */
    seedClientRow({ client_name: SECRET_CLIENT });
    const { api, context } = await sessionOf(browser, seedAdminUser());

    /* Act */
    const modal = await api.get('/users/ajax/modal_add_user_client', { headers: XHR });

    /* Assert: nothing stored is read, the modal offers the clients to choose from */
    expect(modal.status()).toBe(200);
    expect(await modal.text()).toContain(SECRET_CLIENT);
    await context.close();
  });

  test('it checks a non empty user id even when assignments are staged in the session', async ({ browser }) => {
    /* Arrange: a user is being created (a client staged in the session, the way the new-user form does it) while the
     * request names another user's id */
    const victim = adminWithOneClient();
    const { api, context } = await sessionOf(browser, seedAdminUser());
    const staged = await api.post('/users/ajax/save_user_client', { headers: XHR, form: { user_id: '', client_id: String(seedClientRow()) } });
    expect(staged.status()).toBe(200);

    /* Act */
    const response = await ENDPOINTS.modal(api, victim.userId);

    /* Assert: the id is authorised before the session-backed branch is chosen */
    expect(response.status()).toBe(403);
    expect(await response.text()).not.toContain(SECRET_CLIENT);
    await context.close();
  });
});

test.describe('User client assignments — reading as the primary admin', () => {
  test('it serves the primary administrator any users assignments', async ({ page }) => {
    /* Arrange */
    const victim = adminWithOneClient();

    /* Act */
    const modal = await ENDPOINTS.modal(page.request, victim.userId);
    const assignments = await ENDPOINTS.page(page.request, victim.userId);

    /* Assert */
    expect(modal.status()).toBe(200);
    expect(assignments.status()).toBe(200);
    expect(await assignments.text()).toContain(SECRET_CLIENT);
  });

  test('it refuses a non integer user id', async ({ page }) => {
    /* Arrange: "1.5" is authorised as user 1 by an (int) cast but would be stored and queried as 2 */
    const clientId = seedClientRow({ client_name: SECRET_CLIENT });
    dbInsert('ip_user_clients', { user_id: 1, client_id: clientId });

    /* Act */
    const modal = await ENDPOINTS.modal(page.request, '1.5');
    const assignments = await ENDPOINTS.page(page.request, '1.5');

    /* Assert: the modal answers 403; the assignment page redirects an id that matches no user before the
     * authorisation runs, or answers 403. Nothing is served. */
    expect(modal.status()).toBe(403);
    expect([303, 307, 403]).toContain(assignments.status());
    expect(await assignments.text()).not.toContain(SECRET_CLIENT);
  });

  test('it no longer routes the removed load user client table endpoint', async ({ page }) => {
    /* Arrange + Act */
    const response = await page.request.post('/users/ajax/load_user_client_table', { headers: XHR, form: { user_id: '1' }, maxRedirects: 0 });

    /* Assert: the endpoint listed assignments and rendered a view that no longer exists */
    expect(response.status()).toBe(404);
  });

  test('it does not reference the removed endpoint from the modal', async ({ page }) => {
    /* Arrange + Act */
    const response = await page.request.get('/users/ajax/modal_add_user_client/1', { headers: XHR });
    const body = await response.text();

    /* Assert: the modal only posts the assignment; the reload target #div_user_client_table does not exist */
    expect(response.status()).toBe(200);
    expect(body).not.toContain('load_user_client_table');
    expect(body).not.toContain('div_user_client_table');
  });
});
