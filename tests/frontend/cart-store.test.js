import { test } from "node:test";
import assert from "node:assert/strict";
import { LEGACY_MAX_QTY, addItem, capOf, cartCount, cartLine, cartTotal, changeQty, lineKey, parseCart, removeItem } from "../../src/js/cart-store.js";

// سبدی که نسخه‌ی قبلی سایت (پیش از API) در localStorage گذاشته است
const LEGACY = JSON.stringify([
  { id: "tire-demo-1", title: "لاستیک نمونه ۱", spec: "90/90-17", price: 1450000, image: "/baiku/image/a.svg", qty: 2 },
  { id: "oil-demo-3", title: "روغن نمونه ۳", spec: "10W-40 · 4T · 1L", price: 690000, image: "/baiku/image/b.svg", qty: 1 },
]);

const variantLine = (over = {}) => ({ id: "tire-demo-1", variantId: 41, title: "لاستیک نمونه ۱", spec: "90/90-17", price: 1500000, image: "x.svg", maxOrderable: 3, ...over });

test("an old cart loads unchanged; only variantId and maxOrderable are added as null", () => {
  const items = parseCart(LEGACY);
  assert.equal(items.length, 2);
  assert.deepEqual(items[0], { ...JSON.parse(LEGACY)[0], variantId: null, maxOrderable: null });
  assert.equal(cartTotal(items), 1450000 * 2 + 690000);
  assert.equal(cartCount(items), 3);
  assert.equal(lineKey(items[0]), "p:tire-demo-1");
});

test("an old cart round-trips through JSON with the same values and storage shape", () => {
  const again = parseCart(JSON.stringify(parseCart(LEGACY)));
  assert.deepEqual(again, parseCart(LEGACY));
  assert.ok(Array.isArray(JSON.parse(JSON.stringify(again))), "still a plain array under the same key");
});

test("broken storage never throws and keeps the good rows", () => {
  assert.deepEqual(parseCart(null), []);
  assert.deepEqual(parseCart("not json"), []);
  assert.deepEqual(parseCart('{"id":"x"}'), []);

  const items = parseCart(JSON.stringify([null, 5, { title: "no id", price: 1 }, { id: "a", price: "abc" }, { id: "b", price: 100, qty: -4 }, { id: "c", price: 50, qty: "2" }]));
  assert.deepEqual(items.map((it) => [it.id, it.qty]), [["b", 1], ["c", 2]]);
});

test("duplicate rows of one variant (or one old product) are merged", () => {
  const items = parseCart(JSON.stringify([variantLine({ qty: 1 }), variantLine({ qty: 1 }), { id: "p", price: 1, qty: 1 }, { id: "p", price: 1, qty: 2 }]));
  assert.deepEqual(items.map((it) => [lineKey(it), it.qty]), [["v:41", 2], ["p:p", 3]]);
});

test("a stored quantity above the cap is clamped; an old row keeps the old limit", () => {
  assert.equal(parseCart(JSON.stringify([variantLine({ qty: 9 })]))[0].qty, 3);
  assert.equal(parseCart(JSON.stringify([{ id: "old", price: 1, qty: 99 }]))[0].qty, LEGACY_MAX_QTY);
  // a variant that has since gone out of stock still shows as one row, not zero
  assert.equal(parseCart(JSON.stringify([variantLine({ qty: 2, maxOrderable: 0 })]))[0].qty, 1);
});

test("each variant of one product is its own row; old rows are not merged into a variant", () => {
  let items = parseCart(LEGACY);
  ({ items } = addItem(items, variantLine(), 1));
  ({ items } = addItem(items, variantLine({ variantId: 42, spec: "100/80-17" }), 1));

  assert.deepEqual(items.map(lineKey), ["p:tire-demo-1", "p:oil-demo-3", "v:41", "v:42"]);
});

test("adding respects max_orderable and says how much fitted", () => {
  let items = [];
  let r = addItem(items, variantLine(), 2);
  assert.deepEqual([r.added, r.capped, r.items[0].qty], [2, false, 2]);

  r = addItem(r.items, variantLine(), 5);
  assert.deepEqual([r.added, r.capped, r.items[0].qty], [1, true, 3]);

  const before = r.items;
  r = addItem(before, variantLine(), 1);
  assert.deepEqual([r.added, r.capped], [0, true]);
  assert.equal(r.items, before, "nothing changes when the cap is reached");

  r = addItem([], variantLine({ maxOrderable: 0 }), 1);
  assert.deepEqual([r.added, r.items.length], [0, 0], "an unavailable variant is never added");
});

test("adding again refreshes price and cap from the API but keeps the quantity", () => {
  let { items } = addItem([], variantLine(), 2);
  ({ items } = addItem(items, variantLine({ price: 1600000, maxOrderable: 10 }), 1));
  assert.deepEqual([items[0].price, items[0].maxOrderable, items[0].qty], [1600000, 10, 3]);
});

test("plus and minus stay between 1 and the cap; remove drops the row", () => {
  let { items } = addItem([], variantLine(), 3);
  assert.equal(changeQty(items, 0, 1), items, "plus at the cap changes nothing");
  items = changeQty(items, 0, -1);
  assert.equal(items[0].qty, 2);
  items = changeQty(changeQty(items, 0, -1), 0, -1);
  assert.equal(items[0].qty, 1);
  assert.equal(changeQty(items, 5, 1), items, "unknown index is ignored");
  assert.deepEqual(removeItem(items, 0), []);
  assert.equal(capOf({ maxOrderable: null }), LEGACY_MAX_QTY);
});

test("cart lines carry the variant from the product page or the card's primary variant", () => {
  const card = { id: "oil-demo-1", name: "روغن", price: 690000, image: "o.svg", variantId: 7, maxOrderable: 10 };
  assert.deepEqual(cartLine(card, null, "10W-40"), { id: "oil-demo-1", variantId: 7, title: "روغن", spec: "10W-40", price: 690000, image: "o.svg", maxOrderable: 10 });

  const chosen = { variantId: 8, price: 2400000, maxOrderable: 2 };
  assert.deepEqual(
    [cartLine(card, chosen, "10W-40 · 4L").variantId, cartLine(card, chosen).price, cartLine(card, chosen).maxOrderable],
    [8, 2400000, 2]
  );

  // a card built from local demo data (home page until 4-5) has no variant: an old-style row
  assert.deepEqual([cartLine({ id: "t", name: "t", price: 1, image: "" }).variantId, cartLine({ id: "t", name: "t", price: 1, image: "" }).maxOrderable], [null, null]);
});
