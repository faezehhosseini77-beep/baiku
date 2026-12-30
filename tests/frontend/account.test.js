import { test } from "node:test";
import assert from "node:assert/strict";
import { ApiError } from "../../src/js/api.js";
import { createAuthClient } from "../../src/js/auth.js";
import { toOrder } from "../../src/js/api/mappers.js";
import { createShopApi } from "../../src/js/shop-api.js";
import { accountError, formatOrderDate, itemSpecs, orderDetailView, orderFromSearch, statusTone } from "../../src/js/account-state.js";

// GET /orders/{number} as the server sends it (7-3): everything comes from the order's snapshot
const apiOrder = {
  order_number: "BK-7K3M9QX2TA",
  status: "processing",
  status_label: "در حال پردازش",
  payment_method: "online",
  payment_method_label: "پرداخت اینترنتی",
  grand_total: 3_885_000,
  placed_at: "2026-12-19T06:30:00+00:00",
  subtotal: 3_800_000,
  shipping_total: 85_000,
  discount_total: 0,
  recipient: { name: "سارا محمدی", phone: "09123456789", province: "تهران", city: "شهریار", postal_code: "1234567890", address_line: "خیابان آزادی، پلاک ۱۲" },
  customer_note: "لطفاً قبل از ارسال تماس بگیرید.\nممنون",
  items: [
    {
      product_name: "لاستیک نام قدیمی",
      variant_label: "90/90-17",
      sku: "T-1",
      specs: { kind: "tire", brand: "Pirelli", tire: { size: "90/90-17", position_label: "جلو", tube_type: "tubeless", tube_type_label: "بدون تیوب", load_index: 49, speed_rating: "P" } },
      unit_price: 1_900_000,
      quantity: 2,
      line_total: 3_800_000,
    },
  ],
};

const listItem = (n, over = {}) => ({ order_number: `BK-00000000${String(n).padStart(2, "0")}`, status: "pending", status_label: "در انتظار تأیید", payment_method: "online", payment_method_label: "پرداخت اینترنتی", grand_total: 1000 * n, items_count: n, placed_at: "2026-12-19T06:30:00+00:00", ...over });

test("only a valid order number is read from the address", () => {
  assert.equal(orderFromSearch("?order=BK-7K3M9QX2TA"), "BK-7K3M9QX2TA");
  assert.equal(orderFromSearch("?order=bk-7k3m9qx2ta"), "BK-7K3M9QX2TA", "lower case is accepted");
  for (const search of ["", "?order=", "?order=BK-123", "?order=../../me", "?order=BK-7K3M9QX2TA%3Cscript%3E", "?x=BK-7K3M9QX2TA"]) {
    assert.equal(orderFromSearch(search), null, search);
  }
});

test("dates use the Persian calendar in Tehran time", () => {
  assert.equal(formatOrderDate("2026-12-19T06:30:00+00:00"), "۲۸ آذر ۱۴۰۵");
  assert.match(formatOrderDate("2026-12-19T06:30:00+00:00", { withTime: true }), /۲۸ آذر ۱۴۰۵.*۱۰:۰۰/);
  assert.equal(formatOrderDate("2026-12-19T22:00:00+00:00"), "۲۹ آذر ۱۴۰۵", "past midnight in Tehran is the next day");
  assert.equal(formatOrderDate("nonsense"), "");
  assert.equal(formatOrderDate(null), "");
});

test("line specs come from the snapshot, for tires and oils", () => {
  // the order above is an old one: its stored tube label and position are not what the shop shows now
  assert.deepEqual(itemSpecs({ kind: "tire", tire: { size: "90/90-17", tube_type: "tube", production_date: "۱۴۰۴/۰۵" } }), ["90/90-17", "تیوپی", "تولید ۱۴۰۴/۰۵"]);
  assert.deepEqual(itemSpecs(apiOrder.items[0].specs), ["Pirelli", "90/90-17", "تیوپلس", "49P"]);
  assert.deepEqual(itemSpecs({ kind: "oil", brand: "Motul", oil: { viscosity: "10W-40", volume: "1 لیتر", engine_type_label: "چهارزمانه", api_grade: "SN", jaso_grade: null } }), [
    "Motul",
    "10W-40",
    "1 لیتر",
    "چهارزمانه",
    "API SN",
  ]);
  assert.deepEqual(itemSpecs(null), []);
  assert.deepEqual(itemSpecs({ kind: "tire" }), []);
});

test("the order detail shows what was bought, at the price paid, with province and city", () => {
  const view = orderDetailView(toOrder(apiOrder));

  assert.equal(view.number, "BK-7K3M9QX2TA");
  assert.equal(view.statusLabel, "در حال پردازش");
  assert.equal(view.payment, "پرداخت اینترنتی");
  assert.match(view.placedAt, /۲۸ آذر ۱۴۰۵/);
  assert.deepEqual(view.rows[0], { name: "لاستیک نام قدیمی", label: "90/90-17", sku: "T-1", specs: ["Pirelli", "90/90-17", "تیوپلس", "49P"], unitPrice: 1_900_000, quantity: 2, lineTotal: 3_800_000 });
  assert.deepEqual([view.subtotal, view.shippingTotal, view.discountTotal, view.grandTotal], [3_800_000, 85_000, 0, 3_885_000]);
  assert.deepEqual(view.recipient, { name: "سارا محمدی", phone: "09123456789", place: "تهران، شهریار", address: "خیابان آزادی، پلاک ۱۲", postalCode: "1234567890" });
  assert.equal(view.note, "لطفاً قبل از ارسال تماس بگیرید.\nممنون");
});

test("a paid order shows when and its tracking code; a failed attempt shows none", () => {
  const paid = orderDetailView(toOrder({ ...apiOrder, paid_at: "2026-12-19T06:40:00+00:00", last_payment: { status: "succeeded", status_label: "موفق", message: "x", ref_id: "REF-1" } }));
  assert.match(paid.paidAt, /۲۸ آذر ۱۴۰۵.*۱۰:۱۰/);
  assert.deepEqual([paid.refId, paid.canPay], ["REF-1", false]);

  const unpaid = orderDetailView(toOrder({ ...apiOrder, status: "awaiting_payment", can_pay: true, paid_at: null, last_payment: { status: "failed", status_label: "ناموفق", message: "x", ref_id: null } }));
  assert.deepEqual([unpaid.paidAt, unpaid.refId, unpaid.canPay], ["", "", true]);
});

test("a missing recipient or note does not break the detail", () => {
  const view = orderDetailView(toOrder({ ...apiOrder, recipient: null, customer_note: null }));
  assert.deepEqual(view.recipient, { name: "", phone: "", place: "", address: "", postalCode: "" });
  assert.equal(view.note, "");
});

test("status tones and error messages", () => {
  assert.match(statusTone("cancelled"), /bk-red/);
  assert.notEqual(statusTone("pending"), statusTone("cancelled"));
  assert.notEqual(statusTone("awaiting_payment"), statusTone("pending"), "an unpaid order stands out");

  assert.equal(accountError(new ApiError("unauthenticated", "x")).needsLogin, true);
  assert.deepEqual(accountError(new ApiError("not_found", "x")), { message: "این سفارش پیدا نشد یا متعلق به حساب شما نیست.", needsLogin: false, notFound: true });
  assert.match(accountError(new ApiError("rate_limited", "x", { retryAfter: 30 })).message, /۳۰ ثانیه/);
  assert.match(accountError(new ApiError("network", "x")).message, /اتصال/);
  assert.match(accountError(new ApiError("server", "x")).message, /دوباره امتحان/);
});

/* ---------- API: GET /orders and GET /orders/{number} with the session cookie ---------- */

const json = (status, body) => new Response(JSON.stringify(body), { status, headers: { "Content-Type": "application/json" } });

function fakeServer(routes) {
  const calls = [];
  const fetchImpl = async (url, init = {}) => {
    calls.push({ url, method: init.method ?? "GET", credentials: init.credentials });
    return routes(url);
  };
  return { calls, shop: createShopApi(createAuthClient({ fetchImpl, cookies: () => "", base: "/api/v1" })) };
}

test("the order list is read page by page with the session cookie", async () => {
  const { calls, shop } = fakeServer((url) =>
    url.endsWith("page=2")
      ? json(200, { data: [listItem(11)], meta: { current_page: 2, last_page: 2, total: 11 } })
      : json(200, { data: Array.from({ length: 10 }, (_, i) => listItem(i + 1)), meta: { current_page: 1, last_page: 2, total: 11 } }),
  );

  const first = await shop.orders(1);
  const second = await shop.orders(2);

  assert.deepEqual(calls.map((c) => [c.url, c.credentials]), [
    ["/api/v1/orders", "include"],
    ["/api/v1/orders?page=2", "include"],
  ]);
  assert.deepEqual([first.items.length, first.page, first.lastPage, first.total], [10, 1, 2, 11]);
  assert.deepEqual([second.items[0].number, second.items[0].itemsCount, second.items[0].statusLabel], ["BK-0000000011", 11, "در انتظار تأیید"]);
});

test("one order is fetched by its number; someone else's order is not found", async () => {
  const { calls, shop } = fakeServer((url) => (url.endsWith("/BK-7K3M9QX2TA") ? json(200, { data: apiOrder }) : json(404, { message: "Not found." })));

  const order = await shop.order("BK-7K3M9QX2TA");
  assert.equal(order.items[0].name, "لاستیک نام قدیمی");
  assert.equal(calls[0].url, "/api/v1/orders/BK-7K3M9QX2TA");

  await assert.rejects(shop.order("BK-0000000000"), (error) => accountError(error).notFound);
});

test("an expired session on the orders page asks for sign-in", async () => {
  const { shop } = fakeServer(() => json(401, { message: "Unauthenticated." }));
  await assert.rejects(shop.orders(), (error) => accountError(error).needsLogin);
});

test("no page hides a .btn-* element with the hidden class (.btn-* is unlayered and would win)", async () => {
  const { readFileSync, readdirSync } = await import("node:fs");
  const pages = readdirSync(".").filter((f) => f.endsWith(".html"));
  const offenders = [];
  for (const page of pages) {
    for (const [, cls] of readFileSync(page, "utf8").matchAll(/class="([^"]*)"/g)) {
      const tokens = cls.split(/\s+/);
      if (tokens.includes("hidden") && tokens.some((t) => /^btn-/.test(t))) offenders.push(`${page}: ${cls}`);
    }
  }
  assert.deepEqual(offenders, []);
  assert.match(readFileSync("account.html", "utf8"), /id="orders-more" hidden /, "the more button starts hidden by attribute");
});
