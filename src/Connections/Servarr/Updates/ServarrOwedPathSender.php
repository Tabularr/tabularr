<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Updates;

use App\Config\Model\PathMapper;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrItemWrite;
use App\Connections\Servarr\Resolution\ServarrTitlePath;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaManager\Models\MediaManagerOwedPath;
use App\MediaManager\Repositories\MediaManagerOwedPathRepository;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;

/**
 * Sends Sonarr or Radarr the new folder of a title that moved while the service did not answer.
 *
 * Move Title moves the folder here whether or not the service answers. A move it missed is
 * recorded with the folder the service held the item at, and the folder is sent when the
 * service next answers: before any write from the title, and at the start of each media
 * manager sync. It is sent only while the service still holds the item at that folder, so a
 * copy, or an item the service moved itself meanwhile, is never pointed at the title.
 *
 * Episode and movie files are stored relative to the item's folder, so the files follow the
 * new path without a rescan.
 */
class ServarrOwedPathSender
{
    public function __construct(
        private readonly ServarrItemClient $items,
        private readonly MediaManagerOwedPathRepository $owed,
        private readonly MediaManagerSatelliteRepository $satellites,
        private readonly ServarrContextProcessor $contexts,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Records that the service owes the title the folder it moved to, and says so.
     *
     * `$fromPath` is the folder the title moved from, which is where the service held the item
     * when the service last answered.
     */
    public function owe(ServarrContext $context, int $mediaTitleId, int $itemId, string $fromPath, string $toPath, string $reason): void
    {
        $connectionId = $context->getDbId() ?? 0;
        $recorded = $this->owed->owe($mediaTitleId, $connectionId, $itemId, $fromPath, DbClock::now())->log($this->resultHandler, __METHOD__);
        if ($recorded->isFailure()) {
            return;
        }

        $this->logger->warning(sprintf(
            '%s did not take the new folder "%s" of %s %d. %s The folder is sent when %s answers, and until then nothing else is sent to %s from this title.',
            LogText::name($context->getConnectionName()),
            LogText::path($toPath),
            LogText::name($context->getEntityLabel()),
            $itemId,
            rtrim($reason, '.') . '.',
            LogText::name($context->getConnectionName()),
            LogText::name($context->getConnectionName()),
        ), LogCategory::forClass(self::class));
    }

    /**
     * The item as the service holds it once the folder this title owes it is sent.
     *
     * The item comes back unchanged when the service holds it at the title's folder, when the
     * title owes no folder, or when the send did not land. A database read that fails is a
     * failure, so the caller sends nothing.
     *
     * @param array<string, mixed> $item A fresh read of the item.
     * @return Result<array<string, mixed>>
     */
    public function settle(ServarrContext $context, array $item, string $titlePath): Result
    {
        $paths = (new ServarrTitlePath($context->getPathMappings(), $this->contexts->coveredLibraryPaths()))->withRefusalLog($this->resultHandler, __METHOD__);
        $servicePath = Cast::toString($item['path'] ?? '');
        $itemId = Cast::toInt($item['id'] ?? 0);
        if ($servicePath === '' || $itemId < 1 || $paths->serviceHoldsTitleAt($servicePath, $titlePath)) {
            return self::unchanged($item);
        }

        $owed = $this->owed->forItem($context->getDbId() ?? 0, $itemId)->log($this->resultHandler, __METHOD__);
        if ($owed->isFailure()) {
            return $owed;
        }
        $title = PathNormalizer::normalize($titlePath);
        foreach ($owed->getValue() as $row) {
            if (PathNormalizer::normalize($row->titlePath) === $title) {
                return $this->send($context, $item, $row, $paths);
            }
        }

        return self::unchanged($item);
    }

    /**
     * Sends every folder the connection owes and returns how many the service took.
     *
     * It stops at the first read the service does not answer, and leaves every row owed.
     */
    public function sendOwed(ServarrContext $context): int
    {
        $rows = $this->owed->forConnection($context->getDbId() ?? 0)->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure()) {
            return 0;
        }

        $paths = (new ServarrTitlePath($context->getPathMappings(), $this->contexts->coveredLibraryPaths()))->withRefusalLog($this->resultHandler, __METHOD__);
        $sent = 0;
        foreach ($rows->getValue() as $row) {
            $read = $this->items->findItem($context, $row->remoteId);
            if ($read->isFailureOrNoOp()) {
                if ($read->getStatus() === ResultStatus::Failure) {
                    $this->logger->debug('Owed folders stay owed: ' . $read->getMessage(), LogCategory::forClass(self::class));
                    break;
                }
                $this->forget($row);
                $this->logger->info($read->getMessage() . ' The folder "' . LogText::path($row->titlePath) . '" owed to it is dropped.', LogCategory::forClass(self::class));
                continue;
            }
            $item = $read->getValue();
            if ($paths->serviceHoldsTitleAt(Cast::toString($item['path'] ?? ''), $row->titlePath)) {
                $this->forget($row);
                continue;
            }
            $before = Cast::toString($item['path'] ?? '');
            $settled = $this->send($context, $item, $row, $paths);
            if ($settled->isSuccess() && Cast::toString($settled->getValue()['path'] ?? '') !== $before) {
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * Points the item at the title's folder while the service still holds it at the folder it
     * was owed from.
     *
     * @param array<string, mixed> $item
     * @return Result<array<string, mixed>>
     */
    private function send(ServarrContext $context, array $item, MediaManagerOwedPath $row, ServarrTitlePath $paths): Result
    {
        $name = $context->getConnectionName();
        $servicePath = Cast::toString($item['path'] ?? '');
        $label = $context->getEntityLabel() . ' ' . $row->remoteId;
        if (!$paths->serviceHoldsTitleAt($servicePath, $row->fromPath)) {
            $this->forget($row);
            $this->logger->info(sprintf(
                '%s holds %s at "%s", not at "%s" where it was when the title moved to "%s", so that folder is not sent to it.',
                LogText::name($name),
                LogText::name($label),
                LogText::path($servicePath),
                LogText::path($row->fromPath),
                LogText::path($row->titlePath),
            ), LogCategory::forClass(self::class));

            return self::unchanged($item);
        }

        // A title standing at the folder again holds the item there, and the moved title is
        // then a copy of it.
        $standing = $this->satellites->holdsTitleAmongPaths(array_values(array_map(
            PathNormalizer::normalize(...),
            [$row->fromPath, ...$paths->mapper->toLocalCandidates($servicePath)],
        )))->log($this->resultHandler, __METHOD__);
        if ($standing->isFailure()) {
            return $standing;
        }
        if ($standing->getValue()) {
            $this->forget($row);
            $this->logger->info(sprintf(
                'A title stands at "%s" again, so the folder "%s" is not sent to %s for %s.',
                LogText::path($row->fromPath),
                LogText::path($row->titlePath),
                LogText::name($name),
                LogText::name($label),
            ), LogCategory::forClass(self::class));

            return self::unchanged($item);
        }

        $remotePath = (new PathMapper($context->getPathMappings()))->toUniqueRemote($row->titlePath);
        if ($remotePath === null) {
            $this->attempted($row, 'The folder has no unique remote path.');

            return self::unchanged($item);
        }

        $record = $item;
        $record['path'] = $remotePath;
        $put = $this->items->putItem($context, $row->remoteId, $record)->log($this->resultHandler, __METHOD__);
        if ($put->isFailure()) {
            $this->attempted($row, $put->getMessage());

            return self::unchanged($item);
        }
        /** @var ServarrItemWrite $write */
        $write = $put->getValue();
        if (!$write->isAccepted()) {
            $this->forget($row);
            $this->logger->warning(sprintf(
                '%s refused the folder "%s" for %s: %s Point %s at that folder there.',
                LogText::name($name),
                LogText::path($row->titlePath),
                LogText::name($label),
                rtrim($write->refusal, '.') . '.',
                LogText::name($label),
            ), LogCategory::forClass(self::class));

            return self::unchanged($item);
        }

        $this->forget($row);
        $this->logger->info(sprintf(
            'Sent the folder "%s" to %s for %s, owed since %s.',
            LogText::path($row->titlePath),
            LogText::name($name),
            LogText::name($label),
            $row->owedAt,
        ), LogCategory::forClass(self::class));

        $answer = $write->record;
        if (Cast::toString($answer['path'] ?? '') === '') {
            $answer = $item;
            $answer['path'] = $remotePath;
        }

        return Result::successWithArray($answer, 'Sent the owed folder.', LogLevel::Debug);
    }

    private function forget(MediaManagerOwedPath $row): void
    {
        $this->owed->forget($row->mediaTitleId, $row->connectionId)->log($this->resultHandler, __METHOD__);
    }

    private function attempted(MediaManagerOwedPath $row, string $error): void
    {
        $this->owed->markAttempted($row->mediaTitleId, $row->connectionId, $error, DbClock::now())->log($this->resultHandler, __METHOD__);
    }

    /**
     * @param array<string, mixed> $item
     * @return Result<array<string, mixed>>
     */
    private static function unchanged(array $item): Result
    {
        return Result::successWithArray($item, 'Nothing owed was sent.', LogLevel::Debug);
    }
}
