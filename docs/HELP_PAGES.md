---
covers:
  - tools/build-help.php
  - tools/build-help-core.php
  - site/src/Markdown
  - src/Web/Help
  - src/Web/Controllers/HelpController.php
  - src/Web/Routing/HelpRoutes.php
  - src/Web/Presenters/HelpPageMarkup.php
  - src/Web/Views/pages/help
  - src/Web/Views/partials/help
  - src/Web/Presenters/HelpButton.php
  - src/Web/Presenters/ModalChrome.php
  - src/Web/Services/WebRuntimeBootstrapper.php
  - tools/help-coverage.php
  - web/assets/css/app/help-page.css
  - web/assets/css/app/help-panel.css
  - web/assets/js/app/help-body.js
  - web/assets/js/app/help-panel.js
  - web/assets/js/app/help-topics.js
  - web/assets/js/app/task-picker-fields.js
  - src/Web/Views/partials/task-monitor-side-run.php
  - src/Web/Views/partials/settings/task-presets/preset-list.php
---

# Help pages

The app ships the website's guide and manual pages and shows them as its own help. Each
package builds them into `help/` at the program folder's root, and the running app reads that
folder and renders no Markdown. A page is written once, under `site/content/`, and the
website and the app render the same file.

## The build

`php tools/build-help.php --out=DIR` renders every page under `site/content/guides/` and
`site/content/manual/` into `DIR`. The API section stays on the website, because the site
generates its operation pages from the spec.

| Path | Holds |
|---|---|
| `index.json` | Each section, group, and page in menu order, with the group's description, icon, and own page as `overview`, and the page's path, title, description, `where`, `start`, reading time, headings, fold labels, `help` topics, and `parent` |
| `pages/<section>/<group>/<page>.html` | The page's body as an HTML fragment |
| `pages/<section>/<group>.html` | The group's own page, which lists its pages with their facts |
| `search.json` | Each page's text on one line, by its path, for the search |
| `shots/dark/`, `shots/light/` | The shots the pages show, copied from `site/public/shots/` |

A page with a problem stops the build and writes nothing, and the build exits 1. `SitePagesTest`
refuses the same problems on master first, so a failed build means a page format change the
test did not see.

The build runs the website's renderer, `Site\Markdown`, through four ports, so the same code
renders both copies. `MarkdownPorts::site()` holds the website's answers, and
`tools/build-help-core.php` holds the app's.

| Port | Website | App |
|---|---|---|
| `PageLinks` | The page's site URL | `/help/` and the site path for a shipped page, and the website for any other |
| `AppReferences` | The name, the icon, and whether an asterisk name is a button or a menu item, from `site/data/app-names.json` | The same, with the name linked by `AppLink` to its page or setting row |
| `ShotFrames` | `/shots/dark/` with `site.js` swapping the theme | Both themes' files from `/help/shots/`, and the stylesheet shows one |
| `BlockMarkup` | The site's callout, code block, code span, table, sections, steps, tabs, folds, page lists, warning icons, and names | `HelpPageMarkup`, the app's callout, `code-token`, `data-table`, `option-name`, reference disclosure, and help classes |

The renderer decides which mention of a page or a task shows its icon, the first in each `##`
section, and passes the glyph to `BlockMarkup::reference()`. It passes each asterisk name's
kind to `BlockMarkup::uiName()`, with the glyph of a button the app draws as an icon alone, so
both copies draw a name the same way, as site/README.md "Writing a page" lists. In the app a
page's or a task's icon is `help-name-icon`, inside the link when the name has one. Every name
has a medium weight: a button is `help-name help-name--outlined`, an icon button's icon inside it
`help-name-button-icon`,
a menu item the shared `option-name`, and any other name `help-name`. A titled `console`
block and a table's marked header cells take `help-mark-icon`, and the lock
`help-mark-icon--gold`. The app's own Font Awesome draws them. A section's head takes the website's
teal bar and hairline, and a placeholder written as `[[value]]` takes `help-code-placeholder`,
as STYLE_GUIDELINES "Help page" describes. `SiteBlocks::keepsFirstColumn()` decides in both copies whether a table's first
column of short labels stays on one line.

`BlockMarkup` takes each `##` section with its heading's anchor and text, and a step with its
number as well, so the app draws a section as an element of its own and a step with its number in a
tile. The website draws a section as its heading and its blocks, with no element of its own. An
`<!-- earlier name: … -->` under a heading becomes an empty element inside it that carries the earlier
name's anchor, so the panel and the full page open an old address at the heading too. A shot
carries the size of its file, so the text keeps its place while it loads, and a shot with no file
draws nothing in the app. `help-body.js` opens a shot at its full size, and loads a page's shots
once the page has loaded, because an unloaded one prints as an empty frame.

A tab set draws as a row of chips over its panels, and `help-body.js` shows the panel of the chip a
reader picks, in every tab set with the same labels on the page. The choice is kept in the browser,
as the website keeps it, and a set with no choice opens on the reader's own system. The arrow keys,
Home, and End move among the chips. A page list draws as a list of links with each page's
description and facts, and a task's icon and labels as small badges, under a heading for each kind
of entry where it holds more than one. The heading is one level below what it stands under, the page's title or a `##` heading.

A table too wide for its column breaks its first column and its short code between their words,
after a dot or an underscore of a name included, where `CodeSpan` writes a `<wbr>` in a table cell.
A code block, or a table still too wide, scrolls in its own box. `help-body.js` and the
website's `site.js` give such a box a tab stop, because Safari gives it none.

A fold draws as a prose reference disclosure with `help-fold`, a native `<details>` that opens without
script and prints open. site/README.md "Explain for a newcomer" says what belongs in one, and
that section binds every page the app's help shows.

A task page's blocks, such as `<!-- task:options KEY -->`, expand from `site/data/tasks.json`
before the renderer parses the page, so the app's copy holds the same generated tables and
links each setting they name to its row. site/README.md "Writing a task page" lists the blocks.

A task reference links to the task's manual page under `/help/`, through `HelpLinks`, as a link
between pages does. It stays text inside another link and on the task's own page. A link to a
page the app does not ship renders as its text while `HelpPages::WEBSITE` is empty.

The build needs `league/commonmark` and `symfony/yaml`, which are development packages of the
app and runtime packages of the site. A package's stage holds only the `--no-dev` vendor, so
each package build installs the site's packages from `site/composer.lock` into a scratch copy
of `site/` outside the stage, and runs the build with both autoloaders. The staged autoloader
gives the `App\` classes the build links with.

| Package | Where the build runs |
|---|---|
| `.deb` and `.rpm` | `stage-payload.sh`, after the staged vendor install, from a copy under `/tmp` |
| Windows installer | `build-installer.ps1`, after the staged vendor install, from a copy under the work root |
| Docker image | The Dockerfile's `help` stage, from the vendor stage, and the image copies `help/` alone |

No file of `site/` and no site `vendor/` reaches a package. `DebianPayloadTest`,
`InstallerPayloadTest`, `DockerPayloadTest`, and `ExportIgnorePayloadTest` hold each builder to
that, and `HelpBuildTest` builds every page.

A checkout builds the folder with `php tools/build-help.php --out=help`, and git ignores it.

## Reading the pages

`App\Web\Help\HelpPages` reads `index.json` on first use and keeps it for the life of the
process. It reads the index again when the file's modification time changes, so a page rebuilt
in a checkout shows on reload. The text a search reads is kept in no process, because it is larger
than the index. A fragment is read when its page opens, and only a path the
index lists names a file. A missing folder is a not-found failure, and an index of another
format is an invalid JSON failure.

| Address | Answers |
|---|---|
| `/help/<section>/<group>/<page>` | The page in the app's layout, with its contents column |
| `/help/<section>/<group>` | The group's own page, the same way |
| `/help/shots/<theme>/<name>.jpg` | A shot the build copied |
| `/help`, `/help?q=` | The Help page: a search box, the Start Here pages, every page by section and group, and the website's links, or the pages the search found |
| `/help/pages?q=` | What the Help page shows under its search box, which the box swaps in |
| `/ui/help/<section>/<group>/<page>`, `/ui/help/<section>/<group>` | The page or the group's page as the help panel shows it: its header and its body |
| `/ui/help/topic/<topic>` | The page that claims a topic, opened at the anchor its header gives, or 404 |
| `/ui/help`, `/ui/help?q=` | Every page with a search box, which the panel shows when nothing in view has a topic, or the pages the search found |

Every help address takes the help's own menu in the sidebar, `partials/help/menu.php`, which
`HelpController` renders and hands the layout as `helpMenuHtml`. It lists the sections and groups in
the website's order, with only the group of the page on screen open, and a page with a `parent`
while its parent or a page beside it is on screen. Its search box sends its words to `/help`, and
the Help page has its box in its text instead. In a window under 960 px the menu leaves, because it
has no icons to make a rail of, and `partials/help/finder.php` takes its place: All Help Pages and the
search, which stay at the top as the text scrolls. The Help page's own search box stays there the
same way. An address no page has shows the menu and a link to the Help page.

A page's head holds a breadcrumb, the Help page, its section, and the pages above it, and a line of
the places it covers and its reading time. Its foot leads to the pages before and after it in its
section, as the website's does. The first tab stop of a help page skips the top bar and the menu.

The Help page lists the pages whose header sets `start`, in that order, under Start Here. Each group
then shows its icon, its description, and its pages, and a group of more than four pages shows three
until More opens the rest. A page with a `parent` sits indented under it, and a link above the
pages, such as All of Getting started, opens the group's own page. Its Online section links the
website, its release notes, and its feedback form, which `AppVersion::WEBSITE`,
`AppVersion::CHANGELOG_URL`, and `FeedbackLink` name. Each opens in a new tab, and the desktop window
opens it in the user's own browser. These are the only help links that need a network. Help in the
system menu opens the Help page.

`HelpSearch` keeps a page that holds every word of a search. A page whose title holds them comes
first, then one whose description, headings, or folds do, then one whose text does, and each of the
last shows the line that holds the words. The answer takes the place of everything under the search
box, and its `HX-Replace-Url` puts the words in the address, so Back from a page shows the same
results.

Every address sits behind `AuthGuard` like the rest of the app. A missing folder shows the build command in
development mode, and "This install has no help pages" otherwise. Development mode logs the
missing folder as a notice, which stays off Settings → Events, and an install logs it as an
error.

## Help topics

A page claims the dialogs, the pages, the subjects, and the tasks it explains in its `help`
header. A claimed dialog shows a help button, the top bar's button opens the help of a claimed
page, and F1 opens either in the help panel. A dialog that starts one task is claimed by that task's page, beside
its `task:<key>`. A claimed subject shows a Learn More link, and a claimed task shows both. A content section claims its screens in its
own pages, so it changes no app code.

```yaml
help:
  - page:Settings.Libraries
  - dialog:library-path#add-its-folders
```

- A topic is `page:` and an ID `site/data/app-names.json` lists under `help_pages`, `dialog:`
  and an ID it lists under `dialogs`, `subject:` and an ID it lists under `subjects`, or
  `task:` and a key it lists under `tasks`. An entry may end in a heading anchor of the page,
  where the panel opens.
- A task topic belongs to the task's own page in the manual, which `TaskManualPagesTest`
  holds to claiming it. `HelpTopic::task()` and `taskHelpTopic()` in `app/help-topics` build
  it. Run Task's help button opens it from the task's options step, and Run Task's own page
  from the other steps. A tile draws no help button, because its description and labels are
  enough to pick a task. Settings, Task Presets draws Learn More on the task's group
  row, and the task monitor's Run card a Task page row.
- `help_pages` holds the pages whose help the top bar's button opens, which
  `HelpTopic::buttonPages()` names: the Media Table, every settings page, and every page `AppDestination` names. The
  settings index has an ID under `pages` for a `{page:}` reference and redirects to General, so a
  `help` header may not claim it.
- An ID and an anchor take ASCII letters, digits, dashes, and underscores, and an ID also dots.
  `ContentChecker::HELP_TOPIC` and `HelpTopic::PATTERN` are the same pattern, so a heading whose
  anchor holds another character cannot be claimed.
- `App\Web\Help\HelpDialog` holds one case per dialog, with its ID and title, and
  `tools/export-site-names.php` writes them into the names file. The Media Table's page ID is
  `MediaTable`.
- A subject is a part of a screen that is neither a page nor a dialog, such as how the three
  scans differ, which the Libraries help tip and the Library Scans group on Settings →
  Schedules both explain. `App\Web\Help\HelpSubject` holds one case per subject, and the
  names file lists them beside the dialogs.
- `LearnMore::html()` draws the Learn More link of a help tip or a group heading for its
  topic, and nothing while no page claims it. `learnMoreHtml()` in `app/help-topics` is its
  twin for markup a script builds. A link that answers a question a dialog raises takes the
  question as its text, and the subject it opens is claimed with the anchor of a heading that
  starts with the same words, as Set Episode Order in Media Servers's "Why do I need to save watch
  history?" opens `subject:episode-order-watch-history#why-do-i-need-to-save-watch-history`. A task option
  asks its question through its `help` entry, which `app/task-picker-fields` draws with
  `learnMoreHtml()`, and because a topic is claimed by one page, each task's option has a
  subject of its own, such as `subject:rename-keeps-watch-history`. `HelpTipCallout::tipHtml()` takes the topic its
  link opens.
- `SitePagesTest` refuses a topic the app does not have, a page that is no page of its own, an anchor
  the page lacks, a topic two pages claim, and a `help` header outside the guides and the
  manual.
- `php tools/help-coverage.php` lists every dialog, page, subject, and built-in task no page
  claims yet. Its dialog list leaves out a dialog with a `noPageReason()`, the reason a
  dialog with nothing to choose needs no page.
- `HelpDialogCoverageTest` fails while that dialog list holds anything, a reason on a dialog a
  page claims or that holds a control, a dialog that starts a task and opens another page, and a
  place that builds a dialog shell with no help button and no reason in its list.

## The help panel

The help panel opens a page on the right edge of the window, above an open dialog at
`--z-overlay`. It takes 45% of the window, between 480 and 720 px. A reader drags its edge, or
moves it with the arrow keys, to a width the browser keeps, of at least 400 px and never the whole
window, and a double click on the edge gives it up. The dialog keeps its state, and moves left as far as the window
allows, so the panel covers as little of it as it can. A dialog opened while the panel is open
moves the same way. The move is measured from where the panel rests, not from where its
slide-in starts.

| Opens it | Opens |
|---|---|
| A help button of a dialog, or the top bar's | The topic the button names, or the list of every page where the top bar's names none |
| Open Help, F1 unless rebound | The topic of the topmost open dialog that has one, then the page's, then the list of every page. Over a confirm it opens the confirm's own help button, and over a confirm with none it opens nothing |
| A link to another help page in the panel | That page, in the panel |
| All Help Pages in the panel's header | The list of every page, with a search |
| Back in the panel's header | The page it showed before, where it was left |

`helpButtonInView()` is the one place that decides what Open Help opens. An open dialog is an
on-screen `.modal-content`, `[role='dialog']`, `[role='alertdialog']`, or native `dialog`, and a
closed one is out however it is hidden: the `hidden` attribute, `display`, `visibility`, or a
native `dialog` with no `open`. The highest `z-index` of its outermost ancestor is on top, and
the last in the page wins between equals. It reads a dialog's button in `.modal-header`, or a
confirm's in `.confirm-dialog__help`, and never a button nested deeper, so a task tile in Run
Task does not answer for the dialog. A dialog with no button hands over to the one under it.
The panel opened over a confirm takes `help-panel--over-confirm`, which lifts it to
`--z-over-confirm`, and a help popover on a confirm's option rises to the same layer.

- `ModalChrome::help()` draws a dialog's help button left of its close button, and
  `modalHelpHtml()` in `app/modal-chrome` draws it for a dialog a script builds, and
  `confirmAsk()` draws it in the confirm's top corner from its `helpDialog` option. A confirm
  the server describes names its case in that option, as `App\Web\Presenters\TagConfirm` does.
  It draws nothing for a topic no page claims, so each dialog carries its call before any page
  claims it.
  `HelpDialogCoverageTest` holds every dialog to one case.
- `HelpButton::topbar()` draws the page's button left of the system menu, on every page of an install
  with help. It opens the topic of the page the layout marks, and the list of every page where that
  page has none.
- `WebRuntimeBootstrapper` sets the `helpTopics` template global from the index on every
  request, at the cost of one `stat` and a read of every page's claims, and the layout hands
  the same list to `app/help-topics`.
- The panel's header holds Back, the page's title, All Help Pages, Open Full Page, the pin, and the close button. Open Full
  Page goes to the page's `/help/` address in the same tab, at the heading the panel opened at. Its address names
  that heading, so a middle click or a copied link lands there too. In the desktop window it stays in the same window,
  because a link to the Server's own pages loads there. Ctrl, Shift, or the middle button opens it in another tab or
  window and leaves the panel open. A link to a page of the app leaves for it. Either one closes the panel as the
  page goes, so a page that asks before it leaves, such as a settings page with unsaved changes, still has the panel
  when the reader stays. While a dialog is open under the panel, both take `target="_blank"` at the click and open
  in a new tab, which the desktop shell's `on_new_window` makes another app window, because no dialog asks before
  the page goes and what was typed in it would be lost. A link to a heading of the page under the panel closes it at once. An answer that is not a help fragment, such as a JSON refusal while
  the database upgrades, shows its error in the panel's own frame, close button included.
- Back leads through the places the panel showed since it opened, a search of the list included, and
  is hidden on the first. Below 600 px of panel the two buttons drop their names and keep them as
  labels. The IDs of a body in the panel take the prefix `help-panel--`, because the page under it
  can be the same page.
- A press outside the panel closes it, unless the reader pinned it with the pin in its header, because a panel that
  stays open covers the page the reader went back to. A press on a control that opens help, such as a dialog's help
  button, leaves it open, because that control changes the page the panel shows. The pin is the preference
  `ui.help_panel_pinned`, which `/settings/save` keeps, so it holds in every browser and after a restart, and the
  layout publishes it on the panel's frame as `data-help-pinned`, because every page the panel loads draws a new
  header.
- Escape closes the panel before the dialog under it, because the panel is the newer layer in
  `app/escape-layers`, and it takes the top back when a dialog opens beside it. Focus moves
  into the panel and goes back to what opened it. A dialog that took the focus keeps it.
- The panel is a dialog that is not modal, so the dialog under it stays in reach of the
  pointer and the keyboard. While the panel holds the focus, every open dialog's
  `aria-modal` is false, because assistive technology treats everything outside a modal
  dialog as inert. It is true again once the focus leaves the panel or the panel closes.
  `data-modal-demoted` marks such a dialog, so `app/modal-focus` keeps it open and keeps the
  page behind it inert. The panel itself is never inert, and Tab in it is its own.
