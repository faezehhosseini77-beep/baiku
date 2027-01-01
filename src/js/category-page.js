// صفحه‌های قطعات یدکی، اکسسوری و سایر کالاها (parts.html، accessories.html و others.html)
import "./common.js"; // منو، جستجوی هدر، سبد خرید و ورود
import { initListing } from "./listing.js";

// این دسته‌ها مشخصات فنی ثابت ندارند؛ فقط برند، قیمت و موجودی فیلتر می‌شود
initListing({ kind: document.body.dataset.kind, groups: [{ key: "brand" }] });
