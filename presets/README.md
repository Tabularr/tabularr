---
covers:
  - presets/src
  - presets/public
  - presets/templates
  - presets/bin
  - presets/database
  - presets/drawer
  - presets/preview
  - presets/library.php
  - src/Web/PresetPreview
  - site/src/View/SiteUrls.php
  - site/src/View/LayoutView.php
  - tests/Unit/Presets
  - tests/Integration/Presets
  - tests/Support/Presets
---

# presets

The preset website, presets.tabularr.com: every template and tag set the app ships, with a preview the app's own
classes draw. To a visitor it is one website with tabularr.com. A host whose operator has written a
config also has accounts, takes presets from people, and shows those the operator approved. It is closed
to everyone but the operator until the operator opens it, ratings, downloads, and reports included. No app package ships this folder.

| Path | Holds |
|---|---|
| `public/` | The web root: the front controller, `.htaccess`, and the preset pages' own stylesheet and script |
| `src/` | The `PresetSite\` classes. `Release` and most of `Preview` build the tree and stay here, `Fetch` reads a backup on the operator's own machine, `Drawer` runs in the drawing process alone, and the rest runs on the host |
| `templates/` | The list, a preset's page, the pages of an account, of a report, and of the review, and a page that says one thing |
| `database/` | One file of SQL for each version of the tables |
| `drawer/` | The autoloader of the process that draws a submitted preset |
| `library.php` | The invented library every preview is drawn over |
| `preview/` | What a preview's frame adds to the app's stylesheets |
| `bin/` | `build.php`, which draws the previews and builds a tree, `check-tree.php`, which renders a built tree, `record-drawing.php` and `check-drawer.php`, which the build runs for the drawing process, and `dev-router.php`, which serves one on this machine. `share-pictures.mjs` takes the pictures of links after a build. `check-host.php`, `hourly.php`, `nightly.php`, and `weekly.php` run on the host, and `fetch-backup.php` on the operator's own machine |

## One website, two hosts

The header, the footer, and the lightbox are `site/templates/layout.php` and `Site\View\LayoutView`,
used as they are. The build copies them and `site.css`, `icons.css`, `theme.js`, `site.js`, the fonts,
the logo, and the favicon from where tabularr.com's own build takes them, so nothing of the shell has
a second copy.

- `Site\View\SiteUrls` answers each link as the page's host links to it: a path on the same host, and
  a whole address on the other. Presets is the one link that leads to this host.
- The Presets link shows on tabularr.com while `presets` in `site/content/releases.yaml` holds this
  host's address, which it always does, because the three websites go live at the same time. The
  end of tabularr.com's search then leads here with the same words. This host always shows it.
- `presets.css` adds rules under `.ps-` alone. `PresetShellTest` compares the header and the footer of
  both hosts, and refuses a rule that reaches the shell.
- `php tools/prepare-release.php verify --hosts` compares the two live hosts, since either can be
  uploaded alone.

The theme is one cookie of the domain, `tabularr-theme`, which `theme.js` reads before the first paint
and writes when the visitor presses the button. No PHP reads or writes it. Another host, such as this
machine, keeps a cookie of its own.

## How a preview is drawn

`App\Web\PresetPreview\PresetPreview` draws a preset as the Media Table does: the same queries over a
database of the current schema, the same style evaluator, and the same cell presenter. It reads no
setting, so a setting the table reads takes its shipped default, and every service counts as
connected.

The app's preset browser draws with the same classes. `StyleSampler` draws a card's styles on a made-up value that meets
each, with no library, and `PresetPreview::count()`, `idsUpTo()`, `page()`, and `pageOf()` draw a preset over a person's own library when they ask, over the rollups and filter sets the Media page keeps, and `idsUpTo()` reads a style from the sets of `StyleMarkedSets` when they answer it. Both leave out the files of a work folder, as the table does.

`CatalogBuilder` writes each template's file with `App\MediaTable\Presets\PresetFile` and draws what
`CatalogBuilder::read()` makes of it. That is the app's own Import: a file of an earlier shape is
converted, and what this version cannot use is refused or named in the app's words. A template that
loses a part stops the build. A file is made with the release that draws it, or with `dev` when the
checkout draws, and the page's Made with says so.

The result is an ordinary table with the app's cell HTML under the app's own stylesheets, which
`PreviewAssets` writes as one file in the layer order of `layout.php`. The real table paints the same
HTML on a canvas from the same stylesheets. The files a preset marks come first. A cell's links are
taken out, because they lead into the app.

The file holds only what a drawing can use, about 130 KB of the app's 357 KB. `UsedRules` keeps a rule
when every class, id, and attribute its selector asks for is one a drawing has, and a custom property
when a kept rule, `frame.css`, or a drawing's own style reads it. The names come from the templates'
drawings, from the drawings of the `DrawingCorpus` that `record-drawing.php` makes, and from every icon
and color of the app's, because a submitted preset can name one that no drawing of the build shows.
`PresetPreviewStylesTest` holds every rule that matches an element of a template's drawing, by the
selector engine of PHP's `Dom\HTMLDocument`, to the file, and holds the file under 145,000 bytes, a tenth
above its size, so a change that keeps rules no drawing uses fails there. A page with previews starts
loading the file with itself, before its first frame asks for it.

A drawing is stored as HTML, and the host answers it from `/preview/<id>/<fingerprint>/<drawing>?theme=`.
The fingerprint is of the preset's drawings as the tree holds them, so the host lets a browser keep the
answer for a year, and a drawing drawn anew, or a release that names the previews' folder anew, has
another address. An address with another fingerprint or none, and a drawing of a preset a person made,
are answered with `no-cache`, and every drawing carries an ETag, so a browser that holds it gets a 304.
It shows in a frame with `sandbox=""` under a policy that runs nothing, so a page view runs none of the
app's code.

## The invented library

`library.php` holds about 40 files with their titles, tracks, and what each service says of them.
Every name in it is made up. A key with no meaning of its own is a column of the row's table, so a
column the app gains needs no code. A value the app works out when it stores a read, as the bitrate
of each video track that the Bitrate column shows, is worked out by the app's own code as the seeder
writes the file, through `App\MediaInfo\VideoBitrate`, and the figures of all of its tracks, such as Container
Overhead, are stored through `App\Core\Database\MediaInfoTrackFigures`. The seeder stamps the version of those rules,
`App\MediaInfo\MediaInfoDerivation::VERSION`, so no value of the preview library waits. Dates are ages in days, counted back from the time of the commit
the tree is built from, so a drawing never shows the minute of its build, and two builds of one commit are
the same bytes but for `data/release.json`, which holds the time of the build.

`PreviewLibraryCoverageTest` holds it to every shipped template: a style marks a value and leaves
one, a filter matches a file and leaves one, and a column of a column preset has a value. A style that
marks every value its columns can hold is listed there with its reason. A new template that fails the
test needs a file, or a value, in `library.php`.

## Tag sets

A tag set is the fourth kind, `Kind::TagSet` as `tag_set`: tags with their groups and looks, and the Auto Tagging rules that fill
them, for the app's Title Tags page rather than its Media Table. The app's `TagSetFileReader` reads one, here as in the app, and
[TITLE_TAG_SYNC.md "Tag sets"](../docs/TITLE_TAG_SYNC.md#tag-sets) holds its shape and what it refuses: a connection, a link, a send, a
safety policy, a rule that is on, and a library or one of its folders.

- The build reads the sets of `web/assets/templates/tag_set` of the app that draws. An app before tag sets has none, so its tree
  lists no tag set, offers no Tag Sets in the list, and its drawing process refuses a sent one with `Drawer::NO_TAG_SETS`.
- `App\Web\PresetPreview\TagSetPreview` runs each rule over the invented library through the app's own rule matcher, and
  `PreviewFrames::drawTagSet()` draws a table of each rule with the tags it gives and the invented titles it tags, and a card of the tags.
  `matches` counts the titles one rule or more tags, `marks` is how tall the table is, and `empty` names the rules that tag none.
- `PresetFacts::ofTagSet()` gives the page its tags with their groups and its rules with the tags they give. A tag set takes the
  categories of every kind, because its rules can read anything a preset can.
- `SiteRules::tagSetProblems()` holds every text, icon, and color of a set to the site's rules, as of any other preset.
- A preset's page names the Title Tags page's own controls, which `PresetGuideTest` holds to the app's views.
- `PreviewLibraryCoverageTest` holds every rule of a set that comes with the app to tag an invented title and leave one. A title of
  `library.php` can name a `folder` of its own under the root, as an anime series often has.

## Accounts

`private/config.json`, beside the web root, turns accounts on. It is the operator's, and an upload leaves
the folder alone. Without it every path below is not found, no page shows a bar or a link to sign in,
and nothing opens a database.

| Setting | Holds |
|---|---|
| `url` | The site's own address, which every form must come from |
| `open` | `false` lets the operator alone sign in, and shows the sign-in nowhere. Going back to `false` signs everyone else out |
| `operator_github_id` | The operator's numeric GitHub id. It is never read from the database |
| `database` | `host`, `name`, `user`, and `password` of the site's own user |
| `github` | `client_id`, `client_secret`, and `webhook_secret` of the GitHub App |
| `mail` | `password`, the password of the mailbox noreply@tabularr.com that the mail to the reviewer is sent through. It may stay empty, and then no mail goes and the host check fails on it |

An empty file `private/READ-ONLY` stops every change, and the connection tells MariaDB so. An empty
file `private/NO-SIGN-IN` signs nobody in and counts nobody as signed in. `private/log/` holds what
went wrong, for three months, without a token, a session, an address, or anything typed.

### Signing in

`SignIn` uses the web flow of a GitHub App with PKCE. `SignInAttempts` gives each sign-in a state that
counts once, in the browser that started it, for ten minutes. The verifier is made from the browser's
own cookie and the state, so it is stored nowhere. `GitHub` asks with the token once and then ends
it, whatever the answer was, and no table, file, or log holds one. A GitHub App whose user tokens
expire, which is GitHub's default for a new App, also gives a refresh token, which revoking the access
token alone leaves counting for six months, so the sign-in deletes the account's grant of the App,
which ends both, and GitHub asks the person to allow the App again at their next sign-in. With
"Expire user authorization tokens" turned off in the App's settings, GitHub gives no refresh token, the
sign-in revokes the access token alone, and the grant stays. A grant GitHub does not delete is written
to the log, and the access token is then revoked alone.

- A session is a random value in a `__Host-` cookie, and the table holds its hash. It lasts 30 days,
  and the operator's 12 hours.
- A change is a POST whose `Origin` is the site's own and whose form carries the session's token.
- GitHub's message that a person took their permission back ends that person's sessions. It counts only
  with the App's signature. A session that began in the two minutes before the message stays, because
  the sign-in's own deletion of the grant may bring the same message seconds after the session began.
- The sign-in page alone may send a form to github.com, because a browser holds the redirect to its
  policy.
- `Limits` counts by address and by account. Both are scrambled with a random key of the day, and the
  next day's first count deletes the key. The hourly job deletes the counts whose time is over, and the
  key when nobody counted. `Address` counts an IPv6 address as its network, and for a report and a counted
  download as the widest network one customer is given.
- An address may ask for 120 pages a minute, which `PresetApp` counts before anything else. A drawing is a
  part of a page and is not counted. GitHub's signed message is not either.
- Every answer tells the browser to ask over HTTPS alone for a year, and so do the answers Apache
  makes itself, such as the redirect that adds a slash to a folder and the refusal of a hidden name.
  Apache refuses an address with an encoded slash before it reads `.htaccess`, so that 404 does not.
  On Hostinger, whose web server is LiteSpeed, that address reaches the website and carries every header,
  but LiteSpeed refuses `/.htaccess` itself before it reads the file, so that 403 carries no security
  header, and it holds nothing.
- On Hostinger every answer PHP makes carries a second `Content-Security-Policy: upgrade-insecure-requests`,
  which LiteSpeed adds after the website's own policy, and Hostinger's redirect from `http://` carries only
  that one. A browser enforces both policies, and the second only asks it to fetch over HTTPS what a page
  names by `http://`, so nothing breaks. The upload command's live check passes the website's own policy
  beside it with a note.
- A database that does not answer takes the account pages and the presets people made away, and leaves
  Tabularr's own.

What is kept is on the sign-in page, in the export, and in `account.php`, and a table with a column
that names a person is in the export. `AccountsOverMariaDbTest` holds that.

### The database

MariaDB 11.8.9 or later, the server Hostinger's shared plans run, with a user that has `SELECT`, `INSERT`, `UPDATE`, and `DELETE` and cannot change a table. Hostinger's own read and write grant adds `DELETE HISTORY` and `SHOW CREATE ROUTINE`, which hPanel cannot take away, and the check takes both, because neither changes a table. A
file of `database/` is run by hand, once, by a user that can, before the code that needs it goes up.
`Schema::VERSION` is the version the code needs, and the tables are of the highest version whose files all ran, so a file
that stopped is named until it is run again. `005`, `007`, `008`, and `009` finish a run that stopped when they run again, and a run after a whole one
changes nothing and ends without an error. Each connection turns autocommit on, because a server may start one without it, and
turns `innodb_snapshot_isolation` off on MariaDB 11.6.2 and later, so a locking read sees the newest row as the code expects rather
than failing with error 1020. `bin/check-host.php` prints the server's `SELECT VERSION()` and
names the server and its version. It refuses MySQL and a MariaDB older than `HostCheck::MARIADB_FLOOR`, the version the
tests ran on and the host's own. It says what is missing on a
host, and which privilege is one too many, and has a preset drawn. It signs in to the mailbox and sends nothing, and fails
while `mail.password` is empty with a sentence that names the key, so an upload waits until it is filled. Three cron jobs
run beside it.

| Job | Does |
|---|---|
| `bin/hourly.php` | Deletes counts whose time is over, mails the reviewer, and has presets drawn by a new release |
| `bin/nightly.php` | Deletes what is kept no longer, counts the ratings again, lists their bursts, and dumps the database |
| `bin/weekly.php` | Exports every public preset that people made |

## Submitting

A person pastes a preset at `/submit`. `SubmitPages` has it checked and drawn, and keeps it as that
person's draft for a day. The page then shows the checks, the drawings in both themes, and the form that
sends it. What is sent waits, and only its author and the reviewer see it. Nothing anyone sends is a file
on the host, and `SubmittingOverMariaDbTest` holds that.

- The form carries the mark of the draft its page showed, so no other is sent.
- A draft and a preset that waits are read by their author alone. Their drawings answer with the
  previews' own policy, in a frame with `sandbox=""`, and the policy sandboxes one opened on its own too.
- 30 checks in an hour, three presets sent in a day, five that wait, and one that waits for a GitHub
  account younger than 30 days. The same config is taken once from a person, and again once it was refused.
  The form says the day's limit and the waiting one above Send for approval, from the numbers the refusals use,
  and once the person sent a preset that day, how many more can go before midnight UTC.
- A new version names the author's own public preset it replaces, which stays until the new one is
  approved. One version of a preset waits at a time.
- `About` holds what the form says, and `private/words.txt` the operator's own words no text may hold, one
  for each line. A word counts however it is written: `TextRules::skeleton()` compares what a text looks like.

### The drawing process

`public/draw.php` is a second entry script, which never reads the config and opens no database but the
invented library, read only. The site asks it over its own address, as the host may run no command for it.
`DrawSeal` seals the request with a key of its own, which the site makes the first time, for 60 seconds.
It has 64 MB and five seconds, `DrawClient` waits eight, and two presets are drawn at once, one for each person.
The process opens its own files, the key, and the log, and PHP refuses it every other file of the host. A preset whose file is
more than 63 KB as Export writes it is refused, so that a later release can draw what is kept.

`Drawer` reads the text with `PresetFileReader`, which is the app's Import and the one door to the app's
classes. `SiteRules` then refuses more than Import does: a part Import would leave out, an icon that does
not come with the app, a color that is none of the app's and no HEX value of three or six digits, and a
text `TextRules` refuses, wherever the config holds it. What is drawn is the config Import keeps, and the file that is stored is written
from it.

A rule on Library names the library, and a file holds that name alone. The site has no libraries, so it
keeps the name, shows it in the rule's words, and draws the files of an invented library of that name, or
none. It refuses a row id and a config key, and `TextRules` reads a name as any other value.

The folder `drawer/` of a tree holds the library as `preview.db`, the names of the app's icons, and of the
app's classes those a drawing loads. `record-drawing.php` finds them by drawing the `DrawingCorpus`, which
uses everything a preset can hold, with no package loaded. `check-drawer.php` then draws every template
with the tree alone and compares each drawing with the build's. A class a later preset needs and the host
lacks refuses that preset, and the log says so. `OwnPresetsDrawOnTheHostTest` builds such a folder and runs
`check-drawer.php` over every template that comes with Tabularr, so the merge gate refuses a template or a class
that needs a class the `DrawingCorpus` never loads, before a build would.

A stored drawing holds `Catalog::ASSETS_MARK` in place of the folder of the previews' files, because a
release names that folder anew.

## Reviewing

`/review` is the operator's alone. Who that is stands in the config, so no change of the database makes a
reviewer, and to anyone else who is signed in the pages are not found. `Reviews` takes each decision in one
transaction with its line of the log.

| Decision | What it does |
|---|---|
| Approve | The version becomes the preset's public one, with the name, the words, and the category as the reviewer left them. The checks of submitting hold for an edit. The older one stays as a download |
| Refuse | A reason and a note, which the author reads under `/yours`. The drawings are deleted |
| Remove | Every version goes, public, older, and waiting. The author reads the reason |
| Block | The account sends and checks nothing more, and what it has waiting is refused. The block is kept by GitHub's number and outlives the account |

- A form that decides carries the mark of the version its page showed, so nothing else is decided.
- People, then presets, then versions, then `totals` are locked, and what decides is read once they are.
  `Database::together()` does the work again when another request was in its way. `RacesOverMariaDbTest` holds both.
- Removing and blocking ask for a sign-in that is at most 15 minutes old.
- `Revealed` writes a hidden character of a stranger's text, and a letter outside the Latin alphabet, as its number.
  `FileWords` lists every text of the file, and `LineDiff` what differs from the public version.
- The log is kept for two years. A decision about a deleted account names nobody.
- A removed preset loses its ratings and its downloads, and its open reports are upheld. The third preset of an
  account that is removed so blocks the account, and the page that asks says it before.
- A person who deletes their account takes their public presets along or leaves them behind, by a former user.
- `WaitingMail` mails presets@tabularr.com at most once in an hour when a preset or a collection newly waits or a preset is
  reported, and once a week while anything does. A collection is new when it came after the last mail. It holds no word a
  stranger typed. It goes through Hostinger's mail server, `smtp.hostinger.com` on port 465 over TLS, signed in as the
  mailbox noreply@tabularr.com with `mail.password` from the config, and that address is the sender in the envelope and
  in From, so Hostinger signs it with tabularr.com's DKIM key and it passes DMARC. `Site\Mail\Mailbox` sends it, as it
  sends the feedback website's notice, and a mail the server did not take is written to the log with the server's
  answer. tabularr.com's DMARC record stays at `p=none` until the source of one mail shows `dkim=pass` and `dmarc=pass`.

`PublicPresets` reads what everyone sees: each preset's public version, in a list of its own apart from Tabularr's own
and under the same kind of address. A browser asks for each again, because one can be taken down.

## The list

The list is two lists, never mixed in one page or one order: From people, which a visitor lands on, and Tabularr's own,
at `?from=tabularr`. Where the website shows nothing people made, because it is closed to the visitor or has no config,
Tabularr's own is the only list and no tab shows.

- People's list sorts by Best rated, its own order, Most downloaded, Newest, Recently updated, Name, and Category, and
  narrows by kind, Rating, Updated, Works with, and category. Each card has the author, linked to their page, gold stars,
  downloads, and when it was updated. On the day nothing is shared yet it invites a visitor to send the first.
- Tabularr's own sorts by name or category alone and narrows by kind and category. Its cards have no stars, downloads,
  or date, and its pages say where each one is in the app.
- Rating is four stars and up, three stars and up, or not rated yet, which is under five ratings. Updated is this week
  or this month. Each count is taken with the other choices, and a chip above the list takes a choice away again.
- On a phone the choices fold behind one Filters button, which says what is chosen. Without the script they stay open.

MariaDB looks for the words of a search, so no page reads the texts of every preset. The list reads a few columns of
each that matches, counts and sorts them, and reads the cards of the page shown alone. With 5,000 presets a page takes 26 ms and
9 MB on a guest of one core and 640 MB, 2026-11-25. `Sort` holds the orders. Works with leaves out what the release shown does not
take whole.

`/by/<login>` is an author's page: everything one person shared, how many presets, downloads, and ratings that show, and the
month they began, in the order Best rated, Newest, or Name. The login is plain text, and the page never links away. GitHub
logins ignore case, so the address finds a login in any case and leads, with a redirect that is not a lasting one, to the
address with the login as GitHub writes it, which keeps one address for each page.

GitHub gives a login that was given up to another account, and the website keeps the login an account last signed in with,
so two accounts can share one, in the same case or another. The one that signed in last holds it, `People::HOLDS_FIRST`: the
page is that account's, and every card, preset page, file, export, and list for the app says "by a former user", with no
link, for the other one, `People::SHOWN_LOGIN`. Once that account signs in again with a login of its own, it is named again.

## Ratings and downloads

Only a preset a person made has ratings and downloads. Tabularr's own have no stars, no download count, and no rating form
anywhere, and `database/006-tabularrs-own-unrated.sql` drops what the website held of them once. Their reports stay.

A download is a file or Copy, counted once a day for a person, or for an address when nobody is signed in. `Downloads`
counts none of a program that names itself a crawler, of another site's page, or of a `HEAD`, and a file is handed
out whether or not it can be counted. What a signed in person took is remembered, so that they can rate it.

**I Use This in Tabularr.** A person who saved a preset in the app has no download here, so the rating box offers I Use This
in Tabularr to a signed in person whom that alone keeps from rating. A POST to `/used/<id>` remembers it as a download of
theirs would be, counts no download, since the app counted its save, and opens the stars. Only the first for each preset
counts toward the 60 a day, because a person who took the preset or said so before can rate it already, and the person's
row is locked while it is counted, so two sent at once count once. The app's Rate it adds
`?from=tabularr`, and the box then says that the visitor came from Tabularr. The website learns nothing else.

What keeps ratings from coming in a flood is what keeps them from Copy: a sign-in with GitHub, an account of 30 days, one
rating for each account and preset, not of one's own preset, 60 ratings and 60 I Use This in a day for an account, `Bursts`,
and `Voids`.

- One to five stars, one rating for each account and preset, which can be changed and taken back. Not of one's own
  preset, not from a GitHub account younger than 30 days, not from a blocked account, and 60 in a day.
- Nothing shows under five ratings. `Score` weighs a preset's ratings against ten of the site's mean, and a preset whose
  ratings do not show stands at that mean.
- `totals` holds the sums. What changes a rating counts its preset again in the same transaction, and the night counts all.
- `Bursts` lists ratings that look as if they were made together: eight of one preset in an hour, five by accounts GitHub made
  in one week, and three accounts with three or more presets of one author and little else. The reviewer reads them under Ratings.
- `Voids` stops counting an account's ratings. It is kept by GitHub's number and outlives the account, the person reads it on
  their account page, and it can be taken back.

A rating, a download, and a report name any preset by its id, Tabularr's own included, which are in no table. The
column `community` holds the id of one a person made, so that its end takes the rows along.

## Collections

A collection is a named set of public presets, two to 24, by an author or by the project, which a person looks over before it
shows. `Collections` keeps them in `collections` and `collection_presets`, from `database/007-collections.sql`.

- A signed in person sends one at `/collections/new`: a name and what it is for, under a preset's rules for words, and the
  presets by their addresses or ids, one on a line, theirs, anyone's, and Tabularr's own. Three wait at once for a person,
  and three are sent in a day. The page lists the person's own with where each stands and the reviewer's reason, and
  deletes one.
- The operator approves or refuses each under Collections in the review, and takes one down with a reason. The log keeps
  each decision. The operator's own form has By the project, which shows at once, by Tabularr.
- `/collections` lists those that show, and the three newest stand above people's list as a visitor lands on it.
- `/c/<id>/<name>` shows a collection with the presets of it that are still public, in its order. A preset that is taken
  down or hidden leaves it, and its end deletes its row.
- A collection left with fewer than two presets that show is hidden from every page, the review's list of what shows, and
  the list for the app, and its page and `/api/2/collections/<id>.json` answer 404. Its rows are kept, so it shows again
  when one of its presets comes back. Its author sees it in the list of their own at `/collections/new`, which says that
  it is hidden while fewer than two of its presets are public.
- Copy All for import gives one file: `{"version": 1, "collection": {"id", "name", "by", "url"}, "presets": [each file as
  Copy for import gives it]}`. Send All to My Tabularr opens `<address>/presets/import/collection/<id>`, where the app asks
  `/api/2/collections/<id>.json` for them and shows one review for the set.
- A block refuses the account's collections that wait, as it does its presets, and a block that removes takes down those
  that show. Deleting an account deletes its collections. The project's stay.

## Sharing from the app

Share… in Tabularr opens `/submit#share=<data>`, where the data is the base64url of the JSON
`{"v": 1, "file": "<the preset file's text>", "description", "category", "license", "words"}`. No browser sends what follows
the `#`. `presets.js` keeps it in that tab's `sessionStorage` as `ps-share`, which outlives the sign-in with GitHub, takes it
off the address, puts the file into the box and the rest into the form once the preset was checked, and says From your
Tabularr. Nothing is sent before Send for approval, which empties the storage. Anyone can build such a link, so the form
says where the text came from, and sending still needs the person's own sign-in and click.

## Send to My Tabularr

A preset a person made has Send to My Tabularr beside Copy and Download. It asks once for the address of the visitor's own
Tabularr, keeps it in that browser's `localStorage` as `tabularr-address`, and opens `<address>/presets/import/<id>` in a
new tab, where the app asks the website for that preset itself and shows its review before anything is saved. An app with
Online Presets off asks the person before it asks the website. Forget this
address deletes it. No request of the website carries the address: the promise is `presets.js`'s, not the browser's.

## The author in a file

Copy and Download give a preset's file through `Catalog\GivenFile`, which adds `source` to it: the preset's id, its author, its license,
its version, and that it is not changed. The app reads it on Import.

- It is added when the file is given and stored in none, so a deleted account's preset says "a former user" from then on. An older
  version's file names its own version and license. Tabularr's own name Tabularr and AGPL-3.0-or-later.
- The app's API does not add it, because it answers the same beside the file.
- A file that is sent with a `source` is stored without it. Who it says made it is in the version's facts, as `said_by` and
  `said_license`, shown in quotation marks to the sender and the reviewer and nowhere else. The sender is the author.

## The API for the app

Tabularr asks the addresses below, which `Api\PublicApi` answers. The `version` of the JSON is the shape's, which is 2,
and the app refuses a later one. Every other address under `/api/`, such as one of version 1 or `/api/2/index/1.json`,
answers 404 to every method, and so do `/api` without its slash and an address under `/API/` in another case or with its
slash written as `%2F`. No cache may keep an answer, the 405 to a method an address does not take included.

| Address | Holds |
|---|---|
| `/api/2/index.json` | The first part of the list: each preset people made with its file and its standing, the addresses of the later parts, and the collections |
| `/api/2/index/<n>.json?list=<mark>` | A later part, from 2 to 999, while the list is still the one its mark names |
| `/api/2/presets/<id>.json` | One preset with its file, as the list names it. One of Tabularr's own has `"own": true` and no standing |
| `/api/2/presets/<id>/saved` | Nothing. A POST says that an app saved the preset |
| `/api/2/collections/<id>.json` | One collection with each of its presets that still show, with their files |

An entry of version 2's list:

```json
{"id": "1d0a7c4e", "kind": "style", "name": "Cinema HDR", "category": "Video", "description": "…", "words": "…",
 "author": "okapi-example on GitHub", "login": "okapi-example", "license": "CC BY 4.0", "number": 3,
 "made_with": "Tabularr 0.1.0-beta", "published": "2026-09-26", "updated": "2026-11-22",
 "note": "Adds HDR Vivid, and HLG gets a border.", "rating": {"count": 38, "average": 4.7, "order": 4.5213},
 "saves": 298, "downloads": 412, "collections": [], "file": "{ …the preset's own JSON… }"}
```

- The list holds the latest 2,500 presets people made, by when their public version was approved. Tabularr's own are not in
  it, since the app holds them.
- The first part's `collections` holds the 200 newest collections that show: each one's id, name, description, author,
  login, the ids of its presets, and its address. An entry's `collections` holds those of them it is in, newest first, and
  a preset is the same entry alone and in a collection's answer.
- `published` is the day the preset was first approved, `updated` the day of its public version, and `note` what that version
  changed in its author's words, or empty. `login` is empty when the account is gone, and `author` then says a former user.
- `average` is left out under five ratings. `order` is the weighted score the list's Best rated sorts by, so the app's order
  is the website's.
- `saves` counts the apps that saved it and `downloads` the website's Copy and Download. Each is counted once a day for an
  address or a person, and neither counts the other.
- A part holds what `ListParts` reckons at most 6 MiB, each file counted twice and the rest of an entry 6 KB, so that its JSON
  stays under the 8 MiB an app reads. It holds at most 49,000 of `[` and `{`, those of the files and texts included, because
  an app refuses an answer with more than 50,000. The first part reckons its collections too. A preset with more brackets than
  a part holds is left out, since no app could read it. Each version keeps the length of its file and the brackets of its file
  and texts in the columns `size` and `brackets`, which its approval writes, so a request for a part reads two numbers of each
  listed preset and none of its files. A version that holds a size of 0 was approved by the code that wrote neither number,
  after `009` ran and before the upload, and its numbers are read from its file and texts, as `009` counts them.
- An app fetches the parts the first names together. A part of a list that changed since, by a preset that came, went, or has
  a new version, or by a collection of the first part, answers 409 and the app asks for the whole list again. Each part reads
  its mark and its presets at one moment of the database, so a version approved while a part is read is in none of that
  list's parts, and a later part asked for under that list's mark answers 409. A collection and one preset are read at one
  moment the same way. `Database::snapshot()` asks for REPEATABLE READ for those reads alone, because MariaDB keeps a
  consistent snapshot at no other level, and a host's own settings can make READ COMMITTED every connection's default. An address of a part without its mark answers 404. No request names one preset unless a person asked for it by its link, so the website
  never learns what someone looked at in the app.
- The API compresses an answer with gzip when the app takes it so, unless PHP's `zlib.output_compression` compresses what
  the script prints, which would pack it twice.
- Every answer holds what is public and no more. While the website is closed they hold nothing people made, to the operator
  too, and the list is empty.
- No cookie is read and none is set, and no other website's page may read an answer.
- A request counts as a page against 120 a minute. Looking at a preset is no download and no save.
- A database that does not answer is a 503, so that an app does not take an empty list for the whole of it.

### What the app reads beyond the list

The app's import, update, share, and collection flows read these from the website, and
[docs/PRESET_TEMPLATES.md](../docs/PRESET_TEMPLATES.md) has the app's side of each.

| The website gives | The app does with it |
|---|---|
| `updated` (`YYYY-MM-DD`), `note`, and `file` of an entry in the list | Says that a saved preset has a newer version, with the author's note, and reviews it without asking for the preset again |
| `/api/2/collections/<id>.json`, with `collection` (`id`, `name`, `description`, `author`, `login`, `presets`, `url`) and `presets`, each an entry of the list with its `file` | Reviews a collection's link and Send All whole, without a version, which a collection has none of |
| Copy All's text, `{"version": 1, "collection": {...}, "presets": [<preset file>, ...]}` | Reviews the pasted collection whole |
| `/p/<id>` and `/c/<id>` with or without the name after them | Takes the id of a pasted link and nothing else |
| Send to My Tabularr opening `<address>/presets/import/<id>`, and Send All `<address>/presets/import/collection/<id>` | Opens the review, and saves nothing before the person's Save |
| `kind` `tag_set` | Hands a sent tag set to the Title Tags page's own review |

- The app opens `/p/<id>?from=tabularr` from a saved preset's *Rate It*, where *I Use This in Tabularr* belongs.
- *Share…* in the app opens `/submit#share=<data>`, as [Sharing from the app](#sharing-from-the-app) says, with `license`
  `CC0-1.0` or `CC-BY-4.0`. The form fills itself from it and says that the text came from Tabularr, and nothing is sent before
  the person's own Send.

## Reports

Anyone reports a preset, without an account, for one of six reasons, with a text and an email address if they like. Five in a
day are taken from one address. `Reports` hides a preset a person made once three different people have reported it and until the
reviewer closes the reports, and never one the reviewer marked as fine. Who is different is told by the address, of IPv6 by the widest network one
customer is given, scrambled with a random key of that preset. The scrambled address and the email address go when the report
is closed, and the key with the preset's last open report. A report of one of Tabularr's own hides nothing.

## The backup and the export

`Dump` writes the database as SQL into `private/backup`, above the web root, each night, and keeps 14. It is written by
PHP over one consistent moment, row by row, because a host may run no program. It leaves out sessions, sign-ins, drafts, the counts of the limits, scrambled addresses, and
every key. A website that is read only makes none, so a repair does not push the good ones out.

```console
$ php presets/bin/fetch-backup.php --host=u123456789@203.0.113.7 --to=/a/folder
```

`Fetcher` gets the newest dump and the newest export over SSH on the operator's own machine, and `OpenedDump` reads every row
into a database in memory: the dump has its end, as many rows as it says, what belongs together, and every preset's file as
JSON. A dump that fails is not kept, and one of more than two days fails the fetch. Copies of 28 days are deleted, but for the newest.

What the host sends is taken as a stranger's. `Program` ends an answer that is longer than what was asked for, `OpenedDump` reads a
limited amount of a compressed file and only the statements the site itself writes, a name of a day that has not come is passed over,
and nothing of the host's reaches the terminal but plain letters. Of an export the list is fetched, and then each file it names,
which is made here under that name and held to its size and its hash.

`WeeklyExport` writes every public preset that is not hidden into `private/export` as its author's file, with a list of the authors and the
licenses, and keeps four weeks.

## What is kept

`site/content/manual/reference/website-privacy.md` says what both hosts keep, why, and until when, and the footer, the sign-in, the account, and the report link
to it. `PresetPrivacyTest` holds each row to the test of its end, and a table of the database that is on no row fails
`CommunityOverMariaDbTest`.

## Links

A preset's page has a title, a description, and a picture for another website to show. `bin/share-pictures.mjs` takes one of each of Tabularr's own and one for each kind, with Chrome, after the build. A tree without
them works, and its links show none.

### A new release

An upload brings another release, whose classes draw what is sent from then on. The site still shows the
presets people made as the release before took them. `Redrawing` has each drawn by the new one, and keeps
whether it is the same, loses something, is refused, or could not be drawn. The review's New release page lists
what changes, and the switch there shows the new previews. A preset that loses something says so on its page and to
its author. No preset is changed or deleted, and a download stays its author's file. `ShownRelease` holds
which release is shown.

### The database's tests

Nothing stands in for MariaDB, so `tests/Integration/Presets` is skipped without one. They ran on MariaDB 11.8.9, and a
MySQL is no stand-in: each takes SQL the other refuses. `WebsiteSqlTest` refuses the kinds of MySQL's own SQL that
were found, and runs without a database. Name a database whose tables may be dropped, with the site's user
and one that may change tables:

```console
$ export PRESET_SITE_TEST_DATABASE='{"host":"…","name":"…","user":"…","password":"…","admin_user":"…","admin_password":"…"}'
$ php -d extension=pdo_mysql vendor/bin/phpunit tests/Integration/Presets
```

Run these tests when you change `src/Accounts`, `src/Api`, `src/Backup`, `src/Community`, `src/Database`, `src/Mail`, `src/Ratings`,
`src/Releases`, `src/Reports`, `src/Reviews`, `src/Submissions`, or a file of SQL. `GitHubStub` answers as GitHub's
documentation says GitHub does, for these tests and for a test server that serves it under GitHub's names.

## Addresses

| URL | Page |
|---|---|
| `/` | The list. It reads `q`, `from`, `kind`, `category`, `rating`, `updated`, `works`, `sort`, and `page`, so each list has an address and works without JavaScript |
| `/by/<login>` | Everything one person shared |
| `/collections`, `/collections/new`, `/collections/delete/<id>`, `/c/<id>/<name>` | Every collection, sending one, deleting one's own, and one collection |
| `/review/collections`, `/review/collections/<id>/approve`, `refuse`, `remove` | The review of collections |
| `/p/<id>/<name>` | A preset. The id comes from the template's kind and file name and is what counts. A missing or older name leads to the current one |
| `/p/<id>/<file>.json` | The preset as the app's own Export writes it |
| `/p/<id>/<number>.json` | An approved version of a preset a person made |
| `/preview/<id>/<fingerprint>/table`, `card`, `marks` | A preset's drawings, in the theme `?theme=` names, kept for a year. Without the fingerprint they are asked for again each time |
| `/sign-in`, `/sign-in/callback`, `/sign-out` | Signing in and out. GitHub leads back to the callback |
| `/account`, `/account/export.json`, `/account/delete` | What is kept of a person, as a page and as a file, and its end |
| `/github/webhook` | GitHub's own messages |
| `/submit`, `/submit/send`, `/submit/discard`, `/draft/<drawing>` | Preparing a preset, sending it, and deleting it. A draft's drawing in the theme `?theme=` names |
| `/yours`, `/yours/<id>`, `/yours/<id>/<number>`, with a drawing or the file below, `/yours/<id>/withdraw`, `/yours/<id>/delete` | A person's own presets and their versions |
| `/review`, `/review/public`, `/review/refused`, `/review/removed`, `/review/people`, `/review/release`, `/review/log` | The review's lists |
| `/review/<id>/<number>`, with a drawing, `approve`, or `refuse` below, `/review/<id>/remove`, `/review/people/<number>`, `block`, `unblock` | One version, one person, and the decisions |
| `/review/reports`, `/review/reports/<id>/dismiss`, `not-fine`, `/review/ratings`, `/review/people/<number>/void`, `unvoid` | The reports, the bursts of ratings, and the decisions about them |
| `/rate/<id>`, `/copied/<id>`, `/used/<id>`, `/report/<id>` | Rating a preset, counting a copy, I Use This in Tabularr, and reporting one |
| `/rules` | What a preset may hold |
| `/api/2/index.json`, `/api/2/index/<n>.json`, `/api/2/presets/<id>.json`, `/api/2/presets/<id>/saved`, `/api/2/collections/<id>.json` | The list in parts, one preset, that one was saved, and one collection, for the app's preset browser |
| `/draw.php` | The drawing process, for the site's own request alone |
| `/assets/…`, `/preview-assets/<hash>/…` | Static files. The previews' own folder changes its name with its bytes, so its `.htaccess` keeps it for a year |

A preset's page names the app's own buttons under How to use it, and `PresetGuideTest` holds each name
to the app's views. The text follows site/README.md "Prose on the site".

## Running it

```console
$ php presets/bin/build.php --preview --out=presets/build/preview
$ php -S 127.0.0.1:8862 presets/bin/dev-router.php
```

`presets-web` in `.claude/launch.json` starts the second command. `PRESET_TREE` names another built
tree. Start `site-web` beside it on its own port, 8861, and the links between the two stay on this
machine. A changed template or preview needs the first command again, in an empty folder.

## Building a release tree

```console
$ php presets/bin/build.php --out=presets/build/release
```

The build draws every preview and writes a tree that serves on its own from `public/`, with no package
and no Composer. `--web-root=public_html` names that folder as a host does. It is cut from a clean `master`, and the app of the release that
`site/content/releases.yaml` names draws the previews: the build takes `src/` and `web/assets/` from
the release's tag, so a preset that landed since waits for the next release. `--preview` draws with
the checkout instead, says so on every page, and lists in `data/release.json` why it is no release. A warning of the
app's, a page that does not render with the tree's own classes, a link that lands on neither host, a
missing file, or a file naming the repository's folder refuses both, and a refused tree carries no
`data/release.json`.

```console
$ node presets/bin/share-pictures.mjs presets/build/release
```

This takes the pictures of links into the tree, about four minutes and 16 MB.

PHP 8.4.1 or later runs it, `HostCheck::PHP_FLOOR`. The presets ask for no extension, and accounts for
`curl`, `intl`, `mbstring`, `openssl`, `pdo_mysql`, and `zlib`, `HostCheck::EXTENSIONS`.

## Uploading the websites

```console
$ php tools/upload-website.php presets
```

The command builds the tree with `--web-root=public_html`, takes the pictures of links, sends the tree to a
new folder beside the live one on the preset website's own hosting account, checks it there, and switches to
it in one step. [site/README.md](../site/README.md#uploading-the-websites) describes each step, the setup,
and what to do when one fails.

- `private/` stays on the host and no upload carries it. Every upload reaches it by a link, so the config,
  the log, the backups, the exports, and the switch files `READ-ONLY` and `NO-SIGN-IN` are the same before
  and after a switch. `fetch-backup.php` and the cron jobs keep their paths, because
  `domains/presets.tabularr.com/bin` leads to the live upload.
- Where `private/config.json` is there, the new tree's `bin/check-host.php` runs before the switch, by links or by
  renames, and a FAIL line stops it. The upload names the live website's folder, `php bin/check-host.php FOLDER`, because that
  folder holds `private/` before the first switch by renames too. Run a new file of `database/` first, as [The database](#the-database) says.
- `--no-pictures` uploads a tree without the pictures of links, which works, and links show none.
- Until the release's own tag exists, the build refuses a release tree, because the tag's Tabularr draws the
  previews. For a closed test before the release, `php tools/upload-website.php presets --preview` uploads a
  preview tree that waits on the host, and `php tools/upload-website.php presets switch --to=ID --allow-preview`
  puts it live, saying that it is a preview build. The release's own upload takes its place later with a plain
  `switch`.
