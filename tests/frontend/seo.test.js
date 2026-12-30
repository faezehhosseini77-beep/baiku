import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync, readdirSync } from "node:fs";
import { STORE } from "../../src/js/store-info.js";
import { productCard } from "../../src/js/product-card.js";

const SITE = "https://baikucyclet.com";
const PRIVATE = ["account.html", "checkout.html", "payment-result.html"];
const read = (file) => readFileSync(file, "utf8");
const pages = readdirSync(".").filter((f) => f.endsWith(".html"));
const open = pages.filter((f) => ![...PRIVATE, "product.html"].includes(f)); // سربرگ محصول را سرور می‌سازد: ProductSeoTest
const meta = (html, name) => html.match(new RegExp(`<meta (?:name|property)="${name}" content="([^"]*)"`))?.[1];
const title = (html) => html.match(/<title>([^<]+)<\/title>/)[1];

test("every public page has its own title, description, canonical and link preview", () => {
  assert.equal(open.length, 11);
  for (const file of open) {
    const html = read(file);
    const url = `${SITE}/${file === "index.html" ? "" : file}`;
    const description = meta(html, "description");
    assert.ok(description.length >= 60 && description.length <= 170, `${file}: ${description.length}`);
    assert.ok(title(html).length <= 65, file);
    assert.equal(html.match(/<link rel="canonical" href="([^"]+)"/)[1], url);
    assert.equal(html.split('rel="canonical"').length, 2, file);
    assert.equal(meta(html, "og:url"), url);
    assert.equal(meta(html, "og:title"), title(html));
    assert.equal(meta(html, "og:description"), description);
    assert.equal(meta(html, "og:image"), `${SITE}/og-image.jpg`);
    assert.equal(meta(html, "robots"), undefined, `${file} is open to Google`);
  }
  assert.equal(new Set(open.map((f) => title(read(f)))).size, open.length);
  assert.equal(new Set(open.map((f) => meta(read(f), "description"))).size, open.length);
});

test("private pages are noindex and closed in robots.txt; the catalog API stays open", () => {
  const robots = read("backend/public/robots.txt");
  for (const file of PRIVATE) {
    assert.equal(meta(read(file), "robots"), "noindex", file);
    assert.ok(robots.includes(`Disallow: /${file}\n`), file);
  }
  for (const line of ["Disallow: /admin", "Disallow: /api/", "Allow: /api/v1/products", "Allow: /api/v1/categories", `Sitemap: ${SITE}/sitemap.xml`]) {
    assert.ok(robots.includes(`${line}\n`), line);
  }
});

test("every page has exactly one h1", () => {
  for (const file of pages) assert.equal(read(file).split("<h1").length - 1, file === "product.html" ? 0 : 1, file);
  // صفحه‌ی محصول h1 را خودش می‌سازد: یکی برای محصول و یکی برای «پیدا نشد»، هیچ‌وقت با هم
  assert.equal(read("src/js/product-page.js").split("<h1").length - 1, 2);
});

test("the home page tells Google the same store details as the footer", () => {
  const data = JSON.parse(read("index.html").match(/<script type="application\/ld\+json">([\s\S]+?)<\/script>/)[1]);
  assert.equal(data["@type"], "AutoPartsStore");
  assert.equal(data.url, `${SITE}/`);
  assert.equal(`tel:${data.telephone}`, STORE.phoneHref);
  assert.equal(`${data.address.addressLocality}، ${data.address.streetAddress}`, STORE.address);
  assert.equal(STORE.hours, "شنبه تا چهارشنبه ۹ تا ۲۰، پنج‌شنبه ۹ تا ۱۶", "the opening hours in index.html must change with it");
  assert.deepEqual(data.openingHoursSpecification.map((d) => [[d.dayOfWeek].flat().length, d.opens, d.closes]), [[5, "09:00", "20:00"], [1, "09:00", "16:00"]]);
});

test("a product photo has the product's name as its alt text", () => {
  const card = productCard({ id: "x", name: 'لاستیک "الف"', image: "/a.webp", category: "tire", price: 1, inStock: true });
  assert.match(card, /<img [^>]*alt="لاستیک &quot;الف&quot;"/);
});
