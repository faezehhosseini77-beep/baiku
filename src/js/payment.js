/*
  payment.js — دکمه‌ی پرداخت و شمارنده‌ی مهلت (مرحله‌ی ۱۰)، مشترک بین تسویه‌حساب، نتیجه‌ی پرداخت و حساب کاربری
*/
import { PAY_BUSY_LABEL, PAY_LABEL, gatewayTarget, paymentErrors, remainingText } from "./payment-state.js";
import { escapeHtml } from "./utils.js";

// رفتن به درگاه: لینک ساده، یا فرم POST برای درگاه‌هایی که فیلد می‌خواهند
export function goToGateway(target) {
  if (target.method === "GET" && !target.fields.length) return location.assign(target.url);
  const form = document.createElement("form");
  form.method = target.method;
  form.action = target.url;
  form.hidden = true;
  for (const [name, value] of target.fields) {
    const input = document.createElement("input");
    input.type = "hidden";
    input.name = name;
    input.value = value;
    form.append(input);
  }
  document.body.append(form);
  form.submit();
}

export function payBoxHtml(label = PAY_LABEL) {
  return `
    <div data-pay-box>
      <p class="text-sm leading-7 mb-3">مهلت پرداخت: <b data-pay-left class="ltr-text tabular-nums" role="timer"></b></p>
      <button type="button" data-pay class="btn-primary h-12 px-8 text-sm disabled:opacity-60 disabled:cursor-wait">${escapeHtml(label)}</button>
      <p data-pay-error role="alert" class="hidden text-sm leading-7 font-bold border border-bk-red/60 bg-bk-red/10 p-3 mt-3"></p>
    </div>`;
}

/*
  جعبه‌ی payBoxHtml داخل root را زنده می‌کند. onChange وقتی صدا زده می‌شود که وضعیت سفارش در
  سرور عوض شده باشد (مهلت تمام شد یا سفارش دیگر قابل پرداخت نیست).
  خروجی: { pay, stop }؛ stop وقتی جعبه از صفحه برداشته می‌شود.
*/
export function mountPayBox(root, { shop, order, onChange = () => {} }) {
  const button = root.querySelector("[data-pay]");
  const left = root.querySelector("[data-pay-left]");
  const errorBox = root.querySelector("[data-pay-error]");
  const label = button.textContent;
  // performance.now: با عقب یا جلو بودن ساعت دستگاه مهلت غلط نشان داده نمی‌شود
  const deadline = performance.now() + Math.max(1, order.paySecondsLeft ?? 0) * 1000;
  let busy = false;
  let stopped = false;

  function setBusy(value) {
    busy = value;
    button.disabled = value;
    button.setAttribute("aria-busy", String(value));
    button.textContent = value ? PAY_BUSY_LABEL : label;
  }

  function showError(message) {
    errorBox.textContent = message;
    errorBox.classList.toggle("hidden", !message);
  }

  const onShow = (e) => e.persisted && setBusy(false); // دکمه‌ی بازگشت مرورگر از صفحه‌ی بانک

  function stop() {
    stopped = true;
    clearInterval(timer);
    window.removeEventListener("pageshow", onShow);
  }

  function tick() {
    const seconds = (deadline - performance.now()) / 1000;
    left.textContent = remainingText(Math.ceil(seconds));
    if (seconds > 0) return;
    stop();
    button.disabled = true;
    onChange();
  }

  async function pay() {
    if (busy || stopped) return;
    showError("");
    setBusy(true);
    try {
      goToGateway(gatewayTarget(await shop.pay(order.number)));
    } catch (error) {
      if (stopped) return;
      setBusy(false);
      const result = paymentErrors(error);
      showError(result.message);
      if (result.needsLogin) window.Auth.openLogin();
      if (result.reload) {
        stop();
        onChange();
      }
    }
  }

  const timer = setInterval(tick, 1000);
  window.addEventListener("pageshow", onShow);
  button.addEventListener("click", pay);
  tick();

  return { pay, stop };
}
