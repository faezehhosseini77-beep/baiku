/*
  categories.js — دسته‌های سایت از یک جا: منو، فوتر، صفحه‌های فهرست، جستجو و مسیر صفحه‌ی محصول
  (بدون DOM، با node --test آزموده می‌شود)

  slug هر دسته و زیردسته باید با «نامک» همان دسته در پنل یکی باشد؛ نام زیردسته‌های روغن را
  مهاجرت 2027_01_01_100001_add_others_and_oil_subcategories می‌سازد.
*/
import { page } from "./links.js";

// آدرس فهرست یک زیردسته: oils.html?category=engine-oils
const child = (file, slug, label) => ({ slug, label, href: page(`${file}?category=${slug}`) });

export const CATEGORIES = [
  { kind: "tire", slug: "tires", label: "لاستیک", href: page("tires.html"), mark: "輪" },
  {
    kind: "oil",
    slug: "oils",
    label: "روغن‌ها",
    href: page("oils.html"),
    mark: "油",
    allLabel: "همه‌ی روغن‌ها",
    children: [child("oils.html", "engine-oils", "روغن موتور"), child("oils.html", "gear-oils", "روغن گیربکس")],
  },
  { kind: "part", slug: "parts", label: "قطعات یدکی موتور", href: page("parts.html"), mark: "部" },
  { kind: "accessory", slug: "accessories", label: "اکسسوری", href: page("accessories.html"), mark: "装" },
  { kind: "other", slug: "others", label: "سایر کالاها", href: page("others.html"), mark: "他" },
];

const byKind = (pick) => Object.fromEntries(CATEGORIES.map((c) => [c.kind, pick(c)]));

// نوع کالا → slug، آدرس صفحه‌ی فهرست و نام دسته
export const CATEGORY_SLUGS = byKind((c) => c.slug);
export const CATEGORY_PAGES = byKind((c) => c.href);
export const CATEGORY_LABELS = byKind((c) => c.label);

// زیردسته‌ای که در آدرس صفحه آمده، یا null (همه‌ی کالاهای دسته؛ مقدار ناشناخته هم همین است)
export function subcategoryFromUrl(search, kind) {
  const slug = new URLSearchParams(search).get("category");
  return CATEGORIES.find((c) => c.kind === kind)?.children?.find((c) => c.slug === slug) ?? null;
}
