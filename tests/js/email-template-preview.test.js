"use strict";

/*
 * Runs on the built-in Node test runner: node --test tests/js/
 *
 * update_email_template_preview() in resources/assets/core/js/scripts.js must hand the template to the
 * sandboxed iframe as an HTML document (srcdoc). v1.7.2 wrote it with body.textContent instead, so the
 * preview showed the markup as text. The function is cut out of the script and run against a stub iframe.
 */

const test = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");

const SOURCE = fs.readFileSync(path.join(__dirname, "../../resources/assets/core/js/scripts.js"), "utf8");

function previewOf(rawBody, { withIframe = true } = {}) {
    const start = SOURCE.indexOf("function update_email_template_preview");
    const end = SOURCE.indexOf("// Insert HTML tags into textarea");
    assert.ok(start > 0 && end > start, "update_email_template_preview must be in scripts.js");

    const decodeStart = SOURCE.indexOf("function decodeHtmlEntities");
    assert.ok(decodeStart >= 0 && decodeStart < start, "the entity decoder must be in scripts.js");

    const writes = [];
    const iframe = {
        setAttribute(name, value) { writes.push([name, value]); },
        get contentDocument() { throw new Error("the preview must not reach into the iframe document"); },
        get contentWindow() { throw new Error("the preview must not reach into the iframe window"); },
    };
    const $ = (selector) => {
        if (selector === "#email-template-preview") { return withIframe ? [iframe] : []; }
        return { val: () => rawBody };
    };

    const helpers = SOURCE.slice(decodeStart, start);

    const context = vm.createContext({ $, String, parseInt, Number, RegExp });
    vm.runInContext(helpers + "\n" + SOURCE.slice(start, end) + "\nupdate_email_template_preview();", context);

    return writes;
}

const TEMPLATE = '<table bgcolor="#eee" cellpadding="8"><tr><td style="color:red">Dear {{client}}</td></tr></table><img src="https://example.test/logo.png">';

test("the template is handed to the iframe as srcdoc, verbatim", () => {
    assert.deepEqual(previewOf(TEMPLATE), [["srcdoc", TEMPLATE]]);
});

test("nothing but srcdoc is ever written to the iframe", () => {
    for (const [name] of previewOf(TEMPLATE)) {
        assert.equal(name, "srcdoc");
    }
});

test("a body that was stored double-encoded is decoded into markup", () => {
    assert.deepEqual(previewOf("&lt;p&gt;Hello&lt;/p&gt;"), [["srcdoc", "<p>Hello</p>"]]);
});

test("escaped text inside real markup stays escaped", () => {
    const body = "<p>Use &lt;b&gt; for bold</p>";
    assert.deepEqual(previewOf(body), [["srcdoc", body]]);
});

test("an empty body gives an empty document", () => {
    assert.deepEqual(previewOf(""), [["srcdoc", ""]]);
});

test("without a preview iframe on the page nothing happens", () => {
    assert.deepEqual(previewOf(TEMPLATE, { withIframe: false }), []);
});

test("the function never assigns text content, inner HTML or document.write", () => {
    const start = SOURCE.indexOf("function update_email_template_preview");
    const body = SOURCE.slice(start, SOURCE.indexOf("// Insert HTML tags into textarea"));
    const code = body.split("\n").filter((line) => !line.trim().startsWith("//")).join("\n");

    assert.doesNotMatch(code, /textContent|innerHTML|\.html\(|document\.write|contentDocument/);
});
