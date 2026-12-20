/*
  api.js — تنها نقطه‌ی ارتباط فرانت‌اند با API کاتالوگ (/api/v1)

  - آدرس پایه از VITE_API_BASE می‌آید (پیش‌فرض /api/v1). در توسعه پراکسی Vite آن را به لاراول می‌فرستد.
  - هر خطا یک ApiError با kind مشخص است تا UI بتواند پیام درست نشان دهد:
      network | timeout | aborted | not_found | validation | rate_limited | server | http
      و برای مسیرهای حساب کاربری: unauthenticated (۴۰۱) | forbidden (۴۰۳) | csrf (۴۱۹)
      و برای ثبت سفارش: conflict (۴۰۹؛ بدنه‌ی کامل پاسخ در data است)
  - rate_limited (پاسخ ۴۲۹) مقدار retryAfter را به ثانیه دارد (از هدر Retry-After).
  - reason: دلیل ماشینی خطا اگر سرور فرستاده باشد (ورود با کد، مرحله‌ی ۹: name_required، wrong_code، cooldown …).
  - خروجی توابع fetch* از قبل با mappers.js به شکل داده‌ی فعلی فرانت درآمده است.
*/
import { buildProductQuery, toCard, toCategory, toFilterOptions, toProduct, categorySlug } from "./api/mappers.js";

const ENV = import.meta.env ?? {};

export const API_BASE = (ENV.VITE_API_BASE || "/api/v1").replace(/\/+$/, "");

export const DEFAULT_TIMEOUT_MS = 10_000;

// اگر سرور Retry-After نفرستد، این مقدار (ثانیه) استفاده می‌شود
const DEFAULT_RETRY_AFTER = 60;

export class ApiError extends Error {
  constructor(kind, message, { status = null, retryAfter = null, errors = null, data = null, reason = null } = {}) {
    super(message);
    this.name = "ApiError";
    this.kind = kind;
    this.status = status;
    this.retryAfter = retryAfter;
    this.errors = errors;
    this.data = data;
    this.reason = reason;
  }
}

/* ---------- Retry-After: ثانیه یا تاریخ HTTP ---------- */
export function parseRetryAfter(value, now = Date.now()) {
  if (value === null || value === undefined || value === "") return DEFAULT_RETRY_AFTER;
  const text = String(value).trim();
  if (/^\d+$/.test(text)) return Math.max(1, parseInt(text, 10));
  const date = Date.parse(text);
  if (!Number.isNaN(date)) return Math.max(1, Math.ceil((date - now) / 1000));
  return DEFAULT_RETRY_AFTER;
}

/* ---------- آدرس کامل یک مسیر ---------- */
export function apiUrl(path, query = "", base = API_BASE) {
  const q = typeof query === "string" ? query : new URLSearchParams(query).toString();
  return `${base}${path.startsWith("/") ? path : `/${path}`}${q ? `?${q}` : ""}`;
}

/* ---------- تبدیل پاسخ ناموفق به ApiError ---------- */
export function errorFromResponse(status, body, headers) {
  const message = body?.message || `HTTP ${status}`;
  const reason = typeof body?.reason === "string" ? body.reason : null;

  if (status === 401) return new ApiError("unauthenticated", message, { status });
  if (status === 403) return new ApiError("forbidden", message, { status, reason });
  if (status === 404) return new ApiError("not_found", message, { status });
  if (status === 409) return new ApiError("conflict", message, { status, data: body ?? null });
  if (status === 419) return new ApiError("csrf", message, { status });
  if (status === 422) return new ApiError("validation", message, { status, errors: body?.errors ?? {}, reason });
  if (status === 429) {
    return new ApiError("rate_limited", message, { status, reason, retryAfter: parseRetryAfter(headers?.get?.("Retry-After")) });
  }
  if (status >= 500) return new ApiError("server", message, { status, reason });
  return new ApiError("http", message, { status });
}

/*
  یک درخواست با timeout و امکان لغو (signal).
  options: { method, query, body (شیء → JSON), headers, credentials, signal, timeoutMs, fetchImpl, base }
  پاسخ موفق بدون بدنه (مثل ۲۰۴) مقدار null برمی‌گرداند.
*/
export async function apiRequest(
  path,
  { method = "GET", query = "", body, headers = {}, credentials, signal, timeoutMs = DEFAULT_TIMEOUT_MS, fetchImpl = globalThis.fetch, base = API_BASE } = {}
) {
  if (signal?.aborted) throw new ApiError("aborted", "درخواست لغو شد.");

  const controller = new AbortController();
  let timedOut = false;
  const timer = setTimeout(() => {
    timedOut = true;
    controller.abort();
  }, timeoutMs);
  const onAbort = () => controller.abort();

  signal?.addEventListener("abort", onAbort, { once: true });

  const init = { method, headers: { Accept: "application/json", ...headers }, signal: controller.signal };
  if (body !== undefined) {
    init.headers["Content-Type"] = "application/json";
    init.body = JSON.stringify(body);
  }
  if (credentials) init.credentials = credentials;

  let response;
  try {
    response = await fetchImpl(apiUrl(path, query, base), init);
  } catch (error) {
    if (timedOut) throw new ApiError("timeout", "پاسخ سرور طول کشید.");
    if (signal?.aborted) throw new ApiError("aborted", "درخواست لغو شد.");
    throw new ApiError("network", "اتصال به سرور برقرار نشد.");
  } finally {
    clearTimeout(timer);
    signal?.removeEventListener("abort", onAbort);
  }

  let data = null;
  try {
    data = await response.json();
  } catch {
    data = null;
  }

  if (response.ok) return data;
  throw errorFromResponse(response.status, data, response.headers);
}

// درخواست GET کاتالوگ (همان رفتار قبلی: بدون credentials صریح)
export function apiGet(path, options = {}) {
  return apiRequest(path, { ...options, method: "GET" });
}

/* ---------- مسیرهای کاتالوگ ---------- */

// دسته‌های اصلی با زیردسته‌ها
export async function fetchCategories(options) {
  const body = await apiGet("/categories", options);
  return body.data.map(toCategory);
}

// گروه‌های فیلتر یک دسته؛ kindOrSlug مثل "tire" یا "tires"
export async function fetchFilterOptions(kindOrSlug, options) {
  const body = await apiGet(`/categories/${encodeURIComponent(categorySlug(kindOrSlug))}/filters`, options);
  return toFilterOptions(body.data);
}

/*
  فهرست محصولات با همان state صفحه‌ی فهرست (کلیدهای فرانت، مثل tubeType و price-asc).
  خروجی: { items, page, lastPage, perPage, total }
*/
export async function fetchProducts(state, options) {
  const body = await apiGet("/products", { ...options, query: buildProductQuery(state) });
  return {
    items: body.data.map(toCard),
    page: body.meta.current_page,
    lastPage: body.meta.last_page,
    perPage: body.meta.per_page,
    total: body.meta.total,
  };
}

// یک محصول؛ برای slug ناموجود یا مخفی ApiError با kind = not_found
export async function fetchProduct(slug, options) {
  const body = await apiGet(`/products/${encodeURIComponent(slug)}`, options);
  return toProduct(body.data);
}
