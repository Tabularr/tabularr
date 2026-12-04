<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use PHPUnit\Framework\TestCase;
use Tests\Support\Docs\DocsTree;
use Tests\Support\Docs\PrivateNotes;

/**
 * The public tree names no plan, no record and no plan's decision id, only topic docs.
 *
 * Plans, audits, execution logs and lab notes live in the private notes, so a public file
 * that names one, or cites a decision such as D4 or P13 from one, points at nothing a reader
 * has. A comment cites the topic doc and heading that states the rule instead, or no document
 * when the code is the rule. A record's name is read from the private notes' `plans/` folder,
 * so a clone without the notes checks plan names alone.
 */
final class NoPlanReferencesTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    private const string SELF = 'tests/Unit/Meta/NoPlanReferencesTest.php';

    /**
     * Upstream license texts, copied word for word, and the notices file built from them. A
     * grant number such as P41-RR02188 in one is the upstream author's, not a plan's.
     */
    private const string VERBATIM = '~^(?:deploy/notices/(?:texts|spdx)/|THIRD-PARTY-NOTICES\.txt$)~';

    /** The tree tracks about 9,000 files, so a shorter list means the scan is not reading it. */
    private const int TRACKED_FLOOR = 4000;

    /** `plans/` holds about 280 records, so a shorter list means the read has collapsed. */
    private const int RECORD_FLOOR = 200;

    /** A plan's file name, with or without `.md`, such as one ending in `_PLAN.md`. */
    private const string PLAN_NAME = '/(?<![A-Za-z0-9_])[A-Z][A-Z0-9]*(?:_[A-Z0-9]+)*_PLAN(?:\.md)?(?![A-Za-z0-9_])/';

    /**
     * A decision id from a plan: D, I, P or U and one or two digits. No public id uses those
     * letters, so a codec, a pixel format, a matrix row or a schema version is never one.
     */
    private const string DECISION_ID = '~(?<![A-Za-z0-9_\x5C/.$:#%&@=\x27\x22-])[DIPU]\d{1,2}[a-z]?(?![A-Za-z0-9_\x5C]|::|\.\d)~';

    /** A folder of records under `docs/`. */
    private const string RECORD_FOLDER = '~docs[/\\\\](?:mockups|prototypes)\b~';

    public function testNoPublicFileNamesAPlanOrARecord(): void
    {
        $records = $this->recordPattern(new DocsTree(self::ROOT));
        $offenders = [];
        foreach ($this->publicLines() as $where => $line) {
            $name = $this->namedRecord($line, $records);
            if ($name !== null) {
                $offenders[] = $where . ': ' . $name;
            }
        }

        self::assertSame(
            [],
            $offenders,
            "These lines name a plan or a record, which live in the private notes. Cite the topic doc\n"
            . "and heading that states the rule, or drop the mention when the code is the rule:\n  "
            . implode("\n  ", $offenders),
        );
    }

    public function testNoPublicFileCitesADecisionIdFromAPlan(): void
    {
        $offenders = [];
        foreach ($this->publicLines() as $where => $line) {
            if (preg_match(self::DECISION_ID, $line, $match) === 1) {
                $offenders[] = $where . ': ' . $match[0];
            }
        }

        self::assertSame(
            [],
            $offenders,
            "These lines cite a plan's decision by its id, which names nothing a reader has. Cite the\n"
            . "topic doc and heading that states the rule, or drop the id when the code is the rule:\n  "
            . implode("\n  ", $offenders),
        );
    }

    public function testTheDecisionIdMatcherLeavesCodecsAndPublicIdsAlone(): void
    {
        foreach (['Never a parent (D4).', "the plan's P13 says", 'I7 keeps the data root', 'rows U12 and U13'] as $line) {
            self::assertSame(1, preg_match(self::DECISION_ID, $line), $line);
        }
        $public = [
            'H264 and HEVC', 'a P010 surface', 'D3D11 decode', 'under X11', "'tag' => 'P1'", 'S01E02',
            'matrix row T14', 'schema V58', 'CO10 and CR4', 'the R18 step', 'F14 films', '`$p1`', 'docs/x/D4.png',
        ];
        foreach ($public as $line) {
            self::assertSame(0, preg_match(self::DECISION_ID, $line), $line);
        }
    }

    public function testDocsHoldsTopicDocsAlone(): void
    {
        $tree = new DocsTree(self::ROOT);
        $records = array_values(array_filter(
            $this->trackedFiles(),
            static fn(string $file): bool => $tree->isRecord($file),
        ));

        self::assertSame(
            [],
            $records,
            "docs/ holds topic docs, each with a covers header, and nothing else.\n"
            . "Write a plan, an audit or a mockup in the private notes' plans/ folder:\n  "
            . implode("\n  ", $records),
        );
    }

    public function testTheMatcherFindsPlanNamesAndLeavesIdentifiersAlone(): void
    {
        $records = '/(?<![A-Za-z0-9_])(?:TEST_NOTES)(?:\.md)?(?![A-Za-z0-9_])/';
        $plan = 'SOME' . '_THING_PLAN';

        self::assertSame($plan . '.md', $this->namedRecord('See docs/' . $plan . '.md, D3.', $records));
        self::assertSame($plan, $this->namedRecord(' * ' . $plan . ' SD12 says why.', $records));
        self::assertSame('TEST_NOTES.md', $this->namedRecord('See TEST_NOTES.md.', $records));
        self::assertSame('docs/mockups', $this->namedRecord('<img src="docs/mockups/a.png">', $records));
        self::assertNull($this->namedRecord('    public const string SUBTITLE' . '_PLAN = \'SubtitlePlan\';', $records));
        self::assertNull($this->namedRecord('->withCategory(LogChannel::SUBTITLE' . '_PLAN);', $records));
        self::assertNull($this->namedRecord('self::QUERY' . '_PLAN_SCAN_WATCHLIST', $records));
        self::assertNull($this->namedRecord('See docs/TASK_ENGINE.md "Task identity".', $records));
    }

    /**
     * Every line of every tracked public text file, keyed `path:line`. Records, verbatim
     * upstream texts and this file are left out.
     *
     * @return iterable<string, string>
     */
    private function publicLines(): iterable
    {
        $tree = new DocsTree(self::ROOT);
        $tracked = $this->trackedFiles();
        self::assertGreaterThan(self::TRACKED_FLOOR, count($tracked), 'git ls-files returned only ' . count($tracked) . ' paths.');

        foreach ($tracked as $file) {
            if ($file === self::SELF || $tree->isRecord($file) || preg_match(self::VERBATIM, $file) === 1) {
                continue;
            }
            $contents = @file_get_contents(self::ROOT . '/' . $file);
            if ($contents === false || str_contains($contents, "\0")) {
                continue;
            }
            foreach (explode("\n", $contents) as $index => $line) {
                yield $file . ':' . ($index + 1) => $line;
            }
        }
    }

    /** The first plan or record name `$line` holds, or null. */
    private function namedRecord(string $line, string $records): ?string
    {
        if (preg_match_all(self::PLAN_NAME, $line, $matches, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches[0] as [$name, $offset]) {
                if (!$this->isAnIdentifier($line, $name, $offset)) {
                    return $name;
                }
            }
        }
        if (preg_match($records, $line, $match) === 1 || preg_match(self::RECORD_FOLDER, $line, $match) === 1) {
            return $match[0];
        }

        return null;
    }

    /** A constant spelled like a plan, such as a log channel, is declared with `=` or read through `::`. */
    private function isAnIdentifier(string $line, string $name, int $offset): bool
    {
        $before = substr($line, 0, $offset);
        $after = substr($line, $offset + strlen($name));

        return str_ends_with($before, '::') || preg_match('/^\s*=(?!=)/', $after) === 1;
    }

    /** One pattern matching the name of every record in the private notes or still under `docs/`. */
    private function recordPattern(DocsTree $tree): string
    {
        $names = $tree->recordNames();
        $notes = PrivateNotes::locate(self::ROOT);
        if ($notes !== null) {
            $plans = glob($notes . '/plans/*.md') ?: [];
            self::assertGreaterThan(self::RECORD_FLOOR, count($plans), $notes . '/plans holds ' . count($plans) . ' records, so their names would go unchecked.');
            foreach ($plans as $path) {
                $names[] = basename($path, '.md');
            }
        }
        $names = array_map(static fn(string $name): string => preg_quote($name, '/'), array_unique($names));
        if ($names === []) {
            return '/(?!)/';
        }

        return '/(?<![A-Za-z0-9_])(?:' . implode('|', $names) . ')(?:\.md)?(?![A-Za-z0-9_])/';
    }

    /** @return list<string> */
    private function trackedFiles(): array
    {
        $output = [];
        $status = 0;
        exec('git -C ' . escapeshellarg((string) realpath(self::ROOT)) . ' ls-files 2>&1', $output, $status);
        if ($status !== 0 || $output === []) {
            self::markTestSkipped('git ls-files unavailable here: ' . implode(' ', $output));
        }

        return $output;
    }
}
