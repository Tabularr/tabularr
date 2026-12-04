<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Received;

use App\Config\AppDataRoot;
use App\Core\Files\UploadStaging;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageVocabulary;
use App\MediaProcessing\Subtitles\Analysis\Language\SubtitleTextStripper;
use App\MediaProcessing\Subtitles\Analysis\Language\TextLanguageDetector;
use App\MediaProcessing\Subtitles\Inventory\EpisodeEvidenceParser;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\MediaProcessing\Subtitles\Inventory\VideoMatcher;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\MediaProcessing\Subtitles\Received\ReceivedSubtitleAnalysis;
use App\MediaProcessing\Subtitles\Received\ReceivedSubtitleFile;
use App\MediaProcessing\Subtitles\Received\ReceivedSubtitleStaging;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\CueListLoaderFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class ReceivedSubtitleAnalysisTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private ReceivedSubtitleStaging $staging;
    private ReceivedSubtitleAnalysis $subject;
    private string $folder;

    protected function setUp(): void
    {
        $root = $this->createTemporaryDirectory('received-analysis');
        AppDataRoot::setAppRootForTests($root);
        $this->folder = $root . '/library';
        mkdir($this->folder);
        $logger = self::createStub(LoggerInterface::class);
        $this->staging = new ReceivedSubtitleStaging(new UploadStaging($logger, \Tests\Support\FileTransferFactory::sameDevice()), $logger);
        $this->subject = new ReceivedSubtitleAnalysis(
            $this->staging,
            new VideoMatcher(new EpisodeEvidenceParser()),
            new SubtitleNameParser(new LanguageUtils()),
            CueListLoaderFactory::real(),
            new TextLanguageDetector(new SubtitleTextStripper(), new LanguageVocabulary()),
            new ResultHandler($logger),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
        );
    }

    protected function tearDown(): void
    {
        AppDataRoot::resetForTests();
    }

    public function testReceivedEpisodeMatchesAndReportsCuesAndTakenName(): void
    {
        $video = $this->video();
        file_put_contents($this->folder . '/Harbor Lights - S01E04.en.sdh.srt', 'old');
        $file = $this->receive('Harbor.Lights.S01E04.English.SDH.srt');

        $analyzed = $this->subject->analyze($file, new SubtitleInventory([$video], [], [], false));

        self::assertTrue($analyzed->isSuccess(), $analyzed->getMessage());
        $data = $analyzed->getValue();
        self::assertSame(4, $data['video_id']);
        self::assertSame('S01E04 in the name', $data['match_reason']);
        self::assertSame('en', $data['name_language']);
        self::assertTrue($data['hearing_impaired']);
        self::assertSame(1, $data['cue_count']);
        self::assertSame(1000, $data['first_cue_ms']);
        self::assertSame(2500, $data['last_cue_ms']);
        self::assertSame('Harbor Lights - S01E04.en.sdh.srt', $data['target_name']);
        self::assertTrue($data['name_taken']);
        self::assertSame(hash_file('sha256', $this->staging->pathFor($file)), $data['sha256']);
    }

    public function testUnmatchedFileKeepsTheReasonAndPlacementCanResolveIt(): void
    {
        $file = $this->receive('subs_final.srt');
        $inventory = new SubtitleInventory([$this->video()], [], [], false);

        $unmatched = $this->subject->analyze($file, $inventory);
        self::assertTrue($unmatched->isSuccess());
        self::assertNull($unmatched->getValue()['video_id']);
        self::assertSame('No episode number in the name.', $unmatched->getValue()['match_reason']);

        $placed = $this->subject->analyze($file, $inventory, 4);
        self::assertTrue($placed->isSuccess());
        self::assertSame(4, $placed->getValue()['video_id']);
        self::assertSame('Placed by you', $placed->getValue()['match_reason']);
    }

    public function testEightMockupFilesProduceSixMatchesAndTwoNeedingPlacement(): void
    {
        $titles = [
            3 => "The Keeper's Log", 4 => 'The Tide Table', 5 => 'Fog Signal',
            6 => 'Salt', 7 => 'Undertow', 8 => 'Landfall',
        ];
        $videos = [];
        foreach ($titles as $episode => $title) {
            $videos[] = new VideoSubtitles(
                $episode,
                sprintf('%s/Harbor Lights - S01E%02d - %s.mkv', $this->folder, $episode, $title),
                'Harbor Lights',
                1,
                [$episode],
                $title,
                3000.0,
                new SourceFingerprint(100, 200),
                [],
            );
        }
        $inventory = new SubtitleInventory($videos, [], [], false);
        $ass = "[Script Info]\nScriptType: v4.00+\n\n[V4+ Styles]\n"
            . "Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding\n"
            . "Style: Default,Arial,20,&H00FFFFFF,&H000000FF,&H00000000,&H00000000,0,0,0,0,100,100,0,0,1,2,2,2,10,10,10,1\n\n[Events]\n"
            . "Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
            . "Dialogue: 0,0:00:01.00,0:00:02.50,Default,,0,0,0,,Hello there\n";
        $cases = [
            ['Harbor Lights 1x03 [English].srt', 3, null],
            ['Harbor.Lights.S01E04.English.SDH.srt', 4, null],
            ['harbor lights ep 5.ass', 5, $ass],
            ['Harbor.Lights.S01E07.eng.srt', 7, null],
            ['HL_07_forced.srt', 7, null],
            ['harbor.lights.s01e08.spa.srt', 8, null],
            ['subs_final.srt', null, null],
            ['Harbor.Lights.S01E06E07.srt', null, null],
        ];
        foreach ($cases as [$name, $expectedVideoId, $contents]) {
            $file = $this->receive($name, $contents);
            $analyzed = $this->subject->analyze($file, $inventory);
            self::assertTrue($analyzed->isSuccess(), $name . ': ' . $analyzed->getMessage());
            self::assertSame($expectedVideoId, $analyzed->getValue()['video_id'], $name);
        }
    }

    private function receive(string $name, ?string $contents = null): ReceivedSubtitleFile
    {
        $text = $contents ?? "1\n00:00:01,000 --> 00:00:02,500\nThe tide table says we have until six.\n";
        $created = $this->staging->create('session', $name, strlen($text), null);
        self::assertTrue($created->isSuccess());
        $file = $created->getValue();
        $input = fopen('php://temp', 'w+b');
        self::assertIsResource($input);
        fwrite($input, $text);
        rewind($input);
        $result = $this->staging->append('session', $file->id, 0, $input, hash('crc32b', $text), strlen($text));
        fclose($input);
        self::assertTrue($result->isSuccess());

        return $file;
    }

    private function video(): VideoSubtitles
    {
        return new VideoSubtitles(
            4,
            $this->folder . '/Harbor Lights - S01E04.mkv',
            'Harbor Lights',
            1,
            [4],
            'The Tide Table',
            3000.0,
            new SourceFingerprint(100, 200),
            [],
        );
    }
}
