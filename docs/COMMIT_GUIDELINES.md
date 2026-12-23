---
covers:
  - tests/Unit/Meta/ChangelogFormatTest.php
  - deploy/git-hooks/changelog-guard.sh
---

# Commit, merge, and changelog wording

One vocabulary serves three places: the subject line of a commit, the subject line of a
merge, and the bold lead of a `CHANGELOG.md` bullet. This file is the reference for what is
written down when a change lands, and [VERSIONING.md](VERSIONING.md) is the standard for
what a version is.

The vocabulary exists so that `CHANGELOG.md` can be scanned. `[Unreleased]` gathers the
entries of every landing until the next release, and a reader asking whether anything
changed about scanning answers that from the left edge of the page.

## The categories

This table is the authority. `Tests\Unit\Meta\ChangelogFormatTest` parses it out of this
file, so the vocabulary cannot drift from the gate that enforces it. A category is added
here and nowhere else.

<!-- categories:begin -->

| Category | What it covers |
|---|---|
| **Library** | Scanning and discovery, media identity, renames, merges, moves, trash, exclusions — what is in the library and where it lives. |
| **Processing** | Work done *to* files: subtitles, audio, conversions, metadata writes. |
| **MediaInfo** | Probing files and the fields that come back (mediainfo, ffprobe), including the columns, filters, and styles built on them. |
| **Tasks** | The task engine: options, presets, the queue, scheduling, the run panel, the task monitor. |
| **Connections** | Anything that talks to another service — Sonarr, Radarr, Lidarr, Plex, Jellyfin, Emby, Tdarr, Bazarr. |
| **UI** | Pages, tables, dialogs, navigation, styling, keyboard, and screen-reader behavior. |
| **Settings** | The settings pages and the preferences behind them. |
| **API** | `/api/v1`, token scopes, the webhook adapters. |
| **Security** | Login, access control, credential storage, redaction. |
| **Backup** | Backups, restore, support exports, settings bundles. |
| **Desktop** | The desktop shell and app mode. |
| **Deploy** | Installers, packaging, the Windows service, systemd units, updates. |
| **Performance** | Speed or memory, in any of the areas above. |
| **Diagnostics** | Logs, health, the startup banner, Settings → Status. |
| **Docs** | Documentation only. |
| **Internal** | Plumbing and refactors with no user-visible face. |

<!-- categories:end -->

Pick the category a user would look under, not the one the code lives in. A memory fix in
the scanner is `Performance` rather than `Library` when the visible change is that it stops
running out of memory. A change that needs two categories is usually two commits. When it
is not, pick the category the changelog entry would be filed under and let the other one
go.

`Internal` is the last resort. Reach for it when nothing above fits. A schema migration
always earns a changelog line, which [VERSIONING.md](VERSIONING.md) states, and it belongs
under the domain it serves rather than here.

## A commit subject

```
<Category>: <Imperative summary with no trailing period>
```

- 72 characters or fewer, prefix included.
- Imperative and present tense. Write "Stop the scan walking the whole scope", not
  "Stopped" or "Stops".
- Capitalized after the colon, because the summary is a sentence in its own right and that
  is the spelling the repository's existing subjects use.
- Exactly one category, spelled as the table spells it.

The body is optional and unstructured. Use it for the reason, and for anything a reviewer
would otherwise reconstruct from the diff. It follows CODING_STANDARDS
[Prose — comments, docblocks and docs](CODING_STANDARDS.md#prose--comments-docblocks-and-docs),
so a reader who has not seen the diff yet understands it on first reading.

A commit or merge message says what changed and why, and never who asked for it or decided it.
The messages are published with the code, so they name no person.

```
MediaInfo: Make a style on a JSON column see the whole document
Library: Stop a vanished directory from orphaning its rows
Performance: Cut the move/copy dialog's 402 MB peak to a few megabytes
```

## A merge subject

Branches land by local merge keeping the merge commit, which [AGENTS.md](../AGENTS.md)
states. The merge subject takes the same form, so `git log --merges --oneline` reads as a
per-feature ledger rather than a list of branch names:

```bash
php tools/gate.php land <branch> --message="Merge branch '<branch>' — <Category>: <what landed>"
```

The command queues merges to `develop`, or to `master` with `--into=master`, tests the merge
commit, and lands that commit only when it has no failure that the trunk does not have. Its options and failure behavior are in
[MERGE_GATES.md](MERGE_GATES.md).

```
Merge branch 'claude/mediainfo-json-search-ca36da' — MediaInfo: Make the extra and misc dumping grounds searchable
```

The branch name stays in front, because that is the subject git writes by default and the
shape every existing merge in this repository has, so `git log --merges` matches them all
as one set. The part after the dash is the part a person reads.

## A changelog bullet

```markdown
- **<Category> — <short title>.** <the prose, as long as it needs to be>
```

The lead takes an em dash rather than the commit's colon, because it is a phrase rather
than a subject line and the two forms are then never mistaken for each other.

```markdown
- **Diagnostics — the boot log and the health endpoint name the exact build.** The startup
  banner's version line now carries the commit this build was cut from …
```

The short title is what a reader scanning the release notes reads, so write it to stand on
its own. A reader who stops at the bold text comes away with the right idea and reads on
only if it concerns them. The rest of the changelog rules are in
[VERSIONING.md](VERSIONING.md#changelog): add to the existing Added, Changed, or Fixed
section, write the entry in the branch, and never file it afterwards. What a user must do or know
before the update goes under [Before You Update](VERSIONING.md#before-you-update).

## What this deliberately is not

This is not Conventional Commits. `feat:` / `fix:` / `chore:` is a machine grammar whose
payoff is release notes generated by a tool such as semantic-release. This project writes
its notes by hand, in prose, and Keep a Changelog's own section headings, Added, Changed,
and Fixed, already carry everything `feat` and `fix` would say. Adopting the grammar
without the tooling that consumes it buys a second, competing vocabulary and nothing else.
The categories above answer the question that grammar cannot, which is which part of the
app a change touched.

A subject carries no issue or pull-request number. The `(#1234)` that other projects carry
at the end of a subject is written by GitHub when a pull request is squash-merged, and it
links back to that discussion rather than being typed by anyone. This repository has no
remote and no pull requests, so a hand-written number would point at nothing and would
eventually point at the wrong thing. The identifier for a landed change is its merge
commit's hash, and `git log --merges --oneline` is the ledger.

No version or build number is written by hand. The build a report came from is named by
the commit hash stamped in at package time, `AppVersion::COMMIT`, which shows on
Settings → Status, in the startup banner and in `GET /api/v1/system/status`. No person types that
number, which is why it can be trusted. [VERSIONING.md](VERSIONING.md#the-build-number) has
the rest.

## What is enforced, and what is not

Two gates read the wording, and neither of them judges whether the writing is any good:

- `php tools/gate.php land` refuses a merge whose result does not change `CHANGELOG.md`, and a hook
  in `deploy/git-hooks/` refuses the same of a merge finished by hand. Both check that a branch
  said something, not what.
- `Tests\Unit\Meta\ChangelogFormatTest` checks the file's structure, and requires every
  bullet that opens with a bold lead (`- **…**`) to read `**Category — …**` and name a
  category from the table above. A missing prefix, a misspelled category, or an invented one
  all fail the build. It also requires every entry to end at the end of a sentence, so an entry
  that a merge cut off partway fails before it reaches the release notes. It refuses an entry
  under Unreleased whose title a dated block holds too, and names both, because the file merges by
  union: a branch cut before a release that changed a line under Unreleased gives every entry the
  release moved back under Unreleased, with no conflict. Delete such an entry under Unreleased.

The form is required for every bold-lead bullet. A new entry with no category, or a
near-miss spelling, fails immediately with the table to pick from in the message.

Everything else stays a review question. A gate can tell that a category was spelled
correctly and not that it was the right one, and a gate that pretended otherwise would
teach everyone to write the line that satisfies it.
