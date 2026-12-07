# Content — Module Brief

Version 2026.11.12 · edition open · requires Core `>=2026.11.13,<2027.00.00`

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

Content is the publishing base of most iSPA sites. It owns posts (`posts`: articles, static pages and the other post
types: audio, video, document, notification, admission, events, qa), the multilingual text records of places/items
(`contents`), reader bookmarks (`bookmarks`), the public blog pages (`/bai-viet/...`, `/blog/...`, `/news`,
`/about/{slug}`), the public/client read APIs for posts, categories and tags, the admin post/page/tag APIs, 16 Blade
widgets (`<x-post-latest>`, `<x-posts-by-category>`, ...), and six workflow nodes. A post body is a JSON list of blocks
rendered by the app components `components.contents-view` / `components.page-content-view`.

It does NOT (Core owns these, Content only uses them):
- categories (`Cms\Core\Models\Category`, table `categories`, admin API `/api/v2/admin/category`), the category links
  (`category_target`), slugs (`App\Models\Slug`, table `slugs`), SEO rows (`App\Models\Seo`, table `seos`), tags
  (`Cms\Core\Models\Tag`, tables `tags`/`tags_data`), uploads/media library, galleries, banners, comments, contacts
  and calendars. Content's admin bundle shows the Media, Contacts and Calendar menus, but their APIs are Core's.
- the root page URL `/{slug}`: Core's `App\Http\Controllers\HomeController::navigate` (route fallback `navigate`, non-Default
  projects) renders pages (section 4).
- render widgets placed in a page (Widget module / Core `<x-widget-view>`), translate or read aloud (Core events, AI providers).
- link the language versions of a post: each post has one `language_id`; there is no translation link between posts.

## 2. Install and configure

**Requirements**
- Core `>=2026.11.13,<2027.00.00`. No other module. Edition open.
- Optional: Widget module (page-level widget placement, section 6); an AI provider for the translate / answer tasks.
- The project needs `views/layout/index.blade.php` for the module's default blog pages (else they answer 404).

**Paths and install**
- Code: `cms/Content/...` (source) or `runtime-modules/Content/...` (hub). View namespace `content`, config prefix `content`.
- Hub install or source install: section 0. Content has an `admin/` folder (rebuild the admin after a source install)
  and no `install.artisan` commands.
- Content ships **no permission seeder**. The keys `post.*`, `tag.*`, `content.*` are seeded by Core's
  `PermissionTableSeed` only while Content is enabled, so after enabling Content run
  `php artisan cms:sync-permissions` (or `cms:modules-sync-permissions Core`). Keys:
  - `post.viewAny|view|create|edit|update|delete|comment|config|document|seo|video|audio|attachments|crawl|notification|admission|events|page|crawled`
  - `tag.viewAny|create|update|delete`
  - `content.viewAny|view|create|edit|update|delete|restore|confirm`
- Seeders shipped: `ContentAiRuntimeTaskSeeder` (AI task keys `content_post_translate_title_desc`,
  `content_agent_answer`), `ContentTranslateTableSeeder` (sidecars `database/seeders/sql/translate*.php`),
  `ContentDatabaseSeeder` (empty).
- Migrations (all listed in `module.json` `migrations.irreversible`) create `contents`, `posts`, `bookmarks`; two touch
  Core tables: `2026_11_21_200000_grant_tag_permissions_to_post_roles` (adds `tag.*` to roles holding the matching
  `post.*` key) and `2026_11_21_210000_fill_slug_category_from_target` (fills empty `slugs.category`).

**Settings, config and `.env`**

| Key | Where | Default | Effect |
|---|---|---|---|
| `content.purge_schedule` | config (set in project provider) | true | `false` removes the nightly purge schedule |
| `content.widget_page_target` | config (project provider) | true | `false` stops pages announcing themselves as Widget "page" targets |
| `content.workflow_nodes.allow_create_missing_tags` | `config/config.php` | true | workflow nodes may create missing post tags (user also needs `tag.create`) |
| `setting.cache.blog` | config (not defined in the shipped `config/setting.php`) | 3600 | TTL (s) of the `/news` list cache. A post save does **not** clear this cache: a new post shows on `/news` after the TTL or `php artisan cache:clear` |
| `setting.cache.cache.blog` | `config/setting.php` (`cache.cache.blog`, e.g. 300) | 3600 | TTL of the repository list caches; these are versioned and cleared on every admin post save |
| `ispa-cms.homepage_static_id` | config | — | post id `<x-static-page-view>` shows when no `id` is given |
| `CONTENT_AGENT_ANSWER_APPROVED_POSTS` | `.env` → `content.agent_answers.approved_posts` | `{}` | JSON map post uuid → content digest for the answer pilot (off while empty) |
| `CONTENT_AGENT_ANSWER_MAX_DOCUMENTS` / `_MAX_SECTION_CHARS` / `_MAX_DOCUMENT_CHARS` / `_MAX_CORPUS_CHARS` / `_EXCERPT_CHARS` | `.env` | 5 / 8000 / 30000 / 60000 / 320 | answer pilot limits |

A project sets config keys in `projects/<Folder>/Provider/CustomServiceProvider.php`, e.g.
`config(['content.purge_schedule' => false]);`.

**Scheduler** (`ContentServiceProvider`): `content:purge-deleted-posts --days=30 --limit=500 --apply` daily at 01:30,
`withoutOverlapping(120)`, `onOneServer()`. It permanently deletes posts soft-deleted 30+ days ago and their orphaned media.

**Commands**
- `content:purge-deleted-posts {--days=30} {--limit=500} {--apply}`: without `--apply` it only reports candidates.
- `cms:agent-answer-digests {uuid*}`: prints the `approved_posts` JSON map for the given published post uuids.
- `content:workflow-install-weekly-report {--locale=vi|en} {--suffix=}`: installs the inactive sample workflow "Báo cáo tuần".

**Queue**: deleting a post dispatches `CountPostTypeJob` and `GetPostIdsByTypeJob`; the default `sync` connection works.

**Check it works**: `php artisan route:list --name=article` lists `article.vi` (`bai-viet/{cate}/{slug}`) and
`article.en` (`blog/{cate}/{slug}`); `/news` answers 200 with the published articles of the current language.

## 3. Data

| Model | Table | Key columns | Relations / notes |
|---|---|---|---|
| `Cms\Content\Models\Post` | `posts` | `id`, `uuid` (unique), `name` (255), `description` (500), `hashtag` (json), `content` (json blocks), `type` (char 20), `video_url`, `category_id` (main category), `parent_id`, `language_id`, `user_id`, `config` (json), `review_pipeline` (json), `status`, `published_at`, soft deletes | see below |
| `Cms\Content\Models\Content` | `contents` | `uuid`, `name`, `description` (500), `content` (json), `video_url`, morph `target_type`/`target_id`, `language_id`, `user_id`, `status`, `is_confirmed`, `custom` (json), soft deletes; unique (`target_id`,`target_type`,`language_id`) | multilingual texts of a place/item; `audios` (uploads, pivot category `audios`) |
| `Cms\Content\Models\BookMark` | `bookmarks` | morph `target`, `user_id` | a user's saved post |

**Post**
- `status`: `status_draft`, `status_pending`, `status_published`, `status_archived` (`App\Enums\StatusEnum`; FK to `enumerates.enum_key`).
- `type`: free string ≤ 20. Used values: `post` (article), `page`, `audio`, `video`, `document`, `notification`,
  `admission`, `events`, `qa`. A post without a type counts as `post` for its slug.
- Public = `status = 'status_published'` and `published_at` null or ≤ now (scope `publicAt($asOf)`; `published()` from `StatusScope`).
- Appended attributes: `slug` (newest slug row), `has_video`, `published_date` (Carbon: `published_at` else `created_at`),
  `total_view`, `image` (main cover Upload).
- Relations: `category` (belongsTo, main), `categories` (via `category_target`), `editableCategories` (`is_root`),
  `tags` (Core tags of type post via `tags_data`), `slugs`/`latestSlug` (morph `slugs`), `seos`/`seo` (morph `seos`;
  `seo` = current language), `images`/`image` and `attachments` (uploads pivot categories `images` / `attachments`),
  `attachs`, `author` (user), `language`, `parent`/`children`.
- `config` keys written by the admin form: `featured`, `recommended`, `allowComment`, `requiredLogin`, `roles` (role ids),
  `is_full_page` (type post), `showApi`, `apiList`, `bookAuthor`, `bookReleaseDate`.
- Categories: Core `categories` rows with `type = 0` are post categories (`uid` char 10, `parent_id`, `status`).
  Saving a post with `category_id` writes one `category_target` row per selected category plus its descendants
  (`is_root` true for the selected one); `posts.category_id` = last selected id.

**Language** (`languages` table; usually id 1 = `vi`, id 2 = `en`; check with
`php artisan tinker --execute="dump(\Cms\Core\Models\Language::query()->get(['id','path'])->toArray());"`).
- Public queries use `lang('id', get_lang_id())`: the `languages` row whose `path` = `app()->getLocale()` (session /
  cookie `locale`, else `config('app.locale')`). A post shows only to visitors of its own `language_id`.
- The admin form sends the site's default language. Through the API, `language_id` < 1 or absent is saved as **null**,
  and a post with `language_id` null never appears on a public page or list. Always send `language_id`.

**Cover image** (`$post->image`, a `Cms\Core\Models\Upload`, first of `images`, or null). Properties (strings, URLs):
`url` (original), `cover_sm` 160x96, `cover_md` 300x180, `cover_lg` 600x360, `cover_xl` 1200x720, `facebook` 1200x630,
`twitter` 1024x512, `thumbnail_sm` 80x80, `sm` (300 wide) (`cms/Core/config/image_variants.php`). Saving a post builds
`cover_lg`, `cover_xl`, `facebook`, `twitter` (context `post.cover`); a variant that does not exist yet falls back to
another existing variant, else to the original `url`. `cover_*`, `thumbnail_sm`, `sm` are appended to JSON; read
`facebook` / `twitter` as properties (`$view->image->facebook`).

**Slugs** (`slugs`: `slug`, `category`, `target_type`, `target_id`, `language_id`)
- Saving a post calls `syncSlug()`: the text goes through `Str::slug()` (lowercase `a-z0-9-`), and if another `Post`
  row of the same language already has it, `-1`, `-2`, ... is appended. Uniqueness is per model class and language,
  so an article and a page cannot share a slug in one language; another model (gallery, category, product) may.
- `slugs.category` = the post type (`Post::slugCategoryFor()`); resolvers look up `page` / `post` by it.

**Block JSON** (`posts.content`, `contents.content`): a list, rendered in order.

```json
[{"type": "text", "value": "<p>HTML from the editor</p>"},
 {"type": "glossary", "value": "<p>...</p>"},
 {"type": "image", "value": [{"id": 12, "url": "storage/2026/12/a.jpg", "name": "a.jpg", "alt_text": "..."}], "options": {"alt": "...", "caption": "..."}},
 {"type": "video", "value": "https://www.youtube.com/watch?v=ID"},
 {"type": "widget", "widget_id": 5, "template_id": 2, "value": {}, "options": {}, "inputs": []},
 {"type": "data_chart", "value": {"version": 1, "chart_type": "line", "title": "...", "labels": ["a","b"], "series": [{"name": "x", "color": "blue", "values": [1,2]}]}, "options": {"layout": "wide"}}]
```

Validation on admin save (`ContentRequired`, `StructuredContentBlocks`): at least one non-empty text block, or a
`widget` / `data_chart` block; at most one `vehicle_comparison` block; `data_chart` must match the chart schema
(chart types `line`, `horizontal_bar`, `stacked_bar`, `grouped_bar`, `column`, `pie`, `radar`; 2-20 labels, 1-6 series,
numbers 0-1e9). Old posts may still hold an HTML string instead of a list.

## 4. Routes

### Public pages (`routes/web.php`, `web` middleware, no auth)

| URL | Route name | Controller | Data |
|---|---|---|---|
| `/bai-viet/{cate}/{slug}` / `/blog/{cate}/{slug}` | `article.vi` / `article.en` | `BlogController@article` | `$view` (Post), `$cate`, `$breadcrumbs` |
| `/bai-viet/{slug}` / `/blog/{slug}` | `category.vi` / `category.en` | `BlogController@category` | `$view` (Category), `$links`, `$breadcrumbs` |
| `/news` | `news` | `BlogController@news` | `$posts` (paginator), `$links`, `$breadcrumbs` |
| `/about/{slug}` | `reader` | `BlogController@reader` | `$view` (Post) |
| POST `/ajax/save-bookmark` | `ajax.save-bookmark` | `BookmarkAjaxController` | non-Default projects; body `type` (`post`), `id`; toggles; guest → 401 |
| GET `/ajax/content-view?uuid=` | `ajax.content-view` | `ContentAjaxController` | non-Default; `{data:{description, content (HTML), audios (HTML)}}` of a `contents` row |

Slug parameters must match `[a-zA-Z0-9-]+`. The route name suffix is `lang()->path`: only `vi` and `en` exist.

**View resolution** (`BlogController::pageView`): `<folder>::pages.<page>` (file
`projects/<Folder>/views/pages/{article,category,news,reader}.blade.php`) wins; else the module view
`content::pages.<page>` (overridable at `projects/<Folder>/views/modules/content/pages/<page>.blade.php`), rendered only
when `<folder>::layout.index` exists; else 404. The module views extend `<folder>::layout.index`, fill `content`, and
render a block list with `components.contents-view` (an HTML string is printed raw).

**Layout contract**: "missing layout gives 404" means `BlogController::pageView()` calls `abort(404)` when neither
`projects/<Folder>/views/pages/<page>.blade.php` nor `projects/<Folder>/views/layout/index.blade.php` exists. The module
pages only fill `@section('content')`; the SEO head comes from `@include('components.seo')`, which the layout must
include in `<head>` (section 6). Minimal layout:

```blade
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    @include('components.seo')
    @vite(['resources/css/app.css', config('ispa-cms.template_tailwind_css')])
</head>
<body>
    @yield('content')
    @stack('end-script')
</body>
</html>
```

**Members-only posts** (`config.requiredLogin` / `config.roles`): no Content query filters them. `/news`, category
pages, `<x-post-latest>`, `<x-posts-by-category>`, `<x-related-posts>`, search and every public API list and return
them like any post, and the article page renders them in full; the module's default `article` view does not check
them. Only a project view that calls `check_valid_access()` hides the body. The SEO head (title, description, share
image) is printed for everyone. Caches are per language, not per user, so never filter inside a cached block by user.

**What each page queries**
- article: published post of `type = post` in the current language whose slug = `{slug}`, with `slugs`, `images`,
  `attachments`, `category` (id, name, slugs), `author` (id, name, avatar). `{cate}` is not checked: any value works.
  On a miss: 301 to `document.show.<lang>` when the project has that route and the slug is a `document` post; home
  right after a language switch; else 404.
- category: published Core category with that slug, as `getCategoryBySlugWithPosts()` returns it. Without published
  children: `$view->append_posts` = paginator of published `post`s of the current language (12 per page, `?limit=`).
  With published children: `$view->child` = children, each with its own `append_posts` (≤ 12), and the parent has no
  `append_posts`.
- news: published `post`s of the current language that have a category, newest first, `?limit=` default 12, cached
  per language/page/limit for `setting.cache.blog` seconds (default 3600, not cleared on save).
- reader: any `Post` whose slug = `{slug}` (no type filter); 404 unless published and `published_at` empty or past
  (`Post::publicAt(now())`). A `page` sets the Widget page target.

**Root page `/{slug}`** (Core `HomeController::navigate`, fallback route, non-Default projects): a slug row with
category `page` renders `<folder>::pages.page.show` (`projects/<Folder>/views/pages/page/show.blade.php`) with `$view` =
the Post. `privacy-policy` / `terms-of-service` render `pages.reader` with `$article`. A draft or not-yet-due Post
target gives 404 on both (check in `app/Http/Controllers/HomeController.php`). Projects render
pages with `@component('components.page-content-view', ['content' => $view->content])@endcomponent`.

### APIs

**Admin** (`routes/api.php`): prefix `/api/v2/admin`, middleware `auth:sanctum`, `api.admin`, `throttle:500,1`
(no `ISPA-ADMIN-AUTH-KEY`). Permission checks run in the controller: a refusal answers **HTTP 400**
`{"status":"error","message":"<no permission>"}`, not 403. Author rule: `view`, `update`, `delete`, `restore` also pass
for the post's author (`user_id`). With `APP_ENV=local` every policy passes.

| Method + path | Check | Request | Response |
|---|---|---|---|
| GET `post` | `post.viewAny` | `type` (default `post`; comma list allowed), `keywords` (name/content LIKE), `categoryId` (id or cascader array; includes descendants), `pageSize` (1-100, default 10), other columns as filters (e.g. `status`) | paginated `PostResource`: `{id,uuid,name,slug,config,type,status,created_at,published_at,hasVideo,image,language,isPublished,isDeleted,hasAttach,category,categories,images,author}` |
| POST `post` | `post.create` | body below; `slugs.slug` required | `{message,status}` |
| GET `post/{uuid}` | `post.view` | — | post with images, author, categories, language, slugs, seo, `convert_content` (rendered HTML) |
| GET `post/{uuid}/edit` | `post.update` | — | `PostEditResource` (all columns, `slugs`, `seos`, `images`, `attachments`, `tags`, `category_id` as cascader paths) |
| PUT `post/{uuid}` | `post.update` | body below | `{message,data,status}` (`data` = an internal cache key string; ignore it) |
| DELETE `post/{uuid}` | `post.delete` | — | soft delete |
| PUT `post/{uuid}/restore` | `post.restore` (not seeded) or author | — | |
| PUT `post/{uuid}/quick` | `post.update` key in `QuickUpdatePostRequest` (HTTP **403**, no author rule) | `status`* (`status_published` or `status_draft`) | |
| GET `post/search` | `post.viewAny` | `query` (fulltext), `type`, `limit` (20) | `PostCollection` |
| POST `post/crawler`, `post/crawler/translate`, `post/crawler/save` | — | article URL crawl (admin "Crawl post"); save only where a module/project handles `PostCrawlDataSubmitted` | |
| GET `dashboard/post` | `post.viewAny` | `reload` (bool) | dashboard counts |
| GET `tag/search`; resource `tag` (`{uuid}`) | `tag.viewAny`/`create`/`update`/`delete` | `name`* | |
| resource `content` (`{uuid}`), PUT `content/{uuid}/quick|confirmation|translate|convert` | `content.*` (confirm: `content.confirm`) | | `contents` records |
| GET `/api/v3/admin/post` | `auth:sanctum`, `api.admin:admin,service` | `perPage`, `keywords`, `categoryId`, `userId`, `type`, `status` | |

Store / update body (`StorePostRequest` / `UpdatePostRequest`, `RedirectFailedTrait` → 406 on failure):

```json
{"name": "Lễ Giáng Sinh 2026", "type": "post", "status": "status_published", "description": "≤500 chars",
 "language_id": 1, "published_at": "2026-12-01 08:00:00", "video_url": null, "parent_id": 0,
 "category_id": [[3, 7]], "tag_id": [4, 9],
 "content": [{"type": "text", "value": "<p>...</p>"}],
 "slugs": {"slug": "le-giang-sinh-2026"},
 "seos": [{"language_id": 1, "title": "SEO title", "description": "SEO description", "hashtag": "a, b"}],
 "images": [{"id": 12}], "attachments": [{"id": 30}],
 "config": {"featured": true, "requiredLogin": false, "roles": []}}
```

`name`* (≤255), `type`* (≤20), `status`* (an `enumerates.enum_key`), `content` (block rules, section 3). When
`category_id` is absent, all category links of the post are removed. `seos` rows are matched by `id` or
`language_id`. The first image is the cover (`main`).

**Public** (`routes/public-api.php`, header `ISPA-AUTH-KEY`, middleware `api.verify`; responses `ires()`, data = models):
- `/api/v3/category`: GET `/`, `all`, `featured`, `{uid}`, `{uid}/post`, `{slug}/tree-with-post`, `{slug}/all-posts-of-tree`.
- `/api/v3/post`: GET `all` (`pageSize`/`limit` ≤100, `page`, `keyword`, `category`, `category_ids`, `tag`, `type`),
  `latest` (`limit`), `featured` (`limit`, `config.featured`), `recommended` (`limit`, `config.recommended`), `{uuid}`,
  `slug/{slug}`, `about/{slug}`. `slug/{slug}`: published post of the current language with author, slugs, seos, images,
  tags, category, categories, and `image.cover_lg|cover_xl|facebook|twitter`; 404 → `{"status":"error","data":{"detail_slug":"..."}}`.
- `/api/v3/tag`: GET `/`, `{slug}`.
- `/api/v2/public/article`: GET `/` (`limit`), `{uid}`, `{categorySlug}/{postSlug}`; `view/article/{uid}` (HTML web
  view, route `api-web-view-article`) and `view/article/{uid}/json`.
- Client (`/api/v2/client`, `api.verify`, `api.log`, `auth:sanctum`, `api.audience:client`, `throttle:20,1,v2-client:`):
  GET `{user uuid}/post`, `{user uuid}/post/{uid}`; bookmarks GET `bookmark`, GET `bookmark/status`, POST `bookmark/toggle`.

### Webhooks / callbacks

None.

## 5. Admin screens

Paths are under `/iPanel/`. Menu groups come from `cms/Content/admin` (hidden while Content is off).

| Screen | Path (route name) | Rule | What the operator does |
|---|---|---|---|
| Posts dashboard | `post/dashboard` (`post-dashboard`) | `post.viewAny` | counts, pending queue |
| Articles | `post/manage` (`post-post`) | `post.viewAny` | list, filter by category/status, bulk publish/unpublish/category/delete |
| Audio / Video / Documents / Notifications / Admission / Events | `post/audio`, `post/video`, `post/document`, `post/notification`, `post/admission`, `post/events` | `post.audio`, `post.video`, `post.document`, `post.notification`, `post.admission`, `post.events` | same list per type |
| Pages | `post/page` (`post-page`) | `post.page` | static pages (type `page`) |
| Create / edit / view | `post/create?type=<type>`, `post/update/:uuid`, `post/view/:uuid` | `post.create` / `post.update` / `post.view` | block editor, categories, tags, cover, attachments, slug, SEO per language, config switches, publish date |
| Q&A | `post/qa`, `post/qa/question/create`, `post/qa/answer/:uuid` | `post.viewAny` | type `qa`; answering with "send email" mails the asker once |
| Post categories | `post/category` (`post-category`) | `category.viewAny` | Core category screen, type post |
| Crawl post | `post/crawl` | `post.crawl` | read an article URL into a draft |
| Comments | `post/comment`, `/comments` | `comment.viewAny` | moderate (Core comments) |
| Contents | `post/content` | `content.viewAny` | `contents` records (resource `content/contents`) |
| Media | `media/manage`, `media/banner`, `media/gallery/*` | `upload.viewAny`, `banner.viewAny`, `gallery.viewAny` | Core uploads, banners, galleries |
| Contacts | `contact/*` | `contact.viewAny`, `email.viewAny`, `email.create` | Core contacts, form builder, mail |
| Calendar | `calendar` | calendars | Core calendar |

"My tasks" lists pending comments (`comment.viewAny`) and pending posts (`post.viewAny`) from `ContentAttentionProvider`.
Publishing: there is no separate publish key. A new post (any `status`, published included) needs `post.create`;
changing an existing post, its status included, needs `post.update` (or being its author). `PUT post/{uuid}/quick`
needs the `post.update` key itself (the author rule does not apply there). The type keys (`post.page`, `post.video`, ...) only show the admin menus; the API does not check them.
Content does not check the user type: any account that passes `api.admin` (type 0 or 1) and holds the keys can publish.
Webmaster (type 0) is not bypassed for `post.*`: give staff, Webmaster included, a role with the keys (section 0).

## 6. Extension points

**View overrides**
- Blog pages: `projects/<Folder>/views/pages/{article,category,news,reader}.blade.php` (preferred, read first), or
  `projects/<Folder>/views/modules/content/pages/<page>.blade.php`. Root pages: `projects/<Folder>/views/pages/page/show.blade.php`.
- Shared renderers (app views, override per project at `projects/<Folder>/views/components/...` only when a component is
  called with `template`; the plain `@include('components.contents-view')` uses `resources/views`): `components.contents-view`
  (`$content`, optional `$limit`, `$isEnableAds`), `components.page-content-view` (each block in `<section id="page-content-N">`,
  widget blocks may use `widget_key`/`theme_key`), `components.content-image-block`.
- SEO: the layout includes `components.seo`, which reads sections `seo-title`, `seo-description`, `seo-hashtag`,
  `seo-type`, `seo-url`, `seo-image`, `seo-image-facebook`, `seo-image-twitter` (defaults from `iSeo()` settings) and
  prints `og:video` from `$view->video_url`. A post view sets them from the post's SEO row:

```blade
@section('seo-title', optional($view->seo)->title ?: $view->name)
@section('seo-description', optional($view->seo)->description ?: $view->description)
@section('seo-hashtag', implode(', ', $view->getHashtags()))
@if ($view->image) @section('seo-image-facebook', $view->image->facebook) @endif
@section('seo-type', 'article')
```

**Blade components** (registered unprefixed; also `<x-content::...>`). With the `template` attribute the view is
looked up as `<folder>::components.<name>` (project file `projects/<Folder>/views/components/<name>.blade.php`),
otherwise `components.<name>` in `resources/views`.

| Tag | Attributes (default) | View | Variables |
|---|---|---|---|
| `<x-post-latest>` | `limit` 10, `template`, `themeId` 0, `articleType` post | `components.post-latest-{themeId}` | `$list` (posts with slugs, category+slugs, images) |
| `<x-posts-by-category>` | `categoryId` or `categoryIds` (csv/array), `limit` 10, `template`, `themeId` 0, `type` post, `viewMoreUrl`, `routerName`, `title` | `components.posts-by-category-{themeId}` | `$category`, `$posts` (array, descendants included), `$title`, `$viewMoreUrl`, `$routerName` |
| `<x-related-posts>` | `categoryId`, `postId`, `limit` 6, `templateId` "0", `articleType` post, `template` | `components.related-posts-{articleType}-{templateId}` | `$related` (collection) |
| `<x-post-feature>` | `cateId`, `type` latest, `title`, `description`, `limit` 3 (2-4), `articleType` | `components.post-feature` | |
| `<x-post-slider>` | `limit` 4, `type` featured, `articleType`, `template` | `components.post-slider` | |
| `<x-best-view-of-post>` | `fromDate`, `toDate`, `months` 6, `limit` 4, `themeId`, `template` | `components.best-view-of-post[-{themeId}]` | |
| `<x-latest-events>`, `<x-tags-related>` | `limit`, `themeId`, `template` | `components.latest-events[-N]`, `components.tags-related[-N]` | |
| `<x-latest-audio>`, `<x-latest-video>`, `<x-latest-document>`, `<x-latest-glossary>` | `limit`/`pageSize`, `theme_id` 0, `template` | `components.latest-audio-{theme_id}`, ... `latest-documents-{theme_id}`, `latest-glossary-{theme_id}` | |
| `<x-document-latest>` | `limit` 4, `template` | | |
| `<x-about-us>` | `id`, `template` | `components.about-us` | |
| `<x-save-bookmark>` | `type` (`Post`), `id`, `template` | `components.save-bookmark` | |
| `<x-static-page-view>` | `id` (else `ispa-cms.homepage_static_id`) | `components.static-page-view` | |

**Access helper**: `check_valid_access(array $config = []): bool` (global, `app/Helpers/helpers.php`). Returns false
only when `$config` has both keys `requiredLogin` and `roles`, `requiredLogin === true`, and the visitor is a guest
or holds none of the role ids in `roles` (an empty `roles` list lets any signed-in user in; role id 1 always passes).
Pass `$view->config ?? []` (null throws a TypeError). For lists, filter the rows after loading (they are not
cached per user): `$posts->filter(fn ($p) => check_valid_access($p->config ?? []))`; list queries that select only
some columns (`/news`, category pages, `<x-post-latest>`) do not load `config`, so build such a list in the project
(section 7, recipe 5) or hide only the body.

**`<x-related-posts>`** (`RelatedPosts`, calls `PostInterface::getRelatedPosts($categoryId, $postId, $limit, $articleType)`):
attributes `categoryId` (int, required in practice), `postId` (int), `limit` (6), `templateId` (string "0"),
`articleType` ("post"), `template` (bool). View `components.related-posts-{articleType}-{templateId}`, e.g.
`<x-related-posts :categoryId="7" :postId="$view->id" :limit="5" templateId="1" template />` →
`projects/<Folder>/views/components/related-posts-post-1.blade.php` (without `template`: `resources/views/components/related-posts-post-1.blade.php`).
Variable `$related`: collection of published posts of the same type and current language, excluding `postId`, linked
to that one category (published) through `category_target`, newest first; each with `images`, `slugs`, `seos`,
`category`, so `$item->name`, `$item->slug`, `$item->category->slug`, `$item->image?->cover_lg`, `$item->published_date`.
Members-only posts are not excluded. Several categories: pass one (usually `$view->category_id`, the main one).

**PHP API** (`@api`, Content public API; a dependent module declares `requires.content`):
`Cms\Content\Interfaces\PostInterface` (bound to `PostRepository`), e.g. `getLatestPostByType($type, $limit)`,
`getPostListByTypeAndCategorySlug($type, $categorySlug, $pageSize)`, `getPostsByCategoriesIds($ids, $page, $pageSize, $type)`,
`getRelatedPosts($categoryId, $postId, $limit, $type)`, `getPostDetailBySlugAndType($slug, $type)`,
`getPostDetailBySlug($slug)`, `getFeaturedPosts($limit)`, `getPostByTypeAndConfig($type, $configKey, $limit)`,
`searchByType($keywords, $pageSize, $page, $type)`. All read published rows of the current language
(`lang('id', get_lang_id())`), cached and invalidated on post save. `take 1` methods return a model or null; list
methods return a collection or paginator. Also `Post::publicAt($asOf)`, `Post::slugCategoryFor()`.
A project that needs the URL language (not the session locale) queries `Post` directly, as CmsManagement's
`PJ\CmsManagement\Services\SiteContent` does.

**Events**: `Cms\Content\Events\PostPublished(int $postId)` (status changed to published on update; not on create),
`AdminPostSaving(Post $post)` (before an admin save/quick update), `PostCrawlDataSubmitted`. Listens to Core
`TranslateContentRequest` and `TextToSpeechContentRequest`. Active workflows with `trigger_event = 'post.updated'` and
`target_entity_type = Post` run on every post update.

**Workflow nodes** (checked against the run user): `content.save_post_draft` (`post.create`), `content.publish_post`,
`content.assign_taxonomy`, `content.propose_post_seo`, `content.propose_post_description` (`post.update`),
`content.read_post` (`post.view`). Preset `post_categories` (classify labels = published post categories). Form option
source `content.posts` (Core forms). Widget target context `page` (route `reader`) when the Widget module is on.

**Translations**: module strings `content::text.*`, `content::nav.*`; the blog pages also use app keys (`nav.a.posts`,
`pagination.page`, `mgs.url.404`). Change wording in the admin translation screen (section 0).

**Do not edit**: anything under `cms/Content/` or `runtime-modules/Content/` (views, routes, lang, admin pages,
migrations). Do not edit `resources/views/components/*` for one site: override in the project.

## 7. Recipes

**1. Restyle the article page with SEO**
1. Create `projects/<Folder>/views/pages/article.blade.php`: `@extends(config('ispa-cms.folder') . 'layout.index')`,
   the SEO sections (section 6), then `@section('content')`.
2. Print `$view->name`, `$view->published_date->format('d/m/Y')` (Carbon), `$view->author?->name` (author may be null;
   loaded with `id`, `name`, `avatar`), cover `$view->image?->cover_xl` (section 3),
   then the body: `@if (is_array($view->content)) @include('components.contents-view', ['content' => $view->content]) @else {!! $view->content !!} @endif`.
3. Gate members-only posts with `@if (check_valid_access($view->config ?? []))` (section 6). Attachments:
   `$view->attachments` (Uploads: `name`, `url`).
   Share image: `@if ($view->image) @section('seo-image-facebook', $view->image->facebook) @endif` (1200x630). Set it
   only when there is an image: an empty section prints an empty `og:image`. Unset, the layout uses `seo-image`, else
   the site image `iSeo('image.url')`.
4. Links: `route('article.' . lang()->path, ['cate' => $view->category->slug ?? 'tin-tuc', 'slug' => $view->slug])`,
   category `route('category.' . lang()->path, ['slug' => $cat->slug])`.
5. `view:clear`, then `pnpm build` if new classes. Verify: open `/bai-viet/<cat>/<slug>`, check `<title>` and `og:` tags.

**2. Latest posts block on the home page**: in the home view
`<x-post-latest :limit="6" template :themeId="1" />` and create `projects/<Folder>/views/components/post-latest-1.blade.php`
looping `$list` (`$item->name`, `$item->slug`, `$item->category->slug`, `$item->image?->cover_sm`). One category:
`<x-posts-by-category :categoryId="7" :limit="4" template :themeId="1" />` → `components/posts-by-category-1.blade.php` (`$posts`, `$title`).

**3. A static page**: admin Posts > Pages > create (`type` page), slug `gioi-thieu`, publish. It answers at `/gioi-thieu`
(root, rendered by `pages/page/show.blade.php`, which the project must have) and at `/about/gioi-thieu` (reader).
Minimal `show.blade.php`: extend `layout.index`, `@component('components.page-content-view', ['content' => $view->content])@endcomponent`.

**4. A blog under the project's own URLs** (CmsManagement style): project routes `blog` / `blog/{slug}` →
project controller querying `Post::query()->where('type','post')->where('status', StatusEnum::PUBLISHED->value)->where('language_id', $langId)->where(fn ($q) => $q->whereNull('published_at')->orWhere('published_at','<=',now()))->whereHas('categories', fn ($q) => $q->where('categories.uid', $uid))->with('latestSlug')`;
detail adds `->whereHas('slugs', fn ($q) => $q->where('slug', $slug))->first()` and `abort(404)` on null. Keep the
module routes: they stay available.

**5. Hide members-only posts from guests in a list**: in the project controller or view, load the list with `config`
and filter after the (shared) cache, e.g.
`$posts = app(\Cms\Content\Interfaces\PostInterface::class)->getLatestPostByType('post', 12)->filter(fn ($p) => check_valid_access($p->config ?? []));`
(that method loads all columns). On the article page wrap the body and attachments in
`@if (check_valid_access($view->config ?? [])) ... @else <p>@lang('...sign in...')</p> @endif`.

**6. Post category** (Core): admin Posts > Post categories (`post/category`, needs `category.viewAny`, `category.create`).
Fields: name, slug (typed or proposed from the name; passed through `Str::slug()`), parent, status. API
`POST /api/v2/admin/category` (Core, `category.create`, 406 on validation failure):
`{"name": "Tin giáo xứ", "type": 0, "status": "status_published", "slugs": {"slug": "tin-giao-xu"}, "parent_id": [], "language_id": 0}`
(`name`*, `status`*, `slugs.slug`* required; `type` 0 = post category; the 10-char `uid` is generated). Answers 201 with
the category. Its public page is `/bai-viet/tin-giao-xu` (vi) / `/blog/tin-giao-xu` (en).

**7. Turn off the nightly purge** (project runs its own): `config(['content.purge_schedule' => false]);` in the project
provider `register()`/`boot()`; verify `php artisan schedule:list` no longer shows `content:purge-deleted-posts`.

## 8. Test and verify

- `vendor/bin/pest cms/Content/tests` (Feature: `BlogPageViewResolutionTest`, `BlogArticleDocumentRedirectTest`,
  `BlogLanguageSwitchTest`, `ContentRoutesMovedTest`, `ContentBladeComponentsTest`, `DeletedPostPurgeTest`, ...;
  Unit: `ContentApiSnapshotTest`, `ContentDependentsDeclareTest`, `StructuredContentBlocksTest`, `PostRepositoryTest`).
- `php artisan route:list --name=article`, `--name=category.`, `--name=news`, `--name=reader`.
- Manual: create a category (type post) and a published article in it with slug and SEO; open `/news`,
  `/bai-viet/<category-slug>`, `/bai-viet/<category-slug>/<post-slug>`; change the SEO title and reload (the post save
  invalidates the caches); a draft must not appear on the three pages.

## 9. Sample tasks for the one-prompt check

**(a) Install and configure on a clean site.**
"Install Content on project `Parish` (folder `projects/Parish`), let two editors publish news, create the category
'Tin giáo xứ' with a first article, and a 'Giới thiệu' page at `/gioi-thieu`."

Expected:
1. Confirm Core ≥ 2026.11.13 (`php artisan cms:module-status`).
2. Install from the hub Modules page, or source: copy to `cms/Content`, `composer dump-autoload`,
   `php artisan cms:module-status set Content on`, `cms:translation-generate`, `optimize:clear`, rebuild the admin.
3. `php artisan cms:sync-permissions` (adds `post.*`, `tag.*`, `content.*`).
4. Create a role "Biên tập" with `post.viewAny`, `post.view`, `post.create`, `post.update`, `post.delete`, `post.page`,
   `category.viewAny` (+ `category.create|update` to manage categories), `tag.viewAny`, `tag.create`, `upload.viewAny`;
   attach it to both editors and the Webmaster.
5. Check `projects/Parish/views/layout/index.blade.php` exists (module blog pages) and add
   `projects/Parish/views/pages/page/show.blade.php` rendering `components.page-content-view` (root pages).
6. Admin Posts > Post categories: create "Tin giáo xứ" (slug `tin-giao-xu`), published.
7. Admin Posts > Articles > create: name, language (default), category, text block, slug, SEO, status published.
   Open `/bai-viet/tin-giao-xu/<slug>` and `/bai-viet/tin-giao-xu`; `/news` shows it after its cache expires
   (`setting.cache.blog`, 3600 s) or `php artisan cache:clear`.
8. Admin Posts > Pages > create "Giới thiệu", slug `gioi-thieu`, published; open `/gioi-thieu`.

**(b) Realistic customization.**
"Make article pages look like our site: author, date, cover, body, Facebook share image, five related articles below,
and members-only posts hidden from guests."

Expected: recipe 1 plus related posts.
- `projects/Parish/views/pages/article.blade.php`: SEO sections (`seo-image-facebook` = `$view->image->facebook` when
  an image exists), `$view->author?->name`, `$view->published_date`, `$view->image?->cover_xl`,
  `components.contents-view` for the body, `check_valid_access($view->config ?? [])` around the body and attachments.
  The layout must `@include('components.seo')`.
- `@if ($view->category_id) <x-related-posts :categoryId="$view->category_id" :postId="$view->id" :limit="5" templateId="1" template /> @endif`
  (`categoryId` is an `int` attribute) and
  `projects/Parish/views/components/related-posts-post-1.blade.php` looping
  `$related->filter(fn ($p) => check_valid_access($p->config ?? []))` (members-only posts are not excluded otherwise).
- `view:clear`, `pnpm build`. No file under `cms/Content` or `resources/views` changes.

## 10. Known pitfalls

- After enabling Content, no `post.*` keys exist until `cms:sync-permissions` runs; editors get "no permission" (HTTP 400).
- `/about/{slug}` and the root `/{slug}` page route answer 404 for a draft or not-yet-due post; preview a draft in admin.
- The article route ignores `{cate}`: `/bai-viet/anything/<slug>` shows the post. Only `type = post` is served there.
- A category with published children has no `append_posts`; the module's default `category` view then lists nothing.
  Loop `$view->child` in a project view.
- Route names exist only for `vi` and `en` (`article.vi|en`, `category.vi|en`); a third language path breaks
  `route('article.' . lang()->path, ...)`.
- Module blog routes load before project routes: a project route whose URI the module pattern also matches
  (e.g. `/blog/glossary/a` vs `blog/{cate}/{slug}`) never runs unless it repeats the same method + URI + name.
- Slugs are unique per model and language, not per type: a page `gioi-thieu` makes a new article get `gioi-thieu-1`.
- Lists and details use the session language; posts in another language return 404 (after a language switch: home).
- `PostPublished` fires only when an existing post changes to published, not when a post is created already published.
- A post saved with `language_id` null (API call without it) never appears publicly.
- `/news` is cached for `setting.cache.blog` (3600 s by default) and is not cleared by a post save.
- Members-only posts are listed everywhere and the SEO head is public; only `check_valid_access()` in a project view hides the body.
- Omitting `category_id` on update removes all category links of the post.
- Dead routes: `GET /api/v2/admin/post/menu` and `PUT /api/v2/admin/post/{id}/update` have no controller method (500).
  `/api/v2/public/view/about-us|privacy-policy|terms-of-service` query a `posts.uid` column that does not exist.
- `PUT post/{uuid}/quick` refuses without `post.update` with HTTP 403 (form request), not the module's usual 400.
- `PUT post/{uuid}/restore` needs `post.restore`, which is not seeded: only the author (or local env) can restore.
- `GET /api/v3/post/all` without filters returns published posts of every type and language.
- The nightly purge permanently deletes posts trashed 30+ days ago, with their orphaned media.
