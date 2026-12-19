/*
  session.js — یک کلاینت مشترک برای همه‌ی درخواست‌های کوکی‌دار صفحه (ورود، سبد، سفارش)
  تا کوکی CSRF فقط یک بار در هر صفحه گرفته شود.
*/
import { createAuthClient } from "./auth.js";

export const session = createAuthClient();
