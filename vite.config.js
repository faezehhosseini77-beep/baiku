import { defineConfig } from 'vite'
import { fileURLToPath } from 'node:url'

const page = (name) => fileURLToPath(new URL(name, import.meta.url))

// API لاراول در توسعه: php artisan serve (پیش‌فرض http://127.0.0.1:8000).
// Vite درخواست‌های /api، /sanctum (کوکی CSRF ورود) و /uploads (عکس‌های WebP محصولات
// که API با آدرس نسبی می‌دهد) را به همان سرور می‌فرستد،
// پس مرورگر فقط با یک origin کار می‌کند، کوکی‌ها host-only می‌مانند و CORS لازم نیست.
// برای سرور دیگر: VITE_API_PROXY=http://127.0.0.1:8001 npm run dev
const apiProxy = process.env.VITE_API_PROXY || 'http://127.0.0.1:8000'

export default defineConfig({
  // اسم مخزن در گیت‌هاب (آدرس سایت: https://USERNAME.github.io/baiku/)
  // اگر روی GitHub Pages منتشر نمی‌کنید می‌توانید این خط را بردارید
  base: '/baiku/',
  server: {
    proxy: {
      '/api': { target: apiProxy, changeOrigin: true },
      '/sanctum': { target: apiProxy, changeOrigin: true },
      '/uploads': { target: apiProxy, changeOrigin: true },
    },
  },
  build: {
    rollupOptions: {
      // Vite به‌صورت پیش‌فرض فقط index.html را می‌سازد؛
      // هر صفحه‌ی جدیدی که در مراحل بعد اضافه می‌شود باید اینجا هم ثبت شود
      input: {
        main: page('index.html'),
        tires: page('tires.html'),
        oils: page('oils.html'),
        product: page('product.html'),
        checkout: page('checkout.html'),
        account: page('account.html'),
        paymentResult: page('payment-result.html'),
        guide: page('guide.html'),
        parts: page('parts.html'),
        accessories: page('accessories.html'),
      },
    },
  },
})
