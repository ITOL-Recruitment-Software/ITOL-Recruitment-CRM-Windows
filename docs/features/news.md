# News

`pages/news.php`: UK job-market and further-education news, and useful links for candidates.

## What users see

- A featured lead story and a searchable grid of stories from the last 7 days, with a source filter.
- **Refresh** fetches the news again (`news.php?refresh=1`), but only if the saved copy is at least 5 minutes old (`NEWS_MIN_REFRESH`). If every source fails, the last saved stories are kept and a message says so.
- **Useful links** on the right: National Careers Service, Find a job (GOV.UK), Working, jobs & pensions (GOV.UK), ACAS, Citizens Advice: Work, Prospects.
- The dashboard shows the top three headlines from the same cache.

Everyone can use it; there is no role difference.

## How the news is fetched

`includes/news.php` → `crm_job_news()`:

- Three sources are fetched in parallel: freenewsapi.ai (a search for UK employment terms), Google News RSS (a similar search) and the FE News feed (`https://www.fenews.co.uk/feed/`).
- Stories are filtered to the last 7 days and de-duplicated.
- The result is cached for 30 minutes in `<system temp>/abs_dash_cache/job_news.json`. A page load therefore waits on the network at most once every 30 minutes (about 3 seconds).
- `crm_job_news_cached()` reads only the cache and never waits; the dashboard uses it, so the dashboard never slows down because of news.

No API keys are needed.

## Files

| File | Role |
|---|---|
| `pages/news.php` | Page, refresh, useful links (`$usefulLinks`) |
| `includes/news.php` | Fetching, filtering, cache |
| `assets/css/news.css` | Styles |

## Common edits

| To change… | Edit |
|---|---|
| The useful links | `$usefulLinks` in `pages/news.php`: `[url, icon, label, description]` |
| News sources or search terms | `$urls` and the queries in `crm_job_news()` |
| How long news is cached | The `$ttl` default of `crm_job_news()` (1800 seconds) |
| How often Refresh may run | `NEWS_MIN_REFRESH` in `pages/news.php` |
| How many headlines on the dashboard | `array_slice(crm_job_news_cached()['items'], 0, 3)` in `pages/Boss_dashboard.php` |

If the page is empty, see [troubleshooting.md](../troubleshooting.md#news-is-empty).
