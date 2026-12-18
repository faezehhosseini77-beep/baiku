/*
  api.js — تنها نقطه‌ی ارتباط فرانت‌اند با API کاتالوگ (/api/v1)

  - آدرس پایه از VITE_API_BASE می‌آید (پیش‌فرض /api/v1). در توسعه پراکسی Vite آن را به لاراول می‌فرستد.
  - هر خطا یک ApiError با kind مشخص است تا UI بتواند پیام درست نشان دهد:
      network | timeout | aborted | not_found | validation | rate_limited | server | http
  - rate_limited (پاسخ ۴۲۹) مقدار retryAfter را به ثانیه دارد (از هدر Retry-After).
  - خروجی توابع fetch* از قبل با mappers.js به شکل داده‌ی فعلی فرانت درآمده است.
*/
import { buildProductQuery, toCard, toCategory, toFilterOptions, toProduct, categorySlug } from "./api/mappers.js";

const ENV = import.meta.env ?? {};

export const API_BASE = (ENV.VITE_API_BASE || "/api/v1").replace(/\/+$/, "");

export const DEFAULT_TIMEOUT_MS = 10_000;

// اگر سرور Retry-After نفرستد، این مقدار (ثانیه) استفاده می‌شود
const DEFAULT_RETRY_AFTER = 60;

export class ApiError extends Error {
  constructor(kind, message, { status = null, retryAfter = null, errors = null } = {}) {
    super(message);
    this.name = "ApiError";
    this.kind = kind;
    this.status = status;
    this.retryAfter = retryAfter;
    this.errors = errors;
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

/*
  درخواست GET با timeout و امکان لغو (signal).
  options: { query, signal, timeoutMs, fetchImpl, base }
*/
export async function apiGet(path, { query = "", signal, timeoutMs = DEFAULT_TIMEOUT_MS, fetchImpl = globalThis.fetch, base = API_BASE } = {}) {
  if (signal?.aborted) throw new ApiError("aborted", "درخواست لغو شد.");

  const controller = new AbortController();
  let timedOut = false;
  const timer = setTimeout(() => {
    timedOut = true;
    controller.abort();
  }, timeoutMs);
  const onAbort = () => controller.abort();

  signal?.addEventListener("abort", onAbort, { once: true });

  let response;
  try {
    response = await fetchImpl(apiUrl(path, query, base), {
      headers: { Accept: "application/json" },
      signal: controller.signal,
    });
  } catch (error) {
    if (timedOut) throw new ApiError("timeout", "پاسخ سرور طول کشید.");
    if (signal?.aborted) throw new ApiError("aborted", "درخواست لغو شد.");
    throw new ApiError("network", "اتصال به سرور برقرار نشد.");
  } finally {
    clearTimeout(timer);
    signal?.removeEventListener("abort", onAbort);
  }

  let body = null;
  try {
    body = await response.json();
  } catch {
    body = null;
  }

  if (response.ok) return body;

  const message = body?.message || `HTTP ${response.status}`;
  const status = response.status;

  if (status === 404) throw new ApiError("not_found", message, { status });
  if (status === 422) throw new ApiError("validation", message, { status, errors: body?.errors ?? {} });
  if (status === 429) {
    throw new ApiError("rate_limited", message, { status, retryAfter: parseRetryAfter(response.headers.get("Retry-After")) });
  }
  if (status >= 500) throw new ApiError("server", message, { status });
  throw new ApiError("http", message, { status });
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
