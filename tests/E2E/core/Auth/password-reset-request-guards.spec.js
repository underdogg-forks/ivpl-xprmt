/**
 * Browser-side mirror of tests/Feature/Core/Auth/PasswordResetRequestGuardsTest.php: the password-reset request form
 * (POST sessions/passwordreset, btn_reset) issues a token only when the request passes the bot check and both rate
 * limits. A refused request must leave the account without a token; the positive control proves a plain request gets one.
 */

import { createHash } from 'node:crypto';
import { test, expect } from '../../test.js';
import { seedUser } from '../../support/fixtures.js';
import { dbInsert, dbQuery } from '../../support/db.js';

test.use({ storageState: { cookies: [], origins: [] } });

const EMAIL = 'reset.me@test.local';
// The server sees the browser on one of the two loopback addresses, depending on how "localhost" resolves.
const LOOPBACK = ['127.0.0.1', '::1', '::ffff:127.0.0.1'];

const sha256 = (value) => createHash('sha256').update(value).digest('hex');
const now = () => new Date().toISOString().slice(0, 19).replace('T', ' ');
const usedUp = (loginName, attempts) => dbInsert('ip_login_log', { login_name: loginName, log_count: attempts, log_create_timestamp: now() });
const storedToken = (userId) => dbQuery(`SELECT user_passwordreset_token FROM ip_users WHERE user_id = ${userId}`)[0].user_passwordreset_token ?? '';
const requestReset = (page, email, headers = {}) => page.request.post('/sessions/passwordreset', { form: { btn_reset: '1', email }, headers, maxRedirects: 0 });

test.describe('Password reset request — guards', () => {
  test('it issues a token for an ordinary request', async ({ page }) => {
    /* Arrange */
    const user = seedUser({ user_email: EMAIL });

    /* Act: positive control */
    await requestReset(page, EMAIL);

    /* Assert */
    expect(storedToken(user.id), 'an ordinary request must be issued a reset token').not.toBe('');
  });

  test('it issues no token to an automated client', async ({ page }) => {
    /* Arrange */
    const user = seedUser({ user_email: EMAIL });

    /* Act */
    await requestReset(page, EMAIL, { 'User-Agent': 'curl/8.5.0' });

    /* Assert */
    expect(storedToken(user.id)).toBe('');
  });

  test('it issues no token once the ip has used up its attempts', async ({ page }) => {
    /* Arrange: the default limit is 5 requests per hour per IP */
    const user = seedUser({ user_email: EMAIL });
    for (const address of LOOPBACK) usedUp(`password_reset_ip:${sha256(address)}`, 5);

    /* Act */
    await requestReset(page, EMAIL);

    /* Assert */
    expect(storedToken(user.id)).toBe('');
  });

  test('it issues no token once the email has used up its attempts whatever its case', async ({ page }) => {
    /* Arrange: the default limit is 3 requests per hour per address, counted case-insensitively */
    const user = seedUser({ user_email: EMAIL });
    usedUp(`password_reset_email:${sha256(EMAIL.toLowerCase())}`, 3);

    /* Act: the same address typed in upper case */
    await requestReset(page, EMAIL.toUpperCase());

    /* Assert */
    expect(storedToken(user.id)).toBe('');
  });

  test('it counts the ip limit per address not globally', async ({ page }) => {
    /* Arrange: a browser cannot choose its REMOTE_ADDR, so the roles are swapped against the PHPUnit test: another
     * address has used up its attempts and this request comes from the loopback address */
    const user = seedUser({ user_email: EMAIL });
    usedUp(`password_reset_ip:${sha256('203.0.113.9')}`, 5);

    /* Act */
    await requestReset(page, EMAIL);

    /* Assert */
    expect(storedToken(user.id)).not.toBe('');
  });
});
