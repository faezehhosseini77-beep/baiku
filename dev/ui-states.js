// فقط توسعه: هر بخش یک سناریو را با پاسخ ساختگی از همان api.js واقعی نشان می‌دهد.
import { fetchProducts } from "../src/js/api.js";
import { mountLoader, skeletonCards } from "../src/js/ui/states.js";
import { productCard } from "../src/js/product-card.js";
import { tires } from "../src/data/tires.js";
import { apiCard } from "../tests/frontend/fixtures.js";

const GRID = "grid grid-cols-1 min-[420px]:grid-cols-2 xl:grid-cols-4 gap-3 sm:gap-4 lg:gap-6";
const ok = () => new Response(JSON.stringify({ data: tires.slice(0, 4).map((t) => apiCard(t)), meta: { current_page: 1, last_page: 1, per_page: 4, total: 4 } }), { status: 200 });

// پاسخ‌ها به ترتیب؛ آخرین پاسخ برای بقیه‌ی درخواست‌ها تکرار می‌شود
function script(...answers) {
  let i = 0;
  return async (url, { signal }) => {
    const answer = answers[Math.min(i++, answers.length - 1)];
    if (answer === "hang") return new Promise((_, reject) => signal.addEventListener("abort", () => reject(new DOMException("aborted", "AbortError"))));
    if (answer === "offline") throw new TypeError("Failed to fetch");
    return answer();
  };
}

const status = (code, headers = {}) => () => new Response(JSON.stringify({ message: `HTTP ${code}` }), { status: code, headers: { "Content-Type": "application/json", ...headers } });

const scenarios = {
  loading: ["۱. پاسخی نمی‌آید: skeleton، بعد از ۱۰ ثانیه پیام timeout", script("hang")],
  network: ["۲. قطع اتصال؛ «تلاش دوباره» موفق می‌شود", script("offline", ok)],
  "rate-limited": ["۳. پاسخ ۴۲۹ با Retry-After: 5؛ بعد خودکار موفق", script(status(429, { "Retry-After": "5" }), ok)],
  server: ["۴. خطای ۵۰۰؛ «تلاش دوباره» موفق می‌شود", script(status(500), ok)],
  "rate-limited-forever": ["۵. ۴۲۹ پشت سر هم (Retry-After: 2)؛ بعد از ۳ تلاش خودکار فقط دکمه", script(status(429, { "Retry-After": "2" }))],
  "not-found": ["۶. ۴۰۴؛ بدون دکمه", script(status(404))],
};

for (const [name, [title, fetchImpl]] of Object.entries(scenarios)) {
  const section = document.querySelector(`[data-demo="${name}"]`);
  section.innerHTML = `<h2 class="font-bold mb-3">${title}</h2><div class="${GRID}" data-target></div>`;

  mountLoader(section.querySelector("[data-target]"), {
    load: (signal) => fetchProducts({ category: "tire" }, { signal, fetchImpl }),
    render: (result) => result.items.map(productCard).join(""),
    skeleton: () => skeletonCards(4),
  }).start();
}
