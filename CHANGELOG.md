# Changelog

Notable changes of each release. Versions follow the calendar: `YYYY.MM.NN` (year, month, release of that month).

## 2027.01.03

- **Ships Core module 2027.01.02.** Content and Widget are the ones of 2027.01.02. A site has to run iSPA CMS 2027.01.01
  before it can take this version; from there it can skip 2027.01.02.
- **One overdue approval no longer stops the scheduled workflows**: on MySQL, MariaDB and PostgreSQL an approval that passed its
  deadline could not be closed. The scheduler stopped there every minute, and no scheduled workflow started until a person
  decided that approval. Now the approval closes as expired, its workflow goes on as designed, and the others start on time.
  Older versions have this fault too. The update changes no table.
- **An update writes no error line about Horizon** into the log of a site that does not use it.

## 2027.01.02

- **Ships Core module 2027.01.01, Content 2027.01.01 and Widget 2027.01.01.** A site has to run iSPA CMS 2027.01.01 before it
  can take this version. An existing site gets Content and Widget from the module list, after this update.
- **Agents and workflows survive a lost worker**:
  - One worker owns each run. A run that lost its worker is found and goes on, or it waits for a person and says why.
  - A paid AI call with an unknown result is not sent again by itself.
  - An event starts its workflow once, also when the job was lost.
  - The largest possible cost of an AI call is reserved in the budget before the call is sent, so calls that run at the same
    time stay within the limit.
- **Posts are reviewed as intended**: an account that may only write drafts can no longer make a post public. It hands the post
  in for review and cannot change it while it waits. A workflow publishes only what the reviewer was asked about: when a
  person saved the post in between, it is not published and has to be reviewed again.
- **Workflows run on SQLite**: a workflow no longer stops at its first step. The update repairs the database of a site that
  has the fault and keeps its workflow runs.
- **A workflow does not carry out an old decision**: the general steps "change" and "delete" stop, and say so, when the record
  changed after the approval was asked for.
- **A workflow that a safety limit paused** keeps what was decided in the meantime. Turning it on again continues what waited.
- **An approved change never overwrites an edit**: when somebody changed the text after the proposal was made, the approval
  shows both versions and asks which one counts.
- **Safer updates**, from the update after this one (this version is still installed by the updater of 2027.01.01):
  - The site updates its database before new code can run. For an update that needs it, the site closes for a short time and
    shows visitors a page that says so.
  - An update that is cut off goes on or goes back by itself. When only a person can decide, a Webmaster gets the question in
    the admin.
  - Only one update runs at a time.
- **Files of a post**: a person who may only write drafts cannot take a file off a post that waits for approval or is public.
- **Permissions**: the admin shows a screen, list or button only to accounts that have the permission the server asks for.
  Accounts and roles are managed within one's own level, nobody changes the own role, and the last Webmaster stays.
- **Admin**: buttons take their colour from what they do. A person whose sign-in has ended gets the sign-in page.
- **iSPA Element 2026.12.28** in the admin and on public pages:
  - A list that searches on the server offers only what belongs to the text typed last.
  - Enter that only ends a word, as when Vietnamese is typed, no longer chooses, searches or saves.
  - A date that cannot be read is refused. Before, the earlier date was saved without a word.
  - A click on Cancel is no longer lost when a field shows its message at the same moment.
  - On public pages a question before something is deleted starts on Cancel.
- **Dates and times**: the date range of a banner keeps the time that was picked. It moved by seven hours at each save on a
  site in Vietnam. A banner that was saved before keeps its moved time until somebody sets the range again.
- **Searching posts**: the post search of a select finds a part of the name, also on MySQL, where it answered with an error.
- **Shop modules**, from the module list (Product, Inventory and Ecommerce 2027.01.01):
  - A paid order takes all of its goods or none, and never what another order holds.
  - An order counts as paid only with the exact amount and currency that was open. Money that does not match waits for a person.
  - A changed order gets a new Stripe page, and the old one is closed. A page that is paid already is never replaced.
  - Cancelling gives back what was taken, to the same storage, batch and unit.
- **Before you update**:
  - Make a backup of the files and the database.
  - A site with a module of its own that has a `composer.json` updates with `./ispa upgrade`, not with the button.
  - Look at the roles of your staff. An account can lose a screen or a button for which it never had the permission. The
    update gives no role a new permission.
  - Update iSPA CMS first, then Content and Widget, then Product, Inventory and Ecommerce in this order, then the other
    modules.
  - Do not go back to an older version by replacing files alone. An older version does not read the new records of what was
    already sent, paid or taken from stock, and could do it twice.

## 2027.01.01

- **Ships Core module 2026.12.29.** Content 2026.12.27 and Widget 2026.12.10 are unchanged. The database is not changed.
- **A security update. Please install it soon**: a staff account that was locked or made inactive could still sign in to the
  admin and read what its role allows. It is refused now, also with a sign-in that was still open.
- **Contact forms**: a message from a public form never writes the name and email address of its sender over the contact of
  another person. Until now this happened when two people gave the same telephone number, or none. Contacts that were mixed
  before stay as they are.
- **Locked staff accounts outside the admin**: the sign-in of a site's own back end, "sign in as" and staff pages outside the
  admin refuse an account that is locked, inactive or deleted. Workflows and agents no longer act with its rights, and it is
  not asked for approvals.
- **Contacts**: a public form does not undo what an employee set on a contact, and a contact that is blocked stays blocked.
- **Mailbox and comments**: reading and answering a message of the mailbox, and opening one comment, need the permission that
  the lists need. A role that answers messages needs the right to read the mailbox and the right to write mail.
- **Passkey sign-in**: a crafted answer can no longer keep the site busy for seconds (security notice GHSA-g5f9-xc77-6mhq).
- **PHP packages** with a security notice of December 2026 are updated.
- **Workflows work with modules from the hub**: on a site that had updated Content or another module from the module list, a
  workflow that starts when a post is saved never started, and steps that read or write such a record were refused.
- **Every site updates to this version first**, before any later version of 2027.
- **A new year no longer blocks an update**: modules released in 2026 keep working and keep updating in 2027.
- **See the way before you update**: `php artisan cms:upgrade-plan` shows which updates come next, in which order, and what
  stands in the way. It changes nothing.
- **Clearer update card**: it names the module that holds an update of iSPA CMS back, and what to do about it.
- **Interrupted updates**: an update that was cut off while it removed old files could not be completed with
  `php ispa upgrade --restore`. The command now finishes it.
- **Modules on the command line**: switching a module on checks what the module requires, as the admin does.
- **For module authors**: use `"api"` in `module.json` when a new version breaks other modules, and do not limit a
  requirement to a year. The module guide explains both.
- **Known, and repaired in the next version**: an account that only writes drafts can make a new post public from the form, and
  an approval does not hold the text that was read. On a new site with SQLite a workflow stops at its first step; use MySQL
  or MariaDB for a site with workflows.
- **Before you update**: update iSPA CMS before you install a module version of 2027. If the site has queue workers that run
  all the time, restart them once after the update: `php artisan queue:restart`.

## 2026.12.23

- **Ships Core module 2026.12.28, Content 2026.12.27 and Widget 2026.12.10.** Widget changes only comments in its source.
- **A security update for sites that use AI agents or workflows. Please install it soon**, and read "Before you update"
  below: an agent or a workflow that ran without a permission until now stops.
- **Emergency stop**: one command holds everything automatic on the site: `php artisan cms:emergency-stop on`. No agent
  runs, no workflow goes on and nothing waiting for approval is applied, also when it was approved a moment before. You can
  still look, reject and cancel. `off` starts nothing by itself: workflow runs that were held wait until you continue or
  cancel them (`cms:emergency-stop --continue=<id>`, `--cancel=<id>`). Nothing that was due during the stop is made up
  for: a schedule goes on with its next time, once no held run of its workflow is open. `AGENTIC_KILL_SWITCH=true` in
  `.env` does the same.
- **Agents ask for permission every time**:
  - An agent can do only what the person who started it may do. The tools that read or change posts now ask for the
    permission for posts, as the admin does.
  - An agent profile or a tool that was switched off stays off everywhere.
  - A blocked tool stays blocked when the rule names only that tool. When the rules cannot be read, no tool runs.
  - An approved change is checked again at the moment it is applied.
  - Every use of a tool is recorded, also a refused one.
- **Files**: the details of an uploaded file need the permission to view files.
- **New sites start safely**: a new installation runs in production mode without debug output. **The update does not change
  the `.env` of an existing site.** The dashboard warns a Webmaster when a public site still runs with `APP_ENV=local` or
  `APP_DEBUG=true`; `INSTALL.md`, section "Before the site is public", says what to change.
- **HTTPS**: a production site sends visitors to HTTPS again when its configuration is cached, also behind a proxy.
- **Approvals**: a reviewer can ask for a rewrite in every approval that has a rewrite step, and the workflow goes on after
  it. In a loop, each item gets its own rounds.
- **Pages**: blocks for products and media show nothing on a site without the shop modules. Before, they broke the page.
- **Libraries**: league/commonmark 2.12.0 and nesbot/carbon 3.17.0 close three published weaknesses that could keep a
  server busy.
- **Before you update**:
  - Open each scheduled agent and each workflow with an AI agent step. The person behind it needs the permission for what
    the agent reads or changes: `post.viewAny` and `post.update` for posts, `agentic.viewAny` for the health report.
    Without it the run stops and says so. A schedule that was created on the command line has nobody behind it; create it
    again in the admin.
  - Check that the agent profile is active and that its tools are switched on, also for changes that already wait for
    approval.
  - A change that already waits for approval and comes from a run with nobody behind it can no longer be applied. Reject it
    and let the agent propose it again after you have created its schedule again.
  - A site with `AGENTIC_KILL_SWITCH=true` in `.env` now holds all workflows, not only agents.

## 2026.12.22

- **Ships Core module 2026.12.27.** Content 2026.12.26 and Widget 2026.12.09 are unchanged.
- **Forms with a required number or list can be saved again**: in 2026.12.19, 2026.12.20 and 2026.12.21 the admin
  reported such a field as wrong although it was filled in, for example the category of a product. The form could not be
  saved. The admin now uses iSPA Element 2026.12.19.
- **Workflow editor**: the list of data models opens on every site. It answered a server error on sites without one of the
  optional modules, and it now also shows the models of modules installed from the hub.
- **Lost work is found again**: a module can hand its accepted work to a new recovery check. When a job or a worker is
  lost, the site finds the work and continues it. The check runs every minute with the scheduler and starts nothing when
  there is nothing to do. `php artisan cms:recover --dry-run` lists what waits.
- **Shop modules**: Product 2026.12.04, Inventory 2026.12.05 and Ecommerce 2026.12.05 on the hub keep stock and orders
  right when two people or two orders act at the same moment. Update iSPA CMS first, then Product and Inventory, then
  Ecommerce, and stop the queue workers during the update.

## 2026.12.21

- **Ships Core module 2026.12.26, Content 2026.12.26 and Widget 2026.12.09.**
- **The same thing no longer happens twice**: when a request, a queued job or a webhook arrives a second time, the work is
  not done a second time.
  - **Stripe payments**: a payment event that Stripe sends again no longer turns a refunded or shipped order back into a
    paid one. When the stock could not be deducted, the site asks Stripe to send the event again, so nothing is lost.
  - **Workflows that post to Facebook**: when Facebook gave no clear answer, the post may already be on the page, so the
    workflow stops and does not post again by itself. Look at the page, then press "Allow posting again" in the steps of
    the run if the post is not there.
  - **Scheduled AI tasks**: a task that the queue hands out twice runs once, so it is paid for once.
  - **Lost workflow runs**: a run whose place in the queue was lost is queued again by the site. Before, it stayed open
    and blocked every new run of its workflow. A run that is still working is no longer marked as failed.
  - **Webhooks that start a workflow**: a sender may name its event in the header `X-Workflow-Event-Id`. The same event
    sent again starts no second run. Senders without this header work as before.
  - **Contact forms**: the same form with the same content sent again within 10 minutes counts as one message and gets
    one answer.
- **Dark mode**: text, light boxes and dividers of the admin are readable in dark mode.
- **Vietnamese wording**: the Vietnamese texts of the admin, the settings and the public pages are plainer, and one action
  has one word everywhere. A text that you changed yourself under the same key gets the new wording.
- **Before you update**: this version adds three columns to the workflow tables. The update adds them by itself.

## 2026.12.20

- **Ships Core module 2026.12.25, Content 2026.12.25 and Widget 2026.12.08.**
- **AI agents can work with the site (MCP)**: an app such as Claude Code, Codex or Cursor connects to the site with a
  token. A Webmaster turns this on under Settings > Security > Sessions and tokens, picks a staff account and ticks what
  the agent may do. The agent never gets more than that account may do. It is off until someone turns it on.
- **Changes wait for an approval**: before an agent changes something visitors or customers see, it has to show the change
  and get a yes. The approval fits only the change that was shown and works once. An agent can write drafts of posts, but
  it cannot publish them.
- **Tokens under control**: each token shows its permissions by module and what the agent did in the last 24 hours and 7
  days. It can be paused at once without a password, or ended. Tools of a module appear after that module is updated too:
  Content comes with this release; Webmail, Product, Inventory and Ecommerce are updated from the hub.
- **Captcha**: every form open to visitors uses the captcha chosen in the admin, and a form says what is wrong when the
  captcha cannot load. It also works on sites that do not use the settings runtime.
- **Mail**: every mail is sent by the queue, so a slow mail server no longer holds up a page.
- **Restore**: whoever may delete a comment or a language may also restore it.
- **Widgets**: a widget whose version was withdrawn from the hub stays as it is and gets the next published version.
- **iSPA Element 2026.12.18** in the admin and on public pages: delete buttons look the same everywhere, tags no longer
  touch each other, fields and buttons of one row have one height, and ticked checkboxes show their tick. The module list
  fits a phone screen, and 75 more texts of the interface are in Vietnamese.

## 2026.12.19

- **Ships Core module 2026.12.24, Content 2026.12.22 and Widget 2026.12.08.**
- **Scheduled workflows stay on**: updating a workflow from the library no longer switches a scheduled one off when it was
  turned on by someone other than the person who set the schedule.
- **Workflow setup page**: it says whether the workflow is on, off, waiting to go live or on without being able to run.
  "Save and turn on" also repairs a workflow that is on but does not run, even when no answer changed.
- **Photos**: an uploaded JPEG, PNG or WebP no longer carries its GPS position or other private details. The picture is
  not compressed again and keeps its colours and rotation. Photos uploaded before this update stay as they are.
- **Videos**: when the settings of the site name no limit, a video upload may be 100 MB. It was 12 MB, less than a short
  clip from a phone. The limits of the web server and of PHP still apply.
- **Sign-in page of the admin**: the sign-in and password recovery pages show all their words on sites installed long ago;
  some showed English words in a Vietnamese page.
- **Dialogs**: Escape closes only the top dialog, and a full picture opens above an open dialog.
- **iSPA Element 2026.12.14** in the admin and on public pages: screen readers read the message of a form field on more
  controls, avatars show their disc in dark mode, and large text in an editable title is no longer cut off.
- **Security**: axios 1.23.0, predis 3.8.2 and pki-framework 1.7.0.

## 2026.12.18

- **Ships Core module 2026.12.23, Content 2026.12.22 and Widget 2026.12.08.**
- **Admin rebuild on a site that builds its own admin**: the rebuild uses the copy of Content and Widget that the site
  really runs. A core update never replaces the copies in `cms/`, so after the update to 2026.12.17 the rebuild compiled
  an old copy that still imported Ant Design. It failed and left some admin screens, such as posts and pages, broken. If
  that happened to your site, this update repairs the admin.
- **A failed admin build changes nothing**: the new admin replaces the old one only after the build succeeded, so the
  admin and its `config.js` stay as they were.
- Styles used only by a module installed from the hub are part of the rebuilt admin.

## 2026.12.17

- **Ships Core module 2026.12.22, Content 2026.12.22 and Widget 2026.12.08.**
- **Ant Design is gone from the admin.** The admin and its modules use iSPA Element only, so the admin is smaller to
  download. A module package that still imports `ant-design-vue` or `@ant-design/icons-vue` is refused when it is built
  and when it is installed. Before this update, update every module installed from the hub that is older than December
  2026; an old one stops the rebuild of the admin.
- **Modules from the hub**: messages and errors worded on the server show their text instead of a translation key such as
  `text.example.title`.
- **Errors from iSPA Hub**: the admin shows the reason again on sites behind Cloudflare. These answers now have status 424,
  because Cloudflare replaces 502 and 504 with a page of its own.
- **Workflows**: "Run now" says when a workflow needs information first, or is only started by another workflow, instead of
  leaving a failed run.
- **Credentials**: new types for a Google app, a YouTube channel, a TikTok app and a TikTok account.
- **Website templates**: the preview works again after a template was updated.
- **Phones**: form fields are at least 16px on touch screens, so an iPhone no longer zooms the page when a field is
  touched.
- **Vietnamese lunar calendar**: Core converts dates in both directions, and the leap month falls where the published
  calendar puts it.
- **PostgreSQL**: `DB_TIMEZONE` sets the time zone of the database session. Set it only on a new site, before it stores
  data.

## 2026.12.16

- **Ships Core module 2026.12.21, Content 2026.12.21 and Widget 2026.12.07.**
- **Module updates**: a module that is switched off can be updated, one by one or with "Update all". It stays switched
  off, and the message of the update says so.
- **Core updates**: while an update replaces files, or puts them back after a failure, visitors see a short "updating"
  page that reloads by itself instead of an error. When the Composer step fails, its last output lines are kept in the
  log with credentials masked, and `ispa upgrade` prints them. Both help from the update after this one, because the
  version already installed on a site is the one that runs the update.
- **Module packages**: `cms:module-package-build` refuses a version that is not `YYYY.MM.NN`, a first release that is
  not `01`, and a version that is not above the release before it in the changelog of the module.

## 2026.12.15

- **Ships Core module 2026.12.20, Content 2026.12.21 and Widget 2026.12.07.**
- **Post editor**: the SEO title, keywords and description typed for a new post, or for a post that had none, are saved.
  Opening a post no longer reports unsaved changes, the Comments button opens the comments page, the tag list is as wide
  as its field, and choosing a tag works again.
- **Users**: saving a user keeps the extra information that the form does not change; before, every save deleted all of
  it.
- **Search boxes**: the boxes that pick a user, role, brand, contact, investor or place use the typed words, offer the
  first rows again after a search is left, and keep the chosen name while another one is searched.
- **Approvals**: the list shows each proposal on two lines, its buttons have icons, and the wording is clearer. The
  "needs attention" panel of the dashboard is one row on a wide screen.
- **Workflow designer**: every action button has an icon, steps show their results in the language of the admin, and the
  settings form of the step "Send Telegram message" opens again.
- **Dark mode and phones**: the workflow list, editor, library and import pages and the approval pages are readable in
  dark mode, and workflow cards, pickers and the address picker fit a narrow screen.
- **Fixes**: saving content that is not confirmed keeps its status and does not start a translation; every menu row of
  the admin has its icon.
- **Security**: parse5 8.1.1.

## 2026.12.14

- **Ships Core module 2026.12.19, Content 2026.12.20 and Widget 2026.12.07.**
- **AI workflow steps**: a step can keep the inputs it sent for a set number of days, with secrets removed, and an
  administrator can render that step again from the command line. Writing to the prompt cache is counted at its own,
  higher price in the AI cost log.
- **Workflow credentials**: a credential type for Meta (Facebook) apps.
- **Approvals**: the approval screen shows article text formatted in the current and proposed blocks.
- **Faster pages**: a page reads its published widget layout once instead of once per slot.
- **Fixes**: cached public menus carry the subtree of their categories, and the cached list of latest posts by type
  keeps each post's category.
- **Security**: phpseclib 3.0.60 and league/commonmark 2.11.1.
- **Design system**: iSPA Element 2026.12.10: the line under the active tab matches the tab at every display scale.

## 2026.12.13

- **Ships Core module 2026.12.18, Content 2026.12.19 and Widget 2026.12.06.**
- **AI workflow steps**: an AI step can set how much reasoning effort the model spends, and the run log says why a
  step asked the model again after an invalid answer.
- **Workflow designer**: steps that start or wait for other workflows carry their own badge, the step that runs another
  workflow picks it by name, workflow cards say how each workflow starts, run steps are named and every run status has
  words, and step forms keep their saved settings.
- **Safe page fetching**: the fetcher used by workflows can read public pages while still refusing private addresses;
  it pins the exact host it connects to, decodes gzip and deflate answers under the size cap, treats a stream that
  never ends as unreadable, keeps the status of error answers and refuses percent-escaped hosts.
- **Core update**: a site deployed from CI builds the autoloader instead of reinstalling Composer packages, and an
  update removes admin components that are no longer shipped so an old file cannot replace a current one.
- **Media**: the upload dialog says which files were not added and why, with admin wording for file types that are
  turned away.
- **Fixes**: a Content page's root address redirects to its page address when the theme has no root page view;
  tracking reads its UTC date columns as UTC; workflow slugs keep the letter đ; editor toolbar popovers open on a click
  again; permission editor buttons no longer submit the form; the built admin loads its config file with the build.
- **Design system**: iSPA Element 2026.12.9: the news ticker moves at a steady speed, and rotators and carousels follow
  the reduced-motion setting while the page is open.

## 2026.12.12

- **Ships Core module 2026.12.17, Content 2026.12.18 and Widget 2026.12.06.**
- **Workflows with child workflows**: a workflow can start child workflows and wait for them. A child declares its
  outcomes and the parent branches on them; several children can run in a join group and the parent checks how they
  ended; cancelling or timing out a parent ends its waiting children. The editor shows the child outcomes as handles,
  and a workflow whose declared outcomes are not all connected is refused, also on package import and hub install.
- **Workflow cost caps**: daily and run-chain caps; AI calls and web search fees count against the run that made them,
  retries included. A step is retried only when running it again is harmless.
- **Post authors and translators**: an authors admin page, author and translator pickers on the post form, bulk assign,
  and a byline and author page that respect each person's consent.
- **Comments**: requests can carry a rating only, and the moderation list can show star ratings only.
- **Forms**: reviewed text, email and phone inputs carry a 255 character limit.
- **Admin**: content blocks and widget repeater rows are reordered with the sortable list.
- **iSPA Element 2026.12.7**: the admin and the site build move to iSPA Element 2026.12.7 (calendar, color input), with
  Vietnamese and English wording for the new component strings.
- **Fixes**: publishing takes only the draft an approval accepted; an approved description change keeps its approval;
  a workflow draft is created once per origin; tracking reads its UTC times as UTC, so the dispatch backoff holds and
  replay windows no longer close hours early on sites east of UTC.
- **Security**: Carbon 3.16, Symfony 7.4.27, Guzzle 7.19.1, Predis 3.8, openai-php 0.22, Vite 8.1.7 and the semver
  floor 7.8.6.

## 2026.12.11

- **Ships Core module 2026.12.15, Content 2026.12.07 and Widget 2026.12.05.**
- **Website templates**: in iPanel (Settings → Appearance → Website templates) a site owner picks a ready-made website
  from the hub, previews it, and uses it. A template brings its look, its widget designs and sample pages and menus in
  each language; the chosen pages are published and the others are kept as drafts. The owner can switch to another
  template or go back to the previous look, and pages, menus and the home page the owner edited are kept.
  Developers build a template from `site-templates/<Name>` with `cms:make-site-template`, `cms:site-template-dev`,
  `cms:site-template-export`, `cms:site-template-screenshot` and `cms:site-template-build`.
- **Page styles**: a page can use one of the styles its theme or template offers.
- **Reserved page addresses**: a page can no longer take an address a site route already uses.
- **Sitemap**: pages of the Default theme are listed at their root address.
- **Default contact form**: the contact form posts through its own rate-limited, captcha-protected route.
- **Forms with an option source**: a source can be searched by more columns and can add fixed extra choices.
- **Language of the site**: the captcha failure message and the web two-step sign-in follow the site language.
- **iSPA Element 2026.12.4**: the admin moves to iSPA Element 2026.12.4, with Vietnamese and English wording for the
  new component strings.

## 2026.12.10

- **Ships Core module 2026.12.14, Content 2026.12.06 and Widget 2026.12.04.**
- **Core update health check in a new process**: after a Core update the site is checked by a fresh process of the
  version just installed, so classes and configuration still loaded from the old version can no longer make a good
  update fail or a broken one pass.
- **Update all from the hub**: planning and starting "update all" share one read of the hub catalog and read each
  hub widget once, so a site no longer hits the hub's rate limit; when the hub is busy the admin says so and asks to
  try again, instead of saying the hub cannot be reached.
- **iSPA Element 2026.12.1**: the admin and the Blade components move to iSPA Element 2026.12.1, which adds
  breadcrumb, carousel, lightbox, image, banner, action bar, command palette, code input, copy button, table of
  contents, logo marquee, testimonial, rating summary, plan comparison and text effect components, with Vietnamese
  and English admin wording for their labels.

## 2026.12.09

- **Ships Core module 2026.12.13, Content 2026.12.06 and Widget 2026.12.04.**
- **Core update health check**: a site updating from an older Core no longer fails the check after the update because
  the page layout asks for the site look tokens before the new code registered them; the layout resolves them itself.
- **Failed Core update rollback**: when an update on a site updated in place is rolled back, the cached provider lists,
  configuration and routes the new code built are cleared and rebuilt with the restored code, so the site keeps
  answering instead of naming packages it no longer has.
- **Widget seed catalog**: new installs seed the shared widgets at their 2026.12.01 versions, which use the site palette
  colours.

## 2026.12.08

- **Ships Core module 2026.12.12, Content 2026.12.06 and Widget 2026.12.04.**
- **PHP packages refreshed**: the bundled PHP packages are updated to their latest compatible versions (Laravel
  13.46, Guzzle 7.18, the AWS SDK and others), which closes 14 security advisories.
- **Core update on sites with newer PHP packages**: a Core update from the admin on a site whose PHP packages are
  newer than the release's keeps them and installs only the packages the new version adds, instead of asking for a
  deploy.
- **Local admin rebuild after a Core update**: the admin build installs the Node packages again when the lockfile
  changed, so packages a new version adds are present before it builds.

## 2026.12.07

- **Ships Core module 2026.12.11, Content 2026.12.06 and Widget 2026.12.04.**
- **Admin on iSPA Element**: every admin page of Core and the bundled modules now uses iSPA Element 2026.12.0, the
  first stable release (tables, forms, selects, date and time pickers, trees, cascaders, uploads, dialogs). The admin
  bundle is smaller and follows one visual language in light and dark mode. Ant Design Vue stays in the admin only as
  a compatibility layer for module versions installed from the hub before this release; it will be removed in a later
  release once those modules are updated.
- **Site themes**: the iPanel gets a theme settings group for the main, second, highlight, background and text colors,
  fonts and corner radius. Sites get `site-primary` and `site-ink` palettes, shared widget designs use them, and
  widget bundles that need them require `style:site-tokens`. The site layout editor greys out the zones the active
  theme does not show, themes can declare extended zones, and a theme preset command fills a theme's zones as drafts.
- **Blade components**: public pages can use every iSPA Element component as a Blade tag (`<x-ispa::...>`) through
  `ispa-tech/element-blade` 2026.12.0, with the Alpine plugin and tokens at the same version.
- **Module packages**: module packages no longer record `@ispa-tech/element-vue` as a shared admin package; the Core
  version a module requires covers it.
- **Module template**: new modules start with admin pages built on iSPA Element.

## 2026.12.06

- **Ships Core module 2026.12.09, Content 2026.12.05 and Widget 2026.12.03.**
- **Core translations**: Core carries the admin labels of the weekly tuning report page of the game admin, so a site
  that runs it shows the page in Vietnamese and English after a Core update.
- **Core update package**: the list of files a Core update carries is refreshed for this release.

## 2026.12.05

- **Ships Core module 2026.12.08, Content 2026.12.05 and Widget 2026.12.03.**
- **Core update from the admin on CI-deployed sites**: when a new version needs PHP packages the site does not have yet,
  the update installs them with Composer itself, so no deploy is needed first. The install keeps the development
  packages a deploy put on the site and clears Laravel's package cache afterwards. An update that still needs a deploy
  is refused before the safety backup, with a message that says so.
- **Admin rebuild heals by itself**: on sites where the web server user cannot write the code, the update runner (the
  code owner) builds the admin, on deployed sites too. When the admin build after a module install fails, the site
  tries again by itself: first after 1 hour, then with doubling waits up to once a day, never while an install or
  another build runs. The "Rebuild admin" button still starts a build at once.
- **MCP server for Webmasters**: an admin screen turns the MCP server on or off for the site, chooses which modules
  tokens may reach, pauses it and shows its activity. Token routes accept uuids only.
- **Content**: category and news pages show post cards with a picture and a date, with pictures loaded together with
  the page; blog pages use the Default theme frame, aligned with the header.
- **Fixes**: the admin component list that the build rewrites no longer blocks the next Core update; Widget declares
  the Core versions it supports, so release installs can update it from the hub.

## 2026.12.04

- **Ships Core module 2026.12.07, Content 2026.12.04 and Widget 2026.12.02.**
- **Resource lists**: choose the columns to show (remembered in the browser), switch a list to a board or a calendar
  view, duplicate a record together with its related records, keep an unsaved form as a draft, and fill in a short
  form before a list action runs. A row shows two actions and keeps the rest in a labelled menu; the screens follow
  the dark theme.
- **Workflows on records**: run a workflow from a record or a list, see on the record that a run has not ended yet
  (one open run per workflow and record), pick a rule condition value by its label, copy people on approval steps, and
  find the record named in its approval. New checks before a record is saved or deleted refuse the change with a clear
  message. A workflow updated from the hub keeps running when its new version needs no setup, and is switched off with
  a warning when it does.
- **Content board**: a card moves only into the statuses the person may set; statuses the system sets itself are no
  longer offered.
- **Shared areas**: a block can be shown in one site language only.
- **For Webmasters**: a System logs page (Settings, Technical) shows a masked, bounded tail of the application log;
  AI Runtime shows spend by day for the last 7 or 30 days or the month; a read-only MCP server over the registered
  resources with its own tokens (off by default, `CMS_MCP_ENABLED`); `php artisan cms:openapi` writes an OpenAPI 3.1
  document of the API; the Modules page offers "Rebuild admin" when the admin build after a module install did not
  finish.
- **Security**: baseline security headers on every response (`X-Content-Type-Options`, `Referrer-Policy`,
  `Permissions-Policy`, `X-Frame-Options: SAMEORIGIN` and a report-only Content Security Policy), also for the admin on
  Apache, configurable with `SECURITY_HEADERS_*`. Content save and create check the confirm right first and no longer
  take the author, uuid or target from the request; no admin route moves content into a status the system sets. The
  AI Runtime admin is for Webmasters only. The sign-in page says when sign-in is paused. WebAuthn packages and
  `symfony/expression-language` updated.
- **Fixes**: an upgrade whose irreversible migrations already ran is no longer refused; the Default theme renders the
  four standard site areas around its header and footer; the demo banner says what the demo account may do; the
  publish dialog of a workflow names blocking problems before you confirm.

## 2026.12.03

- **Ships Core module 2026.12.04, Content 2026.12.03 and Widget 2026.12.01.**
- **New Settings home**: settings are grouped by task (your website, email, display and search, selling, support,
  AI and automation, account), with a search box, a "Frequently used" row and a "Set up your website" checklist that
  shows which basics (site name, logo, browser-tab icon, contact details, email sending, social links) are still empty.
  Settings pages of installed modules appear in their group, and rarely used technical pages are folded away.
- **Header search** now suggests admin pages and settings as you type, ignoring Vietnamese accents.
- **Settings pages**: the pages of a group are tabs at the top, forms are laid out as titled cards, and each page has a
  single Save button that stays in reach while scrolling.
- **Fixes**: settings pages no longer keep loading forever when a group has no settings yet or a setting has no title;
  sitemap source names and admin texts reach every site on deploy; a Core update removes a leftover static
  `public/robots.txt` so the generated one is served.
- **Security**: admin dependency `minimatch` updated to 11.0.10.

## 2026.12.02

- **Ships Core module 2026.12.03, Content 2026.12.02 and Widget 2026.12.01.**
- **Sitemap for every site**: Core now serves `/sitemap.xml` and `/robots.txt` on every site. Modules declare their own
  links (Content adds articles, pages and categories), and the files are stored and rebuilt in the background when
  content changes, so crawlers always get a quick, stable answer with dates taken from the content itself.
- **Sitemap settings page** (Settings → General → Sitemap): see each group of links with its count and last build,
  switch groups on or off, rebuild one now, add or exclude single links and add extra robots.txt lines. Groups whose
  content the site does not use are shown as not used instead of as errors.
- **Fixes**: sitemap and robots links always use the site address, never the address a request came in on; text
  written in the website language reads the site's default language.
- **Security updates**: Laravel framework 13.45 (numeric validation could exhaust resources) and cross-spawn 7.1 in
  the admin build tools (command injection on Windows).

## 2026.12.01

- **Ships Core module 2026.12.01, Content 2026.12.01 and Widget 2026.12.01.**
- **Core updates**: an update checks the backup folders before it starts and says why a safety backup failed. Language
  files regenerated on the site no longer count as changed core files, and the admin can restore the original files of
  the newest version. Core updates no longer replace the Content and Widget modules; those update from the hub on their
  own. Background tasks show the batch upgrade and Core update steps as translated text.
- **Permissions**: saving settings needs `setting.update` and admin uploads need `upload.create`. Content post search
  needs `post.viewAny`, and draft or scheduled posts answer 404 on their public addresses (`/{slug}` and
  `/about/{slug}`).
- **Locations admin**: creating a province works again and the province form saves every field with validation
  (coordinates, time zone, phone code, parent place). The admin API finds places by uuid only; the list is a tree that
  loads each level when opened, with a search that covers every level and shows the parent of each match.
- **Translations admin**: the website, app and admin tabs share one page and each lists only its own platform's keys;
  page size is capped at 100.
- **Dashboard**: a card for unread contact form messages.
- **Widgets**: ten new shared catalog widgets (testimonials, key numbers, partners, gallery, cards, checklist, image
  with list, value cards, call to action, story), each with Vietnamese and English labels.
- **Admin modules**: the admin discovers modules installed from the hub at runtime.
- **Rate limits**: calls from a website to the hub get a budget per website instead of per IP address.
- **Scheduler**: idle minute runs (workflows, module installs, tracking dispatch) are skipped when there is nothing to
  do.
- **Build**: `cms:build` installs the node packages when Vite is missing.

## 2026.11.11

- **Ships Core module 2026.11.16** (Content 2026.11.11 and Widget 2026.11.02 unchanged).
- **Local backups no longer pile up after deploys**: the built-in local backup folder was stored with the release path
  of the day (`releases/<n>/storage/backups/local`). Once that release was removed, backups went to a recreated folder
  that the next deploy deleted, and the retention cleanup marked old copies as removed while their files stayed in the
  shared storage. The folder is now stored as the real shared storage path, an update repoints existing sites, a
  folder whose parent is gone is refused instead of recreated, and the cleanup sends an alert when it cannot open a
  backup destination.
- **Core updates on CI-deployed sites**: a site that runs a module updated from the hub, which the core package's own
  module list does not name, is no longer refused with "update these modules first"; a deployed site keeps its own
  list.
- **Stripe webhook test mode**: the webhook picks the test signing secret when the test-mode switch is stored as a
  boolean.

## 2026.11.10

- **Ships Core module 2026.11.15, Content 2026.11.11 and Widget 2026.11.02.**
- **Core updates run the new version's steps**: after the files are replaced, the version being installed runs the
  steps that follow (migrations, permissions, caches, translations, admin language packs). Before, the version doing the
  update chose them, so a step added by the new version was skipped: a site updated from the admin could show raw text
  keys in its admin because the language packs of the new version were never written. An update started from an older
  version now also writes those packs.
- **Core updates over changed files**: when the only thing stopping an update is core files changed on the site (an
  urgent fix applied by hand, for example), the update card offers "Update and overwrite changed files". It lists the
  files, asks for a second confirmation, keeps them in the update's backup and replaces them with the new version's. The
  command shown under a refused update is now the one that works (`./ispa upgrade --overwrite-modified` when files were
  changed) and has a copy button.
- **Admin rate limit**: signed-in admin requests get their own budget of 300 a minute per account, so busy admin screens
  no longer answer "Too Many Attempts".
- **Workflows**: templates from the hub follow the site language (Vietnamese or English), and every bundled template
  ships in both.
- **Widgets**: the published site layout renders page and page-type placements; the standard site layout areas are
  registered once for every project, and widget slots carry the page they belong to.
- **Settings**: password and runtime credential settings stay out of `config/setting.php`; seeded payment, logistics,
  mail and push credentials are private; the Stripe webhook reads its secret from its settings row; a Discord address
  in Settings → Social.
- **Deploys**: `cms:deploy-preflight --build` checks only the build output, so a deploy can check it before running
  migrations.
- **Logging**: writing configuration logs the file, groups and key count, never the values.

## 2026.11.09

- **Ships Core module 2026.11.14, Content 2026.11.10 and Widget 2026.11.01.**
- **Translations**: the translation sync reads every admin translation file of a module again. In 2026.11.08 one file
  dropped the ones read before it, so a fresh install lacked most admin texts and an updated site did not get new
  admin texts (labels such as the new-device notice showed "New notification").
- **Core updates on a deployed site**: an update from the admin now brings the new admin source too, from this very
  update on, and rebuilds the admin only after the site passed its health check.
- **Workflows**: scheduled workflows run by default (the weekly report template needed a setting before);
  `WORKFLOW_SCHEDULER_ENABLED=false` turns every schedule of a site off.

## 2026.11.08

- **Ships Core module 2026.11.13, Content 2026.11.10 and Widget 2026.11.01.**
- **Update everything at once**: the Modules page and the widget and workflow libraries offer one "update all" run.
  Items run one at a time in the order their requirements need, with a progress panel; it can be stopped, never
  stays stuck, and skips versions that cannot be undone at their turn.
- **Workflows**: one click away in the sidebar, with the library, import and credentials as entries.
  - The setup screen asks who is told by name ("Name - username"), suggests the people who may see the record and
    previews the recipients; permissions stay under "advanced".
  - The permission picker names the module, what the permission is about and the action.
  - A site names who reviews workflow changes; the only publisher can put a waiting change live at once.
  - A switched-on workflow takes over the built-in contact mail; newsletter sign-ups start no contact workflow.
  - E-mail templates match a language by code or path and gain the site languages they lack.
  - Installed templates are laid out top to bottom; a weekly report template is included.
- **Notifications**: each notification shows what it says under its label; the new-device sign-in and step-up lock
  notices are named and say which device.
- **Core updates**:
  - The admin reloads itself after a Core update it watched finish.
  - The dashboard and the site report show the installed version after an admin update.
  - An update installed from the release zip imports the new translations and writes the admin language packs.
  - The Modules page reload also refreshes the update card.
- **Settings**:
  - The settings are the source of the environment-bound application settings; the theme folder is read-only in the
    admin and changes when the site is deployed.
  - Saving settings refreshes only the settings caches, and Redis cache stores flush only their own prefix, so a
    shared Redis database is never emptied.
- **Fixes**:
  - Images served as `application/octet-stream` are accepted when the bytes are an image.
  - The system sender name follows the site brand.
  - Widget seeding on PostgreSQL moves the id sequences past older rows.
  - Leftover unprefixed status rows are retired.
  - A workflow run without a resume step starts at its trigger.

## 2026.11.07

- **Ships Core module 2026.11.11.**
- **Core updates**: an update started from the admin no longer rolls back with a failed health check on servers where
  the web server and the code owner are different users; the health check now compiles views in a private temporary
  folder.
- **Core update card**: the card shows each state clearly: update available, in progress (with a progress bar), done,
  failed, refused and up to date.
- **Modules page**: the switch that allows module installs reads as its own setting.

## 2026.11.06

- **Ships Core module 2026.11.10.**
- **Core updates on sites deployed by CI**: a site whose code is deployed by a CI pipeline can now update Core from
  the admin. The update replaces only the Core build and keeps the site's own files (`VERSION`, the composer files
  and the list of runtime modules) as the deploy left them. Views compiled during the update's health check are
  cleared afterwards.
- **Module install rate limit**: starting a module install, upload or uninstall is allowed 10 times per 10 minutes.
  When the limit is reached, the Modules page says how long to wait before trying again.
- **Settings**: the Environment admin page is removed. A stored secret (password, API key) can now be cleared from
  its field on the settings screens.
- **Runtime modules**: a module installed online and also shipped with the site no longer logs an error on every
  request; the copy shipped with the site is used, as before.

## 2026.11.05

- **Ships Core module 2026.11.08 and Content module 2026.11.09.**
- **Module installs from the admin**: when the queue's `retry_after` is not longer than the install job's time limit,
  an install or upgrade runs through the every-minute scheduler instead of a queue worker, so it is not started twice
  or cut off. Install errors are worded plainly.
- **Core updates**: the core update button works on servers where the web server and the code owner are different
  users.
  - An update started from the admin takes its database backup through the site's scheduler, as the web server user,
    and the upgrade runner reuses it.
  - Backup folders are created as `0770` and backup files as `0660`, so the access lists (ACLs) INSTALL.md sets on
    `storage/` keep working for both users; other users still have no access.
  - `./ispa upgrade` stops before changing anything when it cannot write the backup folders, and says how to fix it.
  - On simple hosting with no cron, the update request starts the backup and the runner itself; the core update card
    gives a one-line ownership fix and a Check again button.
- **Version order**: older version numbers whose month is above 12 (for example `2026.16.2`) sort below every
  calendar version, so install and core upgrade decisions treat them as older.
- **Email templates**: a Settings screen lists the email templates by group and language, with their mail class,
  allowed layouts and a preview in a sandboxed frame. Stored templates are filled in safely, without being compiled
  as Blade, and only a Webmaster can mark a template as a system mail. Workflows can send a managed template.
- **Workflows**:
  - A visual designer with flow, utility, AI, fetch, messaging, human (approval, notify, ask and wait) and trigger
    nodes (manual, schedule, model event, app event, webhook), sub-workflows and error workflows.
  - A workflow project can run by hand or on a cron schedule. The workflows page has a run panel, schedule presets and
    a step log.
  - Published versions are sealed; drafts, publishing with a check of sensitive changes, version history, rollback,
    a pause-all switch and step-up for credentials.
  - Approvals: an inbox in the sidebar, assignees and review deadlines, reject reasons, rewrite rounds, undo for
    reversible changes, and auto-publish after a calibrated AI review.
  - Workflow packages and a template library from the hub, with a setup screen for installed templates and in-place
    updates of unchanged installs. A contact template announces new messages, including from returning senders.
  - An agent proposal can be approved and applied in one step.
  - Content adds workflow nodes to read, draft, publish and classify posts.
  - Fixes and hardening:
    - an instance runs once, and only while its project is active;
    - loops advance and delays pause the run;
    - steps call only allowlisted classes, commands, models and app events, and keep their runner type on MySQL;
    - outbound HTTP pins the checked address, credentials are bound to their allowed hosts, signed webhooks are
      refused when old or replayed;
    - approvals check the reviewer's permission and assignment;
    - run history needs the workflow permission;
    - reasoning prompts treat tool output and context as untrusted data;
    - one invalid node no longer hides the other nodes of its module.
- **Module packages**: packages built from source leave out developer documentation, reports, notes and seed SQL
  dumps.
- **Fixes**: the queued image crop job only raises the PHP memory limit, never lowers it; the dashboard works when an
  installed Ecommerce module lacks the draft order bucket.

## 2026.11.04

- **Core module 2026.11.03**: `./ispa upgrade` (and `php artisan cms:core-upgrade`) does nothing when the core is
  already on the newest version, and says so, instead of starting an upgrade to the same version.
- **Guide for coding agents**: `the module notes`, `the module notes`, `docs/agents/` and an `the module notes` for Core, Content and Widget
  describe the layout, the request flow, the rules and the test commands, for contributors who work with a coding
  agent. `CONTRIBUTING.md` points to them.
- **Download**: each release also carries `ispa-cms.zip`, so
  `https://github.com/iSPA-tech/ispa-cms/releases/latest/download/ispa-cms.zip` always gives the newest release.

## 2026.11.03

- **Security updates**: the npm dependencies of the site and the admin are updated past every open advisory: Vite 8.1.6,
  Axios 1.21, Vue 3.5.46, Vue I18n 11.4.23, Vitest 4.1.12 and Tiptap 3.35, plus minimum versions for transitive packages
  (undici, follow-redirects, form-data, shell-quote, brace-expansion, postcss, immutable, nanoid, glob, minimatch and
  others). The unused `cms/Core/package.json` is removed.
- **Core module 2026.11.02**: carries the Core changes below.
- **Branded mail**: a shared mail layout with an optional logo and a `[Brand] - ` subject prefix; the verify-email,
  new-device and admin notice mails are translated.
- **Admin sign-in**: Admin accounts can sign in to the admin with their password.
- **Modules**: an uninstall is refused when the module refuses to be switched off.
- **Starter packs**: the translation-sync step writes only the public translation files.
- **Fixes**: the queued new-device notice can be restored by the queue worker; the tracking buffer flush skips Redis
  while its counter gate is closed; shared breadcrumb links have a 44 px touch target on phones.

## 2026.11.02

- **Package name**: the Composer package is `ispa-tech/ispa-cms` (`composer create-project ispa-tech/ispa-cms my-site`),
  matching the repository at https://github.com/iSPA-tech/ispa-cms.
- **Prices**: the short units of large prices ("1,5 tỷ", "250 tr"; "1.5 b", "250 m") show their words instead of the
  translation key.

## 2026.11.01

The first public release of iSPA CMS.

- **Modules**: Core, Content and Widget: posts and pages, SEO, the AI assistant, automation, permissions, backup and
  page layout.
- **Admin (iPanel)**: the Vue 3 admin, built into `public/iPanel/`; its sources are in `admin/`.
- **Default theme**: a Tailwind site with header and footer menus from the menus edited in the admin, a home page that
  lists the newest posts, and the post, category and news pages of the Content module.
- **Install**: `composer create-project ispa-tech/ispa-cms`, or the release zip followed by `composer install`; then
  `php artisan cms:install` creates the tables, the first administrator and the admin settings. Tried on SQLite and
  MySQL.
- **No hub needed**: the site and the admin work on their own. Connect to iSPA Hub later, from Modules, to install more
  modules.
- **`./ispa` command**: `start` runs the development servers, `build` rebuilds the site and the admin, `upgrade`
  upgrades the core.
