---
covers:
  - site/src
  - site/public
  - site/templates
  - site/bin
  - site/content
  - site/shots
  - site/composer.json
  - tests/Unit/Site
  - deploy/website.ps1
  - deploy/website.cmd
---

# site

The project website, tabularr.com: a live PHP site with no database. presets.tabularr.com and
feedback.tabularr.com are other hosts of the same website, which [presets/README.md](../presets/README.md)
and [feedback/README.md](../feedback/README.md) describe. Pages render from Markdown in
`content/` and from data the release build prepares. No app package ships this folder, and
each one ships the help pages built from it.

| Path | Holds |
|---|---|
| `public/` | The web root: the front controller, `.htaccess`, the stylesheet, the scripts, and the screenshots |
| `src/` | The `Site\` classes: routing, the Markdown renderer, the menu, the changelog reader, the releases, and the logo kit |
| `templates/` | Plain PHP templates: the layout, the home, download, About and Brand pages, and one template per page kind |
| `content/` | The guide and manual pages, one Markdown file each, in group folders, the changelog highlights in `changelog/`, `releases.yaml`, and `credits.json`, which `php tools/export-site-credits.php` writes from the app's credits, with the Thank you lists of the repository's README.md |
| `bin/` | `dev-router.php`, the development server's router, and `build-release.php`, which builds a release tree |
| `shots/` | The Playwright scenarios that take the screenshots, and the runner with its privacy gate |

## Writing a page

A page is a Markdown file in a group folder, such as `content/guides/getting-started/`. Its
wording follows [Prose on the site](#prose-on-the-site), which says what a reader new to Linux
gets explained and what goes in a fold. Its
header holds `title`, `description`, and `order`, and may set `steps: true`, `where`, `start`,
`parent`, or `facts`. Each group folder holds `_group.md` with the group's `title`, `order`,
`description`, and `icon`, and a task group's `category`. The menu is built from those headers,
so no shared file lists the pages. The API
section's groups for the tags of `openapi.yaml` take orders from 1000, so a written API group
with a larger order, such as Notifications, follows them.

A guide or manual page also holds `covers`, the paths and ids it describes, such as
`src/Web/Views/partials/task-monitor-footer.php` or `setting:library_read_only`.
`php tools/docs-affected.php develop` lists the pages a branch's change covers, and the merge
gate asks for each one the branch did not edit.

A page names a setting, a task, or a page of the app by its id, as
`{setting:library_read_only}`, `{task:180b9ff0}` or `{page:Settings.General}`, and the site
shows the app's current name. `data/app-names.json` holds the names, and
`php tools/export-site-names.php` rewrites it. Any other UI name is written as `*Run Task*`
and must be a whole string the app's code shows.

A name draws as the app draws it, so a reader knows what to look for on the screen.

| Name | Draws as |
|---|---|
| A page or a task | Its app icon in teal before the name, at its first mention in each `##` section, and none inside a heading or a Markdown link. A `{task:…}` link carries it inside the link |
| A button, such as `*Save Connection*` | The brighter text color, at the regular weight in the dark theme and a medium weight in the light theme, where the two text colors are closer, in a thin outline, on one line, at every mention, inside a link too. A button the app draws as an icon alone, such as `*Retry failed files*`, carries that icon inside the outline before its name |
| A menu item, such as `*Manage Path Mappings*` | The brighter text color, at the regular weight in the dark theme and a medium weight in the light theme, where the two text colors are closer, kept on one line |
| A setting, an option, a field, a value, or anything else | The brighter text color, at the regular weight in the dark theme and a medium weight in the light theme, where the two text colors are closer |

The names file carries what decides this. `icon` on each page and task names an
`App\Web\Config\Icon` case, which `icons` maps to its glyph. `buttons` and `menu_items` list
the app's button texts and menu labels, which `Site\Content\UiControls` reads from the views
and scripts: a `button`, a link, or a `summary` with the `btn` class and a confirm's OK label
are buttons, and a `ctxItem` label, an icon entry of an action menu or of a row's menu, a submenu
and a combobox footer label are menu items. A text the app shows both ways counts as a button. A `btn` that
shows an icon alone is a button named by its `aria-label`, `title`, or `data-tooltip`, and `button_icons` keeps
its glyph, unless the app also writes the name as text or draws it with two icons. A setting's
label, a task option's label, a page's name, a heading and a tab are never a button or a menu item, and nor
is a single word the app also shows as a field label, a column, a select's option or a
toggle, such as *Title*. A setting's label stays a button when the app draws it on the button
that names the setting, such as *Empty Trash*, and `{setting:trash.empty}` then draws as that
button. `either_buttons` lists the names the rule leaves plain while the app draws them on a
button or a toggle, such as *Hide*, or *Metadata Matches*, which is a page and the button that opens a title's dialog. Each draws as a button where the page calls it one: at a
mention followed by the word button, as in "the *Hide* button", and at every mention on a page
that names it in its `buttons` header. `other_controls` lists the controls no list above holds,
such as Plex's *Refresh Metadata* and the desktop window's *Stop Server*, from
`Site\Content\OtherControls`, which says where each one is, so a page marks them too. Changing a button or menu label in the app fails `SiteAppNamesTest` until the export
runs again, `ContentChecker` fails a page that draws a button's name plain outside a heading,
and `UiControlsTest` fails on an element with the `btn` class of a kind the reader skips.

A code span written in backticks stays on one line when it is short, as `CodeSpan` decides, so
a browser never breaks `hostname -I` after its hyphen. A long path or address wraps, so a page
never scrolls sideways. A table too wide for its column breaks its labels and its short
code between their words, and one that is still too wide scrolls in its own box. The first head
cell of a table names what its rows are, such as Step, Setting, or Server, so a screen reader reads
every cell with its head.

`content/guides/getting-started/your-first-hour.md` uses most of the page format: steps, tabs, folds, a note, a shot, a table, and app names.
`SitePagesTest` checks every page's header, covers, names, links, and syntax.

| Header key | Required | Holds |
|---|---|---|
| `title` | Yes | The page's title in sentence case, which the menu shows |
| `description` | Yes | The lede, usually one or two sentences, which search results and the meta description show |
| `order` | Yes | The page's place in its group, an integer |
| `steps` | No | `true` renders each `##` section before the first `---` as a numbered step |
| `where` | No | The places in the app the page covers, such as `Settings → General`, shown under the title |
| `start` | No | The page's place in the Start Here list of the app's Help page, a whole number from 1 |
| `parent` | No | The file name, without `.md`, of another page in the group, which the menu nests this page under. A parent has no parent of its own |
| `facts` | No | Labels with short text, such as `Package: .deb`, which a list of pages shows beside the page |
| `covers` | In `guides` and `manual` | The paths and ids the page describes |
| `buttons` | No | The names in `either_buttons` of the names file, such as *Hide*, that the page means as the app's button, which then draw outlined on it |
| `help` | No | The dialogs and pages of the app whose help button and F1 key open the page, as `dialog:<id>` or `page:<id>`, and the subjects whose Learn More link opens it, as `subject:<id>`, each with an optional `#anchor` |
| `moved_from` | No | The addresses the page had before it moved, such as `/manual/rename-tasks/shorten-long-filenames`, each of which sends a person to the page's address for good |

| Group key | Required | Holds |
|---|---|---|
| `title` | Yes | The group's title, which the menu shows |
| `order` | Yes | The group's place in its section, an integer |
| `description` | No, but `HelpGroupHeadersTest` asks for it | The sentence under the group's heading on the app's Help page |
| `icon` | No, but `HelpGroupHeadersTest` asks for it | The value of an `App\Web\Config\Icon` case, such as `connections-page`, drawn before the group's title in the menu and in its tile on the app's Help page |
| `category` | In a task group | The task category the group holds, such as `subtitles`, as [Writing a task page](#writing-a-task-page) describes |

`SitePagesTest` refuses an unknown key, a missing key, a duplicate `order` in a group, a guide
or manual page with no `covers`, and a `covers` entry that names nothing. It refuses a `start`
that is not a whole number from 1, a `start` two pages share, and an `icon` that is not
lowercase words joined by hyphens. It refuses a `help` entry that names no dialog, page, or
subject in `data/app-names.json`, an anchor the page lacks, a topic two pages claim, and a
`help` header outside the guides and the manual. `HelpGroupHeadersTest` holds every group to a
description and to an icon the app has, because the site knows nothing of the app's icons.
`php tools/help-coverage.php` lists the dialogs, pages, and subjects no page claims yet.

A page that moves to a new address, because its file or its group is renamed, names its old
address in `moved_from`, so an old bookmark, a link from another site, or the help of an older
Tabularr still opens it. The front controller answers the old address with a 301 to the new one,
and `build-release.php` carries the addresses in the prepared menu, so the uploaded site answers
them too. `SitePagesTest` refuses an old address that a page or a group has now, and one that two
pages name. Keep every old address, because a link to it can be anywhere.

| Markdown | Renders as |
|---|---|
| `{setting:library_read_only}`, `{task:<key>}`, `{page:Settings.General}` | The app's current name, as a UI name, with a page's or a task's icon. A task links to its manual page, except inside another link and on its own page |
| `{warning}` | The warning icon, before the one sentence of a task option's description it marks. The options block writes it from the option's `warning` |
| `*Run Task*` | A UI name, which must be a whole string the app's code shows, outlined when it names a button, in a link too |
| `## Heading` outside the steps | A heading that opens its section, with more space above it, a hairline under it, and a teal bar in the margin beside it. The app's help draws its sections the same way |
| `> [!NOTE]` and `> [!CAUTION]` | A teal note and a caution in the app's warning orange, which GitHub previews as alerts |
| `![The Add Library Path dialog](shot:add-path "Caption")` | A figure holding the screenshot in the current theme, which a click enlarges, and `{.narrow}` after it narrows the frame |
| A fenced block with `title="Debian and Ubuntu"` | A code block with its label and a Copy button, where `console` marks `$ ` as a prompt the copy leaves out and puts the terminal icon in the label. A block with no title has its Copy beside its first line |
| `[[/srv/media]]` inside a fenced block | A value the reader replaces, in gold with a dashed underline, and a note in the block's label that says to replace the highlighted values. The brackets never show, and the Copy button copies the value as written. A placeholder is one token, so a string's quotes or a number never cut it in two |
| A link to another page's `.md` file, with an optional `#anchor` | The site URL of that page |
| A GitHub table | A table. A first header cell of Field, Option, Run option, or Choice takes the options icon, Works from the start a check mark, and Waits for Read and Write a gold lock, as `SiteIcons::TABLE_HEADERS` lists them |
| `<!-- task:options dca621c0 -->` on a line of its own | The facts that task declares, as [Writing a task page](#writing-a-task-page) lists them |
| `<!-- conditions:keys -->` on a line of its own | Every condition key in `x-condition-keys` of the API description, a table for each source. The app's help build has no API description, so there the block says where the list is |
| `<!-- earlier name: metadata-enrichment -->` on a line of its own right under a heading | Nothing a reader sees. An address that ends in the heading's earlier name, such as `#metadata-enrichment`, goes to the heading, as [The headings' addresses](#the-headings-addresses) describes |
| `<!-- pages:children -->` on a line of its own | The list of the pages under this one, as [The menu](#the-menu) describes. A page with children that leaves it out gets the list at its end |
| `<!-- tabs -->`, then `<!-- tab Linux -->` before each version, then `<!-- /tabs -->` | One step's versions for each system, as tabs. Without script each version shows under its label |
| `<!-- fold What is a service? -->`, the text, then `<!-- /fold -->` | An explanation that stays closed until the reader clicks its label, as [Explain for a newcomer](#explain-for-a-newcomer) describes. It needs no script |
| `<!-- repository -->`, the text, `<!-- until then -->`, the other text, then `<!-- /repository -->` | The first text once `repository` in `releases.yaml` holds the package repository's address, and the second until then. The second is optional. The site check reads the page both ways |

Tabs hold the steps that differ by system, and the text every system shares stays outside
them. Each tab set holds at least two tabs with different labels and no heading. A reader's
choice carries to every other tab set with the same labels, on this page and the next, and
the first visit opens the reader's own system where a label names it. An iPad names itself a
Mac, and only its touch screen tells it from one, so an iPad keeps the first tab, as the
download page treats it.

Raw HTML is escaped and unsafe links are refused. Headings get ids from their text, and the
contents column lists the `##` and `###` headings. `SitePagesTest` fails a link to a missing
page or anchor and a shot with no file in either theme.

#### The headings' addresses

A heading's address ends in its text, as `/manual/settings/scanning#mediainfo-and-matching` does, so a
heading that gets another name would lose it, and a bookmark, a link on another website, or the help of
an older Tabularr would open the page at its top. A renamed heading therefore keeps each name it had
beside it:

```markdown
## MediaInfo and Matching
<!-- earlier name: metadata-enrichment -->
```

- Write the end of the old address. A heading takes one line for each name. The old text works too, but
  a test that holds the pages to a word, such as image-based subtitle, reads it as text of the page.
- When a heading goes and another section has its subject now, put its name under that section's
  heading. When none has, put it under the nearest heading above the place it stood.
- A link inside the site goes by the name a heading has, and `SitePagesTest` refuses an earlier one there.
- `tools/published-headings.json` records every heading the website has published, and
  `PublishedHeadingsTest` fails a page that no longer answers one of them, with the line to write.
  `php tools/published-headings.php` adds the headings of the pages here to the record, which
  [VERSIONING.md](../docs/VERSIONING.md#publish-a-release) runs before the website is published. A heading
  that was never published needs no earlier name.

`content/manual/reference/mediainfo-fields.md` is written down to its `## General` heading, and
`php tools/export-mediainfo-field-reference.php` writes the rest from the app's column catalog
and `data/mediainfo-misc-keys.json`. The Misc and Extra keys in that file are measured from a
local library copy with `--measure=<database>`, opened immutable so nothing beside it is written
or locked, and carry the date. Each file and track count is divided by five and rounded to two
digits, so the file describes no real library. Measure a copy, never a server's database over a network mount.
`MediaInfoFieldReferenceTest` fails when the page lags the catalog, or when a measured Misc key
has become a column since.

The page of Check Actual Subtitle Language and [docs/SUBTITLE_MANAGER.md](../docs/SUBTITLE_MANAGER.md)
each hold one line that lists the languages Tabularr reads in a subtitle's text.
`php tools/export-subtitle-languages.php` writes it from the app, and `SubtitleLanguagesPageTest` fails
when it lags.

Space on a page has four steps, which `.prose` declares in `site.css` and the app's `help-page.css`
repeats: between paragraphs, around a box, above a subsection, and above a section. A change to one
copy changes the other.

## Writing a task page

Every built-in task gets a page in the manual, in the pattern below. The facts a task declares
come from `data/tasks.json`, which `php tools/export-task-catalog.php` writes from the app and
`TaskCatalogExportTest` holds to it. A page places them with a block, and writes the rest.

| Block | Renders |
|---|---|
| `<!-- task:summary KEY -->` | What the task does to files, in the plain words of its Run Task labels, and where you start it |
| `<!-- task:needs KEY -->` | Every tool the task runs and the files each is for, from `requiredTools` and `toolsFor`, the connections it needs, the extensions and extension groups it reads by default, sidecar resolution, files outside a library, and the read-only refusal |
| `<!-- task:options KEY -->` | Each option of its own with its label, group, default, range, and description, the folded ones in a second table. A description and a warning set as UI names the option's `names`, the other options and choices they mention, as Run Task marks them |
| `<!-- task:skips KEY -->` | The task engine's reasons for passing over a file that this task's declarations make possible, then the reasons the task declares as `#[SkipReason]` constants |
| `<!-- task:overrides KEY -->` | The order a run takes its options in, where each run option takes its default, and every built-in preset with the options it changes |

A block expands into Markdown before the page is parsed, so its tables, links, references, and
UI names render and are checked like written ones, on the site and in the app's help. A block
inside a fenced code block stays as written. The page check refuses an unknown block, a key no
built-in task has, and a block of a task the page's `covers` does not name.

`php tools/docs-affected.php` lists a page that covers `task:<key>` when that task's entry in
`data/tasks.json` changes, when a part every task shares changes, or when the task's class
file changes. A helper deeper than the class reaches the page through the paths the page
covers itself.

A task page sits in the manual's group for its task's category, and claims its task with
`task:<key>` in its `covers` header. A group holds a category when its `_group.md` names it in
`category`, and each category the tasks declare has one group, such as `manual/audio-tasks`
for `audio`. A task Run Task does not list, such as most system tasks, still sits in its
category's group.

A task group shows its category as Run Task's sidebar does, so a reader finds the same names in
the same order in both places.

| Header | Holds |
|---|---|
| `title` | The category with a capital letter, such as `Subtitles` |
| `icon` | `task-category-` and the category, such as `task-category-subtitles` |
| `order` | A place among the task groups that keeps them together and in the order Run Task lists them, which is alphabetical except that Connections comes right after Manage |
| `description` | What the category's tasks do, which opens the group's page |

A page that is not a task's sits with the part of the app it covers. A lead page sits in the
group of the tasks it leads, and the page of a dialog, such as Edit Subtitles, sits with the
screen that opens it, such as `manual/media-table`.

It has these nine `##` sections, in this order and with these headings, so a link can open
the same section on any task's page. The page opens with When to use it, with no text above
it, so the situation that calls for the task stands under its own heading in the help panel and
on the website. A section with nothing to say holds a sentence that says so, and a block opens
the section it belongs to.

How it works holds an `### Undo` part that says, in the task's own terms, how a run is taken
back: what Staged Files holds before a change is applied, and what the trash and File History
restore after it. A task that changes no file says so there. A task that stages its output
links to Staged Files, and one that writes files links to Trash and File History.

````markdown
---
title: Split Multi-Episode Files
description: What it does and when you reach for it.
order: 1
covers:
  - task:0dd0c39e
  - src/Tasks/User/Manage/SplitMultiEpisodeFile.php
  - src/MediaProcessing/Splitting
help:
  - task:0dd0c39e
---

## When to use it

The situation that calls for the task, such as "Use it after Sonarr, Radarr, or Lidarr lost
titles you still want", and who reaches for it.

## What it does

## How it works

<!-- task:summary 0dd0c39e -->

The steps it takes with a file, as a numbered list.

### Undo

What Staged Files holds before the change, and what the trash and File History restore after.

## What it needs

<!-- task:needs 0dd0c39e -->

Tools it uses for some containers only, the connections it needs, and the data a scan must
have read first.

## Options

<!-- task:options 0dd0c39e -->

A `###` for each option that needs more than its line, and how options combine.

## What it skips

<!-- task:skips 0dd0c39e -->

Until the task declares its own reasons, every reason it leaves a file alone, and when. Once it
declares them, the block lists them and the prose says only what a table row cannot.

## What overrides it

<!-- task:overrides 0dd0c39e -->

The settings outside the option order that change what the task does, and what each one changes.

## Pitfalls and quirks

A `###` naming each symptom, then its cause and what to do. A quirk the code shows that looks
like a bug rather than a choice is written as the task behaves today, and the change that
writes the page reports it as a fix candidate.

## Examples

Data rather than screenshots: fenced blocks titled Before and After.
````

A family of tasks that share their runner, such as the scans, gets a lead page that explains
what they share. It names its tasks in its text as `{task:<key>}` and claims none of them,
and each task's page links to it and covers only what differs.

A task page claims its task's help topic, `help: task:<key>`, and no other page claims it. Run
Task, the preset editor, Settings → Task Presets, and the task monitor's Run Info then link the
task to its page, and draw nothing for a task with no page yet.

A block writes its sentences as a person explains the app at the screen: what the task does
and what it needs, in plain words, never a field of the catalog or a word from the code.
`TaskManualPagesTest` fails a task page whose How it works or What it needs names a tool, as
`{setting:tools.mkvmerge_path}` or by its name, that the task declares in neither
`requiredTools` nor `toolsFor`, because the needs list would leave it out.

`TaskManualPagesTest` holds the task groups to this. It fails a category with no group or
with two, a group whose category no task declares, a title or an icon Run Task does not give
the category, and task groups split apart or out of order. It fails a built-in task with no
page, two pages claiming one task, a page in the wrong group, text above When to use it, a
missing, extra, or empty section, a section that does not open with its block, an Undo part that is missing or lacks the
links its task needs, and a task's help topic that its page does not claim or another page
does.

## Writing a settings page

Each settings page of the app has one page in `manual/settings`, which claims its help topic,
`help: page:Settings.<id>`, and covers the same topic. The top bar's question mark and F1 on that settings
page then open it. The ids are the `Settings.` keys of `help_pages` in `data/app-names.json`,
and the page's order follows the settings menu.

A page opens with what a person changes there and why, then gives a section per section of
the settings page, with a table of its settings, and ends with Pitfalls. A setting whose
behavior looks wrong is written as it behaves today. A guide may explain a settings page at
length, but the claim stays with the manual page, and the guide is linked from it.

`SettingsManualPagesTest` holds the group to this. It fails a settings page with no manual
page, a page in the group that claims no settings page or more than one, a claim outside the
group, an unknown or duplicate claim, and a claim the page does not cover.

## The menu

The menu lists each section's groups, each with the icon its `_group.md` names, and each
group's pages by `order`. The task groups stand together under one heading, Task categories,
as links with their icons, and the menu lists none of their pages. A task page marks its
category's link, and the category's page lists its tasks. A group of more than eight pages, not
counting nested ones, folds shut unless it holds the current page, and every smaller group
stays open. A page with nested pages shows a chevron that opens them, and it is open on the
parent and on each of its pages. At phone width the whole menu folds behind one button.

A group's own address lists its pages, and so does a page with nested pages. Each entry shows
the page's description and its facts.

| Entry | Shows |
|---|---|
| A task | Its icon and the labels Run Task shows on its tile, such as Modifies or Lossy, from the task catalog, with the tools and the connection it needs, such as Radarr or Sonarr |
| An API operation | Its method |
| Any other page | Its `facts` header, or else where it sits in the app and its reading time |

A list that holds more than one kind of entry gives each kind its own heading: other pages,
such as a lead page, under Overviews, then the tasks Run Task lists, then the ones it does not.
A list that counts tasks opens with how many change files and how many change none. The text
of `_group.md` below its header opens the group's page.

`SitePagesTest` refuses a `parent` that names no page of the group or names a page with a
parent, and a tab set that breaks the rules above.

## Prose on the site

Site pages follow CODING_STANDARDS "Prose — text the user reads", with one exception for
capitals.

- Headings, menu entries, page titles, and buttons are in sentence case, as in "Your first
  hour" and "Add a library", because a site page reads as a guide.
- A small heading shows in capitals only when it is a single word, a number, or a name, such as
  About, 404, Auto Tagging, or Version 0.1.0-beta, and one that reads as a phrase, such as "Make
  it yours" or "Before 2018", shows as written in sentence case. The small headings are the
  kickers over a page's or a section's heading, the menu's group headings, the footer's
  column headings, the changelog's kinds, and the head cells of a table. `Site\View\SmallCaps`
  decides it and gives such a heading the `caps` class, the one rule of the stylesheets that
  draws capitals. It decides the headings of one set together, such as the group headings of
  a menu or the head cells of a table, so a set never mixes capitals with sentence case.
  `SiteCapitalsTest` holds the stylesheets and the templates to it.
- A UI name keeps its own capitals inside that sentence case, as in "Open Settings → Libraries
  and choose Add Library", and is set in the brighter text color, as [Writing a page](#writing-a-page)
  describes. A callout may open with a bold sentence.
- A navigation path joins its steps with an arrow, as in "Settings → Libraries", the way the
  app writes it. Write a page of the app as `{page:Settings.Libraries}`, which renders that
  path, and a path in another app the same way, as in "Settings → Connect in Sonarr".
  `SiteNavigationPathsTest` fails a Settings path written with a comma on a page, in a
  template, in the names file or in the API description.
- A placeholder in an address or a command, such as `tabularr` in
  `http://tabularr:7676`, is named in the text with what replaces it. An address another
  app uses depends on where each app runs, and a page that gives one says which.
- A code block marks each value that differs on every install as `[[value]]`: a path, a host
  name, a group, a user, or a token. A value that works as pasted, such as the `tabularr`
  account the packages create or a port the app always uses, stays unmarked, and so does a
  program's output.
- A mark that reads two ways shows as written, and `ContentChecker` refuses it in a page or
  an API sample, naming the file and the line. That is a `[[` followed by a space, as in the
  shell test `[[ -f file ]]`, a `[[` or `]]` with no partner on its line, an empty `[[]]`,
  and a value that holds a bracket. Write a shell test as `[ -f file ]` or `test -f file`,
  and literal brackets apart, as `] ]`.
- A list of three or more takes the serial comma, as in "Sonarr, Radarr, and Lidarr", and so
  does a series joined by "or". `SerialCommaTest` fails a list made only of app, service, or
  format names that lacks it.
- A list of more than a few words is a bulleted list, or a numbered one when the order of its
  items matters, as the steps of a task do. A sentence of three or more long parts joined by
  commas and a last "and" or "or" is a list the reader does not know they are reading, so it
  becomes "Tabularr makes three changes in Plex:" followed by the three. A short list of a few
  words each, such as "titles, summaries, posters, and matches", stays in its sentence.
- A page states what Tabularr does and how it works, as a fact, and gives a result as an
  example of it, such as the four episodes a refresh names in a library with Friends and Lost.
  It never says "test server", "test install", "in a test", or "on the test computer",
  because a page that reports what somebody once tried reads as unsure of itself. A *Tested
  on* line, which names the systems a page's steps are for, stays, and so does a test library
  that the page asks the reader to make.
- A section says a thing once. Its next paragraph never says its first sentence again, and a
  page's body never opens with a sentence of its `description`, which the page shows right
  above the body as its lead.
- A service is named by its short form alone, as in TMDB, and never spelled out beside it, as
  in "TMDB, The Movie Database". A label another program shows keeps that program's spelling
  in quotes, such as Plex's episode order "The Movie Database (Aired)".
- TVDB is TVDB in every text a person reads. The name TheTVDB stays only in the credit that
  TVDB's terms ask for by that name: its [API terms](https://thetvdb.com/api-information) ask
  that a person who views its data see "attribution with a direct link to TheTVDB.com", and
  their sample credit reads "Metadata provided by TheTVDB". The About page's credit, "Metadata
  provided by TheTVDB" with TVDB's logo and its link, is that line, and so the logo's text and
  the credit keep the name. So do the credits Tabularr shows beside TVDB's data and links to
  thetvdb.com, "Metadata from TheTVDB" and "Candidates from TheTVDB", which a page quotes as
  Tabularr writes them. Every other name of Tabularr's own says TVDB, such as the TVDB Title
  heading of the column list. A label another program shows goes in quotes,
  as in Plex's episode order "TheTVDB (Aired)". The code's names, the file names, the
  addresses, such as `/guides/connections/plex-after-thetvdb`, and the changelog's entries for
  released versions stay as they are.
- `SiteProseNamesTest` fails on "test server", on a name spelled out, and on TheTVDB outside
  the places above, on the guides, the API pages, the templates, and the credits.
- The rest of that section applies: the outcome first, one name per thing, the banned words,
  the typography rules, units with a space, and American spelling.

### Explain for a newcomer

A guide or help page works for a reader who knows nothing about Linux. At least half of the
readers are self-hosters who run Plex on Linux and know little of it, and many came from
Windows, where an install means running an exe. Package managers, dependencies, services, and
accounts are all new to them. An experienced reader must still be able to pass the basics by, so
each thing a reader might not know goes in one of three places.

| What it is | Where it goes | Examples |
|---|---|---|
| Something a reader cannot finish the step without | In the step, in a clause or a sentence | `sudo` shows nothing as you type your password. `q` leaves a long answer. Ctrl+Shift+V pastes in a terminal, and Ctrl+O, Enter, and Ctrl+X save and leave `nano`. The command that opens a file to edit, rather than "edit the file" |
| A basic idea a step works without, which a newcomer would stop to wonder about | In a fold | What a package, a dependency, or a service is. What `~` and `*` mean. Owners and groups. Where the drive letters went. What an image and a container are. What mounting means |
| Everything else | Nowhere | A term the page never uses, such as `.env` on a page whose compose file holds its values. What every self-hoster knows already, such as a browser, an IP address, or Plex. A prompt that explains itself, such as `apt`'s `[Y/n]`. A flag in a command that works pasted, such as `--needed`. What another project's own guide covers, such as installing Docker |

A reader who skips every fold still succeeds, which is the test of a page: read it with the folds
closed and follow it. `SitePagesTest` refuses a heading, a caution, a titled code block, or tabs
in a fold, because each is something a reader needs or a command to copy. A fold takes no link,
because a page that links to one depends on it.

- The label is a question the reader would ask, in the page's own words, such as "What is a
  service?" or "What do `~`, `cd`, and `*` mean?". Backticks in it make code spans.
- A fold explains what the reader just met, in the sentences a newcomer needs to understand it,
  and sends them nowhere. Two to five sentences is usual. An idea that needs a page of its own,
  with steps or headings, gets one.
- It stands right after the text that raises the question, and a page explains a thing once.
- A page a reader lands on directly repeats the fold it needs rather than linking to another
  page's, as each Linux package page does.
- A page for a reader who already runs the app, such as a task's manual page, usually needs none.
  Fold what the page raises, not what a page could teach.

A fold stands at the top level of a page or in a tab, and holds one level of blocks. A printed
page shows every fold, since paper has no click. The website's search gives each fold a result
of its own, which opens it, and the search of the app's help reads each fold's label beside the
headings. A browser's find in page reaches closed text in Chromium, which opens the fold.

## URLs

A page's URL is its file path, so renaming a file changes its URL.

| URL | Page |
|---|---|
| `/` | The home page |
| `/guides/<group>/<page>`, `/manual/<group>/<page>` | A page, named by its folder and file. `/guides` and `/manual` open the first page |
| `/guides/<group>`, `/manual/<group>` | The group's page, which lists its pages |
| `/api`, `/api/<group>/<page>` | The API overview and a written API page |
| `/api/<tag>/<operation>` | An operation, by its tag and its `operationId` in kebab case, such as `/api/jobs/create-job` |
| `/download`, `/about`, `/brand`, `/search` | The pages of those names |
| `/changelog`, `/changelog/<version>` | Each version's highlights, and one version's full list, where `next` is the Unreleased block |
| `/assets/…`, `/shots/…` | Static files. `/assets/brand/` holds the logo kit at its paths in `brand/logo/kit/`, the guide, and `tabularr-logo-kit.zip` |
| `/favicon.svg`, `/favicon-32x32.png` | The app icon on its slate ground. Under a dark color scheme the SVG turns to a paper square with slate tiles, because a browser reads the favicon's colors in its own scheme, which its tab strip follows, and not in the page's theme. The PNG, for a browser that takes no SVG favicon, stays slate |

## Help content

Guide and manual pages are the app's help content as well as the site's. Every app package
runs `tools/build-help.php`, which renders them with this site's renderer into the app's
`help/`, and the app opens each one at `/help/` and the page's path here. The renderer takes
four ports, `PageLinks`, `AppReferences`, `ShotFrames`, and `BlockMarkup`, and
`MarkdownPorts::site()` holds this site's answers. docs/HELP_PAGES.md describes the app's.

The header keys, the syntax, and the URLs above are the contract the help build reads. A
heading's id comes from its text, so a renamed heading keeps its earlier name beside it, as
[The headings' addresses](#the-headings-addresses) describes, and a page that moves keeps its address in
`moved_from`.

## The site's code

| Rule | How the site holds to it |
|---|---|
| The web root holds only `public/` | The host's web root is `public/` of a release tree. Source, content, vendor, and data sit beside it, and `index.php` reaches them through `__DIR__ . '/..'` |
| The web user cannot write the site's files | No site code writes a file, a cookie, or a session, and `SiteNeverWritesTest` fails on any such call in the code the web user runs. `build-release.php` is the one writer, and it runs on the development machine. The theme is a cookie of the domain that `theme.js` alone reads and writes, so every host opens in the theme a visitor chose |
| Nothing accepts an upload | `SiteApp` answers only `GET` and `HEAD`, and no template holds a form that posts. `/feedback` leads to the form on feedback.tabularr.com, on another hosting plan |
| Every input is escaped and nothing is stored | `Request` keeps only `q` and `section` of the query string, which `/search` reads. Templates print through `Html::e()`, and `SiteTemplatesEscapeTest` fails on an unescaped `<?=`. Nothing is written, logged, or kept between requests |

Every answer carries `Content-Security-Policy: default-src 'self'; img-src 'self' data:;
frame-ancestors 'none'; base-uri 'none'; form-action 'self'`, `X-Content-Type-Options: nosniff`,
`Referrer-Policy: strict-origin-when-cross-origin`, and `Strict-Transport-Security: max-age=31536000`,
from `Site\Http\Response`, which the preset website and the feedback website use too, and each website's
`.htaccess` gives the files Apache serves itself the same headers. Each `.htaccess` sets
`Content-Security-Policy` and `Referrer-Policy` only inside a `<FilesMatch>` of the static files'
extensions, because a rule for every answer would add a second copy to each page `index.php` sends
when PHP runs through PHP-FPM or CGI, and `WebsiteApacheAnswerHeadersTest` checks that the list holds
every kind of file the release tree's web root carries. Apache's own answers, such as
the redirect that adds a slash to a folder and the refusal of a hidden name, carry only headers set
with `Header always set`, so each `.htaccess` sends `Strict-Transport-Security` and
`X-Content-Type-Options` that way, with a plain `Header unset` before each so that the copy
`index.php` sent is dropped and no answer carries two. The rules leave out the word `onsuccess`, which a
plain `unset` means to Apache, because LiteSpeed does not document it. Apache refuses an address with
an encoded slash before it reads `.htaccess`, so that 404 carries neither header, and only the server's
own configuration could add them. On Hostinger, whose web server is LiteSpeed, that address reaches the
website and carries every header, but LiteSpeed refuses `/.htaccess` itself before it reads the file, so
that 403 carries no security header, and it holds nothing. LiteSpeed there also adds a second
`Content-Security-Policy: upgrade-insecure-requests` after the website's own policy on every answer PHP
makes, and Hostinger's redirect from `http://` carries only that one. A browser enforces both policies,
and the second only asks it to fetch over HTTPS what a page names by `http://`, so nothing breaks. The
upload command's live check reads every copy of the header: it passes when one copy is the website's own
policy and the other only upgrades requests, and it fails when the website's own policy is missing or
differs, or when another copy does more. The policy
forbids inline script, so the theme script that runs before paint is `assets/theme.js`, loaded
in the head without `defer`.

The site's PHP keeps to the floor `site/composer.json` declares, PHP 8.4.1, below the app's, so
it runs on shared hosting. `SitePhpFloorTest` fails a site file that uses a function, class, or
syntax newer than the floor, which PHPStan cannot see because it analyzes with the app's
version. The repository's PHPUnit, PHPStan, Stylelint, ESLint, and prose guards cover `site/`,
and `SiteDependenciesTest` fails when the root and site lock files pin different versions of a
package both use.

## Publishing a release

`content/releases.yaml` holds the current version and each platform's install steps, which the
download page and the home page's download band show. A platform lists its files once they are
published, each with its size, SHA-256, and URL, and a platform with no file shows its steps
without a download button. Docker's steps name `{image}` and show once `image` names the
published image, whose address the card then shows where a download button would be. `repository` is the address of the package repository and stays empty until the
host serves it. Setting it shows the steps and the page text marked `<!-- repository -->`, on the
site and in the app's help. `presets` is the preset website's address, which puts Presets in both
menus and at the end of the search. `feedback` is the feedback website's address, which `/feedback`
leads to. Both are always set, because the three websites go live at the same time, and an empty
value takes its link away again. `SiteReleasesTest` checks every key.

A command on a page or in a step names its platform's file as `{file:deb}`, with the platform's id.
The site fills in the exact name of the published file. While there is none, and in the app's help,
it is a placeholder, `[[the-file-you-saved.deb]]`. A page names no version and matches no file with
a wildcard, because two downloads in one folder would both match.

`public/updates.json` is the signed feed every packaged install reads once a day, so a change to it
reaches users. `.htaccess` keeps it out of every cache. `php tools/prepare-release.php` writes the
list inside it and the download page's file, and `SiteUpdateFeedTest` holds them to each other.
[docs/VERSIONING.md](../docs/VERSIONING.md#publish-a-release) has the steps, the withdrawal among
them.

## Choosing a version's highlights

`/changelog` reads the repository's `CHANGELOG.md`. A version's summary and highlights live
in `content/changelog/<version>.md`, where `next` is the Unreleased block. Its header holds
`version`, `summary`, and `highlights`, a list of entry titles as the changelog writes them. An
Unreleased block with no entry to show is left out, so a release leaves no empty version behind it.
`SiteChangelogTest` fails a highlight that matches no entry, or more than one.

## Icons

A page's icons come from `public/assets/icons.woff2`, the app's Font Awesome Free solid font
cut to the glyphs a page can show, and `public/assets/icons.css`, which holds the license, the
font's SHA-256, and one rule for each glyph. `tools/site-icons/glyphs.php` lists the glyphs:
each page's and task's icon in the names file, each group's icon, the mark before the menu's Task categories heading, and the marks on code blocks
and tables. A new task icon, page icon, or group icon fails `SiteIconsTest` until the font is
cut again:

```console
$ python tools/site-icons/build.py
```

The tool needs fonttools and brotli. Install them into a folder of their own with
`python -m pip install --target <folder> fonttools brotli` and name it in `SITE_ICONS_PYLIB`.
It reads the codepoints from the app's `web/assets/fontawesome/css/all.min.css` and writes the
same bytes on every run.

## Running it

Start `site-web` from `.claude/launch.json`, or run the development server from the
repository root:

```console
$ php -S 127.0.0.1:8861 site/bin/dev-router.php
```

The development server serves the fonts, logos, and favicon from `web/assets/`, and the logo kit
and its guide from `brand/logo/`, with the kit's zip built on each request. It loads the
repository's `vendor/` before it hands a page to `public/index.php`. Opened by a name of this
machine on PHP's development server, a page links to the preset website on port 8862 of the same name. A release tree uses its
own `vendor/` alone.

## Building a release tree

`bin/build-release.php` builds a tree that serves on its own from its `public/` folder, with
its own `vendor/` and the prepared data in `data/site-data.php`. It copies the fonts, logos,
favicon, API description, and logo kit the development server reads from the repository's folders, and
writes the kit's zip from the tracked `brand/logo/kit/` and the guide with PHP's zlib, so a
release needs neither the kit's Python build nor a browser. The zip dates its files with the time
of the commit, so two builds of one commit are the same bytes but for `data/release.json`, which
holds the time of the build.

```console
$ php site/bin/build-release.php --out=site/build/release
```

A release is cut from a clean `master` with every shot present. `--preview` builds a tree
anyway and lists the reasons it is not a release in `data/release.json`. A failing page check,
a broken link, a file a page loads that the tree lacks, or a file naming the repository's
folder refuses both, and a refused tree carries no `data/release.json`. The builder runs
`composer install` in the tree, from `composer.phar` on the PATH or the one `--composer` names.
`--web-root=public_html` names the web root as a host's folder does, which the upload command passes.
The front controller hands `SiteApp` its own folder as the web root, so the website finds its folders
and its screenshots under either name.

`deploy\website.cmd`, the menu that the next section describes, builds any of the three websites as well. It
writes each build into a new folder under `site/build/`, named for the website, the date, and the time, and asks
whether the build is a release or a preview.

## Uploading the websites

`php tools/upload-website.php site` builds tabularr.com, sends it over SSH to a new folder on the host,
checks it there, switches the live website to it in one step, and reads the live website once. `presets`
and `feedback` in place of `site` do the same for the other two websites. Nothing on GitHub uploads a
website, and the command runs on the maintainer's own PC, with Windows' own OpenSSH and the key its
ssh-agent holds.

`deploy\website.cmd`, double-clicked in Explorer, asks which website and what to do, in whole sentences, and
runs the one command of this section or the one before that does it: a build only, a dry run, an upload, `status`,
`check`, or `rollback`. It prints each command before it runs it, so the next time it can be typed by hand, and it
runs every command from the repository root, whatever folder it was opened from. An upload and a rollback wait for
the answer yes and do nothing on any other answer. Before an upload or a release build it shows the checkout's
changed files and its branch, because the builder refuses a release from a checkout with changed files or one that
is not on `master`. Its arguments pass straight through to `deploy\website.ps1`, so from a terminal
`deploy\website.ps1 -Website presets -Action status` does the same without the questions, and `-DryRun` adds
`--dry-run` to an upload command. The menu leaves out `--stage`, `switch`, `probe`, and `runtimes`, which are typed by hand.

### First-time setup

1. Copy `tools/upload-website.example.json` to `.tabularr\website-upload.json` in your user folder, outside
   every checkout, and fill in each website's host, SSH port, user, and folder from hPanel. `--config` or
   `TABULARR_UPLOAD_CONFIG` names another file. It holds no password or key.
2. Add the PC's public key to each Hostinger account under SSH Access, and load the key into the Windows
   ssh-agent. `ssh -p 65002 u123456789@203.0.113.7` from PowerShell must sign in without a password,
   because the command never asks for one.
3. Ask each host which switch it allows. The first command reads and changes nothing. The second makes one
   test link in the web root for a moment and deletes it.

   ```console
   $ php tools/upload-website.php site probe
   $ php tools/upload-website.php site probe --link-test
   ```

   Set `switch` to `symlink` where the link test passes, and to `rename` where it fails. When the request
   for the test link fails on this computer, the line says `Symlink: not known` with curl's reason and
   names no switch. Every command's first line says which file of certificate authorities its requests
   trust: the one `--ca-file=FILE` or `"ca"` in the settings file names, else the one PHP's `curl.cainfo`
   names, else a bundle it finds on this computer, such as Git for Windows' own under `ucrt64` or
   `usr/ssl`. A PHP for Windows with none of them refuses every HTTPS request that way, so name a file
   with `--ca-file=FILE` or `"ca"` then.

A website's folder on Hostinger is `domains/<website>`, and it holds the web root, `public_html`, beside
the tree's other folders. The command keeps each upload in `domains/<website>.uploads/`, named for its time,
version, and commit, such as `20261130T180000Z-0.1.0-beta-1a2b3c4d5`. Its folder setting `uploads` names
another place in the same home folder.

| Switch | What the website folder becomes | The one step |
|---|---|---|
| `symlink` | `public_html` and each other folder of the tree are links into `uploads/live` | `live` is pointed at the new upload by one rename of a new link over it |
| `rename` | The live tree itself | The website folder and the new upload trade places, in one step where the host's Linux has `renameat2`, else by two renames a moment apart |

The first switch moves what the folder held under the tree's names into an upload named `0-before-<time>`,
so a rollback can return to the hand upload. A switch by renames gives each of the two folders its own link to
every folder the host keeps, and leaves what an upload was sent inside it, so the folder before and the upload a
rollback left can both go live again.

### Each upload

```console
$ php tools/upload-website.php site --dry-run
$ php tools/upload-website.php site
```

The dry run prints each step and every remote command without connecting. The upload then does this:

1. For tabularr.com, finds each pinned runtime file a build downloads on this PC, as "The pinned
   runtimes" below says, and stops before anything is built when one is missing. Then runs the website's
   builder into a new folder under the system's temporary folder, and stops when the builder refuses. A
   preset upload then takes the pictures of links, which `--no-pictures` skips.
2. Writes the tree into one archive with the SHA-256 of each file, and sends it to `uploads/.incoming`.
3. On the host, checks the archive's size and hash, unpacks it into its own upload folder, sets every folder
   to 755 and every file to 644, and checks each file against its hash, no file more, and `.htaccess`.
4. For tabularr.com, carries the pinned runtimes, as "The pinned runtimes" below says. The other two
   websites skip this step, so the command prints each step after it one number lower for them.
5. Before the switch, checks the upload again and has the web server's own PHP report its version through
   a file in the live web root that deletes itself. The host must meet the website's floor:
   `site/composer.json` for tabularr.com, `PresetSite\Host\HostCheck::PHP_FLOOR` and
   `FeedbackSite\Host\HostCheck::PHP_FLOOR` for the other two, with their extensions. Where the preset
   website has accounts, and always on the feedback website, the new tree's `bin/check-host.php` must pass too,
   before a switch by links and by renames alike.
   A feedback host without `private/config.json` is refused, because the form would keep nothing.
6. Switches, and deletes the uploads before the live one beyond `keep`, three by default, keeping the one a
   rollback goes back to. The switch makes every link and folder it needs before it moves anything, so a full
   disk refuses it with the live website as it was, and a rename that fails puts back what moved before it.
   It writes down the switch first, so a run the host killed partway is finished by the next run of any
   command, and it reads back which upload is live before it says the switch is done.
7. Reads the live website: the home page over HTTPS with a valid certificate, `http://` leading to
   `https://`, `/.well-known/` let through, hidden names refused, folders outside the web root not served,
   the headers the website sets, with every copy of a header the host repeats, and `/assets/site.css` as
   uploaded. A check whose first request fails on this computer says why in one line and offers no rollback,
   because it learned nothing about the upload. For tabularr.com it also reads
   `/updates.json`, which must be the uploaded file, signed by a release key, and sent with
   `Cache-Control: no-cache`, and the address of each pinned runtime, which must answer 200.

| Command | Does |
|---|---|
| `php tools/upload-website.php site --stage` | Steps 1 to 4, so the upload waits on the host |
| `php tools/upload-website.php site switch` | Steps 5 to 7 for the newest waiting upload, or the one `--to=ID` names |
| `php tools/upload-website.php site runtimes` | Finds the pinned runtimes on this PC, carries them, and reads their addresses, for a pin that moved between two uploads. It builds and switches nothing, so it runs from any branch |
| `php tools/upload-website.php site rollback` | Switches to the upload that was live before the live one, without the PHP check, which reads the live website. The upload it leaves is set aside |
| `php tools/upload-website.php site status` | Lists the uploads on the host, which one is live, the one a rollback goes to, and those set aside |
| `php tools/upload-website.php site check` | Step 7 alone |
| `php tools/upload-website.php site --preview` | Uploads a `--preview` tree, which waits and goes live only by the next command, and says why it is a preview |
| `php tools/upload-website.php presets switch --to=ID --allow-preview` | Steps 5 to 7 for the preview build that `--to` names, for a closed test before the release's tag exists. It says that the build is a preview, and the release's own upload takes its place with a plain `switch` |
| `php tools/upload-website.php site --tree=DIR` | Uploads a tree built before, which must carry its builder's `data/release.json` |

### The pinned runtimes

tabularr.com keeps the two runtime files a build downloads rather than builds, the FrankenPHP zip for
Windows and the macOS runtime this project builds, for every pin `deploy/frankenphp.json` has held. A
build asks for them after FrankenPHP's release and before this project's release, so every commit can
be built whether or not a release was cut, as docs/PACKAGING.md "The Windows and macOS runtime files"
says. Each is at `https://tabularr.com/runtime/<sha256>/<file>`, under its `published_as` name. The
download page, the update feed, and the sitemap name none of them.

The command finds each file of the checkout's pins on this PC by its SHA-256, under its `published_as`
name or the name a build gives it, in `deploy/windows/installer/build-cache`, `deploy/macos/build-cache`,
`deploy/macos/dist`, and the folders the website's `"runtimes"` setting lists, each one folder deep, such
as `"runtimes": ["C:/Users/me/runtimes"]`. A file that is not on this PC stops the run before anything is
built or sent, and names the file and the folders it looked in.

On the host the files live in `uploads/runtime/<sha256>/`, apart from every upload, and each upload's web
root reaches them by a link named `runtime`, so no switch, rollback, or deletion of an upload takes them
away. The command asks the host which files it holds whole, sends only the others, and the host keeps a
file only once its SHA-256 is the pin's. Each run sends a file into `uploads/.incoming` under a name of
its own, so two runs that send one pin at the same time never write into the file the other checks and
keeps, and what a broken send left there is removed by the next send once it has not grown for two
minutes. Nothing deletes a file of an older pin, because an older commit
still builds from it. The files take about 230 MB for each pin.

### What each website keeps on the host

No upload carries or replaces what a website writes on the host. tabularr.com keeps the pinned runtimes,
as the section above says. The preset website keeps `private/`, its
config, log, backups, and exports. The feedback website keeps `state/`, its ledger, and `private/`, its config. Every tree reaches a
kept folder by a link. With `symlink` the folder stays in the website folder. With `rename` it moves once,
at the first switch, to `uploads/kept/`, and the website folder holds a link to it. The databases of the
preset and feedback websites are MariaDB, apart from every folder. Other files in the website folder, such as Hostinger's
own, stay where they are.

### When a step fails

| What it says | What happened | What to do |
|---|---|---|
| The builder refused | Nothing was sent | Fix what the builder names. A release is cut from a clean `master` |
| The archive did not arrive whole | The connection broke or the host's disk is full, and the live website is as it was | Run the command again. It clears what the broken run left. A full disk needs room for the archive and its tree |
| The upload is not whole on the host | A file differs or the connection broke during the check | Run the command again |
| The host runs PHP 8.3, and the website needs 8.4.1 | The upload waits on the host | Choose a newer PHP for the website in hPanel, then run `switch` |
| The host's PHP lacks an extension | The upload waits on the host | Turn it on in hPanel under PHP Configuration, then run `switch` |
| Another upload of this website runs | A run holds the host's lock | Wait. A lock whose run is gone is taken over by the next run |
| The connection broke during the switch | The host finishes a switch it began | Run `status`, which says which upload is live |
| A check of the live website failed | The new upload is live | Run `rollback`, which goes back in one step |
| A pinned runtime file is not on this PC | Nothing was built or sent | Copy the file the line names into a build cache, or add its folder to `"runtimes"` in the settings file |
| A pinned runtime is not served | The file is on the host, and its address answered another status | Run `site runtimes` again, which makes each upload's link to the runtimes. A host whose web server follows no link, as `probe --link-test` shows, cannot serve them |
| The live website could not be read from this computer | The request failed here, and the line gives curl's reason, such as a certificate that PHP could not check | Put right what the line names, such as with `--ca-file=FILE`, then run `check` |
| An upload is a preview build | A switch named a preview without `--allow-preview` | Add `--allow-preview` for a closed test before the release, or switch to a release upload |
| The switch was refused | The host's lines above it say what it did | Run `status`, which says which upload is live |

A rollback sets aside the upload it leaves, so `switch` with no `--to` passes it by and a later rollback never
returns to it. `switch --to=ID` still goes to it. An upload that was live once may hold files the host wrote
into it while it served, such as a log or a certificate's challenge, and a later switch back to it notes them
instead of refusing. Every file it was sent must still match its hash.

With `symlink`, PHP may still answer a page from the upload before for up to two minutes after a switch,
because each PHP process remembers where a path led for `realpath_cache_ttl`, 120 seconds by default. Each
page comes whole from one upload, and the static files are the new ones at once. A switch soon after another
finds the PHP check's file missing for the same reason, so it asks again for up to two minutes.

## Screenshots

A page shows a screenshot as `shot:name`, and a scenario in `shots/` takes it with
`shot("name", …)`, one scenario file per content section. The runner writes each shot in
both themes to `public/shots/`, and `SiteShotsTest` holds the pages, the scenarios, and the
files to each other.

The runner works only against the showcase app. It needs the app's address in
`SITE_SHOTS_URL` and, in `SITE_SHOTS_TOKEN`, a token of that app labeled "Showcase
screenshots" with `system:read`. A privacy gate fails any shot that shows an address, a host
name outside `example` and `example.com` other than TMDB's `api.themoviedb.org`, or a path outside `/media`, and a scenario's `redact` list shows a connection's address
as `sonarr.example` and the like, in a field's text and in its placeholder. The Media Table draws its rows on a canvas, so the gate reads
their text from the table's grid, and a shot of a canvas it cannot read fails. The runner waits up
to 20 seconds for every picture in a shot, an image or a CSS background such as a title header's
backdrop, which can arrive after the page is still, and fails the shot by name when one is still
loading, so no picture goes out with a plain band where art belongs. A scenario that saves a setting for its shot, such as
Library Access set to Read Only, saves it back in its `after` step, so the shots after it see
the showcase as built. A scenario names the library, preset, or file its shot shows in the
address, found by its name in the page's own lists or the table's search, because the table
remembers only what a person picks and the API names a library or a preset by a key rather than
by the id the address takes. Each run works on its own scratch copy of the showcase.

```console
$ npm run shots:gate
$ npm run shots
```

A shot of another service, such as a Discord or ntfy message, comes from that service rather
than the showcase, so no scenario takes it. `shots/service-shots.json` lists each one by
`name`, with the `service` it came from, what it `shows`, the day it was `taken`, and the `text`
its frame showed. An entry may add `until`, the change that makes the shot wrong, such as a new
release of the service that draws the message differently. Each file is cropped to
the message alone, in both themes, with no server, channel, or user name in the frame. A shot of
macOS blacks out anything that names the Mac it was taken on. `site-service-shots.test.js` runs the privacy gate over each
`text`, and `SiteShotsTest` holds the list to the pages and the files as it holds a scenario.
