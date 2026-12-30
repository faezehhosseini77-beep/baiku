/*
  panels.js — سبد خرید (کشوی کناری) و پنجره‌ی ورود (مودال)
  همان ایده‌ی panels.js پروژه‌ی فارای است، با این تفاوت‌ها:
    - ظاهر تیره‌ی BAIKU
    - به‌جای «سایز/رنگ» لباس، یک خط مشخصات فنی (spec) نمایش می‌دهد (مثلاً 90/90-17)
    - شمارنده‌ی تعداد کالا روی آیکن سبد
    - داده‌ی پیش‌فرض ندارد؛ سبد در ابتدا خالی است

  استفاده در هر صفحه:
    1) آیکن سبد خرید:  data-open="cart"
    2) آیکن حساب کاربری: data-open="login" (مهمان: پنجره‌ی ورود با موبایل و کد؛ واردشده: منوی حساب)
    3) اضافه کردن محصول از هر جای کد:
       window.Cart.add({ id, variantId, title, spec, price, image, maxOrderable }, qty)
       (منطق سبد در cart-store.js است؛ قیمت، موجودی و جمع‌ها فقط از POST /cart/quote می‌آیند)
*/
import { formatPrice, escapeHtml } from "./utils.js";
import { shippingLine } from "./shipping.js";
import { STORAGE_KEY, addItem, applyQuote, capOf, cartCount, changeQty, droppedNotice, loadCart, quoteItems, removeItem } from "./cart-store.js";
import { TAX_NOTE, cartView } from "./checkout-state.js";
import { createShopApi } from "./shop-api.js";
import { session } from "./session.js";
import { page } from "./links.js";
import {
  CODE_LENGTH,
  accountLine,
  clockText,
  formErrors,
  formatMobile,
  normalizeCode,
  normalizeMobile,
  resendLabel,
  secondsUntil,
  sendErrors,
  shortName,
  verifyErrors,
} from "./auth-state.js";

/* ---------- وضعیت سبد (از localStorage خوانده می‌شود تا بعد از رفرش بماند) ---------- */
let items = [];
let notice = ""; // پیام یک‌باره‌ی حذف ردیف‌های قدیمی (تصمیم ۸)
try {
  const loaded = loadCart(localStorage.getItem(STORAGE_KEY));
  items = loaded.items;
  notice = droppedNotice(loaded.dropped);
} catch (e) {
  items = [];
}
const save = () => {
  try {
    localStorage.setItem(STORAGE_KEY, JSON.stringify(items));
  } catch (e) {
    // اگر مرورگر اجازه‌ی ذخیره نداد، سبد فقط تا بستن صفحه می‌ماند
  }
};

/* ---------- ساخت HTML کشو و مودال و اضافه کردن به صفحه ---------- */
const root = document.createElement("div");
root.innerHTML = `
  <!-- پرده‌ی تیره پشت پنل‌ها -->
  <div id="panel-overlay" class="fixed inset-0 z-40 bg-bk-ink/45 opacity-0 invisible transition-opacity duration-300"></div>

  <!-- کشوی سبد خرید -->
  <aside id="cart-drawer" class="fixed inset-y-0 left-0 z-50 w-[92%] max-w-96 bg-bk-bg border-r border-bk-line flex flex-col -translate-x-full transition-transform duration-300 shadow-2xl" aria-hidden="true" aria-label="سبد خرید">
    <div class="h-14 bg-bk-surface border-b border-bk-line flex items-center justify-between px-4 shrink-0">
      <h2 class="font-bold text-sm">سبد خرید</h2>
      <button type="button" data-close class="w-8 h-8 text-bk-muted hover:text-bk-fg text-lg leading-none cursor-pointer" aria-label="بستن">✕</button>
    </div>

    <p id="cart-notice" role="status" class="hidden mx-4 mt-3 shrink-0 text-xs leading-6 border border-bk-line bg-bk-surface p-3"></p>

    <div id="cart-items" class="flex-1 overflow-y-auto px-4"></div>

    <div class="shrink-0 px-4 pt-4 pb-6 border-t border-bk-line bg-bk-surface">
      <dl id="cart-totals" class="text-sm space-y-1.5 mb-1"></dl>
      <p id="cart-quote-state" class="text-[11px] text-bk-muted min-h-4 mb-3" aria-live="polite"></p>
      <button type="button" id="cart-checkout" class="btn-primary w-full h-11 text-sm disabled:opacity-50 disabled:cursor-not-allowed">ادامه‌ی خرید</button>
      <button type="button" data-close class="btn-outline w-full h-10 text-xs mt-2">بازگشت به فروشگاه</button>
    </div>
  </aside>

  <!-- پنجره‌ی ورود با موبایل و کد پیامکی (مرحله‌ی ۹-۶): یک مسیر برای ورود و ثبت‌نام -->
  <div id="login-modal" class="fixed inset-0 z-50 flex items-center justify-center px-3 py-4 opacity-0 invisible transition-opacity duration-300" aria-hidden="true">
    <div id="login-card" role="dialog" aria-modal="true" aria-labelledby="auth-title" aria-describedby="auth-lead" class="relative w-full max-w-sm max-h-full overflow-y-auto bg-bk-surface border border-bk-line px-5 sm:px-6 pt-10 pb-7 flex flex-col shadow-2xl scale-95 transition-transform duration-300">
      <button type="button" data-close class="absolute top-3 left-3 text-bk-muted hover:text-bk-fg text-base leading-none cursor-pointer" aria-label="بستن">✕</button>
      <h2 id="auth-title" class="font-bold text-base text-center mb-2">ورود یا ثبت‌نام</h2>
      <p id="auth-lead" class="text-xs text-bk-muted leading-6 text-center mb-5">شماره‌ی موبایل خود را وارد کنید تا کد ورود برایتان پیامک شود.</p>

      <!-- مرحله‌ی ۱: شماره‌ی موبایل -->
      <form id="otp-phone-form" data-otp-step="phone" novalidate class="flex flex-col">
        <label class="block mb-4">
          <span class="block text-xs text-bk-muted mb-1.5">شماره‌ی موبایل</span>
          <input name="phone" type="tel" inputmode="tel" autocomplete="tel" maxlength="20" dir="ltr" placeholder="۰۹۱۲۳۴۵۶۷۸۹" class="bk-input text-right" aria-describedby="otp-phone-error" />
          <span id="otp-phone-error" data-error-for="phone" class="hidden block text-[11px] font-bold text-bk-error mt-1"></span>
        </label>
        <p data-error-general role="alert" class="hidden text-xs font-bold text-bk-error border border-bk-red/60 bg-bk-red/10 px-3 py-2 mb-4"></p>
        <button type="submit" data-label="دریافت کد" data-busy="در حال ارسال کد…" class="btn-primary h-11 text-sm disabled:opacity-60 disabled:cursor-wait">دریافت کد</button>
        <p class="text-[11px] text-bk-muted leading-5 text-center mt-4">اگر حساب ندارید، با همین شماره ساخته می‌شود.</p>
      </form>

      <!-- مرحله‌ی ۲: کد پیامکی، و فقط برای اولین ورود نام -->
      <form id="otp-code-form" data-otp-step="code" novalidate class="hidden flex-col">
        <p class="text-xs leading-6 mb-4 text-center">
          کد ۶ رقمی به <bdi data-otp-phone dir="ltr" class="font-bold"></bdi> پیامک شد.
          <button type="button" data-otp-change class="text-bk-muted underline hover:text-bk-fg cursor-pointer">تغییر شماره</button>
        </p>
        <label class="block mb-3">
          <span class="block text-xs text-bk-muted mb-1.5">کد ورود</span>
          <input name="code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="12" dir="ltr" placeholder="------" class="bk-input text-center tracking-[0.5em] text-lg font-bold" aria-describedby="otp-code-error" />
          <span id="otp-code-error" data-error-for="code" class="hidden block text-[11px] font-bold text-bk-error mt-1"></span>
        </label>
        <label data-otp-name class="hidden mb-3">
          <span class="block text-xs text-bk-muted mb-1.5">نام و نام خانوادگی</span>
          <input name="name" type="text" autocomplete="name" maxlength="100" class="bk-input text-right" aria-describedby="otp-name-hint otp-name-error" disabled />
          <span id="otp-name-hint" class="block text-[11px] text-bk-muted mt-1">این شماره هنوز حساب ندارد؛ با نام شما ساخته می‌شود.</span>
          <span id="otp-name-error" data-error-for="name" class="hidden block text-[11px] font-bold text-bk-error mt-1"></span>
        </label>
        <p data-error-general role="alert" class="hidden text-xs font-bold text-bk-error border border-bk-red/60 bg-bk-red/10 px-3 py-2 mb-4"></p>
        <button type="submit" data-label="ورود" data-busy="در حال بررسی کد…" class="btn-primary h-11 text-sm disabled:opacity-60 disabled:cursor-wait">ورود</button>
        <div class="flex items-center justify-between gap-x-2 mt-3 text-xs">
          <button type="button" data-otp-resend class="text-bk-fg underline cursor-pointer disabled:no-underline disabled:text-bk-muted disabled:cursor-default" disabled>ارسال دوباره‌ی کد</button>
          <span data-otp-expiry class="text-bk-muted text-[11px]" aria-live="polite"></span>
        </div>
      </form>
    </div>
  </div>
`;
document.body.appendChild(root);

const overlay = document.getElementById("panel-overlay");
const drawer = document.getElementById("cart-drawer");
const modal = document.getElementById("login-modal");
const loginCard = document.getElementById("login-card");
const itemsBox = document.getElementById("cart-items");
const totalsEl = document.getElementById("cart-totals");
const quoteStateEl = document.getElementById("cart-quote-state");
const noticeEl = document.getElementById("cart-notice");
const checkoutBtn = document.getElementById("cart-checkout");

/* ---------- باز و بسته کردن پنل‌ها ---------- */
function closeAll() {
  if (!drawer.classList.contains("-translate-x-full")) notice = ""; // پیام یک‌باره دیده شد
  drawer.classList.add("-translate-x-full");
  drawer.setAttribute("aria-hidden", "true");
  modal.classList.add("opacity-0", "invisible");
  modal.setAttribute("aria-hidden", "true");
  loginCard.classList.add("scale-95");
  stopListening();
  overlay.classList.add("opacity-0", "invisible");
  document.body.classList.remove("panel-open");
}

function open(name) {
  closeAll();
  overlay.classList.remove("opacity-0", "invisible");
  document.body.classList.add("panel-open");
  if (name === "cart") {
    drawer.classList.remove("-translate-x-full");
    drawer.setAttribute("aria-hidden", "false");
    requestQuote(); // قیمت و موجودی فعلی از سرور
  } else if (name === "login") {
    modal.classList.remove("opacity-0", "invisible");
    modal.setAttribute("aria-hidden", "false");
    loginCard.classList.remove("scale-95");
    if (flow.step === "code") listenForSms();
    focusFirst(activeForm());
  }
}

// هر دکمه‌ای که data-open="cart" یا data-open="login" داشته باشد پنل را باز می‌کند
document.querySelectorAll("[data-open]").forEach((el) => {
  el.addEventListener("click", (e) => {
    e.preventDefault();
    if (el.dataset.open === "login" && currentUser) toggleAccountMenu(); // واردشده: منوی حساب به‌جای فرم
    else open(el.dataset.open);
  });
});
root.querySelectorAll("[data-close]").forEach((el) => el.addEventListener("click", closeAll));
overlay.addEventListener("click", closeAll);
modal.addEventListener("click", (e) => {
  if (e.target === modal) closeAll(); // کلیک روی بیرون فرم
});
document.addEventListener("keydown", (e) => {
  if (e.key === "Escape") {
    closeAll();
    toggleAccountMenu(false);
  }
});

/* ---------- حساب کاربری: ورود با موبایل و کد، خروج ---------- */
// وضعیت ورود فقط از GET /me می‌آید و فقط در حافظه‌ی همین صفحه است (نه localStorage)
const auth = session;
let currentUser = null;

const phoneForm = document.getElementById("otp-phone-form");
const codeForm = document.getElementById("otp-code-form");
const titleEl = document.getElementById("auth-title");
const leadEl = document.getElementById("auth-lead");
const nameBox = codeForm.querySelector("[data-otp-name]");
const resendBtn = codeForm.querySelector("[data-otp-resend]");
const expiryEl = codeForm.querySelector("[data-otp-expiry]");

/*
  وضعیت این پنجره. با بستن پنجره پاک نمی‌شود: روی موبایل کاربر برای دیدن پیامک از صفحه
  بیرون می‌رود و باید به همان مرحله‌ی کد برگردد.
*/
const flow = { step: "phone", phone: "", needName: false, resendAt: 0, expiresAt: 0 };
let ticker = null;
let webOtp = null; // AbortController خواندن خودکار پیامک (WebOTP) در مرحله‌ی کد

const activeForm = () => (flow.step === "code" ? codeForm : phoneForm);
function focusFirst(form) {
  setTimeout(() => form.querySelector("input:not([disabled])")?.focus(), 50);
}

function setNameNeeded(needed) {
  flow.needName = needed;
  nameBox.classList.toggle("hidden", !needed);
  nameBox.classList.toggle("block", needed);
  codeForm.elements.name.disabled = !needed;
  const button = codeForm.querySelector('button[type="submit"]');
  button.dataset.label = needed ? "ساخت حساب و ورود" : "ورود";
  button.textContent = button.dataset.label;
  titleEl.textContent = needed ? "ساخت حساب" : flow.step === "code" ? "کد ورود" : "ورود یا ثبت‌نام";
}

function showStep(step) {
  flow.step = step;
  phoneForm.classList.toggle("hidden", step !== "phone");
  phoneForm.classList.toggle("flex", step === "phone");
  codeForm.classList.toggle("hidden", step !== "code");
  codeForm.classList.toggle("flex", step === "code");
  leadEl.classList.toggle("hidden", step !== "phone");
  codeForm.querySelector("[data-otp-phone]").textContent = formatMobile(flow.phone);
  setNameNeeded(step === "code" && flow.needName);
  if (step === "code") {
    tick();
    clearInterval(ticker);
    ticker = setInterval(tick, 1000);
    listenForSms();
  } else {
    clearInterval(ticker);
    stopListening();
  }
  focusFirst(activeForm());
}

// شمارنده‌ی «ارسال دوباره» و زمان اعتبار کد
function tick() {
  const resendIn = secondsUntil(flow.resendAt);
  resendBtn.disabled = resendIn > 0 || resendBtn.getAttribute("aria-busy") === "true";
  resendBtn.textContent = resendLabel(resendIn);
  const expiresIn = secondsUntil(flow.expiresAt);
  expiryEl.textContent = flow.expiresAt ? (expiresIn > 0 ? `اعتبار کد: ${clockText(expiresIn)}` : "کد منقضی شد") : "";
  if (!resendIn && flow.expiresAt && !expiresIn) clearInterval(ticker);
}

function startTimers({ resendIn, expiresIn }) {
  const now = Date.now();
  flow.resendAt = now + resendIn * 1000;
  flow.expiresAt = expiresIn ? now + expiresIn * 1000 : 0;
}

/*
  WebOTP: مرورگرهای اندرویدی کد را از پیامک (خط آخر «@baiku.ir #123456») می‌خوانند و با
  اجازه‌ی کاربر پر می‌کنند. در بقیه‌ی مرورگرها autocomplete="one-time-code" همین کار را می‌کند.
*/
function listenForSms() {
  stopListening();
  if (!("OTPCredential" in window) || !navigator.credentials?.get) return;
  webOtp = new AbortController();
  navigator.credentials
    .get({ otp: { transport: ["sms"] }, signal: webOtp.signal })
    .then((credential) => {
      if (!credential?.code || flow.step !== "code") return;
      codeForm.elements.code.value = credential.code;
      if (!flow.needName) codeForm.requestSubmit();
    })
    .catch(() => {}); // لغو شد یا کاربر اجازه نداد: کد دستی وارد می‌شود
}
function stopListening() {
  webOtp?.abort();
  webOtp = null;
}

function resetFlow() {
  flow.phone = "";
  flow.resendAt = 0;
  flow.expiresAt = 0;
  phoneForm.reset();
  codeForm.reset();
  clearErrors(phoneForm);
  clearErrors(codeForm);
  flow.needName = false;
  showStep("phone");
}

function clearErrors(form) {
  form.querySelectorAll("[data-error-for], [data-error-general]").forEach((el) => {
    el.textContent = "";
    el.classList.add("hidden");
  });
  form.querySelectorAll("input").forEach((input) => input.removeAttribute("aria-invalid"));
}

function showErrors(form, { fields, general }) {
  for (const [name, message] of Object.entries(fields)) {
    const box = form.querySelector(`[data-error-for="${name}"]`);
    if (!box || !message) continue;
    box.textContent = message;
    box.classList.remove("hidden");
    form.querySelector(`input[name="${name}"]`)?.setAttribute("aria-invalid", "true");
  }
  if (general) {
    const box = form.querySelector("[data-error-general]");
    box.textContent = general;
    box.classList.remove("hidden");
  }
  // فوکوس روی اولین فیلد خطادار
  form.querySelector('input[aria-invalid="true"]')?.focus();
}

function setBusy(form, busy) {
  const button = form.querySelector('button[type="submit"]');
  button.disabled = busy;
  button.textContent = busy ? button.dataset.busy : button.dataset.label;
  form.setAttribute("aria-busy", String(busy));
}

// درخواست کد برای flow.phone؛ از مرحله‌ی ۱ و از دکمه‌ی «ارسال دوباره»
async function requestCode(form) {
  try {
    const sent = await auth.sendCode(flow.phone);
    startTimers({ resendIn: sent?.resend_in ?? 60, expiresIn: sent?.expires_in ?? 0 });
    return true;
  } catch (error) {
    const result = sendErrors(error);
    if (result.cooldown) {
      // همین الان کدی برای این شماره فرستاده شده است: همان را وارد کند
      startTimers({ resendIn: result.cooldown, expiresIn: 0 });
      return true;
    }
    showErrors(form, result);
    return false;
  }
}

phoneForm.addEventListener("submit", async (e) => {
  e.preventDefault();
  if (phoneForm.getAttribute("aria-busy") === "true") return;
  clearErrors(phoneForm);
  const phone = normalizeMobile(phoneForm.elements.phone.value);
  if (!phone) {
    showErrors(phoneForm, { fields: { phone: "شماره‌ی موبایل درست نیست؛ مثلاً ۰۹۱۲۳۴۵۶۷۸۹." }, general: null });
    return;
  }
  setBusy(phoneForm, true);
  if (phone !== flow.phone) {
    codeForm.reset();
    flow.needName = false;
  }
  flow.phone = phone;
  try {
    if (await requestCode(phoneForm)) {
      clearErrors(codeForm);
      showStep("code");
    }
  } finally {
    setBusy(phoneForm, false);
  }
});

codeForm.querySelector("[data-otp-change]").addEventListener("click", () => {
  clearErrors(phoneForm);
  phoneForm.elements.phone.value = flow.phone;
  showStep("phone");
});

resendBtn.addEventListener("click", async () => {
  if (resendBtn.disabled) return;
  resendBtn.setAttribute("aria-busy", "true");
  resendBtn.disabled = true;
  clearErrors(codeForm);
  try {
    if (await requestCode(codeForm)) {
      codeForm.elements.code.value = "";
      showStep("code"); // شمارنده از نو و فوکوس روی کد
    }
  } finally {
    resendBtn.removeAttribute("aria-busy");
    tick();
  }
});

// کد کامل شد (تایپ، چسباندن یا پر شدن خودکار): خودش ارسال می‌شود، مگر نام هم لازم باشد
codeForm.elements.code.addEventListener("input", () => {
  codeForm.querySelector('[data-error-for="code"]').classList.add("hidden");
  if (!flow.needName && normalizeCode(codeForm.elements.code.value).length === CODE_LENGTH) codeForm.requestSubmit();
});

codeForm.addEventListener("submit", async (e) => {
  e.preventDefault();
  if (codeForm.getAttribute("aria-busy") === "true") return;
  clearErrors(codeForm);
  const code = normalizeCode(codeForm.elements.code.value);
  if (code.length !== CODE_LENGTH) {
    showErrors(codeForm, { fields: { code: "کد باید ۶ رقم باشد." }, general: null });
    return;
  }
  const name = flow.needName ? codeForm.elements.name.value.trim() : "";
  if (flow.needName && [...name].length < 2) {
    showErrors(codeForm, { fields: { name: "نام و نام خانوادگی را وارد کنید." }, general: null });
    return;
  }
  setBusy(codeForm, true);
  try {
    const user = await auth.verifyCode({ phone: flow.phone, code, name });
    setUser(user);
    resetFlow();
    closeAll();
  } catch (error) {
    const result = verifyErrors(error);
    if (result.needName) {
      setNameNeeded(true); // کد درست بود و معتبر مانده است؛ فقط نام لازم است
      setTimeout(() => codeForm.elements.name.focus(), 50);
      return;
    }
    if (result.needNewCode) {
      codeForm.elements.code.value = "";
      flow.expiresAt = Date.now(); // «کد منقضی شد»
      tick();
    }
    showErrors(codeForm, result);
  } finally {
    setBusy(codeForm, false);
  }
});

/* هدر: نام کاربر و منوی حساب («سفارش‌های من» و خروج) */
const accountToggle = document.getElementById("account-toggle");
const accountMenu = document.getElementById("account-menu");
const accountError = document.getElementById("account-error");
const logoutBtn = document.getElementById("account-logout");

function toggleAccountMenu(force) {
  if (!accountMenu) return;
  const show = force ?? accountMenu.classList.contains("hidden");
  accountMenu.classList.toggle("hidden", !show || !currentUser);
  accountToggle?.setAttribute("aria-expanded", String(show && Boolean(currentUser)));
  if (show && currentUser) (document.getElementById("account-orders") ?? logoutBtn).focus();
}

document.addEventListener("click", (e) => {
  if (accountMenu && !accountMenu.classList.contains("hidden") && !e.target.closest("#account")) toggleAccountMenu(false);
});

function setUser(user) {
  currentUser = user ?? null;
  if (accountToggle) {
    const name = accountToggle.querySelector("[data-account-name]");
    name.textContent = currentUser ? shortName(currentUser.name) : "";
    // روی موبایل فقط آیکن؛ از sm به بالا نام هم دیده می‌شود
    name.className = currentUser ? "hidden sm:inline max-w-28 truncate text-xs font-bold" : "hidden";
    accountToggle.classList.toggle("w-10", !currentUser);
    accountToggle.classList.toggle("sm:w-auto", Boolean(currentUser));
    accountToggle.classList.toggle("sm:px-2", Boolean(currentUser));
    accountToggle.classList.toggle("gap-x-2", Boolean(currentUser));
    accountToggle.setAttribute("aria-label", currentUser ? `حساب کاربری: ${currentUser.name}` : "ورود یا ثبت‌نام");
    accountToggle.setAttribute("aria-haspopup", currentUser ? "menu" : "dialog");
    if (currentUser) accountToggle.setAttribute("aria-expanded", "false");
    else accountToggle.removeAttribute("aria-expanded");
  }
  if (accountMenu) {
    accountMenu.querySelector("[data-account-fullname]").textContent = currentUser?.name ?? "";
    accountMenu.querySelector("[data-account-phone]").textContent = accountLine(currentUser);
    if (!currentUser) accountMenu.classList.add("hidden");
  }
  document.dispatchEvent(new CustomEvent("baiku:auth", { detail: { user: currentUser ? { ...currentUser } : null } }));
}

logoutBtn?.addEventListener("click", async () => {
  logoutBtn.disabled = true;
  accountError.classList.add("hidden");
  try {
    await auth.logout();
    setUser(null);
    accountToggle?.focus();
  } catch (error) {
    accountError.textContent = formErrors(error, []).general;
    accountError.classList.remove("hidden");
  } finally {
    logoutBtn.disabled = false;
  }
});

// وضعیت ورود هنگام باز شدن صفحه؛ اگر سرور در دسترس نبود کاربر مهمان دیده می‌شود
auth.me().then(setUser, () => setUser(null));

window.Auth = {
  user: () => (currentUser ? { ...currentUser } : null),
  // پنجره‌ی ورود (مثلاً وقتی مهمان «ثبت سفارش» را می‌زند)
  openLogin: () => open("login"),
};

/* ---------- قیمت سرور: POST /cart/quote ---------- */
// quote فقط وقتی کشو باز است (یا صفحه‌ی checkout می‌خواهد) گرفته می‌شود، نه در هر صفحه
const shop = createShopApi(session);
let quote = null; // آخرین پاسخ quote
let quoteFor = ""; // سبدی که quote برایش گرفته شد (اگر سبد عوض شد، quote کهنه است)
let quoteState = "idle"; // idle | loading | ok | error
let quoteSeq = 0;
let quoteTimer = null;

const cartKey = (list) => JSON.stringify(quoteItems(list));
const freshQuote = () => (quote && quoteFor === cartKey(items) ? quote : null);

function requestQuote({ delay = 0 } = {}) {
  clearTimeout(quoteTimer);
  if (!items.length) {
    quote = null;
    quoteState = "idle";
    return render();
  }
  quoteState = "loading";
  renderQuoteState();
  quoteTimer = setTimeout(async () => {
    const seq = ++quoteSeq;
    const asked = items;
    try {
      const result = await shop.quote(asked);
      if (seq !== quoteSeq) return; // پاسخ کهنه
      syncQuote(result, asked);
    } catch (error) {
      if (seq !== quoteSeq) return;
      quoteState = "error";
      render();
    }
  }, delay);
}

// پاسخ quote را روی سبد اعمال می‌کند (نام، قیمت نمایشی، سقف و تعداد کم‌شده)
function syncQuote(result, asked = items) {
  if (asked !== items && cartKey(asked) !== cartKey(items)) return; // سبد در این فاصله عوض شد
  items = applyQuote(items, result);
  quote = result;
  quoteFor = cartKey(items);
  quoteState = "ok";
  render();
}

function renderQuoteState() {
  quoteStateEl.textContent =
    quoteState === "loading"
      ? "در حال به‌روزرسانی قیمت و موجودی…"
      : quoteState === "error"
        ? "قیمت‌ها از سرور تأیید نشد؛ مبلغ نهایی در صفحه‌ی تسویه‌حساب نشان داده می‌شود."
        : quoteState === "ok"
          ? TAX_NOTE
          : "";
}

/* ---------- نمایش سبد ---------- */
// هر بار سبد عوض شود این تابع کل لیست، جمع‌ها و شمارنده را دوباره می‌سازد
function render() {
  const view = cartView(items, freshQuote());

  noticeEl.textContent = notice;
  noticeEl.classList.toggle("hidden", !notice);

  if (!items.length) {
    itemsBox.innerHTML = '<p class="text-sm text-bk-muted text-center pt-16">سبد خرید شما خالی است</p>';
  } else {
    itemsBox.innerHTML = view.rows
      .map(
        (row, i) => `
      <div class="flex gap-x-3 py-4 border-b border-bk-line ${row.buyable ? "" : "opacity-70"}">
        <img src="${escapeHtml(row.image)}" class="w-16 h-16 object-contain shrink-0 bg-bk-surface border border-bk-line" alt="" />
        <div class="flex-1 min-w-0 flex flex-col justify-between gap-y-2">
          <div class="flex items-start justify-between gap-x-2">
            <div class="min-w-0">
              <h3 class="font-bold text-[13px] mb-1">${escapeHtml(row.title)}</h3>
              <p class="text-[11px] text-bk-muted"><span class="ltr-text">${escapeHtml(row.spec || "")}</span></p>
              ${row.note ? `<p class="text-[11px] font-bold mt-1 ${row.buyable ? "text-bk-fg" : "text-bk-red"}" data-cart-note>${escapeHtml(row.note)}</p>` : ""}
            </div>
            <button type="button" data-remove="${i}" class="text-bk-muted hover:text-bk-fg cursor-pointer shrink-0" aria-label="حذف ${escapeHtml(row.title)}">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6"/></svg>
            </button>
          </div>
          <div class="flex items-end justify-between gap-x-2">
            <span class="font-bold text-[13px] text-bk-fg">${row.unitPrice === null ? "—" : `${formatPrice(row.unitPrice)} تومان`}</span>
            <div class="w-20 h-7 border border-bk-line flex items-center justify-between px-2 text-[13px] ${row.buyable ? "" : "invisible"}">
              <button type="button" data-plus="${i}" class="cursor-pointer disabled:opacity-30 disabled:cursor-not-allowed" aria-label="افزایش" ${items[i].qty >= capOf(items[i]) ? 'disabled title="بیشتر از این تعداد قابل سفارش نیست"' : ""}>+</button>
              <span>${formatPrice(items[i].qty)}</span>
              <button type="button" data-minus="${i}" class="cursor-pointer disabled:opacity-30" aria-label="کاهش" ${items[i].qty <= 1 ? "disabled" : ""}>−</button>
            </div>
          </div>
        </div>
      </div>`
      )
      .join("");
  }

  const money = (n) => `${formatPrice(n)} تومان`;
  const shipping = shippingLine(view.shipping, view.shippingTotal);
  totalsEl.innerHTML = items.length
    ? `
      <div class="flex justify-between text-bk-muted"><dt>جمع کالاها</dt><dd>${money(view.subtotal)}</dd></div>
      ${view.confirmed ? `<div class="flex justify-between gap-x-3 text-bk-muted"><dt>${escapeHtml(shipping.label)}</dt><dd class="text-left shrink-0">${escapeHtml(shipping.value)}</dd></div>` : ""}
      <div class="flex justify-between font-bold"><dt>جمع کل</dt><dd data-cart-total>${money(view.grandTotal)}</dd></div>`
    : "";
  renderQuoteState();
  checkoutBtn.disabled = !items.length || (view.confirmed && !view.orderable);

  // شمارنده‌ی روی آیکن سبد (مجموع تعداد کالاها)
  const count = cartCount(items);
  document.querySelectorAll("[data-cart-count]").forEach((badge) => {
    badge.textContent = formatPrice(count);
    badge.classList.toggle("hidden", count === 0);
  });

  save();
  // به صفحه‌هایی مثل checkout خبر می‌دهیم که سبد عوض شد
  document.dispatchEvent(new CustomEvent("baiku:cart"));
}

// کلیک روی + و − و حذف (event delegation: یک شنونده برای کل لیست)
itemsBox.addEventListener("click", (e) => {
  const btn = e.target.closest("button");
  if (!btn) return;
  if (btn.dataset.plus !== undefined) items = changeQty(items, Number(btn.dataset.plus), 1);
  else if (btn.dataset.minus !== undefined) items = changeQty(items, Number(btn.dataset.minus), -1);
  else if (btn.dataset.remove !== undefined) items = removeItem(items, Number(btn.dataset.remove));
  else return;
  render();
  requestQuote({ delay: 300 }); // چند کلیک پشت‌سرهم یک درخواست
});

/* ---------- API عمومی: window.Cart ---------- */
window.Cart = {
  /*
    هر تنوع یک ردیف؛ اگر قبلاً بوده فقط تعدادش (تا سقف قابل سفارش) زیاد می‌شود.
    برمی‌گرداند { added, capped } تا صفحه بتواند پیام «به سقف رسید» نشان دهد.
  */
  add(product, qty = product.qty ?? 1) {
    const result = addItem(items, product, qty);
    items = result.items;
    render();
    open("cart");
    return { added: result.added, capped: result.capped };
  },
  open: () => open("cart"),
  items: () => items.map((it) => ({ ...it })), // کپی از سبد (برای صفحه‌ی checkout)
  // پاسخ quote که صفحه‌ی checkout گرفته (یا quote داخل پاسخ ۴۰۹) روی سبد اعمال می‌شود
  sync(result) {
    syncQuote(result);
  },
  notice: () => notice,
  clear() {
    items = [];
    quote = null;
    notice = "";
    render();
  },
};

/* ---------- ادامه‌ی خرید ---------- */
checkoutBtn.addEventListener("click", () => {
  if (!items.length) return;
  location.href = page("checkout.html");
});

render();

// اگر آدرس صفحه با #cart تمام شد، سبد خودکار باز شود
if (location.hash === "#cart") open("cart");
