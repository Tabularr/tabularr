<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\AppAddress;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Notifications\Discord\DiscordTargetModule;
use App\Notifications\Discord\DiscordTargetSender;
use App\Notifications\NotificationDeliveryDraft;
use App\Notifications\NotificationDeliveryRepository;
use App\Notifications\NotificationDeliveryWrite;
use App\Notifications\NotificationEvent;
use App\Notifications\NotificationEventType;
use App\Notifications\NotificationFlusher;
use App\Notifications\NotificationOutbox;
use App\Notifications\NotificationPathDialect;
use App\Notifications\NotificationPayloads;
use App\Notifications\NotificationSenderLauncher;
use App\Notifications\NotificationSubscription;
use App\Notifications\NotificationTarget;
use App\Notifications\NotificationTargetRepository;
use App\Notifications\NotificationTargetTypes;
use PHPUnit\Framework\TestCase;
use Tests\Support\Notifications\FixedPosters;

/**
 * The summary a chat target receives at the end of a run takes the same memory for any number of
 * files the run changes, and says what it says for a few: how many files changed, and the one
 * title they all belong to.
 *
 * The flusher kept every changed file id of a run until the run ended, for the read of the
 * summary's title, so a run over a whole library held hundreds of thousands of ids in the
 * notification worker. It reads the title of each batch of
 * {@see SettingsRegistry::NOTIFICATION_SUMMARY_TITLE_BATCH} files as the batch fills, and keeps
 * only the titles found, of which the summary needs no more than two.
 *
 * The doubles are plain classes, because a PHPUnit stub records every call made to it, which
 * grows with the run and would be measured as the flusher's memory.
 */
final class NotificationFlusherMemoryTest extends TestCase
{
    private const int DISCORD = 2;

    private const int TITLE = 501;

    /** @var list<NotificationDeliveryDraft> the drafts the last write held */
    private array $lastDrafts = [];

    /** How many files the reads of titles were asked about, over the whole run. */
    private int $filesRead = 0;

    /** How many reads of titles were made. */
    private int $reads = 0;

    public function testARunsSummaryTakesTheSameMemoryForAnyNumberOfFiles(): void
    {
        $growth = [];
        foreach (['small' => 1_000, 'large' => 40_000] as $name => $files) {
            [$outbox, $flusher] = $this->flusher();
            gc_collect_cycles();
            $before = memory_get_usage();
            for ($file = 1; $file <= $files; $file++) {
                $outbox->raise(NotificationEvent::fileChanged('renamed', 7, 'f00d', 'Rename Files', 'f' . $file . '.mkv', $file, [1_000_000 + $file]));
                if ($file % 500 === 0) {
                    $flusher->flushDuringRun();
                }
            }
            gc_collect_cycles();
            $growth[$name] = memory_get_usage() - $before;

            $this->filesRead = 0;
            $this->reads = 0;
            $outbox->raise(NotificationEvent::taskFinished(7, 'Rename Files'));
            $flusher->flush();
            // The flush that ends the run writes the summary ahead of the task's own end.
            self::assertCount(2, $this->lastDrafts, 'The chat target receives the summary and the end of the task.');
            $data = Json::decodeObjectOrEmpty($this->lastDrafts[0]->body)['data'] ?? [];
            self::assertIsArray($data);
            $summary = $data['summary'] ?? null;
            self::assertIsArray($summary);
            self::assertSame($files, $summary['files'] ?? null);
            self::assertSame(['id' => self::TITLE], $data['title'] ?? null, 'The files of one title name it.');
        }

        self::assertLessThan(
            262_144,
            $growth['large'] - $growth['small'],
            sprintf('A run of 40,000 files held %d bytes more than a run of 1,000.', $growth['large'] - $growth['small']),
        );
    }

    /**
     * An outbox and a flusher whose one Discord target receives every file change, with a read of
     * titles that answers {@see TITLE} for any files.
     *
     * @return array{0: NotificationOutbox, 1: NotificationFlusher}
     */
    private function flusher(): array
    {
        $target = new NotificationTarget(self::DISCORD, 'Discord', DiscordTargetModule::KIND, true, [], [], [], null, null, '', '');
        $targets = new class ([$target], [new NotificationSubscription(self::DISCORD, 'file.changed', []), new NotificationSubscription(self::DISCORD, 'task.finished', ['changedOnly' => false])]) extends NotificationTargetRepository {
            /**
             * @param list<NotificationTarget> $targetList
             * @param list<NotificationSubscription> $subscriptionList
             */
            public function __construct(private readonly array $targetList, private readonly array $subscriptionList) {}

            public function all(): Result
            {
                return Result::successWithArray($this->targetList);
            }

            public function enabledSubscriptions(): Result
            {
                return Result::successWithArray($this->subscriptionList);
            }

            public function isWanted(NotificationEventType $type): bool
            {
                return true;
            }
        };
        $test = $this;
        $deliveries = new class ($test) extends NotificationDeliveryRepository {
            public function __construct(private readonly NotificationFlusherMemoryTest $test) {}

            public function insertDrafts(array $drafts): Result
            {
                $this->test->written(array_values(array_filter($drafts, static fn(mixed $draft): bool => $draft instanceof NotificationDeliveryDraft)));

                return Result::successWithObject(new NotificationDeliveryWrite(count($drafts), [], 0));
            }
        };
        $payloads = new class ($test) implements NotificationPayloads {
            public function __construct(private readonly NotificationFlusherMemoryTest $test) {}

            public function render(NotificationEvent $event, NotificationPathDialect $dialect): Result
            {
                return Result::successWithArray(['jobId' => $event->subject['jobId'] ?? null]);
            }

            public function titlesOf(array $fileIds): Result
            {
                $this->test->read(count($fileIds));

                return Result::successWithArray($fileIds === [] ? [] : [501]);
            }
        };
        $launcher = new class extends NotificationSenderLauncher {
            public function __construct() {}

            public function startIfIdle(): Result
            {
                return Result::successWithBool(true);
            }
        };
        $types = new NotificationTargetTypes(
            [DiscordTargetModule::class],
            [DiscordTargetSender::class => new DiscordTargetSender(new AppAddress(self::createStub(Config::class)), new FixedPosters())],
        );
        $logger = new class implements LoggerInterface {
            public function echo(string|array $message): void {}

            public function debug(string|array $message, ?string $category = null, ?string $origin = null): void {}

            public function verbose(string|array $message, ?string $category = null, ?string $origin = null): void {}

            public function info(string|array $message, ?string $category = null, ?string $origin = null): void {}

            public function notice(string|array $message, ?string $category = null, ?string $origin = null): void {}

            public function warning(string|array $message, ?string $category = null, ?string $origin = null): void {}

            public function error(string|array $message, ?string $category = null, ?string $origin = null): void {}

            public function log(LogLevel $level, string|array $message, ?string $category = null, ?string $origin = null, ?string $subtype = null, ?\App\Core\Logging\EventChain $chain = null): void {}

            public function logThrowable(\Throwable $e, bool $logToMain = true): void {}

            public function detail(string $message, ?string $category = null): void {}
        };
        $outbox = new NotificationOutbox($targets);

        return [$outbox, new NotificationFlusher($outbox, $targets, $deliveries, $payloads, $launcher, $types, new ResultHandler($logger), $logger)];
    }

    /**
     * Keeps the drafts of the last write that held any.
     *
     * @param list<NotificationDeliveryDraft> $drafts
     */
    public function written(array $drafts): void
    {
        if ($drafts !== []) {
            $this->lastDrafts = $drafts;
        }
    }

    /** Counts a read of the titles of `$files` files. */
    public function read(int $files): void
    {
        $this->filesRead += $files;
        $this->reads++;
    }
}
