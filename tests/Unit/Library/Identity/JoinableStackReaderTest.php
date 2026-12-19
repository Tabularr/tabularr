<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Identity;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Identity\JoinableStack;
use App\Library\Identity\JoinableStackProblem;
use App\Library\Identity\JoinableStackReader;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Rename\SidecarFiles;
use App\Library\Scanner\MediaPartParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileRowLookup;

/** The parts must agree between the folder on disk and the items the library holds. */
final class JoinableStackReaderTest extends TestCase
{
    private const string FOLDER = '/media/Movie (1999)';

    /** @var array<int, list<int>> The entries of each item, by item ID. */
    private array $entriesByItem = [];

    /**
     * A part 1 whose row the database did not answer about fails the read, because a file
     * reported as not in the library would be skipped as if it were.
     */
    public function testAFileWhoseRowReadFailsIsADatabaseFailure(): void
    {
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findLiveFileByPath')->willReturn(FileRowLookup::failed());
        $reader = new JoinableStackReader($files, self::createStub(MediaIdentityRepository::class), new MediaPartParser(), self::createStub(SidecarFiles::class), new ResultHandler(self::createStub(LoggerInterface::class)));

        self::assertTrue($reader->read(self::FOLDER . '/Film CD1.avi')->isDatabaseFailure());
    }

    public function testTheFolderAndTheLibraryAgreeOnTheParts(): void
    {
        $stack = $this->read('Movie (1999) - cd1.avi', ['Movie (1999) - cd1.avi' => 1, 'Movie (1999) - cd2.avi' => 2]);

        self::assertNull($stack->problem);
        self::assertSame(1, $stack->part);
        self::assertSame([1 => self::FOLDER . '/Movie (1999) - cd1.avi', 2 => self::FOLDER . '/Movie (1999) - cd2.avi'], $stack->paths);
        self::assertSame('Movie (1999)', $stack->joinedStem);
    }

    public function testALaterPartReadsAsItsOwnNumber(): void
    {
        self::assertSame(2, $this->read('Movie - cd2.avi', ['Movie - cd1.avi' => 1, 'Movie - cd2.avi' => 2])->part);
    }

    public function testAnEpisodesPartsJoin(): void
    {
        $stack = $this->read('Show - S01E05 - pt1.mkv', ['Show - S01E05 - pt1.mkv' => 1, 'Show - S01E05 - pt2.mkv' => 2], shape: 'episode');

        self::assertNull($stack->problem);
    }

    /** Two films named alike are two titles, so the second is no item of the first's title. */
    public function testAFileOfAnotherTitleIsNotAPart(): void
    {
        $stack = $this->read('Kill Part 1.mkv', ['Kill Part 1.mkv' => 1], onDisk: ['Kill Part 1.mkv', 'Kill Part 2.mkv']);

        self::assertSame(JoinableStackProblem::LibraryDiffers, $stack->problem);
        self::assertSame('Kill Part 2.mkv', $stack->detail);
    }

    public function testAPartTheLibraryNumbersOtherwiseIsNotJoined(): void
    {
        self::assertSame(JoinableStackProblem::LibraryDiffers, $this->read('Movie - cd1.avi', ['Movie - cd1.avi' => 1, 'Movie - cd2.avi' => 1])->problem);
    }

    /** A cd3 that arrived after the last scan must not be left out of the join. */
    public function testAPartNoScanHasSeenIsNotLeftOut(): void
    {
        $stack = $this->read(
            'Movie - cd1.avi',
            ['Movie - cd1.avi' => 1, 'Movie - cd2.avi' => 2],
            onDisk: ['Movie - cd1.avi', 'Movie - cd2.avi', 'Movie - cd3.avi'],
        );

        self::assertSame([JoinableStackProblem::LibraryDiffers, 'Movie - cd3.avi'], [$stack->problem, $stack->detail]);
    }

    /** @param list<string> $others Videos beside cd1 and cd2. */
    #[DataProvider('otherSpellings')]
    public function testASetThatMayGoOnUnderAnotherSpellingIsLeftWhole(string $name, array $others, string $named): void
    {
        $second = str_replace('1', '2', $name);
        $stack = $this->read($name, [$name => 1, $second => 2], onDisk: [$name, $second, ...$others]);

        self::assertSame([JoinableStackProblem::LooseSibling, $named], [$stack->problem, $stack->detail]);
    }

    /** @return iterable<string, array{string, list<string>, string}> */
    public static function otherSpellings(): iterable
    {
        yield 'another container' => ['Movie cd1.avi', ['Movie cd3.mkv'], 'Movie cd3.mkv'];
        yield 'another case' => ['Movie cd1.avi', ['Movie CD3.avi'], 'Movie CD3.avi'];
        yield 'another case of the extension' => ['Movie cd1.avi', ['Movie cd3.AVI'], 'Movie cd3.AVI'];
        yield 'two digits' => ['Movie cd1.avi', ['Movie cd10.avi', 'Movie cd11.avi'], 'Movie cd10.avi'];
        yield 'padded' => ['Movie cd1.avi', ['Movie cd03.avi'], 'Movie cd03.avi'];
        yield 'a letter past h' => ['Movie cd1.avi', ['Movie cdi.avi'], 'Movie cdi.avi'];
        yield 'a name that goes on' => ['Movie cd1 [x264].avi', ['Movie cd3 [X264].mkv'], 'Movie cd3 [X264].mkv'];
    }

    public function testAnUnrelatedVideoDoesNotKeepThePartsApart(): void
    {
        $stack = $this->read(
            'Movie cd1.avi',
            ['Movie cd1.avi' => 1, 'Movie cd2.avi' => 2],
            onDisk: ['Movie cd1.avi', 'Movie cd2.avi', 'Movie.mkv', 'Movie cd1-trailer.avi', 'Other cd3.avi'],
        );

        self::assertNull($stack->problem);
    }

    /** `cd1 of 3` names a third part, wherever it is. */
    public function testAStatedCountIsTheNumberOfParts(): void
    {
        $short = $this->read('Movie (cd1 of 3).avi', ['Movie (cd1 of 3).avi' => 1, 'Movie (cd2 of 3).avi' => 2]);
        self::assertSame([JoinableStackProblem::MissingPart, '3'], [$short->problem, $short->detail]);

        $long = $this->read('Movie.cd1.of.2.avi', ['Movie.cd1.of.2.avi' => 1, 'Movie.cd2.of.2.avi' => 2, 'Movie.cd3.of.2.avi' => 3]);
        self::assertSame(JoinableStackProblem::Ambiguous, $long->problem);

        $whole = $this->read('Movie.cd1.of.2.avi', ['Movie.cd1.of.2.avi' => 1, 'Movie.cd2.of.2.avi' => 2]);
        self::assertSame([null, 'Movie'], [$whole->problem, $whole->joinedStem]);
    }

    public function testTwoEpisodesOfOneTitleAreNotParts(): void
    {
        $this->entriesByItem = [1 => [51], 2 => [52]];

        $stack = $this->read('Planet Part 1.mkv', ['Planet Part 1.mkv' => 1, 'Planet Part 2.mkv' => 2], shape: 'episode');

        self::assertSame([JoinableStackProblem::LibraryDiffers, 'Planet Part 2.mkv'], [$stack->problem, $stack->detail]);
    }

    public function testTwoEditionsAreNotParts(): void
    {
        $names = ['Movie {edition-Part 1}.mkv' => 1, 'Movie {edition-Part 2}.mkv' => 2];

        self::assertSame(JoinableStackProblem::NoStack, $this->read('Movie {edition-Part 1}.mkv', $names)->problem);
    }

    public function testAGapNamesTheMissingPart(): void
    {
        $stack = $this->read('Movie - cd1.avi', ['Movie - cd1.avi' => 1, 'Movie - cd3.avi' => 3]);

        self::assertSame([JoinableStackProblem::MissingPart, '2'], [$stack->problem, $stack->detail]);
    }

    public function testANameOfNothingButTheMarkerHasNoJoinedName(): void
    {
        self::assertSame(JoinableStackProblem::NoName, $this->read('cd1.avi', ['cd1.avi' => 1, 'cd2.avi' => 2])->problem);
    }

    public function testTwoFilesForOnePartAreAmbiguous(): void
    {
        self::assertSame(
            JoinableStackProblem::Ambiguous,
            $this->read('Movie - cd1.avi', ['Movie - cd1.avi' => 1, 'Movie - cda.avi' => 1, 'Movie - cd2.avi' => 2])->problem,
        );
    }

    public function testALoneVideoAnExtraAndAnUnknownFileAreNoStack(): void
    {
        self::assertSame(JoinableStackProblem::NoStack, $this->read('Movie - cd2.avi', ['Movie - cd2.avi' => 1])->problem);
        self::assertSame(JoinableStackProblem::NoStack, $this->read('Movie - cd1.avi', ['Movie - cd1.avi' => 1, 'Movie - cd2.avi' => 2], shape: 'extra')->problem);
        self::assertSame(JoinableStackProblem::NotIndexed, $this->read('Movie - cd1.avi', [], onDisk: ['Movie - cd1.avi', 'Movie - cd2.avi'])->problem);
    }

    public function testAFolderThatCannotBeListedFails(): void
    {
        $result = $this->reader(['Movie - cd1.avi' => 1], Result::fileSystemFailure('gone'), 'film')->read(self::FOLDER . '/Movie - cd1.avi');

        self::assertTrue($result->isFailure());
    }

    /**
     * @param array<string, int> $indexed Each indexed name with its item's part number.
     * @param list<string>|null $onDisk The folder's names, or null for the indexed ones.
     * @param string $shape `film` for a film's video, `episode` for an episode's, or `extra` for an extra's.
     */
    private function read(string $name, array $indexed, ?array $onDisk = null, string $shape = 'film'): JoinableStack
    {
        $result = $this->reader($indexed, Result::successWithArray($onDisk ?? array_keys($indexed)), $shape)->read(self::FOLDER . '/' . $name);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /**
     * @param array<string, int> $indexed
     * @param Result<list<string>> $listing
     */
    private function reader(array $indexed, Result $listing, string $shape): JoinableStackReader
    {
        $kind = $shape === 'extra' ? 'extra' : 'media';
        $linked = $shape === 'episode';
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findLiveFileByPath')->willReturnCallback(FileRowLookup::answering(static fn(string $path): ?array => isset($indexed[basename($path)]) ? ['media_item_id' => 7] : null, ));
        $identity = self::createStub(MediaIdentityRepository::class);
        $identity->method('findMediaItemById')->willReturn(Result::successWithArray(['id' => 1, 'media_title_id' => 3, 'kind' => $kind]));
        $identity->method('findTitleById')->willReturn(Result::successWithArray(['id' => 3, 'kind' => $shape === 'episode' ? 'series' : 'movie']));
        $rows = [];
        foreach ($indexed as $name => $part) {
            $rows[] = ['id' => count($rows) + 1, 'file_path' => self::FOLDER . '/' . $name, 'file_extension' => 'avi', 'media_item_id' => $part, 'item_kind' => $kind, 'item_linked' => $linked, 'item_part' => $part];
        }
        $identity->method('findEntryIdsForItem')->willReturnCallback(fn(int $item): Result => Result::successWithArray($linked ? $this->entriesByItem[$item] ?? [50] : []));
        $identity->method('findLiveTitleFiles')->willReturn(Result::successWithArray($rows));
        $sidecars = self::createStub(SidecarFiles::class);
        $sidecars->method('folderNames')->willReturn($listing);

        return new JoinableStackReader($files, $identity, new MediaPartParser(), $sidecars, new ResultHandler(self::createStub(LoggerInterface::class)));
    }
}
