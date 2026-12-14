<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

use App\Core\Models\MessageAudience;
use App\Core\Models\Result;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\State\TitleTagSends;

/** Hides or restores one link's assignment on a title without writing to the app. */
final class TitleTagMappingExclusionService
{
    public function __construct(
        private readonly TitleTagMappingExclusionRepository $exclusions,
        private readonly TitleTagSends $sends,
        private readonly MediaWriteTransaction $transaction,
        private readonly TitleTagInboundSync $inbound,
    ) {}

    /**
     * Sets the hide and returns the number of tags Show Here turned on. A hidden pair is neither
     * read nor sent, so hiding forgets what the link confirmed and owes there and leaves the
     * title's tags as they are, and Show Here reads the pair from the satellite as a first read.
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
            $forgotten = $this->sends->forgetPair($mappingId, $mediaTitleId);

            return $forgotten->isFailure() ? $forgotten : Result::successWithInt(0, 'The connection tag is hidden on this title.');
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
        $deleted = $this->transaction->run(function () use ($mappingId, $mediaTitleId): Result {
            $shown = $this->exclusions->setExcluded($mappingId, $mediaTitleId, false);

            return $shown->isFailure() ? $shown : $this->sends->forgetPair($mappingId, $mediaTitleId);
        }) ?? Result::databaseFailure('The connection tag could not be shown on this title.');
        if ($deleted->isFailure()) {
            return $deleted;
        }

        $pulled = $this->inbound->readTags([$mediaTitleId], [$mappingId]);
        if ($pulled->isFailure()) {
            return $pulled;
        }

        return Result::successWithInt($pulled->getValue()['added'], 'The connection tag is shown on this title.');
    }
}
