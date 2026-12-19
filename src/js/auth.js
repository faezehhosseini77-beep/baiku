/*
  auth.js — ورود، ثبت‌نام، خروج و «من کیستم» با کوکی (Sanctum SPA)

  - وضعیت ورود فقط از GET /me می‌آید؛ هیچ چیزی از کاربر در localStorage ذخیره نمی‌شود.
  - پیش از اولین POST صفحه، /sanctum/csrf-cookie گرفته می‌شود (کوکی نشست و XSRF-TOKEN).
  - هر POST مقدار کوکی XSRF-TOKEN را در هدر X-XSRF-TOKEN می‌فرستد (هر بار تازه خوانده می‌شود،
    چون بعد از ورود و خروج عوض می‌شود).
  - اگر سرور ۴۱۹ داد (نشست یا توکن منقضی)، یک بار کوکی تازه می‌گیرد و همان درخواست را تکرار می‌کند.
  - fetchImpl و cookies قابل تزریق‌اند تا در node --test بدون مرورگر آزمایش شوند.
*/
import { API_BASE, ApiError, apiRequest, errorFromResponse } from "./api.js";

export const XSRF_COOKIE = "XSRF-TOKEN";
export const XSRF_HEADER = "X-XSRF-TOKEN";

// /api/v1 → /sanctum/csrf-cookie روی همان میزبان (در توسعه از پراکسی Vite می‌گذرد)
export function csrfCookieUrl(base = API_BASE) {
  return `${base.replace(/\/api\/v\d+$/, "")}/sanctum/csrf-cookie`;
}

// مقدار یک کوکی از رشته‌ی document.cookie (URL-decoded)، یا null
export function readCookie(name, cookieString = "") {
  for (const part of String(cookieString).split(";")) {
    const eq = part.indexOf("=");
    if (eq === -1) continue;
    if (part.slice(0, eq).trim() !== name) continue;
    const raw = part.slice(eq + 1).trim();
    try {
      return decodeURIComponent(raw);
    } catch {
      return raw;
    }
  }
  return null;
}

export function createAuthClient({
  fetchImpl = globalThis.fetch,
  cookies = () => globalThis.document?.cookie ?? "",
  base = API_BASE,
  csrfUrl = csrfCookieUrl(base),
} = {}) {
  let primed = null; // Promise درخواست csrf-cookie (برای این‌که دو POST هم‌زمان دو بار نگیرند)

  async function fetchCsrfCookie() {
    let response;
    try {
      response = await fetchImpl(csrfUrl, { credentials: "include", headers: { Accept: "application/json" } });
    } catch {
      throw new ApiError("network", "اتصال به سرور برقرار نشد.");
    }
    if (!response.ok) throw errorFromResponse(response.status, null, response.headers);
  }

  function prime(force = false) {
    if (!primed || force) {
      primed = fetchCsrfCookie().catch((error) => {
        primed = null; // دفعه‌ی بعد دوباره امتحان شود
        throw error;
      });
    }
    return primed;
  }

  function send(method, path, body, extraHeaders = {}) {
    const token = readCookie(XSRF_COOKIE, cookies());
    return apiRequest(path, {
      method,
      body,
      headers: { ...extraHeaders, ...(token ? { [XSRF_HEADER]: token } : {}) },
      credentials: "include",
      fetchImpl,
      base,
    });
  }

  async function post(path, body = {}, headers = {}) {
    await prime();
    try {
      return await send("POST", path, body, headers);
    } catch (error) {
      if (error.kind !== "csrf") throw error;
      await prime(true); // توکن تازه، فقط یک بار
      return send("POST", path, body, headers);
    }
  }

  // GET با کوکی نشست (مسیرهای کاربر، مثل سفارش‌های من)
  const get = (path, query = "") => apiRequest(path, { query, credentials: "include", fetchImpl, base });

  return {
    post,
    get,
    // کاربر واردشده { id, name, email } یا null برای مهمان
    async me() {
      try {
        const body = await apiRequest("/me", { credentials: "include", fetchImpl, base });
        return body?.data ?? null;
      } catch (error) {
        if (error.kind === "unauthenticated") return null;
        throw error;
      }
    },
    async login({ email, password }) {
      return (await post("/auth/login", { email, password })).data;
    },
    async register({ name, email, password, password_confirmation }) {
      return (await post("/auth/register", { name, email, password, password_confirmation })).data;
    },
    async logout() {
      try {
        await post("/auth/logout");
      } catch (error) {
        if (error.kind !== "unauthenticated") throw error; // نشست قبلاً تمام شده بود: همان نتیجه
      }
    },
  };
}
