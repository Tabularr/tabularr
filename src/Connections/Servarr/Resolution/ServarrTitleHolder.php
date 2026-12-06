<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Resolution;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Updates\ServarrOwedPathSender;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;

/**
 * Says whether Sonarr or Radarr holds an item at a title's own folder, before a write from
 * that title.
 *
 * A title keeps the item id it synced. A copy of a series in a second root folder, a title
 * left behind when the service moved its item, and a copy in another Unicode form beside the
 * service's folder all carry the id of the folder the service holds. A write started from such
 * a title acts on that other folder, so every write from a title asks here first.
 *
 * A title that moved while the service did not answer owes the service its new folder. Each
 * check sends that folder first, through {@see ServarrOwedPathSender}, so the title is not
 * refused as a copy of the folder it left.
 */
class ServarrTitleHolder
{
    public function __construct(
        private readonly ServarrItemClient $items,
        private readonly ServarrContextProcessor $contexts,
        private readonly MediaManagerSatelliteRepository $satellites,
        private readonly ResultHandler $resultHandler,
        private readonly ServarrOwedPathSender $owedPaths,
    ) {}

    /**
     * The item as the service holds it once any folder this title owes it is sent. A caller
     * that read the item itself asks here before {@see holdsAt()}, and writes from the answer.
     *
     * @param array<string, mixed> $item
     * @return Result<array<string, mixed>>
     */
    public function settle(ServarrContext $context, array $item, string $titlePath): Result
    {
        return $this->owedPaths->settle($context, $item, $titlePath)->log($this->resultHandler, __METHOD__);
    }

    /**
     * Reads the item and answers it when the service holds it at one of the title folders.
     *
     * A no-op names the other folder the service holds it at, or says the service no longer
     * holds it. A read that goes unanswered is a failure, so the caller sends nothing.
     *
     * @param non-empty-list<string> $titlePaths
     * @return Result<array<string, mixed>>
     */
    public function readHeldItem(ServarrContext $context, int $itemId, array $titlePaths): Result
    {
        $read = $this->items->findItem($context, $itemId)->log($this->resultHandler, __METHOD__);
        if ($read->isFailureOrNoOp()) {
            return $read;
        }
        $item = $read->getValue();

        foreach ($titlePaths as $titlePath) {
            $settled = $this->settle($context, $item, $titlePath);
            if ($settled->isFailure()) {
                return $settled;
            }
            $item = $settled->getValue();
            $held = $this->holdsAt($context, $item, $titlePath);
            if ($held->isFailure()) {
                return $held;
            }
            if ($held->getValue()) {
                return $settled;
            }
        }

        return Result::noOp(self::elsewhere($context, $item, $titlePaths[0]), LogLevel::Info)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Reads the item once and says, for each title, where the service holds it.
     *
     * A title the service holds the item at maps to null, and any other to the sentence that
     * names the folder it holds the item at. A no-op says the service no longer holds the
     * item, and a read that goes unanswered is a failure.
     *
     * @param non-empty-array<int, string> $titlePaths media_title_id to title folder
     * @return Result<array<int, ?string>>
     */
    public function whereHeld(ServarrContext $context, int $itemId, array $titlePaths): Result
    {
        $read = $this->items->findItem($context, $itemId)->log($this->resultHandler, __METHOD__);
        if ($read->isFailureOrNoOp()) {
            return $read;
        }
        $item = $read->getValue();

        // Every owed folder is sent before any title is answered, so each answer reads the
        // folder the service holds the item at once the sends are done.
        foreach ($titlePaths as $titlePath) {
            $settled = $this->settle($context, $item, $titlePath);
            if ($settled->isFailure()) {
                return $settled;
            }
            $item = $settled->getValue();
        }

        $answers = [];
        foreach ($titlePaths as $mediaTitleId => $titlePath) {
            $held = $this->holdsAt($context, $item, $titlePath);
            if ($held->isFailure()) {
                return $held;
            }
            $answers[$mediaTitleId] = $held->getValue() ? null : self::elsewhere($context, $item, $titlePath);
        }

        return Result::successWithArray($answers, 'Checked where the item is held.', LogLevel::Debug);
    }

    /**
     * Whether the service holds the item at this title folder.
     *
     * A title in another spelling of the service's folder holds it only while no title stands
     * at the service's own spelling. An item without a path, or a database read that fails, is
     * a failure.
     *
     * @param array<string, mixed> $item
     * @return Result<bool>
     */
    public function holdsAt(ServarrContext $context, array $item, string $titlePath): Result
    {
        $servicePath = Cast::toString($item['path'] ?? '');
        if ($servicePath === '') {
            return Result::dependencyFailure(sprintf(
                '%s did not say which folder holds %s %d.',
                ConnectionTypeCatalog::label($context->getType()),
                LogText::name($context->getEntityLabel()),
                Cast::toInt($item['id'] ?? 0),
            ))->withCategory(LogCategory::forClass(self::class));
        }

        $paths = (new ServarrTitlePath($context->getPathMappings(), $this->contexts->coveredLibraryPaths()))->withRefusalLog($this->resultHandler, __METHOD__);
        if (!$paths->serviceHoldsTitleAt($servicePath, $titlePath)) {
            return Result::successWithBool(false, 'Held at another folder.', LogLevel::Debug);
        }
        $spellings = $paths->otherSpellingsOf($servicePath, $titlePath);
        if ($spellings === []) {
            return Result::successWithBool(true, 'Held at this folder.', LogLevel::Debug);
        }

        $standing = $this->satellites->holdsTitleAmongPaths($spellings)->log($this->resultHandler, __METHOD__);
        if ($standing->isFailure()) {
            return $standing;
        }

        return Result::successWithBool($standing->getValue() !== true, 'Checked the titles at the service spelling.', LogLevel::Debug);
    }

    /**
     * The sentence that names the folder the service holds the item at, for a title it does
     * not hold there.
     *
     * @param array<string, mixed> $item
     */
    public static function elsewhere(ServarrContext $context, array $item, string $titlePath): string
    {
        return sprintf(
            '%s holds %s %d at "%s", which is another folder than "%s".',
            ConnectionTypeCatalog::label($context->getType()),
            $context->getEntityLabel(),
            Cast::toInt($item['id'] ?? 0),
            Cast::toString($item['path'] ?? ''),
            $titlePath,
        );
    }
}
