# AGENTS.md

This file provides guidance to non-Claude coding agents (Codex, Cursor, …) working in this
repository.

[`CLAUDE.md`](CLAUDE.md) is the single authority for project guidance. Read it now and
follow it. It covers the architecture, the commands, the git workflow, where the trunk is
`master` with no remote and no PRs, the local app and database verification setup, and the
invariants it lists. Everything there applies to you. Where it names Claude-specific
tooling, such as the browser preview tools and `.claude/launch.json`, use your own
equivalent. The launch configurations in `.claude/launch.json` describe plain `php -S` dev
servers any agent can start.

What an update must keep working, and what decides a version number, is in
[docs/VERSIONING.md](docs/VERSIONING.md).

Engineering standards live in [docs/CODING_STANDARDS.md](docs/CODING_STANDARDS.md).
Read it before writing code. It is binding and is enforced by custom PHPStan rules.

This file is a shim rather than a copy. A copy of CLAUDE.md's content drifts from it, and a
stale schema version or a missing invariant is the result. Add project guidance to
CLAUDE.md, or to the documents it links, rather than here.

## Known gaps between code and standards

Some code does not follow `docs/CODING_STANDARDS.md` yet. When you touch such code,
migrate it toward the documented rule rather than away from it.
