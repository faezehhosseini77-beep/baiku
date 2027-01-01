import { test } from "node:test";
import assert from "node:assert/strict";
import { existsSync, readFileSync } from "node:fs";
import { CATEGORIES, CATEGORY_LABELS, CATEGORY_PAGES, subcategoryFromUrl } from "../../src/js/categories.js";
import { buildProductQuery, imageFor } from "../../src/js/api/mappers.js";

test("the menu: five categories, and two subcategories under the oils", () => {
  assert.deepEqual(CATEGORIES.map((c) => c.label), ["لاستیک", "روغن‌ها", "قطعات یدکی موتور", "اکسسوری", "سایر کالاها"]);
  assert.deepEqual(CATEGORIES.filter((c) => c.children).map((c) => c.kind), ["oil"]);
  assert.deepEqual(
    CATEGORIES.find((c) => c.kind === "oil").children.map((c) => [c.label, c.href]),
    [["روغن موتور", "./oils.html?category=engine-oils"], ["روغن گیربکس", "./oils.html?category=gear-oils"]]
  );
  assert.equal(CATEGORY_LABELS.oil, "روغن‌ها");
});

test("every category page is a real product listing of its own kind", () => {
  const script = { tire: "tires-page.js", oil: "oils-page.js" };
  for (const { kind } of CATEGORIES) {
    const html = readFileSync(CATEGORY_PAGES[kind], "utf8");
    assert.ok(html.includes(`./src/js/${script[kind] ?? "category-page.js"}`), kind);
    if (!script[kind]) assert.ok(html.includes(`<body data-kind="${kind}"`), kind);
    for (const id of ["filters-form", "filter-groups", "results-grid", "results-count", "empty-state", "empty-category", "listing-search", "sort-select"]) {
      assert.equal(html.split(`id="${id}"`).length, 2, `${kind} #${id}`);
    }
    assert.ok(existsSync(new URL(imageFor(kind))), kind);
  }
});

test("each page asks the API for its own category or subcategory", () => {
  const category = (kind) => new URLSearchParams(buildProductQuery({ category: kind })).get("category");
  assert.deepEqual(CATEGORIES.map((c) => category(c.kind)), ["tires", "oils", "parts", "accessories", "others"]);
  assert.equal(category("gear-oils"), "gear-oils");
});

test("the subcategory comes from the address; anything unknown means the whole category", () => {
  assert.equal(subcategoryFromUrl("?category=gear-oils&q=x", "oil").label, "روغن گیربکس");
  for (const search of ["", "?category=", "?category=parts", "?category=<b>"]) assert.equal(subcategoryFromUrl(search, "oil"), null, search);
  assert.equal(subcategoryFromUrl("?category=gear-oils", "part"), null);
});
