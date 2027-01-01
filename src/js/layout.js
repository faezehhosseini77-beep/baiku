/*
  layout.js — هدر و فوتر مشترک همه‌ی صفحه‌ها
  به‌جای کپی کردن هدر و فوتر در هر فایل HTML، هر صفحه فقط دو تگ خالی دارد:
      <header id="site-header"></header>   و   <footer id="site-footer"></footer>
  و این فایل آن‌ها را پر می‌کند. اگر منو یا فوتر را بخواهید عوض کنید فقط همین‌جا را ویرایش کنید.
*/

import { CATEGORIES } from "./categories.js"; // گزینه‌های منوی «دسته‌بندی محصولات»
import { page, pageName } from "./links.js";
import { ENAMAD_HTML, STORE } from "./store-info.js";

const current = pageName(location.pathname);
const inCategory = ["tires.html", "oils.html", "parts.html", "accessories.html", "others.html", "product.html"].includes(current);

/* ---------- لوگوی BAIKU ----------
   فایل لوگو: src/image/logo.png (نسبت اصلی ۶۴۰×۳۴۵ حفظ می‌شود؛ فقط ارتفاع تعیین می‌شود و عرض خودکار است).
   آدرس را با new URL می‌سازیم تا Vite هنگام build فایل را درست کپی کند. */
const logoUrl = new URL("../image/logo.png", import.meta.url).href;
const logoImg = (cls) => `<img src="${logoUrl}" alt="BAIKU" width="640" height="345" class="${cls} w-auto select-none" />`;

const chevron = `<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>`;

const menuRow = "group flex items-center justify-between gap-x-3 w-full px-4 py-3 text-sm font-bold hover:bg-bk-red hover:text-white transition";
const menuMark = (c) => `<span class="jp-text text-bk-red group-hover:text-white text-base" aria-hidden="true">${c.mark}</span>`;

// یک دسته در منو. دسته‌ای که زیردسته دارد (روغن‌ها) به‌جای لینک یک زیرمنو باز می‌کند:
// در دسکتاپ کنار منو، در موبایل زیر همان گزینه
function menuItem(c) {
  if (!c.children) return `<a href="${c.href}" class="${menuRow} border-b border-bk-line last:border-0"><span>${c.label}</span>${menuMark(c)}</a>`;
  return `
    <div class="relative border-b border-bk-line last:border-0" data-submenu>
      <button type="button" data-submenu-toggle aria-expanded="false" aria-haspopup="true" class="${menuRow} cursor-pointer">
        <span class="flex items-center gap-x-1.5">${c.label} <span class="lg:rotate-90">${chevron}</span></span>${menuMark(c)}
      </button>
      <div data-submenu-panel hidden class="dropdown-panel bg-bk-bg lg:bg-bk-surface border-t border-bk-line lg:absolute lg:-top-px lg:right-full lg:w-52 lg:border lg:border-t-2 lg:border-t-bk-red lg:shadow-xl">
        ${[...c.children, { label: c.allLabel, href: c.href }]
          .map((item) => `<a href="${item.href}" class="block ps-8 pe-4 lg:ps-4 py-3 text-sm font-bold border-b border-bk-line last:border-0 hover:bg-bk-red hover:text-white transition">${item.label}</a>`)
          .join("")}
      </div>
    </div>`;
}

const dropdown = (extra = "") => `
  <div class="relative ${extra}" data-dropdown>
    <button type="button" data-dropdown-toggle aria-expanded="false" aria-haspopup="true"
      class="flex items-center gap-x-1.5 text-sm font-bold transition cursor-pointer hover:underline hover:decoration-bk-red hover:decoration-2 hover:underline-offset-8 ${inCategory ? "underline decoration-bk-red decoration-2 underline-offset-8" : ""}">
      دسته‌بندی محصولات ${chevron}
    </button>
    <div data-dropdown-panel hidden class="dropdown-panel lg:absolute lg:top-full lg:right-0 lg:mt-3 lg:w-64 z-40 bg-bk-surface lg:border lg:border-bk-line lg:border-t-2 lg:border-t-bk-red lg:shadow-xl">
      ${CATEGORIES.map(menuItem).join("")}
    </div>
  </div>`;

const navLink = (href, label, active) =>
  `<a href="${href}" class="text-sm font-bold transition hover:underline hover:decoration-bk-red hover:decoration-2 hover:underline-offset-8 ${active ? "underline decoration-bk-red decoration-2 underline-offset-8" : ""}" ${active ? 'aria-current="page"' : ""}>${label}</a>`;

const iconBtn = "w-10 h-10 flex items-center justify-center hover:bg-bk-red hover:text-white transition cursor-pointer";
const svgAttrs = 'width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"';

const header = `
  <div class="max-w-350 mx-auto px-4 sm:px-6 lg:px-8 h-20 flex items-center justify-between gap-x-4">
    <div class="flex items-center gap-x-2 sm:gap-x-3 shrink-0">
      <button type="button" id="menu-toggle" class="lg:hidden ${iconBtn}" aria-label="باز کردن منو" aria-expanded="false" aria-controls="mobile-menu">
        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
      </button>
      <a href="${page("index.html")}" class="shrink-0" aria-label="BAIKU - صفحه اصلی">${logoImg("h-12 sm:h-14")}</a>
    </div>

    <!-- منوی اصلی (دسکتاپ): فقط چهار بخش -->
    <nav class="hidden lg:flex items-center gap-x-10" aria-label="منوی اصلی">
      ${navLink(page("index.html"), "خانه", current === "index.html")}
      ${dropdown()}
      ${navLink(page("about.html"), "درباره BAIKU", current === "about.html")}
      ${navLink(page("contact.html"), "تماس با ما", current === "contact.html")}
    </nav>

    <div class="flex items-center gap-x-1 sm:gap-x-2">
      <button type="button" id="search-toggle" class="${iconBtn}" aria-label="جستجو" aria-expanded="false" aria-controls="search-bar">
        <svg ${svgAttrs}><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/></svg>
      </button>
      <!-- حساب کاربری: مهمان → پنجره‌ی ورود؛ واردشده → نام، «سفارش‌های من» و خروج (panels.js) -->
      <div class="relative" id="account">
        <button type="button" data-open="login" id="account-toggle" class="${iconBtn}" aria-label="ورود یا ثبت‌نام" aria-haspopup="dialog">
          <svg ${svgAttrs}><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg>
          <span data-account-name class="hidden"></span>
        </button>
        <div id="account-menu" role="menu" aria-label="حساب کاربری" class="hidden absolute top-full left-0 mt-1 z-50 w-56 bg-bk-surface border border-bk-line shadow-2xl text-right">
          <div class="px-4 py-3 border-b border-bk-line">
            <p data-account-fullname class="font-bold text-sm truncate"></p>
            <p data-account-phone dir="ltr" class="text-[11px] text-bk-muted truncate text-right"></p>
          </div>
          <a href="${page("account.html")}" id="account-orders" role="menuitem" class="flex items-center w-full px-4 h-11 text-sm text-right hover:bg-bk-red hover:text-white transition border-b border-bk-line">سفارش‌های من</a>
          <button type="button" id="account-logout" role="menuitem" class="w-full px-4 h-11 text-sm text-right hover:bg-bk-red hover:text-white transition cursor-pointer disabled:opacity-50 disabled:cursor-wait">خروج از حساب</button>
          <p id="account-error" role="alert" class="hidden px-4 pb-3 text-[11px] font-bold text-bk-error"></p>
        </div>
      </div>
      <button type="button" data-open="cart" class="relative ${iconBtn}" aria-label="سبد خرید">
        <svg ${svgAttrs}><circle cx="9" cy="20" r="1.5"/><circle cx="18" cy="20" r="1.5"/><path d="M2 3h3l2.7 11.4a2 2 0 0 0 2 1.6h7.6a2 2 0 0 0 2-1.5L21 7H6"/></svg>
        <span data-cart-count class="hidden absolute top-0 left-0 min-w-4.5 h-4.5 px-1 bg-bk-red text-white text-[10px] font-bold leading-4.5 text-center">0</span>
      </button>
    </div>
  </div>

  <!-- نوار جستجو (search.js) -->
  <div id="search-bar" class="hidden border-t border-bk-line bg-bk-surface">
    <form id="search-form" autocomplete="off" class="relative max-w-350 mx-auto px-4 sm:px-6 lg:px-8 py-3 flex gap-x-2" role="search">
      <input id="search-input" type="search" class="bk-input" placeholder="جستجو بر اساس نام، برند، سایز لاستیک (مثلاً 90/90-17) یا گرید روغن (مثلاً 10W-40)" aria-label="جستجو" aria-controls="search-suggest" aria-expanded="false" />
      <button type="submit" class="btn-primary h-11 px-5 text-sm shrink-0">جستجو</button>
      <div id="search-suggest" class="hidden absolute top-full right-4 left-4 sm:right-6 sm:left-6 lg:right-8 lg:left-8 z-50 max-h-[70vh] overflow-y-auto bg-bk-surface border border-bk-red shadow-[0_12px_40px_rgba(0,0,0,0.6)]" role="listbox"></div>
    </form>
  </div>

  <!-- منوی موبایل: کشویی از لبه‌ی راست (RTL). باز/بسته شدن در common.js -->
  <div id="mobile-overlay" class="lg:hidden fixed inset-0 z-40 bg-bk-ink/45 opacity-0 invisible transition-opacity duration-300"></div>
  <nav id="mobile-menu" aria-hidden="true" aria-label="منوی موبایل"
    class="lg:hidden fixed inset-y-0 right-0 z-50 w-[85%] max-w-80 bg-bk-bg border-l-2 border-bk-red shadow-2xl flex flex-col translate-x-full invisible transition-all duration-300 text-right">
    <div class="h-16 shrink-0 bg-bk-surface border-b border-bk-line flex items-center justify-between px-4">
      <span class="font-bold text-sm">منو</span>
      <button type="button" data-mobile-close class="${iconBtn}" aria-label="بستن منو">✕</button>
    </div>
    <div class="flex-1 overflow-y-auto px-4 py-3 flex flex-col gap-y-1">
      <a href="${page("index.html")}" class="py-3 text-sm font-bold border-b border-bk-line ${current === "index.html" ? "underline decoration-bk-red decoration-2 underline-offset-8" : ""}">خانه</a>
      <div class="py-3 border-b border-bk-line">${dropdown()}</div>
      <a href="${page("about.html")}" class="py-3 text-sm font-bold border-b border-bk-line ${current === "about.html" ? "underline decoration-bk-red decoration-2 underline-offset-8" : ""}">درباره BAIKU</a>
      <a href="${page("contact.html")}" class="py-3 text-sm font-bold ${current === "contact.html" ? "underline decoration-bk-red decoration-2 underline-offset-8" : ""}">تماس با ما</a>
    </div>
  </nav>`;

const link = "hover:underline hover:decoration-bk-red hover:decoration-2 hover:underline-offset-4 transition";
const footer = `
  <div class="max-w-350 mx-auto px-4 sm:px-6 lg:px-8 py-12 lg:py-14">
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-10">
      <div class="lg:col-span-2">
        <div class="mb-4">${logoImg("h-16")}</div>
        <p class="text-sm text-bk-muted leading-7 max-w-md">
          فروشگاه تخصصی لاستیک و روغن موتورسیکلت با تمرکز بر اطلاعات فنی شفاف و انتخاب آگاهانه.
        </p>
        ${ENAMAD_HTML.trim() ? `<div class="mt-5 inline-flex items-center justify-center bg-bk-white border border-bk-line p-2 min-w-28 min-h-28" data-enamad>${ENAMAD_HTML}</div>` : ""}
      </div>

      <div>
        <h3 class="font-fa mb-4">دسته‌بندی‌ها</h3>
        <ul class="space-y-3 text-sm text-bk-muted">
          ${CATEGORIES.map((c) => `<li><a href="${c.href}" class="${link}">${c.label}</a></li>`).join("")}
        </ul>
      </div>

      <div>
        <h3 class="font-fa mb-4">راهنما و قوانین</h3>
        <ul class="space-y-3 text-sm text-bk-muted">
          <li><a href="${page("guide.html#tire-size")}" class="${link}">راهنمای انتخاب لاستیک</a></li>
          <li><a href="${page("guide.html#oil-grade")}" class="${link}">راهنمای انتخاب روغن</a></li>
          <li><a href="${page("about.html")}" class="${link}">درباره‌ی ما</a></li>
          <li><a href="${page("contact.html")}" class="${link}">تماس با ما</a></li>
          <li><a href="${page("terms.html")}" class="${link}">قوانین و مقررات</a></li>
          <li><a href="${page("privacy.html")}" class="${link}">حریم خصوصی</a></li>
        </ul>
      </div>

      <div class="lg:col-span-2">
        <h3 class="font-fa mb-4">تماس با ما</h3>
        <ul class="space-y-3 text-sm text-bk-muted leading-7">
          <li>تلفن: <a href="${STORE.phoneHref}" class="ltr-text ${link}">${STORE.phone}</a></li>
          <li>ساعت پاسخ‌گویی: ${STORE.hours}</li>
          <li>آدرس: ${STORE.address}</li>
        </ul>
      </div>
    </div>

    <ul class="mt-10 pt-6 border-t border-bk-line grid grid-cols-1 sm:grid-cols-3 gap-3 text-xs text-bk-muted">
      <li class="flex items-center gap-x-2"><span class="w-1.5 h-1.5 bg-bk-red" aria-hidden="true"></span>ارسال به سراسر کشور</li>
      <li class="flex items-center gap-x-2"><span class="w-1.5 h-1.5 bg-bk-red" aria-hidden="true"></span>پشتیبانی در انتخاب محصول</li>
      <li class="flex items-center gap-x-2"><span class="w-1.5 h-1.5 bg-bk-red" aria-hidden="true"></span>پرداخت اینترنتی</li>
    </ul>
    <p class="mt-6 text-xs text-bk-muted">© ${STORE.name} · <span class="ltr-text">baikucyclet.com</span></p>
  </div>`;

/* ---------- قرار دادن در صفحه ---------- */
const headerEl = document.getElementById("site-header");
headerEl.className = "sticky top-0 z-30 w-full border-b-2 border-bk-red bg-bk-surface";
headerEl.innerHTML = header;

const footerEl = document.getElementById("site-footer");
footerEl.className = "bg-bk-surface border-t-2 border-bk-red";
footerEl.innerHTML = footer;

/* ---------- منوی بازشونده‌ی دسته‌بندی (با کلیک) ---------- */
const dropdowns = document.querySelectorAll("[data-dropdown]");

// زیرمنوی روغن‌ها: با ماوس باز و بسته می‌شود؛ کلیک یا لمس آن را باز نگه می‌دارد و کلیک دوباره می‌بندد
const submenus = [...document.querySelectorAll("[data-submenu]")].map((el) => {
  const toggle = el.querySelector("[data-submenu-toggle]");
  const panel = el.querySelector("[data-submenu-panel]");
  let pinned = false;
  const show = (open) => {
    panel.hidden = !open;
    toggle.setAttribute("aria-expanded", String(open));
  };
  const pin = (open) => {
    pinned = open;
    show(open);
  };
  toggle.addEventListener("click", () => pin(!pinned));
  el.addEventListener("pointerenter", (e) => e.pointerType === "mouse" && show(true));
  el.addEventListener("pointerleave", (e) => e.pointerType === "mouse" && show(pinned));
  return { close: () => pin(false) };
});

function closeDropdowns(except) {
  submenus.forEach((submenu) => submenu.close());
  dropdowns.forEach((d) => {
    if (d === except) return;
    d.querySelector("[data-dropdown-panel]").hidden = true;
    d.querySelector("[data-dropdown-toggle]").setAttribute("aria-expanded", "false");
  });
}

dropdowns.forEach((d) => {
  const toggle = d.querySelector("[data-dropdown-toggle]");
  const panel = d.querySelector("[data-dropdown-panel]");
  toggle.addEventListener("click", () => {
    closeDropdowns(d);
    panel.hidden = !panel.hidden;
    toggle.setAttribute("aria-expanded", String(!panel.hidden));
  });
});
// کلیک بیرون از منو یا زدن Esc آن را می‌بندد
document.addEventListener("click", (e) => {
  if (!e.target.closest("[data-dropdown]")) closeDropdowns();
});
document.addEventListener("keydown", (e) => {
  if (e.key === "Escape") closeDropdowns();
});
