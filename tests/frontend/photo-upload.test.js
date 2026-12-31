// The panel's photo shrinking (backend/resources/views/partials/photo-upload.blade.php), run
// with a stand-in canvas. Real pictures were checked in a browser.
import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";

const MB = 1024 * 1024;
const limits = { maxSide: 2000, minSide: 300, maxBytes: 5 * MB };

const source = readFileSync(new URL("../../backend/resources/views/partials/photo-upload.blade.php", import.meta.url), "utf8");
const script = source.match(/<script>([\s\S]*)<\/script>/)[1];

const load = () => {
  const window = {};
  new Function("window", script)(window);
  return window;
};

// bytes(type, width, height) says how large the browser's encoding would be.
const photo = ({ width, height, bytes, webp = true }) => {
  const { baikuPhoto } = load();
  const encoded = [];
  baikuPhoto.open = async () => ({ naturalWidth: width, naturalHeight: height });
  baikuPhoto.draw = (image, size) => size;
  baikuPhoto.encode = async (size, asked) => {
    const type = asked === "image/webp" && !webp ? "image/png" : asked;
    encoded.push({ ...size, type });
    return new Blob([new Uint8Array(bytes(type, size.width, size.height))], { type });
  };
  return { baikuPhoto, encoded };
};
const file = (name, type, size = 10) => new File([new Uint8Array(size)], name, { type });

test("a photo is planned down to 2000 pixels on its long side, never up", () => {
  const { plan } = load().baikuPhoto;
  assert.deepEqual(plan({ width: 8064, height: 6048, bytes: 12 * MB }, limits), { width: 2000, height: 1500 });
  assert.deepEqual(plan({ width: 3024, height: 4032, bytes: MB }, limits), { width: 1500, height: 2000 });
  assert.equal(plan({ width: 2000, height: 1200, bytes: 5 * MB }, limits), null, "sent as it is");
  assert.deepEqual(plan({ width: 1800, height: 1200, bytes: 5 * MB + 1 }, limits), { width: 1800, height: 1200 }, "only too heavy");
});

test("a long narrow photo keeps the 300 pixels the server needs", () => {
  const { plan } = load().baikuPhoto;
  assert.deepEqual(plan({ width: 6000, height: 600, bytes: MB }, limits), { width: 3000, height: 300 });
  assert.equal(plan({ width: 4000, height: 250, bytes: MB }, limits), null, "too small already: the server says so");
});

test("a small photo is passed on untouched", async () => {
  const { baikuPhoto, encoded } = photo({ width: 800, height: 600, bytes: () => 1 });
  const original = file("a.png", "image/png");
  assert.equal(await baikuPhoto.shrink(original, limits), original);
  assert.equal(encoded.length, 0);
});

test("a large photo keeps its type and name when that fits", async () => {
  for (const [name, type, expected] of [["cut.out.png", "image/png", "cut.out.png"], ["IMG_1.JPEG", "image/jpeg", "IMG_1.jpg"]]) {
    const { baikuPhoto, encoded } = photo({ width: 8064, height: 6048, bytes: () => 2 * MB });
    const small = await baikuPhoto.shrink(file(name, type), limits);
    assert.deepEqual([small.name, small.type, small.size], [expected, type, 2 * MB]);
    assert.deepEqual(encoded, [{ width: 2000, height: 1500, type }]);
  }
});

test("a PNG still too heavy at 2000 pixels becomes WebP, which keeps transparency", async () => {
  const { baikuPhoto } = photo({ width: 4000, height: 4000, bytes: (type) => (type === "image/png" ? 7 * MB : MB) });
  const small = await baikuPhoto.shrink(file("cut.png", "image/png"), limits);
  assert.deepEqual([small.name, small.type], ["cut.webp", "image/webp"]);
});

test("a browser that cannot write WebP gets a smaller PNG, named as one", async () => {
  const { baikuPhoto } = photo({ width: 4000, height: 4000, webp: false, bytes: (type, w, h) => w * h * 2 });
  const small = await baikuPhoto.shrink(file("cut.png", "image/png"), limits);
  assert.deepEqual([small.name, small.type], ["cut.png", "image/png"]);
  assert.ok(small.size <= limits.maxBytes);
});

test("a photo that never fits is an error, not an endless loop", async () => {
  const { baikuPhoto } = photo({ width: 4000, height: 4000, bytes: () => 6 * MB });
  await assert.rejects(baikuPhoto.shrink(file("x.png", "image/png"), limits));
});

/* ---------- the field ---------- */

const field = (limited = true) => {
  const window = load();
  window.Alpine = { raw: (value) => value };
  const calls = [];
  const events = {};
  const pond = {
    server: { load: "load", process: (...args) => (calls.push(args), { abort: () => calls.push("aborted") }) },
    options: {},
    files: [],
    getFiles() { return this.files; },
    setOptions(options) { Object.assign(this.options, options); },
    on(name, listener) { events[name] = listener; },
  };
  const component = { pond, error: null };
  const options = { typeLabel: "refused", typeHint: "hint", typeMessage: "save HEIC as PNG or JPEG", unreadableMessage: "unreadable" };
  window.baikuPhotoField(component, limited ? { ...options, limits, originalMaxBytes: 50 * MB } : options);
  return { window, pond, component, calls, events, options };
};
const settled = () => new Promise((resolve) => setTimeout(resolve));

test("the field uploads the smaller file and keeps Filament's other server calls", async () => {
  const { window, pond, calls } = field();
  const small = file("small.webp", "image/webp");
  window.baikuPhoto.shrink = async () => small;

  assert.equal(pond.options.server.load, "load");
  assert.equal(pond.options.maxFileSize, 50 * MB);
  const upload = pond.options.server.process("photos", file("big.png", "image/png"), {});
  await settled();
  assert.equal(calls[0][1], small);
  upload.abort();
  assert.equal(calls[1], "aborted");
});

test("an upload cancelled while the photo is being made smaller is never sent", async () => {
  const { window, pond, calls } = field();
  window.baikuPhoto.shrink = async (original) => original;
  let aborted = 0;
  pond.options.server.process("photos", file("a.png", "image/png"), {}, null, null, null, () => aborted++).abort();
  await settled();
  assert.deepEqual([calls.length, aborted], [0, 1]);
});

test("a photo the browser cannot open is an explained error and is not sent", async () => {
  const { window, pond, calls, component } = field();
  window.baikuPhoto.shrink = async () => { throw new Error("decode"); };
  let errors = 0;
  pond.options.server.process("photos", file("a.png", "image/png"), {}, null, () => errors++);
  await settled();
  assert.deepEqual([calls.length, errors, component.error], [0, 1, "unreadable"]);
});

test("a refused HEIC shows what to do until it is removed", () => {
  const { pond, component, events, options } = field(false);
  events.addfile({ main: "too large" });
  assert.equal(component.error, null, "other errors keep their own text");
  events.addfile({ main: options.typeLabel });
  assert.equal(component.error, options.typeMessage);
  pond.files = [{ status: 5 }, { status: 8 }];
  events.removefile();
  assert.equal(component.error, options.typeMessage, "another refused file is still there");
  pond.files = [{ status: 5 }];
  events.removefile();
  assert.equal(component.error, null);
});

test("a field that only explains types leaves uploading alone", () => {
  assert.equal(field(false).pond.options.server, undefined);
});
