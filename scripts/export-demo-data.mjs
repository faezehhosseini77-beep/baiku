#!/usr/bin/env node
/*
  export-demo-data.mjs — خروجی گرفتن از داده‌ی نمایشی فرانت‌اند برای seeder بک‌اند

  src/data/tires.js و src/data/oils.js را می‌خواند و همان رکوردها را (بدون فیلد image
  که آدرس فایل فرانت‌اند است) در backend/database/seeders/data/*.json می‌نویسد.
  CatalogSeeder فقط از روی همین JSONها کار می‌کند.

  اجرا از ریشه‌ی پروژه:  node scripts/export-demo-data.mjs
  خروجی قطعی است: اجرای دوباره روی همان داده، فایل‌های یکسان می‌سازد.
*/
import { mkdirSync, writeFileSync } from "node:fs";
import { fileURLToPath } from "node:url";
import { tires } from "../src/data/tires.js";
import { oils } from "../src/data/oils.js";

const outDir = fileURLToPath(new URL("../backend/database/seeders/data/", import.meta.url));

const datasets = [
  { file: "tires.json", items: tires, category: "tire" },
  { file: "oils.json", items: oils, category: "oil" },
];

// image فقط برای فرانت‌اند معنی دارد؛ بقیه‌ی فیلدها دست‌نخورده منتقل می‌شوند.
const toRecord = ({ image, ...rest }) => rest;

const seenIds = new Set();

for (const { file, items, category } of datasets) {
  for (const item of items) {
    if (item.category !== category) {
      throw new Error(`${item.id}: category "${item.category}" is not "${category}"`);
    }
    if (seenIds.has(item.id)) {
      throw new Error(`duplicate id: ${item.id}`);
    }
    seenIds.add(item.id);
  }
}

mkdirSync(outDir, { recursive: true });

for (const { file, items } of datasets) {
  writeFileSync(outDir + file, JSON.stringify(items.map(toRecord), null, 2) + "\n");
  console.log(`${file}: ${items.length} items`);
}
