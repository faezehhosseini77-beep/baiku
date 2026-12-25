/*
  shipping.js — روش ارسال، بدون DOM (با node --test آزموده می‌شود)

  روش‌های مجاز هر شهر و مبلغ‌ها فقط از سرور می‌آیند (cart/quote)؛ اینجا فقط متن‌ها ساخته می‌شوند.
  «پس‌کرایه» یعنی کرایه را مشتری هنگام تحویل می‌دهد: ۰ تومان در این سفارش، ولی نه «رایگان».
*/
import { formatPrice } from "./utils.js";

export const PROVINCES = [
  "آذربایجان شرقی", "آذربایجان غربی", "اردبیل", "اصفهان", "البرز", "ایلام", "بوشهر", "تهران",
  "چهارمحال و بختیاری", "خراسان جنوبی", "خراسان رضوی", "خراسان شمالی", "خوزستان", "زنجان", "سمنان",
  "سیستان و بلوچستان", "فارس", "قزوین", "قم", "کردستان", "کرمان", "کرمانشاه", "کهگیلویه و بویراحمد",
  "گلستان", "گیلان", "لرستان", "مازندران", "مرکزی", "هرمزگان", "همدان", "یزد",
];

export const COLLECT = "پس‌کرایه";
export const COLLECT_NOTE = "پس‌کرایه یعنی هزینه‌ی ارسال در این پرداخت حساب نمی‌شود و آن را هنگام تحویل می‌پردازید.";

// { label, collect } → «تیپاکس (پس‌کرایه)»؛ null برای سفارش‌های پیش از روش ارسال
export const shippingName = (shipping) => (shipping ? `${shipping.label}${shipping.collect ? ` (${COLLECT})` : ""}` : "");

export const shippingCost = (cost, collect = false) => `${formatPrice(cost)} تومان${collect ? ` (${COLLECT})` : ""}`;

/*
  ردیف «هزینه‌ی ارسال» در خلاصه‌ها: total = null یعنی هنوز روشی انتخاب نشده است.
  → { label, value }
*/
export function shippingLine(shipping, total, pending = "در تسویه‌حساب مشخص می‌شود") {
  return {
    label: shipping ? `هزینه‌ی ارسال (${shipping.label})` : "هزینه‌ی ارسال",
    value: total === null || total === undefined ? pending : shippingCost(total, shipping?.collect),
  };
}

/*
  مقدار فرم → آنچه همراه سبد برای قیمت‌گذاری ارسال فرستاده می‌شود؛ تا استان و شهر کامل نشده‌اند خالی است
*/
export function shippingQuery({ province, city } = {}, method = null) {
  const p = String(province ?? "").trim();
  const c = String(city ?? "").trim();
  if (p.length < 2 || p.length > 60 || c.length < 2 || c.length > 60) return {};
  return { province: p, city: c, ...(method && { shipping_method: method }) };
}
