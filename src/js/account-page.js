/*
  account-page.js — صفحه‌ی حساب کاربری (مرحله‌ی ۷)

  - مهمان: دعوت به ورود (پنجره‌ی ورود panels.js). بعد از ورود، سفارش‌ها بی‌تازه‌سازی صفحه می‌آیند.
  - کاربر: مشخصات فقط‌خواندنی (GET /me)، فهرست سفارش‌ها (GET /orders، ۱۰ تایی)
    و جزئیات هر سفارش (GET /orders/{number}) از snapshot خود سفارش.
  - جزئیات آدرس خودش را دارد (?order=BK-…) تا دکمه‌ی بازگشت مرورگر و لینک مستقیم کار کنند.
*/
import { COLLECT_NOTE, shippingLine, shippingName } from "./shipping.js";
import "./common.js";
import { session } from "./session.js";
import { page as pageUrl } from "./links.js";
import { createShopApi } from "./shop-api.js";
import { accountError, formatOrderDate, orderDetailView, orderFromSearch, statusTone } from "./account-state.js";
import { escapeHtml, formatPrice } from "./utils.js";
import { formatMobile } from "./auth-state.js";
import { mountPayBox, payBoxHtml } from "./payment.js";

const shop = createShopApi(session);

const loadingEl = document.getElementById("account-loading");
const guestEl = document.getElementById("account-guest");
const contentEl = document.getElementById("account-content");
const ordersView = document.getElementById("orders-view");
const ordersTitle = document.getElementById("orders-title");
const ordersStatus = document.getElementById("orders-status");
const ordersList = document.getElementById("orders-list");
const ordersEmpty = document.getElementById("orders-empty");
const moreBtn = document.getElementById("orders-more");
const orderView = document.getElementById("order-view");
const orderBody = document.getElementById("order-body");

const money = (n) => `${formatPrice(n ?? 0)} تومان`;
const badge = (order) => `<span class="inline-block border px-2 py-0.5 text-[11px] font-bold ${statusTone(order.status)}">${escapeHtml(order.statusLabel ?? "")}</span>`;
const orderHref = (number) => pageUrl(`account.html?order=${encodeURIComponent(number)}`);

let user = null;
let orders = []; // سفارش‌های بارگذاری‌شده
let page = 0;
let lastPage = 1;
let listLoaded = false;
let payBox = null; // شمارنده‌ی مهلت پرداخت سفارش باز
let seq = 0; // هر بار ورود/خروج، پاسخ‌های قبلی کهنه می‌شوند

/* ---------- ورود و خروج ---------- */
function showFor(nextUser) {
  user = nextUser;
  payBox?.stop();
  payBox = null;
  seq += 1;
  orders = [];
  page = 0;
  lastPage = 1;
  listLoaded = false;
  ordersList.innerHTML = "";
  orderBody.innerHTML = "";

  // بعد از خروج هیچ داده‌ای از کاربر قبلی در صفحه نمی‌ماند (حتی پنهان)
  document.getElementById("profile-name").textContent = user?.name ?? "";
  document.getElementById("profile-phone").textContent = user?.phone ? formatMobile(user.phone) : "—";
  document.getElementById("profile-email").textContent = user?.email ?? "";
  document.getElementById("profile-email-row").classList.toggle("hidden", !user?.email);
  ordersStatus.textContent = "";
  ordersEmpty.classList.add("hidden");
  moreBtn.hidden = true;

  loadingEl.classList.add("hidden");
  guestEl.classList.toggle("hidden", Boolean(user));
  contentEl.classList.toggle("hidden", !user);
  if (user) route();
}

document.addEventListener("baiku:auth", (e) => {
  const next = e.detail?.user ?? null;
  const known = loadingEl.classList.contains("hidden");
  if (known && (next?.id ?? null) === (user?.id ?? null)) return; // همان کاربر؛ چیزی عوض نشد
  showFor(next);
});

document.getElementById("account-login").addEventListener("click", () => window.Auth.openLogin());

/* ---------- مسیر: فهرست یا جزئیات ---------- */
function route() {
  if (!user) return;
  if (!orderFromSearch(location.search)) document.title = "حساب کاربری | BAIKU | バイク";
  const number = orderFromSearch(location.search);
  payBox?.stop();
  payBox = null;
  ordersView.classList.toggle("hidden", Boolean(number));
  orderView.classList.toggle("hidden", !number);
  if (number) loadOrder(number);
  else if (!listLoaded) loadMore();
}

window.addEventListener("popstate", route);

function go(href) {
  history.pushState(null, "", href);
  route();
  window.scrollTo({ top: 0 });
}

// لینک‌های داخل صفحه بی‌بارگذاری دوباره (با Ctrl/Cmd همچنان در زبانه‌ی تازه باز می‌شوند)
document.addEventListener("click", (e) => {
  const link = e.target.closest("a[data-order-link], #order-back");
  if (!link || e.metaKey || e.ctrlKey || e.shiftKey || e.button !== 0) return;
  e.preventDefault();
  go(link.getAttribute("href"));
  if (link.id === "order-back") ordersTitle.focus();
});

/* ---------- فهرست سفارش‌ها ---------- */
function renderList() {
  ordersList.innerHTML = orders
    .map(
      (order) => `
      <li class="bk-card p-4 sm:p-5">
        <a href="${orderHref(order.number)}" data-order-link class="flex flex-wrap items-center justify-between gap-3 group">
          <div class="min-w-0">
            <p class="font-bold ltr-text text-base group-hover:text-bk-red transition">${escapeHtml(order.number)}</p>
            <p class="text-xs text-bk-muted mt-1">${escapeHtml(formatOrderDate(order.placedAt))} · ${formatPrice(order.itemsCount ?? 0)} قلم</p>
          </div>
          <div class="flex items-center gap-x-4">
            ${badge(order)}
            <span class="font-bold text-sm">${money(order.grandTotal)}</span>
            <span class="text-xs text-bk-muted group-hover:text-bk-fg">${order.canPay ? "پرداخت ←" : "جزئیات ←"}</span>
          </div>
        </a>
      </li>`
    )
    .join("");
  ordersEmpty.classList.toggle("hidden", !listLoaded || orders.length > 0);
  // ویژگی hidden، نه کلاس: ‎.btn-outline‎ خارج از ‎@layer‎ است و display آن بر کلاس hidden غلبه می‌کند
  moreBtn.hidden = !listLoaded || page >= lastPage;
}

async function loadMore() {
  const mine = seq;
  moreBtn.disabled = true;
  ordersStatus.textContent = page === 0 ? "در حال دریافت سفارش‌ها…" : "";
  try {
    const result = await shop.orders(page + 1);
    if (mine !== seq) return;
    orders = [...orders, ...result.items];
    page = result.page;
    lastPage = result.lastPage;
    listLoaded = true;
    ordersStatus.textContent = "";
    renderList();
  } catch (error) {
    if (mine !== seq) return;
    showError(ordersStatus, error, loadMore);
  } finally {
    moreBtn.disabled = false;
  }
}

moreBtn.addEventListener("click", loadMore);

function showError(box, error, retry) {
  const result = accountError(error);
  if (result.needsLogin) return showFor(null); // نشست تمام شده
  box.innerHTML = `
    <div role="alert" class="bk-card p-5 text-sm leading-7">
      <p class="font-bold mb-3">${escapeHtml(result.message)}</p>
      ${result.notFound ? "" : '<button type="button" data-retry class="btn-outline h-10 px-4 text-xs">تلاش دوباره</button>'}
    </div>`;
  box.querySelector("[data-retry]")?.addEventListener("click", () => {
    box.innerHTML = "";
    retry();
  });
}

/* ---------- جزئیات سفارش ---------- */
async function loadOrder(number) {
  const mine = seq;
  orderBody.innerHTML = '<p class="text-sm text-bk-muted py-6" role="status">در حال دریافت جزئیات سفارش…</p>';
  try {
    const order = await shop.order(number);
    if (mine !== seq || orderFromSearch(location.search) !== number) return;
    renderOrder(orderDetailView(order), order);
  } catch (error) {
    if (mine !== seq) return;
    showError(orderBody, error, () => loadOrder(number));
  }
}

function renderOrder(view, order) {
  document.title = `سفارش ${view.number} | BAIKU | バイク`;
  const shipping = shippingLine(view.shipping, view.shippingTotal);
  orderBody.innerHTML = `
    <div class="bk-card p-5 sm:p-6">
      <div class="flex flex-wrap items-start justify-between gap-3 pb-4 border-b border-bk-line">
        <div>
          <h2 id="order-title" class="font-bold text-lg">سفارش <span class="ltr-text">${escapeHtml(view.number)}</span></h2>
          <p class="text-xs text-bk-muted mt-1">ثبت‌شده در ${escapeHtml(view.placedAt)}</p>
        </div>
        ${badge(order)}
      </div>

      ${view.canPay ? `<div id="order-pay" class="border border-bk-red p-4 mt-5"><p class="font-bold mb-1">این سفارش هنوز پرداخت نشده است</p>${payBoxHtml()}</div>` : ""}

      <h3 class="font-bold text-sm mt-5 mb-2">کالاها</h3>
      <ul>
        ${view.rows
          .map(
            (row) => `
          <li class="py-3 border-b border-bk-line last:border-0 flex flex-wrap justify-between gap-3">
            <div class="min-w-0">
              <p class="text-sm font-bold">${escapeHtml(row.name)}</p>
              ${row.specs.length ? `<p class="text-[11px] text-bk-muted mt-1">${row.specs.map((s) => `<span class="ltr-text">${escapeHtml(s)}</span>`).join(" · ")}</p>` : ""}
              <p class="text-[11px] text-bk-muted mt-1">کد کالا: <span class="ltr-text">${escapeHtml(row.sku)}</span></p>
            </div>
            <div class="text-left text-sm shrink-0">
              <p class="text-bk-muted text-xs">${formatPrice(row.quantity)} × ${money(row.unitPrice)}</p>
              <p class="font-bold mt-1">${money(row.lineTotal)}</p>
            </div>
          </li>`
          )
          .join("")}
      </ul>

      <dl class="text-sm space-y-1.5 pt-4 mt-2 border-t border-bk-line max-w-sm mr-auto">
        <div class="flex justify-between text-bk-muted"><dt>جمع کالاها</dt><dd>${money(view.subtotal)}</dd></div>
        <div class="flex justify-between gap-x-3 text-bk-muted"><dt>${escapeHtml(shipping.label)}</dt><dd class="text-left shrink-0">${escapeHtml(shipping.value)}</dd></div>
        ${view.discountTotal ? `<div class="flex justify-between text-bk-muted"><dt>تخفیف</dt><dd>${money(view.discountTotal)}</dd></div>` : ""}
        <div class="flex justify-between font-bold text-base pt-1"><dt>مبلغ کل</dt><dd data-order-total>${money(view.grandTotal)}</dd></div>
        <p class="text-[11px] text-bk-muted">مبلغ‌ها بدون مالیات است.</p>
      </dl>

      <div class="grid sm:grid-cols-2 gap-4 mt-6">
        <div class="border border-bk-line p-4 text-sm leading-7">
          <h3 class="font-bold mb-2">گیرنده و نشانی</h3>
          <p>${escapeHtml(view.recipient.name)} · <span class="ltr-text">${escapeHtml(view.recipient.phone)}</span></p>
          <p>${escapeHtml(view.recipient.place)}</p>
          <p>${escapeHtml(view.recipient.address)}</p>
          <p class="text-bk-muted">کد پستی: <span class="ltr-text">${escapeHtml(view.recipient.postalCode)}</span></p>
          ${view.shipping ? `<p>روش ارسال: <b>${escapeHtml(shippingName(view.shipping))}</b></p>` : ""}
          ${view.shipping?.collect ? `<p class="text-[11px] text-bk-muted">${COLLECT_NOTE}</p>` : ""}
        </div>
        <div class="border border-bk-line p-4 text-sm leading-7">
          <h3 class="font-bold mb-2">پرداخت</h3>
          <p>${escapeHtml(view.payment)}</p>
          ${view.paidAt ? `<p>پرداخت‌شده در ${escapeHtml(view.paidAt)}</p>` : ""}
          ${view.refId ? `<p>کد پیگیری: <span class="ltr-text">${escapeHtml(view.refId)}</span></p>` : ""}
          ${view.note ? `<h3 class="font-bold mt-3 mb-1">توضیحات شما</h3><p class="whitespace-pre-line break-words">${escapeHtml(view.note)}</p>` : ""}
        </div>
      </div>
    </div>`;

  const payRoot = document.getElementById("order-pay");
  if (payRoot) payBox = mountPayBox(payRoot, { shop, order, onChange: () => refreshOrder(view.number) });
}

// وضعیت سفارش در سرور عوض شد (مهلت تمام شد یا جای دیگری پرداخت شد): جزئیات و فهرست دوباره خوانده می‌شوند
function refreshOrder(number) {
  orders = [];
  page = 0;
  listLoaded = false;
  if (orderFromSearch(location.search) === number) loadOrder(number);
}
