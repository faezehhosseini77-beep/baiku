/*
  api/mappers.js — تبدیل بین شکل داده‌ی API و شکل داده‌ی فعلی فرانت‌اند

  فرانت‌اند (کارت‌ها، specs.js، listing.js) با همان فیلدهای src/data کار می‌کند:
    id, category, name, brand, price, inStock, popular, addedAt, image (عکس اصلی یا عکس نمونه),
    لاستیک: size, width, aspect, rim, tubeType, productionDate, loadIndex, speedRating
    روغن:   oilType, viscosity, api, jaso, base, volume
  و این فیلدهای جدید از API:
    variantId, sku, maxOrderable (سقف قابل سفارش؛ موجودی دقیق هیچ‌وقت نمی‌آید), brandSlug,
    hasPhoto، و در صفحه‌ی محصول images: [{ card, large }] به ترتیب

  نام‌ها: فرانت camelCase و «price-asc»، API snake_case و «price_asc». فقط همین فایل آن‌ها را تبدیل می‌کند.
  این فایل به DOM و fetch وابسته نیست تا با node --test آزموده شود.
*/

import { CATEGORY_SLUGS } from "../categories.js";

/* ---------- نام فیلترها: کلید فرانت ↔ کلید filter[...] در API ---------- */
export const FILTER_KEYS = {
  width: "width",
  aspect: "aspect",
  rim: "rim",
  size: "size",
  tubeType: "tube_type",
  brand: "brand",
  oilType: "engine_type",
  viscosity: "viscosity",
  api: "api",
  jaso: "jaso",
  base: "base",
  volume: "volume",
};

const API_FILTER_KEYS = Object.fromEntries(Object.entries(FILTER_KEYS).map(([front, api]) => [api, front]));

export const toApiFilterKey = (key) => FILTER_KEYS[key] ?? null;
export const fromApiFilterKey = (key) => API_FILTER_KEYS[key] ?? null;

/* ---------- مرتب‌سازی: مقدار <select> فرانت ↔ sort در API ---------- */
export const SORTS = {
  popular: "popular",
  newest: "newest",
  "price-asc": "price_asc",
  "price-desc": "price_desc",
};

const API_SORTS = Object.fromEntries(Object.entries(SORTS).map(([front, api]) => [api, front]));

export const toApiSort = (sort) => SORTS[sort] ?? null;
export const fromApiSort = (sort) => API_SORTS[sort] ?? null;

/* ---------- نوع ↔ slug دسته ---------- */
export const categorySlug = (kindOrSlug) => CATEGORY_SLUGS[kindOrSlug] ?? kindOrSlug;

/* ---------- عکس ---------- */
// عکس نمونه‌ی هر نوع، برای محصولی که هنوز عکس ندارد (و همه‌ی محصولات نمایشی).
// آدرس‌ها ثابت نوشته شده‌اند تا Vite فایل‌ها را در build بشناسد
export const PLACEHOLDER_IMAGES = {
  tire: new URL("../../image/products/tire-placeholder.svg", import.meta.url).href,
  oil: new URL("../../image/products/oil-placeholder.svg", import.meta.url).href,
  part: new URL("../../image/categories/parts.svg", import.meta.url).href,
  accessory: new URL("../../image/categories/accessories.svg", import.meta.url).href,
  other: new URL("../../image/categories/parts.svg", import.meta.url).href,
};

export const imageFor = (kind) => PLACEHOLDER_IMAGES[kind] ?? PLACEHOLDER_IMAGES.tire;

/*
  آدرس عکسی که API داده، فقط اگر شکلش امن باشد: مسیر نسبی همین سایت (/uploads/...)
  یا https. هر چیز دیگر (javascript:، data:، //دامنه‌ی دیگر، خالی) null می‌شود و
  به جای آن عکس نمونه نشان داده می‌شود.
*/
export function safeImageUrl(url) {
  if (typeof url !== "string") return null;
  const value = url.trim();
  if (/^\/(?!\/)[^\s"'<>\\]*$/.test(value)) return value;
  if (/^https:\/\/[^\s"'<>\\]+$/.test(value)) return value;
  return null;
}

/*
  عکس‌های صفحه‌ی محصول به ترتیب API (اولی = عکس اصلی): [{ card, large }]
  عکسی که هیچ‌کدام از دو اندازه‌اش آدرس امن ندارد کنار گذاشته می‌شود؛ اگر یکی نبود، از دیگری استفاده می‌شود.
*/
export function toImages(images) {
  return (Array.isArray(images) ? images : [])
    .map((image) => {
      const card = safeImageUrl(image?.card);
      const large = safeImageUrl(image?.large);
      return card || large ? { card: card ?? large, large: large ?? card } : null;
    })
    .filter(Boolean);
}

/*
  ساخت query string برای GET /products از state صفحه‌ی فهرست.
  state: {
    category?: "tire" | "tires" | ...,
    checks?: { [کلید فرانت]: Set | Array },   // چند مقدار یک فیلتر = «یا»
    min?, max?: number | null,                 // بازه‌ی قیمت (تومان)
    inStockOnly?: boolean,
    query?: string,
    sort?: "popular" | "newest" | "price-asc" | "price-desc",
    page?, perPage?: number,
  }
  کلید فیلتر یا sort ناشناخته خطا می‌دهد (همان چیزی که API هم با ۴۲۲ رد می‌کند).
*/
export function buildProductQuery(state = {}) {
  const params = new URLSearchParams();

  if (state.category) params.set("category", categorySlug(state.category));

  for (const [key, values] of Object.entries(state.checks ?? {})) {
    const list = [...(values ?? [])].map(String).filter((v) => v !== "");
    if (!list.length) continue;

    const apiKey = toApiFilterKey(key);
    if (!apiKey) throw new Error(`Unknown filter key: ${key}`);

    for (const value of [...new Set(list)].sort()) params.append(`filter[${apiKey}][]`, value);
  }

  const q = (state.query ?? "").trim();
  if (q) params.set("q", q);

  if (isAmount(state.min)) params.set("price_min", String(Math.trunc(state.min)));
  if (isAmount(state.max)) params.set("price_max", String(Math.trunc(state.max)));
  if (state.inStockOnly) params.set("in_stock", "1");

  if (state.sort) {
    const sort = toApiSort(state.sort);
    if (!sort) throw new Error(`Unknown sort: ${state.sort}`);
    if (sort !== "popular") params.set("sort", sort);
  }

  if (state.page && state.page > 1) params.set("page", String(state.page));
  if (state.perPage) params.set("per_page", String(state.perPage));

  return params.toString();
}

const isAmount = (n) => typeof n === "number" && Number.isFinite(n) && n >= 0;

/* ---------- مشخصات یک تنوع (لاستیک یا حجم روغن) ---------- */
function variantFields(variant) {
  const tire = variant?.tire;
  const oil = variant?.oil;

  return {
    ...(tire && {
      size: tire.size,
      width: tire.width,
      aspect: tire.aspect_ratio,
      rim: tire.rim_diameter,
      tubeType: tire.tube_type,
      productionDate: tire.production_date ?? null,
      loadIndex: tire.load_index,
      speedRating: tire.speed_rating,
    }),
    ...(oil && { volume: oil.volume }),
  };
}

/* ---------- مشخصات سطح محصول روغن ---------- */
function oilFields(oil) {
  if (!oil) return {};
  return {
    oilType: oil.engine_type,
    viscosity: oil.viscosity,
    api: oil.api_grade,
    jaso: oil.jaso_grade,
    base: oil.base_type,
  };
}

/* ---------- یک تنوع برای انتخاب در صفحه‌ی محصول و سبد ---------- */
export function toVariant(variant) {
  return {
    variantId: variant.id,
    sku: variant.sku,
    label: variant.label ?? (variantSpec(variant) || variant.sku),
    price: variant.price,
    compareAtPrice: variant.compare_at_price,
    inStock: variant.in_stock,
    maxOrderable: variant.max_orderable,
    ...variantFields(variant),
  };
}

/*
  کارت فهرست (ProductListResource) → محصول به شکل فرانت.
  قیمت کارت همان price سرور است (کمترین قیمت تنوع‌های منطبق با فیلترها).
*/
export function toCard(product) {
  const kind = product.kind ?? product.category?.kind ?? null;
  const variant = product.primary_variant ?? null;

  return {
    id: product.slug,
    productId: product.id,
    category: kind,
    demo: product.is_demo,
    name: product.name,
    brand: product.brand?.name ?? null,
    brandSlug: product.brand?.slug ?? null,
    price: product.price ?? variant?.price ?? null,
    inStock: product.in_stock ?? variant?.in_stock ?? false,
    popular: product.is_featured,
    addedAt: product.added_at,
    image: safeImageUrl(product.image) ?? imageFor(kind),
    hasPhoto: safeImageUrl(product.image) !== null,
    variantId: variant?.id ?? null,
    sku: variant?.sku ?? null,
    maxOrderable: variant?.max_orderable ?? 0,
    needsChoice: Boolean(product.in_stock && variant && (variant.price !== (product.price ?? variant.price) || !variant.in_stock)),
    ...variantFields(variant),
    ...oilFields(product.oil),
  };
}

/*
  صفحه‌ی محصول (ProductResource) → همان شکل کارت + توضیحات و تنوع‌ها.
  فیلدهای اصلی از اولین تنوع (به ترتیب نمایش) پر می‌شوند تا specs.js بدون تغییر کار کند.
*/
export function toProduct(product) {
  const variants = (product.variants ?? []).map(toVariant);
  const first = product.variants?.[0] ?? null;

  return {
    ...toCard({ ...product, primary_variant: product.primary_variant ?? first }),
    description: product.description ?? null,
    specs: product.specs ?? null,
    images: toImages(product.images),
    variants,
  };
}

/* ---------- دسته ---------- */
export function toCategory(category) {
  return {
    id: category.id,
    slug: category.slug,
    name: category.name,
    kind: category.kind,
    kindLabel: category.kind_label,
    children: (category.children ?? []).map(toCategory),
  };
}

/*
  گزینه‌های فیلتر (GET /categories/{slug}/filters) → گروه‌ها با کلید فرانت.
  value همان مقداری است که API در filter[...] می‌پذیرد و باید بدون تغییر برگردانده شود.
*/
export function toFilterOptions(data) {
  return {
    category: toCategory(data.category),
    total: data.total,
    inStock: data.in_stock,
    price: { min: data.price?.min ?? null, max: data.price?.max ?? null },
    groups: (data.groups ?? []).map((group) => ({
      key: fromApiFilterKey(group.key) ?? group.key,
      apiKey: group.key,
      label: group.label,
      values: group.values.map((v) => ({ value: String(v.value), label: v.label, count: v.count })),
    })),
  };
}

/* ---------- سبد: پاسخ POST /cart/quote (مرحله‌ی ۷) ---------- */

// سایز همراه تاریخ تولید، اگر ثبت شده باشد: «90/90-17 — تولید ۱۴۰۴/۰۵»
export const withDate = (spec, date) => (date ? `${spec} — تولید ${date}` : spec);

// متن کوتاه مشخصات یک تنوع برای سبد: سایز لاستیک (و تاریخ تولیدش)، حجم روغن، یا برچسب
export function variantSpec(variant) {
  const tire = variant?.tire;
  if (tire) return withDate(tire.size, tire.production_date);
  return variant?.oil?.volume ?? variant?.label ?? "";
}

/*
  یک سطر quote → { variantId, status, statusLabel, requestedQuantity, quantity, buyable,
                   unitPrice, lineTotal, slug, name, kind, demo, image, spec, maxOrderable }
  سطر unavailable از سرور هیچ اطلاعاتی از محصول ندارد؛ نام و عکس آن را سبد از حافظه‌ی خودش می‌گذارد.
*/
export function toQuoteLine(line) {
  const product = line.product ?? null;
  const variant = line.variant ?? null;
  const kind = product?.kind ?? null;
  const photo = safeImageUrl(product?.image);

  return {
    variantId: line.variant_id,
    status: line.status,
    statusLabel: line.status_label ?? "",
    requestedQuantity: line.requested_quantity,
    quantity: line.quantity,
    buyable: line.quantity > 0,
    unitPrice: line.unit_price ?? null,
    lineTotal: line.line_total ?? 0,
    slug: product?.slug ?? null,
    name: product?.name ?? null,
    kind,
    demo: product?.is_demo ?? false,
    image: product ? (photo ?? imageFor(kind)) : null,
    spec: variantSpec(variant),
    maxOrderable: variant?.max_orderable ?? 0,
  };
}

// گزینه‌های ارسال همین شهر (بدون استان و شهر: خالی) و گزینه‌ی انتخاب‌شده
function toShippingOption(option) {
  return { method: option.method, label: option.label, collect: Boolean(option.collect), cost: option.cost };
}

export function toQuote(data) {
  const shippingOptions = (data.shipping_options ?? []).map(toShippingOption);
  return {
    lines: (data.items ?? []).map(toQuoteLine),
    subtotal: data.subtotal,
    shippingOptions,
    shipping: shippingOptions.find((option) => option.method === data.shipping_method) ?? null,
    shippingTotal: data.shipping_total ?? null, // null: هنوز روش ارسال انتخاب نشده
    discountTotal: data.discount_total,
    grandTotal: data.grand_total,
    orderable: Boolean(data.orderable),
    hasChanges: Boolean(data.has_changes),
  };
}

/* ---------- سفارش: پاسخ /orders (مرحله‌ی ۷) ---------- */
export function toOrder(data) {
  return {
    number: data.order_number,
    status: data.status,
    statusLabel: data.status_label,
    paymentMethod: data.payment_method,
    paymentMethodLabel: data.payment_method_label,
    grandTotal: data.grand_total,
    itemsCount: data.items_count ?? null,
    placedAt: data.placed_at,
    canPay: Boolean(data.can_pay),
    paySecondsLeft: data.payment_seconds_left ?? null,
    paidAt: data.paid_at ?? null,
    lastPayment: data.last_payment
      ? { status: data.last_payment.status, label: data.last_payment.status_label, message: data.last_payment.message, refId: data.last_payment.ref_id ?? null }
      : null,
    subtotal: data.subtotal ?? null,
    shipping: data.shipping ? { method: data.shipping.method, label: data.shipping.label, collect: Boolean(data.shipping.collect) } : null,
    shippingTotal: data.shipping_total ?? null,
    discountTotal: data.discount_total ?? null,
    recipient: data.recipient ?? null,
    note: data.customer_note ?? null,
    items: (data.items ?? []).map((item) => ({
      name: item.product_name,
      label: item.variant_label,
      sku: item.sku,
      spec: variantSpec({ ...item.specs, label: item.variant_label }),
      specs: item.specs ?? null,
      unitPrice: item.unit_price,
      quantity: item.quantity,
      lineTotal: item.line_total,
    })),
  };
}
