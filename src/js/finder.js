/*
  finder.js — «محصول مناسب موتورت را پیدا کن» (صفحه‌ی اصلی)
  لاستیک‌ها را بر اساس سه مقدار فیلتر می‌کند: پهنا (mm)، فاق (aspect ratio) و رینگ (inch).

  - گزینه‌های هر سه منو ثابت‌اند (WIDTH_OPTIONS و ...)، ولی نتیجه همیشه از خود کاتالوگ (tires.js) می‌آید.
  - فیلد خالی یعنی «همه» و فقط فیلدهای انتخاب‌شده با هم (AND) اعمال می‌شوند.
  - با تغییر هر منو نتیجه همان لحظه به‌روز می‌شود؛ دکمه‌ی «پاک کردن انتخاب‌ها» همه‌چیز را به حالت اول برمی‌گرداند.

  سایزهای متریک و اینچی:
    - متریک  مثل 100/80-17 : width=100 (mm)، aspect=80 (درصد)، rim=17
    - اینچی  مثل 2.75-17   : width=2.75 (عرض به اینچ)، aspect=null، rim=17
  سایز اینچی فاق مستقل ندارد و هیچ‌وقت به متریک تبدیل (یا فاقش حدس زده) نمی‌شود:
  اگر کاربر فاق انتخاب کند، فقط لاستیک‌های متریک با همان فاق پیدا می‌شوند.
  توجه: این ابزار «سازگاری با یک مدل موتور» را ادعا نمی‌کند؛ فقط سایز انتخاب‌شده را پیدا می‌کند.
*/
import { tires } from "../data/tires.js";
import { productCard, attachCardEvents } from "./product-card.js";
import { escapeHtml } from "./utils.js";

const $ = (id) => document.getElementById(id);

/* ---------- گزینه‌های منوها ---------- */
const WIDTH_OPTIONS = [
  "70", "80", "90", "100", "110", "120",
  "130", "140", "150", "160", "170", "180",
  "190", "200", "2.50", "2.75", "3.00", "3.25",
  "3.50", "4.00", "4.10", "4.50", "4.60", "5.00",
];
const ASPECT_OPTIONS = ["50", "55", "60", "65", "70", "80", "90", "100"];
const RIM_OPTIONS = ["10", "11", "12", "13", "14", "15", "16", "17", "18", "19", "21"];

function fill(select, placeholder, values) {
  select.innerHTML =
    `<option value="">${placeholder}</option>` +
    values.map((v) => `<option value="${escapeHtml(v)}">${escapeHtml(v)}</option>`).join("");
}

/* ---------- تطبیق سایز ---------- */
// مقایسه‌ی عددی، تا «3.00» و 3 یکی حساب شوند. مقدار خالی (null) با هیچ عددی برابر نیست.
const sameNumber = (value, selected) => value !== null && value !== undefined && Number(value) === Number(selected);

// سایز اینچی: فاق مستقل ندارد (aspect: null در tires.js)
export const isInchSize = (t) => t.aspect === null || t.aspect === undefined;

// آیا لاستیک با مقدارهای انتخاب‌شده می‌خواند؟ (فیلد خالی = بدون شرط)
function matches(t, { width, aspect, rim }) {
  if (width && !sameNumber(t.width, width)) return false;
  if (rim && !sameNumber(t.rim, rim)) return false;
  // فاق فقط روی سایزهای متریک معنی دارد؛ سایز اینچی با انتخاب فاق هیچ‌وقت نمایش داده نمی‌شود
  if (aspect && (isInchSize(t) || !sameNumber(t.aspect, aspect))) return false;
  return true;
}

export function initFinder() {
  const form = $("finder-form");
  if (!form) return;
  const fields = { width: $("f-width"), aspect: $("f-aspect"), rim: $("f-rim") };
  const result = $("f-result");

  fill(fields.width, "پهنا", WIDTH_OPTIONS);
  fill(fields.aspect, "فاق", ASPECT_OPTIONS);
  fill(fields.rim, "رینگ", RIM_OPTIONS);

  // یک شنونده برای دکمه‌های «خرید» کارت‌های نتیجه (با event delegation)
  attachCardEvents(result, tires);

  const selection = () => ({ width: fields.width.value, aspect: fields.aspect.value, rim: fields.rim.value });

  function render({ promptWhenEmpty = false } = {}) {
    const sel = selection();
    if (!sel.width && !sel.aspect && !sel.rim) {
      // هیچ انتخابی نیست: با دکمه‌ی «نمایش» راهنما بده، با پاک کردن منوها به حالت اول برگرد
      result.innerHTML = promptWhenEmpty
        ? '<p class="text-sm border border-bk-line p-4 mt-6">حداقل یکی از مقدارها (پهنا، فاق یا رینگ) را انتخاب کنید.</p>'
        : "";
      return;
    }
    const list = tires.filter((t) => matches(t, sel));
    const summary = [sel.width && `پهنا ${sel.width}`, sel.aspect && `فاق ${sel.aspect}`, sel.rim && `رینگ ${sel.rim}`]
      .filter(Boolean)
      .join(" · ");

    result.innerHTML = `
      <div class="mt-8">
        <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
          <h3 class="font-fa text-lg flex items-center gap-x-3"><span class="speed-stripes" aria-hidden="true"></span>نتیجه
            <span class="text-sm font-normal">${escapeHtml(summary)} — ${list.length} محصول</span></h3>
          <button type="button" data-finder-clear class="text-xs hover:underline hover:decoration-bk-red hover:decoration-2 hover:underline-offset-4 underline cursor-pointer">پاک کردن انتخاب‌ها</button>
        </div>
        ${
          list.length
            ? `<div class="grid grid-cols-2 lg:grid-cols-4 gap-3 lg:gap-6">${list.map(productCard).join("")}</div>`
            : '<p class="text-sm border border-bk-line p-4">لاستیکی با این سایز یافت نشد.</p>'
        }
        <a href="./tires.html" class="btn-outline h-11 px-6 text-sm mt-6 inline-flex">مشاهده‌ی همه‌ی لاستیک‌ها و فیلترها</a>
      </div>`;
  }

  form.addEventListener("submit", (e) => {
    e.preventDefault();
    render({ promptWhenEmpty: true });
  });

  // با تغییر هر منو، نتیجه همان لحظه به‌روز می‌شود
  form.addEventListener("change", () => render());

  // پاک کردن: منوها به حالت اول و نتیجه حذف می‌شود (reset خودش رویداد "reset" را هم می‌فرستد)
  form.addEventListener("reset", () => (result.innerHTML = ""));
  result.addEventListener("click", (e) => {
    if (e.target.closest("[data-finder-clear]")) form.reset();
  });
}
