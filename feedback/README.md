---
covers:
  - feedback/src
  - feedback/public
  - feedback/templates
  - feedback/bin
  - feedback/database
  - site/src/View/SiteUrls.php
  - src/Web/Presenters/FeedbackLink.php
  - tests/Unit/Feedback
  - tests/Integration/Feedback
  - tests/Support/Feedback
---

# feedback

The feedback website, feedback.tabularr.com: one form, and the receiver that keeps what it sends in its
own MariaDB database until the operator reads it on the Inbox. To a visitor it is one website with
tabularr.com, with no account, cookie of its own, or upload, and no app package ships this folder.

| Path | Holds |
|---|---|
| `public/` | The web root: the front controller, `.htaccess`, `.user.ini`, and the form's own stylesheet and script |
| `src/` | The `FeedbackSite\` classes. `Release` and `Dev` stay here, and no built tree carries them |
| `templates/` | The form, and the page that holds no form |
| `database/` | One file of SQL for each version of the tables |
| `bin/` | `build.php`, which builds a tree, and `dev-router.php`, which serves one on this machine. `check-host.php`, `hourly.php`, and `nightly.php` run on the host |
| `build/` | The trees and the local messages, which git ignores |

It runs on the preset website's hosting plan, which holds no `updates.json`. The two share that plan's
files and nothing else, so either is uploaded without the other. Each has its own database and its own
user.

## What happens to a message

A message is kept in the website's database, and only the operator reads it, on the Inbox page at
`/inbox`, which [The Inbox](#the-inbox) describes. A message is deleted 12 months after it arrived. It is
in no mail, no file, and no log, and the Inbox's download is the one file that holds it.

- `Submission` takes out control characters, the marks that reorder text, and the marks no reader sees,
  such as the zero-width space, and nothing a person can see. The joiners that emoji and some scripts
  need stay.
- `MariaDbMessageStore` writes one row of `messages`: the kind, the message, the reply address and App
  details as typed, the time it arrived, and the random id of the form it came in. The id says nothing
  of the person. It makes one form one row, whatever the ledger remembers. No internet address is kept
  with a message.
- A message that cannot be written is not sent. The form says so and shows what was typed, and the
  counts of the limits take it back. A send waits 5 seconds at most for a table another connection
  holds, three times, and 20 seconds for an answer, so a busy or silent database is a refusal and
  never a page that hangs.
- `Database` turns autocommit on for each connection, so a server that starts one with it off loses no
  message the form called sent.
- `public/index.php` and `.user.ini` keep error text off a page and arguments out of a trace. A
  database's error is a number, and names no user, value, or statement.

`private/config.json`, beside the web root, names the database. Without it the form keeps nothing, and
says that it is not working before anybody types.

| Setting | Holds |
|---|---|
| `url` | The website's own address, without a path. The notice links to its Inbox |
| `database` | `host`, `name`, `user`, and `password` of the website's own user, and `port` where it is not 3306 |
| `operator_github_id` | The operator's numeric GitHub id, the one account the Inbox opens to. It is never read from the database |
| `github` | `client_id` and `client_secret` of the Inbox's GitHub App |
| `mail` | `password`, the password of the mailbox noreply@tabularr.com that the notice is sent through. It may stay empty, and then no notice goes and the host check fails on it |

Without `operator_github_id` and `github` the Inbox is off, and every address under `/inbox` is not
found. One without the other is a config that cannot be used, so the form says that it is not working
until both are there.

## The Inbox

`/inbox` is where the operator reads the messages. No page links to it, and robots are told to keep
none of it. To anyone not signed in, `/inbox` shows Sign In with GitHub alone, and every other address
under it answers the same page as an address the website does not have.

### Signing in

`InboxPages` signs in with the web flow of a GitHub App and PKCE, as the preset website does, and lets
one account in: the one `operator_github_id` names.

- Sign In with GitHub sends a form from `/inbox` to `/inbox`, which leads the browser to GitHub. That page
  alone may send a form toward github.com, because a browser holds the redirect to its policy.
- GitHub sends the browser back to `/inbox` itself, which is the App's callback. `SessionFile` gives each
  sign-in a state that counts once, in the browser that started it, for ten minutes. The state names when
  it ends and is signed with the browser's own cookie, so starting a sign-in writes nothing, and sign-ins
  that others start, however many, cannot push out the operator's. The verifier is made from the same
  cookie and the state, so it is stored nowhere.
- `GitHub` asks with the token once, for the account's number, and then ends it, whatever the answer
  was. No file or log holds a token. A GitHub App whose user tokens expire, which GitHub turns on for a
  new App, gives a refresh token beside the access token, and revoking the access token leaves the refresh
  token counting for six months. So when GitHub gives one, the sign-in deletes the account's grant of the
  App, which ends both, and GitHub asks the operator to allow the App again at the next sign-in. Turn off
  the expiry of user tokens in the App's settings on GitHub, and GitHub gives no refresh token, so the
  sign-in revokes the access token alone and the operator allows the App once. When GitHub does not delete
  the grant, the access token is revoked as before.
- Another account keeps nothing and is told that it does not open the Inbox.
- The session is a random value in the cookie `__Host-feedback-session`, and the state folder's
  `inbox.json` holds its hash with the account it was made for. It lasts 12 hours, and a config that names
  another account ends it. Sign Out is a form of the session's own, from this website alone.
- The file remembers each used state until it ends, 200 at most, and five sessions at most, the newest,
  so sign-ins without end cannot grow it. A used state that it no longer remembers was signed for a
  browser whose cookie ended when it was used, and GitHub takes each code once, so it signs nobody in.
  A state folder that cannot be written signs nobody in, and says so.

### Reading and downloading

- The list is newest first, 50 to a page, with when each message arrived (UTC), its kind, its reply
  address, and its start. A row opens the whole message, with its Tabularr Details, drawn as text with its
  line breaks. A reply address is a `mailto:` link, and nothing a stranger wrote is a link.
- A stranger's text breaks anywhere it must and is isolated from the text around it. A character the
  form takes out, which no reader sees or which reorders the text around it, shows as its code point,
  such as `⟨U+202E⟩`, so a row that reached the table another way reads as it is.
- Download as CSV gives every message, or those of the last 1 to 366 days, as `Csv` writes them: UTF-8
  with its byte order mark, so Excel keeps every accent, each cell quoted, and lines ended by CRLF. A cell
  that starts with `=`, `+`, `-`, or `@`, their full-width forms, a tab, or a carriage return, even after
  spaces and quotation marks, gets an apostrophe before it, so a spreadsheet opens it as text and never
  as a formula. Excel on a computer whose list separator is a semicolon, as in much of Europe, splits a
  line at every semicolon and every line break, even inside a cell, so a part of a cell that starts with
  one of the marks after a semicolon or a line break gets an apostrophe before it too. The file holds the
  text as it was kept otherwise. Excel 16 opened such a file with no cell as a formula, with a comma and
  with a semicolon as the separator.
- `Download` writes the file while it is sent, 500 messages at a time, and passes each part on from
  any output buffer the host's PHP keeps, so a full table never sits in memory. A database that stops answering ends the file with a row that says so. One that does not
  answer at all gives a page that says so, and the messages stay where they are.
- The Inbox deletes nothing. phpMyAdmin deletes a row before the nightly job does.

## How spam is held back

| Check | Where | Answer |
|---|---|---|
| A field no person sees is filled in | `Submission::TRAP` | Not sent |
| The form was sent within 3 seconds of being drawn | `FormToken` | Not sent |
| The form was drawn over a day ago, or not by this website | `FormToken` | Not sent |
| The same form was sent before | `Ledger`, and the unique form id of `messages` | Not sent |
| A page of another website sent it | `FormRequest::isFromElsewhere()` | Not sent |
| The body is over 96 KB, or not in the form's encoding | `FormRequest` | Not sent, with a page that says to go back |
| The same form is on its way | `Ledger` | Not sent, and it can be sent in two minutes if that try was cut off |
| 10 messages from one sender in a UTC day, and 20 from one IPv6 /48 | `Ledger` | Not sent |
| 30 messages in any 60 seconds | `Ledger::MESSAGES_A_MINUTE` | Not sent |
| 20,000 messages kept | `MessageStore::MOST` | Not sent, until messages are deleted |

Every answer says that the message was not sent, and shows the form with what was typed. Only a request
no browser's form sends gets a page without it.

A day has no total, so a busy release day takes everyone's message. Two numbers keep a flood from
filling the host's database:

- 30 a minute is several times the busiest minute a release brings, when many people update at once
  and some write. At that pace a flood from many addresses fills the table in 11 hours, which leaves
  the operator time to see the notices.
- 20,000 is the ceiling of the table. A message is 5,000 characters at most, so the table stays under
  about 430 MB even when every character takes four bytes, and the preset website's database on the
  same plan keeps its room. At a few messages a day, 12 months hold far fewer. `MariaDbMessageStore`
  counts and writes under one lock, so requests at the last place cannot pass it together.

The state folder beside the web root holds the two files the website writes: `ledger.json`, and the
Inbox's `inbox.json`, which [Signing in](#signing-in) describes. The ledger holds the times of the last minute's messages, the ids of sent forms, a secret that signs forms, and a
keyed hash for each sender of the day. The key is new each UTC day, and the first request of a later day
deletes the key and the hashes of the day before. A ledger that cannot be written stops the form, which
says so.

A sender is the connection's own address, and an IPv6 address counts with its /64 network. No
forwarding header is read, so a proxy in front makes every visitor one sender. The host's CDN stays off.
The host forces HTTPS, so no message travels in the clear. Every page, every file Apache serves itself, and
Apache's own answers, such as a refused hidden name, carry `Strict-Transport-Security: max-age=31536000`, as on
tabularr.com and the preset website, so a browser that was here once asks over HTTPS alone for a year. The one
answer without it is the 404 of an address with an encoded slash, because Apache refuses that address before it
reads `.htaccess`, and only the server's own configuration could add the header there. On Hostinger, whose web
server is LiteSpeed, that address reaches the website and carries the header, but LiteSpeed refuses `/.htaccess`
itself before it reads the file, so that 403 carries no security header, and it holds nothing. LiteSpeed there
also adds a second `Content-Security-Policy: upgrade-insecure-requests` after the website's own policy on every
answer PHP makes, and Hostinger's redirect from `http://` carries only that one. A browser enforces both
policies, and the second only asks it to fetch over HTTPS what a page names by `http://`, so nothing breaks, and
the upload command's live check passes the website's own policy beside it with a note.

## The jobs of the host

| Job | Does |
|---|---|
| `bin/hourly.php` | Mails one notice to contact@tabularr.com when messages arrived since the last one: how many, and a link to the Inbox. It holds no message text and no address. At most one goes in an hour of the clock, and one the mail server refused is tried the next hour with every message since |
| `bin/nightly.php` | Deletes each message 12 months after it arrived, a thousand rows a statement |

Each takes a named lock, so a run that starts while the one before still works does nothing. A notice
also says when the table is full. The notices are the website's only mail, 24 a day at most, well
under the host's 100.

A notice goes through Hostinger's mail server, `smtp.hostinger.com` on port 465 over TLS, signed in as the
mailbox noreply@tabularr.com with `mail.password` from the config, and that address is the sender in the
envelope and in From. `Site\Mail\Mailbox` in `site/src/Mail` sends it, and the preset website sends its
mail the same way. Hostinger signs mail from that mailbox with tabularr.com's DKIM key, so a notice passes
DMARC, where PHP's `mail()` let the host's sendmail put its own address in the envelope and nothing signed
it. tabularr.com's DMARC record stays at `p=none` until the source of one notice shows `dkim=pass` and
`dmarc=pass`. The certificate of the mail server is always verified. `MailThroughTheMailboxTest` sends both
websites' mail to a stand-in server that takes mail only after a sign-in.

`bin/check-host.php` names the server and its version, refuses MySQL and a MariaDB older than
`HostCheck::MARIADB_FLOOR`, 11.8.9, the version the tests ran on and the host's own, and says what is missing on a host,
which privilege the website's user lacks or has one too many, and how many messages the table holds. It
says whether the Inbox is on, and refuses an Inbox without PHP's `curl`. It signs in to the mailbox and
sends nothing, and fails while `mail.password` is empty with a sentence that names the key. It prints no
password or secret. `php bin/check-host.php FOLDER` reads `private/` in FOLDER, which the upload names.

### The database

MariaDB 11.8.9 or later, with a user that has `SELECT`, `INSERT`, `UPDATE`, and `DELETE` and cannot
change a table. Hostinger's own read and write grant adds `DELETE HISTORY` and `SHOW CREATE ROUTINE`, which hPanel cannot take away, and the check takes both, because neither changes a table. A file of `database/` is run by hand, once, by a user that can, before the code that
needs it goes up. `Schema::VERSION` is the version the code needs.

### The database's tests

Nothing stands in for MariaDB, so `tests/Integration/Feedback` is skipped without one. They ran on
MariaDB 11.8.9. Name a database whose tables may be dropped, with the website's user and one that may change
tables, and add `"port"` as a number when the server does not answer on 3306, as at the end of an SSH tunnel:

```console
$ export FEEDBACK_SITE_TEST_DATABASE='{"host":"…","name":"…","user":"…","password":"…","admin_user":"…","admin_password":"…"}'
$ php -d extension=pdo_mysql vendor/bin/phpunit tests/Integration/Feedback
```

Run them when you change `src/Store`, `src/Host`, `src/Inbox`, `src/FeedbackApp.php`, or a file of SQL.

## What Tabularr's link carries

Send Feedback in Tabularr opens `https://tabularr.com/feedback`, which leads here once `feedback` in
`site/content/releases.yaml` holds this website's address. The version, the system, and the install kind
are behind the `#`. A browser carries that part through the redirect and sends it to no server.
`feedback.js` writes it into Tabularr Details, takes it out of the address, and shows Clear. Without
JavaScript the field is empty and the form works.

`App\Web\Presenters\FeedbackLink` writes the link. Both sides hold a value to 60 characters of letters,
digits, and a few marks, and a script takes nothing else.

## Running it

```console
$ php feedback/bin/build.php --preview --out=feedback/build/preview
$ php -S 127.0.0.1:8871 feedback/bin/dev-router.php
```

`feedback-web` in `.claude/launch.json` starts the second command. No MariaDB is needed: each message
becomes a JSON file in `feedback/build/messages`, and no mail leaves this machine. That tree has no
config, so its Inbox is off. A look at the Inbox takes a tree whose `private/config.json` names a MariaDB
and a GitHub App, served without the folder store, and a session written into its state folder with
`SessionFile::startSession()`, because a sign-in on this machine would go to GitHub. `FEEDBACK_TREE` names
another tree and `FEEDBACK_MESSAGES` another folder. A changed file needs the first command again, in an
empty folder.

## Building a release tree

```console
$ php feedback/bin/build.php --out=feedback/build/release --web-root=public_html
```

It is cut from a clean `master`, and `--preview` builds one anyway with the reasons in
`data/release.json`. PHP 8.4.1 or later runs it, with `mbstring`, `openssl`, and `pdo_mysql`, which
`HostCheck::PHP_FLOOR` and `HostCheck::EXTENSIONS` hold, and `curl` for the Inbox.

`feedback` in `site/content/releases.yaml` holds this website's address, so `/feedback` on tabularr.com
leads here, and a release uploads this website before tabularr.com, as docs/VERSIONING.md "Publish a
release" lists. With the value empty, `/feedback` says that the form is not open and points to GitHub. A
change to the shared header, footer, or stylesheet, or to `presets` in that file, means building and
uploading this website again, which `php tools/prepare-release.php verify --hosts` checks.

## Uploading the websites

```console
$ php tools/upload-website.php feedback
```

The command builds the tree with `--web-root=public_html`, sends it to a new folder beside the live one,
checks it there, and switches to it in one step. [site/README.md](../site/README.md#uploading-the-websites)
describes each step, the setup, and what to do when one fails.

- `state/` and `private/` stay on the host and no upload carries them. Every upload reaches them by a
  link, so the ledger's secret, its counts, the operator's session, and the config are the same before
  and after a switch. The
  cron jobs keep their paths, because `domains/feedback.tabularr.com/bin` leads to the live upload.
- A host without `private/config.json` is refused before the switch, because the form would keep
  nothing. Where it is there, the new tree's `bin/check-host.php` runs before the switch, by links or by
  renames, and a FAIL line stops it. Run a new file of `database/` first, as [The database](#the-database) says.
- Before the switch the host's PHP must report `mbstring`, `openssl`, and `pdo_mysql`. The host check
  fails while `mail.password` is empty, so the first upload after this change waits until it is filled.
