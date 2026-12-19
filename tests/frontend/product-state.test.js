import { test } from "node:test";
import assert from "node:assert/strict";
import { clampQty, galleryImages, pickVariant, showCompareAt, slugFromUrl, stepImage, variantIdFromUrl, withVariant } from "../../src/js/product-state.js";
import { toProduct } from "../../src/js/api/mappers.js";
import { mountLoader } from "../../src/js/ui/states.js";
import { ApiError } from "../../src/js/api.js";

test("slug comes from ?id= (old links) or ?slug=; anything odd needs no request", () => {
  assert.equal(slugFromUrl("?id=tire-demo-1"), "tire-demo-1");
  assert.equal(slugFromUrl("?slug=Oil-Demo-2"), "oil-demo-2");
  for (const bad of ["", "?id=", "?id=../etc", "?id=a%20b", "?id=-x", "?id=a--b", `?id=${"a".repeat(200)}`]) {
    assert.equal(slugFromUrl(bad), null, bad);
  }
});

test("variant id from the url", () => {
  assert.equal(variantIdFromUrl("?id=x&variant=12"), 12);
  for (const bad of ["?variant=0", "?variant=-1", "?variant=1.5", "?variant=abc", ""]) assert.equal(variantIdFromUrl(bad), null, bad);
});

const variants = [
  { variantId: 1, label: "1L", price: 600, inStock: false, maxOrderable: 0 },
  { variantId: 2, label: "4L", price: 2000, inStock: true, maxOrderable: 3 },
  { variantId: 3, label: "5L", price: 2400, inStock: true, maxOrderable: 10 },
];

test("default variant: the one in the url, else the first in stock, else the first", () => {
  assert.equal(pickVariant(variants, 3).variantId, 3);
  assert.equal(pickVariant(variants, 1).variantId, 1, "an out-of-stock variant from the url can still be shown");
  assert.equal(pickVariant(variants, 99).variantId, 2);
  assert.equal(pickVariant(variants).variantId, 2);
  assert.equal(pickVariant(variants.slice(0, 1)).variantId, 1);
  assert.equal(pickVariant([]), null);
});

test("the chosen variant drives price, stock, cap and spec fields; never a stock count", () => {
  const variant = (id, size, price, inStock, max) => ({
    id, sku: `T-${id}`, label: size, price, compare_at_price: null, in_stock: inStock, max_orderable: max,
    tire: { size, width: "90", aspect_ratio: 90, rim_diameter: 17, position: "rear", tube_type: "tube", load_index: null, speed_rating: null },
  });
  const product = toProduct({
    id: 1, slug: "tire-demo-1", name: "لاستیک", kind: "tire", category: { slug: "tires", kind: "tire" }, brand: { slug: "b", name: "B" },
    price: 900000, in_stock: true, is_featured: false, is_demo: true, added_at: "2026-01-01",
    description: null, specs: null, variants: [variant(5, "90/90-17", 900000, true, 4), variant(6, "100/80-17", 950000, false, 0)],
  });
  const second = withVariant(product, product.variants[1]);
  assert.deepEqual([second.variantId, second.price, second.inStock, second.maxOrderable, second.size], [6, 950000, false, 0, "100/80-17"]);
  assert.equal(product.name, second.name);
  for (const v of [product, second]) assert.equal("stock" in v || "stockQuantity" in v || "stock_quantity" in v, false);

  assert.deepEqual([withVariant(product, null).inStock, withVariant(product, null).maxOrderable], [false, 0]);
});

test("quantity stays between 1 and max_orderable", () => {
  assert.equal(clampQty(5, 3), 3);
  assert.equal(clampQty(0, 3), 1);
  assert.equal(clampQty(2, 0), 1);
  assert.equal(clampQty("x", 10), 1);
  assert.equal(clampQty(4, null), 1);
});

test("compare-at price only when higher", () => {
  assert.equal(showCompareAt({ price: 100, compareAtPrice: 120 }), true);
  assert.equal(showCompareAt({ price: 100, compareAtPrice: 100 }), false);
  assert.equal(showCompareAt({ price: 100, compareAtPrice: null }), false);
});

/* ---------- mountLoader.renderError: «پیدا نشد» به‌جای جعبه‌ی خطا ---------- */
function fakeContainer() {
  return { innerHTML: "", attrs: {}, addEventListener() {}, setAttribute(k, v) { this.attrs[k] = v; }, querySelector: () => null };
}
const settle = () => new Promise((r) => setTimeout(r, 0));

test("a 404 shows the page's own not-found view; other errors keep the shared error box", async () => {
  const renderError = (state) => (state.error?.kind === "not_found" ? "<p>NOT FOUND</p>" : null);

  const notFound = fakeContainer();
  mountLoader(notFound, { load: async () => { throw new ApiError("not_found", "x", { status: 404 }); }, render: () => "", renderError }).start();
  await settle();
  assert.equal(notFound.innerHTML, "<p>NOT FOUND</p>");

  const server = fakeContainer();
  mountLoader(server, { load: async () => { throw new ApiError("server", "x", { status: 500 }); }, render: () => "", renderError }).start();
  await settle();
  assert.match(server.innerHTML, /role="alert"/);
  assert.match(server.innerHTML, /data-retry/);
});

/* ---------- gallery ---------- */

test("the gallery shows the photos in order, or the placeholder when there are none", () => {
  const photos = [
    { card: "/uploads/b/card.webp", large: "/uploads/b/large.webp" },
    { card: "/uploads/a/card.webp", large: "/uploads/a/large.webp" },
  ];

  assert.deepEqual(galleryImages({ image: photos[0].card, images: photos }), photos.map((p) => ({ ...p, placeholder: false })));
  assert.deepEqual(galleryImages({ image: "/baiku/tire.svg", images: [] }), [{ card: "/baiku/tire.svg", large: "/baiku/tire.svg", placeholder: true }]);
  assert.deepEqual(galleryImages({ image: "/baiku/tire.svg" }), [{ card: "/baiku/tire.svg", large: "/baiku/tire.svg", placeholder: true }]);
  assert.deepEqual(galleryImages({}), []);
});

test("arrow keys step through the photos and wrap around", () => {
  assert.equal(stepImage(0, 1, 3), 1);
  assert.equal(stepImage(2, 1, 3), 0);
  assert.equal(stepImage(0, -1, 3), 2);
  assert.equal(stepImage(1, 0, 3), 1);
  assert.equal(stepImage(0, 1, 0), 0);
});
