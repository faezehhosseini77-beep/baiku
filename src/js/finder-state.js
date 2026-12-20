/*
  finder-state.js — منطق یابنده‌ی سایز بدون DOM (با node --test آزموده می‌شود)

  گزینه‌های منوها ثابت‌اند (نه از کاتالوگ)، تا کاربر سایز موتورش را حتی اگر فعلاً
  موجود نباشد انتخاب کند و پاسخ صادقانه‌ی «پیدا نشد» بگیرد. نتیجه همیشه از API می‌آید.

  سایزهای متریک و اینچی:
    - متریک مثل 100/80-17 : width=100، aspect=80، rim=17
    - اینچی مثل 2.75-17   : width=2.75، بدون فاق
  API فاق را فقط روی سایزهای متریک تطبیق می‌دهد، پس با انتخاب فاق، سایز اینچی هیچ‌وقت نمی‌آید.
*/
import { stateToUrl, emptyState } from "./listing-state.js";
import { page } from "./links.js";

export const WIDTH_OPTIONS = [
  "70", "80", "90", "100", "110", "120",
  "130", "140", "150", "160", "170", "180",
  "190", "200", "2.50", "2.75", "3.00", "3.25",
  "3.50", "4.00", "4.10", "4.50", "4.60", "5.00",
];
export const ASPECT_OPTIONS = ["50", "55", "60", "65", "70", "80", "90", "100"];
export const RIM_OPTIONS = ["10", "11", "12", "13", "14", "15", "16", "17", "18", "19", "21"];

// تعداد کارت نتیجه؛ بقیه با لینک «مشاهده‌ی همه» در صفحه‌ی لاستیک
export const FINDER_PER_PAGE = 8;

const ALLOWED = { width: WIDTH_OPTIONS, aspect: ASPECT_OPTIONS, rim: RIM_OPTIONS };

// فقط مقدارهای فهرست ثابت پذیرفته می‌شوند (مقدار دست‌کاری‌شده‌ی select نادیده گرفته می‌شود)
export function cleanSelection(sel) {
  const out = {};
  for (const key of ["width", "aspect", "rim"]) {
    const v = String(sel?.[key] ?? "").trim();
    if (v && ALLOWED[key].includes(v)) out[key] = v;
  }
  return out;
}

export const isEmpty = (sel) => Object.keys(cleanSelection(sel)).length === 0;

// انتخاب → state صفحه‌ی لیست (همان چیزی که fetchProducts و آدرس tires.html می‌فهمند)
export function finderState(sel) {
  const clean = cleanSelection(sel);
  const checks = Object.fromEntries(Object.entries(clean).map(([k, v]) => [k, new Set([v])]));
  return { ...emptyState(), checks };
}

// لینک «مشاهده‌ی همه» با همان فیلترها در صفحه‌ی لاستیک
export function listingHref(sel) {
  const query = stateToUrl(finderState(sel));
  return page(`tires.html${query ? `?${query}` : ""}`);
}

export function summaryText(sel) {
  const c = cleanSelection(sel);
  return [c.width && `پهنا ${c.width}`, c.aspect && `فاق ${c.aspect}`, c.rim && `رینگ ${c.rim}`].filter(Boolean).join(" · ");
}
