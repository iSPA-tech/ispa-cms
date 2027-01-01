# Changelog

## 2027.01.02 - 2027-01-01
- One overdue approval no longer stops the scheduled workflows of a site with MySQL, MariaDB or PostgreSQL. The approval closes as expired and its workflow goes on.
- A Core update asks Horizon to stop only on a site that has it.

## 2027.01.01 - 2027-01-01
- One worker owns each workflow run and agent step. A run that lost its worker is found and goes on, or waits for a person.
- An approved change never overwrites what a person edited after the proposal.
- A workflow on a site with SQLite no longer stops at its first step.
- The general workflow steps "change" and "delete" do not carry out a decision that is older than the record.
- A workflow that a safety limit paused keeps what was decided, and turning it on again continues what waited.
- The sender of a file cannot take it off a post that waits for approval or is public.
- The largest possible cost of an AI call is reserved in the budget before the call is sent.
- An update changes the database before new code can run, and a cut update goes on or goes back by itself.
- The admin shows a screen, list or button only with the permission that the server asks for.
- A generated staff password always has small and capital letters.
- Selects that search on the server offer only what belongs to the text typed last, and a date that cannot be read is refused. The admin uses iSPA Element 2026.12.28.
- The homepage settings show an empty field and not "NaN" when no page is stored.

## 2026.12.29 - 2027-01-01
- A staff account that was locked or made inactive does not sign in to the admin any more, and a sign-in that was still open is refused.
- Modules released in 2026 keep working and updating in 2027: a limit that is only the turn of a year counts for nothing, the API major of a module counts.
- `cms:upgrade-plan` shows which updates come next and what blocks them. The update card names the module that holds an update back.
- `php ispa upgrade --restore` finishes an update that was cut off in its last cleanup.
- Switching a module on from the command line checks what it requires.
- A workflow starts on and works with the records of a module that was installed or updated from the hub.
- A locked, inactive or deleted staff account is refused outside the admin too, and workflows and agents no longer act with its rights.
- Reading and answering a mailbox message needs the permission that the list needs.

## 2026.12.28 - 2026-12-28
- Emergency stop: `cms:emergency-stop on` holds agents, automatic and approved changes and workflow runs. Looking, rejecting, cancelling and undoing stay open. `off` starts nothing by itself; held runs wait until they are continued or cancelled one by one, and nothing that was due during the stop is made up for. `AGENTIC_KILL_SWITCH` does the same and now holds workflows too.
- An agent can do only what the person who started it may do, and each tool names the permission it needs. A profile, tool or rule that was switched off or blocks a tool counts everywhere, and an approved change is checked again when it is applied. When the rules or a stop request cannot be read, nothing runs.
- Every use of an agent tool is recorded, also a refused one.
- The details of an uploaded file need the permission to view files.
- A reviewer can ask for a rewrite in every approval that has a rewrite step, and the workflow goes on after it. In a loop, each item gets its own rounds.
- The dashboard warns a Webmaster when a public site runs on development settings.

## 2026.12.27 - 2026-12-28
- Required fields of the admin accept a number or a list again. Since iSPA CMS 2026.12.19 such a field was reported as wrong although it was filled in, so some forms, for example the product form, could not be saved. The admin uses iSPA Element 2026.12.19.
- The list of data models in the workflow editor opens on every site. It answered a server error on sites without the GeoPlaces module, and it now also shows the models of modules installed from the hub.
- Modules can hand their accepted work to a new recovery check: when a job or a worker is lost, the site finds the work and continues it. The check runs every minute and starts nothing when there is nothing to do. `cms:recover --dry-run` lists what waits.

## 2026.12.26 - 2026-12-27
- A workflow that posts to Facebook does not post again by itself when Facebook gave no clear answer, because the post may already be on the page. The steps of the run show this, and "Allow posting again" lets the workflow post once more after you have looked at the page.
- A scheduled AI task that the queue hands out twice runs once.
- A workflow run whose place in the queue was lost is queued again by the site, instead of blocking every new run of its workflow. A run that is still working is no longer marked as failed.
- A webhook that starts a workflow may name its event in the header `X-Workflow-Event-Id`; the same event sent again starts no second run. A call that started no run may be sent again as it is.
- Each webhook of a payment or service provider is handled by one worker only, and an event of a worker that stopped is taken over after ten minutes.
- Text, light boxes and dividers of the admin are readable in dark mode.
- The Vietnamese texts of the admin, the settings and the public pages are plainer, and one action has one word everywhere. The general confirm button says "Xác nhận".


## 2026.12.25 - 2026-12-27
- AI agents (MCP): an app such as Claude Code, Codex or Cursor can work with the site. A Webmaster turns it on under Settings > Security > Sessions and tokens, picks a staff account and ticks what the agent may do. The agent never gets more than that account may do. It is off until someone turns it on.
- Before an agent changes something that visitors or customers see, it must show the change and get an approval; the approval fits only the change that was shown.
- The token page counts and lists the permissions of each token, shows what the agent did, and can pause or end a token. It also gives a ready prompt for connecting an AI app.
- The captcha turned on in the admin also works on sites that do not use the settings runtime.
- Every mail is sent by the queue, so a slow mail server no longer holds up a page.
- Whoever may delete a language may also restore it.
- A widget whose version was withdrawn from the hub stays as it is and gets the next published version.
- The admin uses iSPA Element 2026.12.18. Delete buttons look the same everywhere: a red outline in lists, solid red only on the last confirmation. Tags no longer touch each other, and the module list fits a phone screen.
- New credential types for ten social networks and for the connection of two websites.
- The Vietnamese admin has words for 75 more texts of the interface, such as the table filters and the date picker.

## 2026.12.24 - 2026-12-26
- A scheduled workflow stays on after it is updated from the library, also when someone other than the person who set the schedule turned it on.
- The setup page of a workflow says whether it is on, off, waiting to go live or on without being able to run. Saving always makes the workflow able to run by itself again.
- An uploaded JPEG, PNG or WebP no longer carries its GPS position or other private details. Photos uploaded before stay as they are.
- A video upload may be 100 MB when the settings of the site name no limit; it was 12 MB.
- The sign-in and password recovery pages of the admin show all their words on sites installed long ago.

## 2026.12.23 - 2026-12-25
- Rebuilding the admin on the site uses the copy of Content and Widget that the site really runs. Before, an old copy that still imported Ant Design stopped the rebuild after a core update.
- A failed admin build leaves the admin and its `config.js` as they were.

## 2026.12.22 - 2026-12-25
- New workflow credential types for a Google app, a YouTube channel, a TikTok app and a TikTok account.
- When iSPA Hub refuses a request, the admin shows the reason again on sites behind Cloudflare.
- "Run now" says when a workflow needs information first, or is only started by another workflow, instead of leaving a failed run.
- The preview of a website template works again after the template was updated.
- Vietnamese lunar calendar in both directions, with the leap month where the published calendar puts it.
- A module package that imports Ant Design is refused when it is built and when it is installed, because the admin no longer includes it.

## 2026.12.21 - 2026-12-23
- A module that is switched off can be updated. It stays switched off, and the message of the update says so. "Update all" does the same.
- When the Composer step of a core update fails, its last output lines are kept in the log with credentials masked, and `ispa upgrade` prints them.
- While a core update replaces files, or puts them back after a failure, visitors see a short "updating" page that reloads by itself.
- Building a module package refuses a wrong version number: one that is not `YYYY.MM.NN`, a first release that is not `01`, or one that is not above the release before it.

## 2026.12.20 - 2026-12-23
- Saving a user keeps the extra information the form does not change. Before, every save deleted all of it.
- Search boxes that pick a user, role, brand, contact, investor or place now use the typed words. Before, they showed the same rows whatever was typed.
- The approval list shows each proposal on two lines, its buttons have icons, and the wording is clearer.
- The buttons of the workflow editor, library, import and setup pages have icons.
- The workflow list, editor, library, import and approval pages are readable in dark mode, and workflow cards are readable on a phone.
- Fixed: the settings form of the workflow step "Send Telegram message" opens again.
- Workflow steps show their results in the language of the admin.

## 2026.12.19 - 2026-12-22
- AI workflow steps can keep the inputs they sent for a set number of days, with secrets removed, so a step can be rendered again from the command line.
- New workflow credential type for Meta (Facebook) apps.
- AI cost: writing to the prompt cache is counted at its own, higher price.
- The approval screen shows article text formatted in the current and proposed blocks.
- Fixed: cached public menus carry the subtree of their categories.

## 2026.12.17 - 2026-12-18
- Workflows can start child workflows and wait for them: a child declares its outcomes, the parent branches on them, several children can run in a join group, and cancelling or timing out a parent also ends its waiting children. A workflow whose declared outcomes are not all connected is refused, also on package import and hub install.
- Workflow cost caps per day and per run chain; AI calls and web search fees are counted against the run that made them, retries included.
- A workflow step is retried only when running it again is harmless.
- Comment requests can carry a rating only.
- Admin wording for the iSPA Element 2026.12.5 and 2026.12.7 components (calendar, color input).
- Module packages leave out internal project notes.
- Security: Carbon 3.16, Symfony 7.4.27, Guzzle 7.19.1, Predis 3.8, openai-php 0.22 and Vite 8.1.7.

## 2026.12.15 - 2026-12-17
- Website templates: pick, preview, use and switch ready-made websites from the hub in iPanel (Settings → Appearance → Website templates), and go back to the previous look. Pages, menus and the home page you edited are kept.
- Forms with an option source can search more columns and add fixed extra choices.
- The captcha failure message and the web two-step sign-in follow the site language.
- Admin wording for the iSPA Element 2026.12.2 to 2026.12.4 components.

## 2026.12.11 - 2026-12-15
- Site themes: the iPanel has a theme group (colors, fonts, corner radius), the site palettes serve shared widget designs, and themes declare which widget zones they show.
- The admin runs on the new iSPA Element interface. Ant Design Vue stays only as a compatibility bridge, so module versions installed from the hub before this change still build.

## 2026.11.11 - 2026-11-26
- A Core update started from the admin no longer rolls back with a failed health check on servers where the web server and the code owner are different users: the health check compiles its views in a private temporary folder.
- The Core update card shows its state at a glance: update available, in progress with a progress bar, done, failed, refused or up to date.
- The switch that allows module installs reads as its own setting.

## 2026.11.10 - 2026-11-26
- Sites deployed by iSPA (release folders behind `current`) can update Core from the admin once their deploy writes a core manifest. The update changes only files of the public core package that this site's deploy also took from the core build; it never touches client modules, projects, installed modules, site translations, `vendor/` or the site's built assets, and removes a file only when the deploy's manifest lists it. `VERSION`, the composer files and `runtime_modules.json` stay the deploy's (the card shows the core version from `core-manifest.json`), so the admin keeps rebuilding. It runs inside the live release folder.
- Such an update stops before any change when the package's Core, Content or Widget is older than the site's, or when it needs PHP packages the site does not have (deploy instead).
- The upgrade runner line shown on the Core card goes through the `current` link on release-folder sites.

## 2026.11.09 - 2026-11-25
- Upgrading several modules one after another no longer stops at the third: starting an install, uploading a package and uninstalling a module each allow 10 requests in 10 minutes instead of 3.
- When that limit is reached, the dialog says so in plain words and tells how many minutes to wait, instead of "The install could not be started".

## 2026.11.08 - 2026-11-25
- Installing or upgrading a module no longer stops with "the queue gives up too early" on sites whose queue hands a job to another worker sooner than a long install takes (the usual Redis and database settings). Such sites now run installs through the every-minute schedule, as sites without a queue worker already do; the install only needs that schedule to be running.
- Clearer messages in the install dialog when the schedule is not running, when the site is not ready to install, and when data updates are still waiting.

## 2026.11.07 - 2026-11-25
- Stored email templates are filled by placeholder only and never run as code; a template can only use a mail layout from the allowed list.
- Managed email templates and the Email templates screen in Settings; workflows can send a managed template.
- A version number from before CalVer (a "month" above 12, such as 2026.16.2) now counts as older than every CalVer release: such a site is told to deploy or upgrade Core first instead of installing a module that needs a newer Core, and it is offered the CalVer Core upgrade.
- One invalid workflow node no longer drops the other nodes of its module.
