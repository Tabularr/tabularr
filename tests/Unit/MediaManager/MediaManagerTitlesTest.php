<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager;

use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTitleRef;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Services\LidarrFolderRescan;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Updates\ServarrCommandProcessor;
use App\Connections\Servarr\Updates\ServarrFileRenameProcessor;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\MediaManager\MediaManagerTitleRescans;
use App\MediaManager\MediaManagerTitles;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MediaManager\FakeManagerTitle;
use Tests\Support\MediaManager\MediaManagerPorts;

/** A title path reaches the rescan service of the media manager that covers it, or says why not. */
final class MediaManagerTitlesTest extends TestCase
{
    use \Tests\Support\Logging\AssertsNormalLogs;

    private const string TITLE = '/tv/Show (2020) {tvdb-1}';

    public function testAPathNoMediaManagerCoversIsANoOpThatNamesSonarrAndRadarr(): void
    {
        $processor = $this->createMock(ServarrProcessor::class);
        $processor->expects(self::never())->method('resolveTitle');

        $resolved = $this->titles($processor, null)->resolveTitle(self::TITLE);

        self::assertTrue($resolved->isNoOp());
        self::assertSame('No media manager connection covers "' . self::TITLE . '".', $resolved->getMessage());
    }

    /** A type with no registered rescan service is left alone in the words its label always used. */
    public function testATypeWithNoRescanServiceIsANoOpInItsLabel(): void
    {
        $processor = $this->createMock(ServarrProcessor::class);
        $processor->expects(self::never())->method('resolveTitle');

        $resolved = $this->titles($processor, 'faketype')->resolveTitle(self::TITLE);

        self::assertTrue($resolved->isNoOp());
        $this->assertNormalResult($resolved, 'Faketype does not support title rescans, so "' . self::TITLE . '" is left alone.');
    }

    public function testACoveredTitleIsResolvedAndRescannedByItsMediaManager(): void
    {
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, self::TITLE, 'http://radarr', 'key', 1, 'Movies');
        $processor = self::createStub(ServarrProcessor::class);
        $processor->method('resolveTitle')->willReturn(Result::successWithObject(new ServarrTitleRef($context, 8)));
        $commands = $this->createMock(ServarrCommandProcessor::class);
        $commands->expects(self::once())->method('rescanAndWait')->with($context, 8)->willReturn(Result::success('Done.'));
        $titles = $this->titles($processor, 'radarr', $commands);

        $resolved = $titles->resolveTitle(self::TITLE);
        self::assertTrue($resolved->isSuccess());
        self::assertSame('radarr', $resolved->getValue()->type());
        self::assertSame('Movies', $resolved->getValue()->connectionName());
        self::assertTrue($titles->rescanAndWait($resolved->getValue(), mayAddTitles: true)->isSuccess());
    }

    /**
     * Lidarr has no per-title item id, so its title folder is resolved and rescanned by path instead, and it may
     * add the artist of the folder's files only where a person asked for the rescan.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testALidarrTitleIsResolvedAndRescannedByItsFolder(bool $mayAddTitles): void
    {
        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, self::TITLE, 'http://lidarr', 'key', 1, 'Music');
        $contextProcessor = self::createStub(ServarrContextProcessor::class);
        $contextProcessor->method('create')->willReturn($context);
        $commandProcessor = $this->createMock(ServarrCommandProcessor::class);
        $commandProcessor->expects(self::once())->method('rescanFoldersAndWait')
            ->with($context, [PathNormalizer::normalize(self::TITLE)], $mayAddTitles)
            ->willReturn(Result::success('Done.'));

        $rescan = new LidarrFolderRescan($contextProcessor, $commandProcessor);
        $titles = new MediaManagerTitles(
            MediaManagerPorts::pathContexts('lidarr'),
            new MediaManagerTitleRescans(MediaManagerPorts::keyed($rescan)),
            new SpyLogger(),
        );

        $resolved = $titles->resolveTitle(self::TITLE);
        self::assertTrue($resolved->isSuccess());
        self::assertSame('lidarr', $resolved->getValue()->type());
        self::assertSame('Music', $resolved->getValue()->connectionName());
        self::assertTrue($titles->rescanAndWait($resolved->getValue(), $mayAddTitles)->isSuccess());
    }

    public function testATitleOfATypeWithNoRescanServiceIsNotRescanned(): void
    {
        $rescanned = $this->titles(self::createStub(ServarrProcessor::class), 'sonarr')->rescanAndWait(new FakeManagerTitle('/fake/Show'), mayAddTitles: true);

        self::assertTrue($rescanned->isFailure());
    }

    private function titles(ServarrProcessor $processor, ?string $type, ?ServarrCommandProcessor $commands = null): MediaManagerTitles
    {
        $service = MediaManagerPorts::servarrCommands(
            $processor,
            $commands ?? self::createStub(ServarrCommandProcessor::class),
            self::createStub(ServarrFileRenameProcessor::class),
        );

        return new MediaManagerTitles(MediaManagerPorts::pathContexts($type), new MediaManagerTitleRescans(MediaManagerPorts::keyed($service)), new SpyLogger());
    }
}
