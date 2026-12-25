/*
  payment-state.js — منطق بدون DOM پرداخت اینترنتی (مرحله‌ی ۱۰، با node --test آزموده می‌شود)

  - gatewayTarget: پاسخ POST /orders/{number}/pay → جایی که مشتری باید برود (فقط http/https).
  - paymentErrors: خطای شروع پرداخت → پیام فارسی، نیاز به ورود، و این‌که سفارش باید دوباره خوانده شود.
  - resultView: سفارش → آنچه صفحه‌ی نتیجه نشان می‌دهد. ملاک فقط خود سفارش در سرور است، نه آدرس صفحه.
  - remainingText: ثانیه‌ی باقی‌مانده‌ی مهلت → «۱۴:۰۵».
*/
import { waitText } from "./auth-state.js";

export const PAY_LABEL = "پرداخت";
export const RETRY_LABEL = "پرداخت دوباره";
export const PAY_BUSY_LABEL = "در حال انتقال به درگاه…";

const fa = (n, digits = 1) => Number(n).toLocaleString("fa-IR", { minimumIntegerDigits: digits, useGrouping: false });

export function remainingText(seconds) {
  const left = Math.max(0, Math.floor(Number(seconds) || 0));
  return `${fa(Math.floor(left / 60), 2)}:${fa(left % 60, 2)}`;
}

// { url, method, fields } یا خطا؛ آدرسی که http/https نباشد هرگز باز نمی‌شود
export function gatewayTarget(data) {
  let url = null;
  try {
    url = new URL(data?.url);
  } catch {
    // آدرس نامعتبر
  }
  if (!url || !["http:", "https:"].includes(url.protocol)) throw new Error("bad gateway url");
  const fields = Object.entries(data.fields ?? {}).map(([name, value]) => [name, String(value ?? "")]);
  return { url: url.href, method: data.method === "POST" ? "POST" : "GET", fields };
}

// → { message, needsLogin, reload }؛ reload یعنی وضعیت سفارش عوض شده و باید دوباره خوانده شود
export function paymentErrors(error) {
  const result = (message, over = {}) => ({ message, needsLogin: false, reload: false, ...over });
  switch (error?.kind) {
    case "unauthenticated":
      return result("برای پرداخت وارد حساب کاربری شوید.", { needsLogin: true });
    case "conflict":
      return result(error.data?.message ?? "این سفارش دیگر قابل پرداخت نیست.", { reload: true });
    case "not_found":
      return result("این سفارش پیدا نشد یا متعلق به حساب شما نیست.");
    case "rate_limited":
      return result(`درخواست‌ها زیاد بود. لطفاً ${waitText(error.retryAfter ?? 60)} دیگر دوباره امتحان کنید.`);
    case "csrf":
      return result("نشست شما منقضی شده است. صفحه را تازه کنید و دوباره امتحان کنید.");
    case "network":
    case "timeout":
      return result("اتصال به سرور برقرار نشد. اتصال اینترنت را بررسی کنید و دوباره امتحان کنید.");
    default:
      return result("اتصال به درگاه پرداخت برقرار نشد. چند دقیقه بعد دوباره امتحان کنید.");
  }
}

/*
  سفارش (toOrder) → { tone, title, message, refId, payLabel }
  tone: success | warning | error | info؛ payLabel = null یعنی دکمه‌ی پرداخت نیست.
*/
export function resultView(order) {
  const last = order.lastPayment;
  const view = (tone, title, message, over = {}) => ({ tone, title, message, refId: null, payLabel: null, ...over });

  if (order.status === "cancelled") {
    if (order.paidAt) return view("error", "سفارش لغو شده است", "این سفارش پس از پرداخت لغو شده است. برای پیگیری با پشتیبانی تماس بگیرید.");
    return view("error", "سفارش لغو شده است", last?.status === "expired" ? last.message : "این سفارش پرداخت نشد و لغو شده است. می‌توانید دوباره سفارش دهید.");
  }

  if (order.paidAt) {
    const extra = last && last.status !== "succeeded" ? " پرداخت دیگری برای همین سفارش تأیید نشد؛ اگر مبلغ آن از حساب شما کم شده، بانک حداکثر تا ۷۲ ساعت آن را برمی‌گرداند." : "";
    return view("success", "پرداخت موفق بود", `سفارش شما پرداخت و ثبت شد.${extra}`, { refId: last?.refId ?? null });
  }

  if (!order.canPay) return view("error", "مهلت پرداخت تمام شد", "مهلت پرداخت این سفارش تمام شده است و سفارش لغو می‌شود. اگر مبلغی از حساب شما کم شده، بانک حداکثر تا ۷۲ ساعت آن را برمی‌گرداند.");

  switch (last?.status) {
    case "failed":
      return view("error", "پرداخت ناموفق بود", last.message, { payLabel: RETRY_LABEL });
    case "cancelled":
      return view("warning", "پرداخت لغو شد", last.message, { payLabel: RETRY_LABEL });
    case "pending":
      return view("warning", "پرداخت کامل نشد", last.message, { payLabel: RETRY_LABEL });
    default:
      return view("info", "سفارش در انتظار پرداخت است", "سفارش شما ثبت شده و کالاها تا پایان مهلت برای شما نگه داشته می‌شود.", { payLabel: PAY_LABEL });
  }
}
