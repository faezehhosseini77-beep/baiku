// فقط برای صفحه‌ی لاستیک (tires.html)
import "./common.js"; // منو، جستجوی هدر، سبد خرید و ورود
import { initListing } from "./listing.js";

/*
  فیلترهای لاستیک، به همین ترتیب در صفحه. مقدارها، تعدادها و عنوان‌ها از API می‌آیند؛
  برای نمایش یک فیلتر دیگر (مثلاً loadIndex) فقط یک خط اضافه کنید:
    key : کلید فیلتر در فرانت (api/mappers.js آن را به کلید API تبدیل می‌کند)
    ltr : true برای مقادیر فنی انگلیسی تا برعکس نشوند
*/
const groups = [
  { key: "width", ltr: true },
  { key: "aspect", ltr: true },
  { key: "rim", ltr: true },
  { key: "size", ltr: true },
  { key: "tubeType" },
  { key: "brand" },
];

initListing({ kind: "tire", groups });
