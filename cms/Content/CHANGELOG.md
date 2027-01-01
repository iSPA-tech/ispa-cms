# Changelog

## 2027.01.01 - 2027-01-01
- An account that may only write drafts can no longer make a post public. It hands the post in for review and cannot change it while it waits.
- A workflow publishes only what the reviewer was asked about. A post that a person saved in between has to be reviewed again.
- An approved change to a post, its images or its SEO text never overwrites a later edit.
- The buttons to answer and delete a mailbox message show only with the permission for it.
- Lists and buttons follow the permissions of the account. Overwriting a translation needs the right to change that translation.
- The post search of a select finds a part of the name, also on MySQL, where it answered with an error, and shows the name of a post that is already chosen.

## 2026.12.27 - 2026-12-28
- The agent tools that summarize a post, suggest links or propose a change ask for the permission for posts of the person who started the agent.

## 2026.12.26 - 2026-12-27
- Text, light boxes and dividers of the admin screens are readable in dark mode.
- The Vietnamese texts are plainer and use the same words as the rest of the admin.


## 2026.12.25 - 2026-12-27
- AI agents (MCP): with permission, an agent can read posts and categories and write or edit drafts. It can never publish.
- Lists of public articles for other modules load faster.
- Tags in the lists no longer touch each other.
- This version needs iSPA CMS 2026.12.20 or later.

## 2026.12.24 - 2026-12-26
- Fixed: whoever may delete a post or page can now restore it from the list. Before, only its author could; everyone else was refused, the Webmaster included. No permission needs to be changed.

## 2026.12.23 - 2026-12-26
- Fixed: the news page (`/news`) follows a post at once when it is published, edited or deleted in the admin. It could keep the old list for up to an hour, with links to posts that no longer exist.
- Fixed: the "most viewed" block follows the same changes at once. It could be up to two hours behind.
- Fixed: after the address of a post changes, lists of posts link to the new address at once.

## 2026.12.22 - 2026-12-25
- Nothing changes in how you use the module. This version corrects one of its own checks, the search of post authors by a Vietnamese name.

## 2026.12.21 - 2026-12-23
- The post editor saves the SEO title, keywords and description typed for a new post, or for a post that had none. This needs iSPA CMS 2026.12.15.
- Opening a post to edit it no longer says that there are unsaved changes, and opening the SEO box no longer counts as a change.
- The Comments button of a post opens the comments page instead of the new post page.

## 2026.12.20 - 2026-12-22
- Fixed: the cached list of latest posts by type keeps each post's category.

## 2026.12.19 - 2026-12-20
- A page whose address has no root page view in the theme redirects to its page address; covered by a new test.

## 2026.12.18 - 2026-12-18
- Post authors and translators: an authors admin page, author and translator pickers on the post form, bulk assign, and a byline and author page that respect each person's consent.
- The comment moderation list can show star ratings only.
- Fixed: publishing now takes only the draft an approval accepted, and an approved description change keeps its approval.
- Fixed: a workflow draft is created once per origin.
- Fixed: author picker rows are readable in the dark theme and in narrow sidebars.
- Needs iSPA CMS Core 2026.12.17 or newer (comment ratings).

## 2026.12.08 - 2026-12-17
- Fixed: using a website template that has pictures failed on MySQL sites while its sample pages and posts were added.

## 2026.12.07 - 2026-12-17
- Website templates can create pages and posts, publish them or keep them as drafts, and remove them again when a template cannot be used.
- Page styles: a page can use one of the styles its theme or template offers.
- A page can no longer take an address a site route already uses, and the sitemap lists Default pages at their root address.
- This version needs Core 2026.12.15 or later.

## 2026.12.06 - 2026-12-14
- The admin pages now use the new iSPA Element interface. Nothing changes in how you use them. This version needs iSPA CMS 2026.12.10 or later.

## 2026.12.05 - 2026-12-10
- Category and news pages show post cards with a picture and a date; the pictures load together with the page.
- Blog pages use the Default theme frame, aligned with the header.

## 2026.12.04 - 2026-12-07
- The content list has a board with one column per status. A card can be moved only into the statuses a person sets; the translation statuses are set by the translation itself.
- No admin route lets a person move a content record into a translation status.
- Marking a content as confirmed needs the confirm permission on the save and create routes too.
- The save and create routes no longer take the author, the identifier or the attached record of a content from the request.
- Filtering the content list by the kind of record a content belongs to works again; it answered a server error.
- A content attached to a record of a module that is no longer installed is shown as a content without a record, instead of breaking the list.
- Needs Core 2026.12.07 or newer.

## 2026.12.03 - 2026-12-06
- Articles, pages and categories are listed in the site's sitemap.xml, with the date each one last changed.
- The names of these sitemap groups appear in the Sitemap settings page in the site language.
- Post search in the admin needs permission to view posts; draft and scheduled posts are no longer reachable by their public link before they are published.

## 2026.11.12 - 2026-11-29
- Switching language on a post or category that exists only in the other language now opens the home page of the chosen language instead of "page not found".
- The news list shows only the posts of the visitor's language. Before, the list of whichever language was opened first was shown in every language, and its links answered "page not found".

## 2026.11.11 - 2026-11-28
- Site Layout (Widget module) can place widgets on one page or on every page of a page type: Content now tells it which page the visitor is reading.
- The "Weekly report" workflow template has its English text.

## 2026.11.10 - 2026-11-28
- New workflow template "Weekly report": on the site's schedule it counts the contact messages and the posts published in the last 7 days and sends the count to the admins chosen at setup. Nothing new means no message.
- Needs Core 2026.11.13 or later.

## 2026.11.09 - 2026-11-25
- Workflows can work with posts: read a post, save a draft, publish it after approval, file it under categories and tags, and suggest an SEO title and description for review.
- Post categories can be the labels a workflow uses to sort incoming text.
- Needs Core 2026.11.06 or later.

## 2026.11.8 - 2026-11-22
- Public API: `Post::slugCategoryFor()` is part of the Content API snapshot. It was added on 2026-11-21 (a post slug's category is the post type); the snapshot and version now record it.

## 2026.11.7 - 2026-11-21
- Tags need permissions: listing and searching need `tag.viewAny`, and create, save and delete need `tag.create`, `tag.update` and `tag.delete`; before, any admin user could change tags. On update, every role gets the tag rights matching the post rights it already had, so editors keep managing tags.
- The tags screen works again: a tag is created from its name alone (it was checked against the unit-of-measure form and always refused), and opening, saving and deleting a tag address it by uuid. The tag logo picker is gone: tags never stored images, so opening or saving a tag failed.
- The content admin works on a site without the GeoPlaces module (it failed with a server error there, which every public install hit). Content no longer handles place content specially: confirming a Vietnamese text no longer queues translations of its place's other languages, and saving no longer clears the place scan cache, which also failed for a content without a target.
- "Crawl post" reads any article page: its title, summary, cover image, headings, paragraphs and images. A module can add a better reader for particular sites. Needs Core 2026.16.0 or later.
- "Crawl post" shows Save only on sites where a module or project saves crawled articles. Elsewhere the page previews the article without Save, and the save address refuses instead of answering a success that stored nothing.

## 2026.11.6 - 2026-11-21
- The Content tables (posts, contents, bookmarks) are now created by the Content module itself. A new site that does not use Content no longer gets them; sites that already have them see no change.
- The post indexes for the public lists and the admin dashboard are now part of the Content module.
- Content code that lived outside the module moved in: the admin tag routes, the public `ajax/content-view` page part, the post count jobs and the `<x-best-view-of-post>` component (same addresses, names and tag).

## 2026.11.5 - 2026-11-17
- New for modules: `Post::publicAt()` gives the posts the public can see at a given moment, and `PostInterface::searchAgentEligible()` searches the posts approved for the content answer pilot. The search is never cached.
- Content can answer one question from approved posts with checked quotes (`content.answer_posts`). It is off until a site turns it on and approves posts.

## 2026.11.4 - 2026-11-17
- Two Content events are now part of the public API: `PostPublished` (a post was published) and `PostCrawlDataSubmitted` (an admin submitted a crawled article to be saved as a post). Modules may listen to them instead of Content calling them.

## 2026.11.3 - 2026-11-15
- The admin screens no longer read or send a hub domain token: translate and text to speech use the site's own server-held connection.
- Translating a content item no longer fails with "Token is required".

## 2026.11.2 - 2026-11-15
- Text to speech no longer needs the hub secret in the server settings file: it runs whenever the site is connected to the platform hub.

## 2026.11.1 - 2026-11-13
- Content can now be installed and upgraded online from the platform hub.
- Content declares which Core versions it works with (2026.11.0 up to, not including, 2027.0.0).
- The public Content API is marked, and modules that depend on Content now state the Content versions they need.
- The post list in the admin loads correctly after an online rebuild.
- The web pages and API routes of Content now live inside the Content module.
