import { test } from "node:test";
import assert from "node:assert/strict";
import { toOrder, toQuote } from "../../src/js/api/mappers.js";
import { createShopApi } from "../../src/js/shop-api.js";
import { orderDetailView } from "../../src/js/account-state.js";
import { cartView } from "../../src/js/checkout-state.js";
import { PROVINCES, shippingLine, shippingName, shippingQuery } from "../../src/js/shipping.js";

const options = [
  { method: "tipax", label: "تیپاکس", collect: true, cost: 0 },
  { method: "post", label: "پست پیشتاز", collect: false, cost: 390_000 },
  { method: "pickup", label: "تحویل حضوری", collect: false, cost: 0 },
];
const quote = (over) => toQuote({ items: [], subtotal: 1000, shipping_options: options, shipping_method: null, shipping_total: null, discount_total: 0, grand_total: 1000, orderable: true, ...over });
const line = (view) => shippingLine(view.shipping, view.shippingTotal);

test("collect shipping says so next to its zero and is never called free", () => {
  assert.deepEqual(line(cartView([], quote({ shipping_method: "tipax", shipping_total: 0 }))), { label: "هزینه‌ی ارسال (تیپاکس)", value: "۰ تومان (پس‌کرایه)" });
  assert.deepEqual(line(cartView([], quote({ shipping_method: "post", shipping_total: 390_000 }))), { label: "هزینه‌ی ارسال (پست پیشتاز)", value: "۳۹۰٬۰۰۰ تومان" });
  assert.deepEqual(line(cartView([], quote({ shipping_method: "pickup", shipping_total: 0 }))), { label: "هزینه‌ی ارسال (تحویل حضوری)", value: "۰ تومان" });
  assert.equal(shippingName(options[0]), "تیپاکس (پس‌کرایه)");
  assert.equal(shippingName(null), "");
});

test("before a method is chosen the cost is unknown, not zero", () => {
  const mapped = quote();
  assert.equal(mapped.shipping, null);
  assert.equal(mapped.shippingOptions.length, 3);
  assert.deepEqual(line(cartView([], mapped)), { label: "هزینه‌ی ارسال", value: "در تسویه‌حساب مشخص می‌شود" });
});

test("the address goes with the quote only when province and city are complete", async () => {
  assert.deepEqual(shippingQuery({ province: "تهران", city: "ت" }, "post"), {});
  assert.deepEqual(shippingQuery({ province: "", city: "تهران" }), {});
  assert.deepEqual(shippingQuery({ province: "تهران", city: "ت".repeat(61) }), {});
  assert.deepEqual(shippingQuery({ province: "تهران", city: " تهران " }), { province: "تهران", city: "تهران" });

  const sent = [];
  const shop = createShopApi({ post: async (path, body) => (sent.push(body), { data: { items: [] } }) });
  await shop.quote([{ variantId: 4, qty: 1 }], shippingQuery({ province: "تهران", city: "تهران" }, "courier"));
  assert.deepEqual(sent, [{ items: [{ variant_id: 4, quantity: 1 }], province: "تهران", city: "تهران", shipping_method: "courier" }]);
});

test("an order keeps its method; an order from before methods shows only its cost", () => {
  const view = (over) => orderDetailView(toOrder({ order_number: "BK-1", grand_total: 1, shipping_total: 0, items: [], ...over }));
  const placed = view({ shipping: { method: "courier", label: "پیک فوری", collect: true } });
  assert.deepEqual(line(placed), { label: "هزینه‌ی ارسال (پیک فوری)", value: "۰ تومان (پس‌کرایه)" });
  assert.deepEqual(line(view({ shipping: null, shipping_total: 85_000 })), { label: "هزینه‌ی ارسال", value: "۸۵٬۰۰۰ تومان" });
});

test("the province list has all 31 provinces once", () => {
  assert.equal(new Set(PROVINCES).size, 31);
});
