# Festive themes (Christmas and New Year)

## What users see

| Season | Dates (server date) | Look |
|---|---|---|
| **Christmas** | 1–27 December | Twinkling fairy lights under the top bar, gentle snowfall, a red date and 🎄 on the dashboard greeting, and "N days until Christmas" in the dashboard summary (1–24 Dec) |
| **New Year** | 28 December – 3 January | A gold shimmer line under the top bar, drifting gold and silver sparkles, ✨ on the greeting. On 31 Dec and 1 Jan, a short confetti burst on the first page opened that day |

Festive greetings on the dashboard replace "Good morning/afternoon/evening":

| Date | Greeting |
|---|---|
| 24 Dec | Happy Christmas Eve |
| 25–26 Dec | Merry Christmas |
| 31 Dec | Happy New Year's Eve |
| 1–2 Jan | Happy New Year |

The themes work on every page that uses the shared page head, including Login, and in light and dark mode. Nothing moves for people whose system asks for reduced motion: the lights stay lit but don't twinkle, and there's no snow or sparkles. Nothing festive is printed. The snow and sparkles never block clicks.

## Turning it off

- **For yourself:** open the account menu (your initials or photo, top right) and click **Christmas theme: On** (or **New Year theme: On**) to turn it off. It's saved on that device (`localStorage` key `crm-festive` = `off`). Click again to turn it back on.
- **For everyone:** Settings → System → **Festive themes** (bosses), setting key `festive_theme` in `config/data/settings.json`. It's on by default. When it's off, the festive files aren't loaded at all and the greeting stays normal.
- **Preview** at any time of year by adding `?season=christmas` or `?season=newyear` to any page address. This works even when the setting is off.

## How it works

| File | Role |
|---|---|
| `includes/seasonal.php` | `crm_season_for(date)` gives the season for a date; `crm_season()` applies the preview, the setting and today's date; `crm_festive_greeting(date)`; `crm_christmas_countdown(date)` |
| `includes/ui.php` | `crm_head_assets()` sets `<html data-season-available>` and, unless turned off on the device, `data-season` before the page draws, then loads the two files below (only in season) |
| `assets/css/seasonal.css` | The on/off button, lights, shimmer, snow layer and greeting touches |
| `assets/js/seasonal.js` | Adds the button, the lights (count fits the window width), the snow/sparkle canvas (about 30 frames a second, paused when the tab is hidden) and the confetti burst |
| `includes/app_settings.php`, `pages/settings.php` | The `festive_theme` switch |
| `pages/Boss_dashboard.php` | Festive greeting and Christmas countdown |
| `tests/seasonal/seasonal_test.php` | Tests for the dates, greetings and countdown (run in CI) |

## Common edits

| To change… | Edit |
|---|---|
| Season dates | `crm_season_for()` in `includes/seasonal.php` (and this page) |
| Greetings | `crm_festive_greeting()` |
| Light colours | `.season-bulb--red/green/gold/blue` in `assets/css/seasonal.css`; the order is `colours` in `drawLights()` |
| Amount of snow or sparkles | `target` in `sizeCanvas()` in `assets/js/seasonal.js` |
| Confetti days | `burstConfetti()` |

## Deploying

No database change is needed. Upload `includes/seasonal.php`, `includes/ui.php`, `includes/app_settings.php`, `assets/css/seasonal.css`, `assets/js/seasonal.js` and `assets/css/icons.css` (adds `bi-snowflake`), plus `pages/settings.php` and `pages/Boss_dashboard.php`. `includes/ui.php` only loads `seasonal.php` if it exists, so uploading `ui.php` first can't break pages. Don't upload `config/data/settings.json`, because that would reset the live switches.
