import { test } from "node:test";
import assert from "node:assert/strict";
import { tires } from "../../src/data/tires.js";
import { oils } from "../../src/data/oils.js";
import {
  FILTER_KEYS,
  SORTS,
  buildProductQuery,
  categorySlug,
  fromApiFilterKey,
  fromApiSort,
  imageFor,
  safeImageUrl,
  toImages,
  toApiFilterKey,
  toApiSort,
  toCard,
  toFilterOptions,
  toProduct,
  variantSpec,
} from "../../src/js/api/mappers.js";
import { apiCard, apiProduct, apiVariant, frontendFields } from "./fixtures.js";

const pick = (object, keys) => Object.fromEntries(keys.map((key) => [key, object[key]]));

/* ---------- names ---------- */

test("filter keys map both ways, including tubeType and oilType", () => {
  assert.equal(toApiFilterKey("tubeType"), "tube_type");
  assert.equal(toApiFilterKey("oilType"), "engine_type");
  assert.equal(fromApiFilterKey("tube_type"), "tubeType");
  assert.equal(fromApiFilterKey("engine_type"), "oilType");
  assert.equal(toApiFilterKey("color"), null);

  for (const [front, api] of Object.entries(FILTER_KEYS)) {
    assert.equal(fromApiFilterKey(toApiFilterKey(front)), front);
    assert.match(api, /^[a-z_]+$/, "API keys are snake_case");
  }
});

test("sort values map both ways", () => {
  assert.equal(toApiSort("price-asc"), "price_asc");
  assert.equal(toApiSort("price-desc"), "price_desc");
  assert.equal(fromApiSort("price_asc"), "price-asc");
  assert.equal(toApiSort("cheapest"), null);
  assert.deepEqual(Object.values(SORTS), ["popular", "newest", "price_asc", "price_desc"]);
});

test("the frontend filter groups only use keys the mapper knows", async () => {
  const keys = ["width", "aspect", "rim", "size", "tubeType", "brand", "viscosity", "api", "jaso", "base", "volume"];
  for (const key of keys) assert.notEqual(toApiFilterKey(key), null, key);
});

test("category slugs from kinds", () => {
  assert.equal(categorySlug("tire"), "tires");
  assert.equal(categorySlug("oil"), "oils");
  assert.equal(categorySlug("tires"), "tires");
  assert.equal(categorySlug("lab-sport"), "lab-sport");
});

/* ---------- query string ---------- */

test("empty state gives an empty query", () => {
  assert.equal(buildProductQuery(), "");
  assert.equal(buildProductQuery({ sort: "popular", page: 1, query: "   ", checks: { width: new Set() } }), "");
});

test("full state gives the API keys and values", () => {
  const query = buildProductQuery({
    category: "tire",
    checks: { tubeType: new Set(["tubeless"]), rim: new Set(["17", "14"]), width: [] },
    min: 1_000_000,
    max: 2_500_000.7,
    inStockOnly: true,
    query: "  دوچرخ 90/90  ",
    sort: "price-asc",
    page: 3,
    perPage: 24,
  });

  const params = new URLSearchParams(query);
  assert.equal(params.get("category"), "tires");
  assert.deepEqual(params.getAll("filter[tube_type][]"), ["tubeless"]);
  assert.deepEqual(params.getAll("filter[rim][]"), ["14", "17"]);
  assert.equal(params.has("filter[width][]"), false);
  assert.equal(params.get("price_min"), "1000000");
  assert.equal(params.get("price_max"), "2500000");
  assert.equal(params.get("in_stock"), "1");
  assert.equal(params.get("q"), "دوچرخ 90/90");
  assert.equal(params.get("sort"), "price_asc");
  assert.equal(params.get("page"), "3");
  assert.equal(params.get("per_page"), "24");
});

test("the same filters always give the same query (stable order, no duplicates)", () => {
  const a = buildProductQuery({ checks: { brand: ["b", "a", "a"], size: ["90/90-17"] } });
  const b = buildProductQuery({ checks: { brand: new Set(["a", "b"]), size: new Set(["90/90-17"]) } });
  assert.equal(a, b);
});

test("unknown filter key or sort throws instead of sending a request the API rejects", () => {
  assert.throws(() => buildProductQuery({ checks: { color: ["red"] } }), /Unknown filter key: color/);
  assert.throws(() => buildProductQuery({ sort: "cheapest" }), /Unknown sort: cheapest/);
});

test("negative or non-numeric prices are left out", () => {
  assert.equal(buildProductQuery({ min: -5, max: Number.NaN }), "");
  assert.equal(buildProductQuery({ min: 0 }), "price_min=0");
});

/* ---------- cards: every demo product maps back to what the frontend uses today ---------- */

test("every demo tire card maps back to its src/data object", () => {
  for (const tire of tires) {
    const card = toCard(apiCard(tire));
    const expected = frontendFields(tire);

    assert.deepEqual(pick(card, Object.keys(expected)), expected, tire.id);
    assert.equal(card.image, imageFor("tire"));
    assert.equal(card.sku, tire.id.replace("tire-demo-", "DEMO-TIRE-"));
    assert.equal(card.maxOrderable, tire.inStock ? 10 : 0);
  }
});

test("every demo oil card maps back to its src/data object", () => {
  for (const oil of oils) {
    const card = toCard(apiCard(oil));
    const expected = frontendFields(oil);

    assert.deepEqual(pick(card, Object.keys(expected)), expected, oil.id);
    assert.equal(card.image, imageFor("oil"));
  }
});

test("an oil card without the product-level oil spec has no oil fields (needs the 4-3 backend change)", () => {
  const card = toCard(apiCard(oils[0], { withOil: false }));

  assert.equal(card.volume, oils[0].volume);
  assert.equal(card.viscosity, undefined);
  assert.equal(card.oilType, undefined);
});

test("cards never carry an exact stock number", () => {
  for (const item of [...tires, ...oils]) {
    const card = toCard(apiCard(item));
    assert.equal("stock" in card || "stockQuantity" in card || "stock_quantity" in card, false);
    assert.ok(card.maxOrderable <= 10);
  }
});

test("a card without brand or variant still maps", () => {
  const card = toCard({ id: 1, slug: "gloves", name: "Gloves", kind: "accessory", brand: null, price: 450000, in_stock: true, is_featured: false, is_demo: false, added_at: "2026-12-01" });

  assert.equal(card.brand, null);
  assert.equal(card.variantId, null);
  assert.equal(card.maxOrderable, 0);
  assert.equal(card.image, imageFor("accessory"));
  assert.notEqual(imageFor("accessory"), imageFor("tire"));
});

/* ---------- product page ---------- */

test("product page maps variants and fills spec fields from the first variant", () => {
  const tire = tires[0];
  const second = { ...apiVariant({ ...tire, id: "tire-demo-50", size: "100/80-17", width: "100", aspect: 80 }), compare_at_price: 2_500_000, price: 2_100_000, in_stock: false, max_orderable: 0 };
  const product = toProduct(apiProduct(tire, [second]));

  assert.equal(product.id, tire.id);
  assert.equal(product.size, tire.size);
  assert.equal(product.variants.length, 2);
  assert.deepEqual(pick(product.variants[1], ["sku", "size", "width", "aspect", "price", "compareAtPrice", "inStock", "maxOrderable"]), {
    sku: "DEMO-TIRE-50", size: "100/80-17", width: "100", aspect: 80, price: 2_100_000, compareAtPrice: 2_500_000, inStock: false, maxOrderable: 0,
  });
  assert.equal(product.description, null);
});

test("oil product page maps product-level and variant-level specs", () => {
  const oil = oils[0];
  const product = toProduct(apiProduct(oil));
  const expected = frontendFields(oil);

  assert.deepEqual(pick(product, Object.keys(expected)), expected);
  assert.equal(product.variants[0].volume, oil.volume);
});

/* ---------- filter options ---------- */

test("filter options use frontend keys and keep the API values unchanged", () => {
  const options = toFilterOptions({
    category: { id: 1, slug: "tires", name: "لاستیک", kind: "tire", kind_label: "لاستیک", sort_order: 1, children: [] },
    total: 9,
    in_stock: 7,
    price: { min: 1_150_000, max: 3_200_000 },
    groups: [
      { key: "width", label: "پهنا (میلی‌متر)", values: [{ value: "2.75", label: "2.75", count: 1 }, { value: "90", label: "90", count: 3 }] },
      { key: "tube_type", label: "تیوپی / تیوپلس", values: [{ value: "tube", label: "تیوپی", count: 6 }] },
      { key: "brand", label: "برند", values: [{ value: "demo-brand-1", label: "برند نمونه الف", count: 3 }] },
    ],
  });

  assert.deepEqual(options.groups.map((g) => g.key), ["width", "tubeType", "brand"]);
  assert.deepEqual(options.groups.map((g) => g.apiKey), ["width", "tube_type", "brand"]);
  assert.deepEqual(options.groups[0].values.map((v) => v.value), ["2.75", "90"]);
  assert.equal(options.groups[2].values[0].value, "demo-brand-1");
  assert.deepEqual(options.price, { min: 1_150_000, max: 3_200_000 });
  assert.equal(options.inStock, 7);

  // A value sent back as a filter reaches the API unchanged under the API key
  const params = new URLSearchParams(buildProductQuery({ checks: { [options.groups[1].key]: [options.groups[1].values[0].value] } }));
  assert.deepEqual(params.getAll("filter[tube_type][]"), ["tube"]);
});

/* ---------- photos (step 6-4 API, 6-5 frontend) ---------- */

const photo = (uuid) => ({ card: `/uploads/${uuid}/card.webp`, large: `/uploads/${uuid}/large.webp` });

test("a card shows the API's main photo and falls back to the placeholder without one", () => {
  const withPhoto = toCard({ ...apiCard(tires[0]), image: "/uploads/u-1/card.webp" });
  assert.equal(withPhoto.image, "/uploads/u-1/card.webp");
  assert.equal(withPhoto.hasPhoto, true);

  for (const missing of [null, undefined, ""]) {
    const card = toCard({ ...apiCard(oils[0]), image: missing });
    assert.equal(card.image, imageFor("oil"), String(missing));
    assert.equal(card.hasPhoto, false);
  }
});

test("only same-site paths and https URLs are used as images", () => {
  for (const ok of ["/uploads/a/card.webp", "https://cdn.example.com/a.webp"]) assert.equal(safeImageUrl(ok), ok);
  for (const bad of ["javascript:alert(1)", "data:image/svg+xml,<svg/>", "//evil.example/x.webp", "http://plain.example/x.webp", 'x" onerror="alert(1)', "/a b.webp", "", null, 42, {}]) {
    assert.equal(safeImageUrl(bad), null, String(bad));
  }

  const card = toCard({ ...apiCard(tires[0]), image: "javascript:alert(1)" });
  assert.equal(card.image, imageFor("tire"), "an unsafe URL never reaches an <img>");
});

test("the product page keeps every photo in API order", () => {
  const product = toProduct({ ...apiProduct(tires[0]), image: photo("b").card, images: [photo("b"), photo("a"), photo("c")] });

  assert.deepEqual(product.images, [photo("b"), photo("a"), photo("c")]);
  assert.equal(product.image, photo("b").card, "the main photo is the first one");
  assert.deepEqual(toProduct(apiProduct(tires[0])).images, [], "no photos → empty list");
});

test("broken photo entries are dropped and a missing size falls back to the other", () => {
  assert.deepEqual(
    toImages([photo("a"), { card: "javascript:x", large: "javascript:y" }, null, { large: "/uploads/b/large.webp" }, { card: "/uploads/c/card.webp", large: "" }]),
    [photo("a"), { card: "/uploads/b/large.webp", large: "/uploads/b/large.webp" }, { card: "/uploads/c/card.webp", large: "/uploads/c/card.webp" }],
  );
  assert.deepEqual(toImages(undefined), []);
  assert.deepEqual(toImages("nope"), []);
});

test("a card renders the photo contained, and an empty brand line when there is no brand", async () => {
  const { productCard } = await import("../../src/js/product-card.js");
  const card = toCard({ id: 9, slug: "no-brand", name: "Tire", kind: "tire", brand: null, price: 1, in_stock: true, is_featured: false, is_demo: false, added_at: "2026-12-19", image: "/uploads/u/card.webp" });
  const html = productCard(card);

  assert.ok(html.includes('src="/uploads/u/card.webp"'));
  assert.ok(html.includes("object-contain"), "real photos are not cropped");
  assert.equal(html.includes(">null<"), false, "found in the acceptance check: a product without a brand showed 'null'");
  assert.ok(productCard(toCard(apiCard(tires[0]))).includes("object-cover"), "placeholders keep their look");
});

test("one size with two production dates: told apart in the picker and cart, and chosen on the product page", () => {
  const variant = (id, price, production_date) => ({
    id, sku: `T-${id}`, label: null, price, compare_at_price: null, in_stock: true, max_orderable: 3,
    tire: { size: "90/90-17", width: "90", aspect_ratio: 90, rim_diameter: 17, tube_type: "tubeless", production_date, load_index: null, speed_rating: null },
  });
  const [fresh, old] = [variant(1, 1_900_000, "۱۴۰۴/۰۵"), variant(2, 1_500_000, "۱۴۰۲/۰۱")];
  const base = { id: 1, slug: "t", name: "لاستیک", kind: "tire", category: { slug: "tires", kind: "tire" }, brand: null, in_stock: true };

  assert.equal(variantSpec(old), "90/90-17 — تولید ۱۴۰۲/۰۱");
  assert.equal(toCard({ ...base, price: 1_500_000, primary_variant: fresh }).needsChoice, true, "the shown price is the other variant's");
  assert.equal(toCard({ ...base, price: 1_900_000, primary_variant: fresh }).needsChoice, false);
  assert.equal(toCard({ ...base, price: 1_900_000, primary_variant: { ...fresh, in_stock: false } }).needsChoice, true);
  assert.deepEqual(toProduct({ ...base, price: 1_500_000, variants: [fresh, old] }).variants.map((v) => v.productionDate), ["۱۴۰۴/۰۵", "۱۴۰۲/۰۱"]);
});
