<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;
use Tests\Support\Gate\LandsInARepository;

require_once dirname(__DIR__, 3) . '/tools/gate/load.php';

/** A merge brings the entries of a changelog section that it holds twice under one heading. */
final class GateChangelogTest extends TestCase
{
    use LandsInARepository;

    private const string RELEASED = "## [0.1.0] - 2026-12-01\n\n### Fixed\n\n- **UI — Old.** It is out.\n\n### Fixed\n\n- **UI — Older.** It is out too.\n";

    public function testTheEntriesOfASecondHeadingFollowThoseOfTheFirst(): void
    {
        $joined = \GateChangelog::joined("# Changelog\n\n## [Unreleased]\n\n### Added\n\n- **UI — A.** One\n  and more.\n\n### Fixed\n\n- **UI — B.** Two.\n\n### Fixed\n\n- **UI — C.** Three.\n\n### Added\n\n- **UI — D.** Four.\n\n" . self::RELEASED);

        self::assertSame([
            'text' => "# Changelog\n\n## [Unreleased]\n\n### Added\n\n- **UI — A.** One\n  and more.\n- **UI — D.** Four.\n\n### Fixed\n\n- **UI — B.** Two.\n- **UI — C.** Three.\n\n" . self::RELEASED,
            'sections' => ['Fixed', 'Added'],
        ], $joined);
    }

    public function testBeforeYouUpdateStaysTheFirstSection(): void
    {
        $joined = \GateChangelog::joined("## [Unreleased]\n\n### Fixed\n\n- a\n\n### Before You Update\n\n- b\n\n### Fixed\n\n- c\n");

        self::assertSame("## [Unreleased]\n\n### Before You Update\n\n- b\n\n### Fixed\n\n- a\n- c\n", $joined['text'] ?? null);
    }

    /** A release's notes are published, so a heading that stands twice in one is left. */
    public function testATextWithEachSectionOnceIsLeftAsItIs(): void
    {
        self::assertNull(\GateChangelog::joined("## [Unreleased]\n\n### Fixed\n\n- a\n\n" . self::RELEASED));
        self::assertNull(\GateChangelog::joined("# Changelog\n"));
    }

    public function testALandingJoinsWhatTwoBranchesAddedAndSaysSo(): void
    {
        $this->commit(['.gitattributes' => "CHANGELOG.md merge=union\n", 'CHANGELOG.md' => "# Changelog\n\n## [Unreleased]\n\n### Added\n\n- **UI — Base.** It is there.\n\n" . self::RELEASED], 'a changelog');
        $before = (string) file_get_contents($this->root . '/repo/CHANGELOG.md');
        // Each side adds the section, with an entry whose lines differ, so the union keeps both headings.
        $this->branch('one', ['CHANGELOG.md' => str_replace("there.\n\n", "there.\n\n### Fixed\n\n- **UI — One.** It is first.\n\n", $before)]);
        $this->branch('two', ['CHANGELOG.md' => str_replace("there.\n\n", "there.\n- **UI — Between.** It is new.\n\n### Fixed\n\n- **UI — Two.** It is second.\n\n", $before)]);

        self::assertSame(0, $this->land('one')['exit']);
        $result = $this->land('two');

        self::assertSame(0, $result['exit'], $result['out']);
        self::assertStringContainsString('gate: the merge held `### Fixed` more than once in CHANGELOG.md, so it brings their entries under one heading each. No entry is lost.', $result['out']);
        $landed = $this->git('show', 'develop:CHANGELOG.md');
        self::assertSame(1, substr_count(explode('## [0.1.0]', $landed)[0], '### Fixed'), $landed);
        foreach (['Base', 'Between', 'One', 'Two', 'Old', 'Older'] as $entry) {
            self::assertSame(1, substr_count($landed, '**UI — ' . $entry . '.**'), $entry);
        }
        self::assertStringContainsString("\nJoined-section: Fixed", $this->git('log', '-1', '--format=%B', 'develop'));
    }
}
