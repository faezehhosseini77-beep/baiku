/*
  search-state.js — منطق جستجوی هدر بدون DOM (با node --test آزموده می‌شود)

  - حداقل ۲ نویسه (بعد از یکسان‌سازی ارقام فارسی و حذف فاصله‌های اضافه)
  - ۳۰۰ میلی‌ثانیه بعد از آخرین تایپ درخواست می‌رود (debounce)
  - هر درخواست تازه، درخواست قبلی را لغو می‌کند و پاسخ دیررسیده نادیده گرفته می‌شود
  - Enter منتظر debounce نمی‌ماند (flush)
*/
import { normalizeText, compactText } from "./utils.js";
import { page } from "./links.js";

export const MIN_CHARS = 2;
export const DEBOUNCE_MS = 300;
export const SUGGEST_PER_PAGE = 6;

export const PAGE = { tire: page("tires.html"), oil: page("oils.html") };

// متن قابل جستجو یا null اگر هنوز کوتاه است
export function searchable(raw) {
  const q = normalizeText(String(raw ?? "")).replace(/\s+/g, " ").trim();
  return q.replace(/\s/g, "").length >= MIN_CHARS ? q : null;
}

/*
  createSuggester({ fetch(query, signal) → Promise, onState(state), delay, timers })
  state: { status: "idle" } | { status: "loading", query } | { status: "ready", query, data } | { status: "error", query, error }
*/
export function createSuggester({ fetch, onState, delay = DEBOUNCE_MS, timers = globalThis }) {
  let timer = null;
  let controller = null;
  let run = 0;

  const stopTimer = () => {
    if (timer !== null) timers.clearTimeout(timer);
    timer = null;
  };

  function cancel() {
    stopTimer();
    controller?.abort();
    controller = null;
    run++;
  }

  async function request(query) {
    stopTimer();
    controller?.abort();
    const mine = ++run;
    controller = new AbortController();
    const { signal } = controller;
    onState({ status: "loading", query });
    try {
      const data = await fetch(query, signal);
      if (mine !== run) return null;
      controller = null;
      onState({ status: "ready", query, data });
      return data;
    } catch (error) {
      if (mine !== run || error?.kind === "aborted" || error?.name === "AbortError") return null;
      controller = null;
      onState({ status: "error", query, error });
      return null;
    }
  }

  return {
    // هر تایپ: کوتاه → idle؛ وگرنه بعد از delay درخواست
    input(raw) {
      const query = searchable(raw);
      if (!query) {
        cancel();
        onState({ status: "idle" });
        return;
      }
      stopTimer();
      timer = timers.setTimeout(() => {
        timer = null;
        request(query);
      }, delay);
    },
    // Enter: همین حالا (نتیجه برای مسیریابی برمی‌گردد)
    flush(raw) {
      const query = searchable(raw);
      if (!query) {
        cancel();
        return Promise.resolve(null);
      }
      return request(query);
    },
    cancel,
  };
}

/*
  خلاصه‌ی نتیجه‌ی API برای منوی پیشنهاد:
    products : کارت‌ها (حداکثر SUGGEST_PER_PAGE)
    tech     : سایز/گرید یکتا از همین نتیجه‌ها که با متن جستجو می‌خوانند (حداکثر ۴)
    kinds    : دسته‌هایی که نتیجه دارند، به ترتیب تعداد (فقط لاستیک و روغن صفحه‌ی لیست دارند)
*/
export function summarize(items, query) {
  const q = compactText(normalizeText(query ?? ""));
  const tech = [];
  const seen = new Set();
  for (const p of items) {
    const value = p.category === "tire" ? p.size : p.category === "oil" ? p.viscosity : null;
    if (!value || seen.has(value)) continue;
    if (q && compactText(normalizeText(value)).includes(q)) {
      seen.add(value);
      tech.push({ value, category: p.category });
    }
  }

  const counts = {};
  for (const p of items) if (PAGE[p.category]) counts[p.category] = (counts[p.category] ?? 0) + 1;
  // ترتیب: بیشتر اول؛ تساوی → دسته‌ی اولین نتیجه
  const firstKind = items.find((p) => PAGE[p.category])?.category;
  const kinds = Object.keys(counts).sort((a, b) => counts[b] - counts[a] || (a === firstKind ? -1 : b === firstKind ? 1 : 0));

  return { products: items.slice(0, SUGGEST_PER_PAGE), tech: tech.slice(0, 4), kinds };
}

// Enter بدون انتخاب پیشنهاد: صفحه‌ی دسته‌ای که نتیجه‌ی بیشتری دارد؛ null یعنی نتیجه‌ای نیست
export function routeFor(items, raw) {
  const { kinds } = summarize(items, raw);
  return kinds.length ? `${PAGE[kinds[0]]}?q=${encodeURIComponent(String(raw).trim())}` : null;
}
