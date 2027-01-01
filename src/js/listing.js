/*
  listing.js — موتور مشترک صفحه‌های فهرست محصول (همه‌ی دسته‌ها)، متصل به API کاتالوگ

  چطور کار می‌کند؟
    1) گروه‌های فیلتر و تعداد هر مقدار از GET /categories/{slug}/filters می‌آید
       (همان مقدارهایی که واقعاً در کاتالوگ هستند). صفحه فقط تعیین می‌کند کدام گروه‌ها
       با چه ترتیبی نمایش داده شوند (tires-page.js / oils-page.js / category-page.js).
    2) فیلتر، جستجو و مرتب‌سازی در سرور انجام می‌شود (GET /products). هر تغییر:
       آدرس صفحه را به‌روز می‌کند → درخواست قبلی را لغو می‌کند → صفحه‌ی اول را می‌گیرد.
    3) «نمایش بیشتر» صفحه‌ی بعد را به انتهای فهرست اضافه می‌کند.
    4) بارگذاری، خطا و ۴۲۹ با همان نمای مشترک ui/states.js نشان داده می‌شوند.

  آدرس صفحه همیشه وضعیت فیلترها را دارد (listing-state.js)، پس رفرش، اشتراک لینک و دکمه‌ی Back کار می‌کنند.
*/
import { formatPrice, escapeHtml } from "./utils.js";
import { productCard, attachCardEvents } from "./product-card.js";
import { fetchFilterOptions, fetchProducts } from "./api.js";
import { mountLoader, skeletonCards, skeletonLines } from "./ui/states.js";
import { activeCount, emptyState, keepKnownValues, parseAmount, sameState, stateFromUrl, stateToUrl } from "./listing-state.js";

const $ = (id) => document.getElementById(id);

export const PER_PAGE = 24;

// تأخیر پیش از درخواست هنگام تایپ (جستجو و قیمت)، تا با هر حرف درخواست نرود
const TYPING_DELAY = 350;

/*
  تنظیمات:
    kind   : "tire" | "oil" | "part" | "accessory" | "other"
    subcategory : slug زیردسته (مثلاً "engine-oils")؛ خالی = همه‌ی کالاهای دسته. در آدرس می‌ماند.
    groups : گروه‌های قابل نمایش به ترتیب صفحه: { key, ltr?, extra?: [مقدار ثابت با تعداد صفر] }
             عنوان گروه و عنوان هر مقدار از سرور می‌آید.
*/
export function initListing({ kind, groups, subcategory = null }) {
  const category = subcategory ?? kind;
  const form = $("filters-form");
  const grid = $("results-grid");
  const searchInput = $("listing-search");
  const sortSelect = $("sort-select");
  const groupKeys = groups.map((g) => g.key);
  const extras = Object.fromEntries(groups.filter((g) => g.extra).map((g) => [g.key, g.extra]));

  let state = stateFromUrl(location.search, groupKeys);
  let options = null; // گروه‌های فیلتر سرور
  const items = []; // کارت‌های نمایش‌داده‌شده (برای دکمه‌ی «خرید»)
  let page = 1;
  let lastPage = 1;

  /* ---------- ظرف «نمایش بیشتر» زیر نتایج ---------- */
  const more = document.createElement("div");
  more.id = "load-more";
  more.className = "flex justify-center mt-6";
  grid.after(more);

  /* ---------- فیلترها ---------- */
  function optionHtml(group, value) {
    const text = escapeHtml(value.label);
    const checked = state.checks[group.key]?.has(value.value) ? "checked" : "";
    return `
      <label class="flex items-center gap-x-2 py-1.5 text-sm cursor-pointer hover:underline hover:decoration-bk-red hover:decoration-2 hover:underline-offset-4 transition">
        <input type="checkbox" data-group="${escapeHtml(group.key)}" value="${escapeHtml(value.value)}" ${checked} class="accent-bk-red w-4 h-4 shrink-0" />
        <span>${group.ltr ? `<span class="ltr-text">${text}</span>` : text}</span>
        <span class="ms-auto text-xs text-bk-muted">${formatPrice(value.count)}</span>
      </label>`;
  }

  function groupHtml(page, server) {
    const values = [...(server?.values ?? [])];
    for (const v of page.extra ?? []) if (!values.some((x) => x.value === v)) values.push({ value: v, label: v, count: 0 });

    const body = values.length
      ? values.map((v) => optionHtml(page, v)).join("")
      : '<p class="text-xs text-bk-muted py-2">هنوز مقداری برای این فیلتر ثبت نشده است.</p>';

    return `
      <details class="filter-group" open>
        <summary>${escapeHtml(server?.label ?? page.key)}</summary>
        <div class="pb-3">${body}</div>
      </details>`;
  }

  const priceAndStock = () => `
    <details class="filter-group" open>
      <summary>بازه‌ی قیمت (تومان)</summary>
      <div class="pb-3 flex items-center gap-x-2">
        <input name="min" type="text" inputmode="numeric" placeholder="از" aria-label="حداقل قیمت" class="bk-input h-10 min-w-0" value="${state.min ?? ""}" />
        <span class="text-bk-muted">-</span>
        <input name="max" type="text" inputmode="numeric" placeholder="تا" aria-label="حداکثر قیمت" class="bk-input h-10 min-w-0" value="${state.max ?? ""}" />
      </div>
    </details>
    <details class="filter-group" open>
      <summary>موجودی</summary>
      <div class="pb-3">
        <label class="flex items-center gap-x-2 py-1.5 text-sm cursor-pointer hover:underline hover:decoration-bk-red hover:decoration-2 hover:underline-offset-4 transition">
          <input name="stock" type="checkbox" ${state.inStockOnly ? "checked" : ""} class="accent-bk-red w-4 h-4 shrink-0" />
          <span>فقط کالاهای موجود</span>
        </label>
      </div>
    </details>`;

  const filters = mountLoader($("filter-groups"), {
    load: (signal) => fetchFilterOptions(category, { signal }),
    skeleton: () => skeletonLines(8),
    render(data) {
      options = data.groups;
      // مقدارهایی از آدرس که در کاتالوگ نیستند کنار گذاشته می‌شوند
      const cleaned = keepKnownValues(state, options, extras);
      if (!sameState(cleaned, state)) {
        state = cleaned;
        writeUrl("replace");
        updateChrome();
        // نتایجی که با مقدارهای کنارگذاشته‌شده درخواست شده بودند دوباره گرفته می‌شوند
        queueMicrotask(() => {
          nextPage.abort();
          results.start();
        });
      }
      const byKey = new Map(options.map((g) => [g.key, g]));
      return groups.map((g) => groupHtml(g, byKey.get(g.key))).join("") + priceAndStock();
    },
  });

  /* ---------- نتایج ---------- */
  function showCount(total) {
    $("results-count").textContent = total === null ? "" : `${formatPrice(total)} محصول`;
    // دسته‌ای که هنوز کالایی ندارد پیام خودش را دارد، نه «فیلترها را کمتر کنید»
    const unfiltered = activeCount(state) === 0 && !state.query;
    $("empty-state").classList.toggle("hidden", total !== 0 || unfiltered);
    $("empty-category").classList.toggle("hidden", total !== 0 || !unfiltered);
    grid.classList.toggle("hidden", total === 0);
  }

  function moreButton() {
    return page < lastPage
      ? `<button type="button" data-more class="btn-outline h-11 px-8 text-sm">نمایش بیشتر</button>`
      : "";
  }

  const results = mountLoader(grid, {
    load: (signal) => fetchProducts({ ...state, category, page: 1, perPage: PER_PAGE }, { signal }),
    skeleton() {
      showCount(null);
      grid.classList.remove("hidden");
      more.innerHTML = "";
      return skeletonCards(6);
    },
    render(result) {
      items.length = 0;
      items.push(...result.items);
      page = result.page;
      lastPage = result.lastPage;
      showCount(result.total);
      more.innerHTML = moreButton();
      return items.map(productCard).join("");
    },
  });

  const nextPage = mountLoader(more, {
    load: (signal) => fetchProducts({ ...state, category, page: page + 1, perPage: PER_PAGE }, { signal }),
    skeleton: () => `<button type="button" disabled class="btn-outline h-11 px-8 text-sm opacity-60" aria-busy="true">در حال بارگذاری…</button>`,
    render(result) {
      items.push(...result.items);
      page = result.page;
      lastPage = result.lastPage;
      grid.insertAdjacentHTML("beforeend", result.items.map(productCard).join(""));
      return moreButton();
    },
  });

  more.addEventListener("click", (e) => {
    if (e.target.closest("[data-more]")) nextPage.start();
  });

  /* ---------- هم‌گام‌سازی کنترل‌ها با state ---------- */
  function readControls() {
    // تا گروه‌های فیلتر نیامده‌اند، فیلترهای آدرس دست‌نخورده می‌مانند
    let checks = state.checks;
    if (options) {
      checks = {};
      form.querySelectorAll("input[data-group]:checked").forEach((input) => {
        (checks[input.dataset.group] ||= new Set()).add(input.value);
      });
    }
    return {
      checks,
      min: form.elements.min ? parseAmount(form.elements.min.value) : state.min,
      max: form.elements.max ? parseAmount(form.elements.max.value) : state.max,
      inStockOnly: form.elements.stock ? form.elements.stock.checked : state.inStockOnly,
      query: searchInput.value.trim(),
      sort: sortSelect.value,
    };
  }

  function writeControls() {
    searchInput.value = state.query;
    sortSelect.value = state.sort;
    form.querySelectorAll("input[data-group]").forEach((input) => {
      input.checked = Boolean(state.checks[input.dataset.group]?.has(input.value));
    });
    if (form.elements.min) form.elements.min.value = state.min ?? "";
    if (form.elements.max) form.elements.max.value = state.max ?? "";
    if (form.elements.stock) form.elements.stock.checked = state.inStockOnly;
  }

  function writeUrl(mode) {
    const query = [subcategory && `category=${subcategory}`, stateToUrl(state)].filter(Boolean).join("&");
    const url = `${location.pathname}${query ? `?${query}` : ""}`;
    if (url === `${location.pathname}${location.search}`) return;
    history[mode === "push" ? "pushState" : "replaceState"](null, "", url);
  }

  function updateChrome() {
    $("search-clear").classList.toggle("hidden", !searchInput.value);
    const active = activeCount(state);
    const badge = $("filters-badge");
    badge.textContent = formatPrice(active);
    badge.classList.toggle("hidden", active === 0);
    $("clear-filters").classList.toggle("hidden", active === 0 && !state.query);
  }

  /*
    هر تغییر: state جدید → آدرس → درخواست تازه (درخواست قبلی و «بیشتر» در جریان لغو می‌شوند).
    mode: "push" برای کلیک‌ها (تا Back به وضعیت قبلی برگردد)، "replace" برای تایپ.
  */
  function apply(next, mode) {
    updateChrome();
    if (sameState(next, state)) return;
    state = next;
    writeUrl(mode);
    updateChrome();
    nextPage.abort();
    results.start();
  }

  let typingTimer = null;
  const applyLater = () => {
    updateChrome();
    clearTimeout(typingTimer);
    typingTimer = setTimeout(() => apply(readControls(), "replace"), TYPING_DELAY);
  };
  const applyNow = () => {
    clearTimeout(typingTimer);
    apply(readControls(), "push");
  };

  /* ---------- رویدادها ---------- */
  form.addEventListener("change", (e) => (e.target.matches("input[data-group], input[name=stock]") ? applyNow() : null));
  form.addEventListener("input", (e) => (e.target.matches("input[name=min], input[name=max]") ? applyLater() : null));
  form.addEventListener("submit", (e) => {
    e.preventDefault();
    applyNow();
  });
  searchInput.addEventListener("input", applyLater);
  searchInput.addEventListener("keydown", (e) => (e.key === "Enter" ? applyNow() : null));
  sortSelect.addEventListener("change", applyNow);

  $("search-clear").addEventListener("click", () => {
    searchInput.value = "";
    searchInput.focus();
    applyNow();
  });

  // پاک کردن همه‌ی فیلترها و جستجو (مرتب‌سازی می‌ماند)
  function clearAll() {
    clearTimeout(typingTimer);
    apply({ ...emptyState(), sort: state.sort }, "push");
    writeControls();
  }
  $("clear-filters").addEventListener("click", clearAll);
  $("empty-clear").addEventListener("click", clearAll);

  // Back / Forward: وضعیت از آدرس خوانده می‌شود
  window.addEventListener("popstate", () => {
    const next = options ? keepKnownValues(stateFromUrl(location.search, groupKeys), options, extras) : stateFromUrl(location.search, groupKeys);
    if (sameState(next, state)) return;
    state = next;
    writeControls();
    updateChrome();
    nextPage.abort();
    results.start();
  });

  // باز و بسته شدن پنل فیلتر در موبایل (در دسکتاپ همیشه باز است)
  const toggle = $("filters-toggle");
  toggle.addEventListener("click", () => {
    const isOpen = $("filters-panel").classList.toggle("hidden") === false;
    toggle.setAttribute("aria-expanded", String(isOpen));
  });

  // دکمه‌ی «خرید» روی کارت‌ها
  attachCardEvents(grid, items);

  /* ---------- شروع: فیلترها و نتایج هم‌زمان ---------- */
  writeControls();
  updateChrome();
  filters.start();
  results.start();
}
