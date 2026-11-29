/**
 * Browser-side mirror of tests/Feature/Core/Users/UsersFormAuthorizationTest.php: only the primary administrator edits
 * another user's record through users/form, and nobody changes their own role through it. A "peer administrator" is a
 * second administrator who logs in for real in a context of their own.
 */

import { test, expect } from '../test.js';
import { loginAs } from '../support/auth.js';
import { dbQuery } from '../support/db.js';
import { seedUser } from '../support/fixtures.js';
import { seedAdminUser } from '../support/quotes.js';

const userRow = (id) => dbQuery(`SELECT user_name, user_email, user_type FROM ip_users WHERE user_id = ${id}`)[0];
const redirectRoute = (response) => new URL(response.headers().location, 'http://localhost').pathname.replace(/^\/index\.php/, '').replace(/^\/|\/$/g, '');
const save = (api, userId, fields) => api.post(`/users/form/${userId}`, { form: { user_language: 'system', btn_submit: '1', ...fields }, maxRedirects: 0 });

test.describe('Users form — a peer administrator', () => {
  test('it refuses a peer administrator posting to the primary administrators form and changes nothing', async ({ browser }) => {
    /* Arrange */
    const before = userRow(1);
    const { context } = await loginAs(browser, seedAdminUser().email, 'password');

    /* Act */
    const response = await save(context.request, 1, { user_type: '2', user_name: 'Hijacked', user_email: 'hijacked@test.local' });

    /* Assert */
    expect(response.status()).toBe(403);
    expect(userRow(1)).toEqual(before);
    await context.close();
  });

  test('it refuses a peer administrator opening the primary administrators form without leaking the record', async ({ browser }) => {
    /* Arrange */
    const primary = userRow(1);
    const { context } = await loginAs(browser, seedAdminUser().email, 'password');

    /* Act */
    const response = await context.request.get('/users/form/1', { maxRedirects: 0 });

    /* Assert */
    expect(response.status()).toBe(403);
    expect(await response.text()).not.toContain(primary.user_email);
    await context.close();
  });

  test('it does not let an administrator change their own role through the form', async ({ browser }) => {
    /* Arrange */
    const self = seedAdminUser();
    const { user_name: name } = userRow(self.userId);
    const { context } = await loginAs(browser, self.email, 'password');

    /* Act */
    const response = await save(context.request, self.userId, { user_type: '2', user_name: name, user_email: self.email });

    /* Assert: the save goes through, the role does not move */
    expect(redirectRoute(response)).toBe('users');
    expect(Number(userRow(self.userId).user_type)).toBe(1);
    await context.close();
  });
});

test.describe('Users form — the primary administrator', () => {
  test('it lets the primary administrator change another users role', async ({ page }) => {
    /* Arrange: positive control, so the refusals above are not simply "everything fails" */
    const other = seedUser({ user_type: 2, user_name: 'Other User', user_email: 'other@test.local' });

    /* Act */
    const response = await save(page.request, other.id, { user_type: '1', user_name: 'Other User', user_email: 'other@test.local' });

    /* Assert */
    expect(redirectRoute(response)).toBe('users');
    expect(Number(userRow(other.id).user_type)).toBe(1);
  });
});
