/*
  account-state.js — منطق بدون DOM صفحه‌ی حساب کاربری (با node --test آزموده می‌شود)

  - جزئیات سفارش فقط از snapshot خود سفارش ساخته می‌شود (نام، برچسب، مشخصات و قیمت
    زمان خرید)، نه از کاتالوگ فعلی؛ پس سفارش قدیمی همان‌طور که خریده شد خوانده می‌شود.
  - تاریخ‌ها با تقویم شمسی (Intl و fa-IR).
*/
import { TUBE } from "./product-card.js";
import { waitText } from "./auth-state.js";

// همان قالب Order::newOrderNumber در سرور
export const ORDER_NUMBER = /^BK-[0-9A-Z]{10}$/;

// شماره‌ی سفارش از ?order=… (هر چیز دیگری نادیده گرفته می‌شود)
export function orderFromSearch(search) {
  const value = new URLSearchParams(search ?? "").get("order");
  const number = value?.trim().toUpperCase() ?? "";
  return ORDER_NUMBER.test(number) ? number : null;
}

const dateFormat = new Intl.DateTimeFormat("fa-IR-u-ca-persian", { year: "numeric", month: "long", day: "numeric", timeZone: "Asia/Tehran" });
const dateTimeFormat = new Intl.DateTimeFormat("fa-IR-u-ca-persian", { year: "numeric", month: "long", day: "numeric", hour: "2-digit", minute: "2-digit", timeZone: "Asia/Tehran" });

// ISO → «۲۸ آذر ۱۴۰۵» (با ساعت اگر withTime)؛ تاریخ نامعتبر → ""
export function formatOrderDate(iso, { withTime = false } = {}) {
  const date = new Date(iso ?? "");
  if (Number.isNaN(date.getTime())) return "";
  return (withTime ? dateTimeFormat : dateFormat).format(date);
}

// رنگ برچسب وضعیت (کلاس‌های Tailwind موجود در تم)
export function statusTone(status) {
  switch (status) {
    case "cancelled":
      return "border-bk-red/60 text-bk-red";
    case "awaiting_payment":
      return "border-bk-red bg-bk-red text-white";
    case "delivered":
      return "border-bk-fg/60 text-bk-fg";
    default:
      return "border-bk-line text-bk-muted";
  }
}

// مشخصات یک سطر سفارش از snapshot: «لاستیک · Pirelli · 90/90-17 · تیوپلس · تولید ۱۴۰۴/۰۵»
export function itemSpecs(specs) {
  if (!specs) return [];
  const parts = [];
  if (specs.brand) parts.push(specs.brand);
  const tire = specs.tire;
  if (tire) {
    // نام نوع از مقدارش ساخته می‌شود، چون سفارش‌های قدیمی متن قبلی را ذخیره کرده‌اند
    parts.push(tire.size, TUBE[tire.tube_type] ?? tire.tube_type_label, tire.production_date && `تولید ${tire.production_date}`);
    if (tire.load_index || tire.speed_rating) parts.push(`${tire.load_index ?? ""}${tire.speed_rating ?? ""}`);
  }
  const oil = specs.oil;
  if (oil) parts.push(oil.viscosity, oil.volume, oil.engine_type_label, oil.api_grade && `API ${oil.api_grade}`, oil.jaso_grade && `JASO ${oil.jaso_grade}`);
  return parts.filter((part) => part !== undefined && part !== null && String(part).trim() !== "").map(String);
}

// سفارش (toOrder) → آنچه صفحه‌ی جزئیات نشان می‌دهد
export function orderDetailView(order) {
  const r = order.recipient ?? {};
  return {
    number: order.number,
    status: order.status,
    statusLabel: order.statusLabel,
    placedAt: formatOrderDate(order.placedAt, { withTime: true }),
    payment: order.paymentMethodLabel ?? "",
    paidAt: formatOrderDate(order.paidAt, { withTime: true }),
    refId: order.lastPayment?.status === "succeeded" ? (order.lastPayment.refId ?? "") : "",
    canPay: order.canPay,
    rows: order.items.map((item) => ({
      name: item.name,
      label: item.label,
      sku: item.sku,
      specs: itemSpecs(item.specs),
      unitPrice: item.unitPrice,
      quantity: item.quantity,
      lineTotal: item.lineTotal,
    })),
    subtotal: order.subtotal,
    shipping: order.shipping,
    shippingTotal: order.shippingTotal,
    discountTotal: order.discountTotal,
    grandTotal: order.grandTotal,
    recipient: {
      name: r.name ?? "",
      phone: r.phone ?? "",
      place: [r.province, r.city].filter(Boolean).join("، "),
      address: r.address_line ?? "",
      postalCode: r.postal_code ?? "",
    },
    note: order.note ?? "",
  };
}

// خطای بارگذاری فهرست یا جزئیات → { message, needsLogin, notFound }
export function accountError(error) {
  switch (error?.kind) {
    case "unauthenticated":
      return { message: "برای دیدن سفارش‌ها وارد حساب کاربری شوید.", needsLogin: true, notFound: false };
    case "not_found":
      return { message: "این سفارش پیدا نشد یا متعلق به حساب شما نیست.", needsLogin: false, notFound: true };
    case "rate_limited":
      return { message: `درخواست‌ها زیاد بود. لطفاً ${waitText(error.retryAfter ?? 60)} دیگر دوباره امتحان کنید.`, needsLogin: false, notFound: false };
    case "network":
    case "timeout":
      return { message: "اتصال به سرور برقرار نشد. اتصال اینترنت را بررسی کنید و دوباره امتحان کنید.", needsLogin: false, notFound: false };
    default:
      return { message: "دریافت سفارش‌ها انجام نشد. کمی بعد دوباره امتحان کنید.", needsLogin: false, notFound: false };
  }
}
