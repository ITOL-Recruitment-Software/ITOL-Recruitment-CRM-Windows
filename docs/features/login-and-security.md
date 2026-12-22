# Sign-in, sign-out and My Profile

For the security design as a whole (roles, CSRF, uploads, headers), see [security.md](../security.md).

## Signing in (`pages/Login.php`)

- Username and password. There is no sign-up and no "forgot password": a boss resets passwords in Settings → Users.
- Wrong username, wrong password and deactivated account all show the same message: "Invalid username or password!".
- **Lockout:** 5 failed attempts for a username within 15 minutes blocks that username for 15 minutes ("Too many failed attempts…"). Counted from `login_logs`.
- Every attempt is written to `login_logs` with status `success`, `failed`, `inactive` or `locked_out`. Bosses see the last 15 in Settings → Security.
- On success the session gets `user_id`, `username`, `role` and `developer_mode` (true for the developer role), the session id is regenerated, and every role goes to the dashboard.
- Passwords are checked with `password_verify()` against `users.password` (`password_hash()` hashes). An unknown username still runs a dummy check so the response time doesn't reveal whether the user exists.
- The page creates the `users` and `login_logs` tables if they don't exist (a fallback for a brand-new database).
- In December 2026 the HubSpot and Microsoft buttons, the "Keep me signed in" box (it did nothing) and dead footer links were removed; wrong-password messages now show; the field is labelled Username; the show-password button works.

`pages/Login.php` defines `DEV_MODE` as `false`. Nothing reads it at the moment.

## Staying signed in

- Pages sign the user out after **2 hours without activity** (`$timeout = 7200` near the top of each page, using `$_SESSION['LAST_ACTIVITY']`).
- Most pages also limit each user to 100 page loads a minute (search for `rate_limit_`).
- Cookie settings depend on the page that starts the session. Sign-in and the newer pages (Tasks, Calendar, News, Notifications, Support, Settings) use HTTP-only, secure on HTTPS, SameSite=Strict. The dashboard sets secure, HTTP-only, SameSite=Lax. The older pages (Contacts, student page, Edit Contact, Reports, ATS) call `session_start()` with PHP's defaults.

## Signing out (`pages/logout.php`)

Clears and destroys the session and goes to the sign-in page. It doesn't load `config/config.php`, so desktop-only mode never blocks it.

## My Profile

Every page's profile menu has **My Profile**, a popup (`includes/profile_modal.php`, script in `assets/js/crm-modal.js`) where users change:

- their email (required, must be valid);
- their profile picture, as a **URL** (blank uses `assets/img/ProfileLogo.jpg`);
- their password (optional, 8+ characters).

It posts to `actions/update_profile.php` with a CSRF token. Username, role and department can only be changed by a boss in Settings.

## Files

| File | Role |
|---|---|
| `pages/Login.php` | Sign-in page and handler |
| `assets/css/login.css` | Styles |
| `pages/logout.php` | Sign-out |
| `includes/profile_modal.php`, `assets/js/crm-modal.js`, `actions/update_profile.php` | My Profile |

## Common edits

| To change… | Edit |
|---|---|
| Lockout: attempts and minutes | `$max_failed_attempts` and `$lockout_minutes` in `pages/Login.php` |
| Inactivity timeout | `$timeout = 7200` in every page (search for it; it is repeated in each page) |
| Where users land after sign-in | `header("Location: Boss_dashboard.php")` in `pages/Login.php` |
| Default profile picture | `assets/img/ProfileLogo.jpg` |

## Known limits and notes

- Sign-in and sign-out have no CSRF protection (low risk; noted in the debug review).
- The timeout is copied into every page rather than shared, so changing it means editing each page.
