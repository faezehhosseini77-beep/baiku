// فقط برای صفحه‌ی جزئیات محصول (/product/<slug>?variant=<id>، یا product.html?id=<slug> در توسعه و Pages)
import "./common.js"; // منو، جستجو، سبد خرید و ورود
import { bikes } from "../data/bikes.js"; // سازگاری تأییدشده هنوز محلی است
import { fetchProduct, fetchProducts } from "./api.js";
import { withDate } from "./api/mappers.js";
import { page } from "./links.js";
import { productCard, attachCardEvents, getSpec } from "./product-card.js";
import { specTableHtml } from "./specs.js";
import { cartLine } from "./cart-store.js";
import { clampQty, galleryImages, pickVariant, showCompareAt, slugFromUrl, stepImage, variantIdFromUrl, withVariant } from "./product-state.js";
import { mountLoader, skeletonLines } from "./ui/states.js";
import { callButton, formatPrice, escapeHtml, stockBadge } from "./utils.js";

const root = document.getElementById("product-root");
const slug = slugFromUrl(location.search, location.pathname);

const PAGE = { tire: page("tires.html"), oil: page("oils.html") };
const CATEGORY_LABEL = { tire: "لاستیک موتورسیکلت", oil: "روغن‌ها" };
/* ---------- «خرید قسطی»: فعلاً غیرفعال؛ وقتی شرایطش مشخص شد، disabled و «به‌زودی» برداشته شود ---------- */
const INSTALLMENT_BUTTON = `
  <button type="button" disabled data-installment class="btn-outline h-12 px-5 text-sm w-full sm:w-auto opacity-60 pointer-events-none">
    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20M6 15h4"/></svg>
    خرید قسطی <span class="text-[11px] font-normal">(به‌زودی)</span>
  </button>`;
const link = "hover:underline hover:decoration-bk-red hover:decoration-2 hover:underline-offset-4 transition";

/* ---------- «پیدا نشد» (slug نامعتبر یا پاسخ ۴۰۴) ---------- */
function notFoundHtml() {
  document.title = "محصول پیدا نشد | بایکو BAIKU";
  return `
    <div class="max-w-350 mx-auto px-4 sm:px-6 lg:px-8 py-20 text-center" data-not-found>
      <h1 class="text-lg font-bold mb-2">این محصول پیدا نشد</h1>
      <p class="text-sm text-bk-muted mb-6">ممکن است آدرس اشتباه باشد یا محصول از فهرست حذف شده باشد.</p>
      <a href="${page("tires.html")}" class="btn-primary h-11 px-6 text-sm inline-flex">لاستیک‌ها</a>
      <a href="${page("oils.html")}" class="btn-outline h-11 px-6 text-sm inline-flex mr-2">روغن‌ها</a>
    </div>`;
}

const pageSkeleton = () => `
  <div class="max-w-350 mx-auto px-4 sm:px-6 lg:px-8 py-8 lg:py-12 grid grid-cols-1 lg:grid-cols-2 gap-8 lg:gap-12">
    <div class="bk-card aspect-square bg-bk-surface motion-safe:animate-pulse" aria-hidden="true"></div>
    <div class="pt-4">${skeletonLines(7)}</div>
  </div>`;

if (!slug) {
  root.innerHTML = notFoundHtml();
} else {
  mountLoader(root, {
    load: (signal) => fetchProduct(slug, { signal }),
    skeleton: pageSkeleton,
    renderError: (state) => (state.error?.kind === "not_found" ? notFoundHtml() : null),
    render: (product) => {
      start(product);
      return undefined; // start خودش صفحه را می‌سازد
    },
  }).start();
}

function start(product) {
  document.title = `خرید ${product.name} | بایکو BAIKU`;
  const variants = product.variants;
  let variant = pickVariant(variants, variantIdFromUrl(location.search));
  let p = withVariant(product, variant);
  let qty = 1;
  let note = "";

  /* ---------- سازگاری: فقط از ردیف‌های تأییدشده‌ی bikes.js ---------- */
  function compatibilityHtml() {
    const matches = bikes.filter((b) => {
      if (b.verified !== true) return false;
      return p.category === "tire" ? b.frontTire === p.size || b.rearTire === p.size : p.viscosity && b.oilViscosity === p.viscosity;
    });
    return matches.length
      ? `<ul class="text-sm space-y-2">${matches
          .map(
            (b) =>
              `<li class="border border-bk-line bg-bk-bg p-3"><b>${escapeHtml(b.brand)} ${escapeHtml(b.model)}</b> <span class="ltr-text text-bk-muted">${escapeHtml(b.years)}</span>
               ${b.source ? `<span class="block text-xs text-bk-muted mt-1">منبع: ${escapeHtml(b.source)}</span>` : ""}</li>`
          )
          .join("")}</ul>
         <p class="text-xs text-bk-muted mt-3">این فهرست فقط از اطلاعات تأییدشده ساخته می‌شود. باز هم پیش از خرید با دفترچه‌ی موتور خود مطابقت دهید.</p>`
      : `<p class="text-sm leading-7 text-bk-muted">سازگاری این محصول با مدل‌های موتورسیکلت هنوز <b class="text-bk-fg">تأیید و ثبت نشده</b> است و ما چیزی را حدسی اعلام نمی‌کنیم.
         پیش از خرید، ${p.category === "tire" ? "سایز" : "گرید و استاندارد"} را با دفترچه‌ی راهنمای موتور خود مطابقت دهید یا با پشتیبانی تماس بگیرید.</p>`;
  }

  /* ---------- انتخاب تنوع (فقط وقتی بیش از یکی هست) ---------- */
  function variantPickerHtml() {
    if (variants.length < 2) return "";
    return `
      <fieldset>
        <legend class="text-sm font-bold mb-2">انتخاب ${p.category === "tire" ? (variants.some((v) => v.productionDate) ? "سایز و تاریخ تولید" : "سایز") : p.category === "oil" && variants.every((v) => v.volume) ? "حجم" : "نوع"}</legend>
        <div class="flex flex-wrap gap-2">
          ${variants
            .map(
              (v) => `
            <label class="cursor-pointer">
              <input type="radio" name="variant" value="${v.variantId}" data-p-variant class="peer sr-only" ${v.variantId === variant?.variantId ? "checked" : ""} />
              <span class="flex flex-col items-center min-w-24 px-3 py-2 border border-bk-line text-sm peer-checked:border-bk-red peer-checked:bg-bk-red/10 peer-focus-visible:outline-2 peer-focus-visible:outline-bk-red ${v.inStock ? "" : "text-bk-muted"}">
                <span class="ltr-text font-bold">${escapeHtml(v.label)}</span>
                ${v.productionDate ? `<span class="text-[11px]">تولید <bdi>${escapeHtml(v.productionDate)}</bdi></span>` : ""}
                ${v.inStock ? `<span class="text-[11px] text-bk-muted">${formatPrice(v.price)} تومان</span>` : stockBadge(false, "text-[11px] px-1.5")}
              </span>
            </label>`
            )
            .join("")}
        </div>
      </fieldset>`;
  }

  /* ---------- قیمت، موجودی، تعداد و افزودن (بدون هیچ عدد موجودی) ---------- */
  function buyBoxHtml() {
    const max = p.maxOrderable ?? 0;
    const canBuy = p.inStock && max > 0;
    const atCap = qty >= max;
    return `
      <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <p class="text-2xl font-bold">${formatPrice(p.price)} <span class="text-sm font-normal text-bk-muted">تومان</span></p>
        ${showCompareAt(p) ? `<s class="text-sm text-bk-muted">${formatPrice(p.compareAtPrice)}</s>` : ""}
        ${stockBadge(canBuy, "text-xs px-2 py-1")}
      </div>

      <div class="flex flex-wrap items-center gap-3">
        <div class="h-12 w-32 border border-bk-line flex items-center justify-between px-3 ${canBuy ? "" : "opacity-40"}">
          <button type="button" data-p-qty="1" class="text-lg cursor-pointer disabled:opacity-30 disabled:cursor-not-allowed" aria-label="افزایش تعداد" ${canBuy && !atCap ? "" : "disabled"}>+</button>
          <span aria-live="polite">${formatPrice(qty)}</span>
          <button type="button" data-p-qty="-1" class="text-lg cursor-pointer disabled:opacity-30 disabled:cursor-not-allowed" aria-label="کاهش تعداد" ${canBuy && qty > 1 ? "" : "disabled"}>−</button>
        </div>
        ${canBuy ? '<button type="button" data-p-add class="btn-primary h-12 px-8 text-sm flex-1 sm:flex-none">افزودن به سبد</button>' : callButton("h-12 px-8 text-sm flex-1 sm:flex-none")}
        ${INSTALLMENT_BUTTON}
      </div>
      <p class="text-xs text-bk-muted min-h-5" aria-live="polite" data-p-note>${escapeHtml(note || (canBuy && atCap && qty > 1 ? "بیشتر از این تعداد قابل سفارش نیست." : ""))}</p>`;
  }

  /* ---------- گالری: عکس‌ها به ترتیب پنل (اولی = اصلی)، یا عکس نمونه ---------- */
  const images = galleryImages(product);
  let imageIndex = 0;

  const imageAlt = (i) => (images.length > 1 ? `${p.name} — عکس ${formatPrice(i + 1)} از ${formatPrice(images.length)}` : p.name);

  function galleryHtml() {
    const main = images[0];
    const sample = !main || main.placeholder || p.demo;
    return `
      <div class="self-start flex flex-col gap-3" data-gallery>
        <div class="bk-card relative bg-bk-bg">
          ${main ? `<img src="${escapeHtml(main.large)}" alt="${escapeHtml(imageAlt(0))}" class="w-full aspect-square object-contain" data-gallery-main />` : ""}
          ${sample ? '<span class="absolute bottom-3 right-3 text-xs text-bk-muted bg-bk-bg/80 px-2 py-1">تصویر و اطلاعات نمونه</span>' : ""}
        </div>
        ${
          images.length > 1
            ? `<div class="flex flex-wrap gap-2" role="group" aria-label="عکس‌های محصول">
                ${images
                  .map(
                    (image, i) => `
                  <button type="button" data-gallery-thumb="${i}" aria-label="${escapeHtml(imageAlt(i))}" ${i === 0 ? 'aria-current="true"' : ""}
                    class="w-16 h-16 sm:w-20 sm:h-20 border bg-bk-bg cursor-pointer focus-visible:outline-2 focus-visible:outline-bk-red ${i === 0 ? "border-bk-red" : "border-bk-line hover:border-bk-muted"}">
                    <img src="${escapeHtml(image.card)}" alt="${escapeHtml(imageAlt(i))}" class="w-full h-full object-contain" loading="lazy" />
                  </button>`
                  )
                  .join("")}
              </div>`
            : ""
        }
      </div>`;
  }

  function showImage(index, { focus = false } = {}) {
    imageIndex = stepImage(index, 0, images.length);
    const main = root.querySelector("[data-gallery-main]");
    if (main) {
      main.src = images[imageIndex].large;
      main.alt = imageAlt(imageIndex);
    }
    root.querySelectorAll("[data-gallery-thumb]").forEach((thumb) => {
      const current = Number(thumb.dataset.galleryThumb) === imageIndex;
      thumb.toggleAttribute("aria-current", current);
      if (current) thumb.setAttribute("aria-current", "true");
      thumb.classList.toggle("border-bk-red", current);
      thumb.classList.toggle("border-bk-line", !current);
      if (current && focus) thumb.focus();
    });
  }

  /* ---------- اسکلت صفحه (یک بار) ---------- */
  root.innerHTML = `
    <section class="border-b border-bk-line bg-bk-surface">
      <nav aria-label="مسیر صفحه" class="max-w-350 mx-auto px-4 sm:px-6 lg:px-8 py-4 text-xs text-bk-muted">
        <a href="${page("index.html")}" class="${link}">خانه</a><span class="mx-2">/</span>
        ${PAGE[p.category] ? `<a href="${PAGE[p.category]}" class="${link}">${CATEGORY_LABEL[p.category]}</a><span class="mx-2">/</span>` : ""}
        <span class="text-bk-fg">${escapeHtml(p.name)}</span>
      </nav>
    </section>

    <section class="max-w-350 mx-auto px-4 sm:px-6 lg:px-8 py-8 lg:py-12 grid grid-cols-1 lg:grid-cols-2 gap-8 lg:gap-12">
      ${galleryHtml()}

      <div class="flex flex-col gap-y-5">
        <div>
          <p class="text-sm text-bk-muted mb-1">${escapeHtml(p.brand ?? "")}</p>
          <h1 class="text-2xl sm:text-3xl font-bold leading-10">${escapeHtml(p.name)}</h1>
          <p class="text-bk-fg font-bold text-xl mt-3"><span class="ltr-text" data-p-spec>${escapeHtml(getSpec(p))}</span></p>
        </div>

        ${p.demo ? '<p class="text-xs leading-6 text-bk-muted border border-bk-line bg-bk-surface p-3">این محصول نمونه است: نام، برند، قیمت و موجودی واقعی نیستند و فقط برای نمایش ظاهر سایت‌اند.</p>' : ""}
        ${p.description ? `<p class="text-sm leading-7">${escapeHtml(p.description)}</p>` : ""}

        ${variantPickerHtml()}
        <div id="buy-box" class="flex flex-col gap-y-4">${buyBoxHtml()}</div>
      </div>
    </section>

    <section class="max-w-350 mx-auto px-4 sm:px-6 lg:px-8 pb-10 grid grid-cols-1 lg:grid-cols-2 gap-6 lg:gap-8">
      <div class="bk-card p-4 sm:p-6">
        <h2 class="font-fa mb-4 flex items-center gap-x-3"><span class="speed-stripes" aria-hidden="true"></span>مشخصات فنی</h2>
        <table class="w-full text-sm"><tbody id="spec-rows">${specTableHtml(p)}</tbody></table>
        <p class="text-[11px] text-bk-muted mt-3">مقدارهای «ثبت نشده» هنوز از منبع معتبر تأیید نشده‌اند و عمداً خالی مانده‌اند.</p>
      </div>

      <div class="bk-card p-4 sm:p-6">
        <h2 class="font-fa mb-4 flex items-center gap-x-3"><span class="speed-stripes" aria-hidden="true"></span>سازگاری با موتورسیکلت</h2>
        <div id="compatibility">${compatibilityHtml()}</div>
        <a href="${page("index.html#finder")}" class="btn-outline h-10 px-4 text-xs mt-4 inline-flex">یابنده‌ی محصول مناسب</a>
      </div>
    </section>

    <section id="related" class="hidden max-w-350 mx-auto px-4 sm:px-6 lg:px-8 pb-16">
      <h2 class="text-xl font-bold mb-6 flex items-center gap-x-3"><span class="speed-stripes" aria-hidden="true"></span>محصولات مرتبط</h2>
      <div id="related-grid" class="grid grid-cols-2 lg:grid-cols-4 gap-3 lg:gap-6"></div>
    </section>`;

  const $ = (id) => document.getElementById(id);

  // فقط بخش خرید دوباره ساخته می‌شود؛ تمرکز صفحه‌کلید روی همان دکمه برمی‌گردد
  function renderBuyBox() {
    const focused = document.activeElement?.closest?.("#buy-box [data-p-qty], #buy-box [data-p-add]");
    const selector = focused ? (focused.dataset.pQty ? `[data-p-qty="${focused.dataset.pQty}"]` : "[data-p-add]") : null;
    $("buy-box").innerHTML = buyBoxHtml();
    if (selector) {
      const el = $("buy-box").querySelector(selector);
      (el && !el.disabled ? el : $("buy-box").querySelector("[data-p-add]:not([disabled])"))?.focus();
    }
  }

  function selectVariant(id) {
    const next = variants.find((v) => v.variantId === id);
    if (!next || next === variant) return;
    variant = next;
    p = withVariant(product, variant);
    qty = clampQty(qty, p.maxOrderable);
    note = "";
    const params = new URLSearchParams(location.search);
    params.set("variant", String(variant.variantId));
    history.replaceState(null, "", `${location.pathname}?${params}`);
    $("spec-rows").innerHTML = specTableHtml(p);
    $("compatibility").innerHTML = compatibilityHtml();
    root.querySelector("[data-p-spec]").textContent = getSpec(p);
    renderBuyBox();
  }

  // گالری: کلیک روی عکس کوچک، و کلیدهای جهت‌دار روی عکس‌های کوچک (راست‌به‌چپ: چپ = بعدی)
  root.addEventListener("click", (e) => {
    const thumb = e.target.closest("[data-gallery-thumb]");
    if (thumb) showImage(Number(thumb.dataset.galleryThumb));
  });
  root.addEventListener("keydown", (e) => {
    if (!e.target.closest?.("[data-gallery-thumb]")) return;
    const step = { ArrowLeft: 1, ArrowRight: -1, Home: -imageIndex, End: images.length - 1 - imageIndex }[e.key];
    if (step === undefined) return;
    e.preventDefault();
    showImage(stepImage(imageIndex, step, images.length), { focus: true });
  });

  // دکمه‌های خود صفحه data-p-... دارند تا با دکمه‌ی کارت‌های مرتبط (data-add) قاطی نشوند
  root.addEventListener("change", (e) => {
    if (e.target.matches("[data-p-variant]")) selectVariant(Number(e.target.value));
  });
  root.addEventListener("click", (e) => {
    const q = e.target.closest("[data-p-qty]");
    if (q) {
      qty = clampQty(qty + Number(q.dataset.pQty), p.maxOrderable);
      note = "";
      return renderBuyBox();
    }
    if (e.target.closest("[data-p-add]") && p.inStock && p.maxOrderable > 0) {
      const { added, capped } = window.Cart.add(cartLine(p, variant, withDate(getSpec(p), p.productionDate)), qty);
      note = capped
        ? added > 0
          ? "فقط بخشی از این تعداد اضافه شد؛ سبد به سقف قابل سفارش این کالا رسیده است."
          : "این کالا در سبد به سقف قابل سفارش رسیده است."
        : "";
      renderBuyBox();
    }
  });

  /* ---------- محصولات مرتبط: پرفروش‌های همین دسته (اگر نیامد، بخش پنهان می‌ماند) ---------- */
  const related = [];
  attachCardEvents($("related-grid"), related);
  if (PAGE[p.category]) {
    fetchProducts({ category: p.category, perPage: 5 })
      .then(({ items }) => {
        related.push(...items.filter((x) => x.id !== p.id).slice(0, 4));
        if (!related.length) return;
        $("related-grid").innerHTML = related.map(productCard).join("");
        $("related").classList.remove("hidden");
      })
      .catch(() => {});
  }
}
