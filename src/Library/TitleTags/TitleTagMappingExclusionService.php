<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

use App\Core\Models\MessageAudience;
use App\Core\Models\Result;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Remote\TitleTagOwedPushRepository;

/** Hides or restores one link's assignment on a title without writing to the app. */
final class TitleTagMappingExclusionService
{
    public function __construct(
        private readonly TitleTagMappingExclusionRepository $exclusions,
        private readonly TitleTagOwedPushRepository $owedPushes,
        private readonly MediaWriteTransaction $transaction,
        private readonly TitleTagInboundSync $inbound,
    ) {}

    /**
     * Sets the hide and returns the number of assignments removed or restored.
     *
     * @return Result<int>
     */
    public function setExclusion(int $mappingId, int $mediaTitleId, bool $excluded): Result
    {
        if ($mappingId <= 0 || $mediaTitleId <= 0) {
            return Result::invalidArgumentFailure('Choose a title and connection tag link.');
        }
        $exists = $this->exclusions->pairExists($mappingId, $mediaTitleId);
        if ($exists->isFailure()) {
            return $exists;
        }
        if (!$exists->getValue()) {
            return Result::invalidArgumentFailure('The title or connection tag link no longer exists.');
        }
        if (!$excluded) {
            return $this->show($mappingId, $mediaTitleId);
        }

        $outcome = $this->transaction->run(function () use ($mappingId, $mediaTitleId): Result {
            $saved = $this->exclusions->setExcluded($mappingId, $mediaTitleId, true);
            if ($saved->isFailure()) {
                return $saved;
            }
            $removed = $this->exclusions->removeIntegrationAssignment($mappingId, $mediaTitleId);
            if ($removed->isFailure()) {
                return $removed;
            }
            $deleted = $this->owedPushes->deleteForPair($mappingId, $mediaTitleId);

            return $deleted->isFailure() ? $deleted : $removed;
        });

        return $outcome instanceof Result
            ? $outcome
            : Result::databaseFailure('The connection tag could not be hidden on this title.')->withFailureReason(MessageAudience::Reader);
    }

    /**
     * Restores the link through a pull confined to this title and mapping.
     *
     * @return Result<int>
     */
    private function show(int $mappingId, int $mediaTitleId): Result
    {
        $deleted = $this->exclusions->setExcluded($mappingId, $mediaTitleId, false);
        if ($deleted->isFailure()) {
            return $deleted;
        }

        $pulled = $this->inbound->syncInbound([$mediaTitleId], [$mappingId]);
        if ($pulled->isFailure()) {
            return $pulled;
        }

        return Result::successWithInt($pulled->getValue()['added'], 'The connection tag is shown on this title.');
    }
}
