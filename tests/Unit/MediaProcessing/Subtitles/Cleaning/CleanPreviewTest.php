<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cleaning;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\StringUtils;
use App\Core\Utils\SubtitleLanguageFromName;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Subtitles\Cleaning\CleanCueIdentity;
use App\MediaProcessing\Subtitles\Cleaning\CleanPreview;
use App\MediaProcessing\Subtitles\Cleaning\CueTextCorrection;
use App\MediaProcessing\Subtitles\Cleaning\CueTextCorrector;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleAdDetector;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaner;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleRegexCleaner;
use App\MediaProcessing\Subtitles\Cues\CueFactory;
use App\MediaProcessing\Subtitles\Cues\CueListAdapter;
use App\MediaProcessing\Subtitles\Fixing\CueAnalyzer;
use App\MediaProcessing\Subtitles\Formatting\AssFormattingPolicy;
use App\MediaProcessing\Subtitles\Formatting\SrtFormattingPolicy;
use App\MediaProcessing\Subtitles\Formatting\SubtitleFormatter;
use App\MediaProcessing\Subtitles\Parsing\AssParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SrtParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SubtitleFileReader;
use App\MediaProcessing\Subtitles\Parsing\SubtitleLineFactory;
use App\MediaProcessing\Subtitles\Parsing\SubtitleParser;
use App\MediaProcessing\Subtitles\Parsing\VttParsingRule;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class CleanPreviewTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SRT = "1\n00:00:10,000 --> 00:00:11,000\nwww.opensubtitles.org\n\n"
        . "2\n00:00:30,000 --> 00:00:31,000\nwww.example.com\n\n"
        . "3\n00:00:50,000 --> 00:00:51,000\nA normal dialogue line.\n\n";

    private const string ASS = "[Script Info]\nTitle: Fixture\n\n[Events]\n"
        . "Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
        . "Dialogue: 0,0:00:10.00,0:00:11.00,Default,,0,0,0,,www.opensubtitles.org\n"
        . "Dialogue: 0,0:00:30.00,0:00:31.00,Default,,0,0,0,,www.example.com\n"
        . "Dialogue: 0,0:00:50.00,0:00:51.00,Default,,0,0,0,,A normal dialogue line.\n";

    /** @return iterable<string, array{string, string, array<string, 'keep'|'remove'>}> */
    public static function cases(): iterable
    {
        yield 'SRT default' => [self::SRT, 'Fixture.en.srt', []];

        $ad = (new SubtitleLineFactory())->create();
        $ad->setStartTime(10.0);
        $ad->setText('www.opensubtitles.org');
        $warning = (new SubtitleLineFactory())->create();
        $warning->setStartTime(30.0);
        $warning->setText('www.example.com');
        yield 'SRT overrides' => [self::SRT, 'Fixture.en.srt', [
            CleanCueIdentity::forLine($ad) => 'keep',
            CleanCueIdentity::forLine($warning) => 'remove',
        ]];

        yield 'ASS default' => [self::ASS, 'Fixture.en.ass', []];
        yield 'ASS overrides' => [self::ASS, 'Fixture.en.ass', [
            CleanCueIdentity::forLine($ad) => 'keep',
            CleanCueIdentity::forLine($warning) => 'remove',
        ]];

        $mixedEncoding = "1\n00:00:10,000 --> 00:00:11,000\nwww.opensubtitles.org\n\n"
            . "2\n00:00:50,000 --> 00:00:51,000\nCaf\xE9 is open.\n\n";
        yield 'mixed encoding' => [$mixedEncoding, 'Fixture.en.srt', []];
        yield 'mixed encoding with a kept ad' => [$mixedEncoding, 'Fixture.en.srt', [
            CleanCueIdentity::forLine($ad) => 'keep',
        ]];
    }

    /**
     * View and Edit Subtitles cleans a staged output and a trash copy by the format before the
     * ending their waiting or trashed name adds.
     */
    public function testAStagedOrTrashedFileCleansAsItsOwnFormat(): void
    {
        [$preview] = $this->pipeline();
        foreach (['/media/Show/.tmp/.Fixture.a1b2c3d4.en.srt.tabularr-part', '/media/.trash/Show/Fixture.en.srt.trashed'] as $name) {
            $result = $preview->fromText(self::SRT, $name);

            self::assertTrue($result->isSuccess(), $name . ': ' . $result->getMessage());
            self::assertSame(3, $result->getValue()['before']->count(), $name);
        }
    }

    /** @param array<string, 'keep'|'remove'> $overrides */
    #[DataProvider('cases')]
    public function testPreviewAfterMatchesFileCleanerBytes(string $source, string $name, array $overrides): void
    {
        [$preview, $cleaner] = $this->pipeline();
        $result = $preview->fromText($source, $name, null, $overrides);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $data = $result->getValue();
        self::assertSame($source === self::SRT || $source === self::ASS ? 3 : 2, $data['before']->count());

        $path = $this->createTemporaryDirectory('clean-preview') . '/' . $name;
        file_put_contents($path, $source);
        $applied = $cleaner->cleanSubtitle(new SubtitleFile($path, new SubtitleCleanerFileData()), lineOverrides: $overrides);
        self::assertTrue($applied->isSuccess() || $applied->isNoOp(), $applied->getMessage());
        self::assertSame($data['wouldWrite'], $applied->isSuccess(), $applied->getMessage());
        self::assertSame($data['afterText'], file_get_contents($path));
        self::assertSame(
            substr_count($data['afterText'], '-->') ?: substr_count($data['afterText'], 'Dialogue:'),
            $data['after']->count(),
        );
    }

    public function testOverrideKindsAndReasonsDescribeTheWrittenDecision(): void
    {
        [$preview] = $this->pipeline();
        $ad = (new SubtitleLineFactory())->create();
        $ad->setStartTime(10.0);
        $ad->setText('www.opensubtitles.org');
        $warning = (new SubtitleLineFactory())->create();
        $warning->setStartTime(30.0);
        $warning->setText('www.example.com');
        $result = $preview->fromText(self::SRT, 'Fixture.en.srt', null, [
            CleanCueIdentity::forLine($ad) => 'keep',
            CleanCueIdentity::forLine($warning) => 'remove',
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $changes = $result->getValue()['changes'];
        self::assertSame(['protected', 'removed'], array_column($changes, 'kind'));
        self::assertSame([1, 2], array_column($changes, 'originalIndex'));
        self::assertSame(['Kept by choice.', 'Removed by choice.'], array_column($changes, 'reason'));
    }

    public function testAllFourDetectorKindsReachThePreview(): void
    {
        [$preview] = $this->pipeline();
        $source = self::SRT
            . "4\n00:01:10,000 --> 00:01:11,000\nJoin my Discord\n\n"
            . "5\n00:01:30,000 --> 00:01:31,000\ncaptionmax.com\n\n";
        $result = $preview->fromText($source, 'Fixture.en.srt');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            ['removed', 'warning', 'always_warn', 'protected'],
            array_column($result->getValue()['changes'], 'kind'),
        );
    }

    /**
     * A cue that holds a line of dialogue beside an ad line loses only the ad line. A plain line
     * that another ad cue repeats is a notice, and a plain line in title case is a name, so a cue
     * with either is removed whole. A cue that keeps its dialogue no longer counts as an ad
     * beside the cue after it, so that cue is not flagged, while a cue between two removed cues is.
     */
    /**
     * A request for a donation beside an ad line is an ad line too, so a subber's cue of a notice,
     * a credit, and a Ko-fi request keeps only the notice, as fan cue ss0452 of the corpus holds them.
     * A line of dialogue that names Ko-fi or PayPal in a cue of its own stays, because no ad line
     * stands beside it. The reason counts the two lines the cue loses.
     */
    public function testADonationRequestBesideAnAdLineGoesWithIt(): void
    {
        [$preview] = $this->pipeline();
        $source = "1\n00:00:01,000 --> 00:00:04,000\nMay contain inaccuracies or missing lines.\nTranslation, timing and sync corrections: @cannoteven\nIf you enjoy it, consider supporting me on ko-fi.\n\n"
            . "2\n00:01:00,000 --> 00:01:02,000\nHello there, how are you?\n\n"
            . "3\n00:02:00,000 --> 00:02:02,000\nI paid him back on PayPal last night.\n\n"
            . "4\n00:03:00,000 --> 00:03:02,000\nShe sells her drawings on Ko-fi now.\n\n"
            . "5\n00:04:00,000 --> 00:04:02,000\nWe should go now.\n\n";
        $result = $preview->fromText($source, 'Fixture.en.srt');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $data = $result->getValue();
        self::assertSame([[1, 'trimmed']], array_map(static fn(array $change): array => [$change['originalIndex'], $change['kind']], $data['changes']));
        self::assertStringStartsWith('The cue holds two ad lines, which are removed, and a line of dialogue, which stays.', $data['changes'][0]['reason']);
        self::assertStringContainsString("00:00:01,000 --> 00:00:04,000\nMay contain inaccuracies or missing lines.\n\n", $data['afterText']);
        self::assertStringNotContainsString('@cannoteven', $data['afterText']);
        self::assertStringNotContainsString('supporting me', $data['afterText']);
        self::assertStringContainsString('I paid him back on PayPal last night.', $data['afterText']);
        self::assertStringContainsString('She sells her drawings on Ko-fi now.', $data['afterText']);
    }

    public function testACueOfDialogueAndAnAdLineLosesOnlyTheAdLine(): void
    {
        [$preview, $cleaner] = $this->pipeline();
        $source = "1\n00:01:00,000 --> 00:01:02,000\nHello there, how are you?\n\n"
            . "2\n00:05:00,000 --> 00:05:02,000\nDid you turn these away from each other?\nSubtitles by explosiveskull\n\n"
            . "3\n00:06:00,000 --> 00:06:02,000\nWe should go now.\n\n"
            . "4\n00:08:00,000 --> 00:08:02,000\nSubtitles by explosiveskull\nPlease support the official release if possible.\n\n"
            . "5\n00:08:30,000 --> 00:08:32,000\nThat is not what I said.\n\n"
            . "6\n00:09:00,000 --> 00:09:02,000\nSubtitles by explosiveskull\nPlease support the official release if possible.\n\n"
            . "7\n00:09:30,000 --> 00:09:32,000\nThen say it again, slowly.\n\n"
            . "8\n00:10:00,000 --> 00:10:02,000\nSubtitles by explosiveskull\nThe Underground Black Sheeps Team.\n\n"
            . "9\n00:11:00,000 --> 00:11:02,000\nI will be right back.\n\n"
            . "10\n00:12:00,000 --> 00:12:02,000\nGoodbye for now, my friend.\n\n";
        $result = $preview->fromText($source, 'Fixture.en.srt');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $data = $result->getValue();
        self::assertSame(
            [[2, 'trimmed'], [4, 'removed'], [5, 'warning'], [6, 'removed'], [7, 'warning'], [8, 'removed']],
            array_map(static fn(array $change): array => [$change['originalIndex'], $change['kind']], $data['changes']),
        );
        self::assertStringStartsWith('The cue holds an ad line, which is removed, and a line of dialogue, which stays.', $data['changes'][0]['reason']);
        self::assertStringContainsString("00:05:00,000 --> 00:05:02,000\nDid you turn these away from each other?\n\n", $data['afterText']);
        self::assertStringNotContainsString('explosiveskull', $data['afterText']);
        self::assertSame(7, $data['after']->count());

        $path = $this->createTemporaryDirectory('clean-preview') . '/Fixture.en.srt';
        file_put_contents($path, $source);
        $applied = $cleaner->cleanSubtitle(new SubtitleFile($path, new SubtitleCleanerFileData()));
        self::assertTrue($applied->isSuccess(), $applied->getMessage());
        self::assertSame($data['afterText'], file_get_contents($path));
    }

    /**
     * The Before list holds the file's own text and the After list the corrected text, so a
     * correction is a change the preview shows and the Apply writes.
     */
    public function testACorrectedCueIsAChangeThePreviewShowsAndTheApplyWrites(): void
    {
        [$preview, $cleaner] = $this->pipeline();
        $source = "1\n00:00:10,000 --> 00:00:11,000\n¶ Sing along ¶\n\n"
            . "2\n00:00:30,000 --> 00:00:31,000\nA normal dialogue line.\n\n";

        $result = $preview->fromText($source, 'Show.en.srt');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $data = $result->getValue();
        self::assertSame('¶ Sing along ¶', $data['before']->cues[0]->text);
        self::assertSame('♪ Sing along ♪', $data['after']->cues[0]->text);
        self::assertSame([['kind' => 'corrected', 'reason' => 'Corrects music notes.', 'corrected' => 'Corrects music notes.']], array_map(
            static fn(array $change): array => ['kind' => $change['kind'], 'reason' => $change['reason'], 'corrected' => $change['corrected']],
            $data['changes'],
        ));
        self::assertTrue($data['wouldWrite']);
        self::assertSame(['cue text corrected'], $data['reasons']);

        $path = $this->createTemporaryDirectory('clean-corrected') . '/Show.en.srt';
        file_put_contents($path, $source);
        self::assertTrue($cleaner->cleanSubtitle(new SubtitleFile($path, new SubtitleCleanerFileData()))->isSuccess());
        self::assertSame($data['afterText'], file_get_contents($path));
    }

    /** A correction the run turns off is neither previewed nor written. */
    public function testACorrectionThatIsOffLeavesTheFileAsItIs(): void
    {
        [$preview, $cleaner] = $this->pipeline();
        $source = "1\n00:00:10,000 --> 00:00:11,000\n¶ Sing along ¶\n\n"
            . "2\n00:00:30,000 --> 00:00:31,000\nA normal dialogue line.\n\n";
        $options = new SubtitleCleaningOptions(corrections: [CueTextCorrection::BrokenCharacters, CueTextCorrection::EscapeCodes, CueTextCorrection::StrayCueNumbers]);

        $result = $preview->fromText($source, 'Show.en.srt', $options);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFalse($result->getValue()['wouldWrite']);
        self::assertSame([], $result->getValue()['changes']);
        self::assertSame($source, $result->getValue()['afterText']);

        $path = $this->createTemporaryDirectory('clean-uncorrected') . '/Show.en.srt';
        file_put_contents($path, $source);
        self::assertTrue($cleaner->cleanSubtitle(new SubtitleFile($path, new SubtitleCleanerFileData()), $options)->isNoOp());
        self::assertSame($source, file_get_contents($path));
    }

    /**
     * Advertisements off removes and flags no cue, the shipped patterns and a person's own
     * strings alike, and the text corrections still run.
     */
    public function testAdvertisementsOffRemovesAndFlagsNothingButStillCorrects(): void
    {
        [$preview, $cleaner] = $this->pipeline();
        $source = self::SRT . "4\n00:01:10,000 --> 00:01:11,000\n¶ Sing along ¶\n\n"
            . "5\n00:01:30,000 --> 00:01:31,000\nThanks for watching.\n\n";
        $options = new SubtitleCleaningOptions(removeAdvertisements: false, stringsToRemove: ['thanks for watching']);

        $result = $preview->fromText($source, 'Show.en.srt', $options);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['corrected'], array_column($result->getValue()['changes'], 'kind'));
        self::assertStringContainsString('www.opensubtitles.org', $result->getValue()['afterText']);
        self::assertStringContainsString('Thanks for watching.', $result->getValue()['afterText']);

        $path = $this->createTemporaryDirectory('clean-no-ads') . '/Show.en.srt';
        file_put_contents($path, $source);
        self::assertTrue($cleaner->cleanSubtitle(new SubtitleFile($path, new SubtitleCleanerFileData()), $options)->isSuccess());
        self::assertSame($result->getValue()['afterText'], file_get_contents($path));
    }

    /**
     * A string matches part of a cue in any case, with the cue's rows joined by one space, so
     * a string may hold a comma and run across a line break. The whole cue is removed or kept,
     * a string to keep beats a shipped pattern, and a string to keep beats a string to remove.
     */
    public function testAPersonsStringsRemoveAndKeepWholeCues(): void
    {
        [$preview] = $this->pipeline();
        $source = "1\n00:00:10,000 --> 00:00:11,000\nwww.opensubtitles.org\n\n"
            . "2\n00:00:30,000 --> 00:00:32,000\nThanks for\nWATCHING, friends!\n\n"
            . "3\n00:00:50,000 --> 00:00:51,000\nA normal dialogue line.\n\n"
            . "4\n00:01:10,000 --> 00:01:11,000\nThanks for watching, Mom.\n\n"
            . "5\n00:01:30,000 --> 00:01:31,000\nAnother normal line.\n\n";
        $options = new SubtitleCleaningOptions(
            stringsToKeep: ['OpenSubtitles.org', 'watching, mom'],
            stringsToRemove: ['thanks for watching, ', ' '],
        );

        $result = $preview->fromText($source, 'Show.en.srt', $options);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $changes = $result->getValue()['changes'];
        self::assertSame([
            ['protected', 1, 'The cue holds a string from ' . NameMark::of('Strings to Keep') . '.'],
            ['removed', 2, 'The cue holds a string from ' . NameMark::of('Strings to Remove') . '.'],
            ['protected', 4, 'The cue holds a string from ' . NameMark::of('Strings to Keep') . '.'],
        ], array_map(static fn(array $change): array => [$change['kind'], $change['originalIndex'], $change['reason']], $changes));
        $after = $result->getValue()['afterText'];
        self::assertStringContainsString('www.opensubtitles.org', $after);
        self::assertStringNotContainsString('friends', $after);
        self::assertStringContainsString('Thanks for watching, Mom.', $after);
        self::assertStringContainsString('Another normal line.', $after, 'A blank string removes nothing.');
    }

    /**
     * The strings on Settings, Subtitles join the run's own lists, in every clean and in the
     * preview alike, so a string saved there keeps or removes a cue whose run lists nothing.
     */
    public function testTheSavedStringsJoinTheRunsOwnLists(): void
    {
        [$preview, $cleaner] = $this->pipeline(saved: ["opensubtitles.org\n\n  \nwatching, mom", 'thanks for watching, ']);
        $source = "1\n00:00:10,000 --> 00:00:11,000\nwww.opensubtitles.org\n\n"
            . "2\n00:00:30,000 --> 00:00:32,000\nThanks for\nWATCHING, friends!\n\n"
            . "3\n00:00:50,000 --> 00:00:51,000\nA normal dialogue line.\n\n"
            . "4\n00:01:10,000 --> 00:01:11,000\nThanks for watching, Mom.\n\n"
            . "5\n00:01:30,000 --> 00:01:31,000\nAnother normal line.\n\n";

        $options = new SubtitleCleaningOptions(stringsToRemove: ['another normal']);
        $result = $preview->fromText($source, 'Show.en.srt', $options);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([
            ['protected', 1, 'The cue holds a string from ' . NameMark::of('Strings to Keep') . '.'],
            ['removed', 2, 'The cue holds a string from ' . NameMark::of('Strings to Remove') . '.'],
            ['protected', 4, 'The cue holds a string from ' . NameMark::of('Strings to Keep') . '.'],
            ['removed', 5, 'The cue holds a string from ' . NameMark::of('Strings to Remove') . '.'],
        ], array_map(static fn(array $change): array => [$change['kind'], $change['originalIndex'], $change['reason']], $result->getValue()['changes']));
        $path = $this->createTemporaryDirectory('clean-saved-strings') . '/Show.en.srt';
        file_put_contents($path, $source);
        self::assertTrue($cleaner->cleanSubtitle(new SubtitleFile($path, new SubtitleCleanerFileData()), $options)->isSuccess());
        self::assertSame($result->getValue()['afterText'], file_get_contents($path), 'The clean writes what the preview shows.');
    }

    /** In an ASS file, a string matches the text a viewer reads, without the override tags. */
    public function testAStringMatchesAnAssCueWithoutItsOverrideTags(): void
    {
        [$preview] = $this->pipeline();
        $source = "[Script Info]\nTitle: Fixture\n\n[Events]\n"
            . "Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
            . "Dialogue: 0,0:00:10.00,0:00:11.00,Default,,0,0,0,,{\\i1}Thanks for{\\i0}\\Nwatching, friends\n"
            . "Dialogue: 0,0:00:50.00,0:00:51.00,Default,,0,0,0,,A normal dialogue line.\n";

        $result = $preview->fromText($source, 'Show.en.ass', new SubtitleCleaningOptions(stringsToRemove: ['thanks for watching, friends']));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['removed'], array_column($result->getValue()['changes'], 'kind'));
        self::assertStringNotContainsString('friends', $result->getValue()['afterText']);
    }

    /**
     * A flagged cue that stays says what was corrected, and a choice made on its Before text
     * still names it after the correction.
     */
    public function testAFlaggedCueKeepsItsCorrectionAndItsChoice(): void
    {
        [$preview] = $this->pipeline();
        $source = "1\n00:00:30,000 --> 00:00:31,000\nwww.example.com ¶\n\n"
            . "2\n00:00:50,000 --> 00:00:51,000\nA normal dialogue line.\n\n";
        $flagged = (new SubtitleLineFactory())->create();
        $flagged->setStartTime(30.0);
        $flagged->setText('www.example.com ¶');

        $plain = $preview->fromText($source, 'Show.en.srt');
        $removed = $preview->fromText($source, 'Show.en.srt', null, [CleanCueIdentity::forLine($flagged) => 'remove']);

        self::assertTrue($plain->isSuccess(), $plain->getMessage());
        self::assertSame(['warning'], array_column($plain->getValue()['changes'], 'kind'));
        self::assertSame(['Corrects music notes.'], array_column($plain->getValue()['changes'], 'corrected'));
        self::assertTrue($removed->isSuccess(), $removed->getMessage());
        self::assertSame(['removed'], array_column($removed->getValue()['changes'], 'kind'));
        self::assertSame([''], array_column($removed->getValue()['changes'], 'corrected'), 'A removed cue has no corrected text to show.');
    }

    /** `\h` is an ASS file's hard space, and the corrections leave ASS text alone. */
    public function testAnAssFileKeepsItsHardSpaces(): void
    {
        [$preview] = $this->pipeline();
        $source = str_replace('A normal dialogue line.', 'A normal\\hdialogue line.', self::ASS);

        $result = $preview->fromText($source, 'Fixture.en.ass');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertStringContainsString('A normal\\hdialogue line.', $result->getValue()['afterText']);
        self::assertNotContains('corrected', array_column($result->getValue()['changes'], 'kind'));
    }

    public function testNoOpKeepsOriginalBytesAndNeverReadsAFile(): void
    {
        [$preview, $cleaner] = $this->pipeline();
        $source = "\xEF\xBB\xBF1\r\n00:00:10,000 --> 00:00:11,000\r\nPlain dialogue.\r\n";
        $result = $preview->fromText($source, 'Missing.en.srt');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $data = $result->getValue();
        self::assertFalse($data['wouldWrite']);
        self::assertSame($source, $data['afterText']);
        self::assertSame($data['before']->cues, $data['after']->cues);

        $path = $this->createTemporaryDirectory('clean-no-op') . '/Missing.en.srt';
        file_put_contents($path, $source);
        self::assertTrue($cleaner->cleanSubtitle(new SubtitleFile($path, new SubtitleCleanerFileData()))->isNoOp());
        self::assertSame($data['afterText'], file_get_contents($path));
    }

    public function testReorderedAfterCuesFollowTheFormattedBytes(): void
    {
        [$preview, $cleaner] = $this->pipeline();
        $source = "1\n00:00:30,000 --> 00:00:31,000\nLater.\n\n"
            . "2\n00:00:10,000 --> 00:00:11,000\nEarlier.\n\n";
        $result = $preview->fromText($source, 'Fixture.en.srt');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $data = $result->getValue();
        self::assertTrue($data['wouldWrite']);
        self::assertSame(['Later.', 'Earlier.'], array_column($data['before']->cues, 'text'));
        self::assertSame(['Earlier.', 'Later.'], array_column($data['after']->cues, 'text'));
        self::assertContains('cues re-ordered by start time', $data['reasons']);

        $path = $this->createTemporaryDirectory('clean-reorder') . '/Fixture.en.srt';
        file_put_contents($path, $source);
        self::assertTrue($cleaner->cleanSubtitle(new SubtitleFile($path, new SubtitleCleanerFileData()))->isSuccess());
        self::assertSame($data['afterText'], file_get_contents($path));
    }

    public function testChangedCueTextRejectsItsOverride(): void
    {
        [$preview] = $this->pipeline();
        $line = (new SubtitleLineFactory())->create();
        $line->setStartTime(10.0);
        $line->setText('Old text');
        $result = $preview->fromText(self::SRT, 'Fixture.en.srt', null, [CleanCueIdentity::forLine($line) => 'keep']);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('no longer matches', $result->getMessage());
    }

    public function testOverrideSurvivesSourceCueRenumbering(): void
    {
        [$preview] = $this->pipeline();
        $line = (new SubtitleLineFactory())->create();
        $line->setStartTime(10.0);
        $line->setText('www.opensubtitles.org');
        $renumbered = preg_replace('/^1\n/', "99\n", self::SRT);
        self::assertNotNull($renumbered);

        $result = $preview->fromText($renumbered, 'Fixture.en.srt', null, [CleanCueIdentity::forLine($line) => 'keep']);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertStringContainsString('www.opensubtitles.org', $result->getValue()['afterText']);
        self::assertSame(99, $result->getValue()['changes'][0]['originalIndex']);
    }

    public function testKeepingAnAdKeepsTheCueBesideIt(): void
    {
        [$preview, $cleaner] = $this->pipeline();
        $source = "1\n00:00:08,500 --> 00:00:09,500\nHello there.\n\n"
            . "2\n00:00:10,000 --> 00:00:11,000\nwww.opensubtitles.org\n\n"
            . "3\n00:00:50,000 --> 00:00:51,000\nA normal dialogue line.\n\n";
        $ad = (new SubtitleLineFactory())->create();
        $ad->setStartTime(10.0);
        $ad->setText('www.opensubtitles.org');
        $overrides = [CleanCueIdentity::forLine($ad) => 'keep'];

        $plain = $preview->fromText($source, 'Fixture.en.srt');
        self::assertSame(['removed', 'removed'], array_column($plain->getValue()['changes'], 'kind'));

        $result = $preview->fromText($source, 'Fixture.en.srt', null, $overrides);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['protected'], array_column($result->getValue()['changes'], 'kind'));
        self::assertFalse($result->getValue()['wouldWrite']);

        $path = $this->createTemporaryDirectory('clean-kept-neighbor') . '/Fixture.en.srt';
        file_put_contents($path, $source);
        $applied = $cleaner->cleanSubtitle(new SubtitleFile($path, new SubtitleCleanerFileData()), lineOverrides: $overrides);
        self::assertTrue($applied->isNoOp(), $applied->getMessage());
        self::assertSame($result->getValue()['afterText'], file_get_contents($path));
    }

    public function testPreviewIgnoresTheGlobalDryRunFlag(): void
    {
        [$preview] = $this->pipeline(dryRun: true);
        $result = $preview->fromText(self::SRT, 'Fixture.en.srt');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue()['wouldWrite']);
        self::assertStringNotContainsString('www.opensubtitles.org', $result->getValue()['afterText']);
        self::assertSame('', $result->getValue()['skipped']);
    }

    public function testForeignLanguageGateLeavesTheSourceUntouched(): void
    {
        [$preview] = $this->pipeline();
        $result = $preview->fromText(self::SRT, 'Fixture.fr.srt');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFalse($result->getValue()['wouldWrite']);
        self::assertSame(self::SRT, $result->getValue()['afterText']);
        self::assertSame([], $result->getValue()['changes']);
        self::assertStringContainsString('outside ' . NameMark::of('Subtitle Languages to Clean'), $result->getValue()['skipped']);
    }

    /**
     * A cue that holds an ad line and a line of dialogue, which the cleaner removes whole, and
     * which the person cuts the ad out of. The cue stays with the person's text, as Edited, and
     * the run writes it so.
     */
    public function testACueAPersonEditedIsKeptWithThePersonsText(): void
    {
        [$preview] = $this->pipeline();
        $source = "1\n00:00:01,000 --> 00:00:04,000\nSubtitles by www.OpenSubtitles.org\nWhere were you last night?\n\n"
            . "2\n00:01:00,000 --> 00:01:02,000\nHello there, how are you?\n\n";
        $identity = '1000:' . hash('sha256', "Subtitles by www.OpenSubtitles.org\nWhere were you last night?");

        $plain = $preview->fromText($source, 'Fixture.en.srt')->getValue();
        $result = $preview->fromText($source, 'Fixture.en.srt', null, [], [$identity => 'Where were you last night?']);

        self::assertNotContains('edited', array_column($plain['changes'], 'kind'));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $data = $result->getValue();
        self::assertSame([[1, 'edited']], array_map(static fn(array $change): array => [$change['originalIndex'], $change['kind']], $data['changes']));
        self::assertStringContainsString("00:00:01,000 --> 00:00:04,000\nWhere were you last night?\n\n", $data['afterText']);
        self::assertStringNotContainsString('OpenSubtitles', $data['afterText']);
        self::assertTrue($data['wouldWrite']);
    }

    /** An edit that names no cue of the subtitle is refused, as a stale Keep or Remove choice is. */
    public function testAnEditThatNamesNoCueIsRefused(): void
    {
        [$preview] = $this->pipeline();

        $result = $preview->fromText("1\n00:00:01,000 --> 00:00:02,000\nHello.\n\n", 'Fixture.en.srt', null, [], ['1000:nothing' => 'Hi.']);

        self::assertTrue($result->isFailure());
    }

    /**
     * @param array{string, string}|null $saved what Settings, Subtitles holds in Strings to Keep and Strings to Remove
     * @return array{CleanPreview, SubtitleCleaner}
     */
    private function pipeline(bool $dryRun = false, ?array $saved = null): array
    {
        $logger = self::createStub(LoggerInterface::class);
        $handler = self::createStub(ResultHandler::class);
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        $config->method('settingString')->willReturnCallback(static fn(string $key): string => match ($key) {
            'subtitles.strings_to_keep' => $saved[0] ?? '',
            'subtitles.strings_to_remove' => $saved[1] ?? '',
            default => '',
        });
        $strings = new StringUtils($logger);
        $normalizer = new SubtitleTextNormalizer($logger);
        $reader = new SubtitleFileReader($logger, $normalizer);
        $lineFactory = new SubtitleLineFactory();
        $srt = new SrtParsingRule($logger, $lineFactory, $strings);
        $parser = new SubtitleParser(
            $handler,
            $reader,
            $srt,
            new AssParsingRule($lineFactory, $strings),
            new VttParsingRule($srt, $handler),
        );
        $formatter = new SubtitleFormatter(
            $handler,
            new SrtFormattingPolicy($logger, $strings),
            new AssFormattingPolicy($strings),
        );
        $cleaner = new SubtitleCleaner(
            $config,
            RunOptionsFactory::with(['formatting' => false, 'dry_run' => $dryRun]),
            $logger,
            $handler,
            $parser,
            $formatter,
            new SubtitleRegexCleaner(),
            new SubtitleAdDetector(),
            self::createStub(DisplayUtils::class),
            $reader,
            new SubtitleLanguageFromName(new LanguageUtils(), new LanguageMatcher(new LanguageUtils())),
            new CueTextCorrector($logger),
            FileTransferFactory::sameDevice(),
        );
        $preview = new CleanPreview(
            $parser,
            $normalizer,
            $cleaner,
            new CueListAdapter(new CueFactory(new CueAnalyzer())),
            $handler,
            new TaskRunFileFactory(),
        );

        return [$preview, $cleaner];
    }
}
