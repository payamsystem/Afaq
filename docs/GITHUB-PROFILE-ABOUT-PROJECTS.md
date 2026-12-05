# GitHub account presentation — setup package

This file is an implementation-ready draft for GitHub profile and repository metadata. The connected GitHub tools can edit repository files and Issues, but cannot create repositories, edit profile metadata, edit repository About fields, or create GitHub Projects/Wikis.

## Profile README

To activate this profile README, create a public repository named exactly `payamsystem` under the account `payamsystem`, then put the following content in its root `README.md`.

---

# PayamSystem

**Building practical web applications, productivity tools, and software integrations.**

I work on PHP-based web platforms, CRM systems, personal productivity software, and companion applications for Android and Windows.

### Focus areas
- PHP application architecture and secure deployment
- CRM and workflow-oriented systems
- Personal productivity and information management
- Android WebView and Windows desktop integrations
- Persian-first UX, RTL interfaces, and localization

### Selected projects
- [Afaq](https://github.com/payamsystem/Afaq) — Persian-first personal workspace and productivity platform
- [HMasnavi Mail — Android](https://github.com/payamsystem/HMasnaviMail-Android) — Android WebView companion
- [HMasnavi Mail — Windows](https://github.com/payamsystem/HMasnaviMail-Windows) — Tauri desktop companion
- [Donyayeshabakeh](https://github.com/payamsystem/Donyayeshabakeh) — Rise CRM customization and maintenance

### Engineering principles
Security and privacy first · documented changes · reviewable pull requests · reproducible deployment · maintainable code.

---

## Suggested profile fields

- **Name:** PayamSystem
- **Bio:** Building PHP platforms, CRM tools, productivity software, and cross-platform web app clients.
- **Company:** Leave empty unless there is a public organization to name.
- **Location:** Optional; leave empty if you prefer not to publish it.
- **Website:** Add only a stable public project or portfolio URL.
- **Social links:** Add only accounts intended to be public.

Do not publish personal email addresses, server details, customer names, or private project URLs.

## Repository About text and topics

Apply these values in each repository's **About** panel. Keep forks clearly identified as forks and do not imply ownership of upstream projects.

| Repository | Suggested description | Suggested topics |
|---|---|---|
| Afaq | Persian-first self-hosted personal workspace for tasks, notes, reminders, calendar, habits, and contacts. | `php`, `productivity`, `personal-workspace`, `self-hosted`, `rtl`, `persian`, `jalali-calendar`, `mysql` |
| Books | Private personal archive of books, documents, and study resources. | `personal-archive`, `books`, `documents`, `library` |
| Yomar | Private PHP CRM codebase maintained for security review and controlled development. | `php`, `crm`, `web-application`, `maintenance` |
| Cooana | Private PHP social-network application codebase. | `php`, `social-network`, `web-application` |
| Delsar | Private PHP social-network application codebase. | `php`, `social-network`, `web-application` |
| Donyayeshabakeh | Rise CRM customization and maintenance codebase. | `rise-crm`, `crm`, `php`, `customer-relationship-management` |
| HMasnaviMail-Android | Android WebView companion for the HMasnavi Mail web application. | `android`, `kotlin`, `webview`, `mobile-app` |
| HMasnaviMail-Windows | Tauri desktop WebView companion for the HMasnavi Mail web application. | `tauri`, `desktop-app`, `windows`, `webview2` |
| FreeAmir | Fork of FreeAmir, an open-source Laravel accounting application. | `laravel`, `php`, `accounting`, `fork` |
| awesome-Iran-datasets | Fork of a community-curated directory of Iranian and Persian datasets. | `datasets`, `iran`, `persian`, `awesome-list`, `fork` |
| free-resources | Fork of a community list of free Persian programming-learning resources. | `persian`, `programming-resources`, `learning`, `awesome-list`, `fork` |
| roadmap | Fork of community programming learning roadmaps. | `roadmap`, `programming`, `learning-path`, `education`, `fork` |

## Suggested GitHub Projects board

Create one account-level project named **PayamSystem — Engineering Portfolio** with these fields:

- **Status:** Backlog → Ready → In progress → In review → Blocked → Done
- **Priority:** P0 Critical, P1 High, P2 Normal, P3 Low
- **Repository:** single-select with the 12 repository names
- **Work type:** Security, Bug, Feature, Documentation, Maintenance, Release
- **Target:** optional milestone or release

Recommended views:
1. **Portfolio board** — grouped by Status.
2. **Security first** — filter Work type = Security, sort Priority.
3. **By repository** — table grouped by Repository.
4. **Release readiness** — filter Work type = Release.

Start by adding the existing open Issues; do not duplicate them as new cards. Keep private repository issues inside the account-level private project.

## Wiki structure

GitHub Wiki pages are not editable through the connected integration. Repository-local wiki-style indexes have been added at `docs/WIKI-INDEX.md` and project roadmaps at `docs/PROJECT-ROADMAP.md` in the eight maintained repositories. If you enable GitHub Wiki manually, create these initial pages:

- Home
- Getting Started
- Architecture
- Development Workflow
- Deployment and Rollback
- Security and Data Handling
- Troubleshooting
- Release History

For CRM repositories, keep security findings and any customer/production details private. Do not copy secrets, SQL dumps, logs, or personal data into Wiki pages.

## Manual GitHub UI steps

1. Create the public `payamsystem` profile repository and add the Profile README draft above.
2. Set profile Bio and optional public links.
3. For each repository, edit **About** and add the description/topics from the table.
4. Create the account-level Project and add the views/fields listed above.
5. Enable Wiki only where long-lived collaborative knowledge is genuinely useful; keep the repository-local docs as the canonical source until then.
