# ITOL Recruitment CRM

The private CRM the ITOL / ABS recruitment team uses to manage students from enrolment to job placement: contacts, workflow, placements, tasks, calendar, reports, an ATS CV checker, notifications and support tickets.

This repository holds:

- **The CRM**: a PHP 8.1 web application (mysqli, no framework) hosted on cPanel/Apache at `crm.itonlinelearning.com` (`pages/`, `actions/`, `includes/`, `config/`, `assets/`, `database/`).
- **The Windows app**: an Electron desktop app that opens the CRM, with automatic updates from GitHub Releases (`desktop/`).
- **The download website**: a Vercel page for the Windows installer (`website/`).
- **Automation**: GitHub Actions for checks, installer builds and release notes (`.github/`, `tools/`).

## Documentation

**Start at [docs/README.md](docs/README.md).** It is the source of truth for the whole project: what each part does, where it lives in the code, and how to change it safely. Useful entry points:

- [docs/overview.md](docs/overview.md): what the CRM does and who can do what, in plain English
- [docs/how-to.md](docs/how-to.md): recipes for common small changes
- [docs/setup-local.md](docs/setup-local.md): running it on your own PC
- [docs/deployment.md](docs/deployment.md): putting changes live
- [docs/troubleshooting.md](docs/troubleshooting.md): when something goes wrong

## Quick start (local)

1. Copy `config/.env.example` to `config/.env` and set the database settings.
2. Create the database tables ([docs/database.md](docs/database.md)).
3. Run `php -S localhost:8000` in this folder and open `http://localhost:8000/pages/Login.php`.

Full steps: [docs/setup-local.md](docs/setup-local.md).

## Requirements

- PHP 8.1+ with mysqli, mbstring, curl, openssl, fileinfo
- MySQL or MariaDB
- Apache (`.htaccess`) for production
- Node.js 22+ for the tests and the Windows app

## Developed By Darren van der velde >__<
