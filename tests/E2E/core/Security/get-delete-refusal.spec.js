/**
 * Browser-side mirror of tests/Feature/Core/Security/GetDeleteRefusalTest.php: delete actions are state-changing and
 * must refuse anything but a POST, so a link, an image tag or a prefetch on another site cannot delete a record.
 * Base_Controller answers a non-POST request whose URL contains "delete" with a 404 before the controller runs.
 */

import { test, expect } from '../../test.js';
import { postForm } from '../../support/http.js';
import { dbInsert } from '../../support/db.js';
import { uniq } from '../../support/fixtures.js';
import { count } from '../../support/quotes.js';

const now = () => new Date().toISOString().slice(0, 19).replace('T', ' ');

const DELETE_ACTIONS = {
  import: ['/import/delete/', 'ip_imports', 'import_id', () => ({ import_date: now() })],
  'invoice group': ['/invoice_groups/delete/', 'ip_invoice_groups', 'invoice_group_id', () => ({ invoice_group_name: uniq('Group'), invoice_group_identifier_format: '{{{id}}}', invoice_group_next_id: 1, invoice_group_left_pad: 0 })],
  'custom value': ['/custom_values/delete/', 'ip_custom_values', 'custom_values_id', () => ({ custom_values_field: 9999, custom_values_value: 'v' })],
};

test.describe('Delete actions — request method', () => {
  for (const [label, [path, table, key, row]] of Object.entries(DELETE_ACTIONS)) {
    test(`it answers a get request with 404 and keeps the row (${label})`, async ({ page }) => {
      /* Arrange */
      const id = dbInsert(table, row());

      /* Act */
      const response = await page.request.get(`${path}${id}`, { maxRedirects: 0 });

      /* Assert */
      expect(response.status()).toBe(404);
      expect(count(table, `${key} = ${id}`)).toBe(1);
    });

    test(`it deletes the row with a post request (${label})`, async ({ page }) => {
      /* Arrange: positive control */
      const id = dbInsert(table, row());

      /* Act */
      await postForm(page, `${path}${id}`);

      /* Assert */
      expect(count(table, `${key} = ${id}`)).toBe(0);
    });
  }
});
