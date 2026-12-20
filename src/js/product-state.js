/*
  product-state.js — منطق صفحه‌ی محصول بدون DOM (با node --test آزموده می‌شود)
*/

// slug از آدرس: /product/{slug} (سایت روی لاراول)، یا ?id=... و ?slug=... (توسعه، Pages و لینک‌های قدیمی)؛
// null یعنی آدرس نامعتبر و بی‌نیاز به درخواست
export function slugFromUrl(search, pathname = "") {
  const params = new URLSearchParams(search);
  const fromPath = /\/product\/([^/]+)\/?$/.exec(pathname ?? "")?.[1];
  let raw = params.get("slug") ?? params.get("id") ?? "";
  if (fromPath) {
    try {
      raw = decodeURIComponent(fromPath);
    } catch {
      return null;
    }
  }
  const slug = raw.trim().toLowerCase();
  return /^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(slug) && slug.length <= 191 ? slug : null;
}

// شناسه‌ی تنوع از آدرس (?variant=12)
export function variantIdFromUrl(search) {
  const n = Number(new URLSearchParams(search).get("variant"));
  return Number.isSafeInteger(n) && n > 0 ? n : null;
}

/*
  تنوع پیش‌فرض: همانی که در آدرس آمده (اگر هنوز وجود دارد)،
  وگرنه اولین تنوع موجود، وگرنه اولین تنوع.
*/
export function pickVariant(variants, wantedId = null) {
  if (!variants?.length) return null;
  return variants.find((v) => v.variantId === wantedId) ?? variants.find((v) => v.inStock) ?? variants[0];
}

/*
  محصول با فیلدهای تنوع انتخاب‌شده (قیمت، موجودی، سایز، حجم و ...)
  تا specs.js، getSpec و سازگاری بدون تغییر کار کنند.
*/
export function withVariant(product, variant) {
  if (!variant) return { ...product, inStock: false, maxOrderable: 0 };
  const { label, compareAtPrice, ...fields } = variant;
  return { ...product, ...fields, variantLabel: label, compareAtPrice: compareAtPrice ?? null };
}

// تعداد انتخابی بین ۱ و سقف قابل سفارش (سقف ۰ یعنی ناموجود: تعداد همان ۱ می‌ماند و دکمه غیرفعال است)
export const clampQty = (qty, maxOrderable) => Math.min(Math.max(1, Math.floor(Number(qty)) || 1), Math.max(1, maxOrderable ?? 1));

// قیمت قبل از تخفیف فقط وقتی معنی دارد که از قیمت فعلی بیشتر باشد
export const showCompareAt = (variant) => Boolean(variant?.compareAtPrice && variant.compareAtPrice > variant.price);

/*
  عکس‌های گالری: عکس‌های واقعی به ترتیب، یا اگر محصول عکسی ندارد فقط عکس نمونه‌ی کارت.
  placeholder: true یعنی عکس نمونه است.
*/
export function galleryImages(product) {
  const images = Array.isArray(product?.images) ? product.images.filter((i) => i?.large || i?.card) : [];
  if (images.length) return images.map((i) => ({ card: i.card ?? i.large, large: i.large ?? i.card, placeholder: false }));
  return product?.image ? [{ card: product.image, large: product.image, placeholder: true }] : [];
}

// شماره‌ی عکس بعدی/قبلی در گالری (حلقه‌ای)؛ برای کلیدهای جهت‌دار
export const stepImage = (index, step, count) => (count > 0 ? (((index + step) % count) + count) % count : 0);
