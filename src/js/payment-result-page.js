/*
  payment-result-page.js — صفحه‌ی بازگشت از بانک: payment-result.html?order=BK-… (مرحله‌ی ۱۰)

  آدرس فقط شماره‌ی سفارش را دارد؛ نتیجه از GET /orders/{number} و فقط برای صاحب سفارش خوانده
  می‌شود، پس با دست‌کاری آدرس نمی‌توان «پرداخت موفق» ساخت.
*/
import "./common.js";
import { session } from "./session.js";
import { page as pageUrl } from "./links.js";
import { createShopApi } from "./shop-api.js";
import { accountError, orderFromSearch } from "./account-state.js";
import { resultView } from "./payment-state.js";
import { mountPayBox, payBoxHtml } from "./payment.js";
import { escapeHtml, formatPrice } from "./utils.js";

const shop = createShopApi(session);
const number = orderFromSearch(location.search);

const loadingEl = document.getElementById("result-loading");
const guestEl = document.getElementById("result-guest");
const body = document.getElementById("result-body");

const MARKS = { success: "完", warning: "待", error: "否", info: "待" };

let payBox = null;
let seq = 0;

function show(el) {
  for (const box of [loadingEl, guestEl, body]) box.classList.toggle("hidden", box !== el);
}

function render(order) {
  const view = resultView(order);
  const orderUrl = pageUrl(`account.html?order=${encodeURIComponent(order.number)}`);
  document.title = `${view.title} | BAIKU | バイク`;
  body.dataset.tone = view.tone;
  body.innerHTML = `
    <p class="jp-text text-5xl mb-3 ${view.tone === "error" ? "text-bk-red" : "text-bk-red/40"}" aria-hidden="true">${MARKS[view.tone]}</p>
    <h2 class="font-bold text-lg mb-2">${escapeHtml(view.title)}</h2>
    <p class="text-sm leading-7 mb-5">${escapeHtml(view.message)}</p>
    <dl class="text-sm space-y-2 border-y border-bk-line py-4 mb-5">
      <div class="flex justify-between gap-3"><dt class="text-bk-muted">شماره‌ی سفارش</dt><dd class="font-bold ltr-text">${escapeHtml(order.number)}</dd></div>
      <div class="flex justify-between gap-3"><dt class="text-bk-muted">مبلغ</dt><dd class="font-bold">${formatPrice(order.grandTotal)} تومان</dd></div>
      ${view.refId ? `<div class="flex justify-between gap-3"><dt class="text-bk-muted">کد پیگیری</dt><dd class="font-bold ltr-text">${escapeHtml(view.refId)}</dd></div>` : ""}
    </dl>
    ${view.payLabel ? payBoxHtml(view.payLabel) : ""}
    <p class="mt-5"><a href="${escapeHtml(orderUrl)}" class="text-sm underline hover:text-bk-red">جزئیات سفارش در حساب کاربری</a></p>`;
  show(body);
  body.focus({ preventScroll: true });
  if (view.payLabel) payBox = mountPayBox(body, { shop, order, onChange: load });
}

function renderError(message, retry) {
  document.title = "نتیجه‌ی پرداخت | BAIKU | バイク";
  body.dataset.tone = "";
  body.innerHTML = `
    <p role="alert" class="font-bold leading-7 mb-5">${escapeHtml(message)}</p>
    ${retry ? '<button type="button" data-retry class="btn-outline h-11 px-6 text-sm">تلاش دوباره</button>' : ""}
    <p class="mt-5"><a href="${escapeHtml(pageUrl("account.html"))}" class="text-sm underline hover:text-bk-red">سفارش‌های من</a></p>`;
  body.querySelector("[data-retry]")?.addEventListener("click", load);
  show(body);
}

async function load() {
  payBox?.stop();
  payBox = null;
  const mine = ++seq;
  show(loadingEl);
  try {
    const order = await shop.order(number);
    if (mine === seq) render(order);
  } catch (error) {
    if (mine !== seq) return;
    const result = accountError(error);
    if (result.needsLogin) show(guestEl);
    else renderError(result.notFound ? result.message : "نتیجه‌ی پرداخت دریافت نشد. اتصال اینترنت را بررسی کنید و دوباره امتحان کنید.", !result.notFound);
  }
}

document.getElementById("result-login").addEventListener("click", () => window.Auth.openLogin());

let userId; // تا وقتی وضعیت ورود معلوم نشده undefined است
document.addEventListener("baiku:auth", (e) => {
  const next = e.detail?.user?.id ?? null;
  if (!number || next === userId) return;
  userId = next;
  if (next === null) {
    payBox?.stop();
    payBox = null;
    seq += 1;
    body.innerHTML = ""; // بعد از خروج چیزی از سفارش در صفحه نمی‌ماند
    show(guestEl);
  } else load();
});

if (!number) renderError("شماره‌ی سفارش در آدرس نیست یا درست نیست.", false);
