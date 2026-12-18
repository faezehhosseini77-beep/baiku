// فقط برای صفحه‌ی اصلی (index.html)
import "./common.js"; // منو، جستجوی هدر، سبد خرید و ورود
import { fetchProducts } from "./api.js";
import { productCard, attachCardEvents } from "./product-card.js";
import { initFinder } from "./finder.js";
import { enhanceSelects } from "./select-menu.js";
import { mountLoader, skeletonCards } from "./ui/states.js";

/* ---------- پرفروش‌ها: GET /products?sort=popular&per_page=8 ---------- */
export const BESTSELLERS = 8;

const grid = document.getElementById("popular-products");
const popular = [];

attachCardEvents(grid, popular); // دکمه‌ی «خرید» کارت‌ها

mountLoader(grid, {
  load: (signal) => fetchProducts({ sort: "popular", perPage: BESTSELLERS }, { signal }),
  skeleton: () => skeletonCards(4),
  render({ items }) {
    popular.length = 0;
    popular.push(...items);
    return items.length
      ? items.map(productCard).join("")
      : '<p class="col-span-full text-sm text-bk-muted border border-bk-line p-4">فعلاً محصولی برای نمایش نیست.</p>';
  },
}).start();

/* ---------- یابنده‌ی سایز لاستیک ---------- */
initFinder();
// منوی کشویی همان سه select: زیر فیلد باز می‌شود
enhanceSelects(document.querySelectorAll("#finder-form select"));
