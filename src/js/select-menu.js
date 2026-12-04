/*
  select-menu.js — منوی کشویی زیبا برای <select>های فیلتر سایز لاستیک (صفحه‌ی اصلی)

  چرا لازم است؟
    پنجره‌ی باز شدنِ یک <select> معمولی را خود مرورگر/سیستم‌عامل می‌کشد؛ نه جهت بازشدنش (بالا یا پایین)
    با CSS قابل کنترل است و نه ظاهرش. برای همین همان <select> را نگه می‌داریم (منبع اصلی مقدار)
    و فقط نمایش و باز شدنش را عوض می‌کنیم:

    - <select> اصلی پنهان می‌شود ولی در صفحه می‌ماند. هر انتخاب روی آن ثبت و رویدادهای input و change
      را مثل قبل می‌فرستد، پس finder.js (منطق فیلتر) هیچ تغییری نکرده است.
    - منو همیشه «زیر» فیلد باز می‌شود. خود منو به body منتقل می‌شود تا بخش overflow-hidden صفحه آن را نبرد
      و اگر پایین صفحه جا نباشد، صفحه به اندازه‌ی لازم اسکرول می‌شود.
    - کیبورد: ↑ ↓ Home End Enter Space Esc Tab و تایپ عدد (مثلاً «9» برای رفتن به 90) پشتیبانی می‌شود.

  استفاده:  enhanceSelects(document.querySelectorAll("#finder-form select"))
  ظاهر منو در src/css/main.css (بخش «منوی کشویی سفارشی») است.
*/
import { escapeHtml } from "./utils.js";

const GAP = 6; // فاصله‌ی منو تا فیلد (px)
const HEADER_SAFE = 96; // هنگام اسکرول خودکار، فیلد زیر هدر چسبان نرود (px)
const FULL_ROWS = 10; // تا این تعداد ردیف (شامل گزینه‌ی خالیِ «همه») منو کامل و بدون اسکرول باز می‌شود
const PEEK_ROW = 9; // اگر ردیف‌ها بیشتر بودند: ۹ ردیف کامل + نیمه‌ی ردیفِ بعدی دیده می‌شود تا ادامه‌ی لیست معلوم باشد
const FADE = 28; // ارتفاع محوشدگی پایین منو (px)؛ باید با --bk-menu-fade در main.css یکی باشد
const EDGE = 12; // حداقل فاصله‌ی انتهای منو تا پایین صفحه (px)
const MIN_HEIGHT = 140; // کمترین ارتفاع منو در فضای خیلی کم (px)

const CHEVRON =
  '<svg class="bk-select-btn__chevron" viewBox="0 0 20 20" width="16" height="16" aria-hidden="true"><path d="M5 7.5l5 5 5-5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';
const CHECK =
  '<svg class="bk-menu__check" viewBox="0 0 20 20" width="16" height="16" aria-hidden="true"><path d="M4.5 10.5l3.5 3.5 7.5-8" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>';

let uid = 0;
let closeCurrent = null; // همزمان فقط یک منو باز است

export function enhanceSelects(selects) {
  selects.forEach(enhanceSelect);
}

function enhanceSelect(select) {
  if (select.dataset.enhanced) return;
  select.dataset.enhanced = "true";

  const id = `bk-menu-${++uid}`;
  const label = select.closest("label");
  // عنوان فیلد برای صفحه‌خوان‌ها (بدون متن گزینه‌های select)
  const labelText = (() => {
    if (!label) return select.getAttribute("aria-label") || "";
    const clone = label.cloneNode(true);
    clone.querySelectorAll("select").forEach((s) => s.remove());
    return clone.textContent.replace(/\s+/g, " ").trim();
  })();

  /* ---------- دکمه‌ی نمایش مقدار (جایگزین ظاهری select) ---------- */
  const button = document.createElement("button");
  button.type = "button";
  button.className = "bk-select bk-select-btn w-full";
  button.setAttribute("role", "combobox");
  button.setAttribute("aria-haspopup", "listbox");
  button.setAttribute("aria-expanded", "false");
  button.setAttribute("aria-controls", id);
  button.innerHTML = `<span class="bk-select-btn__value"></span>${CHEVRON}`;
  const valueEl = button.firstElementChild;

  select.classList.add("bk-select--native");
  select.tabIndex = -1;
  select.setAttribute("aria-hidden", "true");
  select.after(button);

  /* ---------- پنجره‌ی گزینه‌ها ---------- */
  const menu = document.createElement("div");
  menu.id = id;
  menu.className = "bk-menu";
  menu.setAttribute("role", "listbox");
  if (labelText) menu.setAttribute("aria-label", labelText);
  document.body.appendChild(menu);

  let active = -1;
  let typed = "";
  let typedTimer = 0;
  const isOpen = () => menu.dataset.open === "true";

  function syncValue() {
    const opt = select.options[select.selectedIndex];
    const text = opt ? opt.textContent : "";
    valueEl.textContent = text;
    button.setAttribute("aria-label", labelText ? `${labelText}: ${text}` : text);
  }

  function render() {
    menu.innerHTML = [...select.options]
      .map(
        (o, i) =>
          `<div role="option" id="${id}-${i}" class="bk-menu__option" data-index="${i}" aria-selected="${i === select.selectedIndex}"${
            o.value === "" ? ' data-placeholder="true"' : ""
          }><span class="bk-menu__text">${escapeHtml(o.textContent)}</span>${CHECK}</div>`
      )
      .join("");
  }

  function setActive(i, { scroll = true } = {}) {
    const items = menu.children;
    if (!items.length) return;
    active = Math.max(0, Math.min(items.length - 1, i));
    for (const el of items) el.removeAttribute("data-active");
    const el = items[active];
    el.setAttribute("data-active", "true");
    button.setAttribute("aria-activedescendant", el.id);
    if (scroll) {
      const top = el.offsetTop;
      const bottom = top + el.offsetHeight;
      // پایین منو یک محوشدگی هست؛ گزینه‌ی فعال نباید زیر آن بماند
      if (top < menu.scrollTop) menu.scrollTop = top - 6;
      else if (bottom > menu.scrollTop + menu.clientHeight - FADE) menu.scrollTop = bottom - menu.clientHeight + FADE;
      updateMore();
    }
  }

  // نشانه‌ی «ادامه‌ی لیست»: تا وقتی گزینه‌ای زیر دید مانده، data-more روشن است (CSS محوشدگی را نشان می‌دهد)
  function updateMore() {
    const more = menu.scrollHeight - menu.scrollTop - menu.clientHeight > 4;
    if (more) menu.dataset.more = "true";
    else delete menu.dataset.more;
  }

  // منو را دقیقاً زیر فیلد و هم‌عرض آن می‌گذارد (مختصات سند، پس با اسکرول صفحه جابه‌جا نمی‌شود)
  function position() {
    const r = button.getBoundingClientRect();
    menu.style.width = `${r.width}px`;
    menu.style.left = `${r.left + window.scrollX}px`;
    menu.style.top = `${r.bottom + window.scrollY + GAP}px`;
  }

  // ارتفاع مطلوب منو:
  //  - تا FULL_ROWS گزینه: همه‌ی گزینه‌ها کامل (بدون اسکرول)
  //  - بیشتر: PEEK_ROW ردیف کامل + نیمی از ردیف بعدی، تا هم اسکرول‌پذیری معلوم باشد هم ارتفاع ثابت بماند
  function rowsHeight() {
    menu.style.maxHeight = "none";
    const rows = menu.children;
    if (!rows.length) return 0;
    const borders = menu.offsetHeight - menu.clientHeight;
    if (rows.length <= FULL_ROWS) {
      const last = rows[rows.length - 1];
      return last.offsetTop + last.offsetHeight + parseFloat(getComputedStyle(menu).paddingBottom) + borders;
    }
    const peek = rows[PEEK_ROW];
    return peek.offsetTop + peek.offsetHeight / 2 + borders;
  }

  // ارتفاع منو = مقدار مطلوب (rowsHeight)، ولی نه بیشتر از فضای زیر فیلد (با احتساب اسکرولی که صفحه می‌خورد).
  // اگر گزینه‌ها بیشتر از ارتفاع باشند، اسکرول داخلی منو فعال می‌ماند.
  function fitHeight(pageScroll = 0) {
    const wanted = rowsHeight();
    const r = button.getBoundingClientRect();
    const room = window.innerHeight - (r.bottom - pageScroll) - GAP - EDGE;
    menu.style.maxHeight = `${Math.max(MIN_HEIGHT, Math.min(wanted, room))}px`;
    updateMore();
  }

  // اگر پایین صفحه جا نیست، صفحه را (نرم) به اندازه‌ی لازم اسکرول می‌کند؛ جهت منو عوض نمی‌شود.
  // مقدار اسکرول را برمی‌گرداند تا ارتفاع منو با آن هماهنگ شود.
  function revealMenu() {
    const r = button.getBoundingClientRect();
    const over = r.bottom + GAP + rowsHeight() + EDGE - window.innerHeight;
    const by = Math.max(0, Math.min(over, r.top - HEADER_SAFE));
    if (by > 0) window.scrollBy({ top: by, behavior: "smooth" });
    return by;
  }

  function open() {
    if (closeCurrent && closeCurrent !== close) closeCurrent();
    render();
    position();
    fitHeight(revealMenu());
    menu.dataset.open = "true";
    button.setAttribute("aria-expanded", "true");
    closeCurrent = close;
    setActive(select.selectedIndex < 0 ? 0 : select.selectedIndex, { scroll: false });
    // گزینه‌ی انتخاب‌شده وسط منو بیاید
    const el = menu.children[active];
    if (el) menu.scrollTop = Math.max(0, el.offsetTop - (menu.clientHeight - el.offsetHeight) / 2);
    updateMore();
  }

  function close({ focus = false } = {}) {
    if (!isOpen()) return;
    delete menu.dataset.open;
    delete menu.dataset.more;
    button.setAttribute("aria-expanded", "false");
    button.removeAttribute("aria-activedescendant");
    if (closeCurrent === close) closeCurrent = null;
    if (focus) button.focus();
  }

  function choose(i) {
    if (i !== select.selectedIndex) {
      select.selectedIndex = i;
      // مثل select واقعی: همان رویدادهایی که finder.js و فرم منتظرشان هستند
      select.dispatchEvent(new Event("input", { bubbles: true }));
      select.dispatchEvent(new Event("change", { bubbles: true }));
    }
    syncValue();
    close({ focus: true });
  }

  /* ---------- رویدادها ---------- */
  button.addEventListener("click", () => (isOpen() ? close() : open()));

  button.addEventListener("keydown", (e) => {
    const key = e.key;
    if (!isOpen()) {
      if (["ArrowDown", "ArrowUp", "Enter", " "].includes(key)) {
        e.preventDefault();
        open();
      }
      return;
    }
    if (key === "ArrowDown") (e.preventDefault(), setActive(active + 1));
    else if (key === "ArrowUp") (e.preventDefault(), setActive(active - 1));
    else if (key === "Home") (e.preventDefault(), setActive(0));
    else if (key === "End") (e.preventDefault(), setActive(menu.children.length - 1));
    else if (key === "Enter" || key === " ") (e.preventDefault(), choose(active));
    else if (key === "Escape") (e.preventDefault(), close({ focus: true }));
    else if (key === "Tab") close();
    else if (key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey) {
      // تایپ سریع: «9» ← اولین گزینه‌ای که با 9 شروع می‌شود
      typed += key.toLowerCase();
      clearTimeout(typedTimer);
      typedTimer = setTimeout(() => (typed = ""), 700);
      const texts = [...menu.children].map((el) => el.textContent.trim().toLowerCase());
      const from = typed.length === 1 ? active + 1 : active; // یک حرف تکراری به گزینه‌ی بعدی می‌رود
      const hit = [...texts.slice(from), ...texts.slice(0, from)].findIndex((t) => t.startsWith(typed));
      if (hit !== -1) setActive((from + hit) % texts.length);
    }
  });

  menu.addEventListener("scroll", updateMore, { passive: true });

  // با کلیک روی گزینه‌ها فوکوس از دکمه نرود
  menu.addEventListener("mousedown", (e) => e.preventDefault());
  menu.addEventListener("mouseover", (e) => {
    const el = e.target.closest(".bk-menu__option");
    if (el) setActive(Number(el.dataset.index), { scroll: false });
  });
  menu.addEventListener("click", (e) => {
    const el = e.target.closest(".bk-menu__option");
    if (el) choose(Number(el.dataset.index));
  });

  document.addEventListener("pointerdown", (e) => {
    if (isOpen() && !menu.contains(e.target) && !button.contains(e.target)) close();
  });
  window.addEventListener("resize", () => {
    if (!isOpen()) return;
    position();
    fitHeight();
  });

  // کلیک روی متن عنوان، مثل قبل فیلد را فعال می‌کند
  label?.addEventListener("click", (e) => {
    if (e.target.closest("button")) return;
    e.preventDefault();
    button.focus();
  });

  // هماهنگی با تغییرهای بیرونی: «پاک کردن انتخاب‌ها» (form.reset) و تغییر برنامه‌نویسی‌شده
  select.addEventListener("change", syncValue);
  select.form?.addEventListener("reset", () => setTimeout(syncValue, 0));

  syncValue();
}
