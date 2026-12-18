import { test } from "node:test";
import assert from "node:assert/strict";
import { ApiError } from "../../src/js/api.js";
import { MAX_AUTO_RETRIES, createLoader, describeError } from "../../src/js/ui/load-state.js";
import { countdownText, errorBox, skeletonCards, skeletonLines } from "../../src/js/ui/states.js";

/* Fake timers we drive by hand, so the countdown is tested second by second. */
function fakeTimers() {
  let now = 0;
  let id = 0;
  const pending = new Map();
  return {
    setTimeout(fn, ms) {
      pending.set(++id, { fn, at: now + ms });
      return id;
    },
    clearTimeout(handle) {
      pending.delete(handle);
    },
    async tick(ms) {
      const end = now + ms;
      for (;;) {
        const next = [...pending.entries()].sort((a, b) => a[1].at - b[1].at)[0];
        if (!next || next[1].at > end) break;
        pending.delete(next[0]);
        now = next[1].at;
        next[1].fn();
        await flush();
      }
      now = end;
    },
    get pending() {
      return pending.size;
    },
  };
}

const flush = () => new Promise((resolve) => setImmediate(resolve));

function track(load, options = {}) {
  const states = [];
  const timers = options.timers ?? fakeTimers();
  const loader = createLoader({ load, onState: (s) => states.push(s), timers, ...options });
  return { loader, states, timers, statuses: () => states.map((s) => (s.status === "waiting" ? `waiting:${s.secondsLeft}` : s.status)) };
}

const rateLimited = (seconds) => new ApiError("rate_limited", "Too Many Attempts.", { status: 429, retryAfter: seconds });

/* ---------- messages ---------- */

test("every error kind has a Persian message and a retry mode", () => {
  assert.equal(describeError(new ApiError("network", "x")).retry, "button");
  assert.equal(describeError(new ApiError("timeout", "x")).retry, "button");
  assert.equal(describeError(new ApiError("server", "x")).retry, "button");
  assert.equal(describeError(new ApiError("rate_limited", "x")).retry, "auto");
  assert.equal(describeError(new ApiError("not_found", "x")).retry, "none");
  assert.equal(describeError(new ApiError("validation", "x")).retry, "none");
  assert.equal(describeError(new TypeError("bug")).retry, "button", "an unexpected error behaves like a server error");
  assert.match(describeError(new ApiError("network", "x")).title, /اتصال/);
});

/* ---------- loader ---------- */

test("loading then ready", async () => {
  const { loader, statuses, states } = track(async () => [1, 2]);
  await loader.start();
  assert.deepEqual(statuses(), ["loading", "ready"]);
  assert.deepEqual(states[1].data, [1, 2]);
});

test("an error shows the retry button and retry loads again", async () => {
  let calls = 0;
  const { loader, statuses, states } = track(async () => {
    calls++;
    if (calls === 1) throw new ApiError("network", "offline");
    return "ok";
  });

  await loader.start();
  assert.deepEqual(statuses(), ["loading", "error"]);
  assert.equal(states[1].info.retry, "button");

  await loader.retry();
  assert.deepEqual(statuses(), ["loading", "error", "loading", "ready"]);
});

test("429 counts down from Retry-After, then retries by itself", async () => {
  let calls = 0;
  const { loader, statuses, timers } = track(async () => {
    calls++;
    if (calls === 1) throw rateLimited(3);
    return "ok";
  });

  await loader.start();
  assert.deepEqual(statuses(), ["loading", "waiting:3"]);

  await timers.tick(999);
  assert.deepEqual(statuses(), ["loading", "waiting:3"], "nothing before a full second");

  await timers.tick(1);
  await timers.tick(1000);
  assert.deepEqual(statuses(), ["loading", "waiting:3", "waiting:2", "waiting:1"]);
  assert.equal(calls, 1);

  await timers.tick(1000);
  assert.deepEqual(statuses(), ["loading", "waiting:3", "waiting:2", "waiting:1", "loading", "ready"]);
  assert.equal(calls, 2);
  assert.equal(timers.pending, 0);
});

test("pressing retry during the countdown stops it and loads at once", async () => {
  let calls = 0;
  const { loader, statuses, timers } = track(async () => {
    calls++;
    if (calls === 1) throw rateLimited(30);
    return "ok";
  });

  await loader.start();
  await timers.tick(2000);
  await loader.retry();

  assert.deepEqual(statuses(), ["loading", "waiting:30", "waiting:29", "waiting:28", "loading", "ready"]);
  await timers.tick(60_000);
  assert.equal(calls, 2, "the old countdown does not fire later");
});

test("after repeated 429s it stops retrying by itself and shows the button", async () => {
  let calls = 0;
  const { loader, states, timers } = track(async () => {
    calls++;
    throw rateLimited(1);
  });

  await loader.start();
  for (let i = 0; i < MAX_AUTO_RETRIES; i++) await timers.tick(1000);

  const last = states.at(-1);
  assert.equal(calls, MAX_AUTO_RETRIES + 1);
  assert.equal(last.status, "error");
  assert.equal(last.info.retry, "button");
  assert.equal(timers.pending, 0);

  await timers.tick(60_000);
  assert.equal(calls, MAX_AUTO_RETRIES + 1, "no more requests without the user");
});

test("a successful load resets the automatic retry budget", async () => {
  let calls = 0;
  const answers = [rateLimited(1), "ok", rateLimited(1), rateLimited(1), rateLimited(1), "ok"];
  const { loader, statuses, timers } = track(async () => {
    const answer = answers[calls++];
    if (answer instanceof Error) throw answer;
    return answer;
  });

  await loader.start();
  await timers.tick(1000);
  assert.equal(statuses().at(-1), "ready");

  await loader.start();
  for (let i = 0; i < 3; i++) await timers.tick(1000);
  assert.equal(statuses().at(-1), "ready", "three more 429s are still retried after an earlier success");
});

test("a newer start wins: the older response is ignored and its request aborted", async () => {
  const signals = [];
  let resolveFirst;
  const { loader, statuses, states } = track((signal) => {
    signals.push(signal);
    if (signals.length === 1) return new Promise((resolve) => (resolveFirst = resolve));
    return Promise.resolve("second");
  });

  const first = loader.start();
  await flush();
  await loader.start();
  resolveFirst("first");
  await first;

  assert.equal(signals[0].aborted, true);
  assert.deepEqual(statuses(), ["loading", "loading", "ready"]);
  assert.equal(states.at(-1).data, "second");
});

test("an aborted request and abort() produce no error state", async () => {
  const { loader, statuses } = track(async () => {
    throw new ApiError("aborted", "cancelled");
  });
  await loader.start();
  assert.deepEqual(statuses(), ["loading"]);

  let resolve;
  const second = track(() => new Promise((r) => (resolve = r)));
  const pending = second.loader.start();
  await flush();
  second.loader.abort();
  resolve("late");
  await pending;
  assert.deepEqual(second.statuses(), ["loading"]);
});

test("a synchronous throw in load is caught like any error", async () => {
  const { loader, statuses } = track(() => {
    throw new TypeError("bug");
  });
  await loader.start();
  assert.deepEqual(statuses(), ["loading", "error"]);
});

/* ---------- views ---------- */

test("skeleton has the requested number of cards, a status for screen readers, and respects reduced motion", () => {
  const html = skeletonCards(4);
  assert.equal(html.match(/class="bk-card /g).length, 4);
  assert.match(html, /role="status"/);
  assert.match(html, /motion-safe:animate-pulse/);
  assert.doesNotMatch(html, /\sanimate-pulse/);
  assert.equal(skeletonLines(3).match(/<span class="block/g).length, 3);
});

test("error box: alert, retry button, and Persian countdown for 429", () => {
  const error = errorBox({ status: "error", info: describeError(new ApiError("network", "x")) });
  assert.match(error, /role="alert"/);
  assert.match(error, /data-retry/);
  assert.doesNotMatch(error, /data-countdown/);

  const waiting = errorBox({ status: "waiting", info: describeError(rateLimited(12)), secondsLeft: 12 });
  assert.match(waiting, /data-countdown/);
  assert.match(waiting, /۱۲ ثانیه/);
  assert.match(waiting, /data-retry/, "the user may retry before the countdown ends");
  assert.equal(countdownText(5), "تلاش دوباره تا ۵ ثانیه‌ی دیگر");

  const notFound = errorBox({ status: "error", info: describeError(new ApiError("not_found", "x")) });
  assert.doesNotMatch(notFound, /data-retry/);
});

test("error box escapes text", () => {
  const html = errorBox({ status: "error", info: { kind: "x", title: "<b>bad</b>", detail: "a & b", retry: "none" } });
  assert.match(html, /&lt;b&gt;bad&lt;\/b&gt;/);
  assert.match(html, /a &amp; b/);
});
