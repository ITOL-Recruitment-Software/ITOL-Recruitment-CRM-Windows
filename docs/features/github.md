# GitHub students

## Purpose

Lets recruitment advisors see, for students on the technical courses, their GitHub profile link, their contribution activity and the programming languages they use, so they can judge what each student knows.

Courses covered (`github_course_labels()` in `includes/github.php`): **Data Analysis** (`Data`), **Coding** (`Coding`) and **AI Engineering** (`AI_Engineer`). Other spellings found in `contacts.course` are matched too (`github_course_db_values()`, `github_course_code()`).

## What users see

- **Contacts → GitHub students tab** (`contacts.php?tab=github`): the students on those three courses, the students on those three courses as cards.
  - **Filters:** All / Data Analysis / Coding / AI Engineering switch with counts (`gh_course`), Any / Has GitHub / No GitHub link (`gh_link=yes|no`), search (also matches the GitHub link), and an advisor filter for bosses (`assigned_user`). The tab badge counts the tech students you can see.
  - **Each card:** avatar, name (opens the student), course badge, advisor, GitHub username, a mini heatmap of recent weeks, contributions in the last year, the top 3 languages, and "last active".
  - **Other states:** students without a link show "No GitHub link — Add one" (opens their page with the GitHub field ready, `contact_preview.php?id=N&add=github`). A link that isn't a profile address shows "Fix the link". Users that don't exist show "not found".
  - **Loading:** cards fill in progressively: saved data first, then missing or old ones are fetched three at a time as they scroll into view.
- **Student page → GitHub card:** shown when the student has a GitHub link or is on one of the three courses. The profile link comes from `contacts.github`, edited in the Social links popup or Edit Contact. The card contains:
  - **Header:** avatar, name and username, "On GitHub since", **View profile**, and **Refresh** with "Updated N min ago". Refresh fetches again, at most once every 10 minutes.
  - **Number tiles:** contributions (last 12 months), current streak, longest streak, public repos and followers.
  - **Contribution grid:** a full year, GitHub-style. It has month labels, Mon/Wed/Fri labels, a Less–More colour key, and tooltips on hover or keyboard focus (Tab to the grid, then use the arrow keys). On narrow screens it scrolls and starts at the newest weeks.
  - **Languages:** a colour bar and a list with percentages ("<1%" for tiny shares; anything under 0.5% goes into Other), plus a summary such as "Mostly Python and SQL".
  - **Recent repositories:** the 5 most recently updated, with language, stars and "updated N days ago".
  - **Messages instead of the card:** "user not found", "invalid link", "GitHub is busy" (older saved data is shown with a note), and "last 90 days only" (when the yearly calendar couldn't be read and recent public activity is used instead).
  - **Tech students with no link** see an **Add GitHub link** button that opens the Social links popup.

The page header on the student page is also a card: name and badges, the Back / ATS check / Edit buttons, then Notes and the status switches.

## Who can use it

`actions/github_profile.php` reads the role from the database: staff only for their own students (`contacts.assigned_user`), everyone else for any student. The tab follows the same rule as the other Contacts tabs. A staff member who opens another advisor's student sees "GitHub activity not available" and a plain link to the profile.

## How it works

- The GitHub username is taken from whatever link is saved in `contacts.github` (`github_username_from_url()`); invalid or reserved names are refused.
- `github_profile_summary()` fetches the profile, repositories, languages and the contribution calendar from `api.github.com` and `github.com` only, with 5-second timeouts and no redirects.
- Results are cached for 6 hours (`GITHUB_CACHE_TTL`) in `<system temp>/abs_dash_cache/github/<username>.json`. A network attempt is made at most once every 10 minutes per username (`GITHUB_REFRESH_GAP`), including forced refreshes. If GitHub fails or rate-limits, the old data is shown with a warning.
- The Contacts tab only reads the cache (`?contact_ids=…`, up to 20 at a time), so the list never waits on GitHub.

### API: `actions/github_profile.php` (GET)

| Request | Returns |
|---|---|
| `?contact_id=N` | The full summary for one student |
| `?contact_id=N&compact=1` | The short version used on cards |
| `?contact_id=N&refresh=1` | Fetch again now; needs the `X-CSRF-Token` header; 429 if too soon |
| `?contact_ids=1,2,3` | Cache only, up to 20 ids |

Errors: 401 signed out, 403 not your student or bad token, 404 no such contact, 422 no or invalid GitHub link, 429 refresh too soon, 503 GitHub or database unavailable.

## Settings

| Key (`config/.env`) | Default | Meaning |
|---|---|---|
| `GITHUB_TOKEN` | empty | Optional. A read-only GitHub token raises the API limit from 60 to 5,000 requests an hour and enables exact language sizes. Only ever sent to `api.github.com`. Never commit it. |

## Files

| File | Role |
|---|---|
| `includes/github.php` | Course matching, username parsing, language and calendar helpers (pure, tested), network and cache |
| `actions/github_profile.php` | JSON API |
| `pages/contacts.php` | GitHub students tab |
| `pages/contact_preview.php` | GitHub card |
| `assets/css/github.css`, `assets/js/github.js` | Styles and behaviour (contribution grid, languages) |
| `tests/github/github_test.php` | Tests (also run in CI) |

## Common edits

| To change… | Edit |
|---|---|
| Which courses count as tech courses | `github_course_labels()`, `github_course_db_values()`, `github_course_code()` in `includes/github.php` |
| Cache time / refresh gap | `GITHUB_CACHE_TTL`, `GITHUB_REFRESH_GAP` |
| Number of languages listed | `GITHUB_LANG_TOP` |
| Language colours | `github_language_color()` |

## Deploying

No database change is needed. Upload all of these together:
- `includes/github.php`;
- `actions/github_profile.php`;
- `assets/css/github.css`;
- `assets/js/github.js`;
- `pages/contacts.php`;
- `pages/contact_preview.php`.

Both pages need `includes/github.php`, so uploading them without it causes a 500 error. Adding `GITHUB_TOKEN` to `config/.env` is recommended when there are more than about 25 students with links.

## Troubleshooting

| Symptom | Cause and fix |
|---|---|
| "GitHub is busy — try later" | GitHub's hourly limit for unauthenticated requests (60) was reached. Saved data is shown where there is any. Add `GITHUB_TOKEN`, or wait. |
| "GitHub user … not found" | The link has a typo, or the account was renamed or deleted. Fix the link on the student's page. |
| "GitHub link isn't a profile address" | The link points to something else, for example a repository's settings page. Use `https://github.com/<username>`. Repository links such as `github.com/user/repo` are accepted and use the owner. |
| Grid shows "last 90 days only" | The yearly calendar page couldn't be read, so recent public activity was used instead. If this happens for everyone, GitHub may have changed that page; check `github_parse_contributions()`. |
| Numbers look out of date | Data is saved for 6 hours. Click Refresh, or delete `<system temp>/abs_dash_cache/github/`. |
| Private contributions missing | GitHub only shows private contributions if the student turns on "Include private contributions on my profile" in their GitHub settings. |

API cost: about 2 requests per student every 6 hours without a token (3 when the calendar falls back), and up to 14 with a token.
