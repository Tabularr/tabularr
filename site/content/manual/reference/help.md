---
title: Help
description: Help lists every guide and manual page that came with this version of Tabularr and finds one by its words.
order: 7
where:
  - Help in the menu under the power button at the top right
covers:
  - page:Help
  - src/Web/Help/HelpSearch.php
  - src/Web/Views/pages/help
  - src/Web/Views/partials/help
  - src/Web/Presenters/FeedbackLink.php
  - web/assets/js/app/help-body.js
  - web/assets/js/app/help-panel.js
  - web/assets/js/app/help-topics.js
help:
  - page:Help
---

Come here to read about a part of Tabularr before you use it, or to find the page that answers a question. *Help* in the menu under the power button at the top right opens it. Every page here can also be opened from the screen it explains.

## Open a page from where you are

The question mark at the top right, beside the power button, opens help for the page you are on in the help panel on the right, or the list of all pages if that page has none. A dialog's question mark opens the dialog's own page, and the dialog behind the panel keeps everything you typed. {page:Settings.Keyboard} sets the key for *Open Help*, F1 on a new install, which opens help for the dialog in front, otherwise the page, otherwise the list of all pages. When a confirmation question is open, the key opens that question's own help if it has a help button, and does nothing if it hasn't.

![The help panel beside Settings → Libraries](shot:help-panel "The help of Settings → Libraries in the panel, with All Help Pages, Open Full Page, and the pin at its top.")

*Open Full Page* in the panel shows the page on its own, in the same tab or window, at the part the panel was showing, and closes the panel. Your browser's *Back*, or the desktop app's, goes back to where you were. While a dialog is open behind the panel, *Open Full Page* opens the page in a new tab, or a new window in the desktop app, so the dialog stays open with what you typed. A link in the panel to another page of Tabularr does the same. A link to another help page opens in the panel, and *Back* at its top left goes to the previous page. *All Help Pages* lists every page, with a search. Drag the panel's left edge to make it wider or narrower, and it remembers the width. Double-clicking the edge restores the original width.

The panel closes when you click anywhere outside it. The pin button to the right of *Open Full Page* keeps it open while you work beside it, until you close it with the close button or Escape, and Tabularr remembers the pin for the next time the panel opens. Pressing the pin again lets a click outside close the panel again.

A step that differs by system, such as installing Tabularr, has a tab for each system. It opens on the system you are reading it on. Choosing another shows that system in every such step, on this page and the next.

Click a picture to enlarge it. Printing a page from your browser prints all of it, with every explanation open.

## Find a page

The menu on the left has every page, in the same order as the website, open at the group of the page you are reading. The line above a page's title links back to its group and to the *Help* page, and the bottom of a page links to the pages before and after it. A narrow window has no room for the menu, so *All Help Pages* and the search are at the top of the page instead.

The search box is in that menu, and at the top of the *Help* page. It finds pages with every word you type in their title, headings, or text, best matches first, and shows the line where the words appear. Your browser's Back button takes you from a page back to the results.

*Start Here* on the *Help* page lists the pages a new install needs first, in the order to read them. Below it, each group shows its first three pages, and *More* shows the rest. A page that belongs under another is indented below it. The link above a group's pages, such as All of Subtitles, opens a page that lists them with a short description of each.

![The Help page](shot:help "The Help page, with Start Here first and the first pages of each group under it.")

## Online

*Website* and *Release Notes* on the *Help* page open the project's site in your browser. *Send Feedback* opens a form there for a problem, an idea, or anything else, and so does *Send Feedback* in the menu under the power button at the top right of every page. They are the only help links that need the internet, because every other page comes with Tabularr.

Tabularr sends nothing when you follow *Send Feedback*. Its link carries the version, the system, and how Tabularr was installed, in a part of the address that browsers never send to a server, and the form shows them in a field you can clear. [Privacy](privacy.md#the-feedback-form) says what the form sends.

## Pitfalls

### The help pages are not built

A copy of Tabularr run from a source folder has no help pages until `php tools/build-help.php --out=help` builds them. Every package includes them, so an installed app never shows this.
