# Core — Module Brief

Version 2026.11.16 · edition open · requires nothing (Core is the platform; every other module requires it)

Core is the platform itself: the module `cms/Core` (namespace `Cms\Core\`) together with the Laravel app around it
(`app/`, `routes/`, `resources/views/`, `config/`, namespace `App\`). Both ship and update together as "core"; this brief
covers both. Core is never installed from the hub and cannot be switched off. Every file in `cms/Core`, `app/`,
`routes/`, `resources/views/`, `config/` (except values written by the settings screen) and `lang/` is replaced by a
core update: site work lives in `projects/<Folder>/`, settings, translations and the extension points of section 6.

## 0. Site basics

Shared iSPA CMS facts every module brief relies on. Paths are relative to the site root (the Laravel app). Run commands there with `php artisan ...`.

### Active project
- `.env`: `VITE_TEMPLATE_FOLDER=<Folder>` (exact folder name under `projects/`, e.g. `MySite`)
  and `VITE_TEMPLATE_VIEWS_PATH="projects/${VITE_TEMPLATE_FOLDER}/views/"`.
  - Also `VITE_TEMPLATE_TAILWIND_CSS="projects/${VITE_TEMPLATE_FOLDER}/dev/theme.css"`.
  - Change `.env` → `php artisan config:clear` (or `config:cache`).
- `config/ispa-cms.php`: `config('ispa-cms.folder_name')` = `<Folder>` as written; `config('ispa-cms.folder')` = lower-cased folder plus `::` (e.g. `mysite::`), the view-namespace prefix: `view(config('ispa-cms.folder') . 'layout.index')`.
  - `config('ispa-cms.folder_path')` = `VITE_TEMPLATE_VIEWS_PATH`; when it is empty a non-Default project's namespace points at `resources/views`, so keep it set.
- Find it on a site: `grep VITE_TEMPLATE_FOLDER .env` or `php artisan tinker --execute="echo config('ispa-cms.folder_name');"`.
- PHP namespace: `PJ\<Folder>\...` (composer `"PJ\\": "projects/"`). `projects/<Folder>/Provider/CustomServiceProvider.php` is registered when it exists; projects load their own translations there (e.g. `ctrc::`, `ispatech::`).
  - Load order: module providers (`cms/*`, auto-discovered through nwidart) register and boot before `App\Providers\AppServiceProvider`, which registers the project provider. A module merges its own config when it boots, and Core applies DB-backed runtime settings (mail and others) in `AppServiceProvider::boot()`. So a project that overrides a module or core-managed config key, or adds a listener that must run after core's, does it inside `$this->app->booted(function () { ... })`; a plain `config([...])` in `register()` can be overwritten. The module brief says when a module only reads a key later (then `boot()` is enough).
- Project routes: `projects/<Folder>/routes/index.php`, loaded by `AppServiceProvider::boot()` only when the folder is not `Default`, after module routes (same method + URI + name replaces a module route).
  - The file sets its own group, e.g. `Route::group(['namespace' => '\PJ\\' . config('ispa-cms.folder_name', 'Default') . '\Controllers', 'middleware' => 'web'], ...)`, or imports controller classes with `use`.
- Layouts: `projects/<Folder>/views/layout/*.blade.php`.
  - Most module public pages extend `<folder>::layout.index` (module master `@extends(config('ispa-cms.folder') . 'layout.index')`, or a module resolver whose `config('<module>.public.layout')` overrides it) and fill `@section('content')`.
  - Stacks differ per project: a typical `layout/index` yields `content`, `language-modal`, `modal`, stacks `end-script`, `script`; CmsManagement has only `layout/app` (`content`, stacks `head`, `scripts`) and `layout/portal`, no `layout/index`.
  - Check the real names: `ls projects/<Folder>/views/layout && grep -n "@yield\|@stack" projects/<Folder>/views/layout/*.blade.php`.
  - A project without `layout/index.blade.php` cannot render module pages that use the default layout until one is added or the module's layout config is set.

### Modules: status, versions
- Source modules live in `cms/<Module>` (namespace `Cms\<Module>\`, autoload merged from `cms/*/composer.json` by `wikimedia/composer-merge-plugin`).
  - Hub installs live in `runtime-modules/<Module>` (on deployed sites a link to the shared `runtime/modules`; fallback `storage/app/runtime-modules`), each a link to `.versions/<Module>-<version>`.
- `runtime_modules.json` (site root) lists release modules that a hub install may supersede; the runtime copy wins only when it is newer and its `requires.core` range accepts `cms/Core/module.json` `version`.
- Enabled status: activator `file` = `modules_statuses.json` (path overridable by `MODULES_STATUSES_FILE`, tests only); activator `database` = table `module_statuses`.
  - `MODULES_ACTIVATOR` in `.env` wins; else the marker `storage/app/modules/activator` (written when the Webmaster turns module install on); else `file`.
- List: `php artisan cms:module-status` (name, enabled, version, activator; `--json`, `--enabled --plain`).
  - Switch: `php artisan cms:module-status set <Module> on|off` (on also runs `module:migrate <Module> --force`, `cms:modules-sync <Module> --skip-translations`, `cms:translation-sync <Module>`).
  - Disable a guarded module only with `php artisan cms:module-disable <Module>`.
  - Never hand-edit the statuses file.
- Versions: module `version` in `cms/<Module>/module.json` (or `runtime-modules/<Module>/module.json`); Core module `cms/Core/module.json` `version`; release CalVer `php artisan cms:version` (reads `VERSION`); installed core per upgrade manifest `php artisan cms:core-upgrade --check`.

### Install: hub vs source
- Hub: admin `/iPanel/setting/system/modules` (Settings > Modules).
  - Needs the Webmaster's "allow module install" switch (setting `modules.install_enabled`), not forbidden by `.env` `MODULE_INSTALL_ENABLED=false` or by the hub.
  - The installer (`Cms\Core\Services\Modules\Install\ModuleInstaller`) verifies the signed package, places it, publishes `frontend-build/` assets, enables the module, then runs in fresh processes: `module:migrate <Module> --force`, `cms:modules-sync <Module> --skip-translations` (module seeders: permissions, settings), the module's `install.artisan` commands, `cms:translation-sync <Module>`, `cms:translation-generate --public-only`, then config/route/event caches and `queue:restart`.
  - A package with admin code rebuilds the admin through `.github/deployment/admin-rebuild.sh` (deployed sites only; otherwise a warning).
  - Modules with `frontend.styles = project-theme` and Core/`Game*` names cannot be hub-installed.
- Source: copy to `cms/<Module>`, then `composer dump-autoload`, `php artisan cms:module-status set <Module> on`, `php artisan cms:sync-permissions`, `php artisan cms:translation-generate`, `php artisan optimize:clear` (or the cache commands below), `php artisan queue:restart`.
- Admin SPA: Vue app served at `/iPanel/` (`public/iPanel`, built from the `base-admin` repo, which links every `cms/<Module>/admin` and `runtime/modules/<Module>/admin`).
  - A module with an `admin/` folder needs an admin rebuild after a source install: deployed site `bash .github/deployment/admin-rebuild.sh <php> <site base dir>`; local checkout `cd base-admin && NODE_ENV=production ADMIN_BUILD_OUTPUT_DIR=<site>/public/iPanel pnpm build`.

### Public pages and view overrides
- Module public routes: `cms/<Module>/routes/web.php` (they exist only while the module is enabled); APIs: `cms/<Module>/routes/api.php`, mounted under `/api`.
- Override a module view without touching the module: same relative file under `projects/<Folder>/views/modules/<view-namespace>/` (searched first; not for the `Default` project), app-wide under `resources/views/modules/<view-namespace>/`.
  - Files inside `cms/<Module>` or `runtime-modules/<Module>` are replaced by every update.
- View namespace: `getModuleNameLower()` in `cms/<Module>/app/Providers/<Module>ServiceProvider.php` (usually the lower-cased module name); views are referenced as `<namespace>::path.to.view`.

### Permissions and staff users
- Keys are `<group>.<name>` (e.g. `helpdesk.kb_editor`), seeded by each module's `*PermissionTableSeeder` (`php artisan cms:modules-sync-permissions <Module>` re-runs them).
  - Checked with `can:<key>` middleware, `$user->can('<key>')`, or a module's own middleware (the module brief says which); a user gets keys only through roles.
- Admin: roles and their permissions `/iPanel/user/roles`, permission list `/iPanel/user/permission`, new staff `/iPanel/user/create`, list `/iPanel/user/manage`.
- User types (`App\Constants\UserType`): `WEBMASTER = 0`, `ADMIN = 1`, `CLIENT = 2`, `USER = 3`. Only 0 and 1 pass the admin API (`api.admin`). Staff who operate the site are type 0 (form label "Admin / Moderators"); type 1 (`ADMIN`, labelled "Tài khoản tổ chức") is an organisation account and some modules refuse it (the module brief says so). Give staff a role: type 0 bypasses only a fixed list of core resources, not module keys, and can edit roles itself, so it cannot be strictly limited.

### API conventions
- Core admin: `/api/v2/admin/*`, signed-in routes `auth:sanctum` + `api.admin` with an admin-audience token (`Authorization: Bearer <token>`). The `ISPA-ADMIN-AUTH-KEY` header (`.env` `ISPA_ADMIN_AUTH_KEY`) is checked only on routes that use the `api.admin.middleware` alias (some core groups in `routes/api.php`, a few modules); admin sign-in and most module APIs do not check it. The module brief states the exact headers.
  - Module admin APIs are `/api/v2/admin/<module>/*` with `auth:sanctum`, `api.admin` and a permission check; the module brief lists its exact stack.
- Admin auth: `Authorization: Bearer <Sanctum token>` issued for audience `admin`, or the admin session; a token of another audience (e.g. mobile `account`) gets 401.
- Public: `/api/v2/public/*` with header `ISPA-AUTH-KEY` = `ISPA_API_AUTH_KEY` (`api.verify`); customer APIs `/api/v2/client/*` (`auth:sanctum`, `api.audience:client`).
- UUID-first: admin routes take `{uuid}`, resolve `where('uuid', ...)->firstOrFail()`, resources return `uuid`, never numeric `id` (orders use `order_code`).
- Envelope from `ires()` (`Cms\Core\Responses\AppResponse`): `{"message": string|null, "data": ..., "error_code": "...", "status": "success|error|warning|info"}`; `data` and `error_code` are left out when empty.
  - Pagination (`fromPaginator`): `data` = `{"data": [...], "meta": {current_page, per_page, total, last_page, from, to}, "links": {first, last, prev, next}}`.
  - A `JsonResource` gets `message` and `status` added at top level beside `data`.
- Errors as they come back:
  - 422 (plain FormRequest): Laravel `{"message": "...", "errors": {"field": ["..."]}}`.
  - Requests using `Cms\Core\Http\RedirectFailedTrait`: HTTP **406** `{"status": "error", "message": ["..."], "error_code": "VALIDATION_FAILED"}`.
  - 401: `api.admin`/`api.verify` → `{"message": "...", "status": "error"}` (+ `error_code` on token problems); missing/invalid Sanctum token → `{"message": "Unauthenticated."}`.
  - 403 (`can:`): `{"message": "This action is unauthorized."}`.
  - 404 (`firstOrFail`, unknown route): `{"message": "..."}`.
  - 429 (`throttle`): `{"message": "Too Many Attempts."}` with `Retry-After`, `X-RateLimit-Limit`, `X-RateLimit-Remaining`; the named `bulk` limiter answers through `ires()->tooManyRequests()` with the same headers.
- Locale (`App\Support\LocaleManager::determineForApi`): header `X-Locale` first, then the project default, then the default language row, then `Accept-Language` (only an enabled web language), then `app.fallback_locale`.
  - Web pages: session/cookie `locale`, then defaults.

### Translations
- Source of truth is the `translates` table; files are generated from it.
  - `php artisan cms:translation-sync [<Module>]` imports module seeders/sidecars (`cms/<Module>/database/seeders/sql/translate-*.php`), adding only missing rows, so edited wording survives.
  - `php artisan cms:translation-generate` rewrites `lang/<locale>/*.php`, `cms/<Module>/lang/<locale>/*.php` and the JSON packs; `--public-only` writes only the public JSON packs.
- A site changes module wording in admin `/iPanel/language/translate/website` (web), `.../app`, `.../admin`, then the screen's generate action (runs `cms:translation-sync --all` and `cms:translation-generate`).
  - Never edit `cms/<Module>/lang/*` (overwritten).
  - Project-only text goes in `projects/<Folder>/lang/<locale>/*.php` under the project namespace from its `CustomServiceProvider`.
  - Module code reads `__('<namespace>::text.<key>')`.

### Front-end assets
- Root `vite.config.mjs` (Tailwind v4 via `@tailwindcss/vite`) builds `VITE_TEMPLATE_TAILWIND_CSS`, `projects/<Folder>/dev/app.js` when present, `resources/css/app.css`, `resources/js/*.js`, and module `module.json` `frontend.entries`.
  - Layouts load them with `@vite(['resources/css/app.css', config('ispa-cms.template_tailwind_css')])`.
- Tailwind scans what the project's `dev/theme.css` lists in `@source` (e.g. `../views/**/*.php`, `../../../resources/**/*`); list module views there too (`../../../cms/<Module>/resources/views/**/*.php`, or `runtime-modules/<Module>/...` for a hub install) when module or overridden pages use classes the project views do not (CmsManagement does this). Root `resources/css/app.css` may also pick files up through automatic detection; adding the `@source` line is the safe choice.
  - Utilities are `important`.
- After adding classes to project or overridden views: `pnpm build` with the project's `VITE_TEMPLATE_*` values (output `public/build`). Styling is Tailwind utilities in markup only; no `<style>` blocks or custom classes.

### Scheduler, queue, caches
- Scheduler: `php artisan schedule:work` under supervisor (iSPA servers) or cron `* * * * * php artisan schedule:run`. Core schedules live in `app/Console/Kernel.php`; enabled modules add theirs in their service provider.
- Queue: `QUEUE_CONNECTION` (default `sync`).
  - Servers run `queue:work database --sleep=3 --tries=3 --max-time=3600` plus a worker for `--queue=emails`; check the module for other queue names (e.g. `mail-inbound`).
  - After code or config changes: `php artisan queue:restart`.
- Caches: `php artisan config:clear` / `route:clear` / `view:clear` (deploys rebuild with `config:cache`, `route:cache`, `view:cache`). Clear after editing `.env`, routes or Blade on a cached site.

## 1. Purpose and limits

Core gives every iSPA CMS site, with no other module:

- Staff accounts, roles and permissions, admin sign-in with second factor (e-mail code, authenticator app, recovery
  codes) and passkeys, API tokens with audiences, step-up confirmation, audit log.
- The admin SPA shell at `/iPanel/` and the settings system (`settings` table, generated `config/setting.php`,
  runtime cache), languages, translations, provinces.
- Menus (per language and display location), categories, the form builder (`fields`/`field_items`) and the
  contact intake (`/ajax/contact-request`, `POST /api/v2/public/contact`) with captcha (Google reCAPTCHA v3,
  Cloudflare Turnstile, hCaptcha).
- Media uploads (`uploads`, `storages`), image variants, R2/S3 disks.
- E-mail: managed templates (`email_templates`), the branded frame `<x-email.layout>`, `[Brand] - ` subject prefix,
  mail log.
- Workflows: designer, runner, triggers, webhooks, module-contributed nodes; agentic/AI runtime screens.
- Module install/upgrade from the hub, Core update from the admin, app backups to local/S3/SFTP/WebDAV/Google
  Drive/OneDrive.
- SEO meta (`iSeo()`, `<x-seo />`), widget slots (`<x-widget-slot>`), Blade components for menus, forms, captcha.

It does NOT:
- Render public content pages (posts, pages, galleries): that is the Content module. The admin screens for
  contacts/inbox, the form builder and the media library are also Content's admin pages (Core owns their APIs).
- Ship a `sitemap.xml` or `robots.txt`: a project adds its own route (several projects do, e.g. `sitemap.xml` →
  `PJ\<Folder>\Controllers\SitemapController`).
- Give visitors accounts or app sign-in: that is the Account module (it builds on Core's users and tokens).
- Store or render widgets beyond the empty slot: that is the Widget module.
- Read mail into an inbox: that is Webmail (Core mirrors contact messages to it when enabled).

## 2. Install and configure

- Core is part of every install (`php artisan cms:install` on a fresh site). There is no hub install, no
  `cms:module-status set Core`, no uninstall.
- Version: `cms/Core/module.json` `version` (CalVer `YYYY.MM.NN`). Module packages declare `requires.core` ranges
  against it; the installer refuses a package whose range excludes it.
- Update: admin `/iPanel/setting/system/modules` (Core update card, Webmaster only) or CLI
  `php artisan cms:core-upgrade --check` / `--to=<version>` (section 5).

**`.env` keys Core reads (selection a site usually touches)**

| Key | Default | Effect |
|---|---|---|
| `FILESYSTEM_DISK` | `local` in `config/filesystems.php`, `public` in `.env.example` | Disk of `POST /api/v2/admin/upload/{type}`. Use `public` (or `r2`/`s3`). |
| `R2_BUCKET`, `R2_ENDPOINT`, `R2_URL`, `R2_ACCESS_KEY_ID`, `R2_SECRET_ACCESS_KEY` | empty | Cloudflare R2 disk `r2`; `R2_REPLICATION_HOOK_ENABLED` (true), `R2_DELETE_LOCAL_AFTER_SYNC` (false). |
| `DEFAULT_LOCALE` | `vi` | `config('ispa-cms.primary_language')`: admin locale fallback. |
| `CACHE_ENABLE` | `false` | `config('ispa-cms.cache_enable')`. |
| `GOOGLE_RECAPTCHA_SITE_KEY` / `GOOGLE_RECAPTCHA_BE_KEY`, `CLOUDFLARE_TURNSTILE_SITE_KEY` / `CLOUDFLARE_TURNSTILE_SECRET_KEY`, `TURNSTILE_HOSTNAMES` | empty | Fallbacks of the captcha settings rows (env-bound settings: the DB row wins when it has a value). |
| `MODULE_INSTALL_ENABLED` | — | `false` forbids hub module installs (section 0). |

**Settings** live in the `settings` table (`Cms\Core\Models\Setting`: `setting_key` = `<group_name>.<name>`, `type`,
`group_name`, `name`, `value` (encrypted at rest when the row is secret), `input_setting` JSON with `isEnv`,
`isPublic`, `options`, `language`). How a value is read:
- `iSetting('<setting_key>', $default)` (`Cms\Core\Services\CMSSettingUnified`): env rows (`isEnv: true`) → DB value
  then the `.env` variable named by `name`; private rows (`isPublic: false`) → Redis private map; public rows →
  `config('setting.<setting_key>')`. Use it for API keys and private values.
- `iSeo('<key>')` (`app/Helpers/SeoHelpers.php`): site identity. Keys: `title`, `description`, `website_slogan`,
  `hashtag`, `brand`, `copy_right`, `address`, `admin_email`, `phone`, `mobile`, `time_serves`, `email_contact`,
  `contribute_contact`, `email_organization`, `feedback_phone`, `notify_feedback_email`, `representative_office`,
  `facebook`, `youtube`, `twitter`, `instagram`, `linkedin`, `skype`, `tiktok`, `zalo`, `discord`, `fb_app_id`,
  `version`, `timezone`, `editor`, `maintenance`, `widget`, `html`, `html-footer`, `ads_*`, `terms`, `privacy`,
  `cookies`, `cookieText`, `logo` / `image` / `logo_footer` / `logo_dark` / `favicon` (append `.url` for the URL,
  e.g. `iSeo('logo.url')`), plus `url` and `base_url`. Multi-language values (`title`, `description`,
  `website_slogan`, `address`, `time_serves`, `representative_office`, `cookieText`) return the current language
  (`vi-VN`/`en-US` map). Any other key is read as a config path (e.g. `iSeo('setting.contact.notify_contact_email')`).
  It reads the runtime cache (`CMSSettingRuntime`, DB → Redis) first, then the config snapshot. `widget`,
  `html-footer` and `ads_*` return the default until the visitor accepted cookies.
- Saving in the admin (`POST /api/v2/admin/setting/save`) writes each row with Eloquent (encryption), then runs
  `cms:setting-initialize` (rewrites `config/setting.php` from public rows, warms the Redis private map), exports the
  table seeder, drops the settings caches, and `queue:restart` when an env-bound or `email.*` value changed.

Settings groups and where the operator edits them (each screen shows fixed groups):

| Screen | Path | Groups |
|---|---|---|
| General > Basic | `/iPanel/setting/general/basic` | `basic`, `image` (title, description, brand, logo, favicon) |
| General > Contact | `/iPanel/setting/general/contact` | `contact` (address, phone, `admin_email`, `email_contact`, `notify_contact_email`, `notify_feedback_email`, `notify_journal_email`, ...) |
| General > Social | `/iPanel/setting/general/social` | `social` (URLs, terms/privacy/cookie links) |
| General > Email | `/iPanel/setting/general/email` | `email` (`MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`, Mailgun/SES keys) |
| General > Email templates | `/iPanel/setting/general/email-templates` | managed templates (permission `email_template.viewAny`) |
| General > Homepage, Ads | `/iPanel/setting/general/homepage`, `.../ads` | homepage, `ads` |
| Content > Menus, Upload | `/iPanel/setting/content/menu`, `.../upload` | menus; `upload` (`max_file_size.*`, `max_image_count.*`) |
| Data | `/iPanel/setting/data/enumerate`, `enumerate-type`, `meta-class`, `meta-attribute`, `meta-value`, `custom-fields` | lookup lists, meta, custom fields |
| System > Advanced | `/iPanel/setting/system/advanced` | `advanced` (`recaptcha_provider`, `TIMEZONE`, `MAINTENANCE_ENABLE`, ...), `api` (captcha and other API keys), `notify` |
| System | `/iPanel/setting/system/modules`, `backups`, `config-packages`, `starter-packs`, `security-tokens`, `cache`, `api-logs` | modules + Core update, backups, packages, token policy, cache, API log |

**Scheduler (Core entries in `app/Console/Kernel.php`, selection)**: `cms:backup-prune`, `cms:backup-scheduled`
(destinations with a `daily@HH:MM` schedule, none by default), `cms:module-integrity`, `cms:module-revocation-check`,
`cms:queue-watch`, `cms:webhook-prune`, plus the per-module entries.
Queue: the contact mails (`SendConfirmToContactorHandle`, `SendNotifyNewContactToAdminHandle`) are queued listeners on
the default queue: with `QUEUE_CONNECTION` other than `sync` a `queue:work` worker must run.

**Check it works**: `php artisan cms:module-status` lists Core enabled; `GET /iPanel` serves the admin;
`curl -s -X POST $APP_URL/api/v2/admin/auth/sign-in -H 'Accept: application/json' -d username=x -d password=y`
answers HTTP 200 `{"status":"error","message":"..."}` with `ISPA-AUTH-FAILED-REMAINING-COUNT: 1`.

## 3. Data

Main Core tables (models `Cms\Core\Models\*` unless `App\Models\*` is written):

| Model | Table | Key columns / notes |
|---|---|---|
| `App\Models\User` | `users` | `uuid`, `name`, `username`, `email`, `password`, `type` (`UserType` 0-3), `status`, `email_verified_at`; roles via `role_user`; per-user settings `user_settings` (group/key, e.g. `security.mfa_mode`). |
| `Role`, `Permission` | `roles`, `permissions`, `permission_role` | permission = `group` + `name`, used as `<group>.<name>`. |
| `Setting` | `settings` | see section 2. |
| `Language` | `languages` | `name`, `path` (`vi`, `en`: the locale), `path_alias` (`vi-VN`), `code`, `flag`, `currency`, `time_zone`, `default_web`/`default_app`/`default_adm`, `for_web`/`for_adm`/`for_app`, `status`, `is_locked`. Seeded: `vi` (default web) and `en`. |
| `Translate` | `translates` | source of every lang file (section 0). |
| `Menu` | `menus` | `group_key` (display location, max 20 chars), `name`, `language_id`, `status` (enumerate key, e.g. `status_published`). One menu per location **per language**. |
| `MenuItem` | `menu_items` | `menu_id`, `name`, `title`, `url`, `type` (`url`, `category`, ...), `target_type`/`target_id` (linked record), `parent_id` (3 levels), `priority`, `custom` (`action` = link target, `isExpandChild` for categories). |
| `Category` | `categories` | `uid`, `name`, `description`, `content`, `parent_id`, `language_id`, `priority`, `type`, `featured`, `status`, `config`; slugs in `slugs`. |
| `Field` | `fields` | one form: `form_id` (string key used by `<x-form-generate form="...">`), `name`, `custom` (`column`, ...), `styles`, `status` (`published`), `expires_from`/`expires_to`. Seeded `contact` (id 1) and `comment` (id 2). |
| `FieldItem` | `field_items` | `field_id`, `field_name` (posted key), `type` (`text`, `email`, `tel`, `textarea`, ...), `name_trans_key` / `phd_trans_key` (translation keys of label/placeholder), `options`, `custom` (`required`, ...), `priority`, `status`. Seeded contact fields: `fullname`, `email`, `mobile`, ... |
| `App\Models\Contact` | `contacts` | `name`, `email`, `mobile`, `source` (= form id), `type` (`visitor`), `url` (referer), `is_subscribe`, `user_id`. Matched by e-mail or mobile: a returning sender updates the row. |
| `Email` | `emails` | one stored message: `uuid`, `subject`, `content`, `from_name`, `from_email`, `reply_to`, `raw_data` (all posted fields), `contact_id`, `type` (`inbox`). |
| `EmailLog` | `email_logs` | every system mail sent (`type`, `to`, `subject`, `blade`, `content`); online copy at `GET /api/mail/live/{uid}`. |
| `EmailTemplate` | `email_templates` | `name` (subject), `group` (`workflow`, ...), `key_name`, `content` (HTML with `{{ key }}` placeholders), `mail_class` (`system`/`business`), `language_id`, `variables`, `sample_data`. |
| `Upload` | `uploads` | file record: `disk`, folder, `type`, `mime_type`, `file_size`, `user_id`; attached to records through `upload_target`. |
| `App\Models\Province` | `provinces` | `uuid`, `uid`, `name`, `global_name`, `slug`, `type`, `parent_id` (tree province → district/ward), `latitude`/`longitude`, `status`. Seeded Vietnam data (`cms:sync-province-data`). |
| `Workflow*` | `workflow_projects`, `workflow_steps`, `workflow_instances`, ... | designer projects, versions, runs. |

## 4. Routes

Core web routes come from `routes/web.php` and `cms/Core/routes/web.php`; APIs from `routes/api.php` and
`cms/Core/routes/api.php` (prefix `api/`). Admin API permission checks are **inside the controllers** through
policies (`Cms\Core\Policies\*`, key `<group>.<action>`); a refusal is HTTP **400**
`{"message":"<mgs.no.permission>","status":"error"}`, not 403. `admin.webmaster` / `EnsureWebmaster` routes accept
only type 0.

### Public pages and site endpoints

| Method + URL | Name | Notes |
|---|---|---|
| GET `/` | `home` | `PJ\<Folder>\Controllers\HomeController@index` |
| GET `/lang/{locale}` | `setLocale` | 404 unless the language has `for_web`; sets session + cookie `locale`, redirects back |
| POST `/auth/sign-in` | `auth.postSignIn` | website sign-in; `recaptcha`, `throttle:web-login` (8/min per IP+identity, 40/min per IP) |
| GET `/auth/email/verify/{id}/{hash}` | `verification.verify` | signed |
| GET/POST `/auth/mfa`, `/auth/mfa/cancel`, `/auth/mfa/resend` | `core.web-mfa.*` | website second-factor step |
| POST `/auth/passkey/options`, `/auth/passkey/login` | `core.passkey.*` | website passkey sign-in |
| GET `/qr` | `qr.generate` | `throttle:qr-public` |
| GET `/health` | `health` | health check |
| GET `/iPanel{any}` | — | admin SPA |
| GET `/maintenance` | `maintenance` | |

**Only when the active project is not `Default`** (`routes/web.php`, `web` middleware, CSRF):

| Method + URL | Name | Middleware | Body / answer |
|---|---|---|---|
| POST `/ajax/contact-request` | `ajax.contact-request` | `recaptcha` | `id` (= form `form_id`, required) + the form's `field_name`s + `captcha-response`; answer `ires()`: `{"message":"<mgs.form.success>","status":"success"}`; without `id`/unknown form 400 `mgs.form.error` |
| POST `/ajax/comment-request` | `ajax.comment-request` | `recaptcha` | comments |
| POST `/ajax/register`, `/ajax/sign-in` | `ajax.register-account`, `ajax.sign-in` | `recaptcha` (+ `throttle:web-login`) | website account |
| POST `/ajax/get-provinces` | `ajax.get-provinces` | — | `province` → `data` = its children |
| GET `/ajax/language` | — | — | enabled languages |
| PUT `/ajax/view`, `/ajax/click`, `/ajax/close` | `ajax.banner.*` | — | banner tracking |
| GET `/{cate}/{slug}` | `cate-navigate` | — | category catch-all; a project turns it off with `config(['ispa-cms.routes.category_navigation' => false])` |
| fallback | `navigate` | — | `HomeController@navigate` (slug pages) |

What `/ajax/contact-request` does (`App\Http\Controllers\Website\AjaxController::storeContact`):
1. Loads the form by `id` (cached `config('setting.cache.form', 3600)` s). Forms with option sources are validated
   strictly (`DynamicFormInput`); plain forms are not validated server-side beyond the captcha.
2. Silently answers success when the e-mail is on the spam blocklist.
3. Upserts `contacts` (matched by `email`/`email_address` or `mobile`/`phone_number`; name from `fullname`/`name`),
   stores one `emails` row (`type` `inbox`, `raw_data` = all fields, `content` from `content`/`message`, `subject`
   from `subject` or "New Contact from <name>").
4. Dispatches `App\Events\ContactMessageReceived` (workflow trigger, after commit; not for forms `subscribe`,
   `newsletter`) and mirrors the message to Webmail when that module is enabled (`ContactIntakeBridge`).
5. Only when a posted key containing `mail` (not at position 0, e.g. `email`) holds a valid address: fires
   `SendConfirmToContactor` → queued mails: confirmation to the sender (`mail.customer-contact`), and the staff
   notice (`mail.notify`, subject `mgs.mail.new-contact-subject`) to setting `contact.notify_contact_email`, else
   `config('setting.contact.admin_email')`, else `config('setting.admin_email')`. The staff notice is skipped when
   Webmail keeps contacts in its inbox or a switched-on workflow on this form sends the staff notice; the
   confirmation is skipped when a switched-on workflow sends the reply.

Captcha middleware `recaptcha` (`App\Http\Middleware\VerifyRecaptchaMiddleware`): token from `captcha-response`,
`cf-turnstile-response`, `h-captcha-response` or `g-recaptcha-response`; provider from setting
`advanced.recaptcha_provider` (`off` | `google` | `cloudflare` | `hcaptcha`; `off` lets everything through). Failure:
JSON request → HTTP 400 `{"message":"Captcha verification failed. Please try again.","data":{"provider":"cloudflare","error":"missing_token"},"status":"error"}`
(errors `secret_missing`, `missing_token`, `site_key_missing`, `invalid_token`, `http_error`, `action_mismatch`,
`hostname_mismatch`); form post → redirect back with errors.

### Public APIs (`ISPA-AUTH-KEY` header = `ISPA_API_AUTH_KEY`, `api.verify`)

| Method + path | Notes |
|---|---|
| POST `/api/v2/public/contact` | `throttle.route:10,1`, **no captcha**. Body `name` (req), `email` (req), `message` (req), `company?` (100), `country?` (2), `phone_number?` (20), `source?` (50), `page_url?` (url), `subject?`. Answer `{"data":{"id":12,"email_id":34},"message":"...","status":"success"}`; same storage, events and mails as above. |
| GET `/api/v3/static/settings`, `/constants`, `/main-menu`, `/footer-menu`, `/routes` | app bootstrap data |
| GET `/api/v2/public/categories`, `/api/v2/public/backend` | |
| GET `/api/v2/public/form-option-sources/{source}/options` | `throttle.route:120,1`, no key |
| GET `/api/v2/public/site-status` | no key |
| GET `/api/i18n/{file}`, `/api/i18n/app/manifest.json` | public translation packs |

### Admin auth (`/api/v2/admin/auth/*`, no key header)

`POST /api/v2/admin/auth/sign-in` (`throttle.route:10,1`), body `username` (e-mail or username), `password`,
`remember?` (boolean). Only user types 0 and 1 with a matching password pass. Answers (all HTTP 200):
```json
{"message":"...","data":{"type":"auth","token":"5|plain...","user":{"uuid":"...","name":"...","email":"...","roles":[...],"settings":[...],"avatar":null},"locale":"vi"},"status":"success"}
{"data":{"type":"mfa_challenge","challenge_id":"<uuid>","email":"a@b.c","required_methods":["email_code"],"completed_methods":[],"current_method":"email_code","expires_at":"...","email_code_sent_at":"...","email_code_expires_at":"...","can_resend":true,"can_use_recovery_code":false,"recovery_codes_remaining":0},"status":"success"}
{"message":"<mgs.auth.failed>","status":"error"}
```
`user` keys are camelCase. Failure headers: `ISPA-AUTH-FAILED-REMAINING-COUNT`, `ISPA-AUTH-FAILED-REMAINING-MESSAGE`;
after 5 failures from one IP: `ISPA-AUTH-FAILED-BLOCK: 1`, `ISPA-AUTH-FAILED-REMAINING-TIME`, 5-minute block.
Next step for a challenge: `POST /api/v2/admin/auth/challenge` `{challenge_id (uuid), code (max 64)}` → another
challenge payload or the `auth` payload; `/challenge/resend`, `/challenge/recovery-code`. Token: Sanctum, audience
`admin`, abilities = the user's permissions; then `Authorization: Bearer <token>` on `GET /auth/me`,
`POST /auth/logout`, passkeys (`/auth/passkeys*`), `/auth/passkey/options` + `/auth/passkey/login`.
Second-factor mode per user (`user_settings` `security.mfa_mode`): `off`, `email_only`, `totp_only`,
`email_plus_totp`; staff manage it at `/api/v2/admin/account/mfa*` (status, `authenticator/start`,
`authenticator/confirm`, `DELETE authenticator`, `recovery-codes/regenerate`).

### Admin APIs (all `auth:sanctum` + `api.admin`, `throttle:500,1`; permission = policy key)

| Area | Routes | Permission keys |
|---|---|---|
| Users, roles | `/api/v2/admin/user*` (resource + `{uuid}/password`, `{uuid}/settings`, `{uuid}/email-verification/resend`, `{id}/switch`), `/api/v2/admin/role*` (+ `{id}/permissions` GET/PUT), `/api/v2/admin/permission*` | `user.*`, `role.*`, `permission.*` |
| Security | `/api/v2/admin/security/tokens*`, `/security/token-settings*`, `/security/step-up*` | Webmaster / own tokens |
| Settings | GET `/api/v2/admin/setting?…`, POST `/setting/save` (body `{ "<any bucket>": { "<setting_key>": value } }`, e.g. `{"a":{"advanced.recaptcha_provider":"cloudflare"}}`; unknown keys skipped, masked `********`/empty secrets kept), PUT `/setting/{id}/quick`, GET/PUT `/setting/homepage` | `setting.viewAny` (read), `setting.update` (save, `{id}`, quick) |
| Menus | `/api/v2/admin/menu` resource (numeric `{menu}` id; no uuid), `/menu/{menu}/items` resource. Store/update body: `name`, `group_key` (max 20), `language_id`, `status` (`status_published`), `items` (**required array**, may be `[]`; a missing `items` fails the save): each `{id?, name, title?, url, type (url\|category\|post\|...), target_type?, target_id?, custom?: {action: "_blank"}, items: [...]}`; order = array index | `menu.viewAny`, `menu.create`, `menu.update`, `menu.delete` |
| Categories | `/api/v2/admin/category` resource + `tree`, `menu`, `search`, `{id}/priority`; v3 `/api/v3/admin/category` | `category.*` |
| Forms | `/api/v2/admin/field` resource + `preview`, `search`, `option-sources` | `field.*` |
| Contacts | `/api/v2/admin/contact` resource + `counter`, `dashboard`, `export`, `import`, `reply`, `search`; `/api/v2/admin/email*` | `contact.*`, `email.*` |
| Uploads | `/api/v2/admin/upload` (index, store, `image`, `new`, `media`, `folder`, `dashboard`, `{id}/main`, `{type}`), `/api/v2/admin/storage*` | `upload.*`, `storage.*` (store, `new`, `{type}` = `upload.create`, see section 10) |
| Languages | `/api/v2/admin/language` resource + `flags`, `{id}/switch/{col}` (`col` = `for_web`, `for_adm`, `for_app`, `default_*`), `{id}/restore` | `language.*` |
| Translations | `/api/v2/admin/translate` resource + `search`, `{id}/switch`, PUT `generate` (`skip_sync?`) | `translate.*`, `translate.generate` |
| Provinces | `/api/v2/admin/province` + `tree/{id}`, `getFolderTree/{id}`, `{id}/switch` | `province.*` |
| Email templates | `/api/v2/admin/email-template` resource + `catalog`, `preview`, `{id}/variables` | `email_template.*` |
| Workflows | `/api/v2/admin/workflows*` (projects, versions `preview-publish`/`publish`, setup `test-run`), `/api/v2/admin/workflow*` | `workflow_project.*` (`publish`, `run`), `workflow_credential.manage` |
| Modules | `/api/v2/admin/utilities/modules*` (catalog, `install`, `installs`, `runtime/{name}` uninstall, `install-setting`, `integrity`, `admin-rebuild`) | Webmaster (list: any staff) |
| Core update | GET/POST `/api/v2/admin/core-update`, POST `/core-update/restore` | Webmaster, `throttle.route:6,1` |
| Backups | `/api/v2/admin/backups` (+ `destinations` CRUD, `{uuid}/test`, `run`, `status`, OAuth) | Webmaster |
| Cache | POST `/api/v2/admin/runtime-cache/clear`, `/optimize` | `throttle:3,1` |

### Webhooks
`POST /api/v2/workflow/webhooks/{token}` (`throttle.route:120,1`): starts a workflow whose trigger is a webhook.

## 5. Admin screens

| Screen | Admin path | Permission (menu rule) | What the operator does |
|---|---|---|---|
| Users | `/iPanel/user/manage`, `/user/create`, `/user/detail/:uuid` | `user.viewAny`, `user.create`, `user.view` | staff accounts, type, roles, password, second factor |
| Roles / permissions | `/iPanel/user/roles`, `/iPanel/user/permission` | `role.viewAny`, `permission.viewAny` | give keys to roles |
| Languages | `/iPanel/language/manage`, `/language/create` | `language.*` | add a language, switch web/admin/app use and the default |
| Translations | `/iPanel/language/translate/website`, `/app`, `/admin`, `/email` | `translate.*` | edit wording, then Generate |
| Provinces | `/iPanel/language/province` | `province.*` | location tree |
| Categories | `/iPanel/category/item` | `category.*` | category tree per language |
| Menus | `/iPanel/setting/content/menu` | `menu.*` | one menu per display location and language, items (link, category, page), order, nesting |
| Settings | `/iPanel/setting/hub` and the pages of section 2 | `setting.*` | site identity, contact recipients, mail server, captcha, uploads |
| Email templates | `/iPanel/setting/general/email-templates` | `email_template.viewAny` | edit subject/body of managed mails, preview with sample data |
| Workflows | `/iPanel/workflows/manage`, `/workflows/library`, `/workflows/import`, `/workflows/setup/:project`, `/workflows/credentials` | `workflow_project.viewAny` (`create` for import, `workflow_credential.manage`) | design, test, publish, switch on workflows; install templates (e.g. "Liên hệ mới") |
| Approvals | `/iPanel/approvals` | `agentic.approve` or `agentic.viewAny` | approve AI/workflow proposals |
| Modules + Core update | `/iPanel/setting/system/modules` | Webmaster | install/upgrade/uninstall hub modules; Core update card (installed vs hub version, preflight, Update/Repair/Restore) |
| Backups | `/iPanel/setting/system/backups` | Webmaster | destinations (local, S3, SFTP, WebDAV, Google Drive, OneDrive), schedule, run now, restore test |
| Widget library | `/iPanel/widget-library/manage` | `widget.viewAny` | widgets (needs the Widget module for slots content) |
| Contacts, forms, media (Content admin) | `/iPanel/contact/manage`, `/contact/field` (form builder), `/contact/view/:id`, `/iPanel/media/manage` | `contact.*`, `field.*`, `upload.*` | read messages, edit forms, media library — **only shown while the Content module is enabled** |

The Core update card asks the upgrade runner, a cron line of the code owner:
`* * * * * cd '<site base>' && php ispa upgrade --run-requested >/dev/null 2>&1` (the card prints the exact line). Body
of `POST /api/v2/admin/core-update`: `{version, confirm_backup: true, overwrite_modified?: true}` → 202
`{background_task_uuid}`; 409 `CORE_UPGRADE_RUNNING` or preflight issues. A site not installed from a core package
shows `CORE_NO_MANIFEST` and is updated by deploy instead.

## 6. Extension points

**Blade components** (in `resources/views/components`, usable in any project view):
- `<x-form-generate form="<form_id>" />` (default `contact`): renders the form with captcha, Alpine (`x-data`)
  and client validation; pushes its script to `@stack('script')`. `action-url` switches to the reviewed form
  variant. Override the markup per project: not supported (component view is Core's); build your own form posting to
  `route('ajax.contact-request')` instead (section 7).
- `<x-captcha :form-id="..." :form-name="..." />`: hidden `captcha-response` input + provider script
  (`window.__captcha = {provider, verificationProvider, siteKey}`).
- `<x-main-menu :template="true" />` (location `main_menu`; the project view `projects/<Folder>/views/components/main-menu.blade.php` gets `$menu` = collection of top-level `MenuItem`s, each with `->name`, `->title`, `->url`, `->type`, `->custom` (array), `->have_children` and children in `->items`; `projects/Default/views/components/main-menu.blade.php` is a complete example to copy), `<x-secondary-menu>` (`secondary_menu`),
  `<x-footer-menu>` (`footer_menu`), `<x-footer-secondary-menu>` (`secondary_footer`), `<x-sub-menu>` (`sub_menu`),
  mobile variants. With `:template="true"` (main, secondary, footer, footer-secondary) the component renders `<folder>::components.<name>` from
  `projects/<Folder>/views/components/`, else Core's default markup.
- `<x-seo />` (title/description/OG/canonical from `@section('seo-title')`, `seo-description`, `seo-image`,
  `seo-url`, `seo-type`, else `iSeo()`; `@stack('seo')`), `<x-cookie-acceptance />`, `<x-breadcrumbs>`,
  `<x-widget-slot slot-key="site.header.before">fallback</x-widget-slot>` (renders the fallback while the Widget
  module is off).
- `<x-email.layout :title="$subject" :brand="null" :live-url="null">…</x-email.layout>`: the branded mail frame
  (logo from `iSeo('logo.url')` or brand name, white card, footer; inline styles only). `view('mail.branded', ['title'
  => ..., 'body' => $html])` wraps a ready HTML string in it.

**Helpers**: `iSetting()`, `iSeo()`, `ires()`, `user('<attr>')`, `lang('id'|'path'|'path_alias')` (current
language row), `languages()`, `menu_navigate($item)` (URL of a menu item: absolute `url` as is, else `url($url)`; types `category`/`post` use the Content module's `category.<lang>` / `reader` routes; no language prefix is added, the language comes from session/cookie), `make_key([...])` (cache key).

**Services** a project may call:
- `Cms\Core\Interfaces\MenuItemInterface::getMenuItemListByMenuGroup(string $groupKey, bool $unused = false, ?int
  $languageId = null)`: top-level items of the published menu of that location in the current language, children in
  `->items`, cached and invalidated on menu save.
- `Cms\Core\Services\Mail\ManagedEmailTemplates`: `find($group, $key, $language = null)`, `render($template,
  $data)` → `['subject' => ..., 'html' => ...]` (values HTML-escaped; `{{ key }}`, `{{ $key }}`, dotted keys;
  builtins `site_name`, `site_url`), `ensureDefaults(array $keys)`.
- `Cms\Core\Mail\WorkflowMessageMail` (`new …($subject, $plainText, $replyTo = null)` or
  `::fromTemplate($subject, $html, $replyTo = null)`): branded mailable.
- Every outgoing mail gets the subject prefix `[<brand>] - ` (`App\Listeners\BrandMailSubject`,
  `App\Support\Mail\MailBrand::subject()`); brand = setting `basic.brand`, else `config('ispa-cms.project_brand')`,
  else `APP_NAME`.
- `App\Services\ContactSubmissionService::submit(array $data, string $context = 'contact')`: store a contact from
  project code with the same events/mails as the public API.
- `App\Support\LocaleManager`: `determineForWeb()`, `determineForApi()`, `isWebLocaleEnabled()`, `forgetCache()`.
  Web order: session `locale` → cookie `locale` → `config('ispa-cms.project_default_locale')` (a project sets it in its
  provider) → language row with `default_web` → `Accept-Language` → `app.locale`. Enabled web locales are cached 24 h
  (`enabled-web-language-locales`, `default_language`); `App\Observers\LanguageObserver` clears them on admin edits.

**Workflow nodes from a module or project**: a public method with the attribute
`#[Cms\Core\Workflows\Nodes\Attributes\WorkflowNode(type: '<prefix>.<name>', ...)]` and signature
`(array $config, Cms\Core\Workflows\Runtime\WorkflowContext $context): array`. The class must be in a namespace listed
in `core.workflow_nodes.allowlisted_namespaces` (empty by default, deny-by-default) and registered with
`Cms\Core\Workflows\Nodes\NodeRegistry::registerModuleService(Class::class)`, both from `app()->booted()`. Type must
match `^[a-z0-9_]+\.[a-z0-9_]+$` and be unique. Attribute fields: `type`, `version` (1), `group`, `safety`
(`read` | `internal_write` | `external_call` | `ai_spend` | `publish`), `approval` (`off` | `on` | `required`),
`permission` (key the run user must hold), `label`, `description` (translation keys), `schema` (JSON-schema subset of
the config; `x-expr: true` fields are evaluated), `defaults`, `outputs` (`['main']`), `icon`, `result`
(`[{key, type, label}]` for the data picker). The returned array is stored under the step's `storeAs` (`vars.*`). A
bad node is dropped alone and listed by `php artisan cms:workflow-integrity-check`.

**Triggers a project can use**: app event `App\Events\ContactMessageReceived` (message uuid, sender name, form,
time), model events, schedules, webhooks. Sample template: `php artisan cms:workflow-install-contact` creates the
inactive workflow "Liên hệ mới" (`contact-new-message`: optional AI spam label → in-app notice to staff → auto-reply
from managed template `contact_auto_reply`).

**Settings and config a project may set**: settings rows (admin or recipe 3), `config('ispa-cms.routes.category_navigation')`,
`config('ispa-cms.project_default_locale')`, `config('ispa-cms.project_brand')` from the project's
`CustomServiceProvider`. Translations: section 0.

**Do not edit**: anything under `cms/Core`, `app/`, `routes/`, `resources/views/components/*`, `resources/views/mail/*`,
`lang/*`, `config/setting.php` (generated), `public/iPanel`.

## 7. Recipes

### Recipe 0 — Start a new project (no generator command exists)
Core routes `/` to `PJ\<Folder>\Controllers\HomeController@index` for every project; `/{cate}/{slug}` and the
fallback (`navigate`) run Core's own `App\Http\Controllers\HomeController`, so a project provides only the home.
Copy the Default theme and rename it:
```bash
cp -R projects/Default projects/GiaoXuMoi
grep -rl 'PJ\\Default' projects/GiaoXuMoi | xargs sed -i '' 's/PJ\\Default/PJ\\GiaoXuMoi/g'   # GNU sed: -i without ''
# .env: VITE_TEMPLATE_FOLDER=GiaoXuMoi (VIEWS_PATH and TAILWIND_CSS follow it, section 0)
composer dump-autoload && php artisan optimize:clear && pnpm build
```
What the copy gives (keep or adapt): `Controllers/HomeController.php` (`class HomeController extends
App\Http\Controllers\Controller`, `index()` returns `view(config('ispa-cms.folder') . 'index')`), `Provider/
CustomServiceProvider.php` (loads `lang/` as namespace `default::`; keep it or rename it in the views too),
`routes/index.php` (a `Route::group` with namespace `\PJ\<Folder>\Controllers` and middleware `web`),
`views/layout/index.blade.php` (`@vite(['resources/css/app.css','resources/js/app.js'])`,
`@vite([config('ispa-cms.template_tailwind_css')])`, `@component('components.seo')`, stacks `head`, `end-script`,
`@yield('content')`, header with `<x-main-menu template />`, footer with `footer_menu`), `views/components/*.blade.php`,
`dev/theme.css` (`@import "tailwindcss" important;`, plugins, `@config "./tailwind.config.js"`, `@source
'../views/**/*.{html,vue,js,tsx,ts,php}'` and `'../../../resources/**/*...'`) and `dev/tailwind.config.js`. Utilities are
`important`: change a look by switching classes in Blade, never by CSS overrides. The Default layout has **no**
Alpine, validator or `script` stack: add them for forms (recipe 1, step 4). No CSRF meta tag is needed by Core's
components (they embed `csrf_token()`). Do not redeclare `/` in the project routes; give project pages one-segment
URLs (the fallback always runs last) or URLs that do not look like `{cate}/{slug}`.

### Recipe 1 — Contact form with captcha on a project page
Goal: a `/lien-he` page whose form lands in the admin inbox, mails staff and is protected by Turnstile.
1. Captcha: `/iPanel/setting/system/advanced`, group `advanced`: `recaptcha_provider` (setting_key
   `advanced.recaptcha_provider`; stored values / admin labels: `off` "Tắt (Turn off)", `google` "Google reCaptcha",
   `cloudflare` "Cloudflare Turnstile", `hcaptcha` "hCaptcha"); group `api`: `CLOUDFLARE_TURNSTILE_SITE_KEY` and `CLOUDFLARE_TURNSTILE_SECRET_KEY`
   (Google: `GOOGLE_RECAPTCHA_SITE_KEY`, `GOOGLE_RECAPTCHA_BE_KEY`; hCaptcha: `HCAPTCHA_SITE_KEY`,
   `HCAPTCHA_SECRET_KEY`). Save. A provider without site key shows a yellow "form does not work" box.
2. Recipient: `/iPanel/setting/general/contact`, `notify_contact_email` (setting_key `contact.notify_contact_email`) = the inbox address. Mail server:
   `/iPanel/setting/general/email`. Run a queue worker unless `QUEUE_CONNECTION=sync`.
3. Form: the seeded form `contact` (exists on every site: seeded by install and by every `cms:modules-sync`) has
   `fullname` (text, required, label key `validation.attributes.fullname`: "Họ và Tên" / "Fullname"), `email` (required),
   `mobile` (tel, optional, "Số điện thoại" / "Mobile number"), `message` (textarea, required, label key
   `validation.attributes.content`: "Nội dung" / "Content"); labels follow the page language. Use it as is; edit fields at
   `/iPanel/contact/field` (Content admin) or via `/api/v2/admin/field`. Keep a field named `email`: without a valid
   e-mail value no staff notice and no confirmation are sent. Edits to the seeded rows are reset by the next
   `cms:modules-sync` (section 10): for custom fields create your own form (new `form_id`) in the builder.
4. Layout `projects/<Folder>/views/layout/index.blade.php` must load Alpine and validator and have the script stack:
   ```blade
   <script defer src="{{ asset('js/alpine.min.js') }}"></script>
   <script src="{{ asset('js/validator.min.js') }}"></script>
   ...
   @stack('script')
   ```
5. Route `projects/<Folder>/routes/index.php`:
   ```php
   Route::middleware('web')->get('lien-he', fn () => view(config('ispa-cms.folder') . 'pages.contact'))->name('contact');
   ```
   View `projects/<Folder>/views/pages/contact.blade.php`:
   ```blade
   @extends(config('ispa-cms.folder') . 'layout.index')
   @section('seo-title', 'Liên hệ')
   @section('content')
       <div class="max-w-2xl mx-auto px-4 py-10">
           <x-form-generate form="contact" />
       </div>
   @endsection
   ```
6. Own markup instead of the component (any fields): post JSON to `route('ajax.contact-request')` with headers
   `Content-Type: application/json`, `Accept: application/json` and `X-CSRF-Token: {{ csrf_token() }}`, body `{id: 'contact', fullname, email, message, 'captcha-response': token}`; put
   `<x-captcha form-id="contact" />` inside the form to get the hidden input and provider script, and read
   `body.status === 'success'`.
7. Verify: submit → success message; `/iPanel/contact/manage` lists the message; staff inbox gets "new contact";
   `email_logs` has rows `notify` and `customer-contact`. Wrong/missing token → 400 `Captcha verification failed`.
Files: project layout, routes, page view. Nothing in Core.

### Recipe 2 — Send a branded e-mail from project code
```php
use Cms\Core\Mail\WorkflowMessageMail;
use Illuminate\Support\Facades\Mail;

// Plain text, paragraphs split on blank lines, escaped, inside <x-email.layout>; subject becomes "[Brand] - Cảm ơn".
Mail::to($email)->send(new WorkflowMessageMail('Cảm ơn bạn đã đăng ký', "Chào {$name},\n\nChúng tôi đã nhận đăng ký.", replyAddress: iSeo('email_contact') ?: null));
```
Editable by staff (managed template): create the row once, then render it.
```php
use Cms\Core\Models\EmailTemplate;
use Cms\Core\Services\Mail\ManagedEmailTemplates;

EmailTemplate::query()->firstOrCreate(
    ['group' => 'project', 'key_name' => 'retreat_thanks', 'language_id' => null],
    ['name' => 'Cảm ơn {{ name }}', 'content' => '<p>Chào {{ name }}, hẹn gặp tại {{ site_name }}.</p>', 'mail_class' => 'business']
);
$templates = app(ManagedEmailTemplates::class);
$tpl = $templates->find('project', 'retreat_thanks', app()->getLocale()); // falls back to the default language, then language_id null
['subject' => $subject, 'html' => $html] = $templates->render($tpl, ['name' => $name]);
Mail::to($email)->send(WorkflowMessageMail::fromTemplate($subject, $html));
```
Own Blade mail: in `projects/<Folder>/views/mail/thanks.blade.php` wrap the content in
`<x-email.layout :title="$subject"> … </x-email.layout>` (inline styles only) and send a Mailable with
`->view(config('ispa-cms.folder') . 'mail.thanks')`. Verify with `MAIL_MAILER=log` (storage/logs) or the mail log.

### Recipe 3 — Read and set a setting from a project
Read: `iSeo('brand')`, `iSeo('logo.url')`, `iSetting('contact.notify_contact_email')`,
`iSetting('api.GOOGLE_RECAPTCHA_SITE_KEY')`. Set (one-off, e.g. in a project seeder or `php artisan tinker`):
```php
use Cms\Core\Models\Setting;
$row = Setting::query()->where('setting_key', 'contact.notify_contact_email')->firstOrFail();
$row->value = 'office@giaoxu.vn';
$row->save();                          // Eloquent save: required for encrypted rows
\Artisan::call('cms:setting-initialize');   // rewrites config/setting.php, warms private values
app(\Cms\Core\Services\CMSSettingRuntime::class)->forget();
```
Then `php artisan config:cache` on a config-cached site. A new project setting: create the row with
`setting_key` `<existing group>.<name>`, `group_name`, `name`, `type` (`text`, `email`, `select`, ...),
`input_setting` `{"title":"<translation key>","description":"<key>","isEnv":false,"isPublic":true}`; a row in group
`contact` appears on the Contact settings page. Verify: `php artisan tinker --execute="echo iSetting('contact.notify_contact_email');"`.

### Recipe 4 — Add a menu location
The admin location list is fixed (`main_menu`, `footer_menu`, `user_menu`, `secondary_menu`, `main_mobile`,
`secondary_footer`) but lists any other `group_key` a menu already has (labelled with the raw key) and keeps it
selected when that menu is edited. To add `quick_links`:
1. Create one menu per language once (tinker or a project seeder):
   ```php
   use Cms\Core\Models\{Menu, Language};
   foreach (Language::query()->where('for_web', true)->get() as $lang) {
       Menu::query()->firstOrCreate(['group_key' => 'quick_links', 'language_id' => $lang->id],
           ['name' => 'Quick links ' . $lang->path, 'status' => 'status_published']);
   }
   ```
2. Staff then add items at `/iPanel/setting/content/menu` (edit each menu).
3. Render in a project view:
   ```blade
   @php($quick = app(\Cms\Core\Interfaces\MenuItemInterface::class)->getMenuItemListByMenuGroup('quick_links'))
   <ul class="space-y-2">
     @foreach($quick as $item)
       <li><a href="{{ menu_navigate($item) }}" target="{{ $item->custom['action'] ?? '_self' }}" class="hover:underline">{{ $item->name }}</a></li>
     @endforeach
   </ul>
   ```
`group_key` max 20 characters. Verify on each language (`/lang/en`).

### Recipe 5 — Add a workflow node from a project
`projects/<Folder>/Workflow/ParishNodes.php`:
```php
namespace PJ\<Folder>\Workflow;

use Cms\Core\Workflows\Nodes\Attributes\WorkflowNode;
use Cms\Core\Workflows\Runtime\WorkflowContext;

final class ParishNodes
{
    #[WorkflowNode(
        type: 'parish.mass_times',
        group: 'parish',
        safety: ['read'],
        approval: 'off',
        label: 'Mass times',
        schema: ['type' => 'object', 'properties' => ['day' => ['type' => 'string'], 'storeAs' => ['type' => 'string']]],
        defaults: ['day' => 'sunday', 'storeAs' => 'vars.mass'],
        result: [['key' => 'times', 'type' => 'list', 'label' => 'Times']],
    )]
    public function massTimes(array $config, WorkflowContext $context): array
    {
        return ['times' => $config['day'] === 'sunday' ? ['06:00', '08:00', '17:30'] : ['05:30']];
    }
}
```
In `projects/<Folder>/Provider/CustomServiceProvider.php` `boot()`:
```php
$this->app->booted(static function (): void {
    config(['core.workflow_nodes.allowlisted_namespaces' => array_values(array_unique([
        ...(array) config('core.workflow_nodes.allowlisted_namespaces', []), 'PJ\\<Folder>\\Workflow\\',
    ]))]);
    \Cms\Core\Workflows\Nodes\NodeRegistry::registerModuleService(\PJ\<Folder>\Workflow\ParishNodes::class);
});
```
Then `composer dump-autoload`, `php artisan optimize:clear`, `php artisan queue:restart`. Verify:
`php artisan cms:workflow-integrity-check` passes and the node shows in the designer palette (group `parish`).

### Recipe 6 — Languages of the site
`/iPanel/language/manage`: keep the rows to show, switch `for_web` on for each language visitors may choose and set
exactly one `default_web`; switch off unused ones. Visitors switch with links to `/lang/vi`, `/lang/en` (404 for a
language without `for_web`). Per-language content: menus (recipe 4: one menu per location and language), settings with
`language: true` (title, description, address) are edited per language on their settings page, translations at
`/iPanel/language/translate/website` then Generate. APIs pick the language from header `X-Locale`.

## 8. Test and verify

- Tests (Pest), scoped: `./vendor/bin/pest cms/Core/tests/Unit/Services/CaptchaGatewayTest.php
  cms/Core/tests/Unit/View/Components/CaptchaTest.php tests/Unit/VerifyRecaptchaMiddlewareTest.php`,
  `cms/Core/tests/Feature/Workflow/ContactWorkflowTemplateTest.php` (contact intake + workflow),
  `cms/Core/tests/Unit/Repositories/MenuItemRepositoryTest.php`, `tests/Unit/Support/LocaleManagerTest.php`,
  `cms/Core/tests/Feature/Settings/`, `cms/Core/tests/Feature/Workflow/Nodes/`, `cms/Core/tests/Feature/Modules/`.
- `php artisan cms:module-status`, `php artisan cms:core-upgrade --check`, `php artisan cms:workflow-integrity-check`,
  `php artisan route:list --path=ajax` (empty on a `Default` project).
- Browser: sign in at `/iPanel`, open Settings hub; submit the contact form on a project page and see it in
  `/iPanel/contact/manage`; switch language with `/lang/en`.

## 9. Sample tasks for the one-prompt check

### (a) New parish site
Request: "Set up our new parish site: Vietnamese and English, a contact form with captcha that sends messages to our inbox office@giaoxu.vn, and a main menu."

Expected steps:
1. Project `projects/GiaoXuMoi` copied from Default (recipe 0), `.env` `VITE_TEMPLATE_FOLDER=GiaoXuMoi` (not
   `Default`, else the `/ajax/*` routes do not exist), `composer dump-autoload`, `optimize:clear`, `pnpm build`.
2. Languages at `/iPanel/language/manage`: `vi` (`default_web`) and `en` with `for_web` on; others off. Language links
   `/lang/vi`, `/lang/en` in the layout.
3. Mail server at `/iPanel/setting/general/email` (`MAIL_*`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`); queue worker
   running unless `QUEUE_CONNECTION=sync`.
4. `/iPanel/setting/general/contact`: `notify_contact_email` = `office@giaoxu.vn`.
5. `/iPanel/setting/system/advanced`: `recaptcha_provider` = Cloudflare Turnstile; `api` group
   `CLOUDFLARE_TURNSTILE_SITE_KEY` + `CLOUDFLARE_TURNSTILE_SECRET_KEY` from the Cloudflare dashboard. Save.
6. Form `contact` (seeded; keep the `email` field). Layout loads `js/alpine.min.js`, `js/validator.min.js`, has
   `@stack('script')` (added to the Default layout copy). Project route `lien-he` + page view with
   `<x-form-generate form="contact" />` (recipe 1).
7. Main menu at `/iPanel/setting/content/menu`: one menu, location `main_menu`, language Tiếng Việt, status published,
   items; a second one for English (no menu is seeded). The copied header already renders `<x-main-menu template />`
   with `views/components/main-menu.blade.php` (`$menu`, `menu_navigate($item)`).
8. Verify: submit the form in both languages → success message, message in `/iPanel/contact/manage`, mail at
   office@giaoxu.vn with subject prefixed `[<brand>] - `; missing captcha → 400 `Captcha verification failed`.

### (b) Customization
Request: "Add a 'Quick links' menu in the sidebar of our pages that the office can edit, in both languages."

Expected steps:
1. Create menus `group_key` `quick_links` for `vi` and `en` (status `status_published`) once by tinker or a project
   seeder (recipe 4): the admin location list does not offer new locations until a menu with that key exists.
2. Office edits the items at `/iPanel/setting/content/menu`.
3. Sidebar partial in `projects/<Folder>/views/` calls
   `app(\Cms\Core\Interfaces\MenuItemInterface::class)->getMenuItemListByMenuGroup('quick_links')` and prints
   `menu_navigate($item)` / `$item->name` with Tailwind classes; `pnpm build` if new classes.
4. Verify on `/lang/vi` and `/lang/en`; a save in the admin clears the menu cache.

## 10. Known pitfalls

- `/ajax/*` routes (contact, comment, register, sign-in, provinces) exist only when `VITE_TEMPLATE_FOLDER` is not
  `Default`; `<x-form-generate>` then fails on `route('ajax.contact-request')`.
- Staff notice and sender confirmation are sent only when a posted key containing `mail` after its first letter (e.g.
  `email`, `email_address`) holds a valid address; a form without an e-mail field stores the message silently. Both
  are queued listeners. A switched-on "Liên hệ mới" workflow or Webmail inbox replaces the staff e-mail.
- `/ajax/contact-request` does not validate plain forms server-side (required/format checks are client JavaScript);
  only forms with option sources are validated.
- `POST /api/v2/public/contact` has no captcha (key header + 10/min per route only).
- `<x-form-generate>` needs `js/alpine.min.js`, `js/validator.min.js` and `@stack('script')` in the layout; without
  them the form does nothing on submit. Field labels are translation keys (`name_trans_key`): a new field needs its key
  in the website translations.
- Contacts, form builder and media screens are Content admin pages: with Content off, use the APIs.
- Menu location list in the admin is fixed (recipe 4); a menu exists per language, so an English page shows nothing
  until the `en` menu of that location exists. The second argument of `getMenuItemListByMenuGroup()` is ignored.
- `POST /api/v2/admin/upload/{type}` stores on `config('filesystems.default')` (`FILESYSTEM_DISK`, `local` when unset,
  i.e. not web-reachable) while `upload` store and `upload/new` always use `public`. All three need `upload.create`
  (since 2026-12-02); `POST upload/image` is served by `{type}` (registered before `image`), so every admin image
  picker needs that key. `upload` store and `upload/new` call an undefined global `id()` and answer 500 for everyone
  (found 2026-12-02, not fixed). Size limits come from `setting.upload.max_file_size.<type>` (bytes; image
  5 MB, document 100 MB, audio 10 MB as seeded, 12 MB default).
- `POST /api/v2/admin/setting/save` and `PUT /setting/{id}` need `setting.update` (since 2026-12-02; before, save
  needed only `setting.viewAny` and `PUT /setting/{id}` nothing).
- Admin permission refusals are HTTP 400 with `status: "error"`, and admin sign-in failures are HTTP 200 with
  `status: "error"`: check `status`, not the HTTP code.
- `cms:translation-generate` (and the admin Generate button) writes module language files only for modules under
  `cms/`; a hub-installed module in `runtime-modules/` keeps its packaged `lang/` files, so admin wording changes reach
  the shared `lang/<locale>/*.php` and JSON packs but not that module's `<namespace>::` files.
- `iSetting()` for a public row reads the `config/setting.php` snapshot: after changing a row in code run
  `cms:setting-initialize` (and `config:cache` on cached sites); `iSeo()` reads the runtime cache first.
- Language rows changed by raw SQL keep the 24-hour locale caches; edit through the admin or call
  `App\Support\LocaleManager::forgetCache()`.
- Core has no sitemap: add a project route.
- `cms:modules-sync` (run by deploys and installs) re-runs `FormAndFieldSeeder`, which `updateOrCreate`s the seeded
  `contact`/`comment` forms and their items by id: admin edits to those rows are put back (read from the seeder; not
  run). Items added with new ids stay.
- No menus are seeded: a fresh site shows no main menu until one is created per language. Menu items of type
  `category`/`post` need the Content module's routes.
- Menus created by code (recipe 4) skip the admin save's cache invalidation; the menu cache notices new rows after its
  short fingerprint window (or `php artisan cache:clear`).
