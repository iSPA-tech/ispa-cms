# Changelog

## 2027.01.01 - 2027-01-01
- The area editor asks for each list only with its permission.

## 2026.12.10 - 2026-12-28
- Comments in the source were shortened. Nothing works differently.

## 2026.12.09 - 2026-12-27
- Text, light boxes and dividers of the layout editor and the widget screens are readable in dark mode.
- The Vietnamese texts are plainer and use the same words as the rest of the admin.


## 2026.12.08 - 2026-12-25
- Nothing changes in how you use widgets. This version adds a check that the preview of a website template still shows its pages after the template was updated.

## 2026.12.07 - 2026-12-22
- A page reads its published layout once instead of once per slot, so pages with many widgets load faster.

## 2026.12.06 - 2026-12-17
- Changing a widget layout or placement now refreshes the website template preview and usage counts straight away.

## 2026.12.05 - 2026-12-17
- Website templates can place their widgets on the site layout and show them in the template preview.
- This version needs Core 2026.12.15 or later.

## 2026.12.04 - 2026-12-14
- The admin pages now use the new iSPA Element interface. Nothing changes in how you use them. This version needs iSPA CMS 2026.12.10 or later.
- The theme check can count how many widgets are currently placed in each slot.
- The site layout editor greys out the zones that the site's theme does not show.
- Each site theme can offer its own extra zones. In a zone the theme does not show, widgets already placed there can be kept or removed, but no new widget can be added or moved in.
- New command `cms:theme-preset` adds the active theme's preset widgets to the draft of the site layout. It never publishes, so you review the draft before publishing it.
- `cms:theme-preset` now works on a live site and refuses to run while the site is in maintenance mode; before, it always failed with "The Widget module is currently transitioning".

## 2026.12.03 - 2026-12-08
- Sites installed from the iSPA CMS download can update Site Layout from the Modules page again. Earlier hub versions were refused there ("declares no Core version range") and the site kept the copy that came with its download.
- Brings the shared-area block per site language of 2026.12.02 to those sites.
- Needs Core 2026.12.07 or newer (iSPA CMS 2026.12.04): update the Core first.

## 2026.12.02 - 2026-12-08
- A block in a shared area (header, footer, sidebars) can be shown in one site language only, for example a Vietnamese call-to-action on Vietnamese pages and an English one on English pages. Blocks without a language choice keep showing in every language, so nothing changes until you set one.
- The language choice ("Hiện ở ngôn ngữ") appears in the area editor from iSPA CMS 2026.12.04 on, and only on sites with more than one language.

## 2026.12.01 - 2026-12-06
- Maintenance release that keeps the hub copy in step with iSPA CMS 2026.12; nothing changes for site operators.

## 2026.11.02 - 2026-11-29
- First release on the iSPA Hub: sites that do not have Site Layout yet can install it from the Modules page, and every site can update it there without waiting for a new iSPA CMS version.
- Widgets placed on one page or on every page of a page type show on the published site. Needs Content 2026.11.00 or later.
- Widget and design names follow the admin language.
- Shared areas (header, footer, sidebars): edit with a preview first, see the list of draft changes and a readable history before publishing.
