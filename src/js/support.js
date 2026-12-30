/*
  support.js — دکمه‌ی شناور پشتیبانی (پایین، سمت راست) و پنجره‌ی کوچک شماره‌ها

  شماره‌ها و ترتیبشان در store-info.js است. هر دکمه‌ای با data-open-support (مثل «تماس بگیرید»
  روی کالای بدون موجودی) همین پنجره را باز می‌کند.
  z-20: زیر هدر، کشوی سبد، منوی موبایل و پنجره‌ی ورود می‌ماند.
*/
import { STORE } from "./store-info.js";

const phoneIcon = (size) =>
  `<svg width="${size}" height="${size}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8.1 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.8.7a2 2 0 0 1 1.7 2z"/></svg>`;

const root = document.createElement("div");
root.id = "support";
root.className = "fixed z-20 right-4 sm:right-6 bottom-[max(1rem,env(safe-area-inset-bottom))] sm:bottom-6 flex flex-col items-start gap-y-3";
root.innerHTML = `
  <div id="support-panel" role="dialog" aria-labelledby="support-title" class="hidden w-64 max-w-[calc(100vw-2rem)] bg-bk-white border border-bk-line border-t-4 border-t-bk-red shadow-2xl p-4">
    <div class="flex items-center justify-between mb-1">
      <p id="support-title" class="font-bold text-sm">تماس با پشتیبانی</p>
      <button type="button" data-support-close class="w-8 h-8 -ml-2 text-lg leading-none cursor-pointer" aria-label="بستن">✕</button>
    </div>
    <p class="text-[11px] leading-5 mb-3">${STORE.hours}</p>
    <ul class="space-y-2">
      ${STORE.supportPhones
        .map(
          ({ label, href }) => `
        <li><a href="${href}" class="flex items-center justify-between h-12 px-3 border border-bk-line font-bold hover:bg-bk-red hover:text-white hover:border-bk-red transition"><span class="ltr-text">${label}</span>${phoneIcon(18)}</a></li>`
        )
        .join("")}
    </ul>
  </div>
  <button type="button" id="support-toggle" aria-expanded="false" aria-controls="support-panel" aria-label="تماس با پشتیبانی"
    class="w-14 h-14 rounded-full bg-bk-red text-white shadow-xl flex items-center justify-center cursor-pointer hover:bg-bk-red-dark transition">${phoneIcon(24)}</button>`;
document.body.appendChild(root);

const panel = root.querySelector("#support-panel");
const toggle = root.querySelector("#support-toggle");
let opener = toggle; // تمرکز بعد از بستن به همان دکمه برمی‌گردد

function setOpen(open, from = toggle) {
  if (open) opener = from;
  panel.classList.toggle("hidden", !open);
  toggle.setAttribute("aria-expanded", String(open));
  if (open) panel.querySelector("a").focus({ preventScroll: true });
}
const isOpen = () => !panel.classList.contains("hidden");

toggle.addEventListener("click", () => setOpen(!isOpen()));
root.querySelector("[data-support-close]").addEventListener("click", () => {
  setOpen(false);
  toggle.focus();
});
document.addEventListener("click", (e) => {
  const button = e.target.closest("[data-open-support]");
  if (button) setOpen(true, button);
  else if (isOpen() && !root.contains(e.target)) setOpen(false);
});
document.addEventListener("keydown", (e) => {
  if (e.key !== "Escape" || !isOpen()) return;
  setOpen(false);
  if (opener.isConnected) opener.focus();
});
