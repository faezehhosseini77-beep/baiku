/*
  shop-api.js — سبد و سفارش (مرحله‌ی ۷) روی کلاینت کوکی‌دار (auth.js)

  همه‌ی POSTها کوکی CSRF و X-XSRF-TOKEN دارند (کلاینت خودش می‌گیرد). خروجی‌ها از قبل با
  mappers.js به شکل فرانت درآمده‌اند. client قابل تزریق است تا در node --test آزموده شود.
*/
import { quoteItems } from "./cart-store.js";
import { toOrder, toQuote } from "./api/mappers.js";

export function createShopApi(client) {
  return {
    // سبد → قیمت، موجودی و جمع‌های سرور؛ shipping (shippingQuery) گزینه‌های ارسال شهر را هم می‌آورد
    async quote(items, shipping = {}) {
      const body = await client.post("/cart/quote", { items: quoteItems(items), ...shipping });
      return toQuote(body.data);
    },

    // ثبت سفارش؛ ۴۰۹ به‌صورت ApiError با kind = "conflict" و quote تازه در data می‌آید
    async placeOrder(body, idempotencyKey) {
      const response = await client.post("/orders", body, { "Idempotency-Key": idempotencyKey });
      return toOrder(response.data);
    },

    // شروع پرداخت (مرحله‌ی ۱۰): { url, method, fields } درگاه؛ ۴۰۹ اگر سفارش دیگر قابل پرداخت نیست
    async pay(number) {
      return (await client.post(`/orders/${encodeURIComponent(number)}/pay`)).data;
    },

    // سفارش‌های کاربر (صفحه‌ی حساب، ۷-۵)
    async orders(page = 1) {
      const body = await client.get("/orders", page > 1 ? { page } : "");
      return { items: body.data.map(toOrder), page: body.meta.current_page, lastPage: body.meta.last_page, total: body.meta.total };
    },

    async order(number) {
      const body = await client.get(`/orders/${encodeURIComponent(number)}`);
      return toOrder(body.data);
    },
  };
}
