/*
  auth-state.js — منطق بدون DOM فرم‌های ورود و ثبت‌نام (برای node --test)
*/

export const LOGIN_FIELDS = ["email", "password"];
export const REGISTER_FIELDS = ["name", "email", "password", "password_confirmation"];

const faDigits = (n) => Number(n).toLocaleString("fa-IR");

export function waitText(seconds) {
  if (seconds >= 60) return `حدود ${faDigits(Math.ceil(seconds / 60))} دقیقه`;
  return `${faDigits(seconds)} ثانیه`;
}

/*
  یک ApiError → { fields: { email: "…" }, general: "…" | null }
  خطای اعتبارسنجی کنار همان فیلد؛ بقیه بالای دکمه.
*/
export function formErrors(error, fieldNames = REGISTER_FIELDS) {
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

// فرم HTML → فقط فیلدهای مجاز (رمز عبور trim نمی‌شود)
export function readForm(entries, fieldNames) {
  const data = {};
  for (const name of fieldNames) {
    const value = entries.get ? entries.get(name) : entries[name];
    data[name] = value == null ? "" : String(value);
  }
  return data;
}

// نام کوتاه برای هدر
export function shortName(name, max = 14) {
  const text = String(name ?? "").trim();
  if (!text) return "حساب من";
  const chars = [...text];
  return chars.length > max ? `${chars.slice(0, max - 1).join("")}…` : text;
}
