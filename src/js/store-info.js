/*
  store-info.js — اطلاعات رسمی فروشگاه از یک جا (فوتر و «تحویل حضوری» در تسویه‌حساب)

  اگر چیزی عوض شد، همین متن‌ها در contact.html و terms.html (و شماره در privacy.html) هم هست؛
  تست tests/frontend/store-info.test.js نمی‌گذارد با هم فرق کنند.
*/
export const STORE = {
  name: "BAIKU (بایکو)",
  phone: "09122495651",
  phoneHref: "tel:+989122495651",
  // شماره‌های دکمه‌ی پشتیبانی به همین ترتیب (support.js)؛ اولی همان phone بالاست
  supportPhones: [
    { label: "09122495651", href: "tel:+989122495651" },
    { label: "09122451258", href: "tel:+989122451258" },
  ],
  address: "تهران، کارگر شمالی، بعد از چهارراه فاطمی، خیابان فکوری، خیابان صالحی، کوچه دانش ثانی، پلاک ۲",
  hours: "شنبه تا چهارشنبه ۹ تا ۲۰، پنج‌شنبه ۹ تا ۱۶",
};

export const PICKUP_METHOD = "pickup"; // App\Enums\ShippingMethod::Pickup

/*
  ================= جای کد اینماد =================
  کد HTML نماد (تگ <a> با <img> داخلش) را از پنل اینماد کپی کنید و بین دو علامت ` بگذارید،
  بعد npm run build:site. تا وقتی خالی است، در فوتر هیچ جای خالی‌ای دیده نمی‌شود.
*/
export const ENAMAD_HTML = ``;
