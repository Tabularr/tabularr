<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\SourceTree;
use Tests\PHPStan\Rules\WallClockElapsedRule;

/** @extends RuleTestCase<WallClockElapsedRule> */
final class WallClockElapsedRuleTest extends RuleTestCase
{
    private ?WallClockElapsedRule $rule = null;

    protected function getRule(): Rule
    {
        return $this->rule ?? new WallClockElapsedRule('tests/PHPStan/data/wall-clock-elapsed');
    }

    public function testReportsWallClockSubtractionsIncludingQualifiedAndAliasedCalls(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/wall-clock-elapsed/elapsed.php'], [
            [WallClockElapsedRule::MESSAGE, 11],
            [WallClockElapsedRule::MESSAGE, 12],
            [WallClockElapsedRule::MESSAGE, 13],
            [WallClockElapsedRule::MESSAGE, 14],
            [WallClockElapsedRule::MESSAGE, 15],
        ]);
    }

    public function testAllowsOnlyTheDocumentedExpressionAtTheDocumentedPath(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/wall-clock-elapsed/Backup/BackupService.php'], [
            [WallClockElapsedRule::MESSAGE, 12],
        ]);
    }

    public function testDefaultScopeExcludesTestFixtures(): void
    {
        $this->rule = new WallClockElapsedRule();
        $this->analyse([__DIR__ . '/../../PHPStan/data/wall-clock-elapsed/elapsed.php'], []);
    }

    public function testDefaultScopeInspectsProductionAndAnEmptyAllowlistRejectsItsWallClockCase(): void
    {
        $this->rule = new WallClockElapsedRule(wallClockCases: []);
        $this->analyse([__DIR__ . '/../../../src/Core/Process/ProcessLeaseStatus.php'], [
            [WallClockElapsedRule::MESSAGE, 59],
        ]);
    }

    public function testLocalAliasesRespectAssignmentsAndFunctionBoundaries(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/wall-clock-elapsed/aliases.php'], [
            [WallClockElapsedRule::MESSAGE, 12],
            [WallClockElapsedRule::MESSAGE, 14],
            [WallClockElapsedRule::MESSAGE, 16],
            [WallClockElapsedRule::MESSAGE, 18],
            [WallClockElapsedRule::MESSAGE, 20],
            [WallClockElapsedRule::MESSAGE, 45],
            [WallClockElapsedRule::MESSAGE, 48],
            [WallClockElapsedRule::MESSAGE, 59],
            [WallClockElapsedRule::MESSAGE, 74],
            [WallClockElapsedRule::MESSAGE, 86],
            [WallClockElapsedRule::MESSAGE, 88],
            [WallClockElapsedRule::MESSAGE, 89],
            [WallClockElapsedRule::MESSAGE, 90],
        ]);
    }

    public function testAliasAllowlistRequiresBothThePathAndTheExpression(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/wall-clock-elapsed/ImageCache/IconCacheStore.php'], [
            [WallClockElapsedRule::MESSAGE, 11],
        ]);
        $this->analyse([__DIR__ . '/../../PHPStan/data/wall-clock-elapsed/ImageCache/OtherStore.php'], [
            [WallClockElapsedRule::MESSAGE, 10],
        ]);
    }

    public function testNonElapsedAliasesDoNotFire(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/wall-clock-elapsed/non-elapsed-aliases.php'], []);
    }

    public function testLocalAliasesOutsideTheSourceScopeAreExcluded(): void
    {
        $this->rule = new WallClockElapsedRule();
        $this->analyse([__DIR__ . '/../../PHPStan/data/wall-clock-elapsed/aliases.php'], []);
    }

    public function testEveryAllowlistedExpressionExistsAndCarriesAReason(): void
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $finder = new NodeFinder();
        $printer = new Standard();
        foreach (WallClockElapsedRule::WALL_CLOCK_CASES as $file => $cases) {
            $source = file_get_contents(SourceTree::repositoryRoot() . '/src/' . $file);
            self::assertIsString($source);
            $nodes = $parser->parse($source);
            self::assertNotNull($nodes);
            $subtractions = $finder->findInstanceOf($nodes, Node\Expr\BinaryOp\Minus::class);
            $expressions = array_map($printer->prettyPrintExpr(...), $subtractions);
            foreach ($cases as $expression => $reason) {
                self::assertNotSame('', trim($reason));
                self::assertContains($expression, $expressions, $file);
            }
        }
    }

    public function testCapturedAliasesAndPropertiesCarryTheirClockAcrossScopes(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/wall-clock-elapsed/captured-and-properties.php'], [
            [WallClockElapsedRule::MESSAGE, 13],
            [WallClockElapsedRule::MESSAGE, 18],
            [WallClockElapsedRule::MESSAGE, 21],
            [WallClockElapsedRule::MESSAGE, 31],
            [WallClockElapsedRule::MESSAGE, 37],
            [WallClockElapsedRule::MESSAGE, 48],
            [WallClockElapsedRule::MESSAGE, 54],
        ]);
    }

    public function testCapturesAndPropertiesKeepOverwritesAndClassBoundaries(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/wall-clock-elapsed/non-elapsed-captures-and-properties.php'], []);
    }
}
