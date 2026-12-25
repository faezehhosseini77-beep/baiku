import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync, readdirSync } from "node:fs";
import { ApiError, errorFromResponse } from "../../src/js/api.js";
import { createAuthClient } from "../../src/js/auth.js";
import { toOrder } from "../../src/js/api/mappers.js";
import { createShopApi } from "../../src/js/shop-api.js";
import { PAY_LABEL, RETRY_LABEL, gatewayTarget, paymentErrors, remainingText, resultView } from "../../src/js/payment-state.js";

const payment = (status, over = {}) => ({ status, status_label: status, message: `message of ${status}`, ref_id: null, ...over });

// GET /orders/{number} as the server sends it (10-3, 10-4)
const order = (over = {}) =>
  toOrder({
    order_number: "BK-7K3M9QX2TA",
    status: "awaiting_payment",
    status_label: "در انتظار پرداخت",
    grand_total: 270_000,
    can_pay: true,
    payment_expires_at: "2026-12-25T10:15:00+00:00",
    payment_seconds_left: 845,
    paid_at: null,
    last_payment: null,
    ...over,
  });

const PAID = { status: "pending", can_pay: false, payment_seconds_left: null, paid_at: "2026-12-25T10:05:00+00:00" };

test("the time left is shown as minutes and seconds in Persian digits", () => {
  assert.deepEqual([900, 845, 59.9, 1, 0, -5, null, "x"].map(remainingText), ["۱۵:۰۰", "۱۴:۰۵", "۰۰:۵۹", "۰۰:۰۱", "۰۰:۰۰", "۰۰:۰۰", "۰۰:۰۰", "۰۰:۰۰"]);
});

test("payment fields are mapped, with safe defaults for an older response", () => {
  assert.deepEqual([order().canPay, order().paySecondsLeft, order().paidAt, order().lastPayment], [true, 845, null, null]);
  assert.deepEqual(order({ last_payment: payment("succeeded", { ref_id: "R1" }) }).lastPayment, { status: "succeeded", label: "succeeded", message: "message of succeeded", refId: "R1" });
  const old = toOrder({ order_number: "BK-1" });
  assert.deepEqual([old.canPay, old.paySecondsLeft, old.paidAt, old.lastPayment], [false, null, null, null]);
});

test("only an http(s) gateway address is followed", () => {
  assert.deepEqual(gatewayTarget({ url: "https://bank.test/pay/1", method: "GET", fields: {} }), { url: "https://bank.test/pay/1", method: "GET", fields: [] });
  assert.deepEqual(gatewayTarget({ url: "https://bank.test/pay", method: "POST", fields: { Token: "abc", Amount: 5 } }), {
    url: "https://bank.test/pay",
    method: "POST",
    fields: [["Token", "abc"], ["Amount", "5"]],
  });
  assert.equal(gatewayTarget({ url: "https://bank.test/", method: "DELETE" }).method, "GET");
  for (const url of ["javascript:alert(1)", "data:text/html,x", "/relative", "", null, undefined]) assert.throws(() => gatewayTarget({ url }), String(url));
  assert.throws(() => gatewayTarget(null));
});

test("the result page says what the order says", () => {
  const cases = [
    [order(), "info", PAY_LABEL],
    [order({ last_payment: payment("failed") }), "error", RETRY_LABEL],
    [order({ last_payment: payment("cancelled") }), "warning", RETRY_LABEL],
    [order({ last_payment: payment("pending") }), "warning", RETRY_LABEL],
    [order({ ...PAID, last_payment: payment("succeeded", { ref_id: "REF-9" }) }), "success", null],
    [order({ can_pay: false, payment_seconds_left: null }), "error", null],
    [order({ status: "cancelled", can_pay: false, last_payment: payment("expired") }), "error", null],
  ];
  for (const [o, tone, payLabel] of cases) {
    const view = resultView(o);
    assert.deepEqual([view.tone, view.payLabel], [tone, payLabel], `${o.status} / ${o.lastPayment?.status}`);
    assert.ok(view.title && view.message);
  }
  assert.equal(resultView(cases[1][0]).message, "message of failed", "the server's message is shown");
  assert.equal(resultView(cases[4][0]).refId, "REF-9");
  assert.equal(resultView(cases[6][0]).message, "message of expired");
  assert.match(resultView(cases[5][0]).title, /مهلت/);
});

test("a paid order stays paid when a second attempt was refused, and explains the refund", () => {
  const view = resultView(order({ ...PAID, last_payment: payment("failed") }));
  assert.equal(view.tone, "success");
  assert.match(view.message, /۷۲ ساعت/);
  assert.doesNotMatch(resultView(order({ ...PAID, last_payment: payment("succeeded") })).message, /۷۲ ساعت/);
});

test("an order cancelled after it was paid never says it was not paid", () => {
  const view = resultView(order({ ...PAID, status: "cancelled", last_payment: payment("succeeded") }));
  assert.equal(view.tone, "error");
  assert.match(view.message, /پس از پرداخت/);
  assert.doesNotMatch(resultView(order({ status: "cancelled", can_pay: false })).message, /پس از پرداخت/);
});

test("errors while starting a payment", () => {
  const conflict = errorFromResponse(409, { message: "مهلت پرداخت این سفارش تمام شده است.", reason: "payment_expired" });
  assert.deepEqual(paymentErrors(conflict), { message: "مهلت پرداخت این سفارش تمام شده است.", needsLogin: false, reload: true });
  assert.equal(paymentErrors(new ApiError("unauthenticated", "x")).needsLogin, true);
  assert.match(paymentErrors(errorFromResponse(503, { message: "x", reason: "gateway_unavailable" })).message, /درگاه/);
  assert.match(paymentErrors(new ApiError("rate_limited", "x", { retryAfter: 30 })).message, /۳۰ ثانیه/);
  assert.match(paymentErrors(new ApiError("network", "x")).message, /اتصال اینترنت/);
  assert.match(paymentErrors(new Error("bad gateway url")).message, /درگاه/);
  for (const kind of ["network", "server", "csrf", "not_found"]) assert.equal(paymentErrors(new ApiError(kind, "x")).reload, false, kind);
});

test("pay posts to the order's own address with the CSRF token", async () => {
  const calls = [];
  const fetchImpl = async (url, init = {}) => {
    calls.push([init.method ?? "GET", url, init.headers?.["X-XSRF-TOKEN"]]);
    return url.endsWith("/pay") ? new Response(JSON.stringify({ data: { url: "https://bank.test/", method: "GET", fields: {} } })) : new Response(null, { status: 204 });
  };
  const shop = createShopApi(createAuthClient({ fetchImpl, cookies: () => "XSRF-TOKEN=tok", base: "/api/v1" }));

  assert.equal((await shop.pay("BK-7K3M9QX2TA")).url, "https://bank.test/");
  assert.deepEqual(calls.at(-1), ["POST", "/api/v1/orders/BK-7K3M9QX2TA/pay", "tok"]);
});

test("no page or script mentions payment on delivery any more", () => {
  const files = [...readdirSync(".").filter((f) => f.endsWith(".html")), ...readdirSync("src/js", { recursive: true }).filter((f) => f.endsWith(".js")).map((f) => `src/js/${f}`)];
  assert.ok(files.includes("payment-result.html") && files.length > 20);
  for (const file of files) assert.doesNotMatch(readFileSync(file, "utf8"), /cash_on_delivery|پرداخت در محل|هماهنگی تلفنی|پرداخت آنلاین هنوز/, file);
});
