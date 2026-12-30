// فقط برای صفحه‌ی روغن‌ها (oils.html)
import "./common.js"; // منو، جستجوی هدر، سبد خرید و ورود
import { initListing } from "./listing.js";

// فیلترهای روغن (توضیح فیلدها در tires-page.js)
// extra: مقداری که همیشه در فیلتر دیده شود، حتی اگر فعلاً محصولی با آن نباشد
const groups = [
  { key: "oilType", ltr: true },
  { key: "viscosity", ltr: true },
  { key: "api", ltr: true },
  { key: "jaso", ltr: true },
  { key: "base" },
  { key: "volume", ltr: true, extra: ["1.3L"] },
];

initListing({ kind: "oil", groups });
