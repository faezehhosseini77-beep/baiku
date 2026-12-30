import { test } from "node:test";
import assert from "node:assert/strict";
import { ApiError, errorFromResponse } from "../../src/js/api.js";
import { createAuthClient } from "../../src/js/auth.js";
import { PLACEHOLDER_IMAGES, toOrder, toQuote } from "../../src/js/api/mappers.js";
import { createShopApi } from "../../src/js/shop-api.js";
import {
  KEY_STORAGE,
  TAX_NOTE,
  addressPayload,
  cartView,
  checkoutErrors,
  createKeyStore,
  fingerprint,
  mobilePrefill,
  orderBody,
  orderLines,
  statusNote,
  validateAddress,
} from "../../src/js/checkout-state.js";

/* ---------- fixtures: API responses as the server sends them (7-2, 7-3) ---------- */

const apiLine = (over = {}) => ({
  variant_id: 41,
  status: "ok",
  status_label: "موجود",
  requested_quantity: 2,
  quantity: 2,
  unit_price: 1_750_000,
  line_total: 3_500_000,
  product: { id: 5, slug: "tire-a", name: "لاستیک الف", kind: "tire", is_demo: false, image: "/uploads/u1/card.webp" },
  variant: { id: 41, sku: "T-1", label: "90/90-17", price: 1_750_000, compare_at_price: null, in_stock: true, max_orderable: 5, tire: { size: "90/90-17" } },
  ...over,
});

const unavailableLine = (id) => ({ variant_id: id, status: "unavailable", status_label: "دیگر فروخته نمی‌شود", requested_quantity: 1, quantity: 0 });

const apiQuote = (over = {}) => ({
  items: [apiLine()],
  subtotal: 3_500_000,
  shipping_options: [
    { method: "courier", label: "پیک فوری", collect: true, cost: 0 },
    { method: "post", label: "پست پیشتاز", collect: false, cost: 85_000 },
  ],
  shipping_method: "post",
  shipping_total: 85_000,
  discount_total: 0,
  grand_total: 3_585_000,
  orderable: true,
  has_changes: false,
  ...over,
});

const apiOrder = {
  order_number: "BK-7K3M9QX2TA",
  status: "pending",
  status_label: "در انتظار تأیید",
  payment_method: "online",
  payment_method_label: "پرداخت اینترنتی",
  grand_total: 3_585_000,
  items_count: 1,
  placed_at: "2026-12-19T10:00:00+03:30",
  subtotal: 3_500_000,
  shipping_total: 85_000,
  discount_total: 0,
  recipient: { name: "سارا", phone: "09123456789", province: "تهران", city: "تهران", postal_code: "1234567890", address_line: "خیابان نمونه، پلاک ۱" },
  customer_note: null,
  items: [{ product_name: "لاستیک الف", variant_label: "90/90-17", sku: "T-1", specs: { kind: "tire", tire: { size: "90/90-17" } }, unit_price: 1_750_000, quantity: 2, line_total: 3_500_000 }],
};

const cartItem = (over = {}) => ({ id: "tire-a", variantId: 41, title: "لاستیک ذخیره‌شده", spec: "90/90-17", price: 1, image: "old.svg", qty: 2, maxOrderable: 5, ...over });

const ADDRESS = { fullName: "سارا محمدی", mobile: "۰۹۱۲ ۳۴۵-۶۷۸۹", province: "تهران", city: "تهران", postal: "١٢٣٤٥٦٧٨٩٠", address: "خیابان آزادی، پلاک ۱۲", note: "" };

/* ---------- quote mapping ---------- */

test("a quote is mapped with server prices; an unavailable line has no product data", () => {
  const quote = toQuote(apiQuote({ items: [apiLine(), unavailableLine(99)], has_changes: true }));

  assert.deepEqual(
    [quote.subtotal, quote.shippingTotal, quote.discountTotal, quote.grandTotal, quote.orderable, quote.hasChanges],
    [3_500_000, 85_000, 0, 3_585_000, true, true],
  );
  assert.deepEqual(
    [quote.lines[0].name, quote.lines[0].unitPrice, quote.lines[0].lineTotal, quote.lines[0].spec, quote.lines[0].image, quote.lines[0].buyable, quote.lines[0].maxOrderable],
    ["لاستیک الف", 1_750_000, 3_500_000, "90/90-17", "/uploads/u1/card.webp", true, 5],
  );
  assert.deepEqual([quote.lines[1].status, quote.lines[1].name, quote.lines[1].unitPrice, quote.lines[1].image, quote.lines[1].buyable], ["unavailable", null, null, null, false]);
});

test("a line without a photo, or with an unsafe one, gets the placeholder", () => {
  for (const image of [null, "javascript:alert(1)"]) {
    const line = toQuote(apiQuote({ items: [apiLine({ product: { ...apiLine().product, image } })] })).lines[0];
    assert.equal(line.image, PLACEHOLDER_IMAGES.tire);
  }
});

test("an order is mapped from its snapshot", () => {
  const order = toOrder(apiOrder);

  assert.deepEqual([order.number, order.statusLabel, order.grandTotal, order.items[0].name, order.items[0].spec, order.items[0].lineTotal], ["BK-7K3M9QX2TA", "در انتظار تأیید", 3_585_000, "لاستیک الف", "90/90-17", 3_500_000]);
});

/* ---------- cart view: only the quote's amounts ---------- */

test("the cart shows the quote's prices and totals, not the stored ones", () => {
  const view = cartView([cartItem()], toQuote(apiQuote()));

  assert.equal(view.confirmed, true);
  assert.deepEqual([view.subtotal, view.shippingTotal, view.grandTotal], [3_500_000, 85_000, 3_585_000]);
  assert.deepEqual([view.rows[0].title, view.rows[0].unitPrice, view.rows[0].lineTotal, view.rows[0].note], ["لاستیک الف", 1_750_000, 3_500_000, ""]);
  assert.equal(TAX_NOTE, "مبلغ‌ها بدون مالیات است.");
});

test("before the quote arrives the total is only an estimate", () => {
  const view = cartView([cartItem({ price: 100, qty: 3 })]);

  assert.deepEqual([view.confirmed, view.subtotal, view.shippingTotal], [false, 300, null]);
});

test("out of stock, reduced and unavailable lines say so and are not buyable", () => {
  const quote = toQuote(
    apiQuote({
      items: [
        apiLine({ variant_id: 1, status: "out_of_stock", quantity: 0, line_total: 0 }),
        apiLine({ variant_id: 2, status: "quantity_reduced", requested_quantity: 5, quantity: 2, line_total: 3_500_000 }),
        unavailableLine(3),
      ],
      subtotal: 3_500_000,
      grand_total: 3_585_000,
      has_changes: true,
    }),
  );
  const view = cartView([cartItem({ variantId: 1 }), cartItem({ variantId: 2, qty: 5 }), cartItem({ variantId: 3, title: "کالای قدیمی" })], quote);

  assert.deepEqual(view.rows.map((r) => [r.buyable, r.note]), [
    [false, "فعلاً موجودی ندارد و در سفارش نمی‌آید؛ برای خرید تماس بگیرید."],
    [true, "فقط ۲ عدد قابل سفارش است."],
    [false, "این کالا دیگر فروخته نمی‌شود؛ آن را از سبد حذف کنید."],
  ]);
  assert.equal(view.rows[2].title, "کالای قدیمی", "the stored name is kept for an unavailable line");
  assert.equal(view.hasChanges, true);
  assert.equal(statusNote({ status: "ok" }), "");
});

test("a cart with nothing buyable cannot be ordered", () => {
  const quote = toQuote(apiQuote({ items: [unavailableLine(41)], subtotal: 0, shipping_total: 0, grand_total: 0, orderable: false }));

  assert.equal(cartView([cartItem()], quote).orderable, false);
  assert.deepEqual(orderLines(quote), []);
});

/* ---------- address form ---------- */

test("the address form follows the server's rules", () => {
  assert.deepEqual(validateAddress(ADDRESS), {});

  const errors = validateAddress({ fullName: "ab", mobile: "0212345678", province: "", city: "ت", postal: "123", address: "کوتاه", note: "ن".repeat(1001) });
  assert.deepEqual(Object.keys(errors).sort(), ["address", "city", "fullName", "mobile", "note", "postal", "province"]);
});

test("province and city are separate fields and digits are converted", () => {
  assert.deepEqual(addressPayload(ADDRESS), {
    recipient_name: "سارا محمدی",
    recipient_phone: "09123456789",
    province: "تهران",
    city: "تهران",
    postal_code: "1234567890",
    address_line: "خیابان آزادی، پلاک ۱۲",
    customer_note: null,
  });
});

/* ---------- order body ---------- */

test("the order sends the buyable lines with the accepted quantities and the total the customer saw", () => {
  const quote = toQuote(
    apiQuote({
      items: [apiLine({ variant_id: 41, quantity: 2 }), apiLine({ variant_id: 7, status: "quantity_reduced", requested_quantity: 9, quantity: 3 }), apiLine({ variant_id: 8, status: "out_of_stock", quantity: 0 })],
      grand_total: 9_000_000,
    }),
  );

  const body = orderBody(quote, ADDRESS);

  assert.deepEqual(body.items, [
    { variant_id: 41, quantity: 2 },
    { variant_id: 7, quantity: 3 },
  ]);
  assert.equal(body.expected_total, 9_000_000);
  assert.equal(body.payment_method, "online");
  assert.equal(body.shipping_method, "post", "the method the server priced");
  assert.equal(body.recipient_phone, "09123456789");
  assert.equal("price" in body.items[0] || "unit_price" in body.items[0], false, "no price from the browser");
});

/* ---------- Idempotency-Key ---------- */

function memoryStorage() {
  const data = new Map();
  return { getItem: (k) => (data.has(k) ? data.get(k) : null), setItem: (k, v) => data.set(k, String(v)), removeItem: (k) => data.delete(k), data };
}

test("the same request keeps its key until success, even after a page reload", () => {
  const storage = memoryStorage();
  let n = 0;
  const body = orderBody(toQuote(apiQuote()), ADDRESS);

  const first = createKeyStore(storage, () => `key-${++n}`).keyFor(body);
  // a retry after a lost response, or after reloading the page
  const again = createKeyStore(storage, () => `key-${++n}`).keyFor(JSON.parse(JSON.stringify(body)));

  assert.equal(first, "key-1");
  assert.equal(again, "key-1");
  assert.ok(storage.data.has(KEY_STORAGE));
});

test("a different cart, total or address gets a new key; success clears it", () => {
  const storage = memoryStorage();
  let n = 0;
  const keys = createKeyStore(storage, () => `key-${++n}`);
  const body = orderBody(toQuote(apiQuote()), ADDRESS);

  assert.equal(keys.keyFor(body), "key-1");
  assert.equal(keys.keyFor({ ...body, expected_total: body.expected_total + 1 }), "key-2", "a confirmed new price after a 409");
  assert.equal(keys.keyFor({ ...body, city: "کرج" }), "key-3");
  assert.notEqual(fingerprint({ ...body, shipping_method: "tipax" }), fingerprint(body), "another shipping method is another order");
  assert.equal(keys.keyFor({ ...body, items: [{ variant_id: 41, quantity: 1 }] }), "key-4");

  keys.clear();
  assert.equal(storage.data.has(KEY_STORAGE), false);
  assert.equal(keys.keyFor(body), "key-5", "the next order gets its own key");
});

test("key order in the body does not change the fingerprint; broken storage falls back to memory", () => {
  assert.equal(fingerprint({ a: 1, b: [{ y: 2, x: 1 }] }), fingerprint({ b: [{ x: 1, y: 2 }], a: 1 }));

  const broken = { getItem: () => "{bad", setItem: () => { throw new Error("full"); }, removeItem: () => { throw new Error("no"); } };
  let n = 0;
  const keys = createKeyStore(broken, () => `key-${++n}`);
  const body = { items: [], expected_total: 1 };
  assert.equal(keys.keyFor(body), "key-1");
  assert.equal(keys.keyFor(body), "key-1");
  assert.doesNotThrow(() => keys.clear());
});

test("generated keys are accepted by the server's format", async () => {
  const { newIdempotencyKey } = await import("../../src/js/checkout-state.js");
  assert.match(newIdempotencyKey(), /^[A-Za-z0-9_-]{16,64}$/);
  assert.match(newIdempotencyKey({ getRandomValues: (a) => a.fill(7) }), /^[A-Za-z0-9_-]{16,64}$/);
});

/* ---------- errors, 409 ---------- */

test("409 becomes a conflict error carrying the fresh quote", () => {
  const error = errorFromResponse(409, { message: "مبلغ تغییر کرد", reason: "price_changed", quote: apiQuote({ grand_total: 4_000_000 }) });

  assert.equal(error.kind, "conflict");
  assert.equal(error.data.reason, "price_changed");

  const result = checkoutErrors(error);
  assert.equal(result.conflict.reason, "price_changed");
  assert.equal(result.conflict.quote.grandTotal, 4_000_000);
  assert.match(result.general, /۴٬۰۰۰٬۰۰۰ تومان/);
});

test("a changed cart 409 asks the customer to check the cart", () => {
  const result = checkoutErrors(errorFromResponse(409, { message: "x", reason: "cart_changed", quote: apiQuote({ items: [apiLine({ status: "out_of_stock", quantity: 0 })] }) }));

  assert.equal(result.conflict.reason, "cart_changed");
  assert.equal(result.conflict.quote.lines[0].status, "out_of_stock");
  assert.match(result.general, /سبد را بررسی کنید/);
});

test("401 asks for sign-in; 422 goes next to the form fields", () => {
  assert.deepEqual(checkoutErrors(new ApiError("unauthenticated", "x")).needsLogin, true);

  const result = checkoutErrors(new ApiError("validation", "x", { errors: { recipient_phone: ["شماره نادرست"], postal_code: ["کد نادرست"], shipping_method: ["روش نادرست"], items: ["سبد خالی است."] } }));
  assert.deepEqual(result.fields, { mobile: "شماره نادرست", postal: "کد نادرست", shipping: "روش نادرست" });
  assert.equal(result.general, "سبد خالی است.");
});

test("network trouble says the order will not be placed twice", () => {
  assert.match(checkoutErrors(new ApiError("network", "x")).general, /دو بار ثبت نمی‌شود/);
  assert.match(checkoutErrors(new ApiError("timeout", "x")).general, /دو بار ثبت نمی‌شود/);
  assert.match(checkoutErrors(new ApiError("rate_limited", "x", { retryAfter: 30 })).general, /۳۰ ثانیه/);
});

/* ---------- shop API over the cookie client ---------- */

const json = (status, body) => new Response(JSON.stringify(body), { status, headers: { "Content-Type": "application/json" } });

function fakeServer(routes) {
  const calls = [];
  const fetchImpl = async (url, init = {}) => {
    calls.push({ url, method: init.method ?? "GET", headers: init.headers ?? {}, body: init.body ? JSON.parse(init.body) : undefined, credentials: init.credentials });
    if (url.endsWith("/sanctum/csrf-cookie")) return new Response(null, { status: 204 });
    return routes(calls.at(-1));
  };
  return { calls, shop: createShopApi(createAuthClient({ fetchImpl, cookies: () => "XSRF-TOKEN=t1", base: "/api/v1" })) };
}

test("quote posts only variant ids and quantities with the CSRF header", async () => {
  const { calls, shop } = fakeServer(() => json(200, { data: apiQuote() }));

  const quote = await shop.quote([cartItem({ price: 1 })]);

  const post = calls.find((c) => c.method === "POST");
  assert.equal(post.url, "/api/v1/cart/quote");
  assert.deepEqual(post.body, { items: [{ variant_id: 41, quantity: 2 }] });
  assert.equal(post.headers["X-XSRF-TOKEN"], "t1");
  assert.equal(post.credentials, "include");
  assert.equal(quote.grandTotal, 3_585_000);
});

test("placing an order sends the Idempotency-Key header and maps the order", async () => {
  const { calls, shop } = fakeServer(() => json(201, { data: apiOrder }));
  const body = orderBody(toQuote(apiQuote()), ADDRESS);

  const order = await shop.placeOrder(body, "a1b2c3d4-e5f6-4789-abcd-ef0123456789");

  const post = calls.find((c) => c.method === "POST");
  assert.equal(post.url, "/api/v1/orders");
  assert.equal(post.headers["Idempotency-Key"], "a1b2c3d4-e5f6-4789-abcd-ef0123456789");
  assert.equal(post.headers["X-XSRF-TOKEN"], "t1");
  assert.deepEqual(post.body, body);
  assert.equal(order.number, "BK-7K3M9QX2TA");
});

test("a 409 from checkout reaches the page as a conflict with the new quote", async () => {
  const { shop } = fakeServer(() => json(409, { message: "x", reason: "price_changed", quote: apiQuote({ grand_total: 3_700_000 }) }));

  await assert.rejects(shop.placeOrder({}, "a".repeat(20)), (error) => {
    assert.equal(error.kind, "conflict");
    assert.equal(checkoutErrors(error).conflict.quote.grandTotal, 3_700_000);
    return true;
  });
});

test("the key is the same on a retry after a network failure", async () => {
  const storage = memoryStorage();
  const keys = createKeyStore(storage);
  let attempt = 0;
  const sent = [];
  const { shop } = fakeServer((call) => {
    sent.push(call.headers["Idempotency-Key"]);
    attempt += 1;
    if (attempt === 1) throw new TypeError("network down");
    return json(200, { data: apiOrder });
  });
  const body = orderBody(toQuote(apiQuote()), ADDRESS);

  await assert.rejects(shop.placeOrder(body, keys.keyFor(body)), (error) => error.kind === "network");
  const order = await shop.placeOrder(body, keys.keyFor(body));

  assert.equal(sent[0], sent[1]);
  assert.equal(order.number, "BK-7K3M9QX2TA");
});

test("the recipient mobile is filled from the account only into an empty, untouched field", () => {
  const user = { id: 1, name: "سارا", phone: "09121234567", email: null };
  assert.equal(mobilePrefill("", user), "09121234567");
  assert.equal(mobilePrefill("   ", user), "09121234567");
  assert.equal(mobilePrefill("09350000000", user), null, "never overwrites what is there");
  assert.equal(mobilePrefill("", user, true), null, "the customer cleared it on purpose");
  assert.equal(mobilePrefill("", null), null, "guest");
  assert.equal(mobilePrefill("", { name: "x", phone: null, email: "old@example.test" }), null, "old account without a mobile");
  assert.equal(mobilePrefill("", { phone: "021" }), null);
});

test("the recipient mobile may be typed with +98, 98 or 0098 and is sent in the 09 form", () => {
  for (const mobile of ["+989123456789", "+98 912 345 6789", "989123456789", "00989123456789", "۰۹۱۲۳۴۵۶۷۸۹", "+۹۸۹۱۲۳۴۵۶۷۸۹"]) {
    assert.equal("mobile" in validateAddress({ ...ADDRESS, mobile }), false, mobile);
    assert.equal(addressPayload({ ...ADDRESS, mobile }).recipient_phone, "09123456789", mobile);
  }
  for (const mobile of ["", "+98912345678", "+971501234567", "98212345678", "0912345678x"]) assert.ok(validateAddress({ ...ADDRESS, mobile }).mobile, mobile);
});
