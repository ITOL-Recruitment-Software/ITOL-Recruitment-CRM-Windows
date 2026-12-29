# Sign-in, sign-out and My Profile

For the security design as a whole (roles, CSRF, uploads, headers), see [security.md](../security.md).

## Signing in (`pages/Login.php`)

- Username and password. There is no sign-up and no "forgot password": a boss resets passwords in Settings → Users.
- Messages at the top: errors in red; "Your session has ended" and "You've signed out" in teal.
- Wrong username, wrong password and deactivated account all show the same message: "Invalid username or password!".
- **Lockout:** 5 failed attempts for a username within 15 minutes blocks that username for 15 minutes ("Too many failed attempts…"). Also, 30 failed attempts from one computer (IP address) within 15 minutes blocks that computer ("Too many failed attempts from this computer…"), once `login_logs` has the `ip_address` column (migration `2027_01_07_login_security.sql`). Counted from `login_logs`.
- The form has a CSRF token; if it's missing or old the page says "The sign-in form expired. Please try again."
- Every attempt is written to `login_logs` with status `success`, `failed`, `inactive`, `locked_out` or `ip_locked`, and the IP address when the column exists. Bosses see the last 15 in Settings → Security.
- On success the session gets `user_id`, `username`, `role` and `developer_mode` (true for the developer role), the session id and CSRF token are renewed, and every role goes to the dashboard.
- Passwords are checked with `password_verify()` against `users.password` (`password_hash()` hashes). An unknown username still runs a dummy check so the response time doesn't reveal whether the user exists.
- The page creates the `users` and `login_logs` tables if they don't exist (a fallback for a brand-new database).
- In December 2026 the HubSpot and Microsoft buttons, the "Keep me signed in" box (it did nothing) and dead footer links were removed; wrong-password messages now show; the field is labelled Username; the show-password button works.

`pages/Login.php` defines `DEV_MODE` as `false`. Nothing reads it at the moment.

## Staying signed in

- Pages sign the user out after **2 hours without activity** (`$timeout = 7200` near the top of each page, using `$_SESSION['LAST_ACTIVITY']`).
- **Every request checks the account** (`crm_session_guard()` in `includes/auth_security.php`, run by `config/config.php`): if the user was deactivated or deleted, the session ends straight away (pages go to the sign-in page with "Your session has ended. Please sign in again."; actions answer 401). If their role changed, the session takes the new role.
- Most pages also limit each user to 100 page loads a minute (search for `rate_limit_`).
- Cookie settings depend on the page that starts the session. Sign-in and the newer pages (Tasks, Calendar, News, Notifications, Support, Settings) use HTTP-only, secure on HTTPS, SameSite=Strict. The dashboard sets secure, HTTP-only, SameSite=Lax. The older pages (Contacts, student page, Edit Contact, Reports, ATS) call `session_start()` with PHP's defaults.

## Signing out (`pages/logout.php`)

Clears and destroys the session, removes the session cookie, and goes to the sign-in page, which says "You've signed out." It doesn't load `config/config.php`, so desktop-only mode never blocks it.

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
| `includes/auth_security.php` | Session check on every request, lockout counts, attempt logging |
| `tests/auth/auth_test.php` | Tests |
| `includes/profile_modal.php`, `assets/js/crm-modal.js`, `actions/update_profile.php` | My Profile |

## Common edits

| To change… | Edit |
|---|---|
| Lockout: attempts and minutes | `AUTH_USER_MAX_FAILED`, `AUTH_IP_MAX_FAILED` and `AUTH_LOCK_MINUTES` in `includes/auth_security.php` |
| Inactivity timeout | `$timeout = 7200` in every page (search for it; it is repeated in each page) |
| Where users land after sign-in | `header("Location: Boss_dashboard.php")` in `pages/Login.php` |
| Default profile picture | `assets/img/ProfileLogo.jpg` |

## Known limits and notes

- Sign-out is a plain link without CSRF protection (low risk). Sign-in has it.
- The timeout is copied into every page rather than shared, so changing it means editing each page.
