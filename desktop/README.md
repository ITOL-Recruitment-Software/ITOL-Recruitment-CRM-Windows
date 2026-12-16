# ITOL Recruitment CRM for Windows

The Windows application is a secure Electron desktop client for the existing ITOL Recruitment CRM, with a native Windows application menu, branded startup splash screen, and remembered window dimensions and position.

## Architecture

- The existing PHP CRM remains hosted on the secured ITOL web server.
- The existing MySQL/MariaDB database remains server-side.
- The desktop application opens the CRM over HTTPS.
- Candidate CVs, attachments, authentication and business data remain under the existing server-side controls.
- No database password or candidate file collection is packaged into the Windows installer.

This avoids distributing database credentials to employee computers and creating separate local copies of recruitment records.

## Development

Requirements:

- Windows 10 or later (64-bit)
- Node.js 20 or later
- Access to the deployed ITOL CRM over HTTPS

Run:

```powershell
npm install
npm start
```

The default CRM address is `https://crm.itonlinelearning.com`.

To use a different test server during development:

```powershell
$env:ITOL_CRM_URL = "https://your-crm-host.example"
npm start
```

The application rejects non-HTTPS CRM addresses.

## Build the Windows installer

```powershell
npm run build:win
```

The NSIS installer is written to `release/`. GitHub Actions can also build it through the **Build Windows Desktop Installer** workflow. The generated installer is published as a workflow artifact.

## Deployment requirements

- The CRM host must be reachable from employee computers.
- The server must use a valid TLS certificate.
- Authentication, role permissions, database access and file storage remain enforced by the PHP application.
- Test the deployed CRM in Electron before distributing the installer.
