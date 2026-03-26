# Editorial Analytics Plugin — Development Guide

## Project Location

```
~/Downloads/ojs-3.4.0-8/plugins/generic/editorialAnalytics/
```

Open the **parent OJS folder** as your VS Code workspace for full IDE support:

```
File → Open Folder → ~/Downloads/ojs-3.4.0-8
```

This gives autocompletion, go-to-definition, and type checking against all OJS 3.4 core classes (`PKP\plugins\GenericPlugin`, `TemplateManager`, `Hook`, `Application`, etc.).

---

## Current Version: 1.8.0

### Architecture Overview

OJS 3.4's Submissions page is a **Vue.js SPA** — no Smarty template hooks (`TemplateManager::display`, `LoadHandler`) fire for it. The v1.8.0 solution:

1. **PHP** hooks `TemplateManager::fetch` — fires on backend header templates (`header.tpl`, `headerHead.tpl`, `backend.tpl`)
2. Injects an inline `<script>` that stores URL config in `window.__eaSpCfg`
3. Script checks `window.location.pathname` for `/submissions` or `/dashboard`
4. If matched, dynamically loads external `submissionsPanel.js` + `submissionsPanel.css`
5. JS polls for Vue-rendered container with `setInterval` (30 retries × 300ms)

### Two Independent Features

| Feature | Hook | Template/Asset | Console Tag |
|---|---|---|---|
| **Journal-wide analytics panel** (Submissions page) | `TemplateManager::fetch` | `submissionsPanel.js` + `.css` (external) | `[EA-GLOBAL]`, `[EA-SP]` |
| **Per-submission author cards** (Workflow tab) | `Template::Workflow::Publication` | `workflowTab.tpl` (Smarty) | `[EA-WF]` |

---

## File Structure

```
editorialAnalytics/
├── EditorialAnalyticsPlugin.php    # Main plugin class (hooks, injection)
├── EditorialAnalyticsHandler.php   # Page handler (routes, API endpoints)
├── version.xml                     # Plugin version (1.8.0)
├── scheduledTasks.xml              # Cron task definitions
├── assets/
│   ├── css/
│   │   ├── editorial-analytics.css # Dashboard/submissions list styles
│   │   └── submissionsPanel.css    # v1.8.0 standalone panel CSS
│   └── js/
│       ├── submissionsPanel.js     # v1.8.0 standalone panel JS (no Smarty)
│       ├── dashboard.js            # Dashboard page JS
│       ├── submissions.js          # Submissions list page JS
│       └── workflowPanel.js        # Workflow tab JS
├── classes/
│   ├── OpenAlexClient.php          # OpenAlex API integration
│   ├── EnrichedAuthorDAO.php       # Author data access
│   ├── AnalyticsSubmissionDAO.php  # Submission analytics data access
│   └── SyncLogDAO.php              # Sync log data access
├── controllers/grid/form/
│   └── AnalyticsSettingsForm.php   # Plugin settings form
├── templates/
│   ├── workflowTab.tpl             # Per-submission author cards (Smarty)
│   ├── submissionsPanel.tpl        # OBSOLETE (kept for reference, not used in v1.8.0)
│   ├── dashboard.tpl               # Full dashboard page
│   ├── submissions.tpl             # Submissions list page
│   └── settingsForm.tpl            # Settings form
├── Schema/
│   └── EditorialAnalyticsSchemaMigration.php  # DB migration
└── locale/                         # i18n files
```

---

## Key Classes & Methods

### EditorialAnalyticsPlugin.php

| Method | Purpose |
|---|---|
| `register()` | Registers DAOs, hooks, auto-migration |
| `injectGlobalScript()` | **v1.8.0** — hooks `TemplateManager::fetch`, injects inline script for pathname-based panel loading |
| `setupPageHandler()` | Routes `/editorialAnalytics/*` to handler |
| `addWorkflowTab()` | Injects author cards into workflow Publication tab |
| `ensureSyncOffsetColumn()` | Auto-migration for sync_offset column |
| `log()` | Writes to `files_dir/editorialAnalytics.log` |

### EditorialAnalyticsHandler.php

Key operations (routes):
- `dashboardData` — JSON: KPIs, charts, last sync info
- `syncStart` — Begins chunked sync, returns `sync_id` + `total`
- `syncChunk` — Processes next chunk, returns progress
- `submissionPanel` — Per-submission author data (JSON)
- `confirmMatch` / `rejectMatch` / `disambiguate` — Author matching
- `researchAuthor` — OpenAlex lookup for a single author
- `exportCsv` / `exportPdf` — Data export

---

## Building for Deployment

From the **parent** of the plugin folder:

```bash
cd ~/Downloads/ojs-3.4.0-8/plugins/generic
tar czf editorialAnalytics-v1.8.0.tar.gz \
  --exclude='*.tar.gz' \
  --exclude='.git' \
  --exclude='.DS_Store' \
  --exclude='__MACOSX' \
  editorialAnalytics/
```

Verify flat structure (no nesting):

```bash
tar tzf editorialAnalytics-v1.8.0.tar.gz | head -10
# Should show: editorialAnalytics/EditorialAnalyticsPlugin.php (NOT editorialAnalytics/editorialAnalytics/...)
```

---

## Deploying to Server

**Server**: `mesopotamian.press/journals` (Hostinger, no SSH — use File Manager)
**Path**: `/home/u273879158/domains/mesopotamian.press/public_html/journals/plugins/generic/`

1. **DELETE** entire `editorialAnalytics/` folder on server
2. **Upload** the `.tar.gz` into `plugins/generic/`
3. **Extract** via File Manager
4. **Delete** all files inside `cache/t_compile/` (Smarty compiled templates)
5. **Purge** Hostinger Cache Manager → Purge All
6. **Hard refresh** browser: Cmd+Shift+R

### Console Verification (F12)

On any backend page:
- `[EA-GLOBAL] v1.8.0 header injection OK` — PHP hook fired

On Submissions page specifically:
- `[EA-GLOBAL] Submissions page detected — loading panel assets`
- `[EA-SP] submissionsPanel.js loaded`
- `[EA-SP] Panel inserted`

On Workflow tab:
- `[EA-WF]` logs with author data

---

## Database Tables

| Table | Purpose |
|---|---|
| `ea_submissions` | Cached submission metadata |
| `ea_enriched_authors` | OpenAlex-enriched author profiles |
| `ea_sync_log` | Sync history with offset tracking |

---

## Previous Version History

| Version | Key Change |
|---|---|
| 1.0–1.4 | Initial build, basic sync, author matching |
| 1.5.x | Chunked sync, country parsing, auto-migration |
| 1.6.x | Bug fixes, keyword chart fix, auto-backfill |
| 1.7.x | Attempted Submissions page panel via Smarty (failed — Vue SPA) |
| **1.8.0** | **Architecture redesign: external JS/CSS + pathname detection** |

---

## Copilot Instructions

When resuming work on this plugin, tell Copilot:

> "I'm working on the Editorial Analytics plugin for OJS 3.4. The plugin is at `plugins/generic/editorialAnalytics/`. The OJS 3.4 submissions page is a Vue.js SPA — no Smarty hooks fire for it. v1.8.0 injects via `TemplateManager::fetch` on the backend header template, then JavaScript detects the pathname and dynamically loads external JS/CSS."
