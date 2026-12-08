<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Tdarr;

use App\Config\Config;
use App\Connections\Registry\Connection;
use App\Connections\Tdarr\TdarrProcessor;
use App\Connections\Tdarr\TdarrQueueProbe;
use App\Library\FileUse\EncoderQueueScope;
use App\Library\FileUse\FileUseCause;
use App\Library\FileUse\FileUseState;
use PHPUnit\Framework\TestCase;

/**
 * The adapter that turns TdarrProcessor's answers into a three-state verdict, as far as the
 * encoder queue scope reaches, under the name of the connection that answered. Its other job
 * is refusing to translate "Tdarr did not answer" into "the file is free".
 */
final class TdarrQueueProbeTest extends TestCase
{
    private function processor(?Connection $inProgress = null, ?Connection $queued = null, ?Connection $failed = null): TdarrProcessor
    {
        $processor = self::createStub(TdarrProcessor::class);
        $processor->method('connections')->willReturn([$this->connection('Basement Tdarr')]);
        $processor->method('inProgressHolder')->willReturn($inProgress);
        $processor->method('queuedHolder')->willReturn($queued);
        $processor->method('failedConnection')->willReturn($failed);
        return $processor;
    }

    private function config(EncoderQueueScope $scope): Config
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturn($scope->value);

        return $config;
    }

    public function testAFileInProgressReadsAsInUse(): void
    {
        $verdict = (new TdarrQueueProbe($this->processor(inProgress: $this->connection('Basement Tdarr'))))->probe('/library/Film.mkv');

        self::assertSame(FileUseState::InUse, $verdict->state);
        self::assertSame(FileUseCause::ProcessingQueue, $verdict->cause);
        self::assertSame('tdarr', $verdict->connectionType);
        self::assertSame('Basement Tdarr is processing it', $verdict->reason);
        self::assertSame('has staged to replace', $verdict->action);
        self::assertSame('Basement Tdarr', $verdict->source);
    }

    /** With two Tdarr connections, the verdict names the one that holds the file. */
    public function testTheVerdictNamesTheConnectionThatHoldsTheFile(): void
    {
        $verdict = (new TdarrQueueProbe($this->processor(queued: $this->connection('Attic Tdarr')), $this->config(EncoderQueueScope::Queued)))
            ->probe('/library/Film.mkv');

        self::assertSame(FileUseState::InUse, $verdict->state);
        self::assertSame('Attic Tdarr has it queued', $verdict->reason);
        self::assertSame('has queued', $verdict->action);
        self::assertSame('Attic Tdarr', $verdict->source);
    }

    public function testTheInProgressLevelNeverReadsTheQueue(): void
    {
        $processor = $this->createMock(TdarrProcessor::class);
        $processor->method('connections')->willReturn([$this->connection('Basement Tdarr')]);
        $processor->method('inProgressHolder')->willReturn(null);
        $processor->expects($this->never())->method('queuedHolder');
        $processor->expects($this->once())->method('failedConnection')->with(EncoderQueueScope::InProgress)->willReturn(null);

        $verdict = (new TdarrQueueProbe($processor, $this->config(EncoderQueueScope::InProgress)))->probe('/library/Film.mkv');

        self::assertSame(FileUseState::Free, $verdict->state);
    }

    public function testAFileNeitherInProgressNorQueuedWithAHealthyTdarrReadsAsFree(): void
    {
        $verdict = (new TdarrQueueProbe($this->processor()))->probe('/library/Film.mkv');

        self::assertSame(FileUseState::Free, $verdict->state);
    }

    public function testAnUnreachableTdarrReadsAsUnknownNotFree(): void
    {
        $verdict = (new TdarrQueueProbe($this->processor(failed: $this->connection('Basement Tdarr'))))->probe('/library/Film.mkv');

        self::assertSame(
            FileUseState::Unknown,
            $verdict->state,
            'a queue we could not read is not an empty queue',
        );
        self::assertSame('Basement Tdarr did not answer, so its queue could not be checked', $verdict->reason);
    }

    /**
     * A hit against the last known-good snapshot still counts. A file Tdarr was
     * working on when we last reached it is precisely the file to leave alone,
     * so the staleness of the snapshot must not downgrade a positive match.
     */
    public function testAMatchAgainstAStaleSnapshotStillReadsAsInUse(): void
    {
        $tdarr = $this->connection('Basement Tdarr');
        $verdict = (new TdarrQueueProbe($this->processor(inProgress: $tdarr, failed: $tdarr)))->probe('/library/Film.mkv');

        self::assertSame(FileUseState::InUse, $verdict->state);
    }

    public function testNoUsableTdarrConnectionSkipsTheNetworkCheck(): void
    {
        $processor = $this->createMock(TdarrProcessor::class);
        $processor->expects($this->never())->method('inProgressHolder');
        $processor->method('connections')->willReturn([]);

        $verdict = (new TdarrQueueProbe($processor, $this->config(EncoderQueueScope::Queued)))->probe('/library/Film.mkv');

        self::assertSame(FileUseState::Free, $verdict->state);
    }

    public function testAUsableTdarrConnectionRunsTheCheck(): void
    {
        $processor = $this->createMock(TdarrProcessor::class);
        $processor->expects($this->once())->method('inProgressHolder')
            ->with('/library/Film.mkv')->willReturn($this->connection('Basement Tdarr'));
        $processor->method('connections')->willReturn([$this->connection('Basement Tdarr')]);

        $verdict = (new TdarrQueueProbe($processor, $this->config(EncoderQueueScope::Queued)))->probe('/library/Film.mkv');

        self::assertSame(FileUseState::InUse, $verdict->state);
    }

    public function testTheOffLevelDisablesTheProbe(): void
    {
        $processor = $this->createMock(TdarrProcessor::class);
        $processor->expects($this->never())->method('inProgressHolder');
        $processor->expects($this->never())->method('connections');

        $verdict = (new TdarrQueueProbe($processor, $this->config(EncoderQueueScope::Off)))->probe('/library/Film.mkv');

        self::assertSame(FileUseState::Free, $verdict->state);
    }

    private function connection(string $name): Connection
    {
        return new Connection('tdarr', $name, 'tdarr', true, 'tdarr.local', 8265, false, '', '', '');
    }
}
