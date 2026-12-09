"use strict";

/*
 * The embedded Stripe checkout page (application/modules/guest/views/gateways/stripe.php) asks the server for a
 * checkout session with fetch() and parses the answer as JSON. A refused request (the online payments switch was
 * turned off after the page loaded, the invoice is gone) is answered with an HTML 404 page, which is not JSON: the
 * promise chain rejected, nothing handled it, and the customer was left with a spinner and an empty page.
 *
 * The view's own <script> is run here with its PHP echoes replaced by fixed values and Stripe.js, fetch and jQuery
 * replaced by recorders.
 */

const test = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");

const VIEW = path.join(__dirname, "../../application/modules/guest/views/gateways/stripe.php");

const ECHOES = [
    [/stripe_api_key/, '"pk_test_probe"'],
    [/get_csrf_token_name/, "csrf_probe"],
    [/get_csrf_hash/, "hash_probe"],
    [/create_checkout_session/, '"/checkout-session"'],
    [/guest\/view\/invoice/, '"/invoice-page"'],
    [/trans\('online_payment_error'\)/, '"Payment system error"'],
    [/trans\('back'\)/, '"Back"'],
];

function viewScript() {
    const source = fs.readFileSync(VIEW, "utf8");
    const script = source.match(/<script>([\s\S]*?)<\/script>/);
    assert.ok(script, "the view has no inline script");

    return script[1].replace(/<\?php\s+echo\s+([\s\S]*?)\s*\?>/g, (match, expression) => {
        const known = ECHOES.find(([pattern]) => pattern.test(expression));
        assert.ok(known, `an echo of the view is not known to this test: ${expression}`);

        return known[1];
    });
}

async function runView(response) {
    const page = { faded: [], elements: [], mounted: [], requests: [] };

    const element = (selector) => {
        const node = { selector, texts: [], attrs: {}, classes: [], children: [] };
        page.elements.push(node);
        node.text = (value) => (node.texts.push(String(value)), node);
        node.attr = (name, value) => ((node.attrs[name] = value), node);
        node.addClass = (name) => (node.classes.push(name), node);
        node.append = (child) => (node.children.push(child), node);
        node.fadeOut = () => (page.faded.push(selector), node);

        return node;
    };
    const $ = (selector) => element(selector);
    $.getScript = () => {
        const chain = { done: (callback) => (callback(), chain), fail: () => chain };

        return chain;
    };

    const context = {
        $,
        fetch: async (url, options) => {
            page.requests.push({ url, options });
            if (response instanceof Error) {
                throw response;
            }

            return response;
        },
        Stripe: () => ({
            // Stripe.js calls fetchClientSecret itself; a rejection of it rejects the initialisation.
            initEmbeddedCheckout: async ({ fetchClientSecret }) => {
                page.clientSecret = await fetchClientSecret();

                return { mount: (selector) => page.mounted.push(selector) };
            },
        }),
        URLSearchParams,
    };

    const unhandled = [];
    const onUnhandled = (reason) => unhandled.push(reason);
    process.on("unhandledRejection", onUnhandled);
    try {
        vm.runInNewContext(viewScript(), context);
        await new Promise((resolve) => setImmediate(resolve));
    } finally {
        process.off("unhandledRejection", onUnhandled);
    }

    return { page, unhandled };
}

const htmlNotFound = { ok: false, status: 404, json: async () => { throw new SyntaxError("Unexpected token '<'"); } };
const session = { ok: true, status: 200, json: async () => ({ clientSecret: "cs_test_secret" }) };

test("a refused checkout request shows a message and a way back instead of an empty page", async () => {
    const { page, unhandled } = await runView(htmlNotFound);

    assert.deepEqual(unhandled, [], "the rejection of the checkout request is not handled");
    assert.ok(page.faded.includes("#fullpage-loader"), "the loading spinner is still shown");
    assert.ok(page.elements.some((node) => node.texts.includes("Payment system error")), "the customer is told nothing");
    assert.ok(page.elements.some((node) => node.attrs.href === "/invoice-page"), "there is no link back to the invoice");
    assert.deepEqual(page.mounted, [], "a checkout was mounted although no session was created");
});

test("a refused request that answers with JSON is not mistaken for a checkout session", async () => {
    const { page, unhandled } = await runView({ ok: false, status: 403, json: async () => ({ error: "forbidden" }) });

    assert.deepEqual(unhandled, []);
    assert.deepEqual(page.mounted, [], "a checkout was mounted without a client secret");
    assert.ok(page.elements.some((node) => node.texts.includes("Payment system error")));
    assert.ok(page.elements.some((node) => node.attrs.href === "/invoice-page"));
});

test("a request that fails at the network level is handled in the same way", async () => {
    const { page, unhandled } = await runView(new TypeError("Failed to fetch"));

    assert.deepEqual(unhandled, []);
    assert.ok(page.faded.includes("#fullpage-loader"));
    assert.ok(page.elements.some((node) => node.texts.includes("Payment system error")));
});

test("a created checkout session is still mounted, without an error message", async () => {
    const { page, unhandled } = await runView(session);

    assert.deepEqual(unhandled, []);
    assert.equal(page.clientSecret, "cs_test_secret");
    assert.deepEqual(page.mounted, ["#stripe-checkout"]);
    assert.ok(page.faded.includes("#fullpage-loader"));
    assert.ok(!page.elements.some((node) => node.texts.includes("Payment system error")), "an error is shown for a working checkout");
    assert.equal(page.requests.length, 1);
    assert.equal(page.requests[0].options.method, "POST");
});
