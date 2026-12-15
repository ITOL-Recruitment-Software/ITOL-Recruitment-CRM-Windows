# ITOL Recruitment CRM for Windows

The desktop shell runs the existing PHP CRM in a dedicated Electron window. The PHP application remains the source of the CRM pages and business logic.

## Development prerequisites

- Windows 10 or later (64-bit)
- Node.js 20 or later
- PHP 8.0 or later with the MySQLi extension enabled
- Access to the organisation's MySQL/MariaDB CRM database

## Run locally

From the repository root:

```powershell
npm install
npm start
```

The desktop shell starts PHP on a randomly selected localhost port and opens the existing CRM login page.

If PHP is not on PATH, set its executable explicitly:

```powershell
$env:ITOL_PHP_PATH = "C:\path\to\php.exe"
npm start
```

## Build the Windows installer

```powershell
npm run dist:win
```

The installer is written to the `release` directory.

## Database configuration

The desktop application is intended to connect to the shared organisation database. Configure database credentials through environment variables or the application's protected configuration mechanism. Never commit real database credentials or API keys.

## Packaging status

This is the initial desktop foundation. A production release still needs a managed PHP runtime, secure per-machine configuration, writable storage for candidate uploads, and end-to-end testing of authentication, file handling, integrations and database connectivity. Candidate uploads and profile image folders are deliberately excluded from the installer.
