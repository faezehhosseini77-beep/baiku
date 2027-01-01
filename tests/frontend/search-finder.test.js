import { test } from "node:test";
import assert from "node:assert/strict";
import { DEBOUNCE_MS, MIN_CHARS, SUGGEST_PER_PAGE, createSuggester, routeFor, searchable, summarize } from "../../src/js/search-state.js";
import { ASPECT_OPTIONS, RIM_OPTIONS, WIDTH_OPTIONS, cleanSelection, finderState, isEmpty, listingHref, summaryText } from "../../src/js/finder-state.js";
import { buildProductQuery } from "../../src/js/api/mappers.js";
import { stateFromUrl } from "../../src/js/listing-state.js";
import { ApiError } from "../../src/js/api.js";

/* ---------- زمان‌سنج دستی ---------- */
function fakeTimers() {
  let now = 0, id = 0;
  const pending = new Map();
  return {
    setTimeout(fn, ms) { pending.set(++id, { fn, at: now + ms }); return id; },
    clearTimeout(t) { pending.delete(t); },
    advance(ms) {
      now += ms;
      for (const [t, { fn, at }] of [...pending].sort((a, b) => a[1].at - b[1].at)) {
        if (at <= now && pending.has(t)) { pending.delete(t); fn(); }
      }
    },
    get size() { return pending.size; },
  };
}
const settle = () => new Promise((r) => setTimeout(r, 0));

// fetch ساختگی: هر درخواست را نگه می‌دارد تا آزمون خودش جواب بدهد
function fakeFetch() {
  const calls = [];
  const fetch = (query, signal) =>
    new Promise((resolve, reject) => {
      const call = { query, signal, resolve, reject, aborted: false };
      signal.addEventListener("abort", () => { call.aborted = true; reject(new ApiError("aborted", "aborted")); });
      calls.push(call);
    });
  return { fetch, calls };
}

test("search needs at least 2 characters (Persian digits and spaces normalised)", () => {
  assert.equal(MIN_CHARS, 2);
  assert.equal(searchable(""), null);
  assert.equal(searchable(" a "), null);
  assert.equal(searchable("۹"), null);
  assert.equal(searchable("۹۰"), "90");
  assert.equal(searchable("  90/90   17 "), "90/90 17");
  assert.equal(searchable("لا"), "لا");
});

test("typing waits 300 ms after the last key and sends one request", async () => {
  const timers = fakeTimers();
  const { fetch, calls } = fakeFetch();
  const states = [];
  const s = createSuggester({ fetch, onState: (st) => states.push(st.status), timers });

  for (const t of ["9", "90", "90/", "90/9", "90/90"]) { s.input(t); timers.advance(100); }
  assert.equal(calls.length, 0, "nothing while typing");
  timers.advance(DEBOUNCE_MS - 100);
  assert.deepEqual(calls.map((c) => c.query), ["90/90"]);

  calls[0].resolve({ items: [], total: 0 });
  await settle();
  assert.deepEqual(states.slice(-2), ["loading", "ready"]);
});

test("a new request aborts the one in flight; a late answer is ignored", async () => {
  const timers = fakeTimers();
  const { fetch, calls } = fakeFetch();
  const ready = [];
  const s = createSuggester({ fetch, onState: (st) => st.status === "ready" && ready.push(st.query), timers });

  s.input("90/90"); timers.advance(DEBOUNCE_MS);
  s.input("90/90-17"); timers.advance(DEBOUNCE_MS);
  assert.equal(calls[0].aborted, true);
  assert.equal(calls[1].aborted, false);

  calls[0].resolve({ items: [], total: 0 }); // too late, already aborted
  calls[1].resolve({ items: [], total: 1 });
  await settle();
  assert.deepEqual(ready, ["90/90-17"]);
});

test("going back under 2 characters cancels the pending timer and the request", () => {
  const timers = fakeTimers();
  const { fetch, calls } = fakeFetch();
  const states = [];
  const s = createSuggester({ fetch, onState: (st) => states.push(st.status), timers });

  s.input("10w"); timers.advance(DEBOUNCE_MS);
  s.input("10w4");
  s.input("1");
  assert.equal(calls[0].aborted, true);
  assert.equal(timers.size, 0);
  timers.advance(1000);
  assert.equal(calls.length, 1);
  assert.equal(states.at(-1), "idle");
});

test("Enter (flush) does not wait for the debounce and returns the data", async () => {
  const timers = fakeTimers();
  const { fetch, calls } = fakeFetch();
  const s = createSuggester({ fetch, onState() {}, timers });

  s.input("10W-40");
  const pending = s.flush("10W-40");
  assert.equal(timers.size, 0, "the debounce timer is dropped");
  assert.equal(calls.length, 1);
  calls[0].resolve({ items: [{ category: "oil" }], total: 1 });
  assert.deepEqual(await pending, { items: [{ category: "oil" }], total: 1 });
  assert.equal(await s.flush("a"), null);
});

test("errors are reported, aborts are not", async () => {
  const timers = fakeTimers();
  const { fetch, calls } = fakeFetch();
  const states = [];
  const s = createSuggester({ fetch, onState: (st) => states.push(st), timers });

  s.flush("90/90");
  calls[0].reject(new ApiError("rate_limited", "429", { status: 429, retryAfter: 30 }));
  await settle();
  assert.equal(states.at(-1).status, "error");
  assert.equal(states.at(-1).error.kind, "rate_limited");

  s.flush("10W"); s.cancel();
  await settle();
  assert.equal(states.at(-1).status, "loading", "a cancelled request leaves no error behind");
});

const tire = (id, size) => ({ id, category: "tire", size });
const oil = (id, viscosity) => ({ id, category: "oil", viscosity });

test("suggestions: matching sizes/grades from the results, kinds by count", () => {
  const items = [tire("t1", "90/90-17"), oil("o1", "10W-40"), tire("t2", "90/90-17"), tire("t3", "100/90-17"), { id: "p1", category: "part" }];
  const s = summarize(items, "۹۰/۹۰");
  assert.deepEqual(s.tech, [{ value: "90/90-17", category: "tire" }], "100/90-17 does not contain 90/90; duplicates once");
  assert.deepEqual(summarize(items, "90-17").tech.map((t) => t.value), ["90/90-17", "100/90-17"]);
  assert.deepEqual(s.kinds, ["tire", "oil", "part"], "every kind has a listing page");
  assert.equal(s.products.length, 5);
  assert.equal(SUGGEST_PER_PAGE, 6);

  assert.deepEqual(summarize([oil("o1", "10W-40")], "10w40").tech, [{ value: "10W-40", category: "oil" }]);
  assert.deepEqual(summarize([oil("o1", "10W-40"), tire("t1", "90/90-17")], "x").kinds, ["oil", "tire"], "tie → kind of the first result");
});

test("Enter goes to the listing with more results, or nowhere", () => {
  assert.equal(routeFor([oil("o", "10W-40"), tire("a", "1"), tire("b", "2")], " 17 "), "./tires.html?q=17");
  assert.equal(routeFor([oil("o", "10W-40")], "۱۰W"), `./oils.html?q=${encodeURIComponent("۱۰W")}`);
  assert.equal(routeFor([{ id: "p", category: "part" }], "لنت"), `./parts.html?q=${encodeURIComponent("لنت")}`);
  assert.equal(routeFor([], "zz"), null);
});

/* ---------- finder ---------- */

test("finder lists stay fixed and only their values are accepted", () => {
  assert.ok(WIDTH_OPTIONS.includes("2.75") && WIDTH_OPTIONS.includes("90"));
  assert.equal(ASPECT_OPTIONS.length, 8);
  assert.equal(RIM_OPTIONS.at(-1), "21");
  assert.deepEqual(cleanSelection({ width: "90", aspect: "", rim: "17" }), { width: "90", rim: "17" });
  assert.deepEqual(cleanSelection({ width: "91", aspect: "80; DROP", rim: "17" }), { rim: "17" });
  assert.equal(isEmpty({ width: "", aspect: "", rim: "" }), true);
  assert.equal(isEmpty({ width: "999" }), true);
});

test("finder asks the API for tires with exactly the chosen sizes", () => {
  const params = new URLSearchParams(buildProductQuery({ ...finderState({ width: "2.75", aspect: "", rim: "17" }), category: "tire", perPage: 8 }));
  assert.equal(params.get("category"), "tires");
  assert.deepEqual(params.getAll("filter[width][]"), ["2.75"]);
  assert.deepEqual(params.getAll("filter[rim][]"), ["17"]);
  assert.equal(params.has("filter[aspect][]"), false, "an empty field adds no condition");
  assert.equal(params.get("per_page"), "8");
});

test("finder 'see all' opens the tire listing with the same filters", () => {
  const sel = { width: "90", aspect: "90", rim: "17" };
  const href = listingHref(sel);
  assert.equal(href, "./tires.html?aspect=90&rim=17&width=90");
  const back = stateFromUrl(href.split("?")[1], ["width", "aspect", "rim", "size", "tubeType", "brand"]);
  assert.deepEqual(Object.fromEntries(Object.entries(back.checks).map(([k, v]) => [k, [...v]])), { aspect: ["90"], rim: ["17"], width: ["90"] });
  assert.equal(listingHref({}), "./tires.html");
  assert.equal(summaryText(sel), "پهنا 90 · فاق 90 · رینگ 17");
});
