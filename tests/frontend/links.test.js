import { test } from "node:test";
import assert from "node:assert/strict";
import { PAGES_BASE, page, pageName, productUrl } from "../../src/js/links.js";
import { slugFromUrl } from "../../src/js/product-state.js";

test("outside Vite (node) page links stay relative, as before", () => {
  assert.equal(PAGES_BASE, "./");
  assert.equal(page("tires.html"), "./tires.html");
  assert.equal(productUrl("tire-demo-1"), "./product.html?id=tire-demo-1");
});

test("Pages and the Vite dev server: links start at BASE_URL", () => {
  assert.equal(page("guide.html#tire-size", "/baiku/"), "/baiku/guide.html#tire-size");
  assert.equal(productUrl("tire-demo-1", { laravel: false, base: "/baiku/" }), "/baiku/product.html?id=tire-demo-1");
  assert.equal(productUrl("tire-demo-1", { laravel: false, base: "/baiku/", variant: 12 }), "/baiku/product.html?id=tire-demo-1&variant=12");
});

test("the Laravel site: pages at the root and /product/{slug}", () => {
  assert.equal(page("checkout.html", "/"), "/checkout.html");
  assert.equal(productUrl("tire-demo-1", { laravel: true }), "/product/tire-demo-1");
  assert.equal(productUrl("tire-demo-1", { laravel: true, variant: 7 }), "/product/tire-demo-1?variant=7");
  assert.equal(productUrl("a b/c", { laravel: true }), "/product/a%20b%2Fc", "the slug never escapes its path segment");
});

test("absolute page links do not break under /product/{slug}", () => {
  const under = new URL("https://shop.example.ir/product/tire-demo-1");
  assert.equal(new URL(page("tires.html", "/"), under).pathname, "/tires.html");
  assert.equal(new URL(productUrl("oil-demo-1", { laravel: true }), under).pathname, "/product/oil-demo-1");
  // what the old relative links did:
  assert.equal(new URL("./tires.html", under).pathname, "/product/tires.html");
});

test("the current page name treats /product/{slug} as the product page", () => {
  assert.equal(pageName("/product/tire-demo-1"), "product.html");
  assert.equal(pageName("/product/tire-demo-1/"), "product.html");
  assert.equal(pageName("/baiku/product.html"), "product.html");
  assert.equal(pageName("/tires.html"), "tires.html");
  assert.equal(pageName("/"), "index.html");
  assert.equal(pageName("/baiku/"), "index.html");
});

test("the slug comes from /product/{slug}, or from ?id= in development", () => {
  assert.equal(slugFromUrl("", "/product/tire-demo-1"), "tire-demo-1");
  assert.equal(slugFromUrl("?variant=3", "/product/Tire-Demo-1/"), "tire-demo-1");
  assert.equal(slugFromUrl("?id=other", "/product/tire-demo-1"), "tire-demo-1", "the path wins over a stray ?id=");
  assert.equal(slugFromUrl("?id=tire-demo-1", "/baiku/product.html"), "tire-demo-1");
  assert.equal(slugFromUrl("", "/product/bad%20slug"), null);
  assert.equal(slugFromUrl("", "/product/%E0%A4%A"), null, "a broken escape is not a crash");
  assert.equal(slugFromUrl("", "/product/a/b"), null);
});

test("no script builds a relative page link (it would break under /product/{slug})", async () => {
  const { readFileSync, readdirSync } = await import("node:fs");
  const offenders = [];
  for (const dir of ["src/js", "src/js/api", "src/js/ui"]) {
    for (const file of readdirSync(dir).filter((f) => f.endsWith(".js"))) {
      if (`${dir}/${file}` === "src/js/links.js") continue;
      readFileSync(`${dir}/${file}`, "utf8").split("\n").forEach((line, i) => {
        if (/["'`]\.\/[a-z-]+\.html/.test(line)) offenders.push(`${dir}/${file}:${i + 1}`);
      });
    }
  }
  assert.deepEqual(offenders, []);
});
