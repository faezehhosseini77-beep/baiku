/*
  links.js — آدرس صفحه‌های سایت از یک جا (مرحله‌ی ۸-۴)

  لینک نسبی مثل "./tires.html" زیر /product/{slug} به /product/tires.html می‌رسد و می‌شکند،
  پس همه‌ی لینک‌های بین صفحه‌ها از این‌جا ساخته می‌شوند:
  - build:site (لاراول صفحه‌ها را در ریشه سرو می‌کند): VITE_LARAVEL_SITE=1 ← "/tires.html" و "/product/{slug}"
  - توسعه با Vite و build مربوط به GitHub Pages: BASE_URL (مثلاً "/baiku/") ← "/baiku/product.html?id={slug}"
  - node --test (بدون import.meta.env): "./tires.html" مثل قبل
*/

const ENV = import.meta.env ?? {};

export const LARAVEL_SITE = ENV.VITE_LARAVEL_SITE === "1";

export const PAGES_BASE = LARAVEL_SITE ? "/" : ENV.BASE_URL || "./";

// آدرس یک صفحه‌ی سایت، با query یا #بخش در صورت نیاز: page("guide.html#tire-size")
export const page = (name, base = PAGES_BASE) => `${base}${name}`;

// آدرس صفحه‌ی محصول؛ variant اختیاری است
export function productUrl(slug, { variant = null, laravel = LARAVEL_SITE, base = PAGES_BASE } = {}) {
  const query = new URLSearchParams();
  if (!laravel) query.set("id", slug);
  if (variant) query.set("variant", String(variant));
  const q = query.toString();

  return laravel
    ? `/product/${encodeURIComponent(slug)}${q ? `?${q}` : ""}`
    : `${base}product.html${q ? `?${q}` : ""}`;
}

// نام صفحه‌ی فعلی برای منو و هدر؛ /product/{slug} همان product.html است
export function pageName(pathname) {
  if (/\/product\/[^/]+\/?$/.test(pathname ?? "")) return "product.html";
  return (pathname ?? "").split("/").pop() || "index.html";
}
