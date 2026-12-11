"use strict";

/*
 * The PayPal buttons on the guest payment page (resources/assets/core/js/paypal.js) ask the server for an order
 * and then for its capture with fetch(). Both endpoints (application/modules/guest/controllers/gateways/Paypal.php)
 * answer 404 to anything but a POST and CodeIgniter answers 403 to a POST without the CSRF token. The script sent
 * GET without a token, so PayPal's createOrder() callback received an HTML error page and the buttons opened nothing,
 * with no message. When the PayPal script itself could not be loaded the page stayed just as silent.
 *
 * The script is evaluated here with the PayPal SDK, jQuery, fetch and the DOM replaced by recorders.
 */

const test = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");

const SOURCE = fs.readFileSync(path.join(__dirname, "../../resources/assets/core/js/paypal.js"), "utf8");

const CONFIG = {
    advEnabled: false,
    venmoEnabled: false,
    clientId: "client-probe",
    currency: "EUR",
    invoiceUrlKey: "key-probe",
    createOrderUrl: "/guest/gateways/paypal/paypal_create_order/key-probe",
    capturePaymentUrl: "/guest/gateways/paypal/paypal_capture_payment/",
    successUrl: "/guest/view/invoice/key-probe",
    errorUrl: "/guest/payment_information/form/key-probe/paypal",
    csrfTokenName: "_ip_csrf",
    csrfTokenValue: "token-one",
    sdkErrorMessage: "Payment system error",
};

function element() {
    return {
        style: {},
        children: [],
        className: "",
        textContent: "",
        innerHTML: "",
        appendChild(child) { this.children.push(child); return child; },
        querySelector: () => null,
        addEventListener() {},
        scrollIntoView() {},
    };
}

/**
 * @param config   overrides of the page's window.PayPalConfig
 * @param replies  what each fetch() resolves to, in call order: {ok, status, json}
 */
function load(config = {}, replies = []) {
    const requests = [];
    const redirects = [];
    const elements = {};
    const sdk = { buttons: null, cardFields: null };
    let ajax = null;
    let ajaxCalls = 0;

    const context = {
        console: { log() {}, error() {} },
        URLSearchParams,
        Promise,
        document: {
            getElementById: (id) => (elements[id] ??= element()),
            createElement: () => element(),
        },
        fetch: (url, options = {}) => {
            requests.push({ url, options });
            const reply = replies.shift() ?? { ok: true, status: 200, json: {} };

            return Promise.resolve({ ok: reply.ok, status: reply.status, json: async () => reply.json });
        },
        $: { ajax: (options) => { ajaxCalls += 1; ajax = options; } },
        paypal: {
            Buttons: (options) => { sdk.buttons = options; return { render() {} }; },
            CardFields: (options) => {
                sdk.cardFields = options;
                const field = () => ({ render() {} });

                return { NameField: field, NumberField: field, ExpiryField: field, CVVField: field, submit: async () => {} };
            },
        },
    };
    context.window = context;
    context.window.location = { replace: (url) => redirects.push(url) };
    context.window.PayPalConfig = { ...CONFIG, ...config };

    vm.runInNewContext(SOURCE, context);

    return {
        requests, redirects, elements, sdk,
        ajaxCalls: () => ajaxCalls,
        ajax: () => ajax,
        sdkLoaded: () => ajax.success(),
        sdkFailed: () => ajax.error({ status: 400 }),
    };
}

function bodyOf(request) {
    return String(request.options.body ?? "");
}

test("the buttons ask for the order with a POST that carries the CSRF token", async () => {
    const page = load({}, [{ ok: true, status: 200, json: { id: "ORDER-1" } }]);
    page.sdkLoaded();

    const id = await page.sdk.buttons.createOrder();

    assert.equal(id, "ORDER-1");
    assert.equal(page.requests.length, 1);
    assert.equal(page.requests[0].url, CONFIG.createOrderUrl);
    assert.equal(page.requests[0].options.method, "POST");
    assert.match(bodyOf(page.requests[0]), /(^|&)_ip_csrf=token-one(&|$)/);
});

test("the capture is a POST to the order's own URL and sends the token the create call handed back", async () => {
    const page = load({}, [
        { ok: true, status: 200, json: { id: "ORDER-2", csrf_token: "token-two" } },
        { ok: true, status: 200, json: {} },
    ]);
    page.sdkLoaded();

    await page.sdk.buttons.createOrder();
    await page.sdk.buttons.onApprove({ orderID: "ORDER-2" });

    const capture = page.requests[1];
    assert.equal(capture.url, CONFIG.capturePaymentUrl + "ORDER-2");
    assert.equal(capture.options.method, "POST");
    assert.match(bodyOf(capture), /(^|&)_ip_csrf=token-two(&|$)/);
    assert.deepEqual(page.redirects, [CONFIG.successUrl]);
});

test("a capture the server refuses sends the customer back to the payment page, not to the invoice", async () => {
    const page = load({}, [{ ok: false, status: 404, json: {} }]);
    page.sdkLoaded();

    await page.sdk.buttons.onApprove({ orderID: "ORDER-3" });

    assert.deepEqual(page.redirects, [CONFIG.errorUrl]);
});

test("the card fields use the same POST for the order and for the capture", async () => {
    const page = load({ advEnabled: true }, [
        { ok: true, status: 200, json: { id: "ORDER-4" } },
        { ok: true, status: 200, json: {} },
    ]);
    page.sdkLoaded();

    await page.sdk.cardFields.createOrder();
    await page.sdk.cardFields.onApprove({ orderID: "ORDER-4" });

    assert.deepEqual(page.requests.map((request) => request.options.method), ["POST", "POST"]);
    assert.ok(page.requests.every((request) => /_ip_csrf=token-one/.test(bodyOf(request))));
    assert.deepEqual(page.redirects, [CONFIG.successUrl]);
});

test("a PayPal script that cannot be loaded is explained instead of leaving the page silent", () => {
    const page = load();

    page.sdkFailed();

    const shown = page.elements["paypal-buttons"].children;
    assert.equal(shown.length, 1);
    assert.equal(shown[0].textContent, "Payment system error");
    assert.match(shown[0].className, /alert-danger/);
});

test("an empty client id is explained without asking PayPal for a script that cannot load", () => {
    const page = load({ clientId: "" });

    assert.equal(page.ajaxCalls(), 0);
    assert.equal(page.elements["paypal-buttons"].children[0].textContent, "Payment system error");
});

test("the script request names the client id and currency it was given, encoded", () => {
    const page = load({ clientId: "a&b=c", currency: "EUR" });

    const url = page.ajax().url;
    assert.ok(url.startsWith("https://www.paypal.com/sdk/js?client-id=a%26b%3Dc&currency=EUR"), url);
    assert.match(url, /components=buttons$/);
});
