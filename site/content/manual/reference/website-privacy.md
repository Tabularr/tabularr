---
title: Website privacy
description: What tabularr.com, presets.tabularr.com, and feedback.tabularr.com keep of a visitor, why, for how long, and how to see, change, and delete it.
order: 8
covers:
  - presets/src/Accounts
  - presets/src/Api
  - presets/src/Backup
  - presets/src/Database
  - presets/src/Fetch
  - presets/src/Host
  - presets/src/Http
  - presets/src/Ratings
  - presets/src/Reports
  - presets/database
  - feedback/src/Store
  - feedback/src/Host
  - feedback/src/Limits
  - feedback/src/Inbox
  - feedback/database
  - site/public/assets/theme.js
---

The website runs no analytics, shows no advertising, and loads nothing from other hosts. You don't need an account to read it, search it, or download from it. Last changed on 2026-12-05.

The website is three addresses: tabularr.com, presets.tabularr.com, and feedback.tabularr.com. Christian Malazarte, the maintainer of Tabularr, runs them. Write to contact@tabularr.com about anything on this page. What Tabularr itself sends is on [Privacy](privacy.md), and what a message to the maintainer holds is under [The feedback form](privacy.md#the-feedback-form).

## Everyone who visits

| Kept | Why | Until |
|---|---|---|
| A line in the host's access log for each request: your internet address, the time, the page, and the browser's name | Every web server writes one. It shows abuse and faults | The host deletes it. Hostinger says 7 days |
| On presets.tabularr.com, a scrambled form of your internet address, and of your GitHub number while you are signed in | To count what has a limit, such as pages, sign-ins, reports, and ratings, and a download once a day | The day is over in UTC, and at most an hour and a half after that |
| The same of the internet address of a machine whose Tabularr shows *Online Presets* | To count its requests against the limit: one for each part of the list, one for each preset previewed, and once more when one is saved, which counts as a save once a day and never as a download. A request names the version of Tabularr and nothing else, and belongs to no account | The day is over in UTC, and at most an hour and a half after that |

Each is scrambled with a random key. The key is deleted with the day's counts, and after that nobody can work out the address or the number again. An address of the newer kind, IPv6, is counted by its network, because one connection has many of them.

### Cookies

| Cookie | Holds | Why | Until |
|---|---|---|---|
| `tabularr-theme` | `dark` or `light` | Every one of the addresses opens in the theme you chose. It is set when you switch the theme | A year after you last chose |
| `__Host-presets-sign-in` | A random value | Ties a sign-in on presets.tabularr.com to the browser that started it | 10 minutes |
| `__Host-presets-session` | A random value | Keeps you signed in on presets.tabularr.com | 30 days, or you sign out |
| `__Host-feedback-sign-in` | A random value | Ties a sign-in to the Inbox of feedback.tabularr.com, where the maintainer alone reads the messages, to the browser that started it. It is set only when Sign In with GitHub is pressed there | 10 minutes |
| `__Host-feedback-session` | A random value | Keeps the maintainer signed in to that Inbox | 12 hours, or the maintainer signs out |

None of them follows you anywhere, and each one that starts with `__Host-` never leaves the address that set it. A guide with a tab for each system remembers the tab you chose in this browser's own storage, which isn't sent anywhere. Send to My Tabularr on a preset's page keeps your Tabularr's address there too, which no request to the website carries, and Forget this address deletes it.

## An account on presets.tabularr.com

Sending and rating presets needs an account, where the pages offer “Sign in”. You sign in with GitHub. The website asks GitHub once for your login, your account's number, and the day the account was made, and then ends that access together with the permission you gave the website at GitHub, so GitHub asks you to allow it again at your next sign-in. It never gets your password, and it keeps no name, email address, picture, or token of yours. It never learns anything about your library or your settings beyond a preset you send.

| Kept | Why | Until |
|---|---|---|
| Your GitHub number and login, the day your GitHub account was made, and the days of your first and latest sign-in | To know you again, to show an author's name, and for the rules about new accounts | You delete your account, or you have not signed in for two years and sent nothing |
| A scrambled form of each sign-in that is under way | So that GitHub's answer counts once, in your browser alone | 10 minutes, and deleted in the night after |
| A scrambled form of each session | To keep you signed in | 30 days, or you sign out, and deleted in the night after. It ends at once when GitHub says that you took your permission back, except a session that began in the two minutes before, because each sign-in ends that permission itself |
| A preset you prepare, with its preview | To show you how it looks before you send it | You send or discard it, or a day is over, and deleted in the night after |
| The presets you sent, every version, with their previews | It is what the website is for | You withdraw or delete it, or delete your account. One that was removed and has no author goes after two years |
| The collections you sent, with their presets, and what was decided about them | It is what the website is for | You delete one, or delete your account |
| Your ratings, one for each preset, with the time | To work out the preset's score | You take it back, or the preset or your account is deleted |
| Which presets you copied or downloaded while you were signed in, or said you use in Tabularr | You can rate what you took | The preset or your account is deleted |
| That your rating is among many that look as if they were made together, or that such ratings are of your presets | So that the operator can look at them | The next night lists them anew |
| What was decided about your presets and your account, and why | So that you can read it, and it can be looked at again | Two years. When you delete your account, it names nobody |
| If your account is blocked, its GitHub number, the reason, and the note | Deleting the account and signing in again would end the block | The block ends |
| If your ratings do not count, your GitHub number | Deleting the account and signing in again would end that | They count again |

How often a preset was downloaded and saved, and the sum of its ratings, say nothing about anyone.

Your GitHub login is in the copies people take of your presets, as their author, beside the license you chose. It is added when a copy is given, so after you delete your account a new one says “a former user”. A new copy, your presets' cards, and their pages say the same when you change your login on GitHub and another account signs in to presets.tabularr.com with your old one, until you sign in again with your new login. A copy that somebody took before, in their Tabularr or as a file, keeps your login, and the website cannot reach it.

A file you send can say that somebody else made it. The website keeps that with the version, shows it to you and to the operator, and publishes it nowhere.

## A report

Anyone can report a preset, without an account. A report names nobody.

| Kept | Why | Until |
|---|---|---|
| The reason, the text, and the time | To look at the preset, and to see whether it happens again | 12 months after it is closed, or the preset is deleted |
| Your email address, if you give one | To ask you something about the report | The report is closed |
| A scrambled form of your internet address, with a random key of that preset | Three reports hide a preset, and they have to come from different people | The report is closed. The key goes with the preset's last open report |

## A message by the feedback form

The form at feedback.tabularr.com needs no account. Only the maintainer reads what it keeps, on the website.

| Kept | Why | Until |
|---|---|---|
| The kind, the message, Tabularr Details, your reply address if you give one, and the time it arrived. Not your internet address | So that the maintainer can read it, and reply if you asked for that | 12 months after it arrived |
| A scrambled form of the internet address a message came from, with the count of that day's messages | To hold each address to 10 messages a day, and the widest IPv6 network one customer is given to 20 | The day is over in UTC, and the first visit after that deletes it |

Once an hour at most, an email tells the maintainer how many messages arrived. It holds no message and no address.

## Copies and logs

| Kept | Why | Until |
|---|---|---|
| A copy of the preset website's database each night, in a folder no visitor can reach. It holds no feedback messages, because the feedback form keeps them in a database of its own, and it leaves out sessions, sign-ins, what you prepare, scrambled addresses, and their keys | To repair the website | 14 nights |
| One of those copies each week on the maintainer's own computer | A host can be lost | 35 days, once a newer one is there |
| Each week, the presets that are public, with their authors' logins and licenses, in a folder no visitor can reach | Nobody's work is lost if the website ends | Four weeks on the host, and 35 days on the maintainer's computer, once a newer one is there |
| A log of what went wrong, without an address, a session, or anything a person typed | To repair the website | Three months |

Hostinger makes its own backups, and how long it keeps them is up to Hostinger. What you delete is gone from the website at once, and from these copies as they expire. Repairing from a copy can bring back something deleted after the copy was made. If that happens, write, and it is deleted again.

While the operator has made the website read only for a repair, nothing is deleted, and the first night after that catches up.

## Who else handles it

| Who | What |
|---|---|
| Hostinger | It runs the servers the three addresses are on, with the databases and the access logs, and delivers the email that says messages arrived |
| GitHub | You sign in there. It learns that you signed in to this website, and [its own privacy statement](https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement) holds for that |

Nothing is sold or given to anyone else.

## See it, take it along, and delete it

- Your account page on presets.tabularr.com shows what is kept of you, and “Download a copy” hands you all of it as one file.
- Your login is read again from GitHub each time you sign in. You change a rating on the preset's page, and what you said about a preset with a new version of it.
- “Delete your account” deletes everything above at once. Your public presets go with it, or stay without your name, as you choose. Copies that people took before keep your name.
- If you lost your GitHub account, write to contact@tabularr.com and show as far as you can that it was yours.
- A license you gave cannot be taken back from copies people already have.
- You can complain to the data protection authority of the place where you live.

The website keeps what it takes to do what you asked of it, and to keep abuse out. If what is kept or why changes, this page changes with it.
