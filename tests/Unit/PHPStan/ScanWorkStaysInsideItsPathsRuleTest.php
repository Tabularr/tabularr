<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\ScanWorkStaysInsideItsPathsRule;

/**
 * @extends RuleTestCase<ScanWorkStaysInsideItsPathsRule>
 */
final class ScanWorkStaysInsideItsPathsRuleTest extends RuleTestCase
{
    private const string DATA = __DIR__ . '/../../PHPStan/data/scan-fence/';

    private const string SEE = ' See docs/LIBRARY_SCAN_CONTRACT.md "A scan over selected paths stays inside them".';

    private ?ScanWorkStaysInsideItsPathsRule $rule = null;

    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/../../PHPStan/scan-fence.neon'];
    }

    protected function getRule(): Rule
    {
        return $this->rule ?? new ScanWorkStaysInsideItsPathsRule(
            $this->createReflectionProvider(),
            ['App\Fixture\ScanFence\Scanner'],
            ['App\Fixture\ScanFence\Server'],
            [],
            'App\Fixture\ScanFence\Scanner\Fence',
            'App\Fixture\ScanFence\Scanner\Paths',
            ['App\Fixture\ScanFence\Server\Sync::allowedPaths' => 'The fixture sends no request.'],
        );
    }

    public function testScanCodeHandsAServiceOnlyTheFence(): void
    {
        $this->analyse(
            [self::DATA . 'fence.php', self::DATA . 'server.php', self::DATA . 'scan-code.php'],
            [
                [self::plain('Sync::readPaths', 'titlePaths'), 14],
                [self::notGiven('Sync::readWithOptionalFence', 'fence'), 18],
                [self::plain('Sync::readWithOptionalFence', 'fence'), 19],
                [self::plain('Sync::readFolder', 'folder'), 21],
                [self::plain('Sync::fromRoots', 'roots'), 23],
                [self::plain('Request::__construct', 'pendingTitlePaths'), 24],
            ],
        );
    }

    public function testOnlyScanCodeBuildsAFenceOverSelectedPaths(): void
    {
        $built = 'Only scan code under App\Fixture\ScanFence\Scanner builds a fence over selected paths, because a fence must hold what a scan was given. Use ScanFence::everyLibrary() outside a scan.' . self::SEE;

        $this->analyse(
            [self::DATA . 'fence.php', self::DATA . 'server.php', self::DATA . 'elsewhere.php'],
            [
                [$built, 16],
                [$built, 17],
            ],
        );
    }

    /**
     * The default namespaces and classes are the app's own, which a rule pointed at names that
     * matched nothing would pass every case above while checking no file. The real scan runner
     * holds no plain handoff, so a copy of the rule that allows nothing still finds the calls it
     * allows by name in the real tree, which proves it reads the real scan code.
     */
    public function testTheDefaultsReachTheRealScanCode(): void
    {
        $this->rule = new ScanWorkStaysInsideItsPathsRule($this->createReflectionProvider(), allowed: []);

        $errors = $this->gatherAnalyserErrors([__DIR__ . '/../../../src/Library/Scanner/ScanEnrichmentRunner.php']);

        self::assertNotSame([], $errors);
        foreach ($errors as $error) {
            self::assertStringStartsWith('Scan code hands App\\', $error->getMessage());
        }
    }

    public function testTheRealTreeKeepsEveryHandoffInsideTheFence(): void
    {
        $this->rule = new ScanWorkStaysInsideItsPathsRule($this->createReflectionProvider());

        $this->analyse([
            __DIR__ . '/../../../src/Library/Scanner/ScanEnrichmentRunner.php',
            __DIR__ . '/../../../src/Library/Scanner/ScanChangeFeedStep.php',
            __DIR__ . '/../../../src/Library/Scanner/Parallel/EnrichmentLaneRunner.php',
            __DIR__ . '/../../../src/Library/Scanner/Parallel/MetadataProviderLaneRunner.php',
        ], []);
    }

    /** Every allowed call names a class and a method that exist, so a renamed one is not allowed by a stale name. */
    public function testEveryAllowedCallStillExists(): void
    {
        foreach (array_keys(ScanWorkStaysInsideItsPathsRule::ALLOWED) as $allowed) {
            $parts = explode('::', $allowed);
            self::assertTrue(method_exists($parts[0], $parts[1]), $allowed . ' names no method.');
            if (isset($parts[2])) {
                $names = array_map(static fn(\ReflectionParameter $p): string => $p->getName(), (new \ReflectionMethod($parts[0], $parts[1]))->getParameters());
                self::assertContains($parts[2], $names, $allowed . ' names no parameter.');
            }
        }
    }

    private static function plain(string $method, string $parameter): string
    {
        return 'Scan code hands App\Fixture\ScanFence\Server\\' . $method . '() plain paths in $' . $parameter
            . '. Hand it the scan\'s ScanFence or the ScanPaths the fence selected, so the pass reads nothing outside the scan\'s paths.' . self::SEE;
    }

    private static function notGiven(string $method, string $parameter): string
    {
        return 'Scan code calls App\Fixture\ScanFence\Server\\' . $method . '() without its $' . $parameter
            . ', so the pass would read every library. Hand it the scan\'s ScanFence.' . self::SEE;
    }
}
