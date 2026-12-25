import { test } from "node:test";
import assert from "node:assert/strict";
import { customSpecs, specTableHtml } from "../../src/js/specs.js";
import { toProduct } from "../../src/js/api/mappers.js";
import { withVariant } from "../../src/js/product-state.js";
import { tires } from "../../src/data/tires.js";
import { apiProduct } from "./fixtures.js";

const specs = [
  { label: "کشور سازنده", value: "ایران" },
  { label: "وزن", value: "3.5 kg" },
];

test("the panel's display specs follow the fixed rows, in the panel's order", () => {
  const product = toProduct({ ...apiProduct(tires[0]), specs });
  const html = specTableHtml(withVariant(product, product.variants[0])); // همان شکلی که صفحه می‌سازد
  const at = ["سایز کامل", "رده‌ی سرعت", "کشور سازنده", "ایران", "وزن", "3.5 kg"].map((text) => html.indexOf(text));
  assert.ok(at.every((i) => i >= 0), String(at));
  assert.deepEqual(at, [...at].sort((a, b) => a - b));
});

test("a part has only its display specs", () => {
  assert.equal(specTableHtml({ category: "part", specs }).match(/<tr/g).length, 2);
  assert.equal(specTableHtml({ category: "part", specs: null }), "");
});

test("display specs are escaped and incomplete rows are left out", () => {
  const html = specTableHtml({ category: "part", specs: [{ label: "<b>x</b>", value: '<img src=x onerror="1">' }] });
  assert.doesNotMatch(html, /<b>|<img/);
  assert.match(html, /&lt;img/);
  assert.deepEqual(customSpecs({ specs: [{ label: "الف", value: " " }, { value: "ب" }, null] }), []);
  assert.deepEqual(customSpecs({}), []);
});
