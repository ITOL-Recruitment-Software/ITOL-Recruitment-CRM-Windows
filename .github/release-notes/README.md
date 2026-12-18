# Release notes

One file per version, named after its tag: `v1.0.1.md`, `v1.1.0.md` and so on.

When a release tag is pushed, the **Build Windows Desktop Installer** workflow (`.github/workflows/windows-desktop.yml`) uses that file as the text of the GitHub Release. If the release already exists, the workflow replaces its text with the file. Add the file in the same pull request that bumps the version (docs/RELEASING.md, step 3).

Write for staff and managers: what changed for them, and what they need to do. Technical detail goes under its own heading at the end.
