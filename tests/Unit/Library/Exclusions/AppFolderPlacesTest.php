<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Exclusions;

use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Core\Cache\VersionedCache;
use App\Core\Files\DiskOps;
use App\Core\Files\UnreachableRootGuard;
use App\Library\Exclusions\AppFolder;
use App\Library\Exclusions\AppFolderPlace;
use App\Library\Exclusions\AppFolderPlaces;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Where an app folder lies among the library paths, as it is spelled and as the disk says. */
final class AppFolderPlacesTest extends TestCase
{
    /** @var array<string, string> the disk's number of each folder */
    private array $numbers = [];

    /** @var array<string, string> where each folder lands */
    private array $landings = [];

    private int $questions = 0;

    /** @return iterable<string, array{string, AppFolderPlace}> */
    public static function spelled(): iterable
    {
        yield 'beside them' => ['/data/temp', new AppFolderPlace()];
        yield 'inside a library' => ['/media/Movies/Work', new AppFolderPlace(['/media/Movies/Work'])];
        yield 'with a trailing slash' => ['/media/Movies/Work/', new AppFolderPlace(['/media/Movies/Work'])];
        yield 'through a parent folder' => ['/media/TV/../Movies/Work', new AppFolderPlace(['/media/Movies/Work'])];
        yield 'a library folder' => ['/media/Movies', new AppFolderPlace(same: ['/media/Movies'])];
        yield 'holding libraries' => ['/media', new AppFolderPlace(holds: ['/media/Movies', '/media/TV'])];
        yield 'a work folder' => ['/work', new AppFolderPlace(same: ['/work'])];
        yield 'a name that starts alike' => ['/media/Movies 2', new AppFolderPlace()];
    }

    #[DataProvider('spelled')]
    public function testAFolderIsComparedAsItIsSpelledWhileNoDiskAnswers(string $folder, AppFolderPlace $place): void
    {
        self::assertEquals($place, $this->places()->placeOf($folder));
    }

    /** A drive letter, a share path, and a second mount of one folder share its number. */
    public function testAFolderInsideALibraryUnderAnotherSpellingIsFoundByItsNumber(): void
    {
        $this->numbers = [
            '/mnt/nas' => '9:1', '/mnt/nas/Movies' => '9:2', '/mnt/nas/Movies/Work' => '9:3', '/mnt/nas/Movies/Work/Deep' => '9:4',
            '/media/Movies' => '9:2', '/media/Movies/Work' => '9:3', '/media/Movies/Work/Deep' => '9:4', '/media' => '1:1', '/mnt' => '1:2',
        ];

        self::assertEquals(new AppFolderPlace(['/media/Movies/Work/Deep']), $this->places()->placeOf('/mnt/nas/Movies/Work/Deep'));
        self::assertEquals(new AppFolderPlace(same: ['/media/Movies']), $this->places()->placeOf('/mnt/nas/Movies'));
    }

    public function testAFolderThatHoldsALibraryUnderAnotherSpellingIsFoundByItsNumber(): void
    {
        $this->numbers = ['/mnt/nas' => '9:1', '/media' => '9:1', '/media/Movies' => '9:2', '/media/TV' => '9:5', '/work' => '1:9'];

        self::assertEquals(new AppFolderPlace(holds: ['/media/Movies', '/media/TV']), $this->places()->placeOf('/mnt/nas'));
    }

    /** Windows names where a drive letter leads, also on a filesystem that numbers no file. */
    public function testAFolderIsFoundByWhereItLands(): void
    {
        $this->landings = [
            'Z:/Movies/Work' => '\\\\?\\UNC\\nas\\media\\Movies\\Work', 'Z:/Movies' => '\\\\?\\UNC\\nas\\media\\Movies', 'Z:/' => '\\\\?\\UNC\\nas\\media',
            'Z:' => '\\\\nas\\media', '//nas/media/Movies' => '\\\\nas\\media\\Movies', '//nas/media/TV' => '\\\\nas\\media\\TV',
        ];
        $places = $this->places(['//nas/media/Movies', '//nas/media/TV']);

        self::assertEquals(new AppFolderPlace(['//nas/media/Movies/Work']), $places->placeOf('Z:/Movies/Work'));
        self::assertEquals(new AppFolderPlace(same: ['//nas/media/Movies']), $places->placeOf('Z:/Movies'));
        self::assertEquals(new AppFolderPlace(holds: ['//nas/media/Movies', '//nas/media/TV']), $places->placeOf('Z:'));
    }

    /** Two drives of one kind can number their roots alike, and then the library keeps its folder. */
    public function testTwoDrivesWhoseRootsHaveOneNumberAreNotOne(): void
    {
        $this->numbers = ['X:' => '0:1', 'X:/Work' => '0:7', 'Y:' => '0:1', 'Y:/Work' => '0:8'];
        $this->landings = ['X:/Work' => 'X:/Work', 'Y:' => 'Y:/'];

        self::assertEquals(new AppFolderPlace(), $this->places(['Y:/Films'])->placeOf('X:/Work'));
        $this->numbers['Y:/Films'] = '0:1';
        self::assertEquals(new AppFolderPlace(), $this->places(['Y:/Films'])->placeOf('X:/Work'));
    }

    /** A filesystem that numbers no file and names no landing says nothing. */
    public function testAFilesystemThatNumbersNoFileMatchesNothing(): void
    {
        $this->numbers = ['/mnt/a' => '', '/media/Movies' => '', '/media/TV' => '', '/work' => ''];

        self::assertEquals(new AppFolderPlace(), $this->places()->placeOf('/mnt/a'));
    }

    /** A default folder is inside the data root, so the usual install asks the disk nothing. */
    public function testADefaultFolderAsksTheDiskNothing(): void
    {
        self::assertSame([], $this->places()->configured());
        self::assertSame(0, $this->questions);
    }

    public function testEachFolderASettingNamesHasAPlace(): void
    {
        $places = $this->places(settings: ['trash_dir' => '/media/Movies/Bin', 'transcode_dir' => '/media/TV']);

        self::assertEquals(
            ['trash_dir' => new AppFolderPlace(['/media/Movies/Bin']), 'transcode_dir' => new AppFolderPlace(same: ['/media/TV'])],
            $places->configured(),
        );
    }

    public function testAFolderThatIsOrHoldsALibraryIsRefusedAndOneInsideIsNot(): void
    {
        $places = $this->places();

        self::assertStringContainsString('that is the folder of a library', (string) $places->refusal(AppFolder::Temp, '/media/Movies'));
        self::assertStringContainsString('it holds /media/Movies', (string) $places->refusal(AppFolder::Trash, '/media'));
        self::assertNull($places->refusal(AppFolder::Transcode, '/media/Movies/Streams'));
        self::assertNull($places->refusal(AppFolder::Transcode, '/streams'));
        self::assertNull($places->refusal(AppFolder::Trash, ' '));
    }

    public function testAPathThatIsOrLiesInAChosenFolderIsRefusedAndOneAroundItIsNot(): void
    {
        $places = $this->places([], ['temp_dir' => '/scratch']);

        self::assertStringContainsString('also the Temp Directory', (string) $places->pathRefusal('/scratch'));
        self::assertStringContainsString('inside the Temp Directory', (string) $places->pathRefusal('/scratch/Films'));
        self::assertNull($places->pathRefusal('/'));
        self::assertNull($places->pathRefusal('/media/Films'));
    }

    /**
     * @param list<string> $roots
     * @param array<string, string> $settings
     */
    private function places(array $roots = ['/media/Movies', '/media/TV', '/work'], array $settings = []): AppFolderPlaces
    {
        $config = self::createStub(Config::class);
        $config->method('fileSettingString')->willReturnCallback(static fn(string $key): string => $settings[$key] ?? '');
        $registry = self::createStub(LibraryRegistry::class);
        $registry->method('getLibrariesAndWorkFolders')->willReturn([
            new Library('films', 'Films', '', array_map(static fn(string $root): LibraryPath => new LibraryPath($root, 'movie', 1, null, false), array_slice($roots, 0, 2))),
            new Library('work', 'Work', '', array_map(static fn(string $root): LibraryPath => new LibraryPath($root, 'unknown', 1, null, false), array_slice($roots, 2)), LibraryKind::WorkFolder),
        ]);
        $cache = self::createStub(VersionedCache::class);
        $cache->method('get')->willReturnCallback(static fn(string $namespace, string $key, callable $loader): mixed => $loader());
        $disk = self::createStub(UnreachableRootGuard::class);
        $disk->method('ask')->willReturnCallback(function (array $asked): array {
            $answers = [];
            foreach ($asked as $index => $question) {
                self::assertIsArray($question);
                $this->questions++;
                $known = $question[0] === DiskOps::IDENTITY ? $this->numbers : $this->landings;
                if (is_string($question[1]) && isset($known[$question[1]])) {
                    $answers[$index] = $known[$question[1]];
                }
            }

            return $answers;
        });

        return new AppFolderPlaces($config, $registry, $disk, $cache);
    }
}
