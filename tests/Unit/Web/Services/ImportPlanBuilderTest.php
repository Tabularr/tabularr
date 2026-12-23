<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Libraries\LibraryRepository;
use App\Tasks\Plans\ImportPlan;
use App\Web\Services\ImportPlanBuilder;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class ImportPlanBuilderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tmp;
    private string $libRoot;
    private string $drop;

    protected function setUp(): void
    {
        $this->tmp = str_replace('/', DIRECTORY_SEPARATOR, $this->createTemporaryDirectory('importbuilder'));
        $this->libRoot = $this->tmp . DIRECTORY_SEPARATOR . 'lib';
        $this->drop = $this->tmp . DIRECTORY_SEPARATOR . 'drop';
        mkdir($this->libRoot, 0777, true);
        mkdir($this->drop, 0777, true);
    }

    /** A drop from a share that gives no answer is refused at once, naming the path, and nothing is walked. */
    public function testADropFromASilentShareIsRefusedWithoutWaiting(): void
    {
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();
        $builder = new ImportPlanBuilder($this->guard(), self::createStub(\App\Config\Config::class), self::createStub(LoggerInterface::class), \Tests\Support\Files\ProbeGuardFactory::silentShare('//nas/downloads', $disk));

        $built = $builder->build(['//nas/downloads/Film (2001)'], $this->libRoot, ImportPlan::MODE_COPY);

        self::assertTrue($built->isFailure());
        self::assertStringContainsString('is not answering, so nothing was imported', $built->getMessage());
        self::assertSame(['//nas/downloads'], $disk->asked);
    }

    /** A copy of config.json or of a script into a library would hand it to anyone who opens the library. */
    public function testTheAppsOwnFilesAreNotASource(): void
    {
        foreach ([AppDataRoot::configJsonPath(), AppDataRoot::tasksDir(), AppDataRoot::resolve()] as $source) {
            $result = $this->builder()->build([$source], $this->libRoot, ImportPlan::MODE_COPY);

            self::assertTrue($result->isFailure(), $source);
        }
    }

    /** A key folder dropped on its own, or a file in one, is refused before anything is read. */
    public function testAKeyFolderIsNotASource(): void
    {
        $key = $this->makeFile('drop/.ssh/id_ed25519', 'key');
        $gpg = $this->makeFile('drop/.gnupg/secring.gpg', 'key');

        foreach ([dirname($key), $key, $gpg] as $source) {
            $result = $this->builder()->build([$source], $this->libRoot, ImportPlan::MODE_COPY);

            self::assertTrue($result->isFailure(), $source);
            self::assertStringContainsString('a folder that holds keys, passwords, or browser data', $result->getMessage());
        }
    }

    /** A dropped folder that holds a key folder, as a home folder does, is refused for the file inside it. */
    public function testAFolderHoldingAKeyFolderIsRefusedForTheKey(): void
    {
        $this->makeFile('drop/Downloads/Film.mkv', 'film');
        $this->makeFile('drop/.ssh/authorized_keys', 'key');

        $result = $this->builder()->build([$this->drop], $this->libRoot, ImportPlan::MODE_COPY);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('authorized_keys', $result->getMessage());
    }

    /** A folder beside the private ones, such as Downloads, still imports. */
    public function testAnOrdinaryFolderBesideThemImports(): void
    {
        $this->makeFile('drop/.ssh/authorized_keys', 'key');
        $film = $this->makeFile('drop/Downloads/Film.mkv', 'film');

        $summary = $this->build([dirname($film)], $this->libRoot, ImportPlan::MODE_COPY);

        self::assertSame(1, $summary['files']);
    }

    public function testASingleFileBecomesOneEntryUnderTheDestination(): void
    {
        $src = $this->makeFile('drop/a.mkv', 'aaa');

        $summary = $this->build([$src], $this->libRoot, ImportPlan::MODE_COPY);

        self::assertSame(1, $summary['files']);
        self::assertSame(3, $summary['bytes']);
        self::assertSame(ImportPlan::MODE_COPY, $summary['plan']['mode']);
        self::assertSame(
            [['path' => $src, 'new_path' => $this->libRoot . DIRECTORY_SEPARATOR . 'a.mkv']],
            $summary['plan']['entries'],
        );
    }

    /**
     * THE POINT OF THE WHOLE EXPANSION. A dropped folder keeps its shape: its own name
     * becomes a directory under the destination and everything below keeps its relative
     * position. Flattening would put every episode of every season in one folder, and only
     * for the folders in the selection. The files dropped alongside them would look correct.
     */
    public function testADroppedFolderKeepsItsSubtree(): void
    {
        $this->makeFile('drop/Show/Season 01/e01.mkv');
        $this->makeFile('drop/Show/Season 01/e01.srt');
        $this->makeFile('drop/Show/Season 02/e01.mkv');
        $this->makeFile('drop/Show/poster.jpg');

        $summary = $this->build([$this->drop . DIRECTORY_SEPARATOR . 'Show'], $this->libRoot, ImportPlan::MODE_COPY);

        self::assertSame(4, $summary['files']);
        $entries = $summary['plan']['entries'];
        self::assertIsArray($entries);
        $destinations = [];
        foreach ($entries as $entry) {
            self::assertIsArray($entry);
            $destinations[] = Cast::toString($entry['new_path']);
        }
        sort($destinations);
        $show = $this->libRoot . DIRECTORY_SEPARATOR . 'Show' . DIRECTORY_SEPARATOR;
        self::assertSame([
            $show . 'Season 01' . DIRECTORY_SEPARATOR . 'e01.mkv',
            $show . 'Season 01' . DIRECTORY_SEPARATOR . 'e01.srt',
            $show . 'Season 02' . DIRECTORY_SEPARATOR . 'e01.mkv',
            $show . 'poster.jpg',
        ], $destinations);
    }

    /**
     * ONE SEPARATOR CONVENTION PER STORED PATH, and a walked path is where it breaks.
     * `RecursiveDirectoryIterator`'s `UNIX_PATHS` flag rewrites only the part it walks and
     * leaves the caller's prefix alone, so a Windows source came back as
     * `C:\drop\Show/a.mkv`. One path, both separators. And went straight into the
     * persisted `jobs.plan_json`. Expectations here are BUILT from DIRECTORY_SEPARATOR
     * rather than written as literals: a hard-coded '/' would pass on the Linux deployment
     * and fail on the Windows development host, and a hard-coded '\' the reverse.
     */
    public function testWalkedPathsUseThePlatformSeparatorThroughout(): void
    {
        $this->makeFile('drop/Show/Season 01/e01.mkv');

        $summary = $this->build([$this->drop . DIRECTORY_SEPARATOR . 'Show'], $this->libRoot, ImportPlan::MODE_COPY);

        $entries = $summary['plan']['entries'];
        self::assertIsArray($entries);
        foreach ($entries as $entry) {
            self::assertIsArray($entry);
            foreach (['path', 'new_path'] as $key) {
                $value = Cast::toString($entry[$key]);
                self::assertStringNotContainsString(
                    DIRECTORY_SEPARATOR === '/' ? '\\' : '/',
                    $value,
                    $key . ' mixes separators: ' . $value,
                );
            }
        }
    }

    /** Sidecars and artwork come along. The include-ext filters are for search, not a plan. */
    public function testNonMediaFilesInADroppedFolderAreIncluded(): void
    {
        $this->makeFile('drop/Album/01.flac');
        $this->makeFile('drop/Album/cover.jpg');
        $this->makeFile('drop/Album/album.nfo');

        $summary = $this->build([$this->drop . DIRECTORY_SEPARATOR . 'Album'], $this->libRoot, ImportPlan::MODE_COPY);

        self::assertSame(3, $summary['files']);
    }

    public function testTheResultingPlanIsAcceptedByImportPlan(): void
    {
        $this->makeFile('drop/Show/a.mkv');

        $summary = $this->build([$this->drop . DIRECTORY_SEPARATOR . 'Show'], $this->libRoot, ImportPlan::MODE_MOVE);

        // The builder and the plan validate independently; a builder that emitted a shape
        // the plan rejects would fail at LAUNCH, after the confirm dialog said it was fine.
        $plan = ImportPlan::fromArray($summary['plan']);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        $value = $plan->getValue();
        self::assertInstanceOf(ImportPlan::class, $value);
        self::assertTrue($value->isMove());
    }

    public function testADestinationOutsideEveryLibraryIsRefused(): void
    {
        $src = $this->makeFile('drop/a.mkv');
        $outside = $this->tmp . DIRECTORY_SEPARATOR . 'outside';
        mkdir($outside, 0777, true);

        $result = $this->builder()->build([$src], $outside, ImportPlan::MODE_COPY);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('library folder', $result->getMessage());
    }

    /**
     * A SOURCE ALREADY IN THE LIBRARY IS NOT AN IMPORT. Importing one would mint a second
     * durable identity for a file that already has one. And on a move, the original row
     * would be left pointing at a path that had just been unlinked. Move and copy exist for
     * this and keep identity intact (docs/MEDIA_IDENTITY.md).
     */
    public function testASourceAlreadyInTheLibraryIsRefusedAndNamesTheRightTool(): void
    {
        $inside = $this->makeFile('lib/existing/a.mkv');

        $result = $this->builder()->build([$inside], $this->libRoot, ImportPlan::MODE_MOVE);

        self::assertTrue($result->isFailure());
        // Naming the item is what tells the reader WHICH of several dropped things stopped it.
        self::assertStringContainsString($inside, $result->getMessage());
        // And naming the library folder is usually the actual surprise: reported 2026-08-22 by
        // someone who believed they had already moved the file out of the library.
        // THE TRAILING PERIOD IS LOAD-BEARING IN THIS ASSERTION. Without it the needle is a
        // PREFIX of the containing folder too, so naming `…/lib/existing` instead of the
        // library root `…/lib` would still pass. Which is exactly the mistake worth catching,
        // since the whole point is to tell the reader which LIBRARY the file is in.
        self::assertStringContainsString(
            'inside your library folder ' . $this->libRoot . '.',
            $result->getMessage(),
        );

        // Both ways out, because one of them is a dead end depending on a fact the builder
        // cannot see. Move and Copy act on a row the library HAS; a file that arrived on disk
        // without a scan has none, and then only Scan & Update gets anywhere.
        self::assertStringContainsString(NameMark::fromStars('Use *Move* or *Copy* to put it somewhere else'), $result->getMessage());
        self::assertStringContainsString('Scan & Update', $result->getMessage());
    }

    public function testAFolderAlreadyInTheLibraryIsRefused(): void
    {
        $this->makeFile('lib/existing/a.mkv');

        $result = $this->builder()->build(
            [$this->libRoot . DIRECTORY_SEPARATOR . 'existing'],
            $this->libRoot,
            ImportPlan::MODE_COPY,
        );

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('is already inside your library folder', $result->getMessage());
    }

    public function testAMissingSourceIsRefused(): void
    {
        $result = $this->builder()->build(
            [$this->drop . DIRECTORY_SEPARATOR . 'never-existed.mkv'],
            $this->libRoot,
            ImportPlan::MODE_COPY,
        );

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('no longer on disk', $result->getMessage());
    }

    /**
     * A home folder the server's account cannot enter makes `realpath()` answer false, the same
     * answer as a missing file. Debian 13 creates home folders 0700, so this is the common case
     * there, and "no longer on disk" would describe a file the person is looking at.
     */
    public function testASourceBehindAFolderTheServerCannotEnterNamesBoth(): void
    {
        $home = $this->drop . DIRECTORY_SEPARATOR . 'home';
        mkdir($home);
        $source = $home . DIRECTORY_SEPARATOR . 'Videos' . DIRECTORY_SEPARATOR . 'a.mkv';

        $result = $this->builderWhereAccess(enter: static fn(string $folder): bool => $folder !== $home)
            ->build([$source], $this->libRoot, ImportPlan::MODE_COPY);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString($source, $result->getMessage());
        self::assertStringContainsString('no permission to enter ' . $home, $result->getMessage());
    }

    /**
     * The iterator throws on a directory it cannot open, so a folder inside the drop is named
     * before the walk reaches into it.
     */
    public function testAFolderInsideTheDropThatTheServerCannotEnterIsNamed(): void
    {
        $this->makeFile('drop/Show/Season 01/e01.mkv');
        $locked = $this->drop . DIRECTORY_SEPARATOR . 'Show' . DIRECTORY_SEPARATOR . 'Season 01';

        $result = $this->builderWhereAccess(enter: static fn(string $folder): bool => $folder !== $locked)
            ->build([$this->drop . DIRECTORY_SEPARATOR . 'Show'], $this->libRoot, ImportPlan::MODE_COPY);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('no permission to enter ' . $locked, $result->getMessage());
    }

    public function testAFileTheServerCannotReadIsNamedBeforeAnythingStarts(): void
    {
        $src = $this->makeFile('drop/secret.mkv');

        $result = $this->builderWhereAccess(read: static fn(string $file): bool => $file !== $src)
            ->build([$src], $this->libRoot, ImportPlan::MODE_COPY);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString($src, $result->getMessage());
        self::assertStringContainsString('no read permission', $result->getMessage());
    }

    /**
     * A move unlinks the original after a verified copy, so a source folder the server cannot
     * write in would finish every copy and fail every unlink. A copy needs no such permission,
     * which is why the preview, asked in copy mode, stays clean.
     */
    public function testAMoveNamesTheFolderItCouldNotRemoveTheFileFromAndACopyDoesNotCare(): void
    {
        $src = $this->makeFile('drop/a.mkv');
        $drop = $this->drop;
        $builder = $this->builderWhereAccess(write: static fn(string $folder): bool => $folder !== $drop);

        $move = $builder->build([$src], $this->libRoot, ImportPlan::MODE_MOVE);
        self::assertTrue($move->isFailure());
        self::assertStringContainsString('no write permission on ' . $this->drop, $move->getMessage());
        self::assertStringContainsString('Copy Here', $move->getMessage());

        self::assertTrue($builder->build([$src], $this->libRoot, ImportPlan::MODE_COPY)->isSuccess());
    }

    /**
     * Two dropped items resolving to the same destination. Caught here rather than at write
     * time, where the second would report a bland "already exists" for a file the user never
     * had in the destination. And, on a move, would leave one of their originals deleted
     * and the other not.
     */
    public function testTwoSourcesLandingOnTheSameDestinationAreRefused(): void
    {
        $a = $this->makeFile('drop/A/track.mp3');
        $b = $this->makeFile('drop/B/track.mp3');

        $result = $this->builder()->build([$a, $b], $this->libRoot, ImportPlan::MODE_MOVE);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('would both become', $result->getMessage());
    }

    public function testADestinationThatAlreadyHasTheFileIsRefused(): void
    {
        $src = $this->makeFile('drop/a.mkv');
        $this->makeFile('lib/a.mkv');

        $result = $this->builder()->build([$src], $this->libRoot, ImportPlan::MODE_COPY);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Already in the destination', $result->getMessage());
    }

    public function testAFolderCannotBeImportedIntoItself(): void
    {
        // The destination has to be inside a library for the check to be reached at all, so
        // the library root itself is the source.
        $this->makeFile('lib/a.mkv');

        $result = $this->builder()->build([$this->libRoot], $this->libRoot, ImportPlan::MODE_COPY);

        self::assertTrue($result->isFailure());
        // The library check fires first for this shape, and that is the more useful sentence.
        self::assertStringContainsString('is already inside your library folder', $result->getMessage());
    }

    public function testAnEmptyDropIsRefused(): void
    {
        $result = $this->builder()->build([], $this->libRoot, ImportPlan::MODE_COPY);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Nothing was dropped', $result->getMessage());
    }

    public function testAnEmptyFolderYieldsNothingToImport(): void
    {
        mkdir($this->drop . DIRECTORY_SEPARATOR . 'Empty', 0777, true);

        $result = $this->builder()->build(
            [$this->drop . DIRECTORY_SEPARATOR . 'Empty'],
            $this->libRoot,
            ImportPlan::MODE_COPY,
        );

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('no files to import', $result->getMessage());
    }

    public function testAnUnusableModeIsRefused(): void
    {
        $src = $this->makeFile('drop/a.mkv');

        $result = $this->builder()->build([$src], $this->libRoot, '');

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('move or copy', $result->getMessage());
    }

    public function testANonExistentDestinationIsRefused(): void
    {
        $src = $this->makeFile('drop/a.mkv');

        $result = $this->builder()->build(
            [$src],
            $this->libRoot . DIRECTORY_SEPARATOR . 'not-created-yet',
            ImportPlan::MODE_COPY,
        );

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('does not exist', $result->getMessage());
    }

    /**
     * THERE ARE TWO CAPS AND THEY MUST BE TOLD APART.
     *
     * The one inside the walk abandons the recursion; the one in the entry loop catches a
     * selection whose *total* is too large. Both refuse, so an assertion on the shared half
     * of the sentence ("smaller batches") passes with either one deleted. Which is exactly
     * what happened: a mutation removing the in-walk check sailed through. Each test now
     * pins the wording only its own cap produces.
     *
     * This is the in-walk one: ONE folder over the cap. Deleting the check makes the walk
     * complete and the entry loop refuse instead, with a different sentence.
     */
    public function testTheInWalkCapAbandonsAnOversizedFolder(): void
    {
        $folder = $this->drop . DIRECTORY_SEPARATOR . 'Huge';
        mkdir($folder, 0777, true);
        for ($i = 0; $i <= SettingsRegistry::IMPORT_MAX_FILES; $i++) {
            file_put_contents($folder . DIRECTORY_SEPARATOR . $i . '.mkv', '');
        }

        $result = $this->builder()->build([$folder], $this->libRoot, ImportPlan::MODE_COPY);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('That folder holds more than', $result->getMessage());
    }

    /**
     * The other cap: a selection of individually-small items that adds up past the limit. No
     * single folder trips the in-walk check, so only the entry loop can refuse this.
     */
    public function testTheTotalCapRefusesTooManySeparateItems(): void
    {
        $half = (int) (SettingsRegistry::IMPORT_MAX_FILES / 2) + 1;
        foreach (['A', 'B'] as $name) {
            $folder = $this->drop . DIRECTORY_SEPARATOR . $name;
            mkdir($folder, 0777, true);
            for ($i = 0; $i < $half; $i++) {
                file_put_contents($folder . DIRECTORY_SEPARATOR . $i . '.mkv', '');
            }
        }

        $result = $this->builder()->build(
            [$this->drop . DIRECTORY_SEPARATOR . 'A', $this->drop . DIRECTORY_SEPARATOR . 'B'],
            $this->libRoot,
            ImportPlan::MODE_COPY,
        );

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('That is more than', $result->getMessage());
    }

    // helpers

    /**
     * @param list<string> $sources
     * @return array{plan: array<string, mixed>, files: int, bytes: int}
     */
    private function build(array $sources, string $destination, string $mode): array
    {
        $result = $this->builder()->build($sources, $destination, $mode);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $value = $result->getValue();
        self::assertIsArray($value);

        /** @var array{plan: array<string, mixed>, files: int, bytes: int} $value */
        return $value;
    }

    private function builder(): ImportPlanBuilder
    {
        return new ImportPlanBuilder($this->guard(), self::createStub(\App\Config\Config::class), self::createStub(LoggerInterface::class), \Tests\Support\Files\ProbeGuardFactory::probesEverything());
    }

    /**
     * A builder whose account lacks a permission, which a test on Windows cannot arrange on disk.
     *
     * @param (callable(string): bool)|null $enter
     * @param (callable(string): bool)|null $read
     * @param (callable(string): bool)|null $write
     */
    private function builderWhereAccess(?callable $enter = null, ?callable $read = null, ?callable $write = null): ImportPlanBuilder
    {
        return new class (
            $this->guard(),
            self::createStub(\App\Config\Config::class),
            self::createStub(LoggerInterface::class),
            $enter ?? static fn(string $path): bool => true,
            $read ?? static fn(string $path): bool => true,
            $write ?? static fn(string $path): bool => true,
        ) extends ImportPlanBuilder {
            /** @var callable(string): bool */
            private $enter;
            /** @var callable(string): bool */
            private $read;
            /** @var callable(string): bool */
            private $write;

            /**
             * @param callable(string): bool $enter
             * @param callable(string): bool $read
             * @param callable(string): bool $write
             */
            public function __construct(LibraryPathGuard $guard, \App\Config\Config $config, LoggerInterface $logger, callable $enter, callable $read, callable $write)
            {
                parent::__construct($guard, $config, $logger, \Tests\Support\Files\ProbeGuardFactory::probesEverything());
                $this->enter = $enter;
                $this->read = $read;
                $this->write = $write;
            }

            protected function canEnter(string $folder): bool
            {
                return ($this->enter)($folder);
            }

            protected function canRead(string $file): bool
            {
                return ($this->read)($file);
            }

            protected function canWriteIn(string $folder): bool
            {
                return ($this->write)($folder);
            }
        };
    }

    private function guard(): LibraryPathGuard
    {
        $libraryRepository = self::createStub(LibraryRepository::class);
        $libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->libRoot]));

        return new LibraryPathGuard(
            $libraryRepository,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
        );
    }

    private function makeFile(string $relative, string $contents = 'content'): string
    {
        $path = $this->tmp . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $directory = dirname($path);
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
        file_put_contents($path, $contents);

        return $path;
    }
}
