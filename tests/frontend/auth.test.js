import { test } from "node:test";
import assert from "node:assert/strict";
import { ApiError } from "../../src/js/api.js";
import { XSRF_HEADER, createAuthClient, csrfCookieUrl, readCookie } from "../../src/js/auth.js";
import {
  CODE_FIELDS,
  PHONE_FIELDS,
  accountLine,
  clockText,
  formErrors,
  formatMobile,
  normalizeCode,
  normalizeMobile,
  resendLabel,
  secondsUntil,
  sendErrors,
  shortName,
  verifyErrors,
  waitText,
} from "../../src/js/auth-state.js";

const USER = { id: 7, name: "سارا", phone: "09121234567", email: null };
const PHONE = "09121234567";
const json = (status, body, headers = {}) =>
  new Response(body === undefined ? null : JSON.stringify(body), { status, headers: { "Content-Type": "application/json", ...headers } });

/*
  A fake server with a cookie jar: GET /sanctum/csrf-cookie sets a new XSRF-TOKEN (URL-encoded, like Laravel),
  and `routes` answers the other requests. Every request is recorded.
*/
function fakeServer(routes) {
  const calls = [];
  let jar = "";
  let n = 0;
  const fetchImpl = async (url, init = {}) => {
    const call = { url, method: init.method ?? "GET", headers: init.headers ?? {}, credentials: init.credentials, body: init.body ? JSON.parse(init.body) : undefined };
    calls.push(call);
    if (url.endsWith("/sanctum/csrf-cookie")) {
      n += 1;
      jar = `other=1; XSRF-TOKEN=tok%3D${n}`;
      return new Response(null, { status: 204 });
    }
    return routes(call, calls);
  };
  return { fetchImpl, calls, cookies: () => jar, setJar: (v) => (jar = v) };
}

const client = (server) => createAuthClient({ fetchImpl: server.fetchImpl, cookies: server.cookies, base: "/api/v1" });
const posts = (calls) => calls.filter((c) => c.method === "POST");
const csrfCalls = (calls) => calls.filter((c) => c.url.endsWith("/sanctum/csrf-cookie"));

/* ---------- helpers ---------- */

test("csrf cookie url sits next to the API on the same host", () => {
  assert.equal(csrfCookieUrl("/api/v1"), "/sanctum/csrf-cookie");
  assert.equal(csrfCookieUrl("https://api.baiku.ir/api/v1"), "https://api.baiku.ir/sanctum/csrf-cookie");
});

test("readCookie finds and URL-decodes one cookie", () => {
  assert.equal(readCookie("XSRF-TOKEN", "a=1; XSRF-TOKEN=eyJ%3D%3D; b=2"), "eyJ==");
  assert.equal(readCookie("XSRF-TOKEN", "X-XSRF-TOKEN=no; a=1"), null);
  assert.equal(readCookie("XSRF-TOKEN", ""), null);
  assert.equal(readCookie("bad", "bad=%E0%A4%A"), "%E0%A4%A"); // malformed encoding: raw value
});

/* ---------- csrf cookie and header ---------- */

test("the first POST fetches the CSRF cookie first and sends it as X-XSRF-TOKEN", async () => {
  const server = fakeServer(() => json(200, { data: USER }));
  const user = await client(server).verifyCode({ phone: PHONE, code: "123456" });

  assert.deepEqual(user, USER);
  assert.deepEqual(server.calls.map((c) => `${c.method} ${c.url}`), ["GET /sanctum/csrf-cookie", "POST /api/v1/auth/otp/verify"]);
  const [csrf, verify] = server.calls;
  assert.equal(csrf.credentials, "include");
  assert.equal(verify.credentials, "include");
  assert.equal(verify.headers[XSRF_HEADER], "tok=1", "decoded cookie value");
  assert.equal(verify.headers["Content-Type"], "application/json");
  assert.deepEqual(verify.body, { phone: PHONE, code: "123456" }, "no empty name on a sign-in");
});

test("later POSTs reuse the cookie but always read its current value", async () => {
  const server = fakeServer(() => json(200, { data: USER }));
  const auth = client(server);
  await auth.sendCode(PHONE);
  server.setJar("XSRF-TOKEN=after-login"); // Laravel sets a new token after sign-in
  await auth.logout();

  assert.equal(csrfCalls(server.calls).length, 1);
  assert.equal(posts(server.calls)[1].headers[XSRF_HEADER], "after-login");
});

test("two POSTs at once share one CSRF request", async () => {
  const server = fakeServer(() => json(200, { data: USER }));
  const auth = client(server);
  await Promise.all([auth.sendCode(PHONE), auth.sendCode(PHONE)]);
  assert.equal(csrfCalls(server.calls).length, 1);
});

test("419: fetches a fresh cookie and retries exactly once", async () => {
  const server = fakeServer((call, calls) => (posts(calls).length === 1 ? json(419, { message: "CSRF token mismatch." }) : json(201, { data: USER })));
  const user = await client(server).verifyCode({ phone: PHONE, code: "123456", name: "سارا" });

  assert.deepEqual(user, USER);
  assert.deepEqual(server.calls.map((c) => c.method + " " + c.url), [
    "GET /sanctum/csrf-cookie",
    "POST /api/v1/auth/otp/verify",
    "GET /sanctum/csrf-cookie",
    "POST /api/v1/auth/otp/verify",
  ]);
  const [first, second] = posts(server.calls);
  assert.equal(first.headers[XSRF_HEADER], "tok=1");
  assert.equal(second.headers[XSRF_HEADER], "tok=2", "the retry uses the new token");
  assert.deepEqual(second.body, first.body);
});

test("419 twice: no third try, the error is reported", async () => {
  const server = fakeServer(() => json(419, { message: "CSRF token mismatch." }));
  await assert.rejects(client(server).sendCode(PHONE), (e) => e instanceof ApiError && e.kind === "csrf");
  assert.equal(posts(server.calls).length, 2);
  assert.equal(csrfCalls(server.calls).length, 2);
});

test("other errors are not retried", async () => {
  for (const [status, kind] of [[422, "validation"], [429, "rate_limited"], [403, "forbidden"], [500, "server"]]) {
    const server = fakeServer(() => json(status, { message: "x", errors: { code: ["کد درست نیست."] } }, { "Retry-After": "42" }));
    await assert.rejects(client(server).sendCode(PHONE), (e) => e.kind === kind);
    assert.equal(posts(server.calls).length, 1, `${status} sent once`);
  }
});

test("a failed CSRF request is retried on the next submit", async () => {
  let fail = true;
  const server = fakeServer(() => json(200, { data: USER }));
  const fetchImpl = async (url, init) => {
    if (url.endsWith("/sanctum/csrf-cookie") && fail) throw new TypeError("offline");
    return server.fetchImpl(url, init);
  };
  const auth = createAuthClient({ fetchImpl, cookies: server.cookies, base: "/api/v1" });

  await assert.rejects(auth.sendCode(PHONE), (e) => e.kind === "network");
  assert.equal(posts(server.calls).length, 0, "no POST without a CSRF cookie");
  fail = false;
  assert.deepEqual(await auth.verifyCode({ phone: PHONE, code: "123456" }), USER);
});

/* ---------- me / register / logout ---------- */

test("me: the user when signed in, null for a guest, an error otherwise; sends cookies", async () => {
  const signedIn = fakeServer(() => json(200, { data: USER }));
  assert.deepEqual(await client(signedIn).me(), USER);
  assert.equal(signedIn.calls[0].url, "/api/v1/me");
  assert.equal(signedIn.calls[0].method, "GET");
  assert.equal(signedIn.calls[0].credentials, "include");
  assert.equal(csrfCalls(signedIn.calls).length, 0, "GET needs no CSRF cookie");

  assert.equal(await client(fakeServer(() => json(401, { message: "Unauthenticated." }))).me(), null);
  await assert.rejects(client(fakeServer(() => json(500, {}))).me(), (e) => e.kind === "server");
});

test("sendCode posts only the phone and returns the timers", async () => {
  const server = fakeServer(() => json(200, { data: { expires_in: 120, resend_in: 60 } }));
  assert.deepEqual(await client(server).sendCode(PHONE), { expires_in: 120, resend_in: 60 });
  const [post] = posts(server.calls);
  assert.equal(post.url, "/api/v1/auth/otp/send");
  assert.deepEqual(post.body, { phone: PHONE });
});

test("verifyCode sends the name only when there is one, trimmed, and nothing else", async () => {
  const server = fakeServer(() => json(201, { data: USER }));
  const auth = client(server);
  await auth.verifyCode({ phone: PHONE, code: "123456", name: "  سارا محمدی  ", role: "admin" });
  await auth.verifyCode({ phone: PHONE, code: "123456", name: "   " });
  const [first, second] = posts(server.calls);
  assert.deepEqual(first.body, { phone: PHONE, code: "123456", name: "سارا محمدی" });
  assert.deepEqual(second.body, { phone: PHONE, code: "123456" });
});

test("the server's reason reaches the error (name_required, cooldown, not_a_customer)", async () => {
  const fail = (status, body, headers) => client(fakeServer(() => json(status, body, headers))).verifyCode({ phone: PHONE, code: "123456" });
  await assert.rejects(fail(422, { message: "x", reason: "name_required", errors: { name: ["n"] } }), (e) => e.kind === "validation" && e.reason === "name_required");
  await assert.rejects(fail(429, { message: "x", reason: "cooldown" }, { "Retry-After": "40" }), (e) => e.reason === "cooldown" && e.retryAfter === 40);
  await assert.rejects(fail(403, { message: "x", reason: "not_a_customer" }), (e) => e.kind === "forbidden" && e.reason === "not_a_customer");
  await assert.rejects(fail(503, { message: "x" }), (e) => e.kind === "server" && e.status === 503 && e.reason === null);
  await assert.rejects(fail(422, { message: "x", reason: 5, errors: {} }), (e) => e.reason === null, "only a string reason");
});

test("logout: 204 resolves, 401 (already signed out) also resolves", async () => {
  const ok = fakeServer(() => new Response(null, { status: 204 }));
  await client(ok).logout();
  assert.equal(posts(ok.calls)[0].url, "/api/v1/auth/logout");

  await client(fakeServer(() => json(401, { message: "Unauthenticated." }))).logout();
  await assert.rejects(client(fakeServer(() => json(500, {}))).logout(), (e) => e.kind === "server");
});

test("nothing about the user is written to localStorage", async () => {
  const writes = [];
  const previous = globalThis.localStorage;
  globalThis.localStorage = { setItem: (k) => writes.push(k), getItem: () => null, removeItem: () => {} };
  try {
    const server = fakeServer(() => json(200, { data: USER }));
    const auth = client(server);
    await auth.sendCode(PHONE);
    await auth.me();
    await auth.logout();
  } finally {
    globalThis.localStorage = previous;
  }
  assert.deepEqual(writes, []);
});

/* ---------- mobile number and code ---------- */

test("normalizeMobile accepts the common spellings, like the server", () => {
  for (const input of ["09121234567", "۰۹۱۲۱۲۳۴۵۶۷", "٠٩١٢١٢٣٤٥٦٧", "0912 123 4567", "0912-123-4567", "+989121234567", "+98 912 123 4567", "+9809121234567", "00989121234567", "989121234567", "9121234567", " ۰۹۱۲‌۱۲۳‌۴۵۶۷ ", "(0912) 123.4567"]) {
    assert.equal(normalizeMobile(input), PHONE, JSON.stringify(input));
  }
  for (const input of ["", null, undefined, "0912123456", "091212345678", "02112345678", "+12025550123", "08121234567", "abc", "0912123456a", "0".repeat(40)]) {
    assert.equal(normalizeMobile(input), null, JSON.stringify(input));
  }
  // like the server's 32-character cap: a valid number buried in padding is refused
  assert.equal(normalizeMobile(`${" ".repeat(22)}09121234567`), null);
  assert.equal(normalizeMobile(`${" ".repeat(21)}09121234567`), PHONE);
});

test("normalizeCode takes Persian digits and spaces and keeps six digits", () => {
  assert.equal(normalizeCode("۱۲۳ ۴۵۶"), "123456");
  assert.equal(normalizeCode("12-34-56-78"), "123456");
  assert.equal(normalizeCode("٠١٢"), "012");
  assert.equal(normalizeCode(null), "");
});

test("formatMobile and accountLine show the number in Persian digits", () => {
  assert.equal(formatMobile(PHONE), "۰۹۱۲ ۱۲۳ ۴۵۶۷");
  assert.equal(accountLine(USER), "۰۹۱۲ ۱۲۳ ۴۵۶۷");
  assert.equal(accountLine({ name: "x", phone: null, email: "old@example.test" }), "old@example.test", "an account from before SMS sign-in");
  assert.equal(accountLine(null), "");
});

test("resend countdown and expiry clock", () => {
  assert.equal(clockText(75), "۱:۱۵");
  assert.equal(clockText(5), "۰:۰۵");
  assert.equal(clockText(-3), "۰:۰۰");
  assert.equal(resendLabel(59), "ارسال دوباره‌ی کد تا ۰:۵۹");
  assert.equal(resendLabel(0), "ارسال دوباره‌ی کد");
  assert.equal(secondsUntil(10_500, 10_000), 1, "rounded up: never shows 0 while still waiting");
  assert.equal(secondsUntil(9_000, 10_000), 0);
});

test("sendErrors: a cooldown moves on to the code step instead of an error", () => {
  assert.deepEqual(sendErrors(new ApiError("rate_limited", "x", { reason: "cooldown", retryAfter: 40 })), { fields: {}, general: null, cooldown: 40 });

  const phoneHourly = sendErrors(new ApiError("rate_limited", "x", { reason: "phone_hourly", retryAfter: 3000 }));
  assert.equal(phoneHourly.cooldown, 0);
  assert.equal(phoneHourly.general, "تعداد تلاش‌ها زیاد بود. لطفاً حدود ۵۰ دقیقه دیگر دوباره امتحان کنید.");
  assert.match(sendErrors(new ApiError("rate_limited", "x", { reason: "global_daily" })).general, /موقتاً ممکن نیست/);
  assert.match(sendErrors(new ApiError("server", "x", { status: 503 })).general, /ارسال پیامک ممکن نشد/);
  assert.match(sendErrors(new ApiError("server", "x", { status: 500 })).general, /خطایی در سرور/);
  assert.deepEqual(sendErrors(new ApiError("validation", "x", { errors: { phone: ["شماره درست نیست."] } })).fields, { phone: "شماره درست نیست." });
});

test("verifyErrors: name step, wrong, expired and locked codes, staff numbers", () => {
  const v = (kind, extra) => verifyErrors(new ApiError(kind, "x", extra));

  assert.deepEqual(v("validation", { reason: "name_required", errors: { name: ["نام را وارد کنید."] } }), { fields: {}, general: null, needName: true, needNewCode: false });

  const wrong = v("validation", { reason: "wrong_code", errors: { code: ["کد درست نیست."] } });
  assert.deepEqual(wrong, { fields: { code: "کد درست نیست." }, general: null, needName: false, needNewCode: false });

  for (const reason of ["expired", "locked"]) {
    const result = v("validation", { reason, errors: { code: ["کد تازه بگیرید."] } });
    assert.equal(result.needNewCode, true, reason);
    assert.equal(result.fields.code, "کد تازه بگیرید.");
  }

  assert.equal(v("forbidden", { reason: "not_a_customer" }).general, "این شماره برای ورود به فروشگاه قابل استفاده نیست.");
  assert.deepEqual(v("validation", { errors: { name: ["نام باید دست‌کم ۲ حرف باشد."] } }).fields, { name: "نام باید دست‌کم ۲ حرف باشد." });
  assert.match(v("rate_limited", { reason: "ip_limit", retryAfter: 30 }).general, /۳۰ ثانیه/);
});

/* ---------- form errors ---------- */

test("validation errors go next to their field, first message only", () => {
  const error = new ApiError("validation", "x", { status: 422, errors: { code: ["کد باید ۶ رقم باشد.", "دوم"], name: ["نام درست نیست."] } });
  assert.deepEqual(formErrors(error, CODE_FIELDS), { fields: { code: "کد باید ۶ رقم باشد.", name: "نام درست نیست." }, general: null });
});

test("a field the form does not show becomes the general message", () => {
  const error = new ApiError("validation", "x", { errors: { code: ["کد را وارد کنید."], phone: ["شماره را وارد کنید."] } });
  assert.deepEqual(formErrors(error, PHONE_FIELDS), { fields: { phone: "شماره را وارد کنید." }, general: "کد را وارد کنید." });
  assert.equal(formErrors(new ApiError("validation", "x", { errors: {} }), PHONE_FIELDS).general, "اطلاعات واردشده درست نیست.");
});

test("other errors get one Persian message", () => {
  const general = (kind, extra) => formErrors(new ApiError(kind, "server text", extra)).general;
  assert.equal(general("rate_limited", { retryAfter: 42 }), "تعداد تلاش‌ها زیاد بود. لطفاً ۴۲ ثانیه دیگر دوباره امتحان کنید.");
  assert.match(general("csrf"), /نشست شما منقضی شده/);
  assert.equal(general("forbidden"), "server text");
  assert.match(general("network"), /اتصال به سرور برقرار نشد/);
  assert.match(general("timeout"), /طول کشید/);
  assert.match(general("server"), /خطایی در سرور/);
  assert.equal(formErrors(new Error("boom")).general, "انجام نشد. دوباره امتحان کنید.");
});

test("waitText and shortName", () => {
  assert.equal(waitText(5), "۵ ثانیه");
  assert.equal(waitText(61), "حدود ۲ دقیقه");
  assert.equal(shortName("سارا"), "سارا");
  assert.equal(shortName("  "), "حساب من");
  assert.equal(shortName("محمدعلی رضایی‌نژاد", 10), "محمدعلی ر…");
});
