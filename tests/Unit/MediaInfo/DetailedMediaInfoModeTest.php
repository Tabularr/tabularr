<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo;

use App\Config\SettingsRegistry;
use App\Core\Utils\NameMark;
use App\MediaInfo\DetailedMediaInfoMode;
use App\MediaInfo\MediaInfoParseSpeed;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Detailed MediaInfo has three options. Automatic lets a scan that finds up to 100 new files read
 * them in detail and reads a larger find fast, with the detailed read afterwards. Fast Scan Only
 * reads fast and never in detail, and During the Scan reads every file in detail during the scan.
 */
final class DetailedMediaInfoModeTest extends TestCase
{
    /** @return iterable<string, array{string, DetailedMediaInfoMode, MediaInfoParseSpeed, bool, int}> */
    public static function storedValues(): iterable
    {
        yield 'automatic' => ['auto', DetailedMediaInfoMode::Automatic, MediaInfoParseSpeed::Fast, true, 100];
        yield 'fast scan only' => ['never', DetailedMediaInfoMode::Never, MediaInfoParseSpeed::Fast, false, 0];
        yield 'detailed during the scan' => ['scan', DetailedMediaInfoMode::DuringTheScan, MediaInfoParseSpeed::Standard, true, 0];
        yield 'empty reads as the default' => ['', DetailedMediaInfoMode::Automatic, MediaInfoParseSpeed::Fast, true, 100];
        yield 'the retired After a Fast Scan reads as the default' => ['after', DetailedMediaInfoMode::Automatic, MediaInfoParseSpeed::Fast, true, 100];
    }

    #[DataProvider('storedValues')]
    public function testAStoredValueSaysHowAScanReadsAndWhetherTheBackgroundReadRuns(string $stored, DetailedMediaInfoMode $mode, MediaInfoParseSpeed $scanSpeed, bool $background, int $limit): void
    {
        $read = DetailedMediaInfoMode::fromStored($stored);

        self::assertSame([$mode, $scanSpeed, $background, $limit], [$read, $read->scanSpeed(), $read->readsInBackground(), $read->detailedScanLimit()]);
    }

    public function testTheRegistryDefaultIsAutomatic(): void
    {
        self::assertSame(DetailedMediaInfoMode::Automatic->value, SettingsRegistry::defaultFor(DetailedMediaInfoMode::SETTING));
    }

    public function testAutomaticSaysWhatAScanDoesWithAFewNewFilesAndWithMany(): void
    {
        self::assertSame('Automatic', DetailedMediaInfoMode::Automatic->label());
        self::assertSame(
            NameMark::fromStars('When a scan finds up to 100 new files, it reads the *Detailed MediaInfo* of each one right away. When it finds more, it reads them fast so they appear sooner, and Tabularr reads the *Detailed MediaInfo* in the background, newest files first.'),
            DetailedMediaInfoMode::Automatic->description(),
        );
    }

    public function testEveryOptionHasANameAndASentence(): void
    {
        foreach (DetailedMediaInfoMode::cases() as $mode) {
            self::assertNotSame('', $mode->label());
            self::assertStringEndsWith('.', $mode->description());
        }
        self::assertSame(['auto', 'never', 'scan'], array_map(static fn(DetailedMediaInfoMode $mode): string => $mode->value, DetailedMediaInfoMode::cases()));
        self::assertStringContainsString('five to fifteen times slower', DetailedMediaInfoMode::DuringTheScan->description());
    }
}
