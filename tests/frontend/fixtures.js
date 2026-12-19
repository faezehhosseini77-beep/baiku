/*
  API-shaped JSON built from the demo data in src/data, field for field the way
  the Laravel resources send it (ProductListResource, ProductResource,
  VariantResource). Used to check that the mappers give the frontend back exactly
  the objects it uses today.
*/
const POSITION = { front: "جلو", rear: "عقب" };
const TUBE = { tube: "تیوب‌دار", tubeless: "بدون تیوب" };
const OIL_BASE = { mineral: "معدنی", "semi-synthetic": "نیمه‌سنتتیک", synthetic: "تمام‌سنتتیک" };
const BRAND_SLUGS = { "برند نمونه الف": "demo-brand-1", "برند نمونه ب": "demo-brand-2", "برند نمونه ج": "demo-brand-3" };
const CATEGORY = {
  tire: { id: 1, slug: "tires", name: "لاستیک", kind: "tire", kind_label: "لاستیک", sort_order: 1 },
  oil: { id: 2, slug: "oils", name: "روغن", kind: "oil", kind_label: "روغن", sort_order: 2 },
};

const sku = (id) => id.replace(/^(tire|oil)-demo-(\d+)$/, (_, kind, n) => `DEMO-${kind.toUpperCase()}-${n}`);
const number = (id) => Number(id.split("-").pop());

export function apiVariant(item) {
  const variant = {
    id: (item.category === "tire" ? 100 : 200) + number(item.id),
    sku: sku(item.id),
    label: item.category === "tire" ? item.size : item.volume,
    price: item.price,
    compare_at_price: null,
    in_stock: item.inStock,
    max_orderable: item.inStock ? 10 : 0,
  };

  if (item.category === "tire") {
    variant.tire = {
      size: item.size,
      width: item.width,
      aspect_ratio: item.aspect,
      rim_diameter: item.rim,
      position: item.position,
      position_label: POSITION[item.position],
      tube_type: item.tubeType,
      tube_type_label: TUBE[item.tubeType],
      load_index: item.loadIndex,
      speed_rating: item.speedRating,
    };
  } else {
    variant.oil = { volume_ml: Math.round(parseFloat(item.volume) * 1000), volume: item.volume };
  }

  return variant;
}

export function apiOil(item) {
  return {
    engine_type: item.oilType,
    engine_type_label: item.oilType,
    viscosity: item.viscosity,
    api_grade: item.api,
    jaso_grade: item.jaso,
    base_type: item.base,
    base_type_label: OIL_BASE[item.base],
  };
}

// ProductListResource; withOil adds the product-level oil spec (planned for list cards in 4-3)
export function apiCard(item, { withOil = true } = {}) {
  const card = {
    id: (item.category === "tire" ? 10 : 20) + number(item.id),
    slug: item.id,
    name: item.name,
    kind: item.category,
    category: CATEGORY[item.category],
    brand: item.brand ? { id: 1, slug: BRAND_SLUGS[item.brand], name: item.brand } : null,
    price: item.price,
    in_stock: item.inStock,
    is_featured: item.popular,
    is_demo: item.demo,
    added_at: item.addedAt,
    image: null, // demo products have no photos yet (step 6-4)
    primary_variant: apiVariant(item),
  };

  if (item.category === "oil" && withOil) card.oil = apiOil(item);

  return card;
}

// ProductResource: card fields without primary_variant, plus description, specs, oil and variants
export function apiProduct(item, extraVariants = []) {
  const { primary_variant: variant, ...card } = apiCard(item, { withOil: false });

  return {
    ...card,
    description: null,
    specs: null,
    images: [],
    ...(item.category === "oil" && { oil: apiOil(item) }),
    variants: [variant, ...extraVariants],
  };
}

// The fields the frontend reads from a demo product (everything except the image URL and sales)
export function frontendFields(item) {
  const { image, sales, compatibleBikes, ...rest } = item;
  return rest;
}
