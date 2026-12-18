import { test } from "node:test";
import assert from "node:assert/strict";
import { activeCount, emptyState, keepKnownValues, parseAmount, sameState, stateFromUrl, stateToUrl } from "../../src/js/listing-state.js";
import { buildProductQuery } from "../../src/js/api/mappers.js";

const TIRE_KEYS = ["width", "aspect", "rim", "size", "tubeType", "brand"];

test("price text accepts Persian digits and separators", () => {
  assert.equal(parseAmount("۱٬۵۰۰٬۰۰۰"), 1_500_000);
  assert.equal(parseAmount("1,200,000 تومان"), 1_200_000);
  assert.equal(parseAmount(""), null);
  assert.equal(parseAmount("abc"), null);
  assert.equal(parseAmount(null), null);
  assert.equal(parseAmount("9".repeat(30)), null, "absurd numbers are dropped");
});

test("url -> state: repeated keys, price, stock, search, sort", () => {
  const state = stateFromUrl("?rim=17&rim=14&tubeType=tube&min=1000000&max=۲۰۰۰۰۰۰&stock=1&q=%2090/90%20&sort=price-asc", TIRE_KEYS);

  assert.deepEqual([...state.checks.rim], ["17", "14"]);
  assert.deepEqual([...state.checks.tubeType], ["tube"]);
  assert.equal(state.min, 1_000_000);
  assert.equal(state.max, 2_000_000);
  assert.equal(state.inStockOnly, true);
  assert.equal(state.query, "90/90");
  assert.equal(state.sort, "price-asc");
});

test("url -> state ignores unknown keys, empty values and unknown sorts", () => {
  const state = stateFromUrl("?color=red&rim=&viscosity=10W-40&sort=cheapest&stock=yes&id=tire-demo-1", TIRE_KEYS);
  assert.deepEqual(state, emptyState());
});

test("state -> url is stable and leaves defaults out", () => {
  assert.equal(stateToUrl(emptyState()), "");

  const a = stateToUrl({ ...emptyState(), checks: { rim: new Set(["17", "14"]), brand: new Set(["demo-brand-1"]) }, inStockOnly: true, sort: "newest", query: "x" });
  const b = stateToUrl({ ...emptyState(), checks: { brand: new Set(["demo-brand-1"]), rim: new Set(["14", "17"]) }, inStockOnly: true, sort: "newest", query: "x" });
  assert.equal(a, b);
  assert.equal(a, "brand=demo-brand-1&rim=14&rim=17&stock=1&q=x&sort=newest");
});

test("url round trip keeps the state", () => {
  const state = { ...emptyState(), checks: { size: new Set(["90/90-17"]), tubeType: new Set(["tube", "tubeless"]) }, min: 0, max: 5_000_000, query: "لاستیک ۹۰", sort: "price-desc" };
  const back = stateFromUrl(`?${stateToUrl(state)}`, TIRE_KEYS);
  assert.ok(sameState(state, back));
  assert.equal(back.min, 0, "zero is a real minimum");
});

test("values that are not in the server's filter options are dropped (extras kept)", () => {
  const options = [
    { key: "rim", values: [{ value: "17" }, { value: "14" }] },
    { key: "volume", values: [{ value: "1L" }] },
  ];
  const state = { ...emptyState(), checks: { rim: new Set(["17", "99"]), volume: new Set(["1.3L", "5L"]), size: new Set(["x"]) } };

  const kept = keepKnownValues(state, options, { volume: ["1.3L"] });
  assert.deepEqual(Object.fromEntries(Object.entries(kept.checks).map(([k, v]) => [k, [...v]])), { rim: ["17"], volume: ["1.3L"] });
});

test("active filter count ignores search and sort", () => {
  assert.equal(activeCount(emptyState()), 0);
  assert.equal(activeCount({ ...emptyState(), checks: { rim: new Set(["17", "14"]) }, min: 0, inStockOnly: true, query: "x", sort: "newest" }), 4);
});

test("the url state turns into exactly the API query the listing sends", () => {
  const state = stateFromUrl("?tubeType=tube&rim=17&stock=1&sort=price-asc&q=90", TIRE_KEYS);
  const params = new URLSearchParams(buildProductQuery({ ...state, category: "tire", page: 1, perPage: 24 }));

  assert.equal(params.get("category"), "tires");
  assert.deepEqual(params.getAll("filter[tube_type][]"), ["tube"]);
  assert.deepEqual(params.getAll("filter[rim][]"), ["17"]);
  assert.equal(params.get("in_stock"), "1");
  assert.equal(params.get("sort"), "price_asc");
  assert.equal(params.get("q"), "90");
  assert.equal(params.get("per_page"), "24");
  assert.equal(params.has("page"), false);
});
