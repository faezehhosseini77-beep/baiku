import { test } from "node:test";
import assert from "node:assert/strict";
import {
  DEFAULT_MAX_QTY,
  addItem,
  applyQuote,
  capOf,
  cartCount,
  cartLine,
  cartTotal,
  changeQty,
  droppedNotice,
  lineKey,
  loadCart,
  parseCart,
  quoteItems,
  removeItem,
} from "../../src/js/cart-store.js";

// سبدی که نسخه‌ی قبلی سایت (پیش از API) در localStorage گذاشته است: بدون variantId
const LEGACY = [
  { id: "tire-demo-1", title: "لاستیک نمونه ۱", spec: "90/90-17", price: 1450000, image: "/baiku/image/a.svg", qty: 2 },
  { id: "oil-demo-3", title: "روغن نمونه ۳", spec: "10W-40 · 4T · 1L", price: 690000, image: "/baiku/image/b.svg", qty: 1 },
];

const variantLine = (over = {}) => ({ id: "tire-demo-1", variantId: 41, title: "لاستیک نمونه ۱", spec: "90/90-17", price: 1500000, image: "x.svg", maxOrderable: 3, ...over });

test("old rows without a variant are dropped once and counted for a message", () => {
  const { items, dropped } = loadCart(JSON.stringify([...LEGACY, variantLine({ qty: 2 })]));

  assert.equal(dropped, 2);
  assert.deepEqual(items.map(lineKey), ["v:41"]);
  assert.match(droppedNotice(dropped), /۲ کالای قدیمی/);
  assert.equal(droppedNotice(0), "");

  // saved again, the cart has no old rows left, so the message does not come back
  const again = loadCart(JSON.stringify(items));
  assert.equal(again.dropped, 0);
  assert.deepEqual(again.items, items);
});

test("a cart row keeps only what the cart needs", () => {
  const [item] = parseCart(JSON.stringify([{ ...variantLine({ qty: 2 }), extra: "x", price: "1500000" }]));

  assert.deepEqual(item, { id: "tire-demo-1", variantId: 41, title: "لاستیک نمونه ۱", spec: "90/90-17", price: 1500000, image: "x.svg", qty: 2, maxOrderable: 3 });
  assert.deepEqual(parseCart(JSON.stringify([variantLine({ variantId: "41" })]))[0].variantId, 41, "a numeric string id is accepted");
});

test("broken storage never throws and keeps the good rows", () => {
  assert.deepEqual(loadCart(null), { items: [], dropped: 0 });
  assert.deepEqual(loadCart("not json"), { items: [], dropped: 0 });
  assert.deepEqual(loadCart('{"id":"x"}'), { items: [], dropped: 0 });

  const { items, dropped } = loadCart(
    JSON.stringify([null, 5, { variantId: 0 }, { variantId: -3 }, { variantId: 1.5 }, { variantId: "abc" }, { variantId: 9, qty: -4 }, { variantId: 10, qty: "2", price: "x" }]),
  );
  assert.deepEqual(items.map((it) => [it.variantId, it.qty, it.price]), [[9, 1, 0], [10, 2, 0]]);
  assert.equal(dropped, 0, "broken rows are not counted as old products");
});

test("duplicate rows of one variant are merged", () => {
  const items = parseCart(JSON.stringify([variantLine({ qty: 1 }), variantLine({ qty: 1 })]));
  assert.deepEqual(items.map((it) => [lineKey(it), it.qty]), [["v:41", 2]]);
});

test("a stored quantity above the cap is clamped; without a cap the limit is 10", () => {
  assert.equal(parseCart(JSON.stringify([variantLine({ qty: 9 })]))[0].qty, 3);
  assert.equal(parseCart(JSON.stringify([variantLine({ qty: 99, maxOrderable: null })]))[0].qty, DEFAULT_MAX_QTY);
  // a variant that has since gone out of stock still shows as one row, not zero
  assert.equal(parseCart(JSON.stringify([variantLine({ qty: 2, maxOrderable: 0 })]))[0].qty, 1);
});

test("each variant of one product is its own row", () => {
  let items = [];
  ({ items } = addItem(items, variantLine(), 1));
  ({ items } = addItem(items, variantLine({ variantId: 42, spec: "100/80-17" }), 1));

  assert.deepEqual(items.map(lineKey), ["v:41", "v:42"]);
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

  r = addItem([], { id: "old", title: "بدون تنوع", price: 1 }, 1);
  assert.deepEqual([r.added, r.items.length], [0, 0], "a product without a variant is never added");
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
  assert.equal(capOf({ maxOrderable: null }), DEFAULT_MAX_QTY);
});

test("the quote request carries only variant ids and quantities, never prices", () => {
  const items = parseCart(JSON.stringify([variantLine({ qty: 2 }), variantLine({ variantId: 7, qty: 1, price: 1 })]));

  assert.deepEqual(quoteItems(items), [
    { variant_id: 41, quantity: 2 },
    { variant_id: 7, quantity: 1 },
  ]);
  assert.equal(cartTotal(items), 1500000 * 2 + 1);
  assert.equal(cartCount(items), 3);
});

test("a quote refreshes names, prices and caps, and lowers a reduced quantity", () => {
  const items = parseCart(JSON.stringify([variantLine({ qty: 3, price: 1 }), variantLine({ variantId: 7, qty: 5, maxOrderable: 10 }), variantLine({ variantId: 8, qty: 2 }), variantLine({ variantId: 9, qty: 1 })]));
  const line = (over) => ({ slug: "tire-x", name: "لاستیک تازه", spec: "100/80-17", unitPrice: 2_000_000, image: "/uploads/u/card.webp", maxOrderable: 10, quantity: 1, ...over });

  const next = applyQuote(items, {
    lines: [
      line({ variantId: 41, status: "ok", quantity: 3 }),
      line({ variantId: 7, status: "quantity_reduced", quantity: 2, maxOrderable: 2 }),
      line({ variantId: 8, status: "out_of_stock", quantity: 0, maxOrderable: 0 }),
      { variantId: 9, status: "unavailable", quantity: 0, name: null, slug: null, image: null, unitPrice: null, spec: "" },
    ],
  });

  assert.deepEqual([next[0].title, next[0].price, next[0].image, next[0].id, next[0].qty], ["لاستیک تازه", 2_000_000, "/uploads/u/card.webp", "tire-x", 3]);
  assert.deepEqual([next[1].qty, next[1].maxOrderable], [2, 2], "reduced to what the server accepted");
  assert.deepEqual([next[2].qty, next[2].maxOrderable], [2, 0], "out of stock keeps the row for the customer to see");
  assert.deepEqual([next[3].title, next[3].maxOrderable], ["لاستیک نمونه ۱", 0], "unavailable keeps the stored name");
  assert.equal(items[1].qty, 5, "the input is not changed");
});

test("cart lines carry the variant from the product page or the card's primary variant", () => {
  const card = { id: "oil-demo-1", name: "روغن", price: 690000, image: "o.svg", variantId: 7, maxOrderable: 10 };
  assert.deepEqual(cartLine(card, null, "10W-40"), { id: "oil-demo-1", variantId: 7, title: "روغن", spec: "10W-40", price: 690000, image: "o.svg", maxOrderable: 10 });

  const chosen = { variantId: 8, price: 2400000, maxOrderable: 2 };
  assert.deepEqual(
    [cartLine(card, chosen, "10W-40 · 4L").variantId, cartLine(card, chosen).price, cartLine(card, chosen).maxOrderable],
    [8, 2400000, 2]
  );
});
