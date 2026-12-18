/*
  ui/load-state.js — چرخه‌ی بارگذاری یک بخش از صفحه (بدون DOM، قابل آزمون با node --test)

  وضعیت‌ها (به onState داده می‌شوند):
    { status: "loading" }
    { status: "ready", data }
    { status: "error", error, info }                    → دکمه‌ی «تلاش دوباره» (اگر info.retry === "button")
    { status: "waiting", error, info, secondsLeft }     → پاسخ ۴۲۹: شمارش معکوس، بعد تلاش خودکار

  قواعد:
  - هر start() درخواست قبلی را لغو می‌کند؛ پاسخ دیر رسیده‌ی درخواست قدیمی نادیده گرفته می‌شود.
  - درخواست لغوشده (aborted) هیچ وضعیتی نمی‌سازد.
  - ۴۲۹: به اندازه‌ی Retry-After صبر و خودکار دوباره تلاش می‌کند؛ بعد از maxAutoRetries بار پشت سر هم،
    به‌جای تلاش خودکار دکمه نشان داده می‌شود تا صفحه بی‌پایان درخواست نفرستد.
*/

export const MAX_AUTO_RETRIES = 3;

const MESSAGES = {
  network: { title: "اتصال به سرور برقرار نشد", detail: "اتصال اینترنت را بررسی کنید و دوباره تلاش کنید.", retry: "button" },
  timeout: { title: "پاسخ سرور طول کشید", detail: "چند لحظه بعد دوباره تلاش کنید.", retry: "button" },
  server: { title: "خطایی در سرور رخ داد", detail: "مشکل از طرف ماست؛ چند لحظه بعد دوباره تلاش کنید.", retry: "button" },
  http: { title: "درخواست انجام نشد", detail: "چند لحظه بعد دوباره تلاش کنید.", retry: "button" },
  rate_limited: { title: "تعداد درخواست‌ها زیاد شد", detail: "کمی صبر کنید؛ صفحه خودش دوباره تلاش می‌کند.", retry: "auto" },
  not_found: { title: "پیدا نشد", detail: "این مورد وجود ندارد یا دیگر نمایش داده نمی‌شود.", retry: "none" },
  validation: { title: "درخواست نامعتبر بود", detail: "فیلترها را پاک کنید و دوباره امتحان کنید.", retry: "none" },
};

// متن و نوع تلاش مجدد برای هر خطا؛ خطای ناشناخته (مثلاً باگ در کد) مثل خطای سرور رفتار می‌کند
export function describeError(error) {
  return { kind: error?.kind ?? "unknown", ...(MESSAGES[error?.kind] ?? MESSAGES.server) };
}

/*
  load(signal) → Promise<data>
  onState(state)
  timers: برای آزمون؛ پیش‌فرض setTimeout / clearTimeout واقعی
*/
export function createLoader({ load, onState, maxAutoRetries = MAX_AUTO_RETRIES, timers = globalThis }) {
  let controller = null;
  let countdown = null;
  let autoRetries = 0;
  let run = 0;
  let state = null;

  const set = (next) => {
    state = next;
    onState(next);
  };

  const stopCountdown = () => {
    if (countdown !== null) timers.clearTimeout(countdown);
    countdown = null;
  };

  function wait(error, info, secondsLeft) {
    set({ status: "waiting", error, info, secondsLeft });

    countdown = timers.setTimeout(() => {
      countdown = null;
      if (secondsLeft <= 1) {
        autoRetries++;
        start({ keepRetries: true });
      } else {
        wait(error, info, secondsLeft - 1);
      }
    }, 1000);
  }

  function start({ keepRetries = false } = {}) {
    stopCountdown();
    controller?.abort();
    if (!keepRetries) autoRetries = 0;

    const current = ++run;
    controller = new AbortController();
    set({ status: "loading" });

    return Promise.resolve()
      .then(() => load(controller.signal))
      .then(
        (data) => {
          if (current !== run) return;
          autoRetries = 0;
          set({ status: "ready", data });
        },
        (error) => {
          if (current !== run || error?.kind === "aborted") return;

          const info = describeError(error);

          if (error?.kind === "rate_limited" && autoRetries < maxAutoRetries) {
            wait(error, info, Math.max(1, Math.ceil(error.retryAfter ?? 60)));
          } else {
            // بعد از چند ۴۲۹ پشت سر هم: دیگر خودکار نه، فقط با دکمه
            set({ status: "error", error, info: info.retry === "auto" ? { ...info, retry: "button", detail: "چند لحظه بعد دوباره تلاش کنید." } : info });
          }
        },
      );
  }

  return {
    start: () => start(),
    // «تلاش دوباره» کاربر: شمارش معکوس را کنار می‌گذارد و فوراً درخواست می‌دهد
    retry: () => start(),
    abort() {
      stopCountdown();
      run++;
      controller?.abort();
    },
    get state() {
      return state;
    },
  };
}
