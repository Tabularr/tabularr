<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Facts;

use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Subtitles\Embedding\SidecarSubtitleScanner;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\Tasks\Facts\SubtitleFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** SubtitleFiles answers the subtitle files beside a video as arrays of scalars. */
final class SubtitleFilesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testEachFileBesideTheVideoComesWithItsNamesLanguageAndFlag(): void
    {
        $dir = $this->createTemporaryDirectory('subtitle-files');
        foreach (['Film.mkv', 'Film.en.srt', 'Film.fr.forced.ass', 'Film.srt', 'Film.en.txt', 'Other.en.srt'] as $name) {
            file_put_contents($dir . '/' . $name, 'x');
        }

        $files = (new SubtitleFiles(new SidecarSubtitleScanner(), new SubtitleNameParser(new LanguageUtils())))->beside($dir . '/Film.mkv')->getValue();

        $byName = array_column($files, null, 'name');
        ksort($byName);
        self::assertSame(['Film.en.srt', 'Film.fr.forced.ass', 'Film.srt'], array_keys($byName));
        self::assertSame(['en', false], [$byName['Film.en.srt']['language'], $byName['Film.en.srt']['forced']]);
        self::assertSame(['fr', true], [$byName['Film.fr.forced.ass']['language'], $byName['Film.fr.forced.ass']['forced']]);
        self::assertSame('', $byName['Film.srt']['language']);
    }

    /** Every subtitle format Tabularr lists and moves with a video is a subtitle file beside it, SAMI and TTML included. */
    public function testEverySubtitleFormatTheCatalogNamesIsListed(): void
    {
        $dir = $this->createTemporaryDirectory('subtitle-files');
        foreach (['Film.mkv', 'Film.en.smi', 'Film.en.ttml', 'Film.en.dfxp', 'Film.en.sbv', 'Film.en.vtt'] as $name) {
            file_put_contents($dir . '/' . $name, 'x');
        }

        $files = (new SubtitleFiles(new SidecarSubtitleScanner(), new SubtitleNameParser(new LanguageUtils())))->beside($dir . '/Film.mkv')->getValue();
        $names = array_column($files, 'name');
        sort($names);

        self::assertSame(['Film.en.dfxp', 'Film.en.sbv', 'Film.en.smi', 'Film.en.ttml', 'Film.en.vtt'], $names);
    }

    public function testAFolderThatCannotBeListedIsAFailureAndNotNoSubtitles(): void
    {
        $beside = (new SubtitleFiles(new SidecarSubtitleScanner(), new SubtitleNameParser(new LanguageUtils())))->beside($this->createTemporaryDirectory('subtitle-files') . '/gone/Film.mkv');

        self::assertTrue($beside->isFailure());
        self::assertStringStartsWith('The folder could not be listed', $beside->getMessage());
    }
}
