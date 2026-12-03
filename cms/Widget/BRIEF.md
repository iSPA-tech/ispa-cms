# Widget — Module Brief

Version 2026.11.02 · edition open · requires core `*` (any), Content `>=2026.11.00,<2027.00.00`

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

Widget runs the site's **shared areas** ("Khu vực chung"): named places in the project layout (above/below the
header, above/below the footer, before/after a page's content) where an editor drops widgets, edits their content,
previews the whole site with the draft, publishes it as a release, and can roll back to an older release. A widget
in an area can show everywhere, on every page of a page type, or on one page only.

Building blocks:
- **Slot** (area): a key declared in code (`site.header.before`, ...) and printed in the layout with `<x-widget-slot>`.
- **Widget definition + design**: Core rows `widgets` / `widget_themes` / `widget_inputs` (the "Widget library"). Each
  design is Blade-like markup with `{placeholders}`. Core owns them; this module only places them.
- **Instance / instance version**: the content (values) one placement shows, pinned to one widget + design.
- **Layout / draft / release**: one layout per project (`key` = `site`); every save changes the draft; publish copies
  the draft into an immutable release.

It does NOT:
- own the widget library, widget designs, hub download/update of widgets, or the widget blocks inside page content.
  Those are Core (admin `widget-library`, `/api/v2/admin/widget*`) and Content (page builder). They work with this
  module off; this brief covers them only as far as areas need them (sections 2, 6, 7).
- add public routes. `routes/web.php` is empty on purpose; areas render inside the project's own pages.
- support placement rules (show/hide conditions): `rules` must be `{}`.
- cache rendered HTML. Only the placement lookup is cached (section 2, "Rendering and caching").

## 2. Install and configure

**Requirements**
- Core (any version, `requires.core` = `*`) and Content `>=2026.11.00,<2027.00.00` enabled. Content registers the
  `page` target ("this page only") and sets it on its page route.
- Redis reachable from PHP through the `predis/predis` client (already a root dependency). Used directly, not through
  Laravel cache: placement cache on database **13**, preview sessions on database **14**, host/port/password taken from
  `config('database.redis.default')` (`REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD`). Override per store by adding
  `database.redis.widget_placement_cache` / `database.redis.widget_preview` arrays (`host`, `port`, `password`,
  `database`) to `config/database.php`.
- The project layout must print slots with `<x-widget-slot>` (below). Without them the admin menu entry is hidden.
- No external service. Hub widgets additionally need the site's hub credentials (below).

**Paths and install**
- Code: `cms/Widget/...` (source) or `runtime-modules/Widget/...` (hub). View namespace `widget` (no public views).
- Where it comes from: the module ships in the iSPA CMS source as `cms/Widget`, and from 2026.11.02 it is also on the
  hub (Settings > Modules lists it as "Widget"; a site without it installs it there, every site updates it there).
- Hub install: section 0. Widget adds no `install.artisan` commands. `cms:modules-sync Widget` runs
  `WidgetDatabaseSeeder` → `WidgetPermissionTableSeeder` (permissions, granted to roles `Webmaster` and `super-admin`).
  The package has `admin/`, so the admin is rebuilt.
- Source install: copy to `cms/Widget`, `composer dump-autoload`, `php artisan cms:module-status set Widget on`
  (migrates, seeds permissions, syncs translations), `php artisan cms:translation-generate`,
  `php artisan optimize:clear`, rebuild the admin (section 0). No front-end entries (`module.json` has no `frontend`).
- Disable: `php artisan cms:module-disable Widget`. It is refused while any `widget_instance_versions` row exists
  (`WidgetModuleDisableGuard`); `php artisan cms:widget-module-disable-check` reports why, read-only.

**`.env` keys** (none is required by this module)

| Key | Config | Default | Effect |
|---|---|---|---|
| `WIDGET_PREVIEW_FRAME_ANCESTORS` | `ispa-cms.widget_preview_frame_ancestors` | `''` | Extra CSP `frame-ancestors` sources for preview pages, space-separated, after `'self'`. Only for an admin on another origin (e.g. `http://admin.local:8081`). |
| `REDIS_HOST` / `REDIS_PORT` / `REDIS_PASSWORD` | `database.redis.default` | `127.0.0.1` / `6379` / none | Redis for the placement cache (db 13) and preview store (db 14). |
| `CMS_DOMAIN` + `CMS_DOMAIN_SECRET` | `ispa-cms.cms_domain`, `ispa-cms.cms_domain_secret` | none (else the encrypted `core_hub_credentials` row) | Hub credentials; needed only to download/update hub widgets (Core). |
| `PLATFORM_HUB_URL` | `ispa-cms.platform_hub_url` | `https://ispa.tech` | Hub base URL (https only). |
| `WIDGET_CATALOG_AUTHORING` | `ispa-cms.widget.catalog_authoring` | `false` | Local authoring copy only: hub/catalog widgets editable in place. Ignored when `APP_ENV=production`. |

Config flags a project sets in its `CustomServiceProvider::register()` (not `.env`):
- `config(['ispa-cms.widget_site_areas' => false])` turns the six standard slots off.
- `config(['content.widget_page_target' => false])` stops Content registering the `page` target (do it only when the
  project registers its own `page` target).

**Scheduler / queue**: none. Events are handled synchronously (cache purge on publish/rollback, manifest
materialization when a widget definition changes, repin when a hub widget is cloned into a site copy).

**Declaring slots in the project layout**

Six standard slots are registered for every project by Core (`App\Support\Widget\StandardWidgetSiteAreas`, from an
`app()->booted()` callback). Print them where they belong:

```blade
{{-- projects/<Folder>/views/layout/index.blade.php --}}
<x-widget-slot slot-key="site.header.before"></x-widget-slot>
@component(config('ispa-cms.folder') . 'components.header')@endcomponent
<x-widget-slot slot-key="site.header.after"></x-widget-slot>
<main>@yield('content')</main>
<x-widget-slot slot-key="site.footer.before"></x-widget-slot>
@component(config('ispa-cms.folder') . 'components.footer')@endcomponent
<x-widget-slot slot-key="site.footer.after"></x-widget-slot>

{{-- projects/<Folder>/views/pages/reader.blade.php (Content page view, $view = the page post) --}}
<x-widget-slot slot-key="page.before_content"></x-widget-slot>
@component('components.contents-view', ['content' => $view->content])@endcomponent
<x-widget-slot slot-key="page.after_content"></x-widget-slot>
```

| Slot key | Admin label (vi) | Template context | Cardinality |
|---|---|---|---|
| `site.header.before`, `site.header.after`, `site.footer.before`, `site.footer.after` | header/footer before/after | `site.shell` | `stack` |
| `page.before_content`, `page.after_content` | before/after page content | `page.static` | `stack` |

- `<x-widget-slot>` (`App\View\Components\WidgetSlot`, view `components.widget-slot`) is always available. Attributes:
  `slot-key` (required), `use-css` (bool, default false; adds the Tailwind browser CDN script and `@vite` of the
  project CSS before the widget HTML, for stand-alone previews only).
- Inner content is the fallback: `<x-widget-slot slot-key="site.header.after">@include(...)</x-widget-slot>` prints
  the inner markup when the slot has nothing published, when the module is off, or when every widget in it failed.
- A slot key that is not registered renders the fallback (or nothing). It never throws.
- Placing the same slot key twice in one page renders the same widgets twice.
- The admin menu "Khu vực chung" shows only when at least one slot is registered (`GET slots` `meta.area_count` > 0).

**Scopes: admin label → API values** (every slot accepts all three; the editor lists them in this order)

| Admin choice (vi / en) | `scope_type` | `scope_key` | `target_type` / `target_id` | Renders on |
|---|---|---|---|---|
| "Toàn website" / "Entire site" (default) | `global` | `null` | `null` | every response that prints the slot |
| "Theo loại trang" / "By page type", then a page type | `template` | a template context key; the editor offers only keys of registered target contexts, i.e. `page.static` ("Static Page") | `null` | responses printing a slot **whose own template context is that key** (`page.before_content`, `page.after_content`) |
| "Riêng trang này" / "Specific page", then a page | `target` | `null` | `page` / page post `uuid` | responses that announced that page as target |

- "Every page" for a header/footer area = `global`. Do not use "By page type" there: a `page.static` row in a
  `site.*` slot is accepted but never rendered.
- A slot that is printed only in one view (e.g. a home-only area) needs nothing more than `global`: it shows wherever
  the view prints it.

**Hub widgets (Core feature used by areas)**: admin `/iPanel/widget-library/manage`, tab "Trên hub" ("On the hub"),
button "Tải về" (Download) or "Cập nhật" (Update). Needs permission `widget.hub`, hub credentials, and no running
update batch. The site verifies the signed bundle (trusted release key, hashes), writes `widgets` (`origin=hub`,
`publisher`, `version`), designs matched by `theme_key` and inputs by `input_key` (ids kept, so placements keep
working), then regenerates design files. Editing a hub widget on the site saves a site copy (`origin=site`) and
repins area placements to it.

**Check it works**: `php artisan cms:module-status` shows `Widget` enabled; in the admin, "Khu vực chung"
(`/iPanel/site-layout/placements`) lists the six areas. Add a widget, publish, then load the home page: its HTML is
in the page. `php artisan cms:widget-registry-preflight` exits 0.

**Rendering and caching** (`Cms\Widget\SiteLayout\WidgetSlotRuntimeService`)
1. `<x-widget-slot>` builds a render context: project = `config('ispa-cms.folder_name')`, target = whatever the
   request set in `App\Support\Widget\WidgetRenderTarget` (Content's `reader` route sets `page` + page uuid for posts
   of type `page`).
2. Signed preview request (section 4) → the draft overlay is used instead of the release.
3. Otherwise the project's layout → `current_published_version_id`. No layout or no release → fallback.
4. Rows of that release for the slot, `enabled = true`, and scope `global`, or `template` with the slot's own template
   context key, or `target` matching the request target. Cached in Redis db 13 under
   `widget_placement_cache:<project>|<locale>|<slot>|<template|->|<target_type|->|<target_id|->|<release version>`,
   TTL 300 s; `WidgetLayoutPublished` / `WidgetLayoutRolledBack` purge every key of that layout.
5. Order: `stack` slots print global, then template, then target rows, each by `position`. `single`/`replace` slots
   print one row: target beats template beats global.
6. Each row renders its pinned instance version: blocked manifest or blocked widget → skipped; else Core's
   `LegacyWidgetRenderer` (schema check, value sanitizing, then `WidgetQueryService::preRender()` of the design file).
   A failed widget is skipped; its siblings still render.
7. HTML is never cached, and the CMS has no full-page cache. A design edit in the widget library shows on the next
   request; content edits in areas show only after publish, then on the very next request (the new release version
   is part of the cache key, and publish/rollback also purge the old keys). No `cache:clear` is needed.

`php artisan cms:widget-registry-preflight` compares the registry stored in every retained draft/release with the slots,
template contexts, target contexts and data providers registered now. Exit 0 = compatible; non-zero lists the drift.
Run it after changing a `CustomServiceProvider` that registers slots; deploys run it through `cms:deploy-preflight`.

## 3. Data

Every table carries `project_name` (the project folder name); every query is scoped to the active project. Admin APIs
use `uuid` (layouts, instances, placements) or version numbers, never ids, except Core widget/design ids.

| Model (`Cms\Widget\Models\`) | Table | Key columns | Notes |
|---|---|---|---|
| `WidgetLayout` | `widget_layouts` | `uuid`, `project_name`, `key` (`site`, unique per project), `current_draft_version_id`, `current_published_version_id` | one per project |
| `WidgetLayoutVersion` | `widget_layout_versions` | `layout_id`, `version` (unique per layout), `state` (`draft`, `superseded`, `release`), `based_on_version_id`, `rollback_of_version_id`, `lock_version`, `registry_contracts` (json), `registry_contract_hash`, `eligibility_snapshot`, `note`, `actor_id`, `published_at`, `published_by` | the draft is the row `current_draft_version_id` points to |
| `WidgetPlacement` | `widget_placements` | `uuid` (unique), `layout_version_id`, `widget_instance_version_id`, `slot_key`, `scope_type` (`global`, `template`, `target`), `scope_identity`, `scope_key` (template context), `target_type`, `target_id` (page uuid), `position`, `enabled`, `rules` (json, always `{}`) | rows are copied per version |
| `WidgetInstance` | `widget_instances` | `uuid`, `name`, `status` (`active`, archived), `created_by`, `updated_by` | the content one placement owns |
| `WidgetInstanceVersion` | `widget_instance_versions` | `instance_id`, `version`, `widget_id`, `widget_theme_id` (Core rows), `renderer_key`, `renderer_version`, `trust_classification`, `schema` (json), `schema_hash`, `values` (json), `provider_refs`, `artifact_manifest_id` | immutable, never deleted |
| `WidgetArtifactManifest` | `widget_artifact_manifests` | `manifest_hash`, `eligibility_state` (`pending`, approved, revoked), `attestation_version`, `blocked`, `control_version`, `approved_by/at`, `revoked_by/at`, `control_reason` | one per widget+design+project; approved automatically on place/preview/publish |
| `WidgetArtifactBlob` | `widget_artifact_blobs` | `artifact_hash`, `storage_disk`, `storage_key`, `byte_size`, `checksum` | files under `storage/app/widget_artifacts` |
| `WidgetIdempotencyKey` | `widget_idempotency_keys` | `action`, `resource_scope`, `idempotency_key`, `request_hash`, `state`, `http_status`, `expires_at` | replay of mutating calls |

Migrations change no table outside the module (two migrations rename permission rows of this module's own groups).

Core tables the module reads (owned by Core, section 6):
- `widgets`: `id`, `widget_key` (unique, immutable), `name`, `name_translations`, `description`, `js`, `origin`
  (`hub` | `site`), `publisher`, `version`, `cloned_from_widget_key`, `blocked_at`, `blocked_reason`.
- `widget_themes` (designs): `id`, `widget_id`, `theme_key` (unique per widget), `name`, `name_translations`, `content`
  (markup), `css`, `query` (json), `project_name` (json list of project folders; empty/`Default` = every project),
  `preview_image`, `preview_stale`.
- `widget_inputs` (fields): `id`, `widget_id`, `input_key` (unique per widget), `name` (placeholder name), `type`,
  `default_value`, `options` (json; `label`, and for repeaters `fields`, `max`, `item_label`).

## 4. Routes

### Public pages
None of its own. Areas render inside project pages. One public behaviour: middleware
`Cms\Widget\Http\Middleware\ResolveWidgetPreviewSession` is pushed onto the `web` group. A preview URL is a Laravel
temporary signed URL of the canonical page (`home`, or the target's route, e.g. `reader` with `slug`) carrying a
single-use 256-bit token, valid 300 s. The draft overlay is read from Redis db 14 and replaces the release for that
request only. Previews minted by the area editor (`editor_nonce`) wrap each area and widget in
`<div data-wpe-area-key>` / `data-wpe-placement-key` / `data-wpe-slot-key` markers (`display:contents`).

### APIs
Prefix `/api/v2/admin/widget`, middleware `auth:sanctum`, `api.admin` (no `ISPA-ADMIN-AUTH-KEY`). Permissions are
checked inside controllers/requests (`$user->can(...)`), not by route middleware. Project = the site's active project;
a `project_name`/`project` field is never accepted.

Response format is **not** `ires()`:
- Success: Laravel `JsonResource` → `{"data": {...}}` (lists: `{"data": [...], "links": {...}, "meta": {...}}`), or
  the plain objects below for publish/rollback/preview.
- Domain error: `{"status": 409, "code": "WIDGET_DRAFT_STALE", "message": "...", "correlation_id": "<uuid>",
  "details"?: {...}}`, HTTP = `status`.
- Not found / generic 422: `{"status": 404, "message": "...", "correlation_id": "..."}`.
- Codes: 403 `WIDGET_PERMISSION_DENIED`; 404 `WIDGET_MANIFEST_NOT_FOUND`; 409 `WIDGET_DRAFT_STALE`,
  `WIDGET_USAGE_CHANGED`, `WIDGET_IDEMPOTENCY_IN_PROGRESS`, `WIDGET_IDEMPOTENCY_MISMATCH`, `WIDGET_BLOCKED`,
  `WIDGET_REGISTRY_COMPATIBILITY_DRIFT`, `WIDGET_MANIFEST_REVOKED`, `WIDGET_MANIFEST_RUNTIME_BLOCKED`,
  `WIDGET_ATTESTATION_VERSION_STALE`, `WIDGET_RUNTIME_CONTROL_VERSION_STALE`, `WIDGET_PREVIEW_SESSION_EXPIRED`,
  `WIDGET_DEFINITION_IN_USE`, `WIDGET_TEMPLATE_IN_USE`, `WIDGET_INSTANCE_IN_USE`, `WIDGET_MODULE_IN_USE`;
  422 `WIDGET_MANIFEST_APPROVAL_REQUIRED`, `WIDGET_PROVIDER_INVALID`, `WIDGET_MANIFEST_SOURCE_INVALID`, `*_VALIDATION_FAILED`;
  500 `WIDGET_ARTIFACT_INTEGRITY_FAILED`; 503 `WIDGET_PROVIDER_UNAVAILABLE`, `WIDGET_MANIFEST_MATERIALIZATION_FAILED`,
  `WIDGET_RUNTIME_CONTROL_TOPOLOGY_UNAVAILABLE`.
- Mutations marked "Idem" need header `Idempotency-Key: <string>`; the same key + same body replays the first answer.
- Optimistic locking: the draft has `version` and `lock_version`; every write sends the values it last read and gets
  409 `WIDGET_DRAFT_STALE` when another save came first.

**Layout and draft**

| Method + path | Permission | Request | Response |
|---|---|---|---|
| GET `layouts` | `widget_layout.viewAny` | `per_page` (≤100) | paginated layouts |
| PUT `layouts/by-key/site` | `widget_layout.update` | — (only key `site`) | 201 created / 200 existing: `{data:{uuid,project_name,key,current_draft:{version,lock_version},current_published:{version}|null,created_at,updated_at}}` |
| GET `layouts/{uuid}` | `widget_layout.view` | — | same layout shape |
| GET `layouts/{uuid}/draft` | `widget_layout.view` | — | `{data:{version,lock_version,placements:[placement],instance_fingerprints:{<instance_uuid>:...},contents:{"<instance_uuid>:<version>":{widget_id,widget_theme_id,widget_name,widget_display_name,schema,values,is_blocked}}}}` |
| GET `layouts/{uuid}/draft/changes` | `widget_layout.view` | — | change list for the publish dialog |
| PUT `layouts/{uuid}/draft` | `widget_layout.update` | `expected_current_draft_id` (draft `version`), `expected_lock_version`, `placements[]` (whole set: `slot_key`, `scope_type`, `scope_key` (template), `target_type`+`target_id` (target), `widget_instance_uuid`, `widget_instance_version`, `position`, `enabled`, `rules` = `{}`) | draft shape |
| POST `layouts/{uuid}/draft/placements` (Idem) | `widget_layout.update` | `expected_draft_revision` (= `lock_version`), `slot_key`, `scope_type`, `scope_key`/`target_type`/`target_id` as above, `widget_id`, `widget_theme_id`, `values` (object, may be `{}`) | 201, draft shape + `meta.placement_uuid`. Creates the instance + version 1 for this placement. |
| PATCH `layouts/{uuid}/draft/placements/{placement_uuid}/content` (Idem) | `widget_layout.update` | `expected_draft_revision`, `values`, `widget_theme_id` (optional: switch design of the same widget) | 200, draft shape. New instance version, placement repinned. |
| POST `layouts/{uuid}/draft/placements/{placement_uuid}/duplicate` (Idem) | `widget_layout.update` | `expected_draft_revision` | 201, draft shape + `meta.placement_uuid` (copied instance) |
| POST `layouts/{uuid}/draft/instances/{instance_uuid}/versions-and-repin` (Idem) | `widget_layout.update` + `widget_instance.update` | `expected_current_instance_version`, `expected_draft_id`, `expected_draft_lock_version`, `usage_fingerprint` (from `instance_fingerprints`), `widget_id`, `widget_theme_id`, `values`, `provider_contract` | `{data:{instance,draft,sync_status}}`; 409 `WIDGET_USAGE_CHANGED` when sharers changed |
| POST `layouts/{uuid}/publish` (Idem) | `widget_layout.publish` | `expected_draft_id` (draft `version`), `expected_lock_version` | 200 `{release:{version,based_on_version,rollback_of_version,published_at,published_by,placements_count,registry_contract_hash},draft:{version,lock_version},sync_status:"ready"}` |
| POST `layouts/{uuid}/rollback` (Idem) | `widget_layout.rollback` | `source_release_version`, `expected_draft_id`, `expected_lock_version` | new release copied from the source (the source is never changed) + fresh draft |
| GET `layouts/{uuid}/releases` | `widget_layout.view` | `per_page` | `{data:[{version,based_on_version,rollback_of_version,published_at,published_by,placements_count,registry_contract_hash}]}` |
| POST `layouts/{uuid}/preview-sessions` | `widget_layout.preview` | `overlay[]` (same fields as draft placements, required, may be `[]`), `locale`*, `template_context` + `target_type` + `target_id` (optional, together), `viewport`, `editor_nonce` (alpha-dash ≤64) | 201 `{preview_url,expires_at,fingerprint,diagnostics:{project_name,layout_uuid,locale,template_context,target_type,target_id,canonical_route:{name,parameters},release_baseline,viewport}}`; 403/404/422 |

Placement shape: `{uuid,slot_key,scope_type,scope_key,target_type,target_id,widget_instance_uuid,widget_instance_version,position,enabled,rules}`.

Validation (draft save and placement create): unknown slot, scope type the slot does not support, unknown template
context, unknown target type, a target that is not found (404) or not readable (403, e.g. an unpublished page),
non-empty `rules`, a design not usable on this project, a blocked widget (409 `WIDGET_BLOCKED`).
Publish also checks registry compatibility (409 `WIDGET_REGISTRY_COMPATIBILITY_DRIFT`, `details.issues`), manifest
states and artifact checksums, and auto-approves pending/revoked manifests of the draft (audit `widget.auto_approved`).

**Catalogs and instances**

| Method + path | Permission | Notes |
|---|---|---|
| GET `slots` | `widget_layout.viewAny` | `{data:[{key,label_key,cardinality,supported_scope_types,fallback,trust_lane,availability}],meta:{area_count}}` |
| GET `target-contexts` | `widget_layout.viewAny` | `[{target_type,label_key,template_context_key,project_applicable}]` |
| GET `target-contexts/{type}/targets` | `widget_layout.viewAny` | `search` (≤255, `name LIKE`), `page`, `per_page` → `{data:[{target_id,label,route_name,route_parameters}],meta:{page,per_page,total}}` (`page`: published `type=page` posts, `route_name` `reader`, `{slug}`) |
| GET `target-contexts/{type}/targets/{target_id}` | `widget_layout.viewAny` | one target |
| GET `catalog/definitions`, `catalog/definitions/{widget_id}` | `widget_instance.viewAny` | placeable designs for this project: `{widget_id,widget_theme_id,name,theme_name,display_name,theme_display_name,label,eligible,manifest_hash,attestation_version,applicability,canonical_schema}`; blocked widgets left out |
| GET/POST `instances`, GET/PATCH/DELETE `instances/{uuid}`, GET `.../usage`, POST `.../clone`, `.../archive` | `widget_instance.viewAny` / `.view` / `.create` / `.update` / `.delete` | low-level instance API (POST/PATCH Idem: `name`, `widget_id`, `widget_theme_id`, `values`, `provider_contract`; PATCH also `expected_current_version`). The area editor uses the placement routes instead. |
| GET `catalog/manifests`, GET `catalog/manifests/source-fingerprint`, POST `catalog/manifests/materialize` | `widget_template.approve` | manifest inventory and materialize (`widget_id`, `widget_theme_id`, `expected_source_fingerprint`) |
| POST/DELETE `catalog/manifests/{manifest_hash}/approval` | `widget_template.approve` | `expected_attestation_version`, `reason` |
| POST/DELETE `catalog/manifests/{manifest_hash}/runtime-block` | `widget_template.emergencyDisable` | `expected_control_version`, `reason` (≥3 chars). A blocked manifest renders nothing on the live site. |
| GET `health` | `widget_instance.viewAny` | `{registry_drift, provider_usage, materialization, blob_manifest_integrity:{unreferenced_blob_count,unreferenced_manifest_count}, emergency_block:{blocked_manifest_count,...}}` |

### Webhooks / callbacks
None.

## 5. Admin screens

Admin SPA under `/iPanel/`. Module files `cms/Widget/admin/` (or `runtime-modules/Widget/admin/`).

| Screen | Admin path | Permission | What the operator does |
|---|---|---|---|
| Khu vực chung (Shared areas) | `site-layout/placements` (`site-layout` redirects here) | any of `widget_layout.viewAny`, `.update`, `.preview`, `.publish`, `.rollback`; menu hidden when no slot is registered | Structure tree of the six areas (header, content, footer) and a live preview of the site. Add a widget to an area (pick widget and design, choose "every page", "every page of this type" or "this page only" and the page), edit its content in the inspector or by clicking the preview, reorder, duplicate, disable, remove. Save keeps a draft; "Publish" shows the change list then publishes; history drawer lists releases and rolls back by copy. |
| Thư viện widget (Widget library, Core) | `widget-library/manage` | `widget.viewAny`; create `widget.create` + `widget_theme.trust` (any design markup counts as executable); edit `widget.update` (+ `widget_theme.trust` when markup/css changes); `widget.trust` only when the widget's `js` field is set; hub `widget.hub`; block `widget.block` | Tabs "Trên site" / "Trên hub". Create and edit widgets, fields and designs; usage counts (pages, areas); download/update hub widgets; emergency block. Old paths `site-layout/widgets`, `templates`, `widget-templates` redirect here. |
| Sửa thiết kế (Edit design, Core) | `widget-library/sources` | `widget.viewAny` | Design source editor (`site-layout/widget-templates/sources` redirects here). |

Permissions of this module (seeded by `WidgetPermissionTableSeeder`, given to roles `Webmaster`, `super-admin`):
`widget_instance.viewAny|view|create|update|delete`, `widget_layout.viewAny|view|update|preview|publish|rollback`,
`widget_template.approve|emergencyDisable`. These are separate keys (there is no single `widget_layout.*` entry); tick
each one in the role screen. An area editor needs `widget_layout.viewAny`, `widget_layout.view`, `widget_layout.update`,
`widget_layout.preview`, `widget_layout.publish` (and `widget_layout.rollback` to restore), plus
`widget_instance.viewAny`. The add drawer lists widgets from Core `GET widget/admin-list?placeable=1` (needs
`widget.viewAny`, gives pictures) and falls back to this module's `catalog/definitions` (`widget_instance.viewAny`).

## 6. Extension points

**Project-declared slots.** The module offers no admin screen or config file for new areas; a project declares them in
code. Use only the root contracts (`App\Contracts\Widget\...`), never a `Cms\Widget` class. Core registers the active
project's provider from `AppServiceProvider::register()` (only when `projects/<Folder>/Provider/CustomServiceProvider.php`
exists); register slots from a `$this->app->booted(...)` callback, which runs after the module rebinds the contracts in
its `boot()` (with the module off they are no-ops). Complete minimal file (merge into an existing one, keep its other code):

```php
<?php

namespace PJ\<Folder>\Provider;

use App\Contracts\Widget\DTO\WidgetSlotDefinition;
use App\Contracts\Widget\WidgetSlotRegistrar;
use Illuminate\Support\ServiceProvider;

class CustomServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->booted(function (): void {
            $this->app->make(WidgetSlotRegistrar::class)->registerSlot(
                new WidgetSlotDefinition('home.after_slider', 'widget_site_layout.slot.home_after_slider')
                // 3rd argument cardinality: WidgetSlotDefinition::CARDINALITY_STACK (default), CARDINALITY_SINGLE, CARDINALITY_REPLACE
            );
        });
    }
}
```
- `WidgetSlotDefinition(string $key, string $labelKey, string $cardinality = 'stack')`. A slot registered this way
  supports `global`, `template` and `target`, has no code fallback and trust lane `legacy`. Re-registering an identical
  declaration is a no-op; the same key with different fields throws `InvalidArgumentException` at boot.
- The six standard slots stay: Core registers them itself. Calling `StandardWidgetSiteAreas::register($this->app)`
  first is needed only when the project registers a target context that uses `page.static`. Leave
  `ispa-cms.widget_site_areas` unset (default `true`); `false` removes the six standard slots.
- Template contexts: `WidgetTemplateContextRegistrar::registerTemplateContext(string $key, array $slotKeys)` exists, but
  the editor's "By page type" list shows only template contexts that a registered target context points to (today
  `page.static`). A new context such as `page.home` is not offered there; do not register one for a one-view area,
  use `global`.
- The slot shows in "Khu vực chung" under its region by key: contains `header` → header, `footer` → footer, `content`
  or starts with `page.` → content, else "Other slots" ("Khu vực khác").
- Admin label: the editor translates `label_key`, then `widget_site_layout.slot.<key with . and : as _>`; when neither
  exists it shows the key's last segment with `_` → space. Add the label as a translation row: admin Languages >
  translations, admin tab (`/iPanel/language/translate/admin`), "Add": Group `widget_site_layout`, Name
  `slot.home_after_slider` (the stored key is `<group>.<name>` = `widget_site_layout.slot.home_after_slider`), text for
  `vi` and `en`, switch "for admin" on, save, then the screen's generate action (`PUT /api/v2/admin/translate/generate`).
  The admin loads its texts at runtime (`/api/v2/i18n/adm/<locale>`), so no admin rebuild; reload the page. Group names
  are at most 20 characters.
- Target contexts: `App\Contracts\Widget\WidgetTargetContextRegistrar::registerTargetContext(new
  WidgetTargetContextDefinition(targetType:, labelKey:, templateContextKey:, resolverService: <class implementing
  App\Contracts\Widget\WidgetTargetContextResolver>))`. The resolver implements `search()` and `resolve()` (throw
  `ModelNotFoundException` / `AuthorizationException`). Reference: `cms/Content/app/Widget/PageWidgetTargetContextResolver.php`.
- "This page only" needs the response to announce the page. Content does it in `BlogController::reader()` (route
  `reader`, URL `/about/{slug}`) when the post's `type` is `page` (admin: Content > pages, `/iPanel/post/page`; the
  editor's page picker lists exactly these, published only). Any other page (project route, other post types) must
  call it itself, before the layout renders, i.e. in the controller or at the top of the child view:
  `app(\App\Support\Widget\WidgetRenderTarget::class)->set('page', (string) $post->uuid);` (Blade:
  `@php(app(\App\Support\Widget\WidgetRenderTarget::class)->set('page', (string) $view->uuid))`, for example in a
  project's `pages/reader.blade.php`). The id must be the uuid of a `type=page` post, or no placement can target it.
- Every publish stores the registry (slots, template contexts, target contexts, providers) in `registry_contracts`.
  Removing or changing a slot/context that a retained draft or release uses makes publish return 409
  `WIDGET_REGISTRY_COMPATIBILITY_DRIFT` and `cms:widget-registry-preflight` (also run by `cms:deploy-preflight`) fail.
  Add, never rename.

**Widgets and designs (Core).** A widget = row in `widgets` + fields in `widget_inputs` + one or more designs in
`widget_themes`. Design `content` is markup with placeholders, rendered by `App\Services\WidgetQueryService::render()`:
- `{field_name}` → the field value (scalars are HTML-escaped; `textarea` is sanitized rich text). In a Blade argument
  write it quoted: `@if("{title}" !== "")`.
- `{image name="field" class="..." alt="..."}` → `<img>` (empty when no image). `{upload name="field"}` → file URL.
- `{repeat:items template=`<li>{items.title} {image name="items.photo"}</li>`}` → one copy per item of a `repeater`
  field; `{items.#}` = position. Field `options`: `{"fields":[{"name":"title","type":"text"},{"name":"photo","type":"image"}],"max":6,"item_label":"..."}` (max default 12, capped 100).
- `{list:name variable="$row" template=`...`}` → loop over the `list_<name>` value.
- `{query:post.latest variable="$post" limit="3" template=`...{{ $post->name }}...`}` → built-in queries
  `post.latest`, `product.latest`, `product.featured`, `product.hot`, `banner.main_slide`, `banner.popup_ads`
  (empty when the owning module is off).
- `{iSeo:key}` → site setting value. Other Blade in the design runs as Blade.
- Field types in the editor: `text`, `textarea`, `checkbox`, `radio`, `select`, `image`, `query`, `list`; `upload`
  and `repeater` are also understood by the renderer.
- Design `project_name` (json list): which projects may use it; empty or `Default` = all. Areas accept the same designs
  as pages.
- Saving a widget runs post-commit sync: `cms:export-widgets` (hub/catalog rows only) and a new design-file
  generation under `storage/app/widget_generations/<generation>/<project-slug>/widget_<wid>_theme_<tid>.blade.php`
  (pointer file `ACTIVE`). If it fails, the widget shows `sync_status: pending`; retry with
  `php artisan cms:retry-widget-artifact-publication` or the library's retry button.
- File lookup order per render: active generation (project, then `Default`), `storage/app/generated_widgets/<project-slug>/`,
  `storage/app/generated_widgets/default/`, `resources/views/widgets/`, `projects/<Folder>/views/widgets/`. Do not
  hand-write files there; designs come from the database.
- Minimal widget through the API (what the library form sends): `POST /api/v2/admin/widget` (`ires()` envelope,
  validation 406) with `name`*, `description`, `name_translations` (`{"vi":..,"en":..}`), `inputs[]` (`name`*,
  `type`*, `options` e.g. `{"label":"Tiêu đề"}`), `template[]` (`name`*, `content`*, `css`, `query`, `project_name`
  e.g. `["GiaoXu"]`). Answer `{data:{id, sync_status, ...}}`. Permissions `widget.create` and `widget_theme.trust`.
  Keys (`widget_key`, `theme_key`, `input_key`) are generated and immutable.
- Ready widgets: the iSPA catalog shipped with the CMS (`database/seeders/exported/`, seeded insert-only) has generic
  widgets for every project: "Features Section", "Slider", "Product List", "Location Sections Page", "About Sections
  Page", "Homepage CTA" (and a few more). None is a plain notice or banner; for those create a site widget. Hub widgets
  (library tab "Trên hub") depend on what the hub offers this site at the time; the module cannot list them offline.
- Tailwind: the public pages load only the CSS built by `pnpm build` (`resources/css/app.css` + the project's
  `dev/theme.css`). Design markup stored in the database (every site widget) and the generated files in
  `storage/app/*widget*/` (git-ignored) are not read by that build, so a class that appears only in a design is missing
  on the live site (the widget library's design preview loads the Tailwind CDN, so it can look right there). Either use classes the
  theme already compiles (classes used in `projects/<Folder>/views/**`), or list the design's classes in
  `projects/<Folder>/dev/theme.css` with Tailwind 4's `@source inline("bg-amber-50 border-l-4 border-amber-500 p-4 ...");`
  (or `@source '../Database/Seeders/exported/*.php';` for a project catalog), then `pnpm build` with the project's
  `VITE_TEMPLATE_*` values.

**Project widget catalog (widgets shipped with the project code).** A project folder is a widget publisher when it has
`projects/<Folder>/Database/Seeders/exported/` with `widgets.php`, `widget_themes.php`, `widget_inputs.php` (PHP arrays
of rows, `origin` = `hub`, `publisher` = `<Folder>`, stable `widget_key` / `theme_key` / `input_key`) and
`catalog.lock.php`. Core's `WidgetSeeder` (run by
`CoreTranslateTableSeeder` during `cms:modules-sync` and deploys) inserts a catalog widget only when no row has its
`widget_key`; `php artisan cms:sync-widgets` upserts every catalog row by key. Outside `local`, only designs for this
project (or `Default`) are synced.

**Events**: `WidgetLayoutPublished`, `WidgetLayoutRolledBack` (module events; listeners purge the placement cache and
log telemetry); listens to Core `LegacyWidgetDefinitionChanged` (materializes manifests) and `WidgetCloned` (repins
placements to a site copy).

**Do not edit**: anything in `cms/Widget` / `runtime-modules/Widget`, Core's widget classes, generated files in
`storage/app/widget_generations` and `storage/app/widget_artifacts`, rows of `widget_layout_versions` /
`widget_placements` / `widget_instance_versions` by SQL (immutability and FKs), and the `catalog.lock.php` by hand.

## 7. Recipes

1. **Add the standard areas to a project layout.** Edit `projects/<Folder>/views/layout/index.blade.php` for the four
   `site.*` slots and the Content page view `projects/<Folder>/views/pages/reader.blade.php` for `page.before_content` /
   `page.after_content`, exactly as in section 2 ("Declaring slots"). `php artisan view:clear`. Verify: "Khu vực chung"
   (`/iPanel/site-layout/placements`) lists the areas you printed (all six are registered either way).
2. **Notice on every page + banner on one page (admin).** Create or pick the widgets (recipe 4). In "Khu vực chung":
   select "Sau tiêu đề đầu trang" (`site.header.after`), add the notice widget, choose "Toàn website", fill its fields.
   Select "Sau nội dung trang" (`page.after_content`), add the banner, choose "Riêng trang này" and pick the page in the
   page search (Content pages of type `page`, published, admin list `/iPanel/post/page`). Preview, then "Xuất bản"
   (Publish). Verify: every page shows the notice; `/about/<slug>` of that page shows the banner, other pages do not.
3. **Same through the API** (headers `Authorization: Bearer <admin token>`, `Accept: application/json`;
   `Idempotency-Key: <new uuid>` on each mutation):
   1. `PUT /api/v2/admin/widget/layouts/by-key/site` → `data.uuid`, `data.current_draft.{version,lock_version}`.
   2. `GET /api/v2/admin/widget/target-contexts/page/targets?search=Liên hệ` → `data[0].target_id` (page uuid).
   3. `POST .../layouts/{uuid}/draft/placements` `{"expected_draft_revision": <lock_version>, "slot_key":
      "site.header.after", "scope_type": "global", "widget_id": 12, "widget_theme_id": 30, "values": {"title":
      "Giờ lễ", "content": "..."}}` → 201, new `data.lock_version`.
   4. Same with `"slot_key": "page.after_content", "scope_type": "target", "target_type": "page", "target_id":
      "<uuid>"` and the newest `lock_version`.
   5. `POST .../layouts/{uuid}/publish` `{"expected_draft_id": <draft version>, "expected_lock_version":
      <lock_version>}` → 200 `{release:{version:...},draft:{...}}`.
   `widget_id` / `widget_theme_id` come from `GET .../catalog/definitions`. Each call returns the whole draft; always
   send the latest `lock_version`, else 409 `WIDGET_DRAFT_STALE`.
4. **Create a simple widget for this site.** "Thư viện widget" (`/iPanel/widget-library/manage`) → "Trên site" → new
   widget. Name (vi/en). Fields: `title` (text, label "Tiêu đề"), `content` (textarea), optionally `image` (image),
   `link_url` / `link_text` (text). One design, projects = `<Folder>`, markup e.g.
   `<div class="rounded-lg bg-amber-50 p-4"><h3 class="font-bold">{title}</h3><div>{content}</div></div>`; for a
   banner `<a href="{link_url}">{image name="image" class="w-full rounded-lg"}</a>`. Save (permissions `widget.create` +
   `widget_theme.trust`). Make sure its Tailwind classes are compiled (section 6, "Tailwind"). It is now offered in the
   area add drawer and in page blocks. To ship it with the project code instead: on a local authoring copy
   (`WIDGET_CATALOG_AUTHORING=true`, not production) run `php artisan cms:widget-catalog-adopt <widget_key>
   --publisher=<Folder>`, `php artisan cms:export-widgets --publisher=<Folder>`, `php artisan cms:widget-catalog-verify
   --publisher=<Folder> --update-lock`, and commit `projects/<Folder>/Database/Seeders/exported/`.
5. **Area shown only on the home page, with its own admin name.** (a) Add the provider code of section 6 with key
   `home.after_slider` and label key `widget_site_layout.slot.home_after_slider`. (b) In the project's home view, right
   after the slider markup, print `<x-widget-slot slot-key="home.after_slider"></x-widget-slot>` (find it with
   `grep -rln "slider" projects/<Folder>/views`). (c) Add the label row
   (group `widget_site_layout`, name `slot.home_after_slider`, vi/en, for admin) and generate. (d)
   `php artisan optimize:clear`, then `php artisan cms:widget-registry-preflight` (0). (e) Verify
   `GET /api/v2/admin/widget/slots` lists it and "Khu vực chung" shows it under "Khu vực khác"; add a widget with
   "Toàn website" and publish: it appears only on the home page because only that view prints the slot. No template
   context is needed. Never rename the key afterwards (registry drift).
6. **Install a hub widget and place it.** Library → "Trên hub" → "Tải về" (`widget.hub`, hub credentials), then add it
   to an area and publish. Later "Cập nhật" moves it to the hub's latest version (shows impact first).

## 8. Test and verify

- Tests: `cms/Widget/tests` (61 files: `Feature/SiteLayout`, `Feature/Http`, `Feature/Preview`, `Feature/Rendering`,
  `Feature/Database`, `Feature/Console`, `Unit/...`). Run files or folders, never the whole suite:
  `php -d memory_limit=256M vendor/bin/pest cms/Widget/tests/Unit`,
  `php -d memory_limit=256M vendor/bin/pest cms/Widget/tests/Feature/SiteLayout/WidgetLayoutPublishTest.php`.
- Redis tests (preview, placement cache) need a throw-away Redis on `127.0.0.1:6399` (they flush dbs 13-15):
  `redis-server --port 6399 --save '' --appendonly no --daemonize yes --pidfile /tmp/redis6399.pid`; otherwise skipped.
- Core widget tests: `cms/Core/tests/Feature/Widget`, `cms/Core/tests/Unit/Widget`.
- Commands: `php artisan cms:widget-registry-preflight` (0 = compatible), `cms:widget-module-disable-check`,
  `cms:widget-manifests-reconcile` (materialize pending manifests for every widget/design/project),
  `cms:widget-site-layout-fixture` (local/testing only, refuses production).
- Browser: sign in as Webmaster, `/iPanel/site-layout/placements`, add a text widget to "after header", preview shows
  it, publish, open the site in a private window: present. Roll back to the previous release: gone after reload.

## 9. Sample tasks for the one-prompt check

**(a) Parish site "GiaoXu" (Content enabled, Widget not installed): show a Mass-times notice under the header on every
page and a donation banner after the content of the "Liên hệ" page only.**
1. Admin Settings > Modules → install Widget from the hub (or source: copy to `cms/Widget`, `composer dump-autoload`,
   `php artisan cms:module-status set Widget on`, `cms:translation-generate`, `optimize:clear`, rebuild admin).
   Check Redis is reachable (`REDIS_HOST`/`REDIS_PORT`); the module uses databases 13 and 14.
2. In `projects/GiaoXu/views/layout/index.blade.php` put `<x-widget-slot slot-key="site.header.after"></x-widget-slot>`
   right after the header component. In `projects/GiaoXu/views/pages/reader.blade.php` put
   `<x-widget-slot slot-key="page.after_content"></x-widget-slot>` after the content. `php artisan view:clear`.
3. Make sure "Liên hệ" is a Content page (`/iPanel/post/page`, type `page`, published); its URL is `/about/<slug>`.
4. Role for the editor (`/iPanel/user/roles`): `widget_layout.viewAny`, `.view`, `.update`, `.preview`, `.publish`,
   `.rollback`, `widget_instance.viewAny`, `widget.viewAny`; for creating widgets also `widget.create`,
   `widget_theme.trust`.
5. Widget library: create "Thông báo" (fields `title`, `content`) and "Banner" (fields `image`, `link_url`), designs for
   project `GiaoXu`, using theme-compiled classes or adding them with `@source inline(...)` + `pnpm build`.
6. "Khu vực chung": notice → "Sau tiêu đề đầu trang", "Toàn website" (`global`), fill the Mass times; banner → "Sau nội
   dung trang", "Riêng trang này" (`target`, `page`, page uuid), pick "Liên hệ". Preview, Publish.
7. Verify: every page shows the notice; `/about/<slug>` of "Liên hệ" shows the banner, other pages do not; release 1
   in history. No cache clear needed.

**(b) Customization: add an area under the home-page slider that only the home page shows, with its own admin name.**
1. `projects/<Folder>/Provider/CustomServiceProvider.php`: in `register()`, `$this->app->booted(fn () =>
   $this->app->make(WidgetSlotRegistrar::class)->registerSlot(new WidgetSlotDefinition('home.after_slider',
   'widget_site_layout.slot.home_after_slider')))`. No template context, no `StandardWidgetSiteAreas` call needed.
2. Print `<x-widget-slot slot-key="home.after_slider"></x-widget-slot>` under the slider in the project's home view.
3. Admin translations, admin tab: group `widget_site_layout`, name `slot.home_after_slider`, vi "Dưới ảnh trượt trang
   chủ", en "Below home slider", for admin on; generate; reload the admin.
4. `php artisan optimize:clear`; `php artisan cms:widget-registry-preflight` exits 0; `GET /api/v2/admin/widget/slots`
   lists `home.after_slider`; in "Khu vực chung" (group "Khu vực khác") place a widget with "Toàn website", publish;
   only the home page shows it.

## 10. Known pitfalls

- Nothing shows until **publish**. Saving only changes the draft; the live site reads the current release.
- The placement cache needs Redis: `get` failures fall back to the database, but writing the cache is not guarded, so
  with a published release and Redis down a page with `<x-widget-slot>` can fail. Preview minting also needs Redis.
- "This page only" works only on responses that call `WidgetRenderTarget::set()`; Content does it only on `reader`
  (`/about/{slug}`) for posts of type `page`. A project's own page routes must set it themselves.
- Targets must be published pages; a draft page cannot be picked (403).
- A `template` placement renders only in slots of the same template context: "By page type → Static Page" chosen in a
  header/footer area is saved but never rendered. Use "Toàn website" there.
- A new template context (e.g. `page.home`) is not offered by the editor unless a target context points to it.
- Renaming/removing a slot or context used by a retained release blocks publish (409 drift) and fails preflight.
- `WIDGET_DRAFT_STALE` (409): someone else saved first; reload the draft (`GET layouts/{uuid}/draft`) and retry.
- Hub widgets cannot be edited in place on a normal site: saving one creates a site copy (no further hub updates for
  it). Download/update is refused on an authoring copy (`WIDGET_AUTHORING_COPY`) and while an update batch runs.
- Design files are regenerated after every widget save; a `pending` sync leaves the old file in use until
  `cms:retry-widget-artifact-publication` succeeds.
- Classes used only in widget designs are not compiled by the site build (section 6, "Tailwind"); the library preview can
  look right while the live page is unstyled.
- A blocked widget (library "Chặn khẩn cấp", `widget.block`) or blocked manifest renders nothing anywhere, silently.
- `cms:module-disable Widget` is refused once any instance version exists, even if no area is in use.
- Admin numeric ids appear only for Core `widget_id` / `widget_theme_id`; never send a `project_name`.
