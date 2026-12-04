# Tests

This project uses PHPUnit for PHP tests, Vitest for frontend modules, and Playwright for a small
visual-regression suite.

## Folder structure

- `tests/Unit` mirrors `src/`, so `src/Core/AppVersion.php` is tested by
  `tests/Unit/Core/AppVersionTest.php`.
- `tests/Integration` runs several classes against real files, databases and processes.
- `tests/PHPStan` holds the custom rules and their fixtures.
- `tests/Support` holds shared builders, fakes and assertions.
- `tests/js` holds the front-end tests.

## First run

From the repository root:

```bash
composer install
composer test
```

Or run one file:

```bash
vendor/bin/phpunit tests/Unit/Core/AppVersionTest.php
```

[docs/TESTING.md](../docs/TESTING.md) says what a test must prove.

## Visual regression tests

Run the reviewed browser checks from the repository root:

```bash
npm run test:visual
```

The command recreates one disposable data root per Playwright worker from scratch
(`tabularr-visual-fixture/tree-<port>/slot-<n>` under the system temp directory), starts one `php -S` per
worker against its own SQLite database, and photographs the app's surfaces at desktop and narrow
widths in light and dark themes. It also verifies auto theme behavior and structural contracts for
page overflow, keyboard focus, sticky chrome, and modal containment. The fixture paths are fixed
by the test harness and never read or write the live database.

The run uses twelve workers. `VISUAL_WORKERS=<n> npm run test:visual` sets another count, and
`VISUAL_WORKERS=1` runs everything against one server. The command runs below normal CPU priority
through `tools/playwright-run.php`, so the desktop stays responsive. Every spec imports `test` and `expect`
from `tests/Visual/fixtures.js`, which points each worker at its own server, and
`PlaywrightConfigTest` fails a spec that imports them from `@playwright/test`.

Failures write the current image, expected image, pixel difference, trace and error context under
`test-results/visual/`. The HTML report is written to `playwright-report/`. Both directories are
ignored by Git.

When an intentional UI change requires new baselines:

```bash
npm run test:visual:update
```

Inspect every changed PNG under `tests/Visual/snapshots/`, then run `npm run test:visual` again.
Never update a baseline to make an unexplained failure pass. The suite uses the installed
Google Chrome channel by default, so reviewed baselines and local runs use the same renderer.
