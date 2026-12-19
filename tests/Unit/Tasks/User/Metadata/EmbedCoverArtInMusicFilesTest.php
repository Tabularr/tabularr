<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Metadata;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\NameMark;
use App\Library\Files\TitleAudioFiles;
use App\Library\Models\ArtworkFlags;
use App\MediaProcessing\MusicTags\CoverImagePreparer;
use App\MediaProcessing\MusicTags\EmbeddedPicture;
use App\MediaProcessing\MusicTags\MusicTagFiles;
use App\MediaProcessing\Pipeline\Models\FileReplacement;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Metadata\EmbedCoverArtInMusicFiles;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use Tests\Support\Artwork\ArtworkTest;
use Tests\Support\MetadataProvider\FixedSearchMatchHolds;
use Tests\Support\MusicTags\MusicFixtures;
use Tests\Support\RunOptionsFactory;

/**
 * Embed Cover Art in Music Files finds an album's cover once, in its folder or from the artwork
 * sources as Cover Source names, and writes it into each real FLAC file of the album, over the
 * artwork walk and the in-memory library of {@see ArtworkTest}.
 */
#[AllowMockObjectsWithoutExpectations]
final class EmbedCoverArtInMusicFilesTest extends ArtworkTest
{
    /** @var list<string> */
    private array $installed = [];

    /** @var list<array{0: int, 1: int}> What the cover was prepared from, as its size, and the largest side asked for. */
    private array $prepared = [];

    /** @var list<int|null> The output size each copy asked the free space check to keep room for. */
    private array $asked = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The harness's table leaves out the extension, which the album's file list filters on.
        self::assertTrue($this->db->exec('DROP TABLE media_files'));
        self::assertTrue($this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, media_item_id INTEGER, file_path TEXT, filename TEXT, file_extension TEXT, edge_hash TEXT, file_size INTEGER, file_mtime INTEGER, deleted_at TEXT)'));
    }

    public function testTheFolderImageIsEmbeddedInEachFile(): void
    {
        $this->album(MediaKind::Music);
        file_put_contents($this->title . '/cover.jpg', MusicFixtures::jpeg());

        $outcome = $this->embed('01.flac');

        self::assertTrue($outcome->changed);
        self::assertSame('Embedded the album cover from cover.jpg', $outcome->report?->summary);
        self::assertSame([MusicFixtures::jpeg()], $this->covers('01.flac'));
        self::assertSame([], $this->requests, 'No source is asked when the folder has the cover.');
        self::assertSame([[strlen(MusicFixtures::jpeg()), 1000]], $this->prepared);
    }

    /**
     * The copy holds the file and the cover, so the free space check keeps room for both: a short
     * music file with a large cover would otherwise ask for its own size only and fill a nearly
     * full disk with a copy several times larger.
     */
    public function testTheCopyAsksForRoomForTheFileAndTheCover(): void
    {
        $this->album(MediaKind::Music);
        $cover = MusicFixtures::jpeg() . str_repeat("\0", 3 * 1024 * 1024);
        file_put_contents($this->title . '/cover.jpg', $cover);
        $before = (int) filesize($this->title . '/01.flac');

        self::assertTrue($this->embed('01.flac', ['largest_side' => 0])->changed);

        self::assertCount(1, $this->asked);
        self::assertGreaterThanOrEqual(strlen($cover) + $before, $this->asked[0] ?? 0);
        self::assertGreaterThanOrEqual((int) filesize($this->title . '/01.flac'), $this->asked[0] ?? 0, 'The copy is no larger than the room asked for.');
    }

    public function testTheFolderImageIsFoundWhateverItsCase(): void
    {
        $this->album(MediaKind::Music);
        file_put_contents($this->title . '/Folder.JPG', MusicFixtures::jpeg());

        self::assertSame('Embedded the album cover from Folder.JPG', $this->embed('01.flac')->report?->summary);
    }

    public function testADiscFolderOfItsOwnGivesItsCover(): void
    {
        $this->album(MediaKind::Music, 'CD1/01.flac');
        file_put_contents($this->title . '/CD1/cover.png', MusicFixtures::png());

        $outcome = $this->embed('CD1/01.flac');

        self::assertSame('Embedded the album cover from cover.png', $outcome->report?->summary);
    }

    public function testAFileWithACoverIsSkippedUnderSkip(): void
    {
        $this->album(MediaKind::Music, '01.flac', [[6, MusicFixtures::picture(3, 'image/jpeg', 'OLD')]]);
        file_put_contents($this->title . '/cover.jpg', MusicFixtures::jpeg());

        $outcome = $this->embed('01.flac');

        self::assertSame('The file already has an embedded cover', $outcome->report?->summary);
        self::assertSame([], $this->installed);
    }

    public function testReplaceTakesTheCoverAndKeepsTheBackCover(): void
    {
        $back = MusicFixtures::picture(4, 'image/png', MusicFixtures::png());
        $this->album(MediaKind::Music, '01.flac', [[6, MusicFixtures::picture(3, 'image/jpeg', 'OLD')], [6, $back]]);
        file_put_contents($this->title . '/cover.jpg', MusicFixtures::jpeg());

        $outcome = $this->embed('01.flac', ['existing_covers' => 'replace']);

        self::assertSame('Replaced the embedded cover with the album cover from cover.jpg', $outcome->report?->summary);
        $blocks = array_values(array_filter(MusicFixtures::readFlac((string) file_get_contents($this->title . '/01.flac'))['blocks'], static fn(array $block): bool => $block['type'] === 6));
        self::assertSame($back, $blocks[0]['body']);
        self::assertCount(2, $blocks);
    }

    public function testTheSameCoverIsNotWrittenAgain(): void
    {
        $this->album(MediaKind::Music, '01.flac', [[6, MusicFixtures::picture(3, 'image/jpeg', MusicFixtures::jpeg())]]);
        file_put_contents($this->title . '/cover.jpg', MusicFixtures::jpeg());

        self::assertSame('The file already has this cover', $this->embed('01.flac', ['existing_covers' => 'replace'])->report?->summary);
    }

    public function testFolderImageOnlyAsksNoSource(): void
    {
        $this->album(MediaKind::Music);
        $this->link('lidarr', flags: ArtworkFlags::POSTER);

        $outcome = $this->embed('01.flac', ['cover_source' => 'folder']);

        self::assertSame('No cover was found for the album', $outcome->report?->summary);
        self::assertSame([], $this->requests);
    }

    public function testWithNoFolderImageTheArtworkSourcesGiveTheCover(): void
    {
        $this->album(MediaKind::Music);
        $this->link('lidarr', flags: ArtworkFlags::POSTER, name: 'Lidarr');

        $outcome = $this->embed('01.flac');

        self::assertNotSame([], $this->requests);
        self::assertStringStartsWith('Embedded the album cover from Lidarr', (string) $outcome->report?->summary);
        self::assertSame([MusicFixtures::png()], $this->covers('01.flac'));
    }

    public function testArtworkSourcesOnlyPassesOverTheFolderImage(): void
    {
        $this->album(MediaKind::Music);
        file_put_contents($this->title . '/cover.jpg', MusicFixtures::jpeg());
        $this->link('lidarr', flags: ArtworkFlags::POSTER, name: 'Lidarr');

        $this->embed('01.flac', ['cover_source' => 'artwork']);

        self::assertSame([MusicFixtures::png()], $this->covers('01.flac'));
    }

    public function testASourceThatDoesNotAnswerWritesNothingInItsPlace(): void
    {
        $this->album(MediaKind::Music);
        $this->link('lidarr', flags: ArtworkFlags::POSTER, name: 'Lidarr');
        $this->response = static fn(): array => self::http(503);

        $outcome = $this->embed('01.flac');

        self::assertStringStartsWith('No cover was written, because ', (string) $outcome->report?->summary);
        self::assertStringEndsWith(' did not answer', (string) $outcome->report?->summary);
        self::assertSame([], $this->installed);
    }

    public function testAGuessedMatchGivesNoCoverFromTheSources(): void
    {
        $this->album(MediaKind::Music);
        $this->searchMatchHolds = new FixedSearchMatchHolds([1 => ['TMDB']]);

        $outcome = $this->embed('01.flac');

        self::assertSame('The title\'s TMDB match must be confirmed first', $outcome->report?->summary);
    }

    public function testAFileOfAMovieBelongsToNoAlbum(): void
    {
        $this->album(MediaKind::Movie);
        file_put_contents($this->title . '/cover.jpg', MusicFixtures::jpeg());

        self::assertSame('The file belongs to no album', $this->embed('01.flac')->report?->summary);
    }

    public function testADryRunReportsTheCoverAndWritesNothing(): void
    {
        $this->album(MediaKind::Music);
        file_put_contents($this->title . '/cover.jpg', MusicFixtures::jpeg());
        $before = (string) file_get_contents($this->title . '/01.flac');

        $outcome = $this->embed('01.flac', [], ['dry_run' => true]);

        self::assertTrue($outcome->wouldChange);
        self::assertSame('Would embed the album cover from cover.jpg', $outcome->report?->summary);
        self::assertSame($before, file_get_contents($this->title . '/01.flac'));
    }

    public function testASmallerCoverInPlaceOfALargerOneWaitsWhenUnsure(): void
    {
        $large = "\xFF\xD8\xFF\xC0\x00\x11\x08" . pack('n', 1400) . pack('n', 1400) . "\x03\x01\x22\x00\x02\x11\x01\x03\x11\x01\xFF\xD9";
        $this->album(MediaKind::Music, '01.flac', [[6, MusicFixtures::picture(3, 'image/jpeg', $large)]]);
        file_put_contents($this->title . '/cover.jpg', MusicFixtures::jpeg());

        $outcome = $this->embed('01.flac', ['existing_covers' => 'replace'], ['finished_output' => 'wait-when-unsure']);

        self::assertSame(NameMark::fromStars('*Finished Output* is *Wait When Unsure*, and the cover it replaces, 1400 × 1400, is larger than the new one, 1 × 1, so the file with the new cover waits in *Staged Files*.'), $outcome->reviewReason);
    }

    public function testACoverMadeSmallerByLargestCoverSizeDoesNotWait(): void
    {
        $large = "\xFF\xD8\xFF\xC0\x00\x11\x08" . pack('n', 1400) . pack('n', 1400) . "\x03\x01\x22\x00\x02\x11\x01\x03\x11\x01\xFF\xD9";
        $this->album(MediaKind::Music, '01.flac', [[6, MusicFixtures::picture(3, 'image/jpeg', $large)]]);
        file_put_contents($this->title . '/cover.jpg', MusicFixtures::jpeg());

        $outcome = $this->embed('01.flac', ['existing_covers' => 'replace', 'largest_side' => 1], ['finished_output' => 'wait-when-unsure']);

        self::assertNull($outcome->reviewReason);
    }

    /**
     * Title 1 of the kind given, with one FLAC file at `$relative` holding these blocks after its
     * stream info.
     *
     * @param list<array{0: int, 1: string}> $blocks
     */
    private function album(MediaKind $kind, string $relative = '01.flac', array $blocks = []): void
    {
        $this->seedTitle($kind);
        $path = $this->seedAlbumFile(2, $relative);
        file_put_contents($path, MusicFixtures::flac([[0, MusicFixtures::streamInfo()], ...$blocks]));
        self::assertTrue($this->db->exec("UPDATE media_files SET file_extension = 'flac'"));
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $runOptions
     */
    private function embed(string $relative, array $options = [], array $runOptions = []): ProcessOutcome
    {
        $this->installed = [];
        $this->prepared = [];
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with($runOptions));
        $temps = self::createStub(OutputTempPathProvider::class);
        $temps->method('forSource')->willReturnCallback(function (string $source, ?string $extension = null, ?array $sizedBy = null, ?int $outputBytes = null): Result {
            $this->asked[] = $outputBytes;

            return Result::successWithString($source . '.tmp-out');
        });
        $installer = self::createStub(FileInstaller::class);
        $installer->method('installNewVersion')->willReturnCallback(function (TaskRunFile $file, string $temp): Result {
            $this->installed[] = basename($file->getEffectivePath());
            rename($temp, $file->getEffectivePath());

            return Result::successWithObject(FileReplacement::make($file->getEffectivePath(), $file->getEffectivePath(), null));
        });
        $preparer = self::createStub(CoverImagePreparer::class);
        $preparer->method('prepare')->willReturnCallback(function (string $bytes, int $largest): Result {
            $this->prepared[] = [strlen($bytes), $largest];

            return Result::successWithObject(new EmbeddedPicture(3, EmbeddedPicture::mimeOf($bytes) ?? 'image/jpeg', $bytes));
        });
        $options = [...EmbedCoverArtInMusicFiles::DEFAULTS, ...$options];
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize($options);
        $task = new EmbedCoverArtInMusicFiles(
            $config,
            $this->logger,
            $this->results,
            new MusicTagFiles(),
            $temps,
            $installer,
            new TitleAudioFiles($this->main, new SqliteRunnerFactory(), $this->logger),
            $this->resolver,
            $preparer,
            $this->searchMatchHolds ?? FixedSearchMatchHolds::none(),
            new ByteFormatter(),
            $taskOptions,
        );
        $file = new TaskRunFile($this->title . '/' . $relative);
        $file->setDbIdentityResolver(static fn(): array => ['media_file_id' => 2, 'media_entry_ids' => [], 'title_path' => '']);
        $result = $task->processItem($file);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /** @return list<string> The pictures of a file's FLAC picture blocks. */
    private function covers(string $relative): array
    {
        $covers = [];
        foreach (MusicFixtures::readFlac((string) file_get_contents($this->title . '/' . $relative))['blocks'] as $block) {
            if ($block['type'] === 6) {
                $mimeLength = MusicFixtures::int('N', $block['body'], 4);
                $descriptionLength = MusicFixtures::int('N', $block['body'], 8 + $mimeLength);
                $at = 12 + $mimeLength + $descriptionLength + 16;
                $covers[] = substr($block['body'], $at + 4, MusicFixtures::int('N', $block['body'], $at));
            }
        }

        return $covers;
    }
}
