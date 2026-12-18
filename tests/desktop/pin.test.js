const test = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");
const { PinGuard, hashPin, verifyPin, loadRecord, isValidPinFormat, BASE_LOCK_MS } = require("../../desktop/debug/pin.js");

const tmp = () => fs.mkdtempSync(path.join(os.tmpdir(), "itol-pin-"));

test("PIN format is exactly 4 digits", () => {
  for (const ok of ["0000", "4826"]) assert.equal(isValidPinFormat(ok), true);
  for (const bad of ["123", "12345", "12a4", " 482", "", null, 4826]) assert.equal(isValidPinFormat(bad), false);
});

test("hash never contains the PIN and verifies only the right PIN", async () => {
  const record = await hashPin("4826");
  assert.ok(!JSON.stringify(record).includes("4826"));
  assert.equal(await verifyPin("4826", record), true);
  assert.equal(await verifyPin("4827", record), false);
  const other = await hashPin("4826");
  assert.notEqual(other.hash, record.hash, "salted: same PIN gives a different hash");
});

test("invalid or missing record disables the lock", async () => {
  const dir = tmp();
  fs.writeFileSync(path.join(dir, "bad.json"), "{\"hash\":\"x\"}");
  assert.equal(loadRecord(path.join(dir, "bad.json")), null);
  assert.equal(loadRecord(path.join(dir, "missing.json")), null);
  const guard = new PinGuard({ record: null, statePath: path.join(dir, "state.json") });
  assert.equal(guard.status().configured, false);
  assert.equal((await guard.attempt("4826")).reason, "not_configured");
});

test("5 wrong PINs lock it, lockout persists across restarts, doubles, and resets on success", async () => {
  const dir = tmp();
  const statePath = path.join(dir, "state.json");
  const record = await hashPin("4826");
  let clock = 1_000_000;
  const make = () => new PinGuard({ record, statePath, now: () => clock, failureDelayMs: 0 });

  let guard = make();
  for (let i = 0; i < 4; i += 1) assert.equal((await guard.attempt("1111")).reason, "wrong");
  assert.equal(guard.status().attemptsLeft, 1);
  const fifth = await guard.attempt("1111");
  assert.equal(fifth.reason, "locked");
  assert.equal(fifth.status.lockedForMs, BASE_LOCK_MS);

  guard = make(); // app restart
  assert.equal(guard.status().locked, true);
  assert.equal((await guard.attempt("4826")).reason, "locked", "even the right PIN is refused while locked");

  clock += BASE_LOCK_MS + 1;
  for (let i = 0; i < 5; i += 1) await guard.attempt("2222");
  assert.equal(guard.status().lockedForMs, BASE_LOCK_MS * 2, "second lockout doubles");

  clock += BASE_LOCK_MS * 2 + 1;
  assert.equal((await guard.attempt("4826")).ok, true);
  assert.deepEqual(JSON.parse(fs.readFileSync(statePath, "utf8")), { failures: 0, lockouts: 0, lockedUntil: 0 });
});

test("format errors do not count as attempts", async () => {
  const dir = tmp();
  const guard = new PinGuard({ record: await hashPin("4826"), statePath: path.join(dir, "s.json"), failureDelayMs: 0 });
  assert.equal((await guard.attempt("12")).reason, "format");
  assert.equal(guard.status().attemptsLeft, 5);
});
