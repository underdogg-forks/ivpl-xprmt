/**
 * Browser coverage for the Updates tab of the settings page
 * (application/modules/settings/views/partial_settings_updates.php): the
 * update check and the news panel, which ask GitHub first and fall back to the
 * legacy IDS hosts.
 *
 * The outgoing requests are answered by support/settings-updates.js, so each
 * test controls what the hosts return and no test depends on the network.
 */

import { test, expect } from '../test.js';
import {
  GITHUB_LATEST,
  GITHUB_RELEASES,
  IDS_COM_NEWS,
  IDS_COM_UPDATECHECK,
  IDS_ORG_NEWS,
  IDS_ORG_UPDATECHECK,
  openUpdatesTab,
  requestedFeeds,
  setInstalledVersion,
  stubReleaseFeeds,
} from '../support/settings-updates.js';

const INSTALLED = '1.8.0';
const NEWER_RELEASE = {
  tag_name: 'v1.9.0',
  name: '1.9.0',
  html_url: 'https://github.com/InvoicePlane/InvoicePlane/releases/tag/v1.9.0',
};
const INSTALLED_RELEASE = {
  tag_name: `v${INSTALLED}`,
  name: INSTALLED,
  html_url: `https://github.com/InvoicePlane/InvoicePlane/releases/tag/v${INSTALLED}`,
};

test.describe('Settings — updates tab', () => {
  test('it offers the release page when GitHub reports a newer version', async ({ page }) => {
    /* Arrange */
    setInstalledVersion(INSTALLED);
    const requested = await stubReleaseFeeds(page, { [GITHUB_LATEST]: NEWER_RELEASE, [GITHUB_RELEASES]: [] });

    /* Act */
    await openUpdatesTab(page);

    /* Assert */
    await expect(page.locator('#settings-updates input[readonly]')).toHaveValue(INSTALLED);
    await expect(page.locator('#updatecheck-updates-available')).toBeVisible();
    await expect(page.locator('#updatecheck-updates-available')).toHaveAttribute('href', NEWER_RELEASE.html_url);
    await expect(page.locator('#updatecheck-loading')).toBeHidden();
    await expect(page.locator('#updatecheck-no-updates')).toBeHidden();
    await expect(page.locator('#updatecheck-failed')).toBeHidden();
    expect(requestedFeeds(requested)).toEqual([GITHUB_RELEASES, GITHUB_LATEST]);
  });

  test('it reports no updates when GitHub reports the installed version', async ({ page }) => {
    /* Arrange */
    setInstalledVersion(INSTALLED);
    const requested = await stubReleaseFeeds(page, { [GITHUB_LATEST]: INSTALLED_RELEASE, [GITHUB_RELEASES]: [] });

    /* Act */
    await openUpdatesTab(page);

    /* Assert */
    await expect(page.locator('#updatecheck-no-updates')).toBeVisible();
    await expect(page.locator('#updatecheck-loading')).toBeHidden();
    await expect(page.locator('#updatecheck-updates-available')).toBeHidden();
    await expect(page.locator('#updatecheck-failed')).toBeHidden();
    expect(requestedFeeds(requested)).toEqual([GITHUB_RELEASES, GITHUB_LATEST]);
  });

  test('it lists the GitHub releases as news', async ({ page }) => {
    /* Arrange */
    setInstalledVersion(INSTALLED);
    const releases = [
      { name: '1.9.0 <b id="injected-markup">bold</b>', tag_name: 'v1.9.0', published_at: '2026-01-02T10:00:00Z', prerelease: false },
      { name: '1.9.0-rc1', tag_name: 'v1.9.0-rc1', published_at: '2025-12-24T10:00:00Z', prerelease: true },
    ];
    const requested = await stubReleaseFeeds(page, { [GITHUB_LATEST]: INSTALLED_RELEASE, [GITHUB_RELEASES]: releases });

    /* Act */
    await openUpdatesTab(page);

    /* Assert */
    const news = page.locator('#ipnews-container .alert');
    await expect(news).toHaveCount(2);
    await expect(news.nth(0)).toHaveClass(/\balert-success\b/);
    await expect(news.nth(0).locator('b')).toHaveText('RELEASE NOTICE - 1.9.0 <b id="injected-markup">bold</b>');
    await expect(news.nth(0).locator('small')).toContainText('2026-01-02');
    await expect(news.nth(1)).toHaveClass(/\balert-default\b/);
    await expect(news.nth(1).locator('b')).toHaveText('RELEASE NOTICE - 1.9.0-rc1');
    await expect(news.nth(1).locator('small')).toContainText('2025-12-24');
    await expect(page.locator('#injected-markup')).toHaveCount(0);
    await expect(page.locator('#ipnews-loading')).toBeHidden();
    await expect(page.locator('#ipnews-failed')).toBeHidden();
    const newsRequest = requested.find((url) => `${url.hostname}${url.pathname}` === GITHUB_RELEASES);
    expect(newsRequest.search).toBe('?per_page=5');
  });
});

test.describe('Settings — updates tab, GitHub unreachable', () => {
  // The unreachable hosts are the subject here, and the browser logs each failed request as a console error.
  test.use({ allowBrowserErrors: true });

  test('it falls back to the first IDS host when GitHub is unreachable', async ({ page }) => {
    /* Arrange */
    setInstalledVersion(INSTALLED);
    const legacyNews = [{ type: 'info', title: 'Legacy notice', text: 'From the IDS host', newsdate: { date: '2026-02-03 00:00:00' } }];
    const requested = await stubReleaseFeeds(page, {
      [IDS_COM_UPDATECHECK]: { current_version: '1.9.0' },
      [IDS_COM_NEWS]: legacyNews,
    });

    /* Act */
    await openUpdatesTab(page);

    /* Assert */
    await expect(page.locator('#updatecheck-updates-available')).toBeVisible();
    await expect(page.locator('#updatecheck-updates-available')).toHaveAttribute('href', 'https://www.invoiceplane.com/downloads');
    await expect(page.locator('#updatecheck-failed')).toBeHidden();
    const news = page.locator('#ipnews-container .alert');
    await expect(news).toHaveCount(1);
    await expect(news).toHaveClass(/\balert-info\b/);
    await expect(news.locator('b').first()).toHaveText('Legacy notice');
    await expect(news).toContainText('From the IDS host');
    await expect(page.locator('#ipnews-loading')).toBeHidden();
    await expect(page.locator('#ipnews-failed')).toBeHidden();
    expect(requestedFeeds(requested)).toEqual([GITHUB_RELEASES, GITHUB_LATEST, IDS_COM_NEWS, IDS_COM_UPDATECHECK]);
    const updateCheck = requested.find((url) => `${url.hostname}${url.pathname}` === IDS_COM_UPDATECHECK);
    expect(updateCheck.searchParams.get('cv')).toBe(INSTALLED);
  });

  test('it shows the failed state when no host answers', async ({ page }) => {
    /* Arrange */
    setInstalledVersion(INSTALLED);
    const requested = await stubReleaseFeeds(page);

    /* Act */
    await openUpdatesTab(page);

    /* Assert */
    await expect(page.locator('#updatecheck-failed')).toBeVisible();
    await expect(page.locator('#updatecheck-loading')).toBeHidden();
    await expect(page.locator('#updatecheck-updates-available')).toBeHidden();
    await expect(page.locator('#updatecheck-no-updates')).toBeHidden();
    await expect(page.locator('#ipnews-failed')).toBeVisible();
    await expect(page.locator('#ipnews-loading')).toBeHidden();
    await expect(page.locator('#ipnews-container .alert')).toHaveCount(0);
    expect(requestedFeeds(requested)).toEqual([
      GITHUB_RELEASES,
      GITHUB_LATEST,
      IDS_COM_NEWS,
      IDS_COM_UPDATECHECK,
      IDS_ORG_NEWS,
      IDS_ORG_UPDATECHECK,
    ]);
  });
});
