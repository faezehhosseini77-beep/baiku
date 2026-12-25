/*
  checkout-page.js — صفحه‌ی تسویه‌حساب و ثبت سفارش (مرحله‌ی ۷)

  - خلاصه‌ی سفارش و همه‌ی مبلغ‌ها فقط از پاسخ POST /cart/quote ساخته می‌شوند (ب-۶-۲)؛
    تا quote نرسیده، دکمه‌ی ثبت غیرفعال است.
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
import { TAX_NOTE, cartView, checkoutErrors, createKeyStore, mobilePrefill, orderBody, validateAddress } from "./checkout-state.js";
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
const submitBtn = document.getElementById("checkout-submit");

const SUBMIT_LABEL = "ثبت سفارش و پرداخت";
const CONFIRM_LABEL = "تأیید مبلغ جدید و پرداخت";
const BUSY_LABEL = "در حال ثبت سفارش…";

let quote = null; // آخرین quote برای همین سبد
let quoteFor = "";
let quoteState = "idle"; // idle | loading | ok | error
let quoteSeq = 0;
let submitting = false;
let syncing = false; // useQuote در حال اعمال quote روی سبد است
let placed = false;
let authUser = window.Auth?.user() ?? null;
let authKnown = false; // پاسخ /me هنوز نرسیده باشد، سرور با ۴۰۱ خبر می‌دهد

const cartKey = (items) => JSON.stringify(quoteItems(items));
const freshQuote = () => (quote && quoteFor === cartKey(window.Cart.items()) ? quote : null);

/* ---------- quote ---------- */
async function loadQuote() {
  const items = window.Cart.items();
  if (!items.length) return render();
  const seq = ++quoteSeq;
  quoteState = "loading";
  render();
  try {
    const result = await shop.quote(items);
    if (seq !== quoteSeq) return;
    useQuote(result);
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
function useQuote(result) {
  quote = result;
  quoteState = "ok";
  syncing = true; // Cart.sync رویداد baiku:cart می‌دهد؛ این رویداد نباید quote دوباره بخواهد
  try {
    window.Cart.sync(result);
  } finally {
    syncing = false;
  }
  quoteFor = cartKey(window.Cart.items());
  render();
}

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

  const current = freshQuote();
  const view = cartView(items, current);

  if (!current && quoteState === "error") {
    summary.innerHTML = `
      <div role="alert" class="text-sm leading-7 py-4">
        <p class="font-bold mb-2">قیمت و موجودی از سرور دریافت نشد.</p>
        <button type="button" data-retry-quote class="btn-outline h-10 px-4 text-xs">تلاش دوباره</button>
      </div>`;
  } else if (!current) {
    summary.innerHTML = `<p class="text-sm text-bk-muted py-6" role="status">در حال دریافت قیمت و موجودی فعلی…</p>`;
  } else {
    const money = (n) => `${formatPrice(n)} تومان`;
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
        <div class="flex justify-between text-bk-muted"><dt>هزینه‌ی ارسال</dt><dd>${money(view.shippingTotal)}</dd></div>
        <div class="flex justify-between font-bold text-base pt-1"><dt>مبلغ قابل پرداخت</dt><dd data-grand-total>${money(view.grandTotal)}</dd></div>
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
  if (!field || !err) return;
  field.setAttribute("aria-invalid", message ? "true" : "false");
  field.classList.toggle("border-bk-red", Boolean(message));
  err.textContent = message || "";
}

function showAlert(message) {
  alertBox.textContent = message || "";
  alertBox.classList.toggle("hidden", !message);
}

// بعد از هر تایپ، خطای همان فیلد پاک شود
form.addEventListener("input", (e) => e.target.name && showError(e.target.name, ""));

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

  // مهمان: پنجره‌ی ورود؛ فرم دست‌نخورده می‌ماند
  if (authKnown && !authUser) {
    loginHint.classList.remove("hidden");
    window.Auth.openLogin();
    return;
  }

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
      useQuote(result.conflict.quote);
      if (result.conflict.reason === "price_changed") submitBtn.dataset.label = CONFIRM_LABEL;
    }
    showAlert(result.needsLogin ? "" : result.general);
    const firstField = Object.keys(result.fields)[0];
    if (firstField) form.elements[firstField]?.focus();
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

alertBox.setAttribute("tabindex", "-1");
render();
loadQuote();
