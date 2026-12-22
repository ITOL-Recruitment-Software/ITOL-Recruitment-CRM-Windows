# Release notes

One file per version, named after its tag: `v1.0.1.md`, `v1.1.0.md` and so on.

When a release tag is pushed, the **Build Windows Desktop Installer** workflow (`.github/workflows/windows-desktop.yml`) uses that file as the text of the GitHub Release. If the release already exists, the workflow replaces its text with the file. Add the file in the same pull request that bumps the version (docs/RELEASING.md, step 3).

Write for staff and managers: what changed for them, and what they need to do. Technical detail goes under its own heading at the end.

## Updated automatically after every merge

The **Update release notes** workflow (`.github/workflows/release-notes.yml`) runs after every pull request is merged into `main`. It rewrites the **What's changed** section of the next version's file, the part between `<!-- auto-release-notes:start -->` and `<!-- auto-release-notes:end -->`, with every pull request merged since the last release tag. It groups them into **New and improved** and **Fixes** and links each one.

- **Which file:** the version in `package.json`, for example `v1.1.0.md`. If that version is already tagged, the next patch version gets the notes instead, until someone bumps `package.json`. A missing file is created.
- **Wording:** a pull request can give its own line in a `## Release notes` section of its description (see the pull request template). Write `none` there, or add the `skip-release-notes` label, to leave it out. Otherwise the title is used. Titles starting with "Fix" are listed under Fixes.
- **Your own text is kept:** anything outside the markers stays as you wrote it, such as the **For staff** summary. Write that summary before tagging.
- **Run it by hand:** Actions → Update release notes → Run workflow.

The generator is `tools/release-notes.js`, tested in `tests/release-notes/`.
