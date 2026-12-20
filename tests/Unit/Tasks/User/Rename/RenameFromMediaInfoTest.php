<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\SidecarFiles;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaManager\Models\MediaManagerReleaseSelection;
use App\MediaManager\Models\RenamedFileQuality;
use App\MediaManager\RenamedFileQualities;
use App\MediaProcessing\Metadata\Analyzers\MediaInfoAnalyzer;
use App\MediaProcessing\Metadata\VersionTagEditor;
use App\MediaProcessing\Metadata\VersionTagPlacement;
use App\MediaProcessing\Metadata\VersionTagStyle;
use App\MediaProcessing\Metadata\VersionTagStyleFactory;
use App\MediaProcessing\Metadata\VersionTagWrap;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Processors\StoppedSidecarMoves;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Rename\AudioLanguageTag;
use App\Tasks\User\Rename\RenameFromMediaInfo;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\Library\OwedSidecarMovesFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MediaInfo\SizedMediaInfoRecords;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * RenameFromMediaInfo derives a filename from mediainfo and renames the file to it.
 * RenameFromMediaInfoOptionsTest pins the audio-language-tag branch (holding format and
 * resolution constant); this mirror pins the video-format and resolution rewrites, the
 * real no-op when the name already agrees with the data, the runtime failures when the
 * data is unreadable, the live rename outcome (Move OutputFile), and the report naming the
 * rule behind each rewrite.
 */
final class RenameFromMediaInfoTest extends TestCase
{
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;

    use CreatesTemporaryDirectories;
    use \Tests\Support\Tasks\ProvidesDeniedMutationClaim;

    /** @var list<string> */
    private array $echoed = [];

    private string $tmp = '';

    private ?RenamedFileQualities $fileQualities = null;

    public function testDryRunLogsNoFaultAndPreservesTheWouldChangeReport(): void
    {
        $directory = $this->createTemporaryDirectory('mediainfo-dry-log');
        $path = $directory . '/Movie [x264][1080p].mkv';
        file_put_contents($path, 'video');
        $logger = new SpyLogger();
        $result = $this->rename($path, 'hevc', '1080p', logger: $logger);
        $result->log(new ResultHandler($logger));

        $report = $this->wouldChangeReport($result);
        self::assertSame('Would rename to match MediaInfo', $report->summary);
        self::assertSame([], $logger->messagesAt(LogLevel::Warning));
        self::assertSame([], $logger->messagesAt(LogLevel::Error));
        self::assertContains('Dry run: the file would be renamed from MediaInfo.', $logger->messagesAt(LogLevel::Verbose));
        self::assertSame([
            'Old Name: ' . PathNormalizer::forDisplay($path),
            'New Name: ' . PathNormalizer::forDisplay($directory . '/Movie [x265][1080p].mkv'),
        ], $logger->messagesAt(LogLevel::Echo));
        self::assertSame('video', file_get_contents($path));
        $files = glob($directory . '/*');
        self::assertIsArray($files);
        self::assertCount(1, $files);
    }

    /** Transfer refusals preserve the original bytes and an existing destination. */
    #[\PHPUnit\Framework\Attributes\DataProvider('mediaInfoTransferRefusals')]
    public function testTransferRefusalPreservesBothNames(string $mode): void
    {
        $dir = $this->createTemporaryDirectory('rename-mediainfo-transfer');
        $source = $dir . '/Movie [x264][1080p].mkv';
        $destination = $dir . '/Movie [x265][1080p].mkv';
        file_put_contents($source, 'video');
        if ($mode === 'collision') {
            file_put_contents($destination, 'other');
        }
        $transfer = match ($mode) {
            'cross-device' => $this->temporaryTransfer(FileTransferFactory::crossDevice()),
            'read-only' => $this->temporaryTransfer(FileTransferFactory::readOnlyUnder($dir)),
            default => $this->temporaryTransfer(FileTransferFactory::sameDevice()),
        };
        $result = $this->rename($source, 'hevc', '1080p', false, transfer: $transfer);

        self::assertSame([true, 'video', $mode === 'collision' ? 'other' : null], [
            $result->isFileSystemFailure(), file_get_contents($source), is_file($destination) ? file_get_contents($destination) : null,
        ]);
    }

    /** @return array<string, array{string}> */
    public static function mediaInfoTransferRefusals(): array
    {
        return ['name collision' => ['collision'], 'another device' => ['cross-device'], 'destination refuses writes' => ['read-only']];
    }

    /** A claim held by another run preserves the original media filename and bytes. */
    public function testAnotherRunsClaimStopsTheMediaInfoRename(): void
    {
        $dir = $this->createTemporaryDirectory('rename-mediainfo-locked');
        $source = $dir . '/Movie [x264][1080p].mkv';
        file_put_contents($source, 'video');
        $result = $this->rename($source, 'hevc', '1080p', false, deniedClaim: true);

        self::assertSame([true, 'video', false], [$result->isRuntimeFailure(), file_get_contents($source), file_exists($dir . '/Movie [x265][1080p].mkv')]);
    }

    /** An HEVC file whose filename still says [x264] is rewritten to [x265]. */
    public function testHevcRewritesTheVideoTagInDryRun(): void
    {
        $result = $this->rename(
            '/library/MOVIES/Show/Show - S01E01 [x264][1080p] - Title.mkv',
            format: 'hevc',
            resolution: '1080p',
        );

        $report = $this->wouldChangeReport($result);
        self::assertStringContainsString('[x265]', $this->proposedName());
        self::assertStringNotContainsString('[x264]', $this->proposedName());
        self::assertSame('Would rename to match MediaInfo', $report->summary);
        self::assertSame('From MediaInfo', $report->details[0]->label);
        self::assertSame([['text' => 'Video codec x265', 'title' => 'MediaInfo reports HEVC']], $report->details[0]->items);
        self::assertSame('New name', $report->details[1]->label);
        self::assertSame('Show - S01E01 [x265][1080p] - Title.mkv', $report->details[1]->items[0]['text']);
    }

    /** A filename whose resolution tag disagrees with the data is rewritten to match. */
    public function testResolutionTagIsRewrittenToMatchTheDataInDryRun(): void
    {
        $result = $this->rename(
            '/library/MOVIES/Show/Show - S01E01 [x265][720p] - Title.mkv',
            format: 'hevc',
            resolution: '1080p',
        );

        $report = $this->wouldChangeReport($result);
        self::assertStringContainsString('1080p', $this->proposedName());
        self::assertStringNotContainsString('720p', $this->proposedName());
        self::assertSame(['Resolution 1080p'], array_column($report->details[0]->items, 'text'));
    }

    /** A filename already agreeing with the mediainfo data is a real no-op. */
    public function testANameAlreadyMatchingTheDataIsARealNoOp(): void
    {
        $result = $this->rename(
            '/library/MOVIES/Show/Show - S01E01 [x265][1080p] - Title.mkv',
            format: 'hevc',
            resolution: '1080p',
        );

        self::assertTrue($result->isSuccess() && $result->getValue() instanceof ProcessOutcome && $result->getValue()->isEvaluated() && !$result->getValue()->hasEffect());
        self::assertFalse($result->isDryRunNoOp(), 'a matching name is an actual no-op, never a dry-run one');
        self::assertSame('', $this->proposedName());
    }

    /** An unreadable video format is a runtimeFailure, not a silent skip. */
    public function testUnreadableVideoFormatIsARuntimeFailure(): void
    {
        $result = $this->rename(
            '/library/MOVIES/Show/Show - S01E01 [x265][1080p] - Title.mkv',
            format: null,
            resolution: '1080p',
        );

        self::assertTrue($result->isFailure());
        self::assertTrue($result->isRuntimeFailure());
    }

    /** An unreadable video resolution is a runtimeFailure. */
    public function testUnreadableVideoResolutionIsARuntimeFailure(): void
    {
        $result = $this->rename(
            '/library/MOVIES/Show/Show - S01E01 [x265][1080p] - Title.mkv',
            format: 'hevc',
            resolution: null,
        );

        self::assertTrue($result->isFailure());
        self::assertTrue($result->isRuntimeFailure());
    }

    /**
     * Every width and height gets a resolution, the DVD sizes an older rule left without one
     * included, so the file is renamed rather than failed: square-pixel DVD encodes from an NTSC
     * source are 480p, from a PAL source 576p, and the wide frames below 528 lines the lines they
     * come nearest.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('sizesWithoutAnOlderAnswer')]
    public function testEverySizeGetsAResolutionTag(int $width, int $height, ?float $frameRate, string $tag): void
    {
        $result = $this->rename(
            '/library/Anime/Angel Links/Angel Links (1999) - S01E01 [x265][1080p] - Title.mkv',
            format: 'hevc',
            resolution: null,
            mediainfo: Result::successWithObject(SizedMediaInfoRecords::withSize($width, $height, $frameRate)),
        );

        $report = $this->wouldChangeReport($result);
        self::assertSame(['Resolution ' . $tag], array_column($report->details[0]->items, 'text'));
        self::assertStringContainsString('[x265][' . $tag . ']', $this->proposedName());
    }

    /** @return array<string, array{int, int, float|null, string}> */
    public static function sizesWithoutAnOlderAnswer(): array
    {
        return [
            '720x540 at 23.976 fps, Angel Links' => [720, 540, 23.976, '480p'],
            '704x528 at 29.97 fps, Argento Soma' => [704, 528, 29.97, '480p'],
            '720x544 with no frame rate' => [720, 544, null, '480p'],
            '720x540 at 25 fps, a PAL source' => [720, 540, 25.0, '576p'],
            '720x592 at 25 fps' => [720, 592, 25.0, '576p'],
            '800x450' => [800, 450, 23.976, '480p'],
            '896x504' => [896, 504, 23.976, '480p'],
            '960x540' => [960, 540, 23.976, '540p'],
            '4480x2520, a name says 2880p for 5K' => [4480, 2520, 23.976, '2880p'],
        ];
    }

    /**
     * A quality name in a Sonarr library takes Sonarr's quality for its source at the file's size,
     * so an HDTV encode of 576 lines is SDTV, and the dry run lists the quality it would set.
     */
    public function testAQualityNameTakesSonarrsQualityAndTheDryRunListsIt(): void
    {
        $this->fileQualities = $this->fileQualities(\App\Config\Model\MediaKind::Series, new RenamedFileQuality(7, 'Sonarr', 'HDTV-576p', 'SDTV', null, new MediaManagerReleaseSelection()));

        $result = $this->rename(
            '/library/Series/Crazy for Palace (2013) - S01E01 - Title [HDTV-576p][x265].mkv',
            format: 'hevc',
            resolution: null,
            mediainfo: Result::successWithObject(SizedMediaInfoRecords::withSize(720, 576, 25.0)),
        );

        $report = $this->wouldChangeReport($result);
        self::assertSame('Crazy for Palace (2013) - S01E01 - Title [SDTV][x265].mkv', basename($this->proposedName()));
        self::assertSame(['Quality SDTV'], array_column($report->details[0]->items, 'text'));
        self::assertContains('Would set the quality in Sonarr from HDTV-576p to SDTV.', $this->detailTexts($report));
    }

    /** A run sets the quality the new name carries and says so, and a refusal says why the quality stays. */
    public function testARunSetsTheQualityOrSaysWhyNot(): void
    {
        $dir = $this->createTemporaryDirectory('rename-mediainfo-quality');
        foreach (['set' => null, 'refused' => 'Allow Changing File Qualities is off.'] as $case => $refusal) {
            $old = $dir . '/' . $case . ' - S01E01 [HDTV-720p][x265].mkv';
            file_put_contents($old, 'video');
            $plan = new RenamedFileQuality(7, 'Sonarr', 'HDTV-720p', 'SDTV', $refusal, new MediaManagerReleaseSelection());
            $qualities = self::createMock(RenamedFileQualities::class);
            $qualities->method('kindFor')->willReturn(\App\Config\Model\MediaKind::Series);
            $qualities->method('plan')->willReturn($plan);
            $qualities->expects($refusal === null ? self::once() : self::never())->method('set')
                ->willReturn(Result::successWithBool(true, 'The quality was set to SDTV in Sonarr.'));
            $this->fileQualities = $qualities;

            $result = $this->rename(
                $old,
                format: 'hevc',
                resolution: null,
                dryRun: false,
                mediainfo: Result::successWithObject(SizedMediaInfoRecords::withSize(704, 528, 29.97)),
            );

            self::assertTrue($result->isSuccess());
            $outcome = $result->getValue();
            self::assertInstanceOf(ProcessOutcome::class, $outcome);
            self::assertFileExists($dir . '/' . $case . ' - S01E01 [SDTV][x265].mkv');
            self::assertInstanceOf(FileReport::class, $outcome->report);
            self::assertContains(
                $refusal === null ? 'Set the quality in Sonarr from HDTV-720p to SDTV.' : 'Sonarr keeps the quality HDTV-720p. ' . $refusal,
                $this->detailTexts($outcome->report),
            );
        }
    }

    /**
     * With Allow Changing File Qualities off in the Sonarr that holds the file, the new file name
     * keeps the quality Sonarr holds, because Sonarr reads the quality from the name when it
     * imports the renamed file, so its rescan would change the quality the permission keeps.
     * The rest of the name still follows MediaInfo, and the report says the quality stays and why.
     */
    public function testWithTheQualityPermissionOffTheNameKeepsTheQualitySonarrHolds(): void
    {
        $this->fileQualities = $this->keptQualities('WEBDL-720p');

        $result = $this->rename(
            "/library/Series/Foster's Home (2004) - S01E07 - [WEBDL-720p][x264] - Dinner.mkv",
            format: 'hevc',
            resolution: null,
            mediainfo: Result::successWithObject(SizedMediaInfoRecords::withSize(1920, 1080, 23.976)),
        );

        $report = $this->wouldChangeReport($result);
        self::assertSame("Foster's Home (2004) - S01E07 - [WEBDL-720p][x265] - Dinner.mkv", basename($this->proposedName()));
        self::assertSame(['Video codec x265'], array_column($report->details[0]->items, 'text'));
        self::assertContains(self::KEPT, $this->detailTexts($report));
    }

    /** A name whose only change would be the quality stays as it is, and the report says why. */
    public function testWithTheQualityPermissionOffANameThatWouldOnlyChangeItsQualityStays(): void
    {
        $this->fileQualities = $this->keptQualities('WEBDL-720p');

        $result = $this->rename(
            "/library/Series/Foster's Home (2004) - S01E07 - [WEBDL-720p][x265] - Dinner.mkv",
            format: 'hevc',
            resolution: null,
            mediainfo: Result::successWithObject(SizedMediaInfoRecords::withSize(1920, 1080, 23.976)),
        );

        self::assertSame('', $this->proposedName());
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertFalse($outcome->hasEffect());
        self::assertInstanceOf(FileReport::class, $outcome->report);
        // The name does not match MediaInfo, so the headline says what kept it, by the name of the
        // connection that holds the file.
        self::assertSame('The name keeps the quality Lab Sonarr holds', $outcome->report->summary);
        self::assertSame([self::NAME_KEPT], $this->detailTexts($outcome->report));
    }

    /**
     * When Sonarr holds another quality than the one in the name, a name whose only change would be
     * its quality still stays, and the headline says the name keeps its own quality rather than the
     * one Sonarr holds, by the name of the connection that holds the file.
     */
    public function testWithTheQualityPermissionOffANameWhoseQualitySonarrDoesNotHoldKeepsItsOwn(): void
    {
        $this->fileQualities = $this->keptQualities('WEBDL-1080p', named: 'WEBDL-720p', why: self::KEPT_OTHER);

        $result = $this->rename(
            "/library/Series/Foster's Home (2004) - S01E06 - [WEBDL-720p][x265] - Busted.mkv",
            format: 'hevc',
            resolution: null,
            mediainfo: Result::successWithObject(SizedMediaInfoRecords::withSize(1920, 1080, 23.976)),
        );

        self::assertSame('', $this->proposedName());
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertFalse($outcome->hasEffect());
        self::assertInstanceOf(FileReport::class, $outcome->report);
        self::assertSame('The name keeps its own quality, not the one Lab Sonarr holds', $outcome->report->summary);
        self::assertSame([self::NAME_KEPT_OTHER], $this->detailTexts($outcome->report));
    }

    /** A bare resolution tag is a quality Sonarr reads too, so it stays with the permission off. */
    public function testWithTheQualityPermissionOffABareResolutionTagStays(): void
    {
        $this->fileQualities = $this->keptQualities('HDTV-720p');

        $result = $this->rename(
            '/library/Series/Show - S01E01 [x264][720p] - Title.mkv',
            format: 'hevc',
            resolution: '1080p',
        );

        $this->wouldChangeReport($result);
        self::assertSame('Show - S01E01 [x265][720p] - Title.mkv', basename($this->proposedName()));
    }

    private const string KEPT = "The quality stays WEBDL-720p in the file name, as Lab Sonarr holds it, because Allow Changing File Qualities is off in Tabularr's Lab Sonarr connection, and Lab Sonarr reads the quality from the file name when it reads the renamed file again. Open Lab Sonarr on the Connections page of Settings, and turn on Allow Changing File Qualities under Sonarr Permissions.";

    /** The sentences for a file that keeps its name, which {@see RenamedFileQualities::kept()} gives beside {@see self::KEPT}. */
    private const string NAME_KEPT = "The file keeps its name, with WEBDL-720p in it, and Lab Sonarr keeps WEBDL-720p, because Allow Changing File Qualities is off in Tabularr's Lab Sonarr connection. Open Lab Sonarr on the Connections page of Settings, and turn on Allow Changing File Qualities under Sonarr Permissions.";

    private const string NAME_KEPT_OTHER = "The file keeps its name, with WEBDL-720p in it, and Lab Sonarr keeps WEBDL-1080p, because Allow Changing File Qualities is off in Tabularr's Lab Sonarr connection. Open Lab Sonarr on the Connections page of Settings, and turn on Allow Changing File Qualities under Sonarr Permissions.";

    private const string KEPT_OTHER = "The quality stays WEBDL-720p in the file name, because Allow Changing File Qualities is off in Tabularr's Lab Sonarr connection, and Lab Sonarr reads the quality from the file name when it reads the renamed file again. Lab Sonarr holds WEBDL-1080p, not the WEBDL-720p in the name, so its quality can change to WEBDL-720p when it reads the renamed file. Open Lab Sonarr on the Connections page of Settings, and turn on Allow Changing File Qualities under Sonarr Permissions.";

    /**
     * Qualities for a file the Sonarr connection holds at `$held` with its quality permission off,
     * whose name keeps `$named`, or `$held` when that is ''.
     */
    private function keptQualities(string $held, string $named = '', string $why = self::KEPT): RenamedFileQualities
    {
        $qualities = self::createStub(RenamedFileQualities::class);
        $qualities->method('kindFor')->willReturn(\App\Config\Model\MediaKind::Series);
        $nameKept = $why === self::KEPT_OTHER ? self::NAME_KEPT_OTHER : self::NAME_KEPT;
        $qualities->method('kept')->willReturn(new RenamedFileQuality(7, 'Sonarr', $held, $named !== '' ? $named : $held, $why, null, 'Lab Sonarr', $nameKept));
        $qualities->method('plan')->willReturn(new RenamedFileQuality(7, 'Sonarr', $held, 'WEBDL-1080p', "Allow Changing File Qualities is off in Tabularr's Lab Sonarr connection. Open Lab Sonarr on the Connections page of Settings, and turn on Allow Changing File Qualities under Sonarr Permissions.", null));

        return $qualities;
    }

    /** A file in neither a Sonarr nor a Radarr library keeps its quality name. */
    public function testAQualityNameOutsideSonarrAndRadarrIsLeftAlone(): void
    {
        $this->fileQualities = $this->fileQualities(null, null);

        $result = $this->rename(
            '/library/Other/Clip [HDTV-720p][x264].mkv',
            format: 'hevc',
            resolution: null,
            mediainfo: Result::successWithObject(SizedMediaInfoRecords::withSize(720, 576, 25.0)),
        );

        self::assertTrue($result->isSuccess());
        self::assertSame('Clip [HDTV-720p][x265].mkv', basename($this->proposedName()));
    }

    private function fileQualities(?\App\Config\Model\MediaKind $kind, ?RenamedFileQuality $plan): RenamedFileQualities
    {
        $qualities = self::createStub(RenamedFileQualities::class);
        $qualities->method('kindFor')->willReturn($kind);
        $qualities->method('plan')->willReturn($plan);

        return $qualities;
    }

    /** @return list<string> the report's text details */
    private function detailTexts(FileReport $report): array
    {
        $texts = [];
        foreach ($report->details as $detail) {
            if ($detail->text !== null) {
                $texts[] = $detail->text;
            }
        }

        return $texts;
    }

    /** A failure fetching mediainfo is propagated as-is. */
    public function testAMediaInfoFailureIsPropagated(): void
    {
        $result = $this->rename(
            '/library/MOVIES/Show/Show - S01E01 [x264][1080p] - Title.mkv',
            format: 'hevc',
            resolution: '1080p',
            mediainfo: Result::runtimeFailure('mediainfo unavailable'),
        );

        self::assertTrue($result->isFailure());
    }

    /** The full live transform: the file is moved to the derived name and a Move OutputFile is produced. */
    public function testLiveRunRenamesToTheDerivedNameAndDeclaresMoveOutput(): void
    {
        $this->tmp = $this->createTemporaryDirectory('rfmi');
        // No ANIME segment, so the language-tag branch stays out and only the format tag moves.
        $old = $this->tmp . DIRECTORY_SEPARATOR . 'Show - S01E01 [x264][1080p] - Title.mkv';
        file_put_contents($old, 'x');
        $sidecar = substr($old, 0, -4) . '.en.srt';
        file_put_contents($sidecar, 'subtitle');
        $sidecarFiles = new SidecarFiles($this->temporaryTransfer(FileTransferFactory::sameDevice()), self::createStub(ResultHandler::class), FixedLongNameConfig::policy(), OwedSidecarMovesFactory::repository());
        // The task always joins the (possibly back-slashed) dir with a forward slash.
        $new = pathinfo($old, PATHINFO_DIRNAME) . '/' . 'Show - S01E01 [x265][1080p] - Title.mkv';

        $result = $this->rename($old, format: 'hevc', resolution: '1080p', dryRun: false, sidecarFiles: $sidecarFiles);

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
        self::assertTrue($outcome->needsUpdate);
        self::assertSame($new, $outcome->outputs[0]->path);
        self::assertSame(OutputKind::Move, $outcome->outputs[0]->kind);
        self::assertSame('subtitle', file_get_contents(substr($new, 0, -4) . '.en.srt'));
        self::assertFileDoesNotExist($sidecar);
        self::assertFileExists($new);
        self::assertFileDoesNotExist($old);
        self::assertSame('Renamed to match MediaInfo', $outcome->report?->summary);
        self::assertCount(2, $outcome->report->details, 'a real run leaves the new name to the diff');
        self::assertSame('Sidecars', $outcome->report->details[1]->label);
        self::assertSame([['text' => 'Show - S01E01 [x265][1080p] - Title.en.srt', 'title' => 'From Show - S01E01 [x264][1080p] - Title.en.srt']], $outcome->report->details[1]->items);
    }

    /**
     * A run that ends after it renamed the video and before its sidecars followed leaves the
     * sidecars written down, and the next run of a task that writes files brings each one to the
     * video's new name. Before, the next run reported "Could not read the video resolution" for
     * each sidecar, which kept the old name for good.
     */
    public function testARunStoppedAfterTheVideoLeavesItsSidecarsForTheNextRun(): void
    {
        $this->tmp = $this->createTemporaryDirectory('rfmi-stopped');
        $old = $this->tmp . '/Show - S01E01 [x264][1080p] - Title';
        $new = $this->tmp . '/Show - S01E01 [x265][1080p] - Title';
        foreach (['.mkv', '-thumb.jpg', '.en.srt', '.nfo'] as $suffix) {
            file_put_contents($old . $suffix, $suffix);
        }
        $owed = new OwedSidecarMovesFactory();
        // The worker ends as it starts the first sidecar's rename, after the video's.
        $engine = $this->temporaryTransfer(FileTransferFactory::stoppingAfterMoves(1));
        $sidecarFiles = new SidecarFiles($engine, self::createStub(ResultHandler::class), FixedLongNameConfig::policy(), $owed->repository);

        $stopped = null;
        try {
            $result = $this->rename($old . '.mkv', format: 'hevc', resolution: '1080p', dryRun: false, transfer: $engine, sidecarFiles: $sidecarFiles);
            self::fail('The run was to stop, and it ended: ' . ($result->isSuccess() ? 'finished' : $result->getMessage()));
            // @phpstan-ignore catch.swallowedException (the throw stands in for a process that ends at this step)
        } catch (\RuntimeException $stop) {
            $stopped = $stop->getMessage();
        }
        self::assertStringStartsWith('The run stopped', (string) $stopped);
        self::assertFileExists($new . '.mkv');
        self::assertFileExists($old . '.en.srt', 'the stop left the subtitle at the old name');
        self::assertSame(1, $owed->count());

        // The worker that wrote the row is gone, as one a person ends is.
        self::assertTrue($owed->db->exec('UPDATE owed_sidecar_moves SET worker_pid = 0'));
        $results = self::createStub(TaskResultRepository::class);
        $results->method('groupListItemsStartingWith')->willReturn(Result::successWithArray([]));
        $logger = new SpyLogger();
        $moved = (new StoppedSidecarMoves($owed->repository, FileTransferFactory::sidecarFiles(), FileTransferFactory::sameDevice(), $results, self::createStub(\App\Tasks\Batch\Processors\StoppedMoveLibraryRows::class), new ResultHandler($logger), $logger, self::createStub(\App\Tasks\Batch\Processors\StoppedMoveUpdates::class), (new \Tests\Support\Library\OwedNameTradesFactory())->stopped(self::createStub(\App\Tasks\Batch\Processors\StoppedMoveLibraryRows::class))))->finish();

        self::assertSame(3, $moved);
        foreach (['-thumb.jpg', '.en.srt', '.nfo'] as $suffix) {
            self::assertSame($suffix, file_get_contents($new . $suffix), $suffix . ' is beside its video');
            self::assertFileDoesNotExist($old . $suffix);
        }
        self::assertSame(0, $owed->count());
    }

    /** A dry run names the sidecar the real run renames with the video, and moves nothing. */
    public function testADryRunNamesTheSidecarsTheRealRunRenames(): void
    {
        $this->tmp = $this->createTemporaryDirectory('rfmi-dry-sidecars');
        $old = $this->tmp . DIRECTORY_SEPARATOR . 'Show - S01E01 [x264][1080p] - Title.mkv';
        file_put_contents($old, 'x');
        $sidecar = substr($old, 0, -4) . '.en.srt';
        file_put_contents($sidecar, 'subtitle');
        $sidecarFiles = new SidecarFiles($this->temporaryTransfer(FileTransferFactory::sameDevice()), self::createStub(ResultHandler::class), FixedLongNameConfig::policy(), OwedSidecarMovesFactory::repository());

        $result = $this->rename($old, format: 'hevc', resolution: '1080p', dryRun: true, sidecarFiles: $sidecarFiles);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileExists($sidecar);
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertNotNull($outcome->report);
        $sidecars = array_values(array_filter($outcome->report->details, static fn($detail): bool => $detail->label === 'Sidecars'));
        self::assertCount(1, $sidecars);
        self::assertSame([['text' => 'Show - S01E01 [x265][1080p] - Title.en.srt', 'title' => 'From Show - S01E01 [x264][1080p] - Title.en.srt']], $sidecars[0]->items);
    }


    /** @return iterable<string, array{string, string}> */
    public static function reportPaths(): iterable
    {
        yield 'unchanged' => ['unchanged', 'The name already matches MediaInfo'];
        yield 'format missing' => ['format', 'Could not read the video format'];
        yield 'resolution missing' => ['resolution', 'MediaInfo gives the video no width or height, so the resolution is unknown'];
        yield 'MediaInfo failed' => ['read', 'Could not read the MediaInfo'];
        yield 'rename failed' => ['rename', 'Could not rename the file'];
        yield 'dry run' => ['dry', 'Would rename to match MediaInfo'];
        yield 'renamed' => ['changed', 'Renamed to match MediaInfo'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reportPaths')]
    public function testEachResultCarriesItsReport(string $path, string $summary): void
    {
        $dir = $this->createTemporaryDirectory('mediainfo-report');
        $source = $dir . '/Video [x264][720p].mkv';
        if ($path === 'unchanged') {
            $source = $dir . '/Video [x265][1080p].mkv';
        }
        file_put_contents($source, 'video');
        if ($path === 'rename') {
            file_put_contents($dir . '/Video [x265][1080p].mkv', 'taken');
        }
        $result = $this->rename(
            $source,
            $path === 'format' ? null : 'hevc',
            $path === 'resolution' ? null : '1080p',
            $path === 'dry',
            $path === 'read' ? Result::runtimeFailure('tool output /private/video.mkv') : null,
        );
        if (in_array($path, ['format', 'resolution', 'read', 'rename'], true)) {
            self::assertTrue($result->isFailure());
            $report = FileReport::failure($result);
            self::assertSame($summary, $report->summary);
            self::assertStringNotContainsString($dir, $report->summary);
            if ($path === 'read') {
                self::assertSame('tool output /private/video.mkv', $report->details[0]->text);
            }
            if ($path === 'rename') {
                self::assertStringContainsString($dir, $report->details[0]->text);
            }
            self::assertFileExists($source);
            return;
        }
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame([true, $path === 'changed', $path === 'dry', false], [$outcome->isEvaluated(), $outcome->changed, $outcome->wouldChange, $outcome->matched]);
        self::assertSame($summary, $outcome->report?->summary);
        $tags = array_values(array_filter($outcome->report->details, static fn($detail): bool => $detail->kind === 'tags'));
        self::assertSame($path === 'unchanged' ? [] : ($path === 'dry' ? ['From MediaInfo', 'New name'] : ['From MediaInfo']), array_column($tags, 'label'));
        foreach ($tags as $tag) {
            self::assertSame(\App\Tasks\Batch\Results\FileReportTagTone::Changed, $tag->tone);
        }
        if ($path !== 'unchanged') {
            self::assertSame(['Video codec x265', 'Resolution 1080p'], array_column($tags[0]->items, 'text'));
        }
    }

    // helpers

    /**
     * The report of a dry run that would rename the file.
     *
     * @param Result<mixed> $result
     */
    private function wouldChangeReport(Result $result): FileReport
    {
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->wouldChange);
        self::assertInstanceOf(FileReport::class, $outcome->report);

        return $outcome->report;
    }

    /**
 * @param Result<mixed>|null $mediainfo overrides the mediainfo fetch result
 * @return Result<mixed>
 */
    private function rename(
        string $path,
        ?string $format,
        ?string $resolution,
        bool $dryRun = true,
        ?Result $mediainfo = null,
        ?\App\Core\Files\FileTransfer $transfer = null,
        bool $deniedClaim = false,
        ?SidecarFiles $sidecarFiles = null,
        ?LoggerInterface $logger = null,
    ): Result {
        $this->echoed = [];

        if ($logger === null) {
            $logger = self::createStub(LoggerInterface::class);
            $logger->method('echo')->willReturnCallback(
                function (mixed $message): void {
                    $this->echoed[] = Cast::toString($message);
                },
            );
        }

        $analyzer = self::createStub(MediaInfoAnalyzer::class);
        $analyzer->method('getVideoFormat')->willReturn($format);
        $analyzer->method('getAudioLanguages')->willReturn([]);

        $mediainfoService = self::createStub(MediaInfoService::class);
        $mediainfoService->method('getMediaInfoWithInMemoryFallback')
            ->willReturn($mediainfo ?? Result::successWithObject(SizedMediaInfoRecords::withResolution($resolution), 'ok'));

        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('isDryRun')->willReturn($dryRun);

        // These cases need a change to make, and the HEVC label gives one, so it is set here,
        // because the task adds no label by default.
        $runOptions = new TaskRunOptions();
        $runOptions->initialize(['hevc_label' => 'x265']);

        $task = new RenameFromMediaInfo(
            $config,
            $logger,
            self::createStub(ResultHandler::class),
            $mediainfoService,
            $analyzer,
            $sidecarFiles ?? FileTransferFactory::sidecarFiles(),
            new LanguageUtils(),
            $runOptions,
            new VersionTagEditor(),
            $this->styleFactory(),
            $transfer ?? $this->temporaryTransfer(FileTransferFactory::sameDevice()),
            FileTransferFactory::renamedNameFitter(),
            new AudioLanguageTag(new LanguageUtils()),
            $this->fileQualities ?? self::createStub(RenamedFileQualities::class),
        );

        $file = new TaskRunFile($path);
        if ($deniedClaim) {
            $this->denyMutation($task, $file);
        }
        return $task->processItem($file);
    }

    /** The name the task would have renamed to, as it announced it in the dry run. */
    private function proposedName(): string
    {
        foreach ($this->echoed as $line) {
            if (str_starts_with($line, 'New Name: ')) {
                return substr($line, strlen('New Name: '));
            }
        }

        return '';
    }

    private function styleFactory(): VersionTagStyleFactory
    {
        $factory = self::createStub(VersionTagStyleFactory::class);
        $factory->method('fromConfig')->willReturn(new VersionTagStyle(
            false,
            'MB',
            VersionTagWrap::Brackets,
            VersionTagPlacement::CustomFormats,
            '',
            '',
        ));

        return $factory;
    }
}
