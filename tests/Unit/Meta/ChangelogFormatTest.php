<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use App\Core\AppVersion;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * `CHANGELOG.md` stays machine-readable, because the release procedure reads it.
 *
 * Cutting a release means renaming the `[Unreleased]` heading to a versioned one, and
 * a tag's release notes are the matching section verbatim. Both steps assume a shape:
 * one Unreleased block at the top, versioned headings carrying a date, Keep a Changelog
 * section names underneath.
 *
 * The rules enforced here are structural. Whether an entry is well written, or whether
 * it should have been written at all, is a review question. The merge hook in
 * `deploy/git-hooks/` insists that a branch touched this file, and this test insists
 * the result still parses. See `docs/VERSIONING.md`.
 *
 * Duplicate sections are an error. `[Unreleased]` had accumulated two `### Changed`
 * blocks and two `### Fixed` blocks, hundreds of lines apart, because each merge
 * appended its own heading rather than finding the existing one. Nothing was lost, and
 * nothing complained, but a reader looking for the fixes saw the first block and
 * stopped, and a release roll would have carried the split into the published notes.
 */
final class ChangelogFormatTest extends TestCase
{
    /** What a user must do or know before an update. It comes first in its block. */
    private const string BEFORE_UPDATE = 'Before You Update';

    /** Keep a Changelog 1.1.0's section vocabulary, the whole of it, after this project's own section. */
    private const array SECTIONS = [self::BEFORE_UPDATE, 'Added', 'Changed', 'Deprecated', 'Removed', 'Fixed', 'Security'];

    private const string UNRELEASED = '## [Unreleased]';

    /** The markers around the category table in `docs/COMMIT_GUIDELINES.md`. */
    private const string CATEGORIES_BEGIN = '<!-- categories:begin -->';
    private const string CATEGORIES_END = '<!-- categories:end -->';

    /**
     * The fewest categories the table can hold before this gate has stopped meaning
     * anything.
     *
     * A parser pointed at a file whose shape drifted returns an empty list, and an empty
     * vocabulary makes {@see testEveryBoldLeadOpensWithAKnownCategory()} pass by having
     * nothing to check. The failure mode where a gate reports clean because it scanned
     * nothing. The number is a floor, not a policy: the table has sixteen rows and is
     * expected to grow, so anything near zero means the markers moved, not that somebody
     * pruned the vocabulary.
     */
    private const int MINIMUM_CATEGORIES = 8;

    /** The longest a bold lead may be before it is prose rather than a category. */
    private const int MAX_CATEGORY_LENGTH = 24;

    /** @return list<string> */
    private function lines(): array
    {
        $path = dirname(__DIR__, 3) . '/CHANGELOG.md';
        self::assertFileExists($path, 'CHANGELOG.md is gone; the release procedure depends on it.');

        return explode("\n", (string) file_get_contents($path));
    }

    /**
     * The release blocks, in document order.
     *
     * @return list<array{heading: string, line: int, body: list<string>}>
     */
    private function blocks(): array
    {
        $blocks = [];
        $heading = null;
        $headingLine = 0;
        $body = [];

        foreach ($this->lines() as $index => $line) {
            if (str_starts_with($line, '## ')) {
                if ($heading !== null) {
                    $blocks[] = ['heading' => $heading, 'line' => $headingLine, 'body' => $body];
                }
                $heading = rtrim($line);
                $headingLine = $index + 1;
                $body = [];
                continue;
            }
            if ($heading !== null) {
                $body[] = $line;
            }
        }
        if ($heading !== null) {
            $blocks[] = ['heading' => $heading, 'line' => $headingLine, 'body' => $body];
        }

        self::assertNotEmpty($blocks, 'CHANGELOG.md has no `## ` headings at all — this gate would otherwise check nothing.');

        return $blocks;
    }

    public function testUnreleasedComesFirstAndOnlyOnce(): void
    {
        $blocks = $this->blocks();

        self::assertSame(
            self::UNRELEASED,
            $blocks[0]['heading'],
            'The first `## ` heading in CHANGELOG.md must be `' . self::UNRELEASED . '`. Entries '
            . 'accumulate there as branches merge, and the release procedure renames that exact '
            . 'block — so a release cut against a different first heading would publish the wrong '
            . 'set of changes.',
        );

        $unreleased = array_filter($blocks, static fn(array $b): bool => $b['heading'] === self::UNRELEASED);
        self::assertCount(
            1,
            $unreleased,
            'CHANGELOG.md has more than one `' . self::UNRELEASED . '` block, so there is no single '
            . 'answer to what the next release contains.',
        );
    }

    public function testEveryReleaseHeadingIsVersionedAndDated(): void
    {
        foreach ($this->blocks() as $block) {
            if ($block['heading'] === self::UNRELEASED) {
                continue;
            }

            self::assertMatchesRegularExpression(
                '/^## \[\d+\.\d+\.\d+(\.\d+)?(-[a-z0-9-]+)?\] - \d{4}-\d{2}-\d{2}$/',
                $block['heading'],
                sprintf(
                    'CHANGELOG.md line %d: a release heading must read `## [0.2.0-beta] - 2026-08-17` '
                    . '— a bracketed version then an ISO date. Got: %s',
                    $block['line'],
                    $block['heading'],
                ),
            );
        }
    }

    public function testReleaseDatesAreRealAndRunNewestFirst(): void
    {
        $previous = null;
        foreach ($this->releases() as $release) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $release['date']);
            $errors = DateTimeImmutable::getLastErrors();

            self::assertNotFalse($date, "CHANGELOG.md: {$release['date']} is not a date.");
            self::assertSame(
                $release['date'],
                $date->format('Y-m-d'),
                "CHANGELOG.md: {$release['date']} is not a real calendar date (it rolled over when parsed).",
            );
            self::assertFalse(
                is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0),
                "CHANGELOG.md: {$release['date']} did not parse cleanly as a date.",
            );

            if ($previous !== null) {
                self::assertLessThanOrEqual(
                    $previous,
                    $date,
                    sprintf(
                        'CHANGELOG.md lists %s (%s) after a release dated %s. Releases run newest '
                        . 'first, so the file reads top-down as history running backwards.',
                        $release['version'],
                        $release['date'],
                        $previous->format('Y-m-d'),
                    ),
                );
            }
            $previous = $date;
        }
    }

    public function testReleaseVersionsDescend(): void
    {
        $previous = null;
        foreach ($this->releases() as $release) {
            if ($previous !== null) {
                self::assertLessThan(
                    0,
                    AppVersion::compare($release['version'], $previous),
                    sprintf(
                        'CHANGELOG.md lists %s below %s, but it is not an older release. The file '
                        . 'runs newest first, and a duplicate or out-of-order version means a '
                        . 'release was cut twice or filed in the wrong place.',
                        $release['version'],
                        $previous,
                    ),
                );
            }
            $previous = $release['version'];
        }
    }

    /**
     * The newest released heading is the version the code currently claims.
     *
     * These move together by definition. The release procedure bumps `AppVersion::VERSION`
     * and renames the `[Unreleased]` block in the same commit. So a disagreement means one
     * half of a release was done. Both halves are easy to forget and neither fails on its
     * own: a bumped version with no changelog section ships notes for a release nobody
     * documented, and a changelog section with no bump ships the previous version's number
     * on the new build's backups, health payload and installer filename.
     */
    public function testTheNewestReleaseMatchesTheVersionTheCodeReports(): void
    {
        $releases = $this->releases();
        if ($releases === []) {
            self::markTestSkipped('No released sections yet — nothing to agree with.');
        }

        self::assertSame(
            0,
            AppVersion::compare($releases[0]['version'], AppVersion::VERSION),
            sprintf(
                'CHANGELOG.md\'s newest release is %s but AppVersion::VERSION is %s. A release is '
                . 'one commit that does both: move the [Unreleased] items under a dated heading '
                . 'AND bump the constant (docs/VERSIONING.md). Exactly one of the two happened.',
                $releases[0]['version'],
                AppVersion::VERSION,
            ),
        );
    }

    public function testEverySectionIsAKeepAChangelogSectionUsedOnce(): void
    {
        foreach ($this->blocks() as $block) {
            $seen = [];
            foreach ($block['body'] as $line) {
                if (!str_starts_with($line, '### ')) {
                    continue;
                }
                $name = trim(substr($line, 4));

                self::assertContains(
                    $name,
                    self::SECTIONS,
                    sprintf(
                        'CHANGELOG.md, under %s: "%s" is not a section of a release. Use one of: %s.',
                        $block['heading'],
                        $name,
                        implode(', ', self::SECTIONS),
                    ),
                );

                self::assertNotContains(
                    $name,
                    $seen,
                    sprintf(
                        'CHANGELOG.md, under %s: a second `### %s` block. Add entries to the '
                        . 'existing section instead — a split section hides half its entries from '
                        . 'anyone who reads down to the first one and stops, and the release roll '
                        . 'carries the split into the published notes.',
                        $block['heading'],
                        $name,
                    ),
                );
                $seen[] = $name;
            }
        }
    }

    public function testBeforeYouUpdateComesFirstInItsBlock(): void
    {
        foreach ($this->blocks() as $block) {
            self::assertFalse(
                self::hasBeforeUpdateLater($block['body']),
                sprintf(
                    'CHANGELOG.md, under %s: `### %s` is not the first section. A user reads it before '
                    . 'anything else (docs/VERSIONING.md "Before You Update").',
                    $block['heading'],
                    self::BEFORE_UPDATE,
                ),
            );
        }
    }

    public function testBeforeYouUpdateIsFoundWhereverItStands(): void
    {
        $before = ['### ' . self::BEFORE_UPDATE, '', '- **API — A.** a', ''];
        $added  = ['### Added', '', '- **UI — B.** b', ''];

        self::assertFalse(self::hasBeforeUpdateLater([...$before, ...$added]));
        self::assertFalse(self::hasBeforeUpdateLater($added));
        self::assertTrue(self::hasBeforeUpdateLater([...$added, ...$before]));
        self::assertTrue(self::hasBeforeUpdateLater([...$before, ...$added, ...$before]));
    }

    /** @param list<string> $body */
    private static function hasBeforeUpdateLater(array $body): bool
    {
        return in_array(self::BEFORE_UPDATE, array_slice(self::sections($body), 1), true);
    }

    /**
     * @param list<string> $body
     * @return list<string>
     */
    private static function sections(array $body): array
    {
        $sections = [];
        foreach ($body as $line) {
            if (str_starts_with($line, '### ')) {
                $sections[] = trim(substr($line, 4));
            }
        }

        return $sections;
    }

    /**
     * `CHANGELOG.md` merges by union, so a branch cut before a release that changed a line under
     * Unreleased gives every entry the release moved back under Unreleased, with no conflict. An entry
     * whose title a dated block holds too is such a one, and its line is deleted under Unreleased.
     */
    public function testNoEntryUnderUnreleasedIsInARelease(): void
    {
        $blocks = $this->blocks();
        $released = array_values(array_filter($blocks, static fn(array $block): bool => $block['heading'] !== self::UNRELEASED));
        self::assertGreaterThan(100, count(self::titles(array_merge(...array_column($released, 'body')))), 'The check read too few titles, so the shape of CHANGELOG.md has drifted from what it reads.');

        self::assertSame([], self::movedBack($blocks), 'CHANGELOG.md holds an entry under ' . self::UNRELEASED . ' that a release holds too. A merge of a branch cut before that release put it back. Delete it under ' . self::UNRELEASED . '.');
    }

    /** An entry a merge gave back is found by its title over two lines too, whatever its text and its section, and named with its block. */
    public function testAnEntryAMergeGaveBackIsNamedWithItsBlock(): void
    {
        $blocks = [
            ['heading' => self::UNRELEASED, 'line' => 1, 'body' => ['### Added', '', '- **UI — New thing.** a', '', '### Fixed', '', '- **Tasks — A title that runs over', '  two lines.** Another text.', '']],
            ['heading' => '## [0.3.0-beta] - 2026-12-23', 'line' => 9, 'body' => ['### Changed', '', '- **Tasks — A title that runs', '  over two lines.** b', '']],
            ['heading' => '## [0.2.0-beta] - 2026-12-10', 'line' => 14, 'body' => ['### Added', '', '- **UI — An old thing.** c', '']],
        ];

        self::assertSame(['Tasks — A title that runs over two lines. is in ## [0.3.0-beta] - 2026-12-23 too'], self::movedBack($blocks));
        self::assertSame([], self::movedBack([$blocks[1], $blocks[2]]), 'Two releases are not compared.');
    }

    /**
     * The entries under Unreleased whose title a dated block holds too, each with that block.
     *
     * @param list<array{heading: string, line: int, body: list<string>}> $blocks
     * @return list<string>
     */
    private static function movedBack(array $blocks): array
    {
        $unreleased = [];
        $in = [];
        foreach ($blocks as $block) {
            foreach (self::titles($block['body']) as $title) {
                if ($block['heading'] === self::UNRELEASED) {
                    $unreleased[] = $title;
                } else {
                    $in[$title] ??= $block['heading'];
                }
            }
        }

        return array_map(
            static fn(string $title): string => $title . ' is in ' . $in[$title] . ' too',
            array_values(array_filter($unreleased, static fn(string $title): bool => isset($in[$title]))),
        );
    }

    /**
     * The title of each entry, the bold text that opens it, on one line.
     *
     * @param list<string> $body
     * @return list<string>
     */
    private static function titles(array $body): array
    {
        preg_match_all('/^- \*\*(.+?)\*\*/ms', implode("\n", $body), $found);

        return array_map(static fn(string $title): string => (string) preg_replace('/\s+/', ' ', $title), $found[1]);
    }

    public function testNoSectionIsEmpty(): void
    {
        foreach ($this->blocks() as $block) {
            $current = null;
            $entries = 0;

            foreach ([...$block['body'], '### '] as $line) {
                if (str_starts_with($line, '### ')) {
                    if ($current !== null) {
                        self::assertGreaterThan(
                            0,
                            $entries,
                            sprintf(
                                'CHANGELOG.md, under %s: `### %s` has no entries. An empty section '
                                . 'is a heading that promises something and delivers nothing.',
                                $block['heading'],
                                $current,
                            ),
                        );
                    }
                    $current = trim(substr($line, 4));
                    $entries = 0;
                    continue;
                }
                if ($current !== null && str_starts_with($line, '- ')) {
                    $entries++;
                }
            }
        }
    }

    /**
     * Every entry ends at the end of a sentence, so an entry a merge cut off partway, such as a
     * copy of two lines that stops at "showed" before the next entry, fails here instead of
     * reaching the release notes. An entry runs from its `- ` line over the indented lines below
     * it, a blank line between its paragraphs included, and its last line ends with a full stop,
     * a question mark, or an exclamation mark, which closing asterisks, quotes, or brackets may follow.
     */
    public function testEveryEntryEndsAtTheEndOfASentence(): void
    {
        $checked = 0;
        $start = null;
        $last = '';
        $close = static function (?int $start, string $last) use (&$checked): void {
            if ($start === null) {
                return;
            }
            $checked++;
            self::assertMatchesRegularExpression(
                '/[.!?][*"”\')\]`]*$/u',
                rtrim($last),
                sprintf('CHANGELOG.md line %d opens an entry whose last line stops partway through a sentence: "…%s". A merge may have cut it off.', $start, substr(rtrim($last), -72)),
            );
        };
        foreach ([...$this->lines(), '## '] as $index => $line) {
            if (str_starts_with($line, '- ')) {
                $close($start, $last);
                [$start, $last] = [$index + 1, $line];
            } elseif ($start !== null && str_starts_with($line, ' ') && trim($line) !== '') {
                $last = $line;
            } elseif (trim($line) !== '') {
                $close($start, $last);
                $start = null;
            }
        }

        self::assertGreaterThan(100, $checked, 'The check read too few entries, so the shape of CHANGELOG.md has drifted from what it reads.');
    }

    /**
     * Every bold-lead bullet opens `Category. …`, and the category is a real one.
     *
     * The lead is what makes the file scannable: `[Unreleased]` runs to thousands of lines
     * between releases, and reading the left edge of the page is how anyone answers "did
     * anything change about scanning?". That only works while the words are the same words
     * every time. `Scan`, `Scanner` and `Scanning` as three spellings of one category is
     * exactly the drift this catches, and it is invisible to a human reader who was not
     * looking for it.
     *
     * Why this is required-for-all rather than opt-in
     *
     * It was not always: hundreds of entries accumulated under `[Unreleased]` before
     * `docs/COMMIT_GUIDELINES.md` existed, and requiring the form before they were converted
     * would have failed the build on history rather than on anything anybody was writing. That
     * backlog was converted in full (see git history around this commit), so there is no
     * longer a body of pre-guideline entries to protect. A bold-lead bullet with no category.
     * or a misspelled one. Now fails the build immediately, with a message naming the table
     * to pick from. That matters most for an LLM writing the entry: a passing-but-wrong build
     * teaches nothing, a failing one with the fix spelled out does.
     *
     * Why the category pattern is still bounded
     *
     * The pattern matches only a short run of letters, spaces and slashes before the dash,
     * capped at {@see MAX_CATEGORY_LENGTH} characters. A few entries carry a second em dash
     * inside their bold lead for ordinary prose reasons (`Security. \`bin/provision.php\`
     *. One owner for …`). PCRE's backtracking resolves those to the short category before
     * the first dash regardless, so the bound exists to stop the capture running away into a
     * whole sentence, not to exempt anything from the check.
     */
    public function testEveryBoldLeadOpensWithAKnownCategory(): void
    {
        $categories = $this->categories();
        $checked = 0;

        foreach ($this->lines() as $index => $line) {
            if (!str_starts_with($line, '- **')) {
                continue;
            }
            $checked++;

            $matched = preg_match(
                '/^- \*\*([A-Za-z][A-Za-z\/ ]{0,' . (self::MAX_CATEGORY_LENGTH - 1) . '}) — /u',
                $line,
                $m,
            );

            self::assertSame(
                1,
                $matched,
                sprintf(
                    'CHANGELOG.md line %d opens a bold-lead bullet without a `Category — ` '
                    . 'prefix: "%s…". Every entry now opens `**Category — short title.**` — '
                    . 'pick one of: %s (docs/COMMIT_GUIDELINES.md).',
                    $index + 1,
                    substr($line, 0, 72),
                    implode(', ', $categories),
                ),
            );

            $lead = trim($m[1]);

            self::assertContains(
                $lead,
                $categories,
                sprintf(
                    'CHANGELOG.md line %d opens with "%s — ", which is not a category from the '
                    . 'table in docs/COMMIT_GUIDELINES.md (%s). A near-miss spelling is the whole '
                    . 'problem this catches: it renders identically and quietly splits one '
                    . 'category into two.',
                    $index + 1,
                    $lead,
                    implode(', ', $categories),
                ),
            );
        }

        self::assertGreaterThan(
            0,
            $checked,
            'No CHANGELOG.md bullet opens with a bold lead (`- **…**`), so this gate checked '
            . 'nothing at all — either every entry moved to a different shape, or the pattern '
            . 'stopped matching.',
        );
    }

    /**
     * The category vocabulary, read out of `docs/COMMIT_GUIDELINES.md`.
     *
     * The document is the authority rather than a constant here, so there is exactly one
     * place to add a category and no way for the prose people read to disagree with the
     * gate that enforces it. Same arrangement as the version-comparison fixture table:
     * one source, two consumers, and a test that fails if they part company.
     *
     * @return list<string>
     */
    private function categories(): array
    {
        $path = dirname(__DIR__, 3) . '/docs/COMMIT_GUIDELINES.md';
        self::assertFileExists(
            $path,
            'docs/COMMIT_GUIDELINES.md is gone; it holds the category vocabulary this gate reads.',
        );

        $text = (string) file_get_contents($path);
        $start = strpos($text, self::CATEGORIES_BEGIN);
        $end = strpos($text, self::CATEGORIES_END);

        self::assertNotFalse($start, 'docs/COMMIT_GUIDELINES.md has lost its ' . self::CATEGORIES_BEGIN . ' marker.');
        self::assertNotFalse($end, 'docs/COMMIT_GUIDELINES.md has lost its ' . self::CATEGORIES_END . ' marker.');
        self::assertGreaterThan($start, $end, 'docs/COMMIT_GUIDELINES.md has its category markers the wrong way round.');

        $categories = [];
        foreach (explode("\n", substr($text, $start, $end - $start)) as $line) {
            if (preg_match('/^\|\s*\*\*([^*|]+)\*\*\s*\|/', $line, $m) === 1) {
                $categories[] = trim($m[1]);
            }
        }

        self::assertGreaterThanOrEqual(
            self::MINIMUM_CATEGORIES,
            count($categories),
            sprintf(
                'Only %d categories were parsed out of docs/COMMIT_GUIDELINES.md. The table rows '
                . 'must read `| **Name** | description |` between the marker comments — if the '
                . 'table was reformatted, this gate silently stopped checking anything.',
                count($categories),
            ),
        );
        self::assertSame(
            array_values(array_unique($categories)),
            $categories,
            'docs/COMMIT_GUIDELINES.md lists a category twice.',
        );

        return $categories;
    }

    /**
     * The dated release blocks, newest first, as `['version' => …, 'date' => …]`.
     *
     * @return list<array{version: string, date: string}>
     */
    private function releases(): array
    {
        $releases = [];
        foreach ($this->blocks() as $block) {
            if (preg_match('/^## \[([^\]]+)\] - (\d{4}-\d{2}-\d{2})$/', $block['heading'], $m) === 1) {
                $releases[] = ['version' => $m[1], 'date' => $m[2]];
            }
        }

        return $releases;
    }
}
