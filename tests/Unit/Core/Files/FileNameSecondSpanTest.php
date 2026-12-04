<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\FileNameShortener;
use App\Core\Files\LongNameMode;
use App\Core\Files\LongNamePolicy;
use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/** A second title span fits episode names after the episode title reaches its minimum. */
final class FileNameSecondSpanTest extends TestCase
{
    use AssertsResults;

    private const string SERIES = 'Badger Does Not Dream of Paper Moon S...';
    private const string TAGS = '[CMv1 CR Repack3 v4][WEBDL-1080p v4][8bit][x264][EAC3 2.0][JA+EN]';
    private const string FORMAT = '{Series TitleYear} - S{season:00}E{episode:00} - {absolute:000} - {[Custom Formats]}{[Quality Full]}{[Mediainfo VideoBitDepth]}{[Mediainfo VideoCodec]}{[Mediainfo AudioCodec}{ Mediainfo AudioChannels]}{[Mediainfo AudioLanguages]} - {Episode Title} {-Release Group}';

    /** @return iterable<string, array{string, string, string}> */
    public static function loggedNames(): iterable
    {
        foreach (['S01E06 - 006' => 'This World You Chose', 'S01E08 - 008' => 'Wash It All Away on a Stormy Night', 'S01E12 - 012' => 'Life Is a Never-Ending Dream'] as $marker => $title) {
            foreach (['scan' => '', 'configured' => self::FORMAT] as $kind => $format) {
                yield $marker . ' ' . $kind => [$marker, $title, $format];
            }
        }
    }

    #[DataProvider('loggedNames')]
    public function testTheThreeLogNamesFitWithBothTitlesCut(string $marker, string $title, string $format): void
    {
        $name = self::SERIES . ' (2018) - ' . $marker . ' - ' . self::TAGS . ' - ' . $title . ' -Foxteam.mkv';
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit(str_repeat('s', 110), $name, LongNameMode::FitWindowsPaths, LongNamePolicy::SETTINGS_REFERENCE, [], clientFolder: str_repeat('c', 94), namingFormat: $format));
        self::assertSame('Badger Does Not Dream of Paper Moon... (2018) - ' . $marker . ' - ' . self::TAGS . ' - ' . substr($title, 0, 6) . '... -Foxteam.mkv', $fit->name);
        self::assertSame(258, $fit->clientPathUnits + $fit->reservedPathUnits);
        self::assertSame(2, substr_count($fit->name, '...'));
        self::assertTrue($fit->shortened);
        $again = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('', $fit->name, LongNameMode::FitWindowsPaths, LongNamePolicy::SETTINGS_REFERENCE, [], clientFolder: str_repeat('c', 94), namingFormat: $format));
        self::assertSame($fit->name, $again->name);
        self::assertFalse($again->shortened);
    }

    public function testTheFirstSpanAloneKeepsItsExistingSpelling(): void
    {
        $name = self::SERIES . ' (2018) - S01E06 - 006 - ' . self::TAGS . ' - This World You Chose -Foxteam.mkv';
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('', $name, LongNameMode::FitWindowsPaths, LongNamePolicy::SETTINGS_REFERENCE, [], clientFolder: str_repeat('c', 90)));
        self::assertSame(self::SERIES . ' (2018) - S01E06 - 006 - ' . self::TAGS . ' - This Worl... -Foxteam.mkv', $fit->name);
    }

    public function testBothMinimumTitlesStillRefuseWithoutRoom(): void
    {
        $name = 'Recognizable series name (2020) - S01E01 - Episode title [CMv1].mkv';
        $result = (new FileNameShortener(HostPlatform::Linux))->fit('', $name, LongNameMode::FitWindowsPaths, LongNamePolicy::SETTINGS_REFERENCE, [], windowsPathLimit: 60);
        self::assertTrue($result->isFileSystemFailure());
        self::assertStringContainsString('The protected tokens and both minimum titles cannot fit.', $result->getMessage());
        self::assertStringEndsWith('See ' . LongNamePolicy::SETTINGS_REFERENCE . '.', $result->getMessage());
    }

    public function testAMovieKeepsItsSingleSpanMinimum(): void
    {
        $name = 'A recognizable movie title with many more words (2020) [CMv1].mkv';
        $shortener = new FileNameShortener(HostPlatform::Linux);
        $fit = self::assertSucceeded($shortener->fit('', $name, LongNameMode::FitWindowsPaths, LongNamePolicy::SETTINGS_REFERENCE, windowsPathLimit: 57));
        self::assertSame('A recognizable movie title with many... (2020) [CMv1].mkv', $fit->name);
        self::assertTrue($shortener->fit('', $name, LongNameMode::FitWindowsPaths, LongNamePolicy::SETTINGS_REFERENCE, windowsPathLimit: 45)->isFileSystemFailure());
    }

    public function testRefuseLeavesOtherWithinBudgetNamesUnchanged(): void
    {
        $names = [
            'Recognizable series name (2020) - S01E01 - Episode title [CMv1].mkv',
            'A recognizable movie title with many more words (2020) [CMv1].mkv',
            self::SERIES . ' (2018) - S01E06 - 006 - ' . self::TAGS . ' - This World You Chose -Foxteam.mkv',
        ];
        foreach ($names as $name) {
            $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('', $name, LongNameMode::Refuse, LongNamePolicy::SETTINGS_REFERENCE, [], windowsPathLimit: 1));
            self::assertSame($name, $fit->name);
            self::assertFalse($fit->shortened);
            self::assertTrue((new FileNameShortener(HostPlatform::Linux))->fit('', str_repeat('x', 256) . $name, LongNameMode::Refuse, LongNamePolicy::SETTINGS_REFERENCE, [])->isFileSystemFailure());
        }
    }

    public function testAnAlreadyMinimalEpisodeTitleLetsTheSeriesFit(): void
    {
        $name = 'Luna Archive - Stella Luna Hikari Luna... (2020) - S02E02 - 015 - [CMv1][HDTV-1080p][10bit][x265][AAC 2.0][EN+JA] - ... -FirstSub&OtherRec&GroupHome.mkv';
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('', $name, LongNameMode::FitWindowsPaths, LongNamePolicy::SETTINGS_REFERENCE, [], clientFolder: str_repeat('c', 103)));
        self::assertSame('Luna Archive - Stella Luna Hika... (2020) - S02E02 - 015 - [CMv1][HDTV-1080p][10bit][x265][AAC 2.0][EN+JA] - ... -FirstSub&OtherRec&GroupHome.mkv', $fit->name);
    }

    public function testTheSeriesMinimumCountsCharactersAndProtectsLeadingTags(): void
    {
        $series = str_repeat('語😀', 15);
        $tail = ' - S01E01 - abcde... [CMv1] -GRP.mkv';
        $name = '[tag]{id} ' . $series . $tail;
        $shortener = new FileNameShortener(HostPlatform::Linux);
        $fit = self::assertSucceeded($shortener->fit('', $name, LongNameMode::FitWindowsPaths, LongNamePolicy::SETTINGS_REFERENCE, windowsPathLimit: 79));
        self::assertSame('[tag]{id} ' . str_repeat('語😀', 10) . '...' . $tail, $fit->name);
        self::assertTrue(mb_check_encoding($fit->name, 'UTF-8'));
        self::assertTrue($shortener->fit('', $name, LongNameMode::FitWindowsPaths, LongNamePolicy::SETTINGS_REFERENCE, windowsPathLimit: 78)->isFileSystemFailure());
    }

    public function testAConfiguredTitleBeforeTheMarkerIsNotCutTwice(): void
    {
        $name = str_repeat('s', 30) . ' - A long episode title - S01E01 [CMv1].mkv';
        $expected = str_repeat('s', 20) . '... - A lon... - S01E01 [CMv1].mkv';
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('', $name, LongNameMode::FitWindowsPaths, LongNamePolicy::SETTINGS_REFERENCE, windowsPathLimit: strlen($expected), namingFormat: '{Series Title} - {Episode Title} - S{season:00}E{episode:00} [{Custom Formats}]'));
        self::assertSame($expected, $fit->name);
    }

    /** Refuse checks the component budget and leaves names within it unchanged. */
    #[DataProvider('loggedNames')]
    public function testRefuseKeepsItsExistingComponentOnlyBudget(string $marker, string $title, string $format): void
    {
        $name = self::SERIES . ' (2018) - ' . $marker . ' - ' . self::TAGS . ' - ' . $title . ' -Foxteam.mkv';
        $fit = self::assertSucceeded((new FileNameShortener(HostPlatform::Linux))->fit('', $name, LongNameMode::Refuse, LongNamePolicy::SETTINGS_REFERENCE, [], windowsPathLimit: 1, namingFormat: $format));
        self::assertSame($name, $fit->name);
        self::assertFalse($fit->shortened);
        $tooLong = str_repeat('Series ', 40) . $name;
        $refused = (new FileNameShortener(HostPlatform::Linux))->fit('', $tooLong, LongNameMode::Refuse, LongNamePolicy::SETTINGS_REFERENCE, [], namingFormat: $format);
        self::assertTrue($refused->isFileSystemFailure());
        self::assertSame('The name needs ' . (strlen($tooLong) + 10) . ' UTF-8 bytes including sidecars. Its limit is 255 bytes. See ' . LongNamePolicy::SETTINGS_REFERENCE . '.', $refused->getMessage());
    }
}
