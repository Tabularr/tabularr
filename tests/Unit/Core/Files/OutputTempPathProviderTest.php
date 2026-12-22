<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\DirectoryWriteAccess;
use App\Core\Files\FileExtension;
use App\Core\Files\HeldOutputTemps;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\TempDirectoryNames;
use App\Core\Files\TempFileRegistry;
use App\Core\Files\TempPlacement;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeTempFileRegistry;
use Tests\Support\Files\FixedDirectoryWriteAccess;
use Tests\Support\Files\FixedHeldOutputTemps;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Temp\ReachesLongSharePaths;

/**
 * Where a processor's output goes, and what it is called when it gets there.
 *
 * The two halves that matter are the placement. The default is beside the source,
 * which is what makes the install a rename on every install rather than on the lucky ones
 *. And the name, whose real extension has to stay last because several ffmpeg
 * commands carry no `-f` and read the muxer off the filename.
 */
final class OutputTempPathProviderTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use ReachesLongSharePaths;

    private string $root;
    private string $source;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('outtemp') . '/outtemp';
        mkdir($this->root . '/Movies/Movie (2020)', 0777, true);
        $this->source = $this->root . '/Movies/Movie (2020)/Movie.2020.mkv';
        file_put_contents($this->source, str_repeat('x', 1024));
    }

    protected function tearDown(): void
    {
        foreach ((array) glob($this->root . '/Movies/Movie (2020)/.tmp/*') as $file) {
            @unlink((string) $file);
        }
        @rmdir($this->root . '/Movies/Movie (2020)/.tmp');
        @rmdir($this->root . '/Movies/Movie (2020)');
        @rmdir($this->root . '/Movies');
        @rmdir($this->root . '/custom');
    }

    //  Placement

    public function testAdditionalOutputStagesBesideDestinationEvenWithCustomReplacementPlacement(): void
    {
        $folder = $this->root . '/destination';
        mkdir($folder);
        $result = $this->provider(TempPlacement::Custom, '')->forDestination($folder . '/Movie.en.mka', $this->source);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(TempDirectoryNames::outputTempDirectoryFor($folder), dirname($result->getValue()));
        self::assertSame('mka', FileExtension::of($result->getValue()));
        $lowSpace = $this->provider(freeSpace: 1023)->forDestination($folder . '/Movie.en.mka', $this->source);
        self::assertTrue($lowSpace->isFailure());
    }

    public function testTheDefaultPlacementIsAHiddenDirectoryBesideTheSource(): void
    {
        $result = $this->provider()->forSource($this->source);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $path = $result->getValue();
        self::assertSame(
            TempDirectoryNames::outputTempDirectoryFor(dirname($this->source)),
            dirname($path),
            'the output must be on the source\'s own filesystem, which is what makes the install a rename',
        );
        self::assertDirectoryExists(dirname($path));
    }

    public function testACustomPlacementUsesTheConfiguredDirectory(): void
    {
        $custom = $this->root . '/custom';
        mkdir($custom, 0777, true);

        $result = $this->provider(TempPlacement::Custom, $custom)->forSource($this->source);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($custom . DIRECTORY_SEPARATOR . '.tmp', dirname($result->getValue()), 'The folder can hold other files, so the app keeps to a folder of its own in it.');
    }

    /**
     *  Refused, not quietly fallen back to `<data root>/temp`.
     *
     * That default is the thing this setting exists to get away from. It is on a different
     * filesystem from the media by construction on the .deb, in Docker and under the Windows
     * service. So reinstating it for a half-configured install would put exactly the person
     * who went looking for this setting back on the slow path while telling them nothing.
     */
    public function testCustomPlacementWithNoDirectoryIsRefusedAndNamesBothSettings(): void
    {
        $result = $this->provider(TempPlacement::Custom, '')->forSource($this->source);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Working File Location', $result->getMessage());
        self::assertStringContainsString('Temp Folder', $result->getMessage());
    }

    /**
     * A configured working directory the boot probe could not write is refused when the path
     * is handed out, which is before the encoding rather than an hour into it.
     *
     * It names the directory, the operating system's reason and the setting, because
     * "could not create the output" names none of the three and is what the write would say
     * on its own.
     */
    public function testACustomDirectoryTheProbeRefusedIsRefusedWithItsReason(): void
    {
        $custom = $this->createTemporaryDirectory('custom-temp');

        $result = $this->provider(
            TempPlacement::Custom,
            $custom,
            directoryWriteAccess: FixedDirectoryWriteAccess::refusing([$custom => 'Permission denied']),
        )->forSource($this->source);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString($custom, $result->getMessage());
        self::assertStringContainsString('Permission denied', $result->getMessage());
        self::assertStringContainsString(SettingsPath::Tasks->value, $result->getMessage());
    }

    /**
     * The default placement is not asked about, because it writes into a `.tmp/` beside the
     * source, which is the user's own media folder rather than a directory the app owns and
     * nothing probes.
     */
    public function testTheBesidePlacementIsNotRefusedByADirectoryProbe(): void
    {
        $result = $this->provider(
            TempPlacement::Beside,
            directoryWriteAccess: FixedDirectoryWriteAccess::refusing([dirname($this->source) => 'Permission denied']),
        )->forSource($this->source);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** An unreadable setting value is the safe placement, not a task that refuses to run. */
    public function testAnUnrecognizedPlacementValueFallsBackToBeside(): void
    {
        self::assertSame(TempPlacement::Beside, $this->provider(null, '', 'sideways')->placement());
    }

    //  The name

    public function testTheNameIsADotTheStemAnEightHexSuffixTheRealExtensionAndTheWaitingEnding(): void
    {
        $result = $this->provider()->forSource($this->source);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertMatchesRegularExpression(
            '/^\.Movie\.2020\.[0-9a-f]{8}\.mkv\.tabularr-part$/',
            basename($result->getValue()),
        );
    }

    /**
     * A run that edits a waiting copy, such as the Edit step of Staged Files, writes its output beside the
     * copy, named for the copy's format before its waiting ending, and an output of a copy that waits under
     * the name an earlier version gave it is named the same way.
     */
    public function testAnOutputOfAWaitingCopyIsNamedForTheCopysFormat(): void
    {
        $copy = (string) $this->provider()->forSource($this->source)->getValue();
        file_put_contents($copy, 'x');
        $earlier = dirname($copy) . '/.Movie.2020.0badc0de.mkv';
        file_put_contents($earlier, 'x');

        $ofCopy = basename((string) $this->provider()->forSource($copy)->getValue());
        $ofEarlier = basename((string) $this->provider()->forSource($earlier)->getValue());

        self::assertMatchesRegularExpression('/^\.\.Movie\.2020\.[0-9a-f]{8}\.[0-9a-f]{8}\.mkv\.tabularr-part$/', $ofCopy);
        self::assertMatchesRegularExpression('/^\.\.Movie\.2020\.0badc0de\.[0-9a-f]{8}\.mkv\.tabularr-part$/', $ofEarlier);
        unlink($earlier);
    }

    /**
     * The extension before the waiting ending names the output's format, which ToolOutputFormats tells
     * FFmpeg and mkvmerge, since neither reads it past the ending.
     */
    /** A 254-character episode name made a 263-character remux output that mkvmerge could not create. */
    public function testASourceNameNearTheLimitGivesANameThatFits(): void
    {
        $source = $this->root . '/Movies/Movie (2020)/' . str_repeat('n', 250) . '.mkv';
        file_put_contents($source, 'x');

        $name = basename((string) $this->provider()->forSource($source)->getValue());
        @unlink($source);

        self::assertLessThanOrEqual(255, strlen($name));
        self::assertMatchesRegularExpression('/^\.n+~[0-9a-f]{8}\.[0-9a-f]{8}\.mkv\.tabularr-part$/', $name);
    }

    public function testAForcedContainerReplacesTheExtensionBeforeTheEnding(): void
    {
        $result = $this->provider()->forSource($this->source, 'mp4');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertMatchesRegularExpression('/^\.Movie\.2020\.[0-9a-f]{8}\.mp4\.tabularr-part$/', basename($result->getValue()));
    }

    public function testTwoRequestsForOneSourceNeverCollide(): void
    {
        $provider = $this->provider();

        $first = $provider->forSource($this->source);
        $second = $provider->forSource($this->source);

        self::assertTrue($first->isSuccess());
        self::assertTrue($second->isSuccess());
        self::assertNotSame($first->getValue(), $second->getValue());
    }

    /**
     * Two outputs of one file draw the same eight characters once in 4.29 billion draws, and an earlier
     * output that still waits in Staged Files then lost its bytes to the later one, which nobody can get
     * back. Every name is drawn again while a file or folder of that name is in the folder.
     */
    public function testAnOutputThatDrawsTheNameOfOneThatWaitsTakesAnotherAndBothAreKept(): void
    {
        $provider = $this->provider(segments: ['aaaa1111', 'aaaa1111', 'aaaa1111', 'bbbb2222', 'cccc3333', 'cccc3333', 'dddd4444']);

        $first = (string) $provider->forSource($this->source)->getValue();
        file_put_contents($first, 'the first output');
        $second = (string) $provider->forSource($this->source)->getValue();
        file_put_contents($second, 'the second output');
        mkdir(dirname($first) . '/.Movie.2020.cccc3333.mkv.tabularr-part');
        $held = $provider->heldPathFor($second, $this->source);

        self::assertSame('.Movie.2020.aaaa1111.mkv.tabularr-part', basename($first));
        self::assertSame('.Movie.2020.bbbb2222.mkv.tabularr-part', basename($second));
        self::assertSame('.Movie.2020.dddd4444.mkv.tabularr-part', basename($held), 'A folder of the name counts as a file of it.');
        self::assertStringEqualsFile($first, 'the first output');
        self::assertStringEqualsFile($second, 'the second output');
        rmdir(dirname($first) . '/.Movie.2020.cccc3333.mkv.tabularr-part');
    }

    //  The free-space pre-check

    /**
     *  The point is WHEN this fails. A Docker install whose `/data` volume is smaller
     * than one remux output used to fail after the whole encode; checked when the path is
     * handed out, it fails in a second and says what it needed.
     */
    public function testNotEnoughRoomIsRefusedBeforeAnythingIsWritten(): void
    {
        file_put_contents($this->source, str_repeat('x', 4 * 1024 * 1024));
        $provider = $this->provider(freeSpace: 1.0);

        $result = $provider->forSource($this->source);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('has 1 B free, and Tabularr keeps 256 MB free beside each output it writes, so the output of', $result->getMessage());
        self::assertStringContainsString('about 4 MB, was not written.', $result->getMessage());
    }

    /**
     * The refusal names the folder as it names the file, in the form a person reads on the system,
     * so on Windows the folder is not written with forward slashes before a backslash.
     */
    public function testTheRefusalNamesTheFolderInTheFormItsFileIsNamedIn(): void
    {
        file_put_contents($this->source, str_repeat('x', 4 * 1024 * 1024));

        foreach ([null, 4 * 1024] as $outputBytes) {
            $message = $this->provider(freeSpace: 1.0)->forSource($this->source, 'srt', outputBytes: $outputBytes)->getMessage();

            $folder = preg_match('/^The disk of (.+?) has /', $message, $match) === 1 ? $match[1] : '';
            self::assertNotSame('', $folder, $message);
            self::assertSame(LogText::path($folder), $folder, 'The folder is named as a person reads it.');
        }
    }

    /**
     * A small output made from a large source, such as an SRT file read from a video's picture
     * subtitle, needs room for the files that estimate it rather than for the video, is sized as
     * the subtitle it is, so it keeps no margin, and is still named and placed after the video.
     */
    public function testAnOutputSizedByOtherFilesNeedsRoomOnlyForThem(): void
    {
        $track = dirname($this->source) . '/track.sup';
        file_put_contents($track, str_repeat('x', 3 * 1024 * 1024));
        file_put_contents($this->source, str_repeat('x', 8 * 1024 * 1024));
        $needed = (float) 3 * 1024 * 1024;

        $refused = $this->provider(freeSpace: $needed - 1)->forSource($this->source, 'srt', [$track]);
        $issued = $this->provider(freeSpace: $needed)->forSource($this->source, 'srt', [$track]);
        unlink($track);

        self::assertTrue($refused->isFailure());
        self::assertTrue($issued->isSuccess(), $issued->getMessage());
        self::assertStringStartsWith('.Movie.2020.', basename($issued->getValue()));
        self::assertStringEndsWith('.srt.tabularr-part', $issued->getValue());
    }

    /**
     * A subtitle output keeps only its own size free whatever its size, so it is written on a
     * nearly full disk, where a video output keeps the whole margin whatever its size.
     */
    public function testASubtitleOutputKeepsOnlyItsOwnSizeFreeAndAVideoTheMargin(): void
    {
        $subtitle = dirname($this->source) . '/Movie.2020.en.srt';
        $size = (int) (SettingsRegistry::TEMP_FREE_SPACE_MARGIN_BYTES / 100) + 150_000;
        file_put_contents($subtitle, str_repeat('x', $size));

        $issued = $this->provider(freeSpace: (float) $size)->forSource($subtitle);
        $refused = $this->provider(freeSpace: (float) $size - 1)->forSource($subtitle);
        unlink($subtitle);

        self::assertTrue($issued->isSuccess(), $issued->getMessage());
        self::assertTrue($refused->isFailure());
        self::assertStringContainsString(sprintf('has %s bytes free, less than the %s bytes the output of', number_format($size - 1), number_format($size)), $refused->getMessage());
        self::assertStringNotContainsString('256 MB', $refused->getMessage());

        file_put_contents($this->source, str_repeat('x', 1024));
        $video = $this->provider(freeSpace: (float) SettingsRegistry::TEMP_FREE_SPACE_MARGIN_BYTES + 1023)->forSource($this->source);
        self::assertTrue($video->isFailure());
        self::assertStringContainsString('Tabularr keeps 256 MB free beside each output it writes', $video->getMessage());
    }

    /**
     * An output whose size the task knows before it asks, such as an SRT file it has read or a
     * cover script it has written, is sized by those bytes rather than by its source.
     */
    public function testAnOutputOfKnownSizeNeedsRoomForItsBytes(): void
    {
        file_put_contents($this->source, str_repeat('x', 8 * 1024 * 1024));

        $issued = $this->provider(freeSpace: 6000.0)->forSource($this->source, 'srt', outputBytes: 6000);
        $refused = $this->provider(freeSpace: 5999.0)->forSource($this->source, 'srt', outputBytes: 6000);

        self::assertTrue($issued->isSuccess(), $issued->getMessage());
        self::assertTrue($refused->isFailure());
        self::assertStringContainsString('has 5,999 bytes free, less than the 6,000 bytes the output of', $refused->getMessage());
    }

    /** One output of several files needs room for them together, beside the first of them. */
    public function testAnOutputOfSeveralFilesNeedsRoomForAllOfThem(): void
    {
        $second = dirname($this->source) . '/Movie.2020.cd2.mkv';
        file_put_contents($second, str_repeat('x', 4 * 1024 * 1024));
        $needed = (float) SettingsRegistry::TEMP_FREE_SPACE_MARGIN_BYTES + 1024 + 4 * 1024 * 1024;

        $refused = $this->provider(freeSpace: $needed - 1)->forSources([$this->source, $second], 'mkv');
        $issued = $this->provider(freeSpace: $needed)->forSources([$this->source, $second], 'mkv');
        unlink($second);

        self::assertTrue($refused->isFailure());
        self::assertStringContainsString('about 4 MB, was not written.', $refused->getMessage());
        self::assertTrue($issued->isSuccess(), $issued->getMessage());
        self::assertStringStartsWith('.Movie.2020.', basename($issued->getValue()));
    }

    /**
     * A task that writes pieces beside its output and joins it from them, as an exact cut does, needs
     * room for both in the folder it writes in, and the refusal says how much the two need. Where the
     * output is installed the pieces are gone, so that disk needs room for the output alone.
     */
    public function testAnOutputJoinedFromPiecesNeedsRoomForBoth(): void
    {
        file_put_contents($this->source, str_repeat('x', 4 * 1024 * 1024));
        $output = (float) SettingsRegistry::TEMP_FREE_SPACE_MARGIN_BYTES + 4 * 1024 * 1024;
        $needed = $output + 3 * 1024 * 1024;

        $refused = $this->provider(freeSpace: $needed - 1)->forSource($this->source, pieceBytes: 3 * 1024 * 1024);
        $issued = $this->provider(freeSpace: $needed)->forSource($this->source, pieceBytes: 3 * 1024 * 1024);
        $several = $this->provider(freeSpace: $needed - 1)->forSources([$this->source], 'mkv', 3 * 1024 * 1024);

        self::assertTrue($refused->isFailure());
        self::assertStringContainsString('with the pieces it is joined from, about 7 MB, was not written.', $refused->getMessage());
        self::assertTrue($issued->isSuccess(), $issued->getMessage());
        self::assertTrue($several->isFailure());

        $custom = $this->root . '/custom';
        mkdir($custom, 0777, true);
        $beside = $this->provider(TempPlacement::Custom, $custom, freeSpaceBy: static fn(string $directory): float => str_contains(str_replace('\\', '/', $directory), '/custom') ? 1.0e12 : $output);
        self::assertTrue($beside->forSource($this->source, pieceBytes: 3 * 1024 * 1024)->isSuccess());
    }

    /**
     * A Temp Directory on another disk with room is not enough, because the output is copied
     * beside the original before the swap, while the original still holds its own room.
     */
    public function testACustomDirectoryAlsoNeedsRoomBesideTheOriginal(): void
    {
        $custom = $this->root . '/custom';
        mkdir($custom, 0777, true);
        $library = dirname($this->source);
        $provider = $this->provider(TempPlacement::Custom, $custom, freeSpaceBy: static fn(string $directory): float => str_contains(str_replace('\\', '/', $directory), '/custom') ? 1.0e12 : 1.0);

        $result = $provider->forSource($this->source);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('The disk of ' . LogText::path($library), $result->getMessage());
    }

    /** A share that will not answer the question has not said no. */
    public function testAFilesystemThatCannotReportFreeSpaceIsNotTreatedAsFull(): void
    {
        $result = $this->provider(freeSpace: false)->forSource($this->source);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    //  The ledger

    public function testTheIssuedPathIsRecordedAgainstItsSource(): void
    {
        $registry = $this->createMock(TempFileRegistry::class);
        $registry->expects(self::once())
            ->method('remember')
            ->with(self::anything(), $this->source)
            ->willReturn(Result::success());
        $registry->method('issuedFor')->willReturn(Result::successWithArray([]));

        $result = $this->provider(registry: $registry)->forSource($this->source);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** A name a tool writes beside an issued temp, such as a split segment, is recorded against its source too. */
    public function testANameAToolWritesIsRecordedAgainstItsSource(): void
    {
        $segment = dirname($this->source) . '/.tmp/Movie.2020.0badc0de_000.mkv';
        $registry = $this->createMock(TempFileRegistry::class);
        $registry->expects(self::once())->method('remember')->with($segment, $this->source)->willReturn(Result::success());

        $this->provider(registry: $registry)->recordWritten($segment, $this->source);
    }

    /**
     * A bookkeeping row that will not save is not a reason to refuse to process a file:
     * the scan's own backstop sweeps what this would have recorded.
     */
    public function testALedgerThatCannotWriteDoesNotStopTheTask(): void
    {
        $registry = self::createStub(TempFileRegistry::class);
        $registry->method('remember')->willReturn(Result::databaseFailure('runtime.db is read-only'));
        $registry->method('issuedFor')->willReturn(Result::successWithArray([]));

        $result = $this->provider(registry: $registry)->forSource($this->source);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    //  An earlier run's unfinished output

    /**
     * A run that a stop cut off leaves its partial output in `.tmp/`, and the next run on the
     * same file removes it before issuing its own path. The process that wrote it is
     * gone, so the file is nobody's work.
     */
    public function testTheNextRunRemovesTheOutputADeadRunLeft(): void
    {
        $left = $this->leftOutput('Movie.2020.0badc0de.mkv');
        $registry = $this->registryHolding([$left => self::DEAD_PID]);

        $result = $this->provider(registry: $registry)->forSource($this->source);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileDoesNotExist($left);
        self::assertSame([$left], $registry->forgotten);
        self::assertSame(dirname($left), dirname($result->getValue()), 'The new output still has its folder.');
    }

    /**
     * The source that a finished move set aside is recorded for its copy, which is the library
     * file a later task works on. It is a whole file of a person's and no output, so it stays.
     */
    public function testTheSourceAMoveSetAsideIsNeverRemovedAsAnOutput(): void
    {
        $aside = dirname($this->source) . '/Elsewhere.mkv.0badc0de.move-finishing';
        file_put_contents($aside, 'a whole file');
        $registry = $this->registryHolding([$aside => self::DEAD_PID]);

        self::assertTrue($this->provider(registry: $registry)->forSource($this->source)->isSuccess());

        self::assertSame('a whole file', file_get_contents($aside));
        self::assertSame([], $registry->forgotten);
    }

    /** A file whose process is alive is that process's work, so it stays. */
    public function testAnOutputWhoseRunIsAliveStays(): void
    {
        $left = $this->leftOutput('Movie.2020.1ive0000.mkv');
        $registry = $this->registryHolding([$left => (int) getmypid()]);

        self::assertTrue($this->provider(registry: $registry)->forSource($this->source)->isSuccess());

        self::assertFileExists($left);
        self::assertSame([], $registry->forgotten);
    }

    /** A staged output waits for the user, and a held list that cannot be read removes nothing. */
    public function testAHeldOutputAndAnUnreadableHeldListRemoveNothing(): void
    {
        $left = $this->leftOutput('Movie.2020.5ta9ed00.mkv');

        $held = $this->provider(registry: $this->registryHolding([$left => self::DEAD_PID]), heldOutputTemps: new FixedHeldOutputTemps([$left]))
            ->forSource($this->source);
        self::assertTrue($held->isSuccess(), $held->getMessage());
        self::assertFileExists($left);

        $unread = $this->provider(registry: $this->registryHolding([$left => self::DEAD_PID]), heldOutputTemps: new FixedHeldOutputTemps([], unreadable: true))
            ->forSource($this->source);
        self::assertTrue($unread->isSuccess(), $unread->getMessage());
        self::assertFileExists($left);
    }

    //  Releasing a path takes the directory with it

    /**
     *  Found on a CIFS share on 2026-09-05. The install
     * itself was perfect. Both hops renamed, 16 ms between them, on a CIFS share. And the
     * folder still held an empty `.tmp/` afterwards. Nothing removed it:
     * `FileTransfer::pruneStagingDirectory()` runs only on the stream-copy path and prunes
     * the DESTINATION's staging directory, while a `beside` install renames out of the
     * SOURCE folder's `.tmp/`, which this class created and FileTransfer never sees.
     */
    public function testReleasingTheLastPathRemovesTheStagingDirectory(): void
    {
        $provider = $this->provider();
        $path = $provider->forSource($this->source)->getValue();
        self::assertIsString($path);

        $directory = dirname($path);
        self::assertDirectoryExists($directory, 'forSource() should have created .tmp/.');

        $provider->release($path);

        self::assertDirectoryDoesNotExist(
            $directory,
            'The empty .tmp/ folder outlived the file it was made for.',
        );
    }

    /**
     * A `.tmp/` an older version made has no `.ignore` file, so a new output issued into it gives
     * the folder one, and the file that already waits there is kept out of Emby on Windows too.
     */
    public function testAnOutputIssuedIntoATmpFolderWithoutAnIgnoreFileGivesItOne(): void
    {
        $older = dirname($this->source) . '/.tmp';
        mkdir($older);
        file_put_contents($older . '/.Movie (2020).aaaa1111.mkv', 'waits from an older version');

        $path = $this->provider()->forSource($this->source)->getValue();

        self::assertIsString($path);
        self::assertSame($older, strtr(dirname($path), '\\', '/'));
        self::assertFileExists($older . '/.ignore');
    }

    /**
     * A second job staging into the same folder still has its file in there.
     *
     * The loser of that race simply does not remove the directory. `@rmdir` on a
     * non-empty one fails, and is meant to.
     */
    public function testReleasingOnePathLeavesADirectoryAnotherFileIsStillIn(): void
    {
        $provider = $this->provider();
        $mine = $provider->forSource($this->source)->getValue();
        $theirs = $provider->forSource($this->source)->getValue();
        self::assertIsString($mine);
        self::assertIsString($theirs);
        file_put_contents($theirs, 'a second job is mid-write');

        $provider->release($mine);

        self::assertDirectoryExists(
            dirname($mine),
            'A .tmp/ still holding another job\'s output was removed.',
        );

        @unlink($theirs);
    }

    /**
     * A name is given to a tool before the tool writes its file, so a folder that is empty while a name
     * in it still waits is where the next file goes. An exact cut that failed gave its last piece back,
     * the folder went, and FFmpeg's keyframe cut found no folder to write its parts into.
     */
    public function testReleasingOnePathKeepsTheFolderAnotherNameStillWaitsIn(): void
    {
        foreach ([[TempPlacement::Beside, ''], [TempPlacement::Custom, $this->root . '/working']] as [$placement, $folder]) {
            if ($folder !== '') {
                mkdir($folder);
            }
            $provider = $this->provider($placement, $folder, registry: new FakeTempFileRegistry());
            $piece = $provider->forSource($this->source)->getValue();
            $part = $provider->forSource($this->source)->getValue();
            self::assertIsString($piece);
            self::assertIsString($part);

            $provider->release($piece);
            self::assertDirectoryExists(dirname($part), 'The folder of a file that is about to be written was removed.');

            $provider->release($part);
            self::assertDirectoryDoesNotExist(dirname($part));
        }
    }

    /** A ledger that cannot say whether a name still waits keeps the folder, which a later scan removes. */
    public function testALedgerThatCannotBeReadKeepsTheFolder(): void
    {
        $registry = self::createStub(TempFileRegistry::class);
        $registry->method('remember')->willReturn(Result::success());
        $registry->method('forget')->willReturn(Result::success());
        $registry->method('issuedFor')->willReturn(Result::successWithArray([]));
        $registry->method('isAwaitedIn')->willReturn(Result::databaseFailure('locked'));
        $provider = $this->provider(registry: $registry);
        $path = $provider->forSource($this->source)->getValue();
        self::assertIsString($path);

        $provider->release($path);

        self::assertDirectoryExists(dirname($path));
    }

    /**
     * A `custom` placement's `temp_dir` is the USER's directory, not a `.tmp/` this class
     * made, and releasing a path inside it must never remove it.
     */
    public function testReleasingNeverRemovesACustomTempDirectory(): void
    {
        $custom = $this->root . '/custom';
        mkdir($custom, 0777, true);

        $provider = $this->provider(TempPlacement::Custom, $custom);
        $path = $provider->forSource($this->source)->getValue();
        self::assertIsString($path);
        self::assertSame($custom . DIRECTORY_SEPARATOR . '.tmp', dirname($path));

        $provider->release($path);

        self::assertDirectoryExists(
            $custom,
            'release() deleted the temp folder the user configured.',
        );
    }

    //  A share path past MAX_PATH

    /** The size check reads a long share source, so a full disk is refused there as well. */
    #[Group('long-share-path')]
    public function testALongSharePathIsMeasuredForItsRoom(): void
    {
        $source = $this->longShareSource();

        $result = $this->provider(freeSpace: 1.0)->forSource($source);

        self::assertTrue($result->isFailure(), 'An unread source size skips the check and answers success.');
        self::assertStringContainsString('so the output of ', $result->getMessage());
        self::assertStringContainsString('about 1 KB, was not written.', $result->getMessage());
    }

    #[Group('long-share-path')]
    public function testReleasingALongSharePathRemovesItsStagingDirectory(): void
    {
        $source = $this->longShareSource();
        $provider = $this->provider();
        $path = $provider->forSource($source)->getValue();
        self::assertIsString($path);
        self::assertStringStartsWith(dirname($source) . '/.tmp/', str_replace('\\', '/', $path), 'The path keeps the stored spelling.');

        $provider->release($path);

        self::assertDirectoryDoesNotExist(
            $this->root . '/' . self::longFolderName('a') . '/' . self::longFolderName('b') . '/.tmp',
            'The empty .tmp/ beside a long share path outlived its file.',
        );
    }

    private function longShareSource(): string
    {
        $folder = $this->longShareFolder($this->root, self::longFolderName('a') . '/' . self::longFolderName('b'));
        file_put_contents($this->root . '/' . self::longFolderName('a') . '/' . self::longFolderName('b') . '/Movie.mkv', str_repeat('x', 1024));

        return $folder . '/Movie.mkv';
    }

    //  Helpers

    /** A process number no process holds, so the ledger row's owner reads as gone. */
    private const int DEAD_PID = 2147483000;

    /** A file an earlier run wrote into the source's `.tmp/` and never finished. */
    private function leftOutput(string $name): string
    {
        $directory = TempDirectoryNames::outputTempDirectoryFor(dirname($this->source));
        if (!is_dir($directory)) {
            mkdir($directory);
        }
        $path = $directory . '/' . $name;
        file_put_contents($path, 'partial remux');

        return $path;
    }

    /** @param array<string, int> $issued */
    private function registryHolding(array $issued): FakeTempFileRegistry
    {
        return new FakeTempFileRegistry($issued);
    }

    /** @param list<string> $segments The characters each new name draws in turn, after which they are random. */
    private function provider(
        ?TempPlacement    $placement = null,
        string            $tempDir = '',
        ?string           $rawPlacement = null,
        float|false       $freeSpace = 1.0e12,
        ?TempFileRegistry $registry = null,
        ?DirectoryWriteAccess $directoryWriteAccess = null,
        ?HeldOutputTemps  $heldOutputTemps = null,
        ?\Closure         $freeSpaceBy = null,
        array             $segments = [],
    ): OutputTempPathProvider {
        $config = new class (
            $rawPlacement ?? ($placement ?? TempPlacement::Beside)->value,
            $tempDir,
        ) extends Config {
            /** @noinspection PhpMissingParentConstructorInspection — a real Config loads a real config.json. */
            public function __construct(
                private readonly string $placement,
                private readonly string $tempDir,
            ) {}

            #[\Override]
            public function fileSettingString(string $key): string
            {
                return match ($key) {
                    'temp_placement' => $this->placement,
                    'temp_dir' => $this->tempDir,
                    default => '',
                };
            }
        };

        if ($registry === null) {
            $registry = self::createStub(TempFileRegistry::class);
            $registry->method('remember')->willReturn(Result::success());
            // `Result` is final, so PHPUnit cannot invent a return value for an
            // unconfigured method. It throws instead of handing back null, which is what
            // the release tests below hit before this line existed.
            $registry->method('forget')->willReturn(Result::success());
            $registry->method('issuedFor')->willReturn(Result::successWithArray([]));
            $registry->method('isAwaitedIn')->willReturn(Result::successWithBool(false));
        }

        return new class (
            $config,
            $registry,
            new ResultHandler(FileTransferFactory::silentLogger()),
            FileTransferFactory::silentLogger(),
            $directoryWriteAccess ?? FixedDirectoryWriteAccess::allWritable(),
            $freeSpace,
            $heldOutputTemps ?? new FixedHeldOutputTemps([]),
            $freeSpaceBy,
            $segments,
        ) extends OutputTempPathProvider {
            public function __construct(
                Config            $config,
                TempFileRegistry  $registry,
                ResultHandler     $resultHandler,
                LoggerInterface   $logger,
                DirectoryWriteAccess $directoryWriteAccess,
                private readonly float|false $freeSpace,
                HeldOutputTemps   $heldOutputTemps,
                private readonly ?\Closure $freeSpaceBy,
                /** @var list<string> The characters each new name draws in turn, after which they are random. */
                private array $segments,
            ) {
                parent::__construct($config, $registry, $resultHandler, $logger, $directoryWriteAccess, \Tests\Support\FileTransferFactory::sameDevice(), $heldOutputTemps);
            }

            /**
             * The development host has hundreds of gigabytes free, so the refusal. The whole point
             * of checking early is unreachable without saying otherwise.
             */
            #[\Override]
            protected function freeSpaceOf(string $directory): float|false
            {
                if ($this->freeSpaceBy === null) {
                    return $this->freeSpace;
                }
                $free = ($this->freeSpaceBy)($directory);

                return is_float($free) ? $free : false;
            }

            /** Random characters cannot be drawn twice on purpose, so the test gives the ones each name draws. */
            #[\Override]
            protected function drawSegment(): string
            {
                return array_shift($this->segments) ?? parent::drawSegment();
            }
        };
    }
}
