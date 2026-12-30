/*
  checkout-page.js — صفحه‌ی تسویه‌حساب و ثبت سفارش (مرحله‌ی ۷)

  - خلاصه‌ی سفارش و همه‌ی مبلغ‌ها فقط از پاسخ POST /cart/quote ساخته می‌شوند (ب-۶-۲)؛
    تا quote نرسیده، دکمه‌ی ثبت غیرفعال است.
  - روش ارسال: گزینه‌های مجاز و مبلغشان با استان و شهر از همان quote می‌آیند؛ انتخاب هر روش
    quote تازه می‌گیرد، پس جمع کل همیشه جمع سرور است.
  - ثبت سفارش ورود لازم دارد (D17): مهمان پنجره‌ی ورود را می‌بیند و فرم پاک نمی‌شود.
  - Idempotency-Key تا ثبت موفق در sessionStorage می‌ماند (checkout-state.js).
  - پاسخ ۴۰۹: quote تازه روی سبد و خلاصه اعمال می‌شود و کاربر مبلغ جدید را دوباره تأیید می‌کند.
  - پرداخت فقط اینترنتی است (مرحله‌ی ۱۰): بعد از ثبت سفارش، مشتری خودکار به درگاه می‌رود. اگر
    درگاه جواب نداد، سفارش ثبت‌شده می‌ماند و همان‌جا دکمه‌ی پرداخت و مهلتش هست.
  - مبلغ‌ها بدون مالیات‌اند (D11).
*/
import "./common.js";
import { session } from "./session.js";
import { createShopApi } from "./shop-api.js";
import { quoteItems } from "./cart-store.js";
import { SHIPPING_REQUIRED, TAX_NOTE, cartView, checkoutErrors, createKeyStore, mobilePrefill, orderBody, validateAddress } from "./checkout-state.js";
import { COLLECT_NOTE, PROVINCES, shippingCost, shippingLine, shippingName, shippingQuery } from "./shipping.js";
import { PICKUP_METHOD, STORE } from "./store-info.js";
import { page as pageUrl } from "./links.js";
import { mountPayBox, payBoxHtml } from "./payment.js";
import { formatPrice, escapeHtml } from "./utils.js";

const shop = createShopApi(session);
const keys = createKeyStore(globalThis.sessionStorage);

const form = document.getElementById("checkout-form");
const summary = document.getElementById("summary-body");
const emptyBox = document.getElementById("checkout-empty");
const content = document.getElementById("checkout-content");
const done = document.getElementById("checkout-done");
const noticeEl = document.getElementById("checkout-notice");
const alertBox = document.getElementById("checkout-alert");
const loginHint = document.getElementById("checkout-login-hint");
const shippingBox = document.getElementById("shipping-options");
const pickupBox = document.getElementById("pickup-info");
const cityHint = document.getElementById("city-hint");
const submitBtn = document.getElementById("checkout-submit");

const SUBMIT_LABEL = "ثبت سفارش و پرداخت";
const CONFIRM_LABEL = "تأیید مبلغ جدید و پرداخت";
const BUSY_LABEL = "در حال ثبت سفارش…";

let quote = null; // آخرین quote
let quoteFor = ""; // سبد + نشانی + روش ارسالی که quote برایش است
let quoteCart = ""; // فقط سبد آن quote
let quotePlace = ""; // فقط استان و شهر آن quote
let method = null; // روش ارسال انتخاب‌شده
let quoteState = "idle"; // idle | loading | ok | error
let quoteSeq = 0;
let submitting = false;
let syncing = false; // useQuote در حال اعمال quote روی سبد است
let placed = false;
let authUser = window.Auth?.user() ?? null;
let authKnown = false; // پاسخ /me هنوز نرسیده باشد، سرور با ۴۰۱ خبر می‌دهد

const cartKey = (items) => JSON.stringify(quoteItems(items));
const place = () => ({ province: form.elements.province.value, city: form.elements.city.value });
const askShipping = () => shippingQuery(place(), method);
const placeKey = ({ province = "", city = "" }) => (province ? JSON.stringify([province, city]) : "");
const quoteKey = (items, shipping) => `${cartKey(items)}|${JSON.stringify(shipping)}`;
const freshQuote = () => (quote && quoteFor === quoteKey(window.Cart.items(), askShipping()) ? quote : null);

/* ---------- quote ---------- */
async function loadQuote() {
  const items = window.Cart.items();
  if (!items.length) return render();
  const seq = ++quoteSeq;
  const shipping = askShipping();
  quoteState = "loading";
  render();
  try {
    const result = await shop.quote(items, shipping);
    if (seq !== quoteSeq) return;
    useQuote(result, shipping);
    if (!submitting) {
      submitBtn.dataset.label = "";
      submitBtn.textContent = SUBMIT_LABEL;
    }
  } catch (error) {
    if (seq !== quoteSeq) return;
    quoteState = "error";
    render();
  }
}

// quote روی سبد (و کشوی سبد) اعمال می‌شود؛ تعداد کم‌شده هم در سبد ذخیره می‌شود
// shipping: نشانی و روشی که این quote برایش گرفته شد؛ روشی که آن شهر ندارد کنار گذاشته می‌شود
function useQuote(result, shipping) {
  if (shipping.city && method === (shipping.shipping_method ?? null)) method = result.shipping?.method ?? null;
  quote = result;
  quoteState = "ok";
  syncing = true; // Cart.sync رویداد baiku:cart می‌دهد؛ این رویداد نباید quote دوباره بخواهد
  try {
    window.Cart.sync(result);
  } finally {
    syncing = false;
  }
  quoteCart = cartKey(window.Cart.items());
  quotePlace = placeKey(shipping);
  quoteFor = quoteKey(window.Cart.items(), { ...(shipping.city && { province: shipping.province, city: shipping.city }), ...(result.shipping && { shipping_method: result.shipping.method }) });
  render();
}

/* ---------- روش ارسال ---------- */
let shippingHtml = null; // آخرین HTML گزینه‌ها؛ تا عوض نشده دوباره ساخته نمی‌شود (تمرکز صفحه‌کلید نپرد)

function renderShipping() {
  cityHint.classList.toggle("hidden", form.elements.province.value !== "تهران");
  const asked = askShipping();
  const options = asked.city && quote && quotePlace === placeKey(asked) ? quote.shippingOptions : null;

  const html = !asked.city
    ? '<p class="text-xs text-bk-muted leading-6">برای دیدن روش‌های ارسال، استان و شهر را وارد کنید.</p>'
    : options
      ? `<div class="grid gap-2">${options
          .map(
            (option) => `
          <label class="flex items-center gap-x-3 border border-bk-line p-3 text-sm cursor-pointer has-checked:border-bk-red has-checked:bg-bk-red/10">
            <input type="radio" name="shipping" value="${escapeHtml(option.method)}" class="accent-bk-red shrink-0" />
            <span class="flex-1 font-bold">${escapeHtml(shippingName(option))}</span>
            <span class="shrink-0 text-bk-muted">${escapeHtml(shippingCost(option.cost))}</span>
          </label>`
          )
          .join("")}</div>
        ${options.some((option) => option.collect) ? `<p class="text-[11px] text-bk-muted leading-5 mt-2">${COLLECT_NOTE}</p>` : ""}`
      : `<p class="text-xs text-bk-muted leading-6">${quoteState === "error" ? "روش‌های ارسال از سرور دریافت نشد." : "در حال دریافت روش‌های ارسال…"}</p>`;

  if (html !== shippingHtml) shippingBox.innerHTML = shippingHtml = html;
  for (const radio of shippingBox.querySelectorAll("input")) radio.checked = radio.value === method;
  pickupBox.classList.toggle("hidden", !(options && method === PICKUP_METHOD));
}

// استان یا شهر عوض شد: گزینه‌ها و مبلغ برای شهر تازه دوباره گرفته می‌شود
let placeTimer = null;
function placeChanged(delay) {
  render();
  clearTimeout(placeTimer);
  if (!freshQuote()) placeTimer = setTimeout(loadQuote, delay);
}

shippingBox.addEventListener("change", (e) => {
  if (e.target.name !== "shipping") return;
  method = e.target.value;
  clearTimeout(placeTimer);
  loadQuote();
});

/* ---------- نمایش ---------- */
function render() {
  if (placed) return;
  const items = window.Cart.items();
  const notice = window.Cart.notice();
  noticeEl.textContent = notice;
  noticeEl.classList.toggle("hidden", !notice);

  emptyBox.classList.toggle("hidden", items.length > 0);
  content.classList.toggle("hidden", items.length === 0);
  if (!items.length) return;

  renderShipping();
  const current = freshQuote();
  // تا رسیدن مبلغ شهر یا روش تازه، خلاصه‌ی قبلی کم‌رنگ می‌ماند و ثبت سفارش بسته است
  const shown = current ?? (quoteState !== "error" && quoteCart === cartKey(items) ? quote : null);
  const view = cartView(items, shown);
  summary.classList.toggle("opacity-50", Boolean(shown) && !current);

  if (!shown && quoteState === "error") {
    summary.innerHTML = `
      <div role="alert" class="text-sm leading-7 py-4">
        <p class="font-bold mb-2">قیمت و موجودی از سرور دریافت نشد.</p>
        <button type="button" data-retry-quote class="btn-outline h-10 px-4 text-xs">تلاش دوباره</button>
      </div>`;
  } else if (!shown) {
    summary.innerHTML = `<p class="text-sm text-bk-muted py-6" role="status">در حال دریافت قیمت و موجودی فعلی…</p>`;
  } else {
    const money = (n) => `${formatPrice(n)} تومان`;
    const shipping = shippingLine(view.shipping, view.shippingTotal, "روش ارسال را انتخاب کنید");
    summary.innerHTML = `
      <ul>
        ${view.rows
          .map(
            (row) => `
          <li class="flex gap-x-3 py-3 border-b border-bk-line last:border-0 ${row.buyable ? "" : "opacity-70"}">
            <img src="${escapeHtml(row.image)}" alt="" class="w-14 h-14 object-contain bg-bk-bg border border-bk-line shrink-0" />
            <div class="min-w-0 flex-1">
              <p class="text-sm font-bold">${escapeHtml(row.title)}</p>
              <p class="text-[11px] text-bk-muted"><span class="ltr-text">${escapeHtml(row.spec || "")}</span>${row.buyable ? ` · ${formatPrice(row.quantity)} عدد` : ""}</p>
              ${row.note ? `<p class="text-[11px] font-bold mt-1 ${row.buyable ? "" : "text-bk-red"}">${escapeHtml(row.note)}</p>` : ""}
            </div>
            <p class="text-sm font-bold shrink-0">${row.buyable ? formatPrice(row.lineTotal) : "—"}</p>
          </li>`
          )
          .join("")}
      </ul>
      <dl class="text-sm space-y-1.5 pt-4 mt-2 border-t border-bk-line">
        <div class="flex justify-between text-bk-muted"><dt>جمع کالاها</dt><dd>${money(view.subtotal)}</dd></div>
        <div class="flex justify-between gap-x-3 text-bk-muted"><dt>${escapeHtml(shipping.label)}</dt><dd class="text-left shrink-0">${escapeHtml(shipping.value)}</dd></div>
        <div class="flex justify-between font-bold text-base pt-1"><dt>${view.shippingTotal === null ? "جمع بدون هزینه‌ی ارسال" : "مبلغ قابل پرداخت"}</dt><dd data-grand-total>${money(view.grandTotal)}</dd></div>
      </dl>
      <p class="text-[11px] text-bk-muted mt-2">${TAX_NOTE}</p>
      ${view.orderable ? "" : '<p class="text-xs font-bold mt-3">هیچ کالای قابل خریدی در سبد نیست.</p>'}`;
  }

  submitBtn.disabled = submitting || !current || !view.orderable;
}

summary.addEventListener("click", (e) => {
  if (e.target.closest("[data-retry-quote]")) loadQuote();
});

// سبد در کشو عوض شد: اگر quote فعلی مال این سبد نیست، دوباره گرفته می‌شود
let changeTimer = null;
document.addEventListener("baiku:cart", () => {
  if (placed || syncing) return;
  if (freshQuote()) return render();
  render();
  clearTimeout(changeTimer);
  changeTimer = setTimeout(loadQuote, 300);
});
document.getElementById("edit-cart").addEventListener("click", () => window.Cart.open());

// موبایل گیرنده از حساب، تا وقتی کاربر خودش در آن خانه ننوشته است
const mobileField = form.elements.mobile;
let mobileEdited = false;
mobileField.addEventListener("input", () => (mobileEdited = true));
function prefillMobile() {
  const phone = mobilePrefill(mobileField.value, authUser, mobileEdited);
  if (phone) mobileField.value = phone;
}
prefillMobile();

document.addEventListener("baiku:auth", (e) => {
  authKnown = true;
  authUser = e.detail?.user ?? null;
  prefillMobile();
  if (authUser && !loginHint.classList.contains("hidden")) {
    loginHint.classList.add("hidden");
    showAlert("وارد شدید. حالا می‌توانید «ثبت سفارش و پرداخت» را بزنید.");
  }
});

/* ---------- فرم ---------- */
const values = () => Object.fromEntries(new FormData(form).entries());

function showError(name, message) {
  const field = form.elements[name];
  const err = form.querySelector(`[data-error="${name}"]`);
  if (!err) return;
  err.textContent = message || "";
  if (!(field instanceof Element)) return; // دکمه‌های روش ارسال یک گروه‌اند
  field.setAttribute("aria-invalid", message ? "true" : "false");
  field.classList.toggle("border-bk-error", Boolean(message));
}

function showAlert(message) {
  alertBox.textContent = message || "";
  alertBox.classList.toggle("hidden", !message);
}

// بعد از هر تایپ، خطای همان فیلد پاک شود
form.addEventListener("input", (e) => {
  const { name } = e.target;
  if (name) showError(name, "");
  if (name === "province") placeChanged(0);
  if (name === "city") placeChanged(400);
});

function setBusy(busy) {
  submitting = busy;
  submitBtn.setAttribute("aria-busy", String(busy));
  if (busy) submitBtn.textContent = BUSY_LABEL;
  render();
}

form.addEventListener("submit", async (e) => {
  e.preventDefault();
  if (submitting) return;
  showAlert("");

  const data = values();
  const errors = validateAddress(data);
  for (const name of ["fullName", "mobile", "province", "city", "postal", "address", "note"]) showError(name, errors[name]);
  const firstBad = Object.keys(errors)[0];
  if (firstBad) return form.elements[firstBad].focus();

  const current = freshQuote();
  if (!current || !current.orderable) return;
  if (!current.shipping) {
    showError("shipping", SHIPPING_REQUIRED);
    return shippingBox.querySelector("input")?.focus();
  }

  // مهمان: پنجره‌ی ورود؛ فرم دست‌نخورده می‌ماند
  if (authKnown && !authUser) {
    loginHint.classList.remove("hidden");
    window.Auth.openLogin();
    return;
  }

  const shipping = askShipping();
  const body = orderBody(current, data);
  const key = keys.keyFor(body);

  setBusy(true);
  try {
    const order = await shop.placeOrder(body, key);
    keys.clear();
    showPlaced(order);
  } catch (error) {
    const result = checkoutErrors(error);
    for (const [name, message] of Object.entries(result.fields)) showError(name, message);
    if (result.needsLogin) {
      authKnown = true;
      authUser = null;
      loginHint.classList.remove("hidden");
      window.Auth.openLogin();
    }
    if (result.conflict?.quote) {
      useQuote(result.conflict.quote, shipping);
      if (result.conflict.reason === "price_changed") submitBtn.dataset.label = CONFIRM_LABEL;
    }
    showAlert(result.needsLogin ? "" : result.general);
    const firstField = Object.keys(result.fields)[0];
    if (firstField === "shipping") shippingBox.querySelector("input")?.focus();
    else if (firstField) form.elements[firstField]?.focus();
    else if (!result.needsLogin) alertBox.focus?.();
  } finally {
    setBusy(false);
    if (!placed) submitBtn.textContent = submitBtn.dataset.label || SUBMIT_LABEL;
  }
});

// سفارش ثبت شد: مستقیم به درگاه. این جعبه وقتی دیده می‌شود که درگاه جواب ندهد یا مشتری برگردد
function showPlaced(order) {
  placed = true;
  document.getElementById("order-code").textContent = order.number;
  document.getElementById("order-total").textContent = formatPrice(order.grandTotal);
  window.Cart.clear();
  content.classList.add("hidden");
  emptyBox.classList.add("hidden");
  noticeEl.classList.add("hidden");
  document.getElementById("order-link").href = pageUrl(`account.html?order=${encodeURIComponent(order.number)}`);
  done.classList.remove("hidden");
  done.focus();
  window.scrollTo({ top: 0, behavior: "smooth" });

  const resultUrl = pageUrl(`payment-result.html?order=${encodeURIComponent(order.number)}`);
  // سبد دیگر خالی است: بازگشت از بانک یا تازه‌کردن صفحه باید به همین سفارش برسد، نه به «سبد خالی»
  history.replaceState(null, "", resultUrl);
  if (!order.canPay) return location.reload(); // همان کلید، سفارشی که قبلاً پرداخت یا لغو شده
  const payRoot = document.getElementById("order-pay");
  payRoot.innerHTML = payBoxHtml();
  mountPayBox(payRoot, { shop, order, onChange: () => location.reload() }).pay();
}

form.elements.province.insertAdjacentHTML("beforeend", PROVINCES.map((name) => `<option>${name}</option>`).join(""));
alertBox.setAttribute("tabindex", "-1");
document.getElementById("pickup-address").textContent = STORE.address;
document.getElementById("pickup-hours").textContent = STORE.hours;
const pickupPhone = document.getElementById("pickup-phone");
pickupPhone.textContent = STORE.phone;
pickupPhone.href = STORE.phoneHref;
render();
loadQuote();
