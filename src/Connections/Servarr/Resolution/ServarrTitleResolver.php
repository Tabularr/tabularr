<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Resolution;

use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrLookupClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerNoItemReason;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;

/**
 * Resolves an action's title from its connection's stored id, then a path-checked folder token.
 * Both steps answer an item only when the service holds it at the title's own folder.
 *
 * Callers pass any path inside the title. The change sinks pass the file or folder that
 * changed and Add Release Group Tags passes a file, so both steps work on the title folder that
 * holds the path, which is where the stored id is keyed and where the token is written.
 */
class ServarrTitleResolver
{
    public function __construct(
        private readonly MediaManagerSatelliteRepository $satellites,
        private readonly ServarrContextProcessor $contexts,
        private readonly ServarrLookupClient $lookup,
        private readonly ServarrItemClient $items,
        private readonly TitlePathResolver $titlePaths,
        private readonly ResultHandler $resultHandler,
        private readonly ServarrTitleHolder $holder,
        /**
         * What the open run read for the titles whose files it renames, which a library scan of such a
         * title takes rather than asking again. Optional for the tests that build the resolver without
         * one, and the container names it.
         */
        private readonly ?ServarrRunTitleReads $runReads = null,
    ) {}

    /**
     * The current item, or a refusal distinct from a request failure.
     *
     * With `$sendOwedFolder` false the folder a moved title owes the service is not sent, so a
     * caller that only reads writes nothing to Sonarr or Radarr.
     *
     * @return Result<array<string, mixed>>
     */
    public function resolve(ServarrContext $context, string $path, bool $sendOwedFolder = true): Result
    {
        if ($context->isLidarr()) {
            return Result::invalidArgumentFailure('Lidarr does not support this title action.', LogLevel::Warning);
        }
        $titlePath = $this->titlePaths->getTitlePath($path);
        if ($titlePath === '') {
            $titlePath = $path;
        }
        $context = $context->withTitlePath($titlePath);
        // The run that renames the title's files read the item a moment ago and found it held here.
        $kept = $this->runReads?->recall($context, $titlePath);
        if ($kept !== null) {
            return Result::successWithArray($kept, 'The run read the item already.', LogLevel::Debug);
        }

        $connectionId = $context->getDbId();
        if ($connectionId !== null && $connectionId > 0) {
            $stored = $this->satellites->findTitleByPath($titlePath, $connectionId)->log($this->resultHandler, __METHOD__);
            if ($stored->isFailure()) {
                return $stored;
            }
            $title = $stored->getValue();
            if ($title !== null && $title['connection_id'] === $connectionId && $title['servarr_title_id'] > 0) {
                $item = $this->items->findItem($context, $title['servarr_title_id'])->log($this->resultHandler, __METHOD__);
                if ($item->isSuccess()) {
                    return $this->heldHere($context, $item->getValue(), $titlePath, $sendOwedFolder);
                }
                if (!$item->isNoOp()) {
                    return $item;
                }
            }
        }

        $externalId = $this->contexts->extractExternalId($titlePath, $context->getIdType());
        $paths = (new ServarrTitlePath($context->getPathMappings()))->withRefusalLog($this->resultHandler, __METHOD__);
        if ($externalId === null) {
            return $this->refusal($context, $titlePath, invalidArgument: true);
        }
        if (!$paths->mapper->coversLocalPath($titlePath)) {
            return $this->refusal($context, $titlePath);
        }

        $found = $this->lookup->findItemId($context, $externalId)->log($this->resultHandler, __METHOD__);
        if ($found->isFailureOrNoOp()) {
            return $found->getStatus() === ResultStatus::Failure ? $found : $this->refusal($context, $titlePath);
        }
        if ($found->getValue() < 1) {
            return $this->refusal($context, $titlePath);
        }

        $read = $this->items->findItem($context, $found->getValue())->log($this->resultHandler, __METHOD__);
        if ($read->isFailureOrNoOp()) {
            return $read->getStatus() === ResultStatus::Failure ? $read : $this->refusal($context, $titlePath);
        }
        $item = $read->getValue();
        if (Cast::toString($item['path'] ?? '') === '') {
            return $this->refusal($context, $titlePath);
        }

        return $this->heldHere($context, $item, $titlePath, $sendOwedFolder);
    }

    /**
     * The item when the service holds it at this title's folder, once any folder the title owes
     * it is sent, or else the refusal.
     *
     * A copy in another root folder finds the series the service keeps elsewhere by its stored
     * id and by its folder token. The refusal is a no-op at info naming that folder, with
     * {@see MediaManagerNoItemReason::HeldAtAnotherFolder}, so a task skips the copy quietly.
     *
     * @param array<string, mixed> $item
     * @return Result<array<string, mixed>>
     */
    private function heldHere(ServarrContext $context, array $item, string $titlePath, bool $sendOwedFolder): Result
    {
        $settled = $sendOwedFolder
            ? $this->holder->settle($context, $item, $titlePath)
            : Result::successWithArray($item, 'The owed folder is not sent on a read.', LogLevel::Debug);
        if ($settled->isFailure()) {
            return $settled;
        }
        $item = $settled->getValue();
        $held = $this->holder->holdsAt($context, $item, $titlePath)->log($this->resultHandler, __METHOD__);
        if ($held->isFailure()) {
            return $held;
        }
        if ($held->getValue()) {
            return $settled;
        }

        return Result::noOp(
            ServarrTitleHolder::elsewhere($context, $item, $titlePath) . ' Nothing is sent to it from this title.',
            LogLevel::Info,
        )->withFailureReason(MediaManagerNoItemReason::HeldAtAnotherFolder);
    }

    /**
     * A title the connection has not matched, logged at info. The rescan after every task
     * reaches here for each title the service does not hold, and the callers a person asked
     * for raise their own warning from this message.
     *
     * @return Result<never>
     */
    private function refusal(ServarrContext $context, string $titlePath, bool $invalidArgument = false): Result
    {
        $message = $context->getConnectionName() . ' has not matched "' . $titlePath . '" yet. '
            . NameMark::fromStars('*Scan & Update* matches it by path, and a path mapping decides whether it can.');
        return $invalidArgument
            ? Result::invalidArgumentFailure($message, LogLevel::Info)
            : Result::noOp($message, LogLevel::Info)->withFailureReason(MediaManagerNoItemReason::NotMatched);
    }
}
