<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Files\WritePolicy;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Cleanup\TrashFileMover;
use App\Library\Libraries\LibraryRepository;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\Tasks\Plans\UploadConflictPolicy;
use App\Tasks\Plans\UploadPlan;
use App\Tasks\Scripts\ScriptTaskMasterSwitch;
use App\Web\Services\UploadPlanBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TitleTagPolicyFixture;

final class UploadPlanBuilderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $libRoot;
    private string $folder;

    protected function setUp(): void
    {
        $this->libRoot = PathNormalizer::normalize($this->createTemporaryDirectory('uploadplan'));
        $this->folder = $this->libRoot . '/Show';
        mkdir($this->folder, 0777, true);
    }

    public function testAValidUploadBuildsAPlanTheTaskAccepts(): void
    {
        $result = $this->builder()->build($this->folder, [
            ['name' => 'a.srt', 'size' => 10, 'mtime' => 1700000000],
            ['name' => 'b.mkv', 'size' => 20],
        ], true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $summary = $result->getValue();
        self::assertSame(2, $summary['files']);
        self::assertSame(30, $summary['bytes']);
        self::assertTrue($summary['plan']['ask_connections_to_rescan']);

        $plan = UploadPlan::fromArray($summary['plan']);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
    }

    /** @return iterable<string, array{string}> */
    public static function programNames(): iterable
    {
        yield 'a batch file' => ['run.cmd'];
        yield 'a program in capitals' => ['SETUP.EXE'];
        yield 'a PowerShell script' => ['profile.ps1'];
        yield 'a shortcut' => ['Film.lnk'];
        yield 'a shell script' => ['fix.sh'];
        yield 'a desktop launcher' => ['player.desktop'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('programNames')]
    public function testAProgramIsRefusedWhileScriptTasksAreOff(string $name): void
    {
        $result = $this->builder()->build($this->folder, [
            ['name' => 'Film.mkv', 'size' => 10],
            ['name' => $name, 'size' => 10],
        ], false);

        self::assertTrue($result->isFailure());
        self::assertSame(sprintf(ScriptTaskMasterSwitch::OFF_PROGRAM_UPLOAD, $name), $result->getMessage());
    }

    public function testAProgramIsUploadedWhileScriptTasksAreOn(): void
    {
        $result = $this->builder(scriptTasksOn: true)->build($this->folder, [['name' => 'run.cmd', 'size' => 10]], false);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    public function testANameThatOnlyHoldsAProgramExtensionInsideItIsUploaded(): void
    {
        $result = $this->builder()->build($this->folder, [
            ['name' => 'The.exe.Files.2020.mkv', 'size' => 10],
            ['name' => 'The.exe.Files.2020.en.srt', 'size' => 10],
        ], false);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    public function testEveryUploadGetsItsOwnStagingId(): void
    {
        $files = [['name' => 'a.srt', 'size' => 1]];
        $first = $this->builder()->build($this->folder, $files, false)->getValue();
        $second = $this->builder()->build($this->folder, $files, false)->getValue();

        self::assertNotSame($first['plan']['staging_id'], $second['plan']['staging_id']);
    }

    /** Refused before a byte is sent, because a refusal after the upload throws the bytes away. */
    public function testANameAlreadyInTheFolderIsRefused(): void
    {
        file_put_contents($this->folder . '/a.srt', 'there');

        $result = $this->builder()->build($this->folder, [['name' => 'a.srt', 'size' => 1]], false);

        self::assertTrue($result->isFailure());
        self::assertSame(
            NameMark::fromStars('One of the files is already in this folder. Choose *Replace Existing Files* or *Keep Both Files* to upload it.'),
            $result->getMessage(),
        );
    }

    /** The dialog marks each taken name in its list, so the sentence counts them rather than naming them. */
    public function testSeveralNamesAlreadyInTheFolderAreCounted(): void
    {
        foreach (['a', 'b', 'c', 'd'] as $name) {
            file_put_contents($this->folder . '/' . $name . '.srt', 'there');
        }
        $files = array_map(static fn(string $n): array => ['name' => $n . '.srt', 'size' => 1], ['a', 'b', 'c', 'd']);

        $result = $this->builder()->build($this->folder, $files, false);

        self::assertTrue($result->isFailure());
        self::assertSame(
            NameMark::fromStars('4 of the files are already in this folder. Choose *Replace Existing Files* or *Keep Both Files* to upload them.'),
            $result->getMessage(),
        );
    }

    public function testReplaceKeepsTheTakenNameAndRecordsThePolicy(): void
    {
        file_put_contents($this->folder . '/a.srt', 'there');

        $result = $this->builder()->build($this->folder, [['name' => 'a.srt', 'size' => 1]], false, UploadConflictPolicy::Replace);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $plan = UploadPlan::fromArray($result->getValue()['plan'])->getValue();
        self::assertInstanceOf(UploadPlan::class, $plan);
        self::assertSame(UploadConflictPolicy::Replace, $plan->onConflict);
        self::assertSame([$this->folder . '/a.srt'], $plan->targetPaths());
    }

    /** The trash is asked before a byte is sent, so a refusal never throws an upload away. */
    public function testReplaceWithTrashIsRefusedWhenTheTrashWouldRefuseTheFile(): void
    {
        file_put_contents($this->folder . '/a.srt', 'there');

        $result = $this->builder(trashRefusal: 'Trash directory is not configured.')
            ->build($this->folder, [['name' => 'a.srt', 'size' => 1]], false, UploadConflictPolicy::Replace, true);

        self::assertTrue($result->isFailure());
        self::assertSame('Trash directory is not configured.', $result->getMessage());
    }

    public function testReplaceWithTrashRecordsTheChoiceInThePlan(): void
    {
        file_put_contents($this->folder . '/a.srt', 'there');

        $result = $this->builder()->build($this->folder, [['name' => 'a.srt', 'size' => 1]], false, UploadConflictPolicy::Replace, true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue()['plan']['trash_replaced']);
    }

    /** The trash box belongs to Replace, so it means nothing, and asks nothing, under Keep Both. */
    public function testTheTrashChoiceIsDroppedUnderKeepBoth(): void
    {
        file_put_contents($this->folder . '/a.srt', 'there');

        $result = $this->builder(trashRefusal: 'Trash directory is not configured.')
            ->build($this->folder, [['name' => 'a.srt', 'size' => 1]], false, UploadConflictPolicy::KeepBoth, true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFalse($result->getValue()['plan']['trash_replaced']);
    }

    public function testReplaceRefusesANameThatHoldsAFolder(): void
    {
        mkdir($this->folder . '/a.srt');

        $result = $this->builder()->build($this->folder, [['name' => 'a.srt', 'size' => 1]], false, UploadConflictPolicy::Replace);

        self::assertTrue($result->isFailure());
        self::assertSame('A folder named a.srt is already here, and a folder is never replaced.', $result->getMessage());
    }

    /**
     * Replace is refused, before a byte is sent, for a file whose title a safety policy
     * protects. Each policy type refuses it, because a replace overwrites the file, trashes
     * or deletes the old bytes and has no dry run.
     */
    #[DataProvider('policyTypes')]
    public function testReplaceIsRefusedForAFileASafetyPolicyProtects(string $policyType): void
    {
        file_put_contents($this->folder . '/a.mkv', 'there');
        $policies = new TitleTagPolicyFixture();
        $policies->protect($this->folder . '/a.mkv', $policyType);

        $result = $this->builder(policies: $policies)
            ->build($this->folder, [['name' => 'a.mkv', 'size' => 1], ['name' => 'b.mkv', 'size' => 1]], false, UploadConflictPolicy::Replace);

        self::assertTrue($result->isFailure());
        self::assertSame(
            'a.mkv belongs to a title the safety policy "Keep it" protects, so it cannot be replaced. '
            . NameMark::fromStars('Choose *Keep Both Files* to upload it under a new name.'),
            $result->getMessage(),
        );
    }

    /** @return array<string, array{0: string}> */
    public static function policyTypes(): array
    {
        return [
            'Block all file mutations'      => ['block_mutation'],
            'Block move to trash'           => ['protect_destructive'],
            'Require dry run for mutations' => ['require_dry_run'],
        ];
    }

    /**
     * Only a replaced file is checked. Keep both leaves the protected file untouched, and a
     * new name beside it changes nothing that exists.
     */
    public function testKeepBothAndANewNameBesideAProtectedFileAreAllowed(): void
    {
        file_put_contents($this->folder . '/a.mkv', 'there');
        $policies = new TitleTagPolicyFixture();
        $policies->protect($this->folder . '/a.mkv');

        $keepBoth = $this->builder(policies: $policies)
            ->build($this->folder, [['name' => 'a.mkv', 'size' => 1]], false, UploadConflictPolicy::KeepBoth);
        self::assertTrue($keepBoth->isSuccess(), $keepBoth->getMessage());

        $newName = $this->builder(policies: $policies)
            ->build($this->folder, [['name' => 'b.mkv', 'size' => 1]], false, UploadConflictPolicy::Replace);
        self::assertTrue($newName->isSuccess(), $newName->getMessage());
    }

    /**
     * A subtitle's number goes before its language and flag tags, as Upload Subtitles places
     * it, so the copy kept beside the first is still read as an English subtitle. A free name
     * is left alone.
     */
    public function testKeepBothNumbersOnlyTheTakenNames(): void
    {
        file_put_contents($this->folder . '/Show S01E01.en.forced.srt', 'there');

        $plan = $this->plan([
            ['name' => 'Show S01E01.en.forced.srt', 'size' => 1],
            ['name' => 'b.mkv', 'size' => 1],
        ], UploadConflictPolicy::KeepBoth);

        self::assertSame([true, false], array_map(static fn($entry): bool => $entry->keptBoth, $plan->entries()));
        self::assertSame([null, null], array_map(static fn($entry): ?string => $entry->requestedName, $plan->entries()), 'A numbered name was not shortened.');
        self::assertSame(
            [$this->folder . '/Show S01E01.1.en.forced.srt', $this->folder . '/b.mkv'],
            $plan->targetPaths(),
        );
        $tags = (new SubtitleNameParser(new LanguageUtils()))->parse(basename($plan->targetPaths()[0]), 'Show S01E01');
        self::assertSame('en', $tags->languageCode);
        self::assertTrue($tags->forced);
    }

    /** A subtitle with no language or flag tag is numbered like any other file. */
    public function testKeepBothNumbersAnUntaggedSubtitleBeforeItsExtension(): void
    {
        file_put_contents($this->folder . '/Show S01E01.srt', 'there');

        $plan = $this->plan([['name' => 'Show S01E01.srt', 'size' => 1]], UploadConflictPolicy::KeepBoth);

        self::assertSame([$this->folder . '/Show S01E01 (1).srt'], $plan->targetPaths());
    }

    /** A numbered name already on disk, or chosen in the same upload, is skipped. */
    public function testKeepBothSkipsNumbersTakenOnDiskOrByTheUpload(): void
    {
        file_put_contents($this->folder . '/a.srt', 'there');
        file_put_contents($this->folder . '/a (1).srt', 'there');

        $plan = $this->plan([
            ['name' => 'a.srt', 'size' => 1],
            ['name' => 'a (2).srt', 'size' => 1],
        ], UploadConflictPolicy::KeepBoth);

        self::assertSame([$this->folder . '/a (3).srt', $this->folder . '/a (2).srt'], $plan->targetPaths());
    }

    public function testKeepBothNumbersANameWithNoExtension(): void
    {
        file_put_contents($this->folder . '/README', 'there');

        $plan = $this->plan([['name' => 'README', 'size' => 1]], UploadConflictPolicy::KeepBoth);

        self::assertSame([$this->folder . '/README (1)'], $plan->targetPaths());
    }

    /** The dialog marks what the launch would settle, under the name Keep Both would give. */
    public function testConflictsListsTheTakenNamesAsTheLaunchWouldSettleThem(): void
    {
        file_put_contents($this->folder . '/a.srt', 'there');
        mkdir($this->folder . '/Extras');

        $result = $this->builder()->conflicts($this->folder, ['new.mkv', 'a.srt', 'Extras', '../bad']);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([
            ['index' => 1, 'name' => 'a.srt', 'kept_as' => 'a (1).srt', 'is_folder' => false],
            ['index' => 2, 'name' => 'Extras', 'kept_as' => 'Extras (1)', 'is_folder' => true],
        ], $result->getValue());
    }

    /** A folder on a share that gives no answer is refused at once, asked from a child. */
    public function testAFolderOnASilentShareIsRefusedWithoutWaiting(): void
    {
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();

        $result = $this->builder(rootGuard: \Tests\Support\Files\ProbeGuardFactory::silentShare('//nas/media', $disk))->conflicts('//nas/media/Film', ['a.srt']);

        self::assertTrue($result->isFailure());
        self::assertSame('The drive that holds this folder is not answering.', $result->getMessage());
        self::assertSame(['//nas/media'], $disk->asked);
    }

    public function testConflictsRefusesAFolderOutsideEveryLibrary(): void
    {
        $outside = PathNormalizer::normalize($this->createTemporaryDirectory('uploadplan-outside'));

        $result = $this->builder()->conflicts($outside, ['a.srt']);

        self::assertTrue($result->isFailure());
        self::assertSame('Files can only be uploaded into a library folder.', $result->getMessage());
    }

    public function testTwoFilesWithOneNameAreRefused(): void
    {
        $result = $this->builder()->build($this->folder, [
            ['name' => 'a.srt', 'size' => 1],
            ['name' => 'a.srt', 'size' => 2],
        ], false);

        self::assertTrue($result->isFailure());
    }

    public function testAnUploadLargerThanTheFreeSpaceIsRefused(): void
    {
        $result = $this->builder(freeSpace: 100.0)->build($this->folder, [['name' => 'a.mkv', 'size' => 101]], false);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('free', $result->getMessage());
    }

    public function testAnUnknownFreeSpaceDoesNotRefuse(): void
    {
        $result = $this->builder(freeSpace: false)->build($this->folder, [['name' => 'a.mkv', 'size' => 101]], false);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    public function testZeroBytesAndExactFreeSpaceAreAccepted(): void
    {
        foreach ([0, 100] as $size) {
            $result = $this->builder(freeSpace: 100.0)->build($this->folder, [['name' => 'a.srt', 'size' => $size]], true);
            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertSame($size, $result->getValue()['bytes']);
            self::assertTrue($result->getValue()['plan']['ask_connections_to_rescan']);
            self::assertFalse($result->getValue()['plan']['trash_replaced']);
        }
    }

    public function testNegativeSizeIsRefused(): void
    {
        $result = $this->builder()->build($this->folder, [['name' => 'a.srt', 'size' => -1]], false);
        self::assertTrue($result->isInvalidArgumentFailure());
    }

    public function testConflictPreviewSkipsInvalidNamesAndReservesChosenNumberedNames(): void
    {
        file_put_contents($this->folder . '/a.srt', 'existing');
        $result = $this->builder()->conflicts($this->folder, ['../invalid', 'a.srt', 'a (1).srt']);
        self::assertTrue($result->isSuccess());
        self::assertSame([['index' => 1, 'name' => 'a.srt', 'kept_as' => 'a (2).srt', 'is_folder' => false]], $result->getValue());
    }

    public function testTheMaximumUploadCountIsAcceptedAndPreviewUsesTheSameCap(): void
    {
        $files = array_map(static fn(int $id): array => ['name' => $id . '.srt', 'size' => 0], range(1, \App\Config\SettingsRegistry::UPLOAD_MAX_FILES));
        $result = $this->builder()->build($this->folder, $files, false);
        self::assertTrue($result->isSuccess());
        self::assertSame(\App\Config\SettingsRegistry::UPLOAD_MAX_FILES, $result->getValue()['files']);
        file_put_contents($this->folder . '/outside-cap.srt', 'existing');
        $names = [...array_column($files, 'name'), 'outside-cap.srt'];
        $conflicts = $this->builder()->conflicts($this->folder, $names);
        self::assertTrue($conflicts->isSuccess());
        self::assertSame([], $conflicts->getValue());
    }

    public function testAFolderOutsideEveryLibraryIsRefused(): void
    {
        $outside = PathNormalizer::normalize($this->createTemporaryDirectory('uploadplan-outside'));

        $result = $this->builder()->build($outside, [['name' => 'a.srt', 'size' => 1]], false);

        self::assertTrue($result->isFailure());
        self::assertSame('Files can only be uploaded into a library folder.', $result->getMessage());
    }

    /** A folder outside every library is refused by its spelling, and one inside passes. */
    public function testTheOutsideLibrariesRefusalReadsTheSpellingAlone(): void
    {
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();
        $builder = $this->builder(rootGuard: \Tests\Support\Files\ProbeGuardFactory::silentShare('//attacker/share', $disk));

        self::assertSame(
            ['Files can only be uploaded into a library folder.', ''],
            [$builder->outsideLibrariesRefusal('//attacker/share/x'), $builder->outsideLibrariesRefusal($this->folder)],
        );
        self::assertSame([], $disk->asked);
    }

    public function testALinkInALibraryToASignInFolderIsRefusedWithItsSentenceBeforeAnyStaging(): void
    {
        // The folder the link leads to is in the library too, so only its identity refuses it.
        $keys = $this->libRoot . '/Other/.ssh';
        mkdir($keys, 0777, true);
        $link = $this->folder . '/keys';
        if (!$this->linkFolder($keys, $link)) {
            self::markTestSkipped('This account may not create a link or a junction.');
        }

        $result = $this->builder()->build($link, [['name' => 'authorized_keys', 'size' => 10]], false);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString(\App\Core\Files\SignInFolders::REASON, $result->getMessage());
        self::assertSame([], array_values(array_diff(scandir($keys) ?: [], ['.', '..'])));
    }

    /** @return iterable<string, array{string, string}> */
    public static function signInFileNames(): iterable
    {
        yield 'a shell profile' => ['', '.zshrc'];
        yield 'a shell profile in another case' => ['', '.Bash_Profile'];
        yield 'the launch agents folder as a file' => ['Library', 'LaunchAgents'];
    }

    /**
     * A file whose own name makes it a sign-in file is refused before its bytes are sent, because
     * the move into place refuses it by that name, and the person would read the refusal only
     * after the whole upload. The folder is a library folder that holds nothing the system runs.
     */
    #[DataProvider('signInFileNames')]
    public function testAFileNamedAsASignInFileIsRefusedBeforeAnyStaging(string $subfolder, string $name): void
    {
        $destination = $subfolder === '' ? $this->folder : $this->folder . '/' . $subfolder;
        if (!is_dir($destination)) {
            mkdir($destination, 0777, true);
        }

        $result = $this->builder()->build($destination, [['name' => 'notes.txt', 'size' => 3], ['name' => $name, 'size' => 10]], false);

        self::assertTrue($result->isFailure(), 'The plan accepted ' . $name . '.');
        self::assertStringContainsString(\App\Core\Files\SignInFolders::REASON, $result->getMessage());
        self::assertStringContainsString($name, $result->getMessage());
    }

    /** A symlink, or a junction on a Windows account that may not create one. */
    private function linkFolder(string $target, string $link): bool
    {
        if (@symlink($target, $link)) {
            return true;
        }
        if (DIRECTORY_SEPARATOR !== '\\') {
            return false;
        }
        exec('cmd /c mklink /J ' . escapeshellarg(str_replace('/', '\\', $link)) . ' ' . escapeshellarg(str_replace('/', '\\', $target)) . ' 2>NUL', $output, $code);

        return $code === 0;
    }

    public function testAFolderThatDoesNotExistIsRefused(): void
    {
        $result = $this->builder()->build($this->folder . '/missing', [['name' => 'a.srt', 'size' => 1]], false);

        self::assertTrue($result->isFailure());
        self::assertSame('That folder does not exist.', $result->getMessage());
    }

    public function testAReadOnlyLibraryIsRefused(): void
    {
        $result = $this->builder(writePolicy: FixedWritePolicy::readOnlyUnder([$this->libRoot]))
            ->build($this->folder, [['name' => 'a.srt', 'size' => 1]], false);

        self::assertTrue($result->isFailure());
    }

    public function testNoFilesIsRefused(): void
    {
        self::assertSame('No files were chosen.', $this->builder()->build($this->folder, [], false)->getMessage());
    }

    public function testANameThatIsAPathIsRefused(): void
    {
        $result = $this->builder()->build($this->folder, [['name' => '../escape.srt', 'size' => 1]], false);

        self::assertTrue($result->isFailure());
        self::assertFileDoesNotExist($this->libRoot . '/escape.srt');
    }

    public function testTheUploadPlanAndConflictPreviewUseFittedNames(): void
    {
        $name = str_repeat('Title', 60) . '.mkv';
        $builder = $this->builder();
        $result = $builder->build($this->folder, [['name' => $name, 'size' => 1]], false);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $raw = $result->getValue()['plan'];
        $plan = UploadPlan::fromArray($raw);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        $dto = $plan->getValue();
        self::assertInstanceOf(UploadPlan::class, $dto);
        $entry = $dto->entries()[0];
        $fitted = $entry->path;
        self::assertLessThanOrEqual(245, strlen(basename($fitted)));
        self::assertSame($name, $entry->requestedName);
        file_put_contents($fitted, 'existing');
        $conflicts = $builder->conflicts($this->folder, [$name]);
        self::assertTrue($conflicts->isSuccess());
        self::assertSame(basename($fitted), $conflicts->getValue()[0]['name']);
        $kept = $builder->build($this->folder, [['name' => $name, 'size' => 1]], false, UploadConflictPolicy::KeepBoth);
        self::assertTrue($kept->isSuccess(), $kept->getMessage());
        $keptPlan = UploadPlan::fromArray($kept->getValue()['plan']);
        self::assertTrue($keptPlan->isSuccess(), $keptPlan->getMessage());
        $keptDto = $keptPlan->getValue();
        self::assertInstanceOf(UploadPlan::class, $keptDto);
        $keptPath = $keptDto->entries()[0]->path;
        self::assertNotSame($fitted, $keptPath);
        self::assertStringEndsWith(' (1).mkv', $keptPath);
        self::assertLessThanOrEqual(245, strlen(basename($keptPath)));
        self::assertSame('existing', file_get_contents($fitted));
    }

    public function testTwoNamesThatFitToOneNameAreRefusedBeforeUpload(): void
    {
        $stem = str_repeat('Title', 60);
        $result = $this->builder()->build($this->folder, [
            ['name' => $stem . 'One.mkv', 'size' => 1],
            ['name' => $stem . 'Two.mkv', 'size' => 1],
        ], false);
        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Two of the chosen files', $result->getMessage());
        self::assertSame([], glob($this->folder . '/*'));
    }

    /** @param list<array<string, mixed>> $files */
    private function plan(array $files, UploadConflictPolicy $onConflict): UploadPlan
    {
        $result = $this->builder()->build($this->folder, $files, false, $onConflict);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $plan = UploadPlan::fromArray($result->getValue()['plan'])->getValue();
        self::assertInstanceOf(UploadPlan::class, $plan);

        return $plan;
    }

    private function builder(
        float|false  $freeSpace = PHP_FLOAT_MAX,
        ?WritePolicy $writePolicy = null,
        string       $trashRefusal = '',
        ?TitleTagPolicyFixture $policies = null,
        ?\App\Core\Files\LongNamePolicy $policy = null,
        ?\App\Core\Files\UnreachableRootGuard $rootGuard = null,
        bool         $scriptTasksOn = false,
    ): UploadPlanBuilder {
        $trash = self::createStub(TrashFileMover::class);
        $trash->method('refusalFor')->willReturn($trashRefusal);

        $libraryRepository = self::createStub(LibraryRepository::class);
        $libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->libRoot]));
        $guard = new LibraryPathGuard(
            $libraryRepository,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
        );

        return new UploadPlanBuilder(
            $guard,
            $writePolicy ?? FixedWritePolicy::readAndWrite(),
            new ByteFormatter(),
            $trash,
            ($policies ?? new TitleTagPolicyFixture())->service,
            self::createStub(LoggerInterface::class),
            freeSpaceProbe: static fn(string $directory): float|false => $freeSpace,
            namePlanner: new \App\Tasks\Plans\FileOperationNamePlanner($policy ?? \Tests\Support\Config\FixedLongNameConfig::policy(), self::createStub(\App\Core\Utils\ResultHandler::class)),
            resultHandler: self::createStub(\App\Core\Utils\ResultHandler::class),
            rootGuard: $rootGuard ?? \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            scriptTasks: self::scriptTasks($scriptTasksOn),
            subtitleNames: new SubtitleNameParser(new LanguageUtils()),
            config: self::createStub(\App\Config\Config::class),
        );
    }

    private static function scriptTasks(bool $on): ScriptTaskMasterSwitch
    {
        $switch = self::createStub(ScriptTaskMasterSwitch::class);
        $switch->method('isOn')->willReturn($on);

        return $switch;
    }
    #[\PHPUnit\Framework\Attributes\DataProvider('pairedUploadOrders')]
    public function testKeepBothNumbersTheFittedVideoAndItsSelectedSidecarTogether(bool $sidecarFirst, bool $sidecarTaken): void
    {
        $stem = str_repeat('é', 130);
        $files = [
            ['name' => $stem . '.mkv', 'size' => 1],
            ['name' => $stem . '.en.forced.sdh.srt', 'size' => 1],
        ];
        if ($sidecarFirst) {
            $files = array_reverse($files);
        }
        $first = $this->plan($files, UploadConflictPolicy::Stop);
        foreach ($first->entries() as $entry) {
            if (str_ends_with($entry->name, '.mkv') !== $sidecarTaken) {
                file_put_contents($entry->path, 'existing');
            }
        }
        $preview = $this->builder()->conflicts($this->folder, array_column($files, 'name'));
        self::assertTrue($preview->isSuccess());
        $plan = $this->plan($files, UploadConflictPolicy::KeepBoth);
        $video = '';
        $sidecar = '';
        foreach ($plan->entries() as $entry) {
            self::assertTrue($entry->keptBoth);
            self::assertLessThanOrEqual(255, strlen($entry->name));
            if (str_ends_with($entry->name, '.mkv')) {
                $video = $entry->name;
            } else {
                $sidecar = $entry->name;
            }
        }
        self::assertNotSame('', $video);
        self::assertNotSame('', $sidecar);
        self::assertStringContainsString(' (1)', $video);
        self::assertSame(substr($video, 0, -4) . '.en.forced.sdh.srt', $sidecar);
        self::assertSame($sidecarTaken ? $sidecar : $video, $preview->getValue()[0]['kept_as']);
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function pairedUploadOrders(): iterable
    {
        yield 'video first and video taken' => [false, false];
        yield 'subtitle first and video taken' => [true, false];
        yield 'video first and subtitle taken' => [false, true];
        yield 'subtitle first and subtitle taken' => [true, true];
    }

}
