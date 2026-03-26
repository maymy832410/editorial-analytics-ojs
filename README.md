# Editorial Analytics — OJS Plugin

**OpenAlex-powered editorial intelligence for Open Journal Systems (OJS 3.4+)**

Editorial Analytics gives journal editors real-time, data-driven insights about submissions and their authors — helping editorial boards make informed decisions and maintain the standards required by respected indexing databases like **Scopus**, **Web of Science**, **DOAJ**, and others.

---

## Why Editorial Analytics?

Editorial boards are under increasing pressure to demonstrate **diversity**, **integrity**, and **transparency**. Indexing bodies evaluate journals on geographic spread, institutional variety, author credibility, and editorial rigor. Without data, these assessments rely on guesswork.

**Editorial Analytics solves this** by automatically enriching every author profile with data from OpenAlex, ROR, and ORCID — then surfacing actionable signals directly inside the OJS workflow.

### Key Benefits

- **Protect your indexing status** — Monitor geographic and institutional concentration before they become a problem
- **Assess author credibility instantly** — See h-index, works count, citation metrics, and ORCID verification at a glance
- **Catch red flags early** — Advisory signals warn about repeat authors, same-institution submissions, low-credibility profiles, and geographic over-representation
- **Data-driven editorial decisions** — Move beyond gut feeling with real metrics on every submission
- **Compliance-ready exports** — Generate CSV and PDF reports for audits, board meetings, and indexing applications
- **Zero manual effort** — Automated sync with OpenAlex means author data stays current

---

## Features

### 📊 Journal-Wide Analytics Dashboard
A collapsible ribbon on the submissions page with:
- **KPI cards** — Total submissions, unique authors, countries, institutions, average h-index
- **Interactive charts** — Author credibility distribution, geographic spread, institutional coverage
- **World map** — Visual country distribution of your author base
- **Keyword cloud** — Research topic trends across all submissions

### 🧠 Author Intelligence Tab
A dedicated tab in the submission workflow showing:
- Full author profiles enriched from OpenAlex
- h-index, works count, cited-by count
- ORCID verification status
- Institution and country (resolved via ROR)
- Top keywords and research topics

### ⚖️ Submission Advisory Panel
Smart signals that appear per-submission:
- **Positive flags** — International diversity, multiple institutions, verified ORCID profiles, high credibility scores
- **Caution flags** — All authors from the same country/institution, repeat author clusters, low h-index profiles
- **Journal-wide context** — Shows current percentages and projected impact of accepting the submission

### 🏛 ROR-Based Institution Matching
Uses canonical ROR IDs from OpenAlex to accurately group authors by institution — even when affiliation strings are written differently across submissions.

### 📂 Export & Reporting
Export enriched author data as CSV or PDF for:
- Editorial board reports
- Indexing body applications
- Internal compliance audits

---

## Installation

### Option A: Upload via OJS UI
1. Download the latest `.tar.gz` from [Releases](https://github.com/maymy832410/editorial-analytics-ojs/releases)
2. In OJS, go to **Settings → Website → Plugins → Upload A New Plugin**
3. Upload the `.tar.gz` file
4. Enable the plugin under **Generic Plugins**

### Option B: Manual Installation
1. Download and extract the archive
2. Place the `editorialAnalytics/` folder in `plugins/generic/` of your OJS installation
3. Go to **Settings → Website → Plugins** and enable **Editorial Analytics**

### After Installation
1. Click **Settings** on the plugin to configure your OpenAlex polite-pool email (recommended for better API rate limits)
2. The plugin will automatically sync author data on the next scheduled task run, or you can trigger a manual sync from the dashboard

---

## How to Use

### Dashboard
- Navigate to **Submissions** — the analytics ribbon appears at the top
- Click the toggle to expand/collapse the dashboard
- Use **Sync** to pull the latest data from OpenAlex, or **Full Sync** to re-enrich all authors

### Author Intelligence
- Open any submission in the workflow
- Click the **Author Intelligence** tab
- View enriched profiles, credibility scores, and advisory flags for that submission

### Advisory Signals
Advisory flags appear automatically in the Author Intelligence tab:
- 🟢 **Green signals** indicate positive diversity/credibility indicators
- 🟡 **Yellow signals** highlight potential concerns worth reviewing
- Each flag includes journal-wide context (e.g., "Country X is currently at 35% of published authors")

---

## Data Sources

| Source | Used For |
|--------|----------|
| **[OpenAlex](https://openalex.org)** | Author profiles, h-index, works count, citations, keywords, institutions, ROR IDs |
| **[ROR](https://ror.org)** | Canonical institution names, country resolution, institution deduplication |
| **[ORCID](https://orcid.org)** | High-confidence author matching and verification status |

---

## Requirements

- **OJS 3.4.0** or later
- PHP 8.0+
- Internet access (for OpenAlex and ROR API calls)
- Recommended: Configure a cron job for `tools/runScheduledTasks.php` to enable automatic background sync

---

## Built by Peers Publishing

**[Peers Publishing](https://peers.ae)** is a UAE-based technology company dedicated to advancing scholarly communication. We build tools that protect research integrity and empower editorial boards.

### Our Products
- **PaperGuard** — AI-powered research integrity protection across the publishing lifecycle
- **Editorial Analytics** — Submission intelligence plugin for OJS (this plugin)
- **Editorial Board Plugin** — ORCID-verified editorial board display for OJS

---

## Lead Developer

**Dr. Mohanad G. Yaseen**
Software Engineer & Researcher — Peers Publishing

- 📧 Email: [mohanad.yaseen@peers.ae](mailto:mohanad.yaseen@peers.ae)
- 📞 Phone: +964 782 109 0338
- 🌐 Web: [peers.ae](https://peers.ae)
- 🔗 [LinkedIn](https://www.linkedin.com/in/maymy/) · [ORCID](https://orcid.org/0000-0001-9557-8195) · [Google Scholar](https://scholar.google.com/citations?user=GGR5H60AAAAJ&hl=ar) · [ResearchGate](https://www.researchgate.net/profile/Mohanad-G-Yaseen) · [Scopus](https://www.scopus.com/authid/detail.uri?authorId=58110957400)

---

## Support

For technical support, feature requests, or bug reports:

- 📧 **[support@peers.ae](mailto:support@peers.ae)**
- 🌐 **[peers.ae](https://peers.ae)**

---

## License

Copyright © 2026 Peers Publishing · Dubai, UAE · All rights reserved.
