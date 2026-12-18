/*
  cart-store.js — منطق سبد خرید بدون DOM (با node --test آزموده می‌شود)

  شکل هر ردیف سبد (همان آرایه‌ی ساده در localStorage["baiku-cart"]):
    { id, variantId, title, spec, price, image, qty, maxOrderable }
      id           : slug محصول (همان id قدیمی، مثلاً "tire-demo-1")
      variantId    : شناسه‌ی تنوع در API؛ در سبدهای قدیمی وجود ندارد → null
      maxOrderable : سقف سفارش این تنوع از API؛ در سبدهای قدیمی → null (بدون سقف تازه)

  سازگاری با سبدهای قدیمی:
    - ردیف قدیمی ({ id, title, spec, price, image, qty }) دست‌نخورده می‌ماند و فقط
      variantId و maxOrderable با null کامل می‌شوند؛ نام کلید ذخیره هم عوض نشده است.
    - ردیف خراب (بدون id یا قیمت) کنار گذاشته می‌شود، به‌جای اینکه کل سبد از دست برود.
    - هیچ ردیف قدیمی خودبه‌خود به یک تنوع وصل نمی‌شود، چون معلوم نیست کدام تنوع بوده است.
*/
export const STORAGE_KEY = "baiku-cart";

// سقف تعداد برای ردیف‌هایی که سقف از API ندارند (همان سقف قدیمی صفحه‌ی محصول)
export const LEGACY_MAX_QTY = 20;

const toId = (v) => (v === null || v === undefined || v === "" ? null : v);

// یک ردیف ذخیره‌شده (قدیمی یا جدید) → شکل امروز؛ null یعنی ردیف قابل استفاده نیست
export function normalizeItem(raw) {
  if (!raw || typeof raw !== "object") return null;
  const id = typeof raw.id === "string" || typeof raw.id === "number" ? String(raw.id) : "";
  const price = Number(raw.price);
  if (!id || !Number.isFinite(price) || price < 0) return null;

  const max = Number.isInteger(raw.maxOrderable) && raw.maxOrderable >= 0 ? raw.maxOrderable : null;
  const qty = Math.max(1, Math.floor(Number(raw.qty)) || 1);

  return {
    ...raw, // فیلدهای ناشناخته‌ی نسخه‌های دیگر هم حفظ می‌شوند
    id,
    variantId: toId(raw.variantId),
    title: String(raw.title ?? ""),
    spec: String(raw.spec ?? ""),
    price,
    image: String(raw.image ?? ""),
    qty: Math.min(qty, Math.max(1, capOf({ maxOrderable: max }))),
    maxOrderable: max,
  };
}

// کلید یکتای ردیف: هر تنوع یک ردیف؛ ردیف قدیمی بدون تنوع با slug محصول
export const lineKey = (item) => (item.variantId !== null && item.variantId !== undefined ? `v:${item.variantId}` : `p:${item.id}`);

// سقف تعداد یک ردیف (۰ یعنی فعلاً قابل سفارش نیست)
export const capOf = (item) => (item.maxOrderable === null || item.maxOrderable === undefined ? LEGACY_MAX_QTY : item.maxOrderable);

// متن ذخیره‌شده → ردیف‌های تمیز؛ ردیف‌های تکراری (یک تنوع) با هم جمع می‌شوند
export function parseCart(text) {
  let raw;
  try {
    raw = JSON.parse(text);
  } catch {
    return [];
  }
  if (!Array.isArray(raw)) return [];

  const items = [];
  for (const entry of raw) {
    const item = normalizeItem(entry);
    if (!item) continue;
    const same = items.find((it) => lineKey(it) === lineKey(item));
    if (same) same.qty = Math.min(same.qty + item.qty, capOf(same));
    else items.push(item);
  }
  return items;
}

/*
  افزودن به سبد (بدون تغییر آرایه‌ی ورودی).
  برمی‌گرداند { items, added, capped }:
    added  : چند عدد واقعاً اضافه شد
    capped : به سقف قابل سفارش خورد (کمتر از درخواست اضافه شد)
*/
export function addItem(items, product, qty = 1) {
  const wanted = Math.max(1, Math.floor(Number(qty)) || 1);
  const incoming = normalizeItem({ ...product, qty: 1 });
  if (!incoming) return { items, added: 0, capped: false };

  const key = lineKey(incoming);
  const index = items.findIndex((it) => lineKey(it) === key);
  const current = index === -1 ? null : items[index];

  // قیمت، تصویر و سقف همیشه از آخرین اطلاعات API به‌روز می‌شوند
  const line = { ...(current ?? {}), ...incoming, qty: current?.qty ?? 0 };
  const room = Math.max(0, capOf(line) - line.qty);
  const added = Math.min(wanted, room);
  if (added === 0) return { items, added: 0, capped: true };

  line.qty += added;
  const next = [...items];
  if (index === -1) next.push(line);
  else next[index] = line;
  return { items: next, added, capped: added < wanted };
}

// تغییر تعداد یک ردیف با + و − (بین ۱ و سقف)
export function changeQty(items, index, delta) {
  const it = items[index];
  if (!it) return items;
  const qty = Math.min(Math.max(1, it.qty + delta), Math.max(1, capOf(it)));
  if (qty === it.qty) return items;
  const next = [...items];
  next[index] = { ...it, qty };
  return next;
}

export const removeItem = (items, index) => items.filter((_, i) => i !== index);

export const cartTotal = (items) => items.reduce((sum, it) => sum + it.price * it.qty, 0);
export const cartCount = (items) => items.reduce((sum, it) => sum + it.qty, 0);

// ردیف سبد از محصول/کارت (خروجی mappers) و تنوع انتخاب‌شده
export function cartLine(product, variant = null, spec = "") {
  return {
    id: product.id,
    variantId: variant?.variantId ?? product.variantId ?? null,
    title: product.name,
    spec,
    price: variant?.price ?? product.price,
    image: product.image,
    maxOrderable: variant?.maxOrderable ?? product.maxOrderable ?? null,
  };
}
