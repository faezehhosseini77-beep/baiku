/*
  auth-state.js — منطق بدون DOM پنجره‌ی ورود (برای node --test)

  ورود با موبایل و کد پیامکی (مرحله‌ی ۹-۶): مرحله‌ی «phone» → مرحله‌ی «code»، و فقط برای
  اولین ورود فیلد نام. سرور مرجع نهایی است؛ این‌جا فقط برای پاسخ فوری و پیام فارسی است.
*/

export const PHONE_FIELDS = ["phone"];
export const CODE_FIELDS = ["code", "name"];
export const CODE_LENGTH = 6;

const FA = "۰۱۲۳۴۵۶۷۸۹";
const AR = "٠١٢٣٤٥٦٧٨٩";

// ارقام فارسی و عربی → لاتین
export function toLatinDigits(value) {
  return String(value ?? "").replace(/[۰-۹٠-٩]/g, (d) => String(FA.includes(d) ? FA.indexOf(d) : AR.indexOf(d)));
}

const faDigits = (n) => Number(n).toLocaleString("fa-IR");
const faText = (text) => String(text).replace(/\d/g, (d) => FA[d]);

/*
  شماره‌ی موبایل ایران به هر شکل رایج → 09xxxxxxxxx یا null
  (همان قواعد IranianMobile در لاراول: ارقام فارسی، فاصله و خط تیره، +98، 0098، 98، 9…)
*/
export function normalizeMobile(input) {
  let text = toLatinDigits(input);
  if (text.length > 32) return null;
  text = text.replace(/[\s\-.() ​-‏‪- ⁦-⁩﻿]/g, "");
  if (text.startsWith("+98")) text = `0${text.slice(3).replace(/^0/, "")}`;
  else if (text.startsWith("0098")) text = `0${text.slice(4).replace(/^0/, "")}`;
  else if (/^98\d{10}$/.test(text)) text = `0${text.slice(2)}`;
  else if (/^9\d{9}$/.test(text)) text = `0${text}`;
  return /^09\d{9}$/.test(text) ? text : null;
}

// ورودی کد → فقط رقم لاتین، حداکثر ۶ رقم (ارقام فارسی و فاصله‌ها پذیرفته می‌شوند)
export function normalizeCode(input) {
  return toLatinDigits(input).replace(/\D/g, "").slice(0, CODE_LENGTH);
}

// 09121234567 → «۰۹۱۲ ۱۲۳ ۴۵۶۷» برای نمایش (جهت ltr در HTML)
export function formatMobile(phone) {
  const digits = toLatinDigits(phone);
  if (!/^09\d{9}$/.test(digits)) return faText(digits);
  return faText(`${digits.slice(0, 4)} ${digits.slice(4, 7)} ${digits.slice(7)}`);
}

// آنچه زیر نام کاربر نشان داده می‌شود: موبایل، و برای حساب‌های قدیمی ایمیل
export function accountLine(user) {
  if (user?.phone) return formatMobile(user.phone);
  return user?.email ?? "";
}

export function waitText(seconds) {
  if (seconds >= 60) return `حدود ${faDigits(Math.ceil(seconds / 60))} دقیقه`;
  return `${faDigits(seconds)} ثانیه`;
}

// ۷۵ → «۱:۱۵»
export function clockText(seconds) {
  const s = Math.max(0, Math.ceil(seconds));
  return faText(`${Math.floor(s / 60)}:${String(s % 60).padStart(2, "0")}`);
}

// برچسب دکمه‌ی ارسال دوباره
export function resendLabel(secondsLeft) {
  return secondsLeft > 0 ? `ارسال دوباره‌ی کد تا ${clockText(secondsLeft)}` : "ارسال دوباره‌ی کد";
}

// ثانیه‌های باقی‌مانده تا یک لحظه (ms)، رو به بالا
export function secondsUntil(deadline, now = Date.now()) {
  return Math.max(0, Math.ceil((deadline - now) / 1000));
}

/*
  یک ApiError → { fields: { phone: "…" }, general: "…" | null }
  خطای اعتبارسنجی کنار همان فیلد؛ بقیه بالای دکمه.
*/
export function formErrors(error, fieldNames = []) {
  const fields = {};
  let general = null;

  switch (error?.kind) {
    case "validation": {
      for (const [field, messages] of Object.entries(error.errors ?? {})) {
        const first = Array.isArray(messages) ? messages[0] : messages;
        if (!first) continue;
        if (fieldNames.includes(field)) fields[field] = first;
        else general ??= first;
      }
      if (!Object.keys(fields).length && !general) general = "اطلاعات واردشده درست نیست.";
      break;
    }
    case "rate_limited":
      general = `تعداد تلاش‌ها زیاد بود. لطفاً ${waitText(error.retryAfter ?? 60)} دیگر دوباره امتحان کنید.`;
      break;
    case "csrf":
      general = "نشست شما منقضی شده است. صفحه را تازه کنید و دوباره امتحان کنید.";
      break;
    case "forbidden":
      general = error.message || "این کار از این صفحه ممکن نیست.";
      break;
    case "network":
      general = "اتصال به سرور برقرار نشد. اتصال اینترنت را بررسی کنید و دوباره امتحان کنید.";
      break;
    case "timeout":
      general = "پاسخ سرور طول کشید. دوباره امتحان کنید.";
      break;
    case "server":
      general = "خطایی در سرور رخ داد. کمی بعد دوباره امتحان کنید.";
      break;
    default:
      general = "انجام نشد. دوباره امتحان کنید.";
  }

  return { fields, general };
}

/*
  خطای «دریافت کد» → { fields, general, cooldown }
  cooldown (ثانیه): کدی همین الان برای این شماره فرستاده شده؛ به مرحله‌ی کد برو و شمارنده را
  از همین عدد شروع کن، به‌جای نشان دادن خطا.
*/
export function sendErrors(error) {
  if (error?.kind === "rate_limited" && error.reason === "cooldown") {
    return { fields: {}, general: null, cooldown: error.retryAfter ?? 60 };
  }
  if (error?.kind === "rate_limited" && error.reason === "global_daily") {
    return { fields: {}, general: "ارسال پیامک موقتاً ممکن نیست؛ کمی بعد دوباره تلاش کنید.", cooldown: 0 };
  }
  if (error?.kind === "server" && error.status === 503) {
    return { fields: {}, general: "ارسال پیامک ممکن نشد؛ چند دقیقه‌ی دیگر دوباره تلاش کنید.", cooldown: 0 };
  }
  return { ...formErrors(error, PHONE_FIELDS), cooldown: 0 };
}

/*
  خطای «تأیید کد» → { fields, general, needName, needNewCode }
  needName: شماره‌ی تازه است؛ فیلد نام را نشان بده (کد معتبر مانده است).
  needNewCode: کد منقضی یا قفل شده؛ خانه‌ی کد پاک و «ارسال دوباره» پیشنهاد شود.
*/
export function verifyErrors(error) {
  const reason = error?.reason ?? null;
  if (error?.kind === "validation" && reason === "name_required") {
    return { fields: {}, general: null, needName: true, needNewCode: false };
  }
  const result = formErrors(error, CODE_FIELDS);
  if (error?.kind === "validation" && (reason === "expired" || reason === "locked")) {
    return { fields: { code: result.fields.code ?? result.general }, general: null, needName: false, needNewCode: true };
  }
  if (error?.kind === "forbidden" && reason === "not_a_customer") {
    return { fields: {}, general: "این شماره برای ورود به فروشگاه قابل استفاده نیست.", needName: false, needNewCode: false };
  }
  return { ...result, needName: false, needNewCode: false };
}

// نام کوتاه برای هدر
export function shortName(name, max = 14) {
  const text = String(name ?? "").trim();
  if (!text) return "حساب من";
  const chars = [...text];
  return chars.length > max ? `${chars.slice(0, max - 1).join("")}…` : text;
}
