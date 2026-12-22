# Desktop-only access

(Formerly `docs/DESKTOP_ONLY.md`, which now points here.)

The CRM can be set so that it opens only in the ITOL Recruitment CRM Windows app, not in a web browser.

## How it works

- The app sends a secret key in the `X-ITOL-Desktop-Key` header with every request to the CRM site, and to no other site.
- When `DESKTOP_APP_ONLY=true`, the server (`includes/desktop_only.php`, loaded by `config/config.php`) refuses any request without the right key.
- In a browser, the user sees a **Desktop app required** page, which tries to open the installed app with an `itol-crm://` link. The installer registers that link, and the app then opens the same CRM page.
  - If the page loses focus, the app most likely opened, and the page says **Continue in the desktop app**.
  - If nothing happens within 3 seconds, the page says the app doesn't seem to be installed and to **contact your administrator**. A browser can't check for certain whether an app is installed, so this is a best guess. The **Open the desktop app** button lets the user try again, for example after answering the browser's "Open ITOL Recruitment CRM?" prompt.
- AJAX and form requests from a browser get a `403` JSON error instead of the page.

## Turning it on

Order matters: turning the block on before staff have the new app would lock them out.

1. **Create a key** of 32 or more characters, for example with `openssl rand -hex 32`. Don't put it in chat, email or tickets.
2. **GitHub:** go to **Settings → Secrets and variables → Actions → New repository secret**. Name it `ITOL_APP_KEY` and paste the key as its value.
3. **Build** with the **Build Windows Desktop Installer** workflow ([ci-and-releases.md](ci-and-releases.md)), and install the new app on every PC that should have access.
4. **Server:** in `config/.env`, set:
   ```
   DESKTOP_APP_KEY=<the same key>
   DESKTOP_APP_ONLY=true
   DESKTOP_APP_CONTACT=it@your-company.com
   ```
   `DESKTOP_APP_CONTACT` is optional. If set, it's shown on the block page.
5. **Check:** open the CRM in a browser (you should see the block page) and in the app (it should work as normal).

To turn it off again, set `DESKTOP_APP_ONLY=false`. Nothing else changes.

If `DESKTOP_APP_ONLY=true` but `DESKTOP_APP_KEY` is missing or too short, the server refuses everyone, including the app, and writes the reason to the PHP error log.

## Changing the key

Change the secret, rebuild and install the new app everywhere, then change `DESKTOP_APP_KEY` on the server. Old builds stop working as soon as the server key changes, so this is also how to cut off a lost or stolen PC's copy of the app.

## Letting some pages through

If something outside the app needs to reach the CRM, such as a public candidate application form, list its script in `DESKTOP_APP_ALLOW_PATHS`, separated by commas:

```
DESKTOP_APP_ALLOW_PATHS=atsSystem/apply.php
```

Error pages under `pages/errors/`, and pages that don't load `config/config.php` (such as `pages/logout.php`), are never blocked. Images, CSS and JavaScript files aren't blocked either; they contain no CRM data.

## Development

With `npm start`, the app can use the key from the `ITOL_APP_KEY` environment variable (`set ITOL_APP_KEY=...` first). Release builds ignore it and use only the key packaged at build time (`desktop/app-key.json`, git-ignored).

## Limits

This is a strong deterrent, not a guarantee. The key is inside the installed app, so a technical user with the app could extract it and send it from a browser. Accounts are still protected by their passwords, and you can make a leaked key useless by changing it (see above). If you need each PC to be individually approved, that needs per-device registration, which this doesn't include.

## Files

| File | Purpose |
|---|---|
| `includes/desktop_only.php` | Server check and settings |
| `pages/errors/desktop_app_required.php` | Block page shown to browsers |
| `desktop/app-access.js` | App key loading and `itol-crm://` link handling |
| `desktop/main.js` | Sends the key; opens `itol-crm://` links |
| `tools/make-app-key.js` | Build step: `ITOL_APP_KEY` secret → `desktop/app-key.json` |
| `tests/desktop/app-access.test.js` | Unit tests (`npm test`) |

## Notes

- The check runs inside `config/config.php`, so it covers every page and action that loads the config. `.htaccess` redirects (such as `/download/windows/app`) run before PHP and are never blocked.
- The key comparison and the allow-list logic are in `desktop_only_decision()` in `includes/desktop_only.php`; the block page is `pages/errors/desktop_app_required.php`.
- The download website's `/download` link is a good thing to put in `DESKTOP_APP_CONTACT` or on the block page, so people know where to get the app ([download-website.md](download-website.md)).
