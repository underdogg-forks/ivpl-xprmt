"use strict";

/*
 * Runs on the built-in Node test runner, no dependencies:
 *   node --test tests/js/
 *
 * Covers the inline script of application/modules/settings/views/partial_settings_updates.php: the update
 * check and the news panel on the settings page. They ask GitHub first and fall back to the two legacy IDS
 * hosts (ids.invoiceplane.com, then ids.invoiceplane.org), and end in a "failed" state when nothing answers.
 *
 * The script is inline PHP/JS, so its one script block is read from the view, its few PHP echoes are replaced by
 * fixed values and it is run against a fake jQuery that records every $.ajax() call and lets the test answer it.
 */

const test = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");

const VIEW = path.join(__dirname, "../../application/modules/settings/views/partial_settings_updates.php");

const SCRIPT_OPEN = "<script>";
const SCRIPT_CLOSE = "</script>";

const occurrences = (haystack, needle) => haystack.split(needle).length - 1;

/**
 * The view holds one inline script block, written as a bare <script>...</script> pair. It is cut out by the
 * position of those two literal tags, and a view that stops having exactly that shape fails here instead of
 * being half read.
 */
function inlineScript() {
    const php = fs.readFileSync(VIEW, "utf8");
    const lowered = php.toLowerCase();

    assert.equal(occurrences(lowered, "<script"), 1, "the view must hold exactly one script block");
    assert.equal(occurrences(lowered, "</script"), 1, "the view must hold exactly one script block");
    const start = php.indexOf(SCRIPT_OPEN);
    const end = php.indexOf(SCRIPT_CLOSE);
    assert.ok(start !== -1 && end > start, "the script block must be a bare <script>...</script> pair");

    return php
        .slice(start + SCRIPT_OPEN.length, end)
        .replace(/<\?php echo json_encode\(trans\('date'\)\); \?>/g, '"Date"')
        .replace(/<\?php echo trans\('date'\)\s*\?>/g, "Date")
        .replace(/<\?php echo json_encode\(\(string\) get_setting\('current_version'\)[^;]*; \?>/g, '"1.0.0"')
        .replace(/<\?php echo IP_DEBUG \? 'console\.log\(data\);' : ''; \?>/g, "")
        .replace(/<\?php[\s\S]*?\?>/g, "");
}

/**
 * Runs the page script once. `answer(options)` is called for every $.ajax() the script makes and may call
 * options.success(...) or options.error(...); it can issue further requests, which are answered the same way.
 */
function run(answer) {
    const calls = [];
    const shown = [];
    const element = new Proxy(function () {}, {
        get: (target, key) => {
            if (key === "then") return undefined;
            if (key === Symbol.toPrimitive || key === "toString") return () => "element";
            if (key === "length") return 1;
            return (...args) => {
                shown.push(String(key) + ":" + args.join(","));
                return element;
            };
        },
        apply: () => element,
    });
    const $ = (argument) => {
        if (typeof argument === "function") argument();
        return element;
    };
    $.ajax = (options) => {
        calls.push(options);
        answer(options);
    };
    $.fn = {};

    const context = {
        $,
        jQuery: $,
        setTimeout: (callback) => callback(),
        document: { createTextNode: () => element, readyState: "complete" },
        console,
        window: {},
    };
    let error = null;
    try {
        new Function(...Object.keys(context), inlineScript())(...Object.values(context));
    } catch (caught) {
        error = caught;
    }

    return { calls, shown, error };
}

const GITHUB_HOST = "api.github.com";
const GITHUB_RELEASES = "/repos/InvoicePlane/InvoicePlane/releases";
const IDS_COM = "ids.invoiceplane.com";
const IDS_ORG = "ids.invoiceplane.org";

// A request is told apart by its parsed host and path, never by a substring of the URL.
const asks = (options, hostname, pathname) => {
    const url = new URL(options.url);

    return url.hostname === hostname && url.pathname === pathname;
};
const isGithub = (options) => new URL(options.url).hostname === GITHUB_HOST;
const isGithubNews = (options) => asks(options, GITHUB_HOST, GITHUB_RELEASES);
const isGithubLatest = (options) => asks(options, GITHUB_HOST, GITHUB_RELEASES + "/latest");
const isIdsNews = (options, hostname) => asks(options, hostname, "/get_news");

test("every request fails: all six release and IDS requests carry the same bounded timeout", () => {
    const { calls, error } = run((options) => options.error && options.error({}));

    assert.equal(error, null);
    assert.equal(calls.length, 6, "update check (GitHub, .com, .org) and news (GitHub, .com, .org)");
    const timeouts = new Set(calls.map((call) => call.timeout));
    assert.equal(timeouts.size, 1, "one shared timeout value, saw " + [...timeouts].join(","));
    const [timeout] = [...timeouts];
    assert.ok(Number.isInteger(timeout) && timeout > 0 && timeout <= 30000, "bounded, saw " + timeout);
});

test("every request fails: the update check and the news both end in their failed state", () => {
    const { shown, error } = run((options) => options.error && options.error({}));

    assert.equal(error, null);
    assert.ok(shown.some((entry) => entry.startsWith("removeClass:hidden")), "a failed state is revealed");
});

test("GitHub news that is not an array falls back to the first IDS host", () => {
    const { calls, error } = run((options) => {
        if (isGithubNews(options)) options.success({ message: "API rate limit exceeded" });
        else if (isGithubLatest(options)) options.error({});
    });

    assert.equal(error, null);
    assert.ok(calls.some((call) => isIdsNews(call, IDS_COM)));
});

test("the first IDS news host answering with something that is not a list moves on to the second host", () => {
    const { calls, error } = run((options) => {
        if (isGithub(options)) options.error({});
        else if (isIdsNews(options, IDS_COM)) options.success({ unexpected: true });
    });

    assert.equal(error, null);
    assert.ok(calls.some((call) => isIdsNews(call, IDS_ORG)), "the .org host was not asked");
});

test("the second IDS news host answering with something that is not a list shows the failed state", () => {
    const { shown, error } = run((options) => {
        if (isGithub(options)) options.error({});
        else if (isIdsNews(options, IDS_COM)) options.error({});
        else if (isIdsNews(options, IDS_ORG)) options.success({ unexpected: true });
    });

    assert.equal(error, null);
    assert.ok(shown.some((entry) => entry.startsWith("removeClass:hidden")), "the failed state was not revealed");
});

test("a valid GitHub release list is rendered", () => {
    const { shown, error } = run((options) => {
        if (isGithubNews(options)) options.success([{ name: "1.8.0", tag_name: "v1.8.0", published_at: "2026-01-01T00:00:00Z" }]);
        else options.error({});
    });

    assert.equal(error, null);
    assert.ok(shown.some((entry) => entry.startsWith("append:")), "nothing was appended for a valid release list");
});

/*
 * application/modules/settings/views/partial_settings_updates.php previously built the legacy IDS news
 * markup by concatenating untrusted news fields (type, title, text, newsdate.date) straight into an HTML
 * string and handing that string to $('#ipnews-container').append(...) -- jQuery's .append(String) parses
 * and injects it as markup, so a compromised or spoofed ids.invoiceplane.{com,org} answer could run script
 * in the admin's session (CWE-79). The fix restores renderLegacyNews(), which only ever reaches the DOM
 * through .text()/createTextNode() for untrusted fields, mirroring the GitHub-release branch of the same
 * script a few lines below.
 */
const XSS_PAYLOAD = '<img src=x onerror="alert(1)">';

function appendedHtmlStrings(shown) {
    return shown.filter((entry) => entry.startsWith("append:") && entry.includes("<")).map((entry) => entry.slice("append:".length));
}

test("a malicious legacy IDS news item from the first host is never appended as an HTML string", () => {
    const { shown, error } = run((options) => {
        if (options.url.includes("api.github.com")) options.error({});
        else if (options.url.includes("ids.invoiceplane.com/get_news")) {
            options.success([{ type: XSS_PAYLOAD, title: XSS_PAYLOAD, text: XSS_PAYLOAD, newsdate: { date: XSS_PAYLOAD } }]);
        }
    });

    assert.equal(error, null);
    assert.deepEqual(appendedHtmlStrings(shown), [], "the payload reached .append() as a raw HTML string");
    assert.ok(shown.some((entry) => entry === "text:" + XSS_PAYLOAD), "the untrusted field was never routed through .text()");
});

test("a malicious legacy IDS news item from the second host is never appended as an HTML string", () => {
    const { shown, error } = run((options) => {
        if (options.url.includes("api.github.com")) options.error({});
        else if (options.url.includes("ids.invoiceplane.com/get_news")) options.error({});
        else if (options.url.includes("ids.invoiceplane.org/get_news")) {
            options.success([{ type: XSS_PAYLOAD, title: XSS_PAYLOAD, text: XSS_PAYLOAD, newsdate: { date: XSS_PAYLOAD } }]);
        }
    });

    assert.equal(error, null);
    assert.deepEqual(appendedHtmlStrings(shown), [], "the payload reached .append() as a raw HTML string");
    assert.ok(shown.some((entry) => entry === "text:" + XSS_PAYLOAD), "the untrusted field was never routed through .text()");
});

test("a legacy IDS news item with no type or newsdate still renders without throwing", () => {
    const { shown, error } = run((options) => {
        if (options.url.includes("api.github.com")) options.error({});
        else if (options.url.includes("ids.invoiceplane.com/get_news")) {
            options.success([{ title: "Plain title", text: "line one\nline two" }]);
        }
    });

    assert.equal(error, null);
    assert.ok(shown.some((entry) => entry === "text:Plain title"), "the title was not rendered via .text()");
});

test("the news panel still has a failed-state element for the legacy hosts to reveal", () => {
    const php = fs.readFileSync(VIEW, "utf8");

    assert.match(php, /id="ipnews-failed"/, 'the markup dropped the "#ipnews-failed" element that legacyNews()/legacyNewsOrg() reveal on error');
});
