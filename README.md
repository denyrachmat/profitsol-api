# ProfitSol API

Enterprise portal API scaffolding based on Laravel 10, packaged with a shortened setup flow rather than a generic framework guide.

## Documentation Index

| Doc | Covers |
|-----|--------|
| [`AMS_DOCSIGN_BACKEND_IMPLEMENTATION.md`](AMS_DOCSIGN_BACKEND_IMPLEMENTATION.md) | Approval document signing flow |
| [`DOCSIGN_QUICKSTART.md`](DOCSIGN_QUICKSTART.md) | Quickstart for doc sign integration |

## What you get

- **WordPress-style installer** at `/install`: requirements check, core database setup, `.env` writing, `APP_KEY` generation, migrations, and a frontend runtime settings card. Re-running is blocked once `storage/installed` exists (`routes/web.php:22`, `app/Http/Controllers/InstallController.php`).
- **Runtime frontend configuration**: global settings (`/api/portal/frontend-config`) and per-domain overrides (`/api/domain/{id}/frontend-config`) for app name, logo, base color, Microsoft auth, Socket server, intranet URL, Graph endpoints, and the VAPID key. Editing is restricted to authenticated portal admins (`routes/api.php:127`, `app/Http/Middleware/EnsurePortalAdmin.php`).
- **Multi-database bootstrap**: dedicated connections for PORTAL, CD, DMS, CMS, MRS, AMS, EMS2, LOG, BIM, PU, PC, IT, and more, configurable per environment through `DB_*_DRIVER`, `DB_*_HOST`, `DB_*_PORT`, `DB_*_DATABASE`, `DB_*_USERNAME`, and `DB_*_PASSWORD` (`config/database.php:81-431`).
- **Domain management and tenant setup** (`portal_domain`, `DomainController`), including CMS activation and optional Statamic generation.
- **Portal modules**: users, roles, apps, notifications, front page and website builder, CMS training and quiz, modular report system (MRS), approval management system (AMS) with document signing, document management (DMS) with SharePoint integration, RPA server management, labels, and macro distribution.
- **Customer-specific integrations** under `app/Http/Controllers/STXI` and related folders (EMS2, LOG, BIM, PU, PC, IT, CEISA40, and more) — treat these as optional, deployment-specific modules rather than reusable portal code.

## Directory Layout

```
app/Http/Controllers/API/   Portal, DMS, CMS, MRS, AMS, TOS, RPA, macro, and mobile endpoints
app/Http/Controllers/STXI/  Customer-specific integrations
app/Models/PORTAL/          Shared portal entities (roles, apps, gencode, domain, users)
app/Support/                Runtime helpers, including SqlDialect for cross-engine SQL
app/Traits/                 Reusable controllers and query building logic (GencodeTraits)
config/                     Laravel and portal configuration (portal_fe.php, database.php)
resources/views/install/    Setup wizard pages (Bootstrap)
routes/api.php              REST endpoints and runtime configuration
routes/web.php              Installer routes
```

## Database drivers and portability

While the installer now supports choosing a driver per core database (`sqlsrv|mysql|pgsql|sqlite` via `SqlDialect` helpers), several core modules still ship SQL Server specific SQL:

- Notifications use `GETDATE()` (`app/Http/Controllers/API/PORTAL/NotifController.php:33`).
- Training and CMS use `ISNULL()` and `varchar(max)` casts (`app/Http/Controllers/API/TOS/TrainingListController.php:66`, `app/Http/Controllers/API/CMS/FormController.php:193`).
- Cross-database joins assume SQL Server (`app/Traits/CMS/FormsTraits.php:59`, `app/Http/Controllers/API/TOS/TrainingListController.php:88`).
- MRS dynamic connections follow the configured `DB_CD_DRIVER` (see `app/Traits/MRS/ConnectionDBTraits.php:20`), and MRS stored procedures rely on `SqlDialect::supportsStoredProcedures()`.

SQL Server is needed today for the CMS/quiz, training, MRS, and notification modules as-is; MySQL and PostgreSQL can run the installer and bootstrap core tables (`app/Support/SqlDialect.php` already offers engine equivalents), but treat them as partial and revisit the call sites above before relying on them.

## Frontend (`profitsol-fe`)

The static Quasar SPA lives separately in the `profitsol-fe` repository. Its build only embeds the API bootstrap URLs, so the first login page can look up the rest of its configuration from this backend (see `README.md` of the frontend for build and deployment steps).

## Requirements

- PHP 8.1+ (Laravel 10). Composer, Node, and a web server such as nginx.
- SQL Server is required by several core modules today (see above). Install it or point to a reachable instance, and ensure the `sqlsrv` and `pdo_sqlsrv` PHP extensions are present.
- Azure AD (MSAL) and Socket.IO are optional integrations, settable at install time or by a portal admin later.

## Install

Run the setup wizard at `/install` on a fresh deployment and follow the steps. The wizard writes `.env` and runs the migrations for you. Evaluation-only roles, controllers, and STXI-specific modules can be disabled by removing or leaving unused entries under `app/Http/Controllers/STXI`.
