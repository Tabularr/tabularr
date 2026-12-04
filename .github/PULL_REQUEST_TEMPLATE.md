Linked issue:
<!-- Required for anything "Before you start" in CONTRIBUTING.md says needs an issue first,
     such as a new feature, a schema change or a change over about 300 lines. Write "none"
     for a change that goes straight to a pull request. -->

## What this changes

<!-- One paragraph. What the change does, and why it is needed. -->

## How it was verified

Tested on:
<!-- The operating system and version you ran the change on, such as Debian 13 or Windows 11. -->

<!-- The commands you ran, and anything you checked by hand in Tabularr. -->

AI tools used:
<!-- None, or what they wrote, such as "the tests" or "a first draft of all of it". Using them is fine.
     "Ownership of the change" in CONTRIBUTING.md says what is asked of you either way. -->

## Checklist

- [ ] I ran this change myself and can explain every line of it.
- [ ] The branch starts from `develop`, and the pull request aims at it.
- [ ] The tests of what I changed pass, and so does everything the checks below this page ran. The PHP
      suite takes about half an hour, so the checks run it for you.
- [ ] `vendor/bin/phpstan analyze --memory-limit=2G` reports no new errors. With less memory it cannot
      load its result cache of the whole project.
- [ ] `composer cs` is clean, if the change touches PHP.
- [ ] `npm test` and `npx eslint .` pass, if the change touches JavaScript or CSS.
- [ ] New behavior has a test. A bug fix has a test that fails without the fix.
- [ ] `CHANGELOG.md` has an entry under `[Unreleased]`, in the section that already
      exists for its kind, opening with a category from `docs/COMMIT_GUIDELINES.md`. Or the
      paragraph above says why a user has nothing to read about it.
- [ ] The change keeps an updated install working, as "What a change keeps working" in
      `CONTRIBUTING.md` says.
- [ ] Every commit is signed off (`git commit -s`). See `CONTRIBUTING.md`.
