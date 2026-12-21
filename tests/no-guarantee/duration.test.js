// Course duration in the browser must match the server (includes/no_guarantee.php,
// checked against the same cases by tests/no-guarantee/no_guarantee_test.php).
const test = require("node:test");
const assert = require("node:assert/strict");
const { courseDuration } = require("../../assets/js/no-guarantee.js");
const cases = require("./durations.json");

test("course duration matches the shared cases", () => {
  for (const c of cases) {
    const got = courseDuration(c.enrolled, c.passed);
    const want = c.days === null ? null : { days: c.days, label: c.label };
    assert.deepEqual(got, want, `${c.enrolled} -> ${c.passed}`);
  }
});
