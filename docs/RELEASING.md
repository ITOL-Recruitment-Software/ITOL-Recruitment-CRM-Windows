# Releasing the ITOL Recruitment CRM Windows app

This covers the **Windows desktop installer** only. Changes to the live PHP CRM on the server follow their own deployment and rollback steps; see the bottom of this page.

Nothing is published automatically. Every release is built by GitHub Actions, tested by a person, and then distributed by hand.

## 1. Before a release

- All changes for the release are merged into `main` through approved pull requests.
- The **CI result** check and the **Build Windows Desktop Installer** workflow are green on `main`.
- The Phase 1 and Phase 2 items on the roadmap (#20) for this release are closed.

## 2. Choose the version number

Use `MAJOR.MINOR.PATCH`:

| Change | Example |
|---|---|
| Bug fixes only | 1.0.0 → 1.0.1 |
| New features, backwards compatible | 1.0.1 → 1.1.0 |
| Change that needs users or IT to do something (new server address, new Windows requirement) | 1.1.0 → 2.0.0 |

## 3. Bump the version (pull request)

```powershell
git checkout -b release/v1.1.0 main
npm version 1.1.0 --no-git-tag-version   # updates package.json and package-lock.json
# write the release notes: .github/release-notes/v1.1.0.md
git add -A
git commit -m "Release v1.1.0"
git push -u origin release/v1.1.0
```

Write the release notes in `.github/release-notes/v1.1.0.md` (see the README in that folder): what changed for staff first, technical detail after. The **What's changed** list of merged pull requests is already there: the Update release notes workflow keeps it current after every merge. The release build uses this file as the GitHub Release text.

Open a pull request into `main`, list the changes since the last release in the description, and get it approved and merged.

## 4. Tag the release

After the version pull request is merged:

```powershell
git checkout main
git pull
git tag v1.1.0
git push origin v1.1.0
```

The tag starts the **Build Windows Desktop Installer** workflow. It fails if the tag doesn't match `package.json`. The workflow artifact contains:

- `ITOL-Recruitment-CRM-Setup-1.1.0.exe`
- `SHA256SUMS.txt`

Tag builds are kept for 90 days.

## 5. Test the installer (required)

Download the artifact and test on **Windows 10** and **Windows 11** (64-bit), each on a clean user profile if possible:

- [ ] The checksum matches `SHA256SUMS.txt` (`Get-FileHash .\ITOL-Recruitment-CRM-Setup-1.1.0.exe`)
- [ ] The installer shows ITOL as the publisher (signed builds) and the ITOL icon
- [ ] Installs to the chosen folder; desktop and Start menu shortcuts work
- [ ] The splash screen shows, then the CRM login page loads over HTTPS
- [ ] Log in with a **test account** and open contacts, a contact page and reports. Don't change production records.
- [ ] Uploaded files: a PDF opens in the app and a Word file downloads
- [ ] External links open in the default browser
- [ ] Disconnect the network: the error dialog appears and Retry works after reconnecting
- [ ] Opening the app a second time focuses the existing window
- [ ] Window size and position are remembered after closing and reopening
- [ ] Uninstall removes the app and its shortcuts
- [ ] Upgrading over the previous version keeps working

If any check fails, don't distribute the installer. Open an issue, fix it through a pull request, and release a new patch version.

## 6. Distribute

- The tag build has already created a **draft** GitHub Release with the `.exe` and `SHA256SUMS.txt` attached. Its text comes from `.github/release-notes/<tag>.md`. Open it under **Releases**, check it, and click **Publish release**.
- Publishing also sends it as an automatic update, within about 4 hours, to every installed app version that has automatic updates. Apps download it in the background and ask staff to restart (docs/APP_UPDATES.md). This is another reason to finish step 5 first.
- Publishing also makes it the download at **crm.itonlinelearning.com/download/windows/app** (a redirect in `.htaccess` to the release's fixed-name copy, `ITOL-Recruitment-CRM-Setup.exe`), straight away.
- Publishing makes it the download on the website (`website/`, hosted on Vercel) within about 5 minutes. Drafts and pre-releases are never offered there, so don't publish until step 5 has passed.
- Share the installer through the agreed internal channel (for example IT's software deployment tool or a shared drive). Don't send it as an email attachment.
- Keep the previous release's installer available.

## 7. Roll back

The desktop app only displays the CRM from the server and keeps no business data on the PC, so rolling back is safe:

1. Uninstall the faulty version, or install the previous one over it.
2. Install the previous release's `.exe` from its GitHub Release, or the previous tag's workflow artifact.
3. Open an issue that describes the fault, and mark the faulty GitHub Release as not recommended.

The user's saved window size and position (`%APPDATA%\ITOL Recruitment CRM\window-state.json`) is compatible across versions.

## Code signing

Unsigned installers trigger a Windows SmartScreen warning. To sign:

1. Buy an **OV or EV code-signing certificate** issued to the ITOL company name. EV certificates build SmartScreen trust immediately. Most certificates are now issued on a hardware token or a cloud signing service; check that the provider supports signing from CI.
2. For a `.pfx` certificate, add two repository secrets (Settings → Secrets and variables → Actions):
   - `WIN_CSC_LINK`: the `.pfx` file as base64 (`[Convert]::ToBase64String([IO.File]::ReadAllBytes("cert.pfx"))`)
   - `WIN_CSC_KEY_PASSWORD`: the `.pfx` password
3. The next build signs automatically; the "Report signature status" step shows `Valid`.
4. For a cloud signing service (for example Azure Trusted Signing), configure electron-builder's `win.azureSignOptions` instead. Make that change in a separate pull request.

Never commit a certificate or password to the repository.

## Live PHP CRM changes (server)

Server changes aren't part of the installer. For each server deployment:

1. Merge the approved pull request into `main`.
2. Back up the server files, including `actions/uploads/`, and the database before deploying.
3. Deploy to a staging copy first and test with test data.
4. Deploy to production. Note the deployed commit hash so you can return to it.
5. **Rollback:** redeploy the previous commit's files and restore from the backup if data was affected.
