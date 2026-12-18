/*
  ui/states.js — نمای مشترک حالت‌های بارگذاری برای هر بخشی که از API می‌خواند

    mountLoader(container, { load, render, skeleton })
      load(signal)  → Promise<data>   (مثلاً signal => fetchProducts(state, { signal }))
      render(data)  → HTML بخش در حالت آماده (یا خودش DOM را به‌روز کند و چیزی برنگرداند)
      skeleton()    → HTML حالت بارگذاری (پیش‌فرض: کارت‌های خالی هم‌شکل کارت محصول)
    خروجی همان loader است: start()، retry()، abort()

  ظاهر با همان کلاس‌های Tailwind و رنگ‌های سایت ساخته شده است.
  پیام‌ها با role="alert" / aria-live خوانده می‌شوند و انیمیشن skeleton با prefers-reduced-motion خاموش می‌شود.
*/
import { createLoader } from "./load-state.js";
import { escapeHtml } from "../utils.js";

const fa = (n) => Number(n).toLocaleString("fa-IR");

/* ---------- skeleton: هم‌اندازه‌ی کارت محصول تا صفحه موقع بارگذاری نپرد ---------- */
const bar = (classes) => `<span class="block bg-bk-line/60 ${classes}"></span>`;

export function skeletonCard() {
  return `
    <div class="bk-card flex flex-col min-w-0 motion-safe:animate-pulse" aria-hidden="true">
      <div class="w-full aspect-square bg-bk-bg"></div>
      <div class="flex flex-col flex-1 p-3 sm:p-4 gap-y-3 border-t-2 border-bk-line">
        ${bar("h-3 w-1/3")}
        ${bar("h-4 w-3/4")}
        ${bar("h-6 w-1/2")}
        ${bar("h-5 w-2/5 mt-auto")}
        <div class="grid grid-cols-2 gap-2">${bar("h-10")}${bar("h-10")}</div>
      </div>
    </div>`;
}

export function skeletonCards(count = 6) {
  return Array.from({ length: count }, skeletonCard).join("") + '<span class="sr-only" role="status">در حال بارگذاری…</span>';
}

// برای جاهایی که کارت نیستند (مثلاً صفحه‌ی محصول یا فهرست فیلترها)
export function skeletonLines(lines = 4) {
  const widths = ["w-full", "w-5/6", "w-2/3", "w-3/4"];
  return `<div class="flex flex-col gap-3 motion-safe:animate-pulse" aria-hidden="true">${Array.from({ length: lines }, (_, i) => bar(`h-4 ${widths[i % widths.length]}`)).join("")}</div><span class="sr-only" role="status">در حال بارگذاری…</span>`;
}

/* ---------- پیام خطا / ۴۲۹ ---------- */

export function countdownText(secondsLeft) {
  return `تلاش دوباره تا ${fa(secondsLeft)} ثانیه‌ی دیگر`;
}

/*
  state: { status: "error" | "waiting", info, secondsLeft? }
  دکمه‌ی data-retry: در حالت error فعال، در حالت waiting هم فعال (کاربر می‌تواند زودتر تلاش کند).
*/
export function errorBox(state) {
  const { info } = state;
  const waiting = state.status === "waiting";
  const showButton = waiting || info.retry === "button";

  return `
    <div class="col-span-full bg-bk-surface border border-bk-line border-s-4 border-s-bk-red p-5 sm:p-6 flex flex-col gap-3 items-start" role="alert" data-state="${escapeHtml(state.status)}" data-kind="${escapeHtml(info.kind)}">
      <p class="font-bold text-base sm:text-lg">${escapeHtml(info.title)}</p>
      <p class="text-sm">${escapeHtml(info.detail)}</p>
      ${waiting ? `<p class="text-sm font-bold" data-countdown aria-live="polite">${countdownText(state.secondsLeft)}</p>` : ""}
      ${showButton ? `<button type="button" data-retry class="btn-outline h-10 px-5 text-sm">تلاش دوباره</button>` : ""}
    </div>`;
}

/* ---------- اتصال به یک ظرف در صفحه ---------- */
// renderError(state): اختیاری؛ برای خطاهایی که نمای خودشان را دارند (مثل «پیدا نشد») رشته برمی‌گرداند،
// وگرنه همان جعبه‌ی خطای مشترک نشان داده می‌شود
export function mountLoader(container, { load, render, skeleton = () => skeletonCards(), renderError = () => null }) {
  let loader;

  container.addEventListener("click", (event) => {
    if (event.target.closest("[data-retry]")) loader.retry();
  });

  loader = createLoader({
    load,
    onState(state) {
      container.setAttribute("aria-busy", state.status === "loading" ? "true" : "false");

      if (state.status === "loading") {
        container.innerHTML = skeleton();
      } else if (state.status === "ready") {
        const html = render(state.data);
        if (typeof html === "string") container.innerHTML = html;
      } else {
        // هر ثانیه‌ی شمارش معکوس فقط همان متن عوض می‌شود تا تمرکز روی دکمه از دست نرود
        const counter = state.status === "waiting" && container.querySelector("[data-countdown]");
        if (counter) counter.textContent = countdownText(state.secondsLeft);
        else container.innerHTML = (state.status === "error" && renderError(state)) || errorBox(state);
      }
    },
  });

  return loader;
}
