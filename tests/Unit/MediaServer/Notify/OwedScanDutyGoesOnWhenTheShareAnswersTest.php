<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Notify;

use App\Config\Config;
use App\Core\Files\DiskOps;
use App\Core\Files\MountTable;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\PathNormalizer;
use App\MediaManager\MediaManagerChangeSink;
use App\MediaServer\Notify\MediaServerNotifier;
use App\MediaServer\Notify\OwedRequest;
use App\MediaServer\Notify\OwedRequests;
use App\MediaServer\Notify\OwedScanDuty;
use App\MediaServer\Notify\RemovalLedger;
use App\MediaServer\Notify\RemovalLedgerContents;
use App\MediaServer\Notify\RemovalLedgers;
use App\MediaServer\Notify\RequestPacer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Files\InProcessDiskQuestions;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RecordingSleeper;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/MediaServer/Notify/OwedScanDuty.php
 *
 * What a stopped run owed waits while its share gives no answer, and goes out once the share answers
 * again, from the same background runner, which holds one duty and one guard for its whole life. The
 * tests ask each of the three places the duty asks the share through the guard: the folders of the
 * ledger, the files {@see RemovalLedgerContents::withMovesMade()} asks about, and the count of a folder a
 * title left. The share is a folder of the test that the guard takes for a network mount, so the
 * questions it lets through read real files.
 */
final class OwedScanDutyGoesOnWhenTheShareAnswersTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $directory;
    private string $media;
    private SettableMonotonicClock $clock;
    private InProcessDiskQuestions $disk;
    private UnreachableRootGuard $guard;

    /** The root the guard keys the share by, which the disk double holds and releases. */
    private string $share;

    /** @var list<string> The title folders Sonarr and Radarr were asked to rescan. */
    private array $rescanned = [];

    /** @var list<string> The moves the media servers were asked about, each as its from and to folder. */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->directory = PathNormalizer::normalize($this->createTemporaryDirectory('owed-scans-share'));
        $this->media = $this->directory . '/media';
        mkdir($this->media, 0777, true);
        $this->clock = new SettableMonotonicClock();
        $this->disk = new InProcessDiskQuestions();
        $mounts = $this->directory . '/mounts';
        file_put_contents($mounts, "/dev/sda1 / ext4 rw 0 0\nnas:/media " . PathNormalizer::toUnix($this->media) . " nfs4 rw 0 0\n");
        // Windows keys a path by its drive letter, which the drive type names a network drive.
        $this->guard = new UnreachableRootGuard(new SpyLogger(), $this->clock, $this->disk, new MountTable($mounts), HostPlatform::current(), static fn(string $root): int => 4);
        $this->share = $this->guard->rootOf($this->media . '/tv');
    }

    /**
     * The folders of the ledger get no answer, so the run waits, and once the share answers the title it
     * moved in part is rescanned, which the same duty finds at its next look.
     */
    public function testARunWhoseFoldersGotNoAnswerIsSentOnceTheShareAnswers(): void
    {
        $from = $this->holdingAFile('tv/Moved');
        $to = $this->media . '/foreign/Moved';
        $this->leave(static fn(RemovalLedger $ledger) => $ledger->moving($from, $to, true, true));
        $this->disk->hold($this->share);
        $duty = $this->duty();

        $this->passes($duty, 3);
        self::assertSame([], $this->rescanned, 'Nothing is asked while the share is silent.');
        self::assertCount(1, $this->ledgerFiles(), 'The run waits for the share.');

        $this->disk->release($this->share);
        $this->clock->advance(16.0);
        $this->passes($duty, 5);

        self::assertSame([$from, $to], $this->rescanned, 'The share answers, so the title the run moved in part is rescanned.');
        self::assertSame([], $this->ledgerFiles());
    }

    /**
     * The folders of the ledger get no answer, and the run moved a title that Sonarr and Radarr are not
     * asked about and wrote down no batch, so the look asks the share nothing else, and still no media
     * server is asked about the move until the share answers.
     */
    public function testAMoveThatAsksNoMediaManagerIsSentOnlyOnceItsFoldersAnswer(): void
    {
        $from = $this->holdingAFile('tv/Alone');
        $to = $this->media . '/foreign/Alone';
        $this->leave(static fn(RemovalLedger $ledger) => $ledger->moving($from, $to, true, false));
        $this->disk->hold($this->share);
        $duty = $this->duty();

        $this->passes($duty, 3);
        self::assertSame([], $this->sent, 'No media server is asked about the move while the share is silent.');
        self::assertCount(1, $this->ledgerFiles(), 'The run waits for the share.');

        $this->disk->release($this->share);
        $this->clock->advance(16.0);
        $this->passes($duty, 5);

        self::assertSame([$from . ' > ' . $to], $this->sent, 'The share answers, so the media servers are asked about the move.');
        self::assertSame([], $this->rescanned, 'Sonarr and Radarr are not asked, because the run did not ask them.');
        self::assertSame([], $this->ledgerFiles());
    }

    /**
     * The folders answer and the files of a batch the run wrote down get no answer, so the run waits, and
     * once the share answers only the move whose file left is sent to the media servers.
     */
    public function testARunWhoseFilesGotNoAnswerSendsTheMovesMadeOnceTheShareAnswers(): void
    {
        $made = $this->media . '/tv/Made';
        $madeTo = $this->media . '/foreign/Made';
        $never = $this->media . '/tv/Never';
        $neverTo = $this->media . '/foreign/Never';
        $this->place($madeTo . '/Season 01/e1.mkv', $never . '/Season 01/e1.mkv');
        $this->leave(static fn(RemovalLedger $ledger) => $ledger->planned([
            ['from' => $made, 'to' => $madeTo, 'arrived' => true, 'asksMediaManagers' => false, 'files' => [["$made/Season 01/e1.mkv", "$madeTo/Season 01/e1.mkv"]]],
            ['from' => $never, 'to' => $neverTo, 'arrived' => true, 'asksMediaManagers' => false, 'files' => [["$never/Season 01/e1.mkv", "$neverTo/Season 01/e1.mkv"]]],
        ]));
        $this->disk->holdReads($this->share, [DiskOps::IS_DIR => true], [DiskOps::STAT]);
        $duty = $this->duty();

        $this->passes($duty, 3);
        self::assertSame([], $this->sent, 'Nothing is asked while the files of the run get no answer.');
        self::assertCount(1, $this->ledgerFiles(), 'The run waits for the share.');

        $this->disk->release($this->share);
        $this->clock->advance(16.0);
        $this->passes($duty, 5);

        self::assertSame([$made . ' > ' . $madeTo], $this->sent, 'The share answers, so the move whose file left is sent, and the one never made is not.');
        self::assertSame([], $this->ledgerFiles());
    }

    /**
     * The folders answer and the count of the files left in the folder a title left gets no answer, so the
     * run waits, and once the share answers the title, which still holds a file there, is rescanned.
     */
    public function testARunWhoseFolderCountGotNoAnswerRescansTheTitleOnceTheShareAnswers(): void
    {
        $from = $this->holdingAFile('tv/Half');
        $to = $this->media . '/foreign/Half';
        $this->leave(static fn(RemovalLedger $ledger) => $ledger->moving($from, $to, true, true));
        $this->disk->holdReads($this->share, [DiskOps::IS_DIR => true], [DiskOps::COUNT]);
        $duty = $this->duty();

        $this->passes($duty, 3);
        self::assertSame([], $this->rescanned, 'Nothing is asked while the count of the folder gets no answer.');
        self::assertCount(1, $this->ledgerFiles(), 'The run waits for the share.');

        $this->disk->release($this->share);
        $this->clock->advance(16.0);
        $this->passes($duty, 5);

        self::assertSame([$from, $to], $this->rescanned, 'The share answers, so the title that still holds a file in its old folder is rescanned.');
        self::assertSame([], $this->ledgerFiles());
    }

    private function duty(): OwedScanDuty
    {
        $notifier = self::createStub(MediaServerNotifier::class);
        $notifier->method('requestsOwedBy')->willReturnCallback(fn(RemovalLedgerContents $contents): OwedRequests => new OwedRequests(array_map(
            fn(array $move): OwedRequest => new OwedRequest('http://plex', 'plex', $move['from'] . ' > ' . $move['to'], function () use ($move): null {
                $this->sent[] = $move['from'] . ' > ' . $move['to'];

                return null;
            }),
            $contents->untoldMoves,
        )));
        $sink = self::createStub(MediaManagerChangeSink::class);
        $sink->method('afterInPlaceChange')->willReturnCallback(function (array $paths): void {
            foreach ($paths as $path) {
                $this->rescanned[] = \App\Core\Utils\Cast::toString($path);
            }
        });
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(0);
        $sleeper = new RecordingSleeper();
        $logger = new SpyLogger();

        return new OwedScanDuty($this->ledgers(), $notifier, new RequestPacer($this->directory . '/pacing', $logger, $sleeper->now(...), $sleeper->sleep(...)), $config, $this->clock, $logger, $sink, $this->guard);
    }

    private function ledgers(): RemovalLedgers
    {
        return new RemovalLedgers($this->directory . '/owed', new SpyLogger());
    }

    /** Leaves the ledger of a stopped run that wrote these down. */
    private function leave(callable $write): void
    {
        $ledger = $this->ledgers()->start();
        self::assertInstanceOf(RemovalLedger::class, $ledger);
        $write($ledger);
        $ledger->release();
        foreach ($this->ledgerFiles() as $file) {
            touch($file, time() - 60);
        }
    }

    private function passes(OwedScanDuty $duty, int $count): void
    {
        for ($pass = 0; $pass < $count; $pass++) {
            self::assertFalse($duty->tick()->isFailure());
        }
    }

    /** @return list<string> */
    private function ledgerFiles(): array
    {
        return glob($this->directory . '/owed/*') ?: [];
    }

    /** A title folder on the share that still holds a file in its Season 01. */
    private function holdingAFile(string $name): string
    {
        $folder = $this->media . '/' . $name;
        $this->place($folder . '/Season 01/e2.mkv');

        return $folder;
    }

    private function place(string ...$paths): void
    {
        foreach ($paths as $path) {
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, 'x');
        }
    }
}
