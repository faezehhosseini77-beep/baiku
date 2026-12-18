import { test } from "node:test";
import assert from "node:assert/strict";
import { ApiError } from "../../src/js/api.js";
import { XSRF_HEADER, createAuthClient, csrfCookieUrl, readCookie } from "../../src/js/auth.js";
import { LOGIN_FIELDS, REGISTER_FIELDS, formErrors, readForm, shortName, waitText } from "../../src/js/auth-state.js";

const USER = { id: 7, name: "سارا", email: "sara@example.test" };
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
  const user = await client(server).login({ email: "sara@example.test", password: "secret-123" });

  assert.deepEqual(user, USER);
  assert.deepEqual(server.calls.map((c) => `${c.method} ${c.url}`), ["GET /sanctum/csrf-cookie", "POST /api/v1/auth/login"]);
  const [csrf, login] = server.calls;
  assert.equal(csrf.credentials, "include");
  assert.equal(login.credentials, "include");
  assert.equal(login.headers[XSRF_HEADER], "tok=1", "decoded cookie value");
  assert.equal(login.headers["Content-Type"], "application/json");
  assert.deepEqual(login.body, { email: "sara@example.test", password: "secret-123" });
});

test("later POSTs reuse the cookie but always read its current value", async () => {
  const server = fakeServer(() => json(200, { data: USER }));
  const auth = client(server);
  await auth.login({ email: "a@b.c", password: "x" });
  server.setJar("XSRF-TOKEN=after-login"); // Laravel sets a new token after sign-in
  await auth.logout();

  assert.equal(csrfCalls(server.calls).length, 1);
  assert.equal(posts(server.calls)[1].headers[XSRF_HEADER], "after-login");
});

test("two POSTs at once share one CSRF request", async () => {
  const server = fakeServer(() => json(200, { data: USER }));
  const auth = client(server);
  await Promise.all([auth.login({ email: "a@b.c", password: "x" }), auth.login({ email: "a@b.c", password: "x" })]);
  assert.equal(csrfCalls(server.calls).length, 1);
});

test("419: fetches a fresh cookie and retries exactly once", async () => {
  const server = fakeServer((call, calls) => (posts(calls).length === 1 ? json(419, { message: "CSRF token mismatch." }) : json(201, { data: USER })));
  const user = await client(server).register({ name: "سارا", email: "sara@example.test", password: "p", password_confirmation: "p" });

  assert.deepEqual(user, USER);
  assert.deepEqual(server.calls.map((c) => c.method + " " + c.url), [
    "GET /sanctum/csrf-cookie",
    "POST /api/v1/auth/register",
    "GET /sanctum/csrf-cookie",
    "POST /api/v1/auth/register",
  ]);
  const [first, second] = posts(server.calls);
  assert.equal(first.headers[XSRF_HEADER], "tok=1");
  assert.equal(second.headers[XSRF_HEADER], "tok=2", "the retry uses the new token");
  assert.deepEqual(second.body, first.body);
});

test("419 twice: no third try, the error is reported", async () => {
  const server = fakeServer(() => json(419, { message: "CSRF token mismatch." }));
  await assert.rejects(client(server).login({ email: "a@b.c", password: "x" }), (e) => e instanceof ApiError && e.kind === "csrf");
  assert.equal(posts(server.calls).length, 2);
  assert.equal(csrfCalls(server.calls).length, 2);
});

test("other errors are not retried", async () => {
  for (const [status, kind] of [[422, "validation"], [429, "rate_limited"], [403, "forbidden"], [500, "server"]]) {
    const server = fakeServer(() => json(status, { message: "x", errors: { email: ["ایمیل یا کلمه عبور درست نیست."] } }, { "Retry-After": "42" }));
    await assert.rejects(client(server).login({ email: "a@b.c", password: "x" }), (e) => e.kind === kind);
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

  await assert.rejects(auth.login({ email: "a@b.c", password: "x" }), (e) => e.kind === "network");
  assert.equal(posts(server.calls).length, 0, "no POST without a CSRF cookie");
  fail = false;
  assert.deepEqual(await auth.login({ email: "a@b.c", password: "x" }), USER);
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

test("register sends only the four fields", async () => {
  const server = fakeServer(() => json(201, { data: USER }));
  await client(server).register({ name: "n", email: "e@x.y", password: "p", password_confirmation: "p", role: "admin" });
  assert.deepEqual(Object.keys(posts(server.calls)[0].body), ["name", "email", "password", "password_confirmation"]);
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
    await auth.login({ email: "a@b.c", password: "x" });
    await auth.me();
    await auth.logout();
  } finally {
    globalThis.localStorage = previous;
  }
  assert.deepEqual(writes, []);
});

/* ---------- form errors ---------- */

test("validation errors go next to their field, first message only", () => {
  const error = new ApiError("validation", "x", {
    status: 422,
    errors: { email: ["ایمیل معتبر نیست."], password: ["کلمه عبور باید حداقل ۸ نویسه باشد.", "تکرار کلمه عبور با خودش یکی نیست."] },
  });
  assert.deepEqual(formErrors(error, REGISTER_FIELDS), {
    fields: { email: "ایمیل معتبر نیست.", password: "کلمه عبور باید حداقل ۸ نویسه باشد." },
    general: null,
  });
});

test("a field the form does not show becomes the general message", () => {
  const error = new ApiError("validation", "x", { errors: { name: ["نام را وارد کنید."], email: ["ایمیل را وارد کنید."] } });
  assert.deepEqual(formErrors(error, LOGIN_FIELDS), { fields: { email: "ایمیل را وارد کنید." }, general: "نام را وارد کنید." });
  assert.equal(formErrors(new ApiError("validation", "x", { errors: {} }), LOGIN_FIELDS).general, "اطلاعات واردشده درست نیست.");
});

test("other errors get one Persian message", () => {
  const general = (kind, extra) => formErrors(new ApiError(kind, "server text", extra)).general;
  assert.equal(general("rate_limited", { retryAfter: 42 }), "تعداد تلاش‌ها زیاد بود. لطفاً ۴۲ ثانیه دیگر دوباره امتحان کنید.");
  assert.equal(general("rate_limited", { retryAfter: 3000 }), "تعداد تلاش‌ها زیاد بود. لطفاً حدود ۵۰ دقیقه دیگر دوباره امتحان کنید.");
  assert.match(general("csrf"), /نشست شما منقضی شده/);
  assert.equal(general("forbidden"), "server text");
  assert.match(general("network"), /اتصال به سرور برقرار نشد/);
  assert.match(general("timeout"), /طول کشید/);
  assert.match(general("server"), /خطایی در سرور/);
  assert.equal(formErrors(new Error("boom")).general, "انجام نشد. دوباره امتحان کنید.");
  for (const kind of ["rate_limited", "csrf", "network"]) assert.deepEqual(formErrors(new ApiError(kind, "x")).fields, {});
});

test("waitText, readForm and shortName", () => {
  assert.equal(waitText(5), "۵ ثانیه");
  assert.equal(waitText(61), "حدود ۲ دقیقه");

  const form = new Map([["email", "a@b.c"], ["password", "  spaced  "], ["role", "admin"]]);
  assert.deepEqual(readForm(form, LOGIN_FIELDS), { email: "a@b.c", password: "  spaced  " });
  assert.deepEqual(readForm({ name: "x" }, ["name", "email"]), { name: "x", email: "" });

  assert.equal(shortName("سارا"), "سارا");
  assert.equal(shortName("  "), "حساب من");
  assert.equal(shortName("محمدعلی رضایی‌نژاد", 10), "محمدعلی ر…");
});
