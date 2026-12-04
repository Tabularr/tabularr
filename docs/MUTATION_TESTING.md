---
covers:
  - tools/mutate.php
  - tools/mutate-resolve.php
  - tools/infection.json5
---

# Mutation testing

`composer mutate` runs Infection over the files a change touched, and `tools/mutate.php` is the
wrapper that scopes, captures, and compares the runs. This guide is how to prove a test with it.
[TESTING.md](TESTING.md) "Mutation testing traps" lists every way a run can report a result the
code did not earn.

A test that has never been watched to fail is evidence of nothing. Planting a mutant by hand
stays valid for a single line that carries a rule, and Infection is the tool for a whole change.

## Running it

```bash
composer mutate
```

It mutates every `src/*.php` and `tools/*.php` changed against the merge base with `develop`,
plus the subject of every changed test. That covers the ordinary case of writing tests for code
nobody modified.

- An escaped mutant lands in `var/local/infection/escaped.log`, and the wrapper's own list of
  escapes, one entry per mutant with its `+` line, in `var/local/infection/escaped-named.log`.
- Infection's coverage and mutated copies go to `tabularr-mutate/<tree>-<hash>` under the system
  temp directory, because nothing reads them after the run, and the wrapper removes that folder
  when the run ends.
- `php tools/mutate.php src/Core/Utils` scopes a run by hand, and `--base=<ref>` changes the
  base.
- `--tests=<path>` names a subject's tests when they do not sit where the mirror convention
  expects, and it repeats. Without it the mirrored glob is a prefix match, so `TrackSpec.php`
  also pulls in `TrackSpecFactoryTest.php`, which mutates nothing and exits 0 with `[OK]`.
- `-j N`, `-jN`, `--threads N`, and `--threads=N` set the thread count, and `max` is refused.
  Leave the machine some room, because a contended run times mutants out.

A two-file change takes about 17 s and one file about 11 s on a Windows development machine,
measured 2026-09-02. The first run in a new worktree takes about 70 s once, while it builds
`.phpunit.cache/code-coverage`.

## Proving a test: capture, write it, compare

Store a run before the test and after it, and diff them by named mutant. The escape count alone
moves for two reasons at once. The test kills mutants, and it reaches lines that had none, which
creates new ones there. `LibraryStatisticsCalculator` went from 144 escapes to 158 on a correct
change.

```bash
php tools/mutate.php --capture=before src/Core/Utils/ByteFormatter.php
# ...write the test...
php tools/mutate.php --capture=after  src/Core/Utils/ByteFormatter.php
php tools/mutate.php --compare before after
```

| Exit | Meaning |
|---|---|
| 0 | Nothing that was held came loose. |
| 1 | A mutant that was killed before now escapes. |
| 2 | The runs cannot answer: different targets, different commits without `--allow-moved`, or an after run whose timeouts rose past 1%. |

The comparison prints these lists.

| List | Meaning |
|---|---|
| NEWLY ESCAPED | A mutant the suite held is loose. It is the only regression. |
| NEWLY KILLED | It escaped before and is killed now. It is the claim the test makes. |
| VANISHED | It escaped before and is not in the after run. An unmutated line is not a held one. |
| REVEALED | It was not in the before run and escapes now. It is new coverage rather than a loss. |
| UNREADABLE | One side scored it VOID, so that side has no verdict for it. |

Snapshots live in the gitignored `var/local/gate/` of the tree the run is in, as
`mutate-<label>.json`. A label already in use is refused unless
`--overwrite` is passed. A capture that holds a VOID kill is refused unless `--allow-void` is
passed, because a baseline holding one reports a false escape in the next comparison.

## Reading the result

- Check the timeout count before the score. A mutant that times out is scored as killed, so a
  machine under load reports a better score than it earned. The tool prints the timeout ratio
  above the score and warns past 1%.
- Check the VOID line next. A VOID kill is one where PHPUnit ran no test or printed no verdict.
  The tool prints the count, zero included, and subtracts it from the kills.
- An escaped mutant is a question rather than a verdict. About a quarter cannot be killed:
  mutations of log text, and branches the machine cannot enter, such as network, spawning, and
  the filesystem. Record an equivalent mutant in a comment rather than contorting a test, and
  never assert log text to make one go away.
- Read the log rather than the exit code. A completed run exits 0 with escapes, because no MSI
  threshold is set. "Nothing was mutated", "nothing was generated", and "nothing was covered"
  all exit 3, so none of them reads as a pass. The tool judges the summary Infection wrote
  rather than its exit code.
- Read only the first section of `escaped.log`. It holds Escaped, Timed Out, and Skipped, so a
  grep over the whole file reads about a third too high. The escaped count the tool prints
  comes from `summary.log`.
