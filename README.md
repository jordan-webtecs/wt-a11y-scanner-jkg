# WT Accessibility Scanner MVP

Internal MVP for scanning websites for accessibility issues and triaging the results in WordPress.

This repo contains two coordinated parts:
- a Node.js scanner service that uses Playwright and axe-core
- a WordPress plugin that stores scan data and provides the admin workflow UI

The project is intentionally narrow. It is not a certification platform, auto-remediation tool, or polished client reporting system.

Current project position:
- the Phase 5.5 baseline scan flow is implemented and working
- current work is focused on small admin/data usability improvements before Phase 6 rescan comparison

## Current Scope

Implemented in the current repo state:
- scanner service with:
  - single-page scan endpoint
  - authenticated job-based scan endpoints
  - manual URL list scans
  - sitemap and sitemap index scans
  - normalized axe results
  - preserved axe rule tags
- WordPress plugin with:
  - local site settings
  - scanner connection settings
  - scan submission
  - scan job list and detail
  - manual status refresh
  - manual results fetch
  - Action Scheduler-based polling when available
  - local scan URL and violation storage
  - grouped violations summary
  - grouped violation detail
  - single-violation workflow and notes editing
  - inline occurrence workflow and notes editing from grouped detail
  - grouped bulk workflow status updates
  - expandable occurrence details for selectors, snippets, and rule help
  - active-review-first grouped violations view
  - grouped violations filters for workflow status, severity, and rule ID
  - grouped violations filters for scan ID, page URL, and classification
  - grouped violations pagination
  - rescan comparison using stored fingerprints
  - derived scan state display:
    - `New`
    - `Persistent`
    - `Resolved`
  - derived violation classification display:
    - `WCAG A`
    - `WCAG AA`
    - `Best Practice`
    - `Other`

Not implemented yet:
- CSV export
- grouped bulk workflow editing

Current focus in practical terms:
- keep the existing scan flow working
- improve admin review usability in small slices
- defer broader reporting features

## Repo Layout

```text
docs/               Project docs, spec, decisions, and current state
scanner-service/    Node.js + TypeScript scanner service
wordpress-plugin/   WordPress plugin for admin UI, persistence, and workflow
```

## Architecture

The scanner service owns:
- page loading with Playwright
- axe execution
- scan job state
- normalized scan results

The scanner service persists job state and completed results to a small JSON store. By default this is `scanner-service/data/scan-jobs.json` when running from the scanner package. Set `SCANNER_JOB_STORE_PATH` to override it.

The WordPress plugin owns:
- admin UI
- scan submission
- polling orchestration
- result ingestion
- persistence
- workflow status and notes

For MVP, the plugin is single-site-per-install. Each WordPress install manages only its own local site record and scan data.

## Requirements

### Scanner service
- Node.js
- npm
- Playwright browser dependencies installed with `npx playwright install`

### WordPress plugin
- a local WordPress site
- admin access to that site
- Action Scheduler available if you want automatic polling

## Quick Start

### 1. Install scanner dependencies

```powershell
cd scanner-service
npm install
npx playwright install
```

### 2. Start the scanner service

Protected job endpoints require `SCANNER_API_KEY` to be present at process startup.

PowerShell example:

```powershell
cd C:\Users\elyss\Desktop\wt-a11y-scanner\scanner-service
$env:SCANNER_API_KEY = 'your-shared-key'
npm run dev
```

Or with a production build:

```powershell
cd C:\Users\elyss\Desktop\wt-a11y-scanner\scanner-service
$env:SCANNER_API_KEY = 'your-shared-key'
npm run build
npm start
```

Default scanner URL:

```text
http://127.0.0.1:3000
```

### 3. Install the WordPress plugin locally

Copy the `wordpress-plugin` directory into your local WordPress plugins directory and activate it in wp-admin.

The plugin menu appears as:

```text
Accessibility Scans
```

### 4. Configure WordPress plugin settings

In the plugin settings screen, set:
- Scanner Service Base URL: `http://127.0.0.1:3000`
- Shared API Key: the same key used for `SCANNER_API_KEY`

### 5. Optional but recommended: enable Action Scheduler

Automatic polling depends on Action Scheduler. If it is not loaded in your local WordPress site, scan submission can still succeed, but background polling will not be scheduled.

If you see:

```text
Action Scheduler is not available for background polling.
```

install and activate the Action Scheduler plugin in your local WordPress site, or use the manual scan detail actions:
- `Refresh Status`
- `Fetch Results`

This matches the current repo behavior:
- scan submission works without Action Scheduler
- automatic polling does not
- manual refresh/fetch actions remain available from Scan Detail

## Local Development Notes

### Windows PowerShell env vars

The scanner reads `SCANNER_API_KEY` once at startup from `process.env.SCANNER_API_KEY`.

That means:
- the variable must be set before Node starts
- restarting the scanner is required after changing the key
- setting `$env:SCANNER_API_KEY` in one PowerShell window does not affect a scanner already running from another window

### Common local check

If the scanner is listening but protected endpoints return:

```json
{"error":"Scanner API key is not configured on the server"}
```

the server was started without `SCANNER_API_KEY` and needs to be restarted from a shell where that variable is set.

### Quick scanner verification

PowerShell example against the authenticated job endpoint:

```powershell
$headers = @{ Authorization = 'Bearer your-shared-key' }
$body = '{"url":"https://example.com"}'
Invoke-RestMethod -Method Post -Uri 'http://127.0.0.1:3000/api/scans' -Headers $headers -ContentType 'application/json' -Body $body
```

## Data Model Notes

The WordPress plugin uses custom database tables:
- `wp_acc_sites`
- `wp_acc_scans`
- `wp_acc_scan_urls`
- `wp_acc_violations`

Violations store:
- rule ID
- impact
- description/help/help URL
- HTML snippet
- selector target JSON
- fingerprint
- workflow status
- notes
- preserved axe tags

On completed result ingestion, WordPress matches recurring issues by fingerprint, carries forward unresolved workflow status and notes, and marks prior non-ignored issues as resolved when they disappear from successfully scanned pages.

The admin UI derives a display classification from stored axe tags using the current MVP rule:
- `WCAG A` if tags contain `wcag2a` or `wcag21a`
- else `WCAG AA` if tags contain `wcag2aa` or `wcag21aa`
- else `Best Practice` when usable tags exist
- `Other` only when tags are missing or unusable

## Important MVP Constraints

Keep scope narrow. This repo intentionally does not include:
- auto-fixing
- AI remediation
- PDF scanning
- authenticated flow testing
- screenshots
- Jira/Asana integrations
- client-facing dashboards
- template-level grouping UI

## Additional Docs

- [Project Context](docs/PROJECT_CONTEXT.md)
- [Current State](docs/CURRENT_STATE.md)
- [Tasks](docs/TASKS.md)
- [Decisions](docs/DECISIONS.md)
- [Spec](docs/SPEC.md)
- [Scanner Service README](scanner-service/README.md)
