import { test } from "node:test";
import assert from "node:assert/strict";
import { existsSync, readFileSync, readdirSync } from "node:fs";
import { STORE } from "../../src/js/store-info.js";
import { callButton, stockBadge } from "../../src/js/utils.js";

const read = (file) => readFileSync(file, "utf8");
const pages = readdirSync(".").filter((f) => f.endsWith(".html"));
const official = ["about.html", "contact.html", "terms.html", "privacy.html"];

test("the written pages show the same store details as the footer and checkout", () => {
  for (const value of [STORE.name, STORE.phone, STORE.phoneHref, STORE.address, STORE.hours]) assert.ok(read("contact.html").includes(value), value);
  for (const value of [STORE.phone, STORE.address, STORE.hours]) assert.ok(read("terms.html").includes(value), value);
  assert.ok(read("privacy.html").includes(STORE.phone));
});

test("every page is built and served, and the footer links the four official pages", () => {
  const vite = read("vite.config.js");
  const site = read("backend/config/site.php");
  const layout = read("src/js/layout.js");
  for (const file of pages) {
    assert.ok(vite.includes(`page('${file}')`), `${file} in vite.config.js`);
    assert.ok(site.includes(`'${file}' => '${file}'`), `${file} in config/site.php`);
    assert.ok(read(file).includes('id="site-footer"'), `${file} has the footer`);
  }
  const footer = layout.slice(layout.indexOf("const footer ="));
  for (const file of official) assert.ok(footer.includes(`page("${file}")`), file);
});

test("links inside the pages point to pages and sections that exist", () => {
  for (const file of pages) {
    for (const [, target, hash] of read(file).matchAll(/href="\.\/([a-z-]+\.html)(?:#([a-z-]+))?"/g)) {
      assert.ok(existsSync(target), `${file} → ${target}`);
      if (hash) assert.ok(read(target).includes(`id="${hash}"`), `${file} → ${target}#${hash}`);
    }
  }
});

test("no made-up contact details, empty links or demo notices are left", () => {
  for (const file of [...pages, "src/js/layout.js"]) {
    assert.doesNotMatch(read(file), /021-00000000|example\.com|href="#"|نسخه‌ی نمایشی|نمونه و نمایشی/, file);
  }
});

test("every page has the tab icon, and the panel uses the same files", () => {
  for (const file of pages) {
    for (const icon of ["favicon.ico", "favicon.svg", "apple-touch-icon.png"]) assert.ok(read(file).includes(`./src/image/icons/${icon}`), `${file}: ${icon}`);
  }
  for (const icon of ["favicon.ico", "favicon.svg", "apple-touch-icon.png"]) {
    assert.ok(readFileSync(`src/image/icons/${icon}`).equals(readFileSync(`backend/public/${icon}`)), icon);
  }
});

test("the stock badge: black text, only the background changes", () => {
  assert.match(stockBadge(true), /text-bk-ink bg-bk-in-stock">موجود</);
  assert.match(stockBadge(false), /text-bk-ink bg-bk-out-stock">تماس بگیرید</);
});

test("the support numbers are callable, in the given order, and out-of-stock buttons open them", () => {
  assert.deepEqual(STORE.supportPhones.map((p) => p.label), ["09122495651", "09122451258"]);
  for (const { label, href } of STORE.supportPhones) assert.equal(href, `tel:+98${label.slice(1)}`);
  assert.match(callButton("h-10"), /^<button type="button" data-open-support class="h-10 [^"]*bg-bk-out-stock text-bk-ink[^>]*>تماس بگیرید</);
  assert.match(read("src/js/common.js"), /import "\.\/support\.js"/);
});
