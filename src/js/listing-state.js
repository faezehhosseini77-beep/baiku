/*
  listing-state.js — وضعیت صفحه‌ی فهرست و نگه‌داشتن آن در آدرس صفحه (بدون DOM، با node --test آزموده می‌شود)

  آدرس با کلیدهای فرانت ساخته می‌شود تا خوانا و پایدار بماند، مثلاً:
    tires.html?rim=17&rim=14&tubeType=tube&min=1000000&stock=1&q=90/90&sort=price-asc
  - هر فیلتر می‌تواند چند بار تکرار شود (چند مقدار = «یا»)
  - کلید ناشناخته یا مقدار نامعتبر در آدرس نادیده گرفته می‌شود (لینک قدیمی هیچ‌وقت خطای ۴۲۲ نمی‌سازد)
*/
import { normalizeText } from "./utils.js";
import { SORTS } from "./api/mappers.js";

export const DEFAULT_SORT = "popular";

export const emptyState = () => ({ checks: {}, min: null, max: null, inStockOnly: false, query: "", sort: DEFAULT_SORT });

// عدد قیمت از متن کاربر: ارقام فارسی و جداکننده‌ها را قبول می‌کند
export function parseAmount(text) {
  if (text === null || text === undefined) return null;
  const digits = normalizeText(String(text)).replace(/[^\d]/g, "");
  if (!digits) return null;
  const n = parseInt(digits, 10);
  return Number.isSafeInteger(n) ? n : null;
}

/*
  آدرس → state. groupKeys: کلید فیلترهای همین صفحه (مثلاً ["width", "rim", "tubeType"])
*/
export function stateFromUrl(search, groupKeys) {
  const params = new URLSearchParams(search);
  const state = emptyState();

  for (const key of groupKeys) {
    const values = params.getAll(key).map((v) => v.trim()).filter(Boolean);
    if (values.length) state.checks[key] = new Set(values);
  }

  state.min = parseAmount(params.get("min"));
  state.max = parseAmount(params.get("max"));
  state.inStockOnly = params.get("stock") === "1";
  state.query = (params.get("q") ?? "").trim();
  const sort = params.get("sort");
  state.sort = sort && sort in SORTS ? sort : DEFAULT_SORT;

  return state;
}

// state → آدرس (ترتیب ثابت تا یک وضعیت همیشه یک آدرس داشته باشد)
export function stateToUrl(state) {
  const params = new URLSearchParams();

  for (const key of Object.keys(state.checks).sort()) {
    for (const value of [...state.checks[key]].sort()) params.append(key, value);
  }

  if (state.min !== null) params.set("min", String(state.min));
  if (state.max !== null) params.set("max", String(state.max));
  if (state.inStockOnly) params.set("stock", "1");
  if (state.query) params.set("q", state.query);
  if (state.sort && state.sort !== DEFAULT_SORT) params.set("sort", state.sort);

  return params.toString();
}

/*
  فقط مقدارهایی نگه داشته می‌شوند که در گزینه‌های فیلتر سرور هستند (به‌اضافه‌ی extras صفحه).
  options: [{ key, values: [{ value }] }]
*/
export function keepKnownValues(state, options, extras = {}) {
  const known = new Map(options.map((g) => [g.key, new Set([...g.values.map((v) => String(v.value)), ...(extras[g.key] ?? [])])]));
  const checks = {};

  for (const [key, values] of Object.entries(state.checks)) {
    const allowed = known.get(key);
    if (!allowed) continue;
    const kept = [...values].filter((v) => allowed.has(v));
    if (kept.length) checks[key] = new Set(kept);
  }

  return { ...state, checks };
}

// تعداد فیلترهای فعال (برای نشان روی دکمه‌ی موبایل)؛ جستجو و مرتب‌سازی شمرده نمی‌شوند
export function activeCount(state) {
  return (
    Object.values(state.checks).reduce((n, set) => n + set.size, 0) +
    (state.inStockOnly ? 1 : 0) +
    (state.min !== null ? 1 : 0) +
    (state.max !== null ? 1 : 0)
  );
}

export const sameState = (a, b) => stateToUrl(a) === stateToUrl(b);
