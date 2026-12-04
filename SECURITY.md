# Security policy

## Reporting a vulnerability

Report vulnerabilities through GitHub private vulnerability reporting on this repository.
Open the Security tab and choose "Report a vulnerability". The report stays private to the
maintainers until a fix is published.

The feedback form on the website is not for a security problem, because it keeps a message as plain
text for 12 months.

No GitHub account? Write to contact@tabularr.com that you have a security report, without its
details, and you get another private way to send it.

Please do not open a public issue or a pull request for a security problem.
A public report tells every installation about the hole before there is a version that
closes it.

A useful report says which version you are running, which install shape it is, and the
smallest sequence of steps that shows the problem. The version is on Settings → Status, and the name
of the file you installed holds it too.

Report what you ran and saw. A report whose steps nobody ran, such as one an AI tool made from the
code alone, is closed.

Expect an acknowledgment within a week. You will be told when a fix lands and in which
release, and you will be credited in the changelog unless you ask not to be.

## Supported versions

Only the newest version gets security fixes, and there are no maintained older branches. From 1.0
that is the newest stable version and the newest beta. Update to the newest version before
reporting.

## What happens to a report

1. The report is confirmed and a fix is written. Both stay private, and nothing public names the
   hole before the fix is out.
2. The fix goes out by itself, in a release that changes no database, so it is safe to install at
   once.
3. The advisory is published with the release. It names the affected versions, the version that
   fixes them, and you, unless you asked not to be named.
4. If someone else publishes the hole first, a notice with what to do until the fix goes out at
   once.

## What is in scope

Tabularr and everything shipped with it: the web interface, the `/api/v1` endpoints,
the task engine, the installers and the packaged runtime.

Out of scope: findings against Sonarr, Radarr, Lidarr, Plex, Jellyfin, Emby, Bazarr or any
other service Tabularr talks to. Report those to their own projects.

An installation that the internet can reach without a password is out of scope. Tabularr answers
only its own network until its owner sets Network Access to Anywhere, which needs a password, so
such an installation is one its owner opened another way, such as a proxy that sends visitors on as
local ones. An installation that asks every visitor for a password is in scope, whether it is on a
private network, on the internet, or behind a reverse proxy. A way past the password, or past
Network Access, is in scope everywhere.

## What Tabularr sends

A packaged install asks `https://tabularr.com/updates.json` for the newest release once a day, at
the time Settings → Schedules gives Check for Updates, when someone chooses Check Now on Settings →
Status, and when someone starts an update there on Windows. The request is the same from every install. It carries no version, account,
system, or library data and no cookie, and the website sees the address it comes from. The
certificate is always verified and every redirect stays on https. The file is signed, and Tabularr
uses it only when the signature matches a key it was built with. Tabularr downloads nothing until
someone chooses to update, and it checks the installer's SHA-256 before running it. `SHA256SUMS.sig`
and `IMAGE-DIGEST.sig` sign the downloads, and the website's guide Check a download says how to check
one.

Turn the daily check off on Settings → Schedules. Set `updates.feed_url` to `off` in `config.json`
to stop the rest as well. A copy run from source checks nothing. The manual's Privacy page lists
every other request.

## How Tabularr is built to behave

[docs/SECURITY.md](docs/SECURITY.md) is the design document: the deny-by-default access
guard in the kernel, the single route allowlist, credential storage, redaction, and the
trusted-proxy rules. Read it before reporting an issue in that area, and read it if you are
changing code that touches one.
