/*
  search.js — جستجوی سراسری (نوار جستجوی هدر در همه‌ی صفحه‌ها)، متصل به API کاتالوگ

  کارهایی که انجام می‌دهد:
    1. هنگام تایپ (حداقل ۲ نویسه، ۳۰۰ میلی‌ثانیه بعد از آخرین تایپ) از GET /products?q=...&per_page=6
       پیشنهاد می‌گیرد: محصول‌ها + سایز/گریدهایی که در همان نتیجه‌ها هست
    2. هر درخواست تازه درخواست قبلی را لغو می‌کند (search-state.js)
    3. ارقام فارسی و فرمت‌های مختلف را سرور یکی می‌داند: «۹۰/۹۰-۱۷» = «90/90-17»، «10w40» = «10W-40»
    4. با کلیدهای ↑ ↓ Enter Esc هم کار می‌کند
    5. Enter بدون انتخاب پیشنهاد، به صفحه‌ی دسته‌ای می‌رود که نتیجه‌ی بیشتری دارد
*/
import { fetchProducts } from "./api.js";
import { CATEGORY_LABELS as LABEL } from "./categories.js";
import { productUrl } from "./links.js";
import { formatPrice, escapeHtml } from "./utils.js";
import { getSpec } from "./product-card.js";
import { describeError } from "./ui/load-state.js";
import { PAGE, SUGGEST_PER_PAGE, createSuggester, routeFor, searchable, summarize } from "./search-state.js";


// مثال‌های ثابت وقتی هنوز چیزی تایپ نشده
const EXAMPLES = [
  { value: "90/90-17", category: "tire" },
  { value: "10W-40", category: "oil" },
];

/* ---------- ساخت HTML پیشنهادها ---------- */
const row = (href, inner) =>
  `<a href="${href}" data-sug class="flex items-center gap-x-3 px-3 py-2.5 hover:bg-bk-red/10 focus:bg-bk-red/10 data-[active=true]:bg-bk-red/15 outline-none">${inner}</a>`;

function productRow(p) {
  const href = productUrl(p.id); // صفحه‌ی جزئیات محصول
  return row(
    href,
    `<img src="${escapeHtml(p.image)}" alt="" class="w-11 h-11 object-cover bg-bk-bg shrink-0" />
     <span class="min-w-0 flex-1">
       <span class="block text-sm font-bold truncate">${escapeHtml(p.name)}</span>
       <span class="block text-xs text-bk-muted"><span class="ltr-text text-bk-fg">${escapeHtml(getSpec(p))}</span>${p.brand ? ` · ${escapeHtml(p.brand)}` : ""}</span>
     </span>
     <span class="text-xs text-bk-muted shrink-0">${formatPrice(p.price)} تومان</span>`
  );
}

function techRow(t) {
  return row(
    `${PAGE[t.category]}?q=${encodeURIComponent(t.value)}`,
    `<span class="w-11 h-11 flex items-center justify-center border border-bk-line text-bk-fg text-xs shrink-0">${t.category === "oil" ? "گرید" : "سایز"}</span>
     <span class="flex-1 text-sm"><span class="ltr-text font-bold text-bk-fg">${escapeHtml(t.value)}</span> <span class="text-xs text-bk-muted">در ${LABEL[t.category]}</span></span>`
  );
}

const hint = (text) => `<p class="px-3 py-4 text-sm text-bk-muted">${text}</p>`;

function examplesHtml() {
  return `<p class="px-3 pt-3 text-xs text-bk-muted">حداقل ۲ حرف بنویسید؛ مثلاً این‌ها را امتحان کنید:</p>${EXAMPLES.map(techRow).join("")}`;
}

function resultsHtml(rawQuery, { items, total }) {
  const { products, tech, kinds } = summarize(items, rawQuery);
  if (!products.length) {
    return hint(`محصولی برای «${escapeHtml(rawQuery)}» پیدا نشد. سایز یا گرید را به شکل دیگری بنویسید (مثلاً <span class="ltr-text">90/90-17</span> یا <span class="ltr-text">10W-40</span>).`);
  }

  let html = "";
  if (tech.length) html += `<p class="px-3 pt-3 text-[11px] text-bk-muted">مشخصات فنی</p>${tech.map(techRow).join("")}`;
  html += `<p class="px-3 pt-3 text-[11px] text-bk-muted">محصولات${total > products.length ? ` (${formatPrice(products.length)} از ${formatPrice(total)})` : ""}</p>${products.map(productRow).join("")}`;

  // لینک «همه‌ی نتایج» برای هر دسته‌ای که در نتیجه‌ها هست
  const more = kinds
    .map(
      (c) =>
        `<a href="${PAGE[c]}?q=${encodeURIComponent(rawQuery.trim())}" data-sug class="flex-1 text-center text-xs py-2.5 border border-bk-line hover:border-bk-red data-[active=true]:border-bk-red">همه‌ی نتایج ${LABEL[c]}</a>`
    )
    .join("");
  if (more) html += `<div class="flex gap-x-2 p-3 border-t border-bk-line mt-2">${more}</div>`;
  return html;
}

/* ---------- اتصال به نوار جستجوی هدر ---------- */
export function initSearch() {
  const toggle = document.getElementById("search-toggle");
  const bar = document.getElementById("search-bar");
  const form = document.getElementById("search-form");
  const input = document.getElementById("search-input");
  const box = document.getElementById("search-suggest");
  if (!toggle || !bar || !form || !input || !box) return;

  let active = -1; // شماره‌ی پیشنهاد انتخاب‌شده با کیبورد
  const items = () => [...box.querySelectorAll("[data-sug]")];
  let last = null; // آخرین نتیجه‌ی آماده: { query, html }

  function show(html) {
    box.innerHTML = html;
    active = -1;
  }

  const suggester = createSuggester({
    fetch: (query, signal) => fetchProducts({ query, perPage: SUGGEST_PER_PAGE }, { signal }),
    onState(state) {
      box.setAttribute("aria-busy", state.status === "loading" ? "true" : "false");
      if (state.status === "idle") show(examplesHtml());
      else if (state.status === "loading") {
        // نتیجه‌ی قبلی تا رسیدن پاسخ تازه می‌ماند تا منو پرش نکند
        if (!last) show(hint("در حال جستجو…"));
      } else if (state.status === "ready") {
        last = { query: state.query, html: resultsHtml(input.value, state.data) };
        show(last.html);
      } else {
        last = null;
        const info = describeError(state.error);
        show(hint(state.error?.kind === "rate_limited" ? "تعداد درخواست‌ها زیاد شد؛ چند لحظه بعد دوباره امتحان کنید." : escapeHtml(info.title)));
      }
    },
  });

  // باز کردن منو؛ اگر نتیجه‌ی همین متن را داریم دوباره درخواست نمی‌رود
  function open() {
    box.classList.remove("hidden");
    input.setAttribute("aria-expanded", "true");
    const query = searchable(input.value);
    if (!query) {
      last = null;
      suggester.input(input.value);
    } else if (last?.query === query) {
      show(last.html);
    } else {
      suggester.input(input.value);
    }
  }
  function close() {
    suggester.cancel();
    box.classList.add("hidden");
    input.setAttribute("aria-expanded", "false");
    active = -1;
  }
  function highlight(i) {
    const list = items();
    list.forEach((el, n) => el.setAttribute("data-active", String(n === i)));
    active = i;
    if (list[i]) list[i].scrollIntoView({ block: "nearest" });
  }

  // باز و بسته کردن نوار با آیکن ذره‌بین
  toggle.addEventListener("click", () => {
    const isOpen = bar.classList.toggle("hidden") === false;
    toggle.setAttribute("aria-expanded", String(isOpen));
    if (isOpen) {
      input.focus();
    } else {
      close();
    }
  });

  input.addEventListener("input", open);
  input.addEventListener("focus", open);

  input.addEventListener("keydown", (e) => {
    const list = items();
    if (e.key === "ArrowDown" || e.key === "ArrowUp") {
      e.preventDefault();
      if (box.classList.contains("hidden")) open();
      if (!list.length) return;
      const step = e.key === "ArrowDown" ? 1 : -1;
      highlight((active + step + list.length) % list.length);
    } else if (e.key === "Escape") {
      // در input از نوع search، Esc به‌صورت پیش‌فرض متن را پاک می‌کند و لیست دوباره باز می‌شد
      e.preventDefault();
      close();
    }
  });

  // Enter: اگر پیشنهادی انتخاب شده باشد همان؛ وگرنه صفحه‌ی دسته‌ای با نتیجه‌ی بیشتر (بدون انتظار برای debounce)
  form.addEventListener("submit", async (e) => {
    e.preventDefault();
    const list = items();
    if (active >= 0 && list[active]) {
      location.href = list[active].getAttribute("href");
      return;
    }
    const raw = input.value;
    box.classList.remove("hidden");
    input.setAttribute("aria-expanded", "true");
    const data = await suggester.flush(raw);
    if (!data) return; // متن کوتاه، خطا یا لغو: همان پیام منو نمایش داده می‌شود
    const href = routeFor(data.items, raw);
    if (href) location.href = href; // وگرنه پیام «پیدا نشد» در منو هست
  });

  // کلیک بیرون از نوار: بستن لیست پیشنهاد
  document.addEventListener("click", (e) => {
    if (!form.contains(e.target) && !toggle.contains(e.target)) close();
  });

  // اگر کاربر از صفحه‌ی لیست آمده و ?q= دارد، همان متن در جستجوی هدر هم باشد
  const q = new URLSearchParams(location.search).get("q");
  if (q) input.value = q;
}
