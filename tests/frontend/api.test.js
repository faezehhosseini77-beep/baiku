import { test } from "node:test";
import assert from "node:assert/strict";
import { API_BASE, ApiError, apiGet, apiUrl, fetchFilterOptions, fetchProduct, fetchProducts, parseRetryAfter } from "../../src/js/api.js";
import { tires } from "../../src/data/tires.js";
import { apiCard, apiProduct } from "./fixtures.js";

/* A fake fetch: records the requests and answers with the given status, body and headers. */
function fakeFetch(status, body, headers = {}) {
  const calls = [];
  const fetchImpl = async (url, init) => {
    calls.push({ url, init });
    return new Response(body === undefined ? null : JSON.stringify(body), {
      status,
      headers: { "Content-Type": "application/json", ...headers },
    });
  };
  return { fetchImpl, calls };
}

async function rejectsWith(promise, kind) {
  try {
    await promise;
  } catch (error) {
    assert.ok(error instanceof ApiError, `expected ApiError, got ${error}`);
    assert.equal(error.kind, kind);
    return error;
  }
  assert.fail(`expected ApiError ${kind}`);
}

test("default base is /api/v1 and urls are built from path and query", () => {
  assert.equal(API_BASE, "/api/v1");
  assert.equal(apiUrl("/products"), "/api/v1/products");
  assert.equal(apiUrl("products", "q=a"), "/api/v1/products?q=a");
  assert.equal(apiUrl("/products", { q: "a b" }, "https://api.example.test/api/v1"), "https://api.example.test/api/v1/products?q=a+b");
});

test("a successful response returns the JSON body and asks for JSON", async () => {
  const { fetchImpl, calls } = fakeFetch(200, { status: "ok" });

  assert.deepEqual(await apiGet("/health", { fetchImpl }), { status: "ok" });
  assert.equal(calls[0].url, "/api/v1/health");
  assert.equal(calls[0].init.headers.Accept, "application/json");
});

test("404, 422, 500 and other statuses become typed errors with the server message", async () => {
  let error = await rejectsWith(apiGet("/products/x", fakeFetch(404, { message: "Product not found." })), "not_found");
  assert.equal(error.message, "Product not found.");
  assert.equal(error.status, 404);

  error = await rejectsWith(apiGet("/products", fakeFetch(422, { message: "bad", errors: { "filter.color": ["no"] } })), "validation");
  assert.deepEqual(error.errors, { "filter.color": ["no"] });

  await rejectsWith(apiGet("/products", fakeFetch(500, { message: "Server Error" })), "server");
  await rejectsWith(apiGet("/products", fakeFetch(503)), "server");
  await rejectsWith(apiGet("/products", fakeFetch(405, { message: "nope" })), "http");
});

test("429 carries retryAfter in seconds from the Retry-After header", async () => {
  let error = await rejectsWith(apiGet("/products", fakeFetch(429, { message: "Too Many Attempts." }, { "Retry-After": "42" })), "rate_limited");
  assert.equal(error.retryAfter, 42);
  assert.equal(error.status, 429);

  error = await rejectsWith(apiGet("/products", fakeFetch(429, { message: "Too Many Attempts." })), "rate_limited");
  assert.equal(error.retryAfter, 60, "falls back to 60 s without the header");
});

test("Retry-After as seconds, HTTP date, or garbage", () => {
  const now = Date.parse("2026-12-18T10:00:00Z");
  assert.equal(parseRetryAfter("5", now), 5);
  assert.equal(parseRetryAfter("0", now), 1);
  assert.equal(parseRetryAfter("Fri, 18 Dec 2026 10:00:30 GMT", now), 30);
  assert.equal(parseRetryAfter("soon", now), 60);
  assert.equal(parseRetryAfter(null, now), 60);
});

test("network failure, timeout and caller abort are told apart", async () => {
  await rejectsWith(apiGet("/products", { fetchImpl: async () => { throw new TypeError("Failed to fetch"); } }), "network");

  // Like a real fetch: never answers, rejects as soon as its signal is (or already was) aborted.
  const hanging = (url, { signal }) => new Promise((_, reject) => {
    const abort = () => reject(new DOMException("aborted", "AbortError"));
    if (signal.aborted) abort();
    else signal.addEventListener("abort", abort, { once: true });
  });
  let calls = 0;
  const counting = (...args) => { calls++; return hanging(...args); };

  await rejectsWith(apiGet("/products", { fetchImpl: hanging, timeoutMs: 20 }), "timeout");

  const controller = new AbortController();
  const pending = apiGet("/products", { fetchImpl: hanging, signal: controller.signal, timeoutMs: 5_000 });
  controller.abort();
  await rejectsWith(pending, "aborted");

  const already = new AbortController();
  already.abort();
  await rejectsWith(apiGet("/products", { fetchImpl: counting, signal: already.signal }), "aborted");
  assert.equal(calls, 0, "an already aborted request is not sent");
});

test("a non-JSON error body still gives a typed error", async () => {
  const fetchImpl = async () => new Response("<html>Bad Gateway</html>", { status: 502 });
  const error = await rejectsWith(apiGet("/products", { fetchImpl }), "server");
  assert.equal(error.message, "HTTP 502");
});

test("fetchProducts sends the mapped query and returns mapped cards with paging", async () => {
  const { fetchImpl, calls } = fakeFetch(200, {
    data: tires.slice(0, 2).map((t) => apiCard(t)),
    links: {},
    meta: { current_page: 2, last_page: 3, per_page: 2, total: 5 },
  });

  const result = await fetchProducts({ category: "tire", checks: { tubeType: ["tube"] }, sort: "price-desc", page: 2, perPage: 2 }, { fetchImpl });

  const url = new URL(calls[0].url, "http://localhost");
  assert.equal(url.pathname, "/api/v1/products");
  assert.equal(url.searchParams.get("category"), "tires");
  assert.deepEqual(url.searchParams.getAll("filter[tube_type][]"), ["tube"]);
  assert.equal(url.searchParams.get("sort"), "price_desc");

  assert.deepEqual(result.items.map((p) => p.id), ["tire-demo-1", "tire-demo-2"]);
  assert.equal(result.items[0].tubeType, tires[0].tubeType);
  assert.deepEqual({ page: result.page, lastPage: result.lastPage, perPage: result.perPage, total: result.total }, { page: 2, lastPage: 3, perPage: 2, total: 5 });
});

test("fetchProduct encodes the slug and maps the product page", async () => {
  const { fetchImpl, calls } = fakeFetch(200, { data: apiProduct(tires[0]) });

  const product = await fetchProduct("tire-demo-1", { fetchImpl });
  assert.equal(calls[0].url, "/api/v1/products/tire-demo-1");
  assert.equal(product.size, tires[0].size);

  await fetchProduct("a b/c", { fetchImpl });
  assert.equal(calls[1].url, "/api/v1/products/a%20b%2Fc");
});

test("fetchFilterOptions accepts a kind and calls the category slug", async () => {
  const { fetchImpl, calls } = fakeFetch(200, {
    data: { category: { id: 2, slug: "oils", name: "روغن", kind: "oil", kind_label: "روغن", sort_order: 2 }, total: 0, in_stock: 0, price: { min: null, max: null }, groups: [] },
  });

  const options = await fetchFilterOptions("oil", { fetchImpl });
  assert.equal(calls[0].url, "/api/v1/categories/oils/filters");
  assert.equal(options.category.slug, "oils");
});

test("account status codes get their own kinds", async () => {
  await rejectsWith(apiGet("/me", fakeFetch(401, { message: "Unauthenticated." })), "unauthenticated");
  await rejectsWith(apiGet("/me", fakeFetch(403, { message: "no" })), "forbidden");
  await rejectsWith(apiGet("/me", fakeFetch(419, { message: "CSRF token mismatch." })), "csrf");
});

test("catalog GETs still send no body and no explicit credentials", async () => {
  const { fetchImpl, calls } = fakeFetch(200, { data: [] });
  await apiGet("/categories", { fetchImpl });
  assert.equal(calls[0].init.method, "GET");
  assert.equal(calls[0].init.body, undefined);
  assert.equal(calls[0].init.credentials, undefined);
  assert.deepEqual(calls[0].init.headers, { Accept: "application/json" });
});
