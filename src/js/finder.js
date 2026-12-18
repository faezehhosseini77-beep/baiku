/*
  finder.js — «محصول مناسب موتورت را پیدا کن» (صفحه‌ی اصلی)
  لاستیک‌ها را با پهنا، فاق و رینگ از API پیدا می‌کند (GET /products?category=tires&filter[...]).

  - گزینه‌های منوها ثابت‌اند (finder-state.js)، نتیجه همیشه از کاتالوگ واقعی می‌آید.
  - فیلد خالی یعنی «همه» و فیلدهای انتخاب‌شده با هم (AND) اعمال می‌شوند.
  - با تغییر هر منو درخواست قبلی لغو و نتیجه‌ی تازه گرفته می‌شود.
  توجه: این ابزار «سازگاری با یک مدل موتور» را ادعا نمی‌کند؛ فقط سایز انتخاب‌شده را پیدا می‌کند.
*/
import { fetchProducts } from "./api.js";
import { productCard, attachCardEvents } from "./product-card.js";
import { mountLoader, skeletonCards } from "./ui/states.js";
import { formatPrice, escapeHtml } from "./utils.js";
import { ASPECT_OPTIONS, FINDER_PER_PAGE, RIM_OPTIONS, WIDTH_OPTIONS, finderState, isEmpty, listingHref, summaryText } from "./finder-state.js";

const $ = (id) => document.getElementById(id);
const link = "text-xs hover:underline hover:decoration-bk-red hover:decoration-2 hover:underline-offset-4 underline cursor-pointer";

function fill(select, placeholder, values) {
  select.innerHTML =
    `<option value="">${placeholder}</option>` +
    values.map((v) => `<option value="${escapeHtml(v)}">${escapeHtml(v)}</option>`).join("");
}

export function initFinder() {
  const form = $("finder-form");
  if (!form) return;
  const fields = { width: $("f-width"), aspect: $("f-aspect"), rim: $("f-rim") };
  const result = $("f-result");

  fill(fields.width, "پهنا", WIDTH_OPTIONS);
  fill(fields.aspect, "فاق", ASPECT_OPTIONS);
  fill(fields.rim, "رینگ", RIM_OPTIONS);

  const selection = () => ({ width: fields.width.value, aspect: fields.aspect.value, rim: fields.rim.value });

  // سر نتیجه ثابت می‌ماند؛ فقط شبکه‌ی کارت‌ها بارگذاری/خطا/۴۲۹ را نشان می‌دهد
  result.innerHTML = "";
  const found = [];

  function frame(sel) {
    result.innerHTML = `
      <div class="mt-8">
        <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
          <h3 class="font-fa text-lg flex items-center gap-x-3"><span class="speed-stripes" aria-hidden="true"></span>نتیجه
            <span class="text-sm font-normal">${escapeHtml(summaryText(sel))} <span data-f-count></span></span></h3>
          <button type="button" data-finder-clear class="${link}">پاک کردن انتخاب‌ها</button>
        </div>
        <div data-f-grid class="grid grid-cols-2 lg:grid-cols-4 gap-3 lg:gap-6"></div>
        <a href="${escapeHtml(listingHref(sel))}" data-f-all class="btn-outline h-11 px-6 text-sm mt-6 inline-flex">مشاهده‌ی همه‌ی لاستیک‌ها و فیلترها</a>
      </div>`;
    const grid = result.querySelector("[data-f-grid]");
    attachCardEvents(grid, found);
    return grid;
  }

  let loader = null;
  function show() {
    const sel = selection();
    loader?.abort();
    if (isEmpty(sel)) {
      result.innerHTML = "";
      return;
    }
    const grid = frame(sel);
    loader = mountLoader(grid, {
      load: (signal) => fetchProducts({ ...finderState(sel), category: "tire", perPage: FINDER_PER_PAGE }, { signal }),
      skeleton: () => skeletonCards(4),
      render({ items, total }) {
        found.length = 0;
        found.push(...items);
        result.querySelector("[data-f-count]").textContent = `— ${formatPrice(total)} محصول`;
        const all = result.querySelector("[data-f-all]");
        all.textContent = total > items.length ? `مشاهده‌ی همه‌ی ${formatPrice(total)} نتیجه با فیلترها` : "مشاهده‌ی همه‌ی لاستیک‌ها و فیلترها";
        return items.length
          ? items.map(productCard).join("")
          : '<p class="col-span-full text-sm border border-bk-line p-4">لاستیکی با این سایز یافت نشد.</p>';
      },
    });
    loader.start();
  }

  form.addEventListener("submit", (e) => {
    e.preventDefault();
    if (isEmpty(selection())) {
      loader?.abort();
      result.innerHTML = '<p class="text-sm border border-bk-line p-4 mt-6">حداقل یکی از مقدارها (پهنا، فاق یا رینگ) را انتخاب کنید.</p>';
      return;
    }
    show();
  });

  // با تغییر هر منو نتیجه‌ی تازه (درخواست قبلی لغو می‌شود)
  form.addEventListener("change", show);

  // پاک کردن: منوها به حالت اول و نتیجه حذف می‌شود
  form.addEventListener("reset", () => {
    loader?.abort();
    result.innerHTML = "";
  });
  result.addEventListener("click", (e) => {
    if (e.target.closest("[data-finder-clear]")) form.reset();
  });
}
