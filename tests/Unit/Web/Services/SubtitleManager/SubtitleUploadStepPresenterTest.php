<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\Config\AppDataRoot;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\UploadStaging;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Files\LiveFileFinder;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Libraries\LibraryRepository;
use App\MediaProcessing\Subtitles\Received\ReceivedSubtitleStaging;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\SubtitleApply\UploadSubtitlesPreflight;
use App\Web\Services\SubtitleManager\SubtitleUploadStepPresenter;
use App\Web\ValueCatalogs\LanguageCatalog;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Subtitles\BuildsSubtitleTree;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TitleTagPolicyFixture;
use Tests\Support\Web\CheckedViewRenderer;

final class SubtitleUploadStepPresenterTest extends TestCase
{
    use BuildsSubtitleTree;
    use CreatesTemporaryDirectories;

    private const string SESSION = 'subtitle-upload-step';

    private ReceivedSubtitleStaging $staging;
    private SpyLogger $logger;

    protected function setUp(): void
    {
        $root = $this->createTemporaryDirectory('subtitle-upload-step');
        $this->seedSubtitleSeason($root);
        putenv(AppDataRoot::ENV_VAR . '=' . $root . '/data');
        AppDataRoot::resetForTests();
        $this->logger = new SpyLogger();
        $this->staging = new ReceivedSubtitleStaging(new UploadStaging($this->logger, \Tests\Support\FileTransferFactory::sameDevice()), $this->logger);
    }

    protected function tearDown(): void
    {
        $this->closeLibraryDatabases();
        AppDataRoot::resetForTests();
        putenv(AppDataRoot::ENV_VAR);
    }

    public function testThePlanAndTableUseTheSameReceivedNameAndChoices(): void
    {
        $raw = $this->received('Incoming.1x01.ass');
        $key = 'received:' . $raw['id'];
        $view = $this->presenter()->present(['received' => [[...$raw, 'values' => [
            'language' => 'en', 'type' => 'sdh', 'on_conflict' => 'keep_both',
        ]]], 'selected' => [$key]], self::SESSION);

        self::assertTrue($view->isSuccess(), $view->getMessage());
        $step = $view->getValue()['step'];
        self::assertSame(1, $step['applyCount']);
        self::assertSame('Upload 1 file', $step['applyLabel']);
        self::assertSame(NameMark::fromStars('Runs *Upload Subtitles* on 1 file.'), $step['footerNote']);
        self::assertSame('S01E01', $step['panel']['rows'][0]['videoName']);
        self::assertSame('Incoming.1x01.ass', $step['panel']['rows'][0]['name']);
        self::assertSame('Harbor Lights - S01E01 - Pilot Light.en.sdh.srt', $step['panel']['rows'][0]['targetName']);
        self::assertSame($step['panel']['rows'][0]['targetName'], $step['uploadPlan']['entries'][0]['target_name']);
        self::assertTrue($step['uploadPlan']['entries'][0]['convert_to_srt']);
        self::assertSame('keep_both', $step['uploadPlan']['entries'][0]['on_conflict']);
    }

    /** The row says the language it is saved with, a person's choice included, which the file's preview starts its audio on. */
    public function testTheRowSaysTheLanguageThePreviewStartsItsAudioOn(): void
    {
        $raw = $this->received('Incoming.1x01.en.srt');
        $view = $this->presenter()->present(['received' => [[...$raw, 'values' => ['language' => 'fr', 'type' => 'full', 'on_conflict' => 'skip']]]], self::SESSION);
        self::assertTrue($view->isSuccess(), $view->getMessage());

        $html = (new CheckedViewRenderer(dirname(__DIR__, 5) . '/src/Web/Views'))->render('partials/_subtitle-step-upload.php', ['panel' => $view->getValue()['step']['panel'], 'hasRefused' => false]);

        self::assertStringContainsString('data-step-row="received:' . $raw['id'] . '" data-language="fr"', $html);
    }

    public function testUnknownLanguageStaysEditableButCannotLaunchUntilChosen(): void
    {
        $raw = $this->received('Incoming.1x01.srt');
        $key = 'received:' . $raw['id'];
        $view = $this->presenter()->present(['received' => [[...$raw, 'values' => [
            'language' => '', 'type' => 'full', 'on_conflict' => 'skip',
        ]]]], self::SESSION);

        self::assertTrue($view->isSuccess(), $view->getMessage());
        $step = $view->getValue()['step'];
        self::assertSame(0, $step['applyCount']);
        self::assertSame($key, $step['panel']['rows'][0]['key']);
        self::assertSame('', $step['panel']['rows'][0]['language']);
        self::assertSame([], $step['uploadPlan']['entries']);
    }

    public function testARefusedFileAppearsOnlyUnderCantBeProcessed(): void
    {
        $raw = $this->received('Incoming.1x01.en.srt');
        $raw['sha256'] = str_repeat('a', 64);
        $view = $this->presenter()->present(['received' => [[...$raw, 'values' => [
            'language' => 'en', 'type' => 'full', 'on_conflict' => 'replace',
        ]]]], self::SESSION);

        self::assertTrue($view->isSuccess(), $view->getMessage());
        $step = $view->getValue()['step'];
        self::assertSame([], $step['groups']);
        self::assertSame([], $step['panel']['rows']);
        self::assertSame(0, $step['applyCount']);
        self::assertCount(1, $step['refused']);
        self::assertStringContainsString('can\'t be processed', $step['status']);
    }

    public function testATakenNameWithNoChoiceHoldsTheApplyAndSaysWhichFile(): void
    {
        $taken = $this->received('Incoming.1x01.en.srt');
        $free = $this->received('Incoming.1x01.ass');
        $view = $this->presenter()->present(['received' => [
            [...$taken, 'values' => ['language' => 'en', 'type' => 'full']],
            [...$free, 'values' => ['language' => 'en', 'type' => 'sdh']],
        ]], self::SESSION);

        self::assertTrue($view->isSuccess(), $view->getMessage());
        $step = $view->getValue()['step'];
        self::assertSame(0, $step['applyCount']);
        self::assertSame([], $step['uploadPlan']['entries']);
        self::assertSame(NameMark::fromStars('Choose *Replace*, *Keep Both*, or *Skip* for Incoming.1x01.en.srt.'), $step['footerNote']);
        self::assertSame([['text' => 'Decide', 'kind' => 'warn']], $step['groups'][0]['rows'][0]['chips']);
        self::assertSame('', $step['panel']['rows'][0]['conflict']);
        self::assertTrue($step['panel']['hasTaken']);
        self::assertSame('', $step['panel']['controls']['conflict']);
    }

    public function testASkippedFileIsLeftOutOfTheLaunchAndAFreeNameNeverDiscards(): void
    {
        $taken = $this->received('Incoming.1x01.en.srt');
        $free = $this->received('Incoming.1x01.ass');
        $view = $this->presenter()->present(['received' => [
            [...$taken, 'values' => ['language' => 'en', 'type' => 'full', 'on_conflict' => 'skip']],
            [...$free, 'values' => ['language' => 'en', 'type' => 'sdh', 'on_conflict' => 'skip']],
        ]], self::SESSION);

        self::assertTrue($view->isSuccess(), $view->getMessage());
        $step = $view->getValue()['step'];
        self::assertSame(1, $step['applyCount']);
        self::assertSame(NameMark::fromStars('Runs *Upload Subtitles* on 1 file. The skipped file stays received.'), $step['footerNote']);
        self::assertCount(1, $step['uploadPlan']['entries']);
        self::assertSame($free['id'], $step['uploadPlan']['entries'][0]['received_id']);
        self::assertSame('keep_both', $step['uploadPlan']['entries'][0]['on_conflict']);
        self::assertSame([['text' => 'Skipped', 'kind' => 'muted']], $step['groups'][0]['rows'][0]['chips']);
    }

    public function testKeepBothShowsTheCountedNameTheTaskWrites(): void
    {
        $taken = $this->received('Incoming.1x01.en.srt');
        $view = $this->presenter()->present(['received' => [
            [...$taken, 'values' => ['language' => 'en', 'type' => 'full', 'on_conflict' => 'keep_both']],
        ]], self::SESSION);

        self::assertTrue($view->isSuccess(), $view->getMessage());
        $row = $view->getValue()['step']['panel']['rows'][0];
        self::assertSame('Harbor Lights - S01E01 - Pilot Light.1.en.srt', $row['keepBoth']);
        self::assertSame(['stem' => '…S01E01 - Pilot Light', 'suffix' => '.1.en.srt'], $row['shownName']);
        self::assertSame('Harbor Lights - S01E01 - Pilot Light.en.srt', $view->getValue()['step']['uploadPlan']['entries'][0]['target_name']);
    }

    public function testAFileThatNeedsAVideoIsCountedOnce(): void
    {
        $matched = $this->received('Incoming.1x01.ass');
        $loose = $this->received('subs_final.srt');
        $view = $this->presenter()->present(['received' => [
            [...$matched, 'values' => ['language' => 'en', 'type' => 'full']],
            [...$loose, 'video_id' => 0, 'values' => ['language' => 'en', 'type' => 'full']],
        ]], self::SESSION);

        self::assertTrue($view->isSuccess(), $view->getMessage());
        $step = $view->getValue()['step'];
        self::assertSame('1 file for 1 video, 1 needs a video', $step['status']);
        self::assertCount(1, $step['refused']);
    }

    /** The dialog keeps the match it made, whose video a run or a media manager can replace before the review. */
    public function testAFileMatchedToAReplacedVideoGoesToTheOneInItsPlace(): void
    {
        $raw = $this->received('Incoming.1x02.ass');
        $old = $this->episodes[2];
        $live = $this->replaceSecondEpisode();
        $view = $this->presenter()->present(['received' => [[
            ...$raw, 'video_id' => $old, 'video_path' => '/where/it/was.avi', 'values' => ['language' => 'it', 'type' => 'full'],
        ]]], self::SESSION);

        self::assertTrue($view->isSuccess(), $view->getMessage());
        $step = $view->getValue()['step'];
        self::assertSame([], $step['refused']);
        $path = $this->inventoryService()->forVideos([$live])->getValue()->videos[0]->path;
        self::assertSame([[$live, $path]], array_map(static fn(array $entry): array => [$entry['video_id'], $entry['video_path']], $step['uploadPlan']['entries']));
    }

    /** @return array{id: string, session_key: string, name: string, size: int, sha256: string, video_id: int, video_path: string, match_reason: string} */
    private function received(string $name): array
    {
        $contents = "1\n00:00:01,000 --> 00:00:02,000\nHello.\n";
        $created = $this->staging->create(self::SESSION, $name, strlen($contents), null);
        self::assertTrue($created->isSuccess(), $created->getMessage());
        $file = $created->getValue();
        $input = fopen('php://memory', 'r+b');
        self::assertIsResource($input);
        fwrite($input, $contents);
        rewind($input);
        self::assertTrue($this->staging->append(self::SESSION, $file->id, 0, $input, hash('crc32b', $contents), strlen($contents))->isSuccess());
        fclose($input);
        $inventory = $this->inventoryService()->forVideos([$this->episodes[1]]);
        self::assertTrue($inventory->isSuccess(), $inventory->getMessage());

        return [
            'id' => $file->id, 'session_key' => $file->sessionKey, 'name' => $name,
            'size' => $file->size, 'sha256' => hash('sha256', $contents),
            'video_id' => $this->episodes[1], 'video_path' => $inventory->getValue()->videos[0]->path,
            'match_reason' => '1x01 in the name',
        ];
    }

    private function presenter(): SubtitleUploadStepPresenter
    {
        $media = self::createStub(MediaFileRepository::class);
        $path = $this->inventoryService()->forVideos([$this->episodes[1]])->getValue()->videos[0]->path;
        $media->method('findMediaFileById')->willReturnCallback(fn(int $id): Result => Result::successWithArray([
            'file_path' => array_column($this->inventoryService()->forVideos([$id])->getValue()->videos, 'path')[0] ?? $path, 'deleted_at' => null,
        ]));
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listPathStrings')->willReturn(Result::successWithArray([$this->treeRoot]));
        $registry = new TaskRegistry();
        $preflight = new UploadSubtitlesPreflight(
            $this->staging,
            $media,
            new LibraryPathGuard($libraries, $this->logger, new ResultHandler($this->logger)),
            FixedWritePolicy::readAndWrite(),
            $registry,
            self::createStub(TaskHandler::class),
            new ResultHandler($this->logger),
            $this->logger,
            namePolicy: \Tests\Support\Config\FixedLongNameConfig::policy(),
            titleTagPolicies: TitleTagPolicyFixture::unprotected(),
            liveFiles: new LiveFileFinder(new MediaFileRepository($this->openLibraryDatabase(), $this->logger, $runners = new SqliteRunnerFactory()), new MediaFileEventRepository($this->openLibraryDatabase(), $runners, $this->logger), $this->logger),
        );

        return new SubtitleUploadStepPresenter($this->inventoryService(), $preflight, new LanguageCatalog(new LanguageUtils()), new ResultHandler($this->logger));
    }
}
