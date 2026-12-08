<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration;

use App\Core\Database\Migration\TrunkSchemaSteps;
use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\TestCase;

/**
 * A checkout's schema steps are compared with the trunk's files at the same paths, by contents,
 * so a step the trunk lacks, and a step with the trunk's version number but other contents, are
 * both named.
 */
final class TrunkSchemaStepsTest extends TestCase
{
    public function testTheTrunksBlobsAreReadFromItsTreeListing(): void
    {
        $listing = "100644 blob 1111111111111111111111111111111111111111\tsrc/Core/Database/Migration/Steps/V311EpisodeTitleMatches.php\r\n"
            . "100644 blob 2222222222222222222222222222222222222222\tsrc/Core/Database/Migration/Steps/V310Other.php\n"
            . "040000 tree 3333333333333333333333333333333333333333\tsrc/Core/Database/Migration/Steps/Nested\n";

        self::assertSame([
            'src/Core/Database/Migration/Steps/V311EpisodeTitleMatches.php' => '1111111111111111111111111111111111111111',
            'src/Core/Database/Migration/Steps/V310Other.php' => '2222222222222222222222222222222222222222',
        ], TrunkSchemaSteps::treeBlobs($listing));
    }

    public function testAStepFileIsNamedRelativeToTheCheckout(): void
    {
        self::assertSame('src/Core/Database/Migration/Steps/V1.php', TrunkSchemaSteps::relativeTo('S:\\Trees\\feature', 's:/trees/feature/src/Core/Database/Migration/Steps/V1.php', true));
        self::assertNull(TrunkSchemaSteps::relativeTo('/trees/feature', '/trees/Feature/src/V1.php', false));
        self::assertNull(TrunkSchemaSteps::relativeTo('/trees/feature', '/trees/feature-two/src/V1.php', false));
    }

    /**
     * A step develop has, with the same contents, may run. A step develop lacks, and a step with
     * develop's version number but other contents, as two branches each hold a different step
     * 311, may not, and neither may a step outside the checkout.
     */
    public function testOnlyStepsTheTrunkHoldsWithTheSameContentsMayRun(): void
    {
        $trunk = ['Steps/V310Landed.php' => 'aaa', 'Steps/V311EpisodeTitleMatches.php' => 'bbb'];
        $steps = [
            'V310Landed' => 'Steps/V310Landed.php',
            'V311StagedSplitReviewRows' => 'Steps/V311StagedSplitReviewRows.php',
            'V311EpisodeTitleMatches' => 'Steps/V311EpisodeTitleMatches.php',
            'Elsewhere' => null,
        ];
        $tree = [
            'Steps/V310Landed.php' => 'aaa',
            'Steps/V311StagedSplitReviewRows.php' => 'ccc',
            'Steps/V311EpisodeTitleMatches.php' => 'edited',
        ];

        self::assertSame(
            ['V311StagedSplitReviewRows', 'V311EpisodeTitleMatches', 'Elsewhere'],
            TrunkSchemaSteps::stepsTrunkLacks($steps, $trunk, $tree),
        );
        self::assertSame([], TrunkSchemaSteps::stepsTrunkLacks(['V310Landed' => 'Steps/V310Landed.php'], $trunk, $tree));
    }

    /** Master counts when the repository has no develop, and the comparison names the trunk it used. */
    public function testTheFirstTrunkThatExistsIsComparedWith(): void
    {
        $asked = [];
        /** @param list<string> $arguments */
        $git = static function (string $checkout, array $arguments, string $input) use (&$asked): ?string {
            $asked[] = implode(' ', array_filter($arguments, 'is_string'));

            return match (true) {
                $arguments === ['rev-parse', '--verify', '--quiet', 'refs/heads/develop'] => null,
                $arguments[0] === 'rev-parse' => "abc\n",
                $arguments[0] === 'ls-tree' => "100644 blob aaa\tsrc/Steps/V1.php\n",
                default => "aaa\nbbb\n",
            };
        };

        $compared = (new TrunkSchemaSteps($git))->compare('C:/trees/feature', ['V1' => 'C:/trees/feature/src/Steps/V1.php', 'V2' => 'C:/trees/feature/src/Steps/V2.php'], true);

        self::assertSame(['trunk' => 'master', 'lacking' => ['V2']], $compared);
        self::assertSame('ls-tree -r master -- src/Steps', $asked[2]);
    }

    public function testAGitThatFailsIsAReasonAndNotAPass(): void
    {
        $git = static fn(string $checkout, array $arguments, string $input): ?string => $arguments[0] === 'rev-parse' ? "abc\n" : null;

        $compared = (new TrunkSchemaSteps($git))->compare('C:/trees/feature', ['V1' => 'C:/trees/feature/src/Steps/V1.php'], true);

        self::assertSame("Git could not compare this worktree's schema steps with develop's, so it does not open the shared database copy.", $compared);
    }

    /** The real git, in this checkout, answers for every step of it. */
    public function testTheRealGitComparesThisCheckout(): void
    {
        $root = dirname(__DIR__, 5);
        $compared = (new TrunkSchemaSteps())->compare($root, ['Self' => __FILE__], HostPlatform::current()->isWindows());

        self::assertIsArray($compared, is_string($compared) ? $compared : '');
        self::assertContains($compared['trunk'], TrunkSchemaSteps::TRUNKS);
    }
}
