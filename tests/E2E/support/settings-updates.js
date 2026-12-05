/**
 * Helpers for the Updates tab of the settings page
 * (application/modules/settings/views/partial_settings_updates.php).
 *
 * The tab's inline script asks GitHub for the latest release and the release
 * list, and falls back to the two legacy IDS hosts. No test may reach those
 * hosts for real, so every request to them is answered here.
 */

import { dbExec } from './db.js';

export const GITHUB_LATEST = 'api.github.com/repos/InvoicePlane/InvoicePlane/releases/latest';
export const GITHUB_RELEASES = 'api.github.com/repos/InvoicePlane/InvoicePlane/releases';
export const IDS_COM_UPDATECHECK = 'ids.invoiceplane.com/updatecheck';
export const IDS_ORG_UPDATECHECK = 'ids.invoiceplane.org/updatecheck';
export const IDS_COM_NEWS = 'ids.invoiceplane.com/get_news';
export const IDS_ORG_NEWS = 'ids.invoiceplane.org/get_news';

const FEED_HOSTS = ['api.github.com', 'ids.invoiceplane.com', 'ids.invoiceplane.org'];

// The page asks these hosts cross-origin: without this header the browser discards the stubbed answer.
const CORS = { 'access-control-allow-origin': '*' };

/**
 * Answer every request to the release and IDS hosts. `answers` maps a feed
 * (hostname + pathname, one of the constants above) to the JSON it returns.
 * A feed that is not listed fails as an unreachable host does, which the
 * browser reports as a console error: a test that does not expect a request
 * therefore fails on it, unless it opted out with `allowBrowserErrors`.
 *
 * Call it before the page is loaded. Returns the list of requested URLs,
 * filled as the requests come in.
 */
export async function stubReleaseFeeds(page, answers = {}) {
  const requested = [];

  await page.route(
    (url) => FEED_HOSTS.includes(url.hostname),
    (route) => {
      const url = new URL(route.request().url());
      const feed = `${url.hostname}${url.pathname}`;
      requested.push(url);

      return Object.hasOwn(answers, feed)
        ? route.fulfill({ status: 200, headers: CORS, json: answers[feed] })
        : route.abort('failed');
    },
  );

  return requested;
}

/** The feeds (hostname + pathname) asked so far, sorted. */
export const requestedFeeds = (requested) => requested.map((url) => `${url.hostname}${url.pathname}`).sort();

/**
 * Make the application report this version as installed. Mdl_settings::load_settings() overwrites the
 * current_version setting on every request with the version taken from the newest ip_versions row
 * (the part of version_file between the first underscore and ".sql"), so that row is what has to be set.
 */
export function setInstalledVersion(version) {
  dbExec('DELETE FROM ip_versions');
  dbExec(
    'INSERT INTO ip_versions (version_date_applied, version_file, version_sql_errors)'
    + ` VALUES (UNIX_TIMESTAMP(), '999_${version}.sql', 0)`,
  );
}

/** Load the settings page and show its Updates tab. */
export async function openUpdatesTab(page) {
  await page.goto('/settings');
  await page.locator('#settings-tabs a[href="#settings-updates"]').click();
}
