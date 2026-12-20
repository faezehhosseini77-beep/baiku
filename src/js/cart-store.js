/*
  cart-store.js — منطق سبد خرید بدون DOM (با node --test آزموده می‌شود)

  شکل هر ردیف سبد (همان آرایه‌ی ساده در localStorage["baiku-cart"]):
    { id, variantId, title, spec, price, image, qty, maxOrderable }
      variantId    : شناسه‌ی تنوع در API؛ سبد فقط با همین و qty کار می‌کند (ب-۶-۲)
      id           : slug محصول (برای لینک)
      title, spec, price, image, maxOrderable : فقط برای نمایش فوری تا پاسخ cart/quote برسد؛
                     هیچ‌جا به‌عنوان قیمت پذیرفته نمی‌شوند و با هر quote تازه می‌شوند

  سبدهای قدیمی (پیش از API، بدون variantId):
    - ردیف بدون variantId یک‌بار کنار گذاشته می‌شود و loadCart تعدادشان را برمی‌گرداند تا
      صفحه پیام بدهد؛ معلوم نیست کدام تنوع بوده‌اند، پس به هیچ تنوعی وصل نمی‌شوند (تصمیم ۸).
    - ردیف خراب کنار گذاشته می‌شود، به‌جای اینکه کل سبد از دست برود.
*/
export const STORAGE_KEY = "baiku-cart";

// سقف تعداد وقتی هنوز سقفی از API نیامده (همان catalog.max_order_quantity سرور)
export const DEFAULT_MAX_QTY = 10;

// شناسه‌ی تنوع معتبر (عدد صحیح مثبت یا رشته‌ی عددی) → عدد؛ وگرنه null
const toVariantId = (v) => {
  const n = typeof v === "string" && /^\d+$/.test(v) ? Number(v) : v;
  return Number.isSafeInteger(n) && n > 0 ? n : null;
};

// سقف تعداد یک ردیف (۰ یعنی فعلاً قابل سفارش نیست)
export const capOf = (item) => (Number.isInteger(item.maxOrderable) && item.maxOrderable >= 0 ? item.maxOrderable : DEFAULT_MAX_QTY);

// یک ردیف ذخیره‌شده → شکل امروز؛ null یعنی ردیف قابل استفاده نیست (قدیمی یا خراب)
export function normalizeItem(raw) {
  if (!raw || typeof raw !== "object") return null;
  const variantId = toVariantId(raw.variantId);
  if (variantId === null) return null;

  const price = Number(raw.price);
  const max = Number.isInteger(raw.maxOrderable) && raw.maxOrderable >= 0 ? raw.maxOrderable : null;
  const qty = Math.max(1, Math.floor(Number(raw.qty)) || 1);

  return {
    id: typeof raw.id === "string" || typeof raw.id === "number" ? String(raw.id) : "",
    variantId,
    title: String(raw.title ?? ""),
    spec: String(raw.spec ?? ""),
    price: Number.isFinite(price) && price >= 0 ? price : 0,
    image: String(raw.image ?? ""),
    qty: Math.min(qty, Math.max(1, capOf({ maxOrderable: max }))),
    maxOrderable: max,
  };
}

// کلید یکتای ردیف: هر تنوع یک ردیف
export const lineKey = (item) => `v:${item.variantId}`;

// ردیفی که شبیه سبد نسخه‌ی قبلی است (محصول بدون تنوع)
const isLegacy = (raw) => Boolean(raw && typeof raw === "object" && raw.id !== undefined && toVariantId(raw.variantId) === null);

/*
  متن ذخیره‌شده → { items, dropped }
    items   : ردیف‌های تمیز؛ ردیف‌های تکراری (یک تنوع) با هم جمع می‌شوند
    dropped : چند ردیف قدیمی بدون variantId کنار گذاشته شد (برای پیام یک‌باره)
*/
export function loadCart(text) {
  let raw;
  try {
    raw = JSON.parse(text);
  } catch {
    return { items: [], dropped: 0 };
  }
  if (!Array.isArray(raw)) return { items: [], dropped: 0 };

  const items = [];
  let dropped = 0;
  for (const entry of raw) {
    const item = normalizeItem(entry);
    if (!item) {
      if (isLegacy(entry)) dropped += 1;
      continue;
    }
    const same = items.find((it) => lineKey(it) === lineKey(item));
    if (same) same.qty = Math.min(same.qty + item.qty, Math.max(1, capOf(same)));
    else items.push(item);
  }
  return { items, dropped };
}

export const parseCart = (text) => loadCart(text).items;

// پیام حذف ردیف‌های قدیمی
export const droppedNotice = (dropped) =>
  dropped > 0
    ? `${Number(dropped).toLocaleString("fa-IR")} کالای قدیمی از سبد شما برداشته شد، چون به نسخه‌ی قبلی فروشگاه تعلق داشت. اگر هنوز آن را می‌خواهید، لطفاً دوباره از صفحه‌ی محصول اضافه کنید.`
    : "";

/*
  افزودن به سبد (بدون تغییر آرایه‌ی ورودی).
  برمی‌گرداند { items, added, capped }:
    added  : چند عدد واقعاً اضافه شد
    capped : به سقف قابل سفارش خورد (کمتر از درخواست اضافه شد)
  محصول بدون variantId اضافه نمی‌شود.
*/
export function addItem(items, product, qty = 1) {
  const wanted = Math.max(1, Math.floor(Number(qty)) || 1);
  const incoming = normalizeItem({ ...product, qty: 1 });
  if (!incoming) return { items, added: 0, capped: false };

  const key = lineKey(incoming);
  const index = items.findIndex((it) => lineKey(it) === key);
  const current = index === -1 ? null : items[index];

  // نام، تصویر و سقف همیشه از آخرین اطلاعات API به‌روز می‌شوند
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

// جمع نمایشی پیش از رسیدن quote (هیچ‌جا به‌عنوان مبلغ سفارش استفاده نمی‌شود)
export const cartTotal = (items) => items.reduce((sum, it) => sum + it.price * it.qty, 0);
export const cartCount = (items) => items.reduce((sum, it) => sum + it.qty, 0);

// بدنه‌ی POST /cart/quote: فقط تنوع و تعداد (ب-۶-۱)
export const quoteItems = (items) => items.map((it) => ({ variant_id: it.variantId, quantity: it.qty }));

/*
  پاسخ quote (خروجی toQuote) → سبد تازه‌شده:
    - نام، قیمت نمایشی، تصویر، مشخصات و سقف از سرور گرفته می‌شود؛
    - quantity_reduced: تعداد به همان مقداری که سرور پذیرفت کم می‌شود؛
    - out_of_stock و unavailable: ردیف می‌ماند تا کاربر ببیند و خودش حذف کند (سقف ۰).
*/
export function applyQuote(items, quote) {
  const byVariant = new Map((quote?.lines ?? []).map((line) => [line.variantId, line]));
  return items.map((it) => {
    const line = byVariant.get(it.variantId);
    if (!line) return it;
    if (line.status === "unavailable") return { ...it, maxOrderable: 0 };

    return {
      ...it,
      id: line.slug ?? it.id,
      title: line.name ?? it.title,
      spec: line.spec || it.spec,
      price: line.unitPrice ?? it.price,
      image: line.image ?? it.image,
      maxOrderable: line.maxOrderable,
      qty: line.status === "quantity_reduced" && line.quantity > 0 ? line.quantity : it.qty,
    };
  });
}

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
