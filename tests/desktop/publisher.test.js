"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const pkg = require("../../package.json");

const PUBLISHER = "Darren van der velde";

test("the app names its publisher (shown in Windows file details and Apps list)", () => {
  // electron-builder uses author.name as the Windows CompanyName and the
  // uninstall entry's Publisher.
  assert.equal(pkg.author?.name, PUBLISHER);
  assert.match(pkg.build.copyright, new RegExp(PUBLISHER));
  // electron-builder can't expand ${...} macros in the copyright (the build fails).
  assert.doesNotMatch(pkg.build.copyright, /\$\{/);
});

test("auto-update is not tied to a signing name while installers may be unsigned", () => {
  // win.publisherName makes electron-updater refuse updates whose signature
  // doesn't match. Only add it once every release is code-signed with a
  // certificate issued to that exact name (docs/ci-and-releases.md#code-signing).
  assert.equal(pkg.build.win?.publisherName, undefined);
});
