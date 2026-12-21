<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner\Progress;

use App\Config\SettingsRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The scan's progress bar sums the time its steps declare and knows none of them by name, so a
 * new scan step is a class of its own and a line in {@see \App\Library\Scanner\Progress\ScanStepCatalog},
 * and the reporter, the time it sums, and the lane group stay as they are. Each step declares
 * its own costs, so no cost of a step is a constant of the settings registry.
 */
final class ScanBarKnowsNoStepByNameTest extends TestCase
{
    private const string SRC = __DIR__ . '/../../../../../src/Library/Scanner/';

    /**
     * What names a step: one of the plan's fixed steps, a step's role, a step class, or a cost
     * a step declares.
     */
    private const array NAMES_A_STEP = [
        '/ScanPhase::(reconcile|companions|nfo|mediaInfo|unlisted|merge|mediaManagers|mediaServers|metadataProviders)\(/',
        '/->(mediaServerType|mediaManagerType|metadataProviderType|syncsMusicAlbums|isLaneable|libraryKind|scanWeights)\(/',
        '/\b(WalkStep|CompanionStep|NfoStep|MediaInfoStep|UnlistedFileStep|MergeStep|MediaManagerStep|MediaServerStep|MetadataProviderStep|LaneStep)\b/',
        '/SettingsRegistry::SCAN_\w*COST/',
    ];

    /** @return iterable<string, array{string}> */
    public static function barFiles(): iterable
    {
        yield 'the reporter' => ['ScanProgressReporter.php'];
        yield 'the time it sums' => ['Progress/ScanTimeline.php'];
        yield 'the lane group' => ['Progress/ScanLaneGroup.php'];
    }

    #[DataProvider('barFiles')]
    public function testTheBarNamesNoStep(string $file): void
    {
        $path = self::SRC . $file;
        self::assertFileExists($path);
        $source = (string) file_get_contents($path);

        foreach (self::NAMES_A_STEP as $pattern) {
            self::assertSame(0, preg_match($pattern, $source, $match), sprintf('%s names a step: %s', $file, $match[0] ?? ''));
        }
    }

    public function testNoStepCostIsASettingsConstant(): void
    {
        $costs = array_filter(
            array_keys((new \ReflectionClass(SettingsRegistry::class))->getConstants()),
            static fn(string $name): bool => str_starts_with($name, 'SCAN_') && str_contains($name, 'COST'),
        );

        self::assertSame([], array_values($costs), 'Each scan step declares its own costs.');
    }
}
