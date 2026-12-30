/*
  checkout-state.js — منطق بدون DOM سبد و تسویه‌حساب (با node --test آزموده می‌شود)

  - cartView: ردیف‌ها و جمع‌ها فقط از پاسخ cart/quote؛ تا رسیدن quote جمع «تأییدنشده» است.
  - orderBody: بدنه‌ی POST /orders؛ فقط سطرهای قابل خرید با تعدادی که سرور پذیرفت،
    و expected_total همان جمع کلی که کاربر دیده است.
  - createKeyStore: Idempotency-Key تا موفقیت حفظ می‌شود. همان درخواست (مثلاً تکرار بعد از
    قطع شبکه) همان کلید را می‌گیرد؛ اگر سبد، مبلغ یا آدرس عوض شود کلید تازه ساخته می‌شود تا
    سرور سفارش قبلی را به‌جای سفارش تازه برنگرداند.
  - checkoutErrors: هر خطای ثبت سفارش → پیام فارسی، خطای کنار فیلد، نیاز به ورود یا تعارض ۴۰۹.
*/
import { toEnglishDigits } from "./utils.js";
import { toQuote } from "./api/mappers.js";
import { normalizeMobile, waitText } from "./auth-state.js";

export const PAYMENT_METHOD = "online";
export const TAX_NOTE = "مبلغ‌ها بدون مالیات است.";

/* ---------- ردیف‌ها و جمع‌ها ---------- */

// توضیح سطری که دقیقاً همان‌طور که کاربر خواسته قابل خرید نیست
export function statusNote(row) {
  switch (row.status) {
    case "out_of_stock":
      return "فعلاً موجودی ندارد و در سفارش نمی‌آید؛ برای خرید تماس بگیرید.";
    case "unavailable":
      return "این کالا دیگر فروخته نمی‌شود؛ آن را از سبد حذف کنید.";
    case "quantity_reduced":
      return `فقط ${Number(row.quantity).toLocaleString("fa-IR")} عدد قابل سفارش است.`;
    default:
      return "";
  }
}

/*
  سبد + quote → { rows, subtotal, shipping, shippingTotal, discountTotal, grandTotal, orderable, confirmed, hasChanges }
  shippingTotal=null یعنی روش ارسال هنوز انتخاب نشده و در جمع نیست.
  confirmed=false یعنی هنوز quote نرسیده و جمع فقط تخمین از قیمت‌های ذخیره‌شده است.
*/
export function cartView(items, quote = null) {
  const byVariant = new Map((quote?.lines ?? []).map((line) => [line.variantId, line]));

  const rows = items.map((it) => {
    const line = byVariant.get(it.variantId) ?? null;
    const row = {
      variantId: it.variantId,
      slug: it.id,
      title: line?.name ?? it.title,
      image: line?.image ?? it.image,
      spec: line?.spec || it.spec,
      qty: it.qty,
      status: line?.status ?? null,
      quantity: line ? line.quantity : it.qty,
      unitPrice: line ? line.unitPrice : it.price,
      lineTotal: line ? line.lineTotal : it.price * it.qty,
      buyable: line ? line.buyable : true,
    };
    return { ...row, note: statusNote(row) };
  });

  if (!quote) {
    const subtotal = rows.reduce((sum, row) => sum + row.lineTotal, 0);
    return { rows, subtotal, shipping: null, shippingTotal: null, discountTotal: 0, grandTotal: subtotal, orderable: rows.length > 0, confirmed: false, hasChanges: false };
  }

  return {
    rows,
    subtotal: quote.subtotal,
    shipping: quote.shipping,
    shippingTotal: quote.shippingTotal,
    discountTotal: quote.discountTotal,
    grandTotal: quote.grandTotal,
    orderable: quote.orderable,
    confirmed: true,
    hasChanges: quote.hasChanges,
  };
}

/* ---------- فرم نشانی ---------- */

// نام فیلد فرم → نام فیلد API
export const ADDRESS_FIELDS = {
  fullName: "recipient_name",
  mobile: "recipient_phone",
  province: "province",
  city: "city",
  postal: "postal_code",
  address: "address_line",
  note: "customer_note",
};

export const SHIPPING_REQUIRED = "روش ارسال را انتخاب کنید.";

const API_TO_FORM = { ...Object.fromEntries(Object.entries(ADDRESS_FIELDS).map(([form, api]) => [api, form])), shipping_method: "shipping" };

const digits = (v) => toEnglishDigits(String(v ?? "")).replace(/[\s-]/g, "");

// همان قاعده‌های سرور (PlaceOrderRequest)؛ پیام‌ها هم همان‌اند
const RULES = [
  ["fullName", (v) => v.trim().length >= 3 && v.trim().length <= 100, "نام و نام خانوادگی را کامل وارد کنید."],
  ["mobile", (v) => normalizeMobile(v) !== null, "شماره‌ی همراه درست نیست؛ مثل ۰۹۱۲۳۴۵۶۷۸۹ یا ⁦+۹۸۹۱۲۳۴۵۶۷۸۹⁩ وارد کنید."],
  ["province", (v) => v.trim().length >= 2 && v.trim().length <= 60, "استان را وارد کنید."],
  ["city", (v) => v.trim().length >= 2 && v.trim().length <= 60, "شهر را وارد کنید."],
  ["postal", (v) => /^\d{10}$/.test(digits(v)), "کد پستی ۱۰ رقمی را وارد کنید."],
  ["address", (v) => v.trim().length >= 10 && v.trim().length <= 500, "نشانی را کامل‌تر بنویسید."],
  ["note", (v) => v.trim().length <= 1000, "توضیحات حداکثر ۱۰۰۰ حرف است."],
];

// مقدارهای فرم → { نام فیلد: پیام } برای فیلدهای نادرست (خالی یعنی درست)
export function validateAddress(values) {
  const errors = {};
  for (const [name, isValid, message] of RULES) {
    if (!isValid(String(values[name] ?? ""))) errors[name] = message;
  }
  return errors;
}

/*
  موبایل گیرنده از حساب (مرحله‌ی ۹-۶): فقط وقتی خانه خالی است و کاربر خودش چیزی در آن
  ننوشته است؛ گیرنده می‌تواند کس دیگری باشد، پس همیشه قابل تغییر می‌ماند.
  → شماره برای گذاشتن در خانه، یا null یعنی دست نزن
*/
export function mobilePrefill(currentValue, user, edited = false) {
  if (edited || String(currentValue ?? "").trim() !== "") return null;
  const phone = digits(user?.phone);
  return /^09\d{9}$/.test(phone) ? phone : null;
}

// مقدارهای فرم → فیلدهای نشانی API
export function addressPayload(values) {
  const text = (name) => String(values[name] ?? "").trim();
  return {
    recipient_name: text("fullName"),
    recipient_phone: normalizeMobile(values.mobile) ?? digits(values.mobile),
    province: text("province"),
    city: text("city"),
    postal_code: digits(values.postal),
    address_line: text("address"),
    customer_note: text("note") || null,
  };
}

/* ---------- بدنه‌ی سفارش ---------- */

// سطرهای قابل خرید quote با تعدادی که سرور پذیرفت
export const orderLines = (quote) =>
  (quote?.lines ?? []).filter((line) => line.buyable).map((line) => ({ variant_id: line.variantId, quantity: line.quantity }));

export function orderBody(quote, values) {
  return {
    items: orderLines(quote),
    expected_total: quote.grandTotal,
    payment_method: PAYMENT_METHOD,
    shipping_method: quote.shipping?.method ?? null, // همانی که سرور برای این شهر قیمت داده
    ...addressPayload(values),
  };
}

/* ---------- Idempotency-Key ---------- */

// متن ثابت یک درخواست (ترتیب کلیدها مهم نیست)
export function fingerprint(body) {
  const sort = (value) =>
    Array.isArray(value) ? value.map(sort) : value && typeof value === "object" ? Object.fromEntries(Object.keys(value).sort().map((k) => [k, sort(value[k])])) : value;
  return JSON.stringify(sort(body));
}

export function newIdempotencyKey(cryptoImpl = globalThis.crypto) {
  if (cryptoImpl?.randomUUID) return cryptoImpl.randomUUID();
  const bytes = new Uint8Array(16);
  cryptoImpl.getRandomValues(bytes);
  return [...bytes].map((b) => b.toString(16).padStart(2, "0")).join("");
}

export const KEY_STORAGE = "baiku-checkout-key";

/*
  storage: مثل sessionStorage (getItem/setItem/removeItem). اگر ذخیره ممکن نبود، کلید در حافظه می‌ماند.
  keyFor(body): همان کلید برای همان درخواست، کلید تازه برای درخواست متفاوت.
  clear(): پس از ثبت موفق.
*/
export function createKeyStore(storage, makeKey = newIdempotencyKey) {
  let memory = null;

  const read = () => {
    try {
      const saved = JSON.parse(storage?.getItem(KEY_STORAGE) ?? "null");
      return saved && typeof saved.key === "string" && typeof saved.fingerprint === "string" ? saved : memory;
    } catch {
      return memory;
    }
  };

  const write = (value) => {
    memory = value;
    try {
      if (value) storage?.setItem(KEY_STORAGE, JSON.stringify(value));
      else storage?.removeItem(KEY_STORAGE);
    } catch {
      // فقط در حافظه‌ی همین صفحه
    }
  };

  return {
    keyFor(body) {
      const print = fingerprint(body);
      const saved = read();
      if (saved?.fingerprint === print) return saved.key;
      const key = makeKey();
      write({ key, fingerprint: print });
      return key;
    },
    clear: () => write(null),
  };
}

/* ---------- خطاهای ثبت سفارش ---------- */

/*
  ApiError → {
    fields: { نام فیلد فرم: پیام }, general: پیام | null,
    needsLogin: boolean, conflict: { reason, message, quote } | null
  }
*/
export function checkoutErrors(error) {
  const result = { fields: {}, general: null, needsLogin: false, conflict: null };

  switch (error?.kind) {
    case "conflict": {
      const quote = error.data?.quote ? toQuote(error.data.quote) : null;
      const reason = error.data?.reason ?? "cart_changed";
      result.conflict = { reason, message: error.data?.message ?? error.message, quote };
      result.general =
        reason === "price_changed" && quote
          ? `مبلغ سفارش تغییر کرد. مبلغ جدید ${Number(quote.grandTotal).toLocaleString("fa-IR")} تومان است. اگر موافقید، دوباره «ثبت سفارش و پرداخت» را بزنید.`
          : "موجودی یا وضعیت بعضی از کالاهای سبد تغییر کرد. سبد را بررسی کنید و دوباره «ثبت سفارش و پرداخت» را بزنید.";
      break;
    }
    case "unauthenticated":
      result.needsLogin = true;
      result.general = "برای ثبت سفارش ابتدا وارد حساب کاربری شوید.";
      break;
    case "validation": {
      for (const [field, messages] of Object.entries(error.errors ?? {})) {
        const first = Array.isArray(messages) ? messages[0] : messages;
        if (!first) continue;
        const formField = API_TO_FORM[field];
        if (formField) result.fields[formField] ??= first;
        else result.general ??= first;
      }
      if (!Object.keys(result.fields).length && !result.general) result.general = "اطلاعات واردشده درست نیست.";
      break;
    }
    case "rate_limited":
      result.general = `درخواست‌ها زیاد بود. لطفاً ${waitText(error.retryAfter ?? 60)} دیگر دوباره امتحان کنید.`;
      break;
    case "csrf":
      result.general = "نشست شما منقضی شده است. صفحه را تازه کنید و دوباره امتحان کنید.";
      break;
    case "network":
      result.general = "اتصال به سرور برقرار نشد. اتصال اینترنت را بررسی کنید و دوباره امتحان کنید؛ سفارش دو بار ثبت نمی‌شود.";
      break;
    case "timeout":
      result.general = "پاسخ سرور طول کشید. دوباره امتحان کنید؛ سفارش دو بار ثبت نمی‌شود.";
      break;
    case "server":
      result.general = "خطایی در سرور رخ داد. کمی بعد دوباره امتحان کنید.";
      break;
    default:
      result.general = "ثبت سفارش انجام نشد. دوباره امتحان کنید.";
  }

  return result;
}
