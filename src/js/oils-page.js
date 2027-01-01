// فقط برای صفحه‌ی روغن‌ها (oils.html)
import "./common.js"; // منو، جستجوی هدر، سبد خرید و ورود
import { subcategoryFromUrl } from "./categories.js";
import { page } from "./links.js";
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

// زیردسته از آدرس (oils.html?category=engine-oils): عنوان و مسیر صفحه هم همان می‌شود
const subcategory = subcategoryFromUrl(location.search, "oil");
if (subcategory) {
  document.title = `خرید ${subcategory.label} موتورسیکلت | بایکو BAIKU`;
  document.getElementById("page-title").textContent = subcategory.label;
  const crumb = document.getElementById("page-crumb");
  crumb.insertAdjacentHTML("beforebegin", `<a href="${page("oils.html")}" class="hover:underline hover:decoration-bk-red hover:decoration-2 hover:underline-offset-4 transition">${crumb.textContent}</a><span class="mx-2">/</span>`);
  crumb.textContent = subcategory.label;
}

initListing({ kind: "oil", groups, subcategory: subcategory?.slug });
