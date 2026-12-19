<?php

declare(strict_types=1);

namespace App\Library\Merge;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\Identity\ChangedRows;
use App\Nfo\Source\NfoTitlePeopleAndNames;
use App\Nfo\Storage\NfoArtistJoin;

/**
 * Merges again every title a source's data was deleted from, or whose NFO files changed, through
 * {@see MetadataMergeService::mergeTitlesAfterSourceRemoval()}, and one that only gained values through
 * {@see MetadataMergeService::mergeTitles()}. It settles each one once its merge commits. A title's
 * people and other names follow its NFO file then as well.
 *
 * The owed rows are written in the transaction of the delete or the read, so they outlive a stopped
 * process and a failed merge. The task that clears a connection, the Prune History and Logs sweeps,
 * Rebuild Title Metadata, and every scan's final merge repay them. A connection turned on or off is
 * recorded alone, and each repayment owes its titles a merge first, so a scan or a sweep that runs
 * before the run the save queued merges them too.
 */
class MediaTitleOwedMerges
{
    public function __construct(
        private readonly MediaTitleOwedMergeRepository $owed,
        private readonly MetadataMergeService $merge,
        private readonly ?NfoTitlePeopleAndNames $nfoNames = null,
        private readonly ?NfoArtistJoin $nfoArtists = null,
    ) {}

    /**
     * Owes a merge of the titles of each connection turned on or off, which the save recorded alone,
     * so {@see owedTitles()} counts them. {@see repay()} does it first as well.
     *
     * @return Result<int> The titles owed a merge.
     */
    public function oweRecordedConnections(): Result
    {
        return $this->owed->oweRecordedConnections();
    }

    /**
     * How many titles are owed a merge, which {@see repay()} merges.
     *
     * @return Result<int>
     */
    public function owedTitles(): Result
    {
        return $this->owed->count();
    }

    /**
     * Whether any title is owed a merge, or a connection turned on or off waits for its titles to be
     * owed one, which {@see repay()} would merge.
     *
     * @return Result<bool>
     */
    public function anyOwed(): Result
    {
        return $this->owed->anyOwed();
    }

    /**
     * Owes the titles of each connection turned on or off a merge, then repays every owed merge, a
     * chunk at a time, and stops at the first failure, which leaves the rest owed.
     *
     * @param (callable(int): bool)|null $onChunk Called after each chunk with the titles merged so far. False stops.
     * @param ChangedRows|null $changes Takes every row the merges changed.
     * @return Result<int> The titles merged.
     */
    public function repay(?callable $onChunk = null, ?ChangedRows $changes = null): Result
    {
        $recorded = $this->oweRecordedConnections();
        if ($recorded->isFailure()) {
            return $recorded;
        }
        $repaid = 0;
        $seen = [];
        while (true) {
            $owed = $this->owed->owed(SettingsRegistry::METADATA_MERGE_CHUNK);
            if ($owed->isFailure()) {
                return $owed;
            }
            // A title deleted again while it merged comes back at a newer generation, and is
            // merged again on the next run rather than in a loop here.
            $generations = array_diff_key($owed->getValue(), $seen);
            if ($generations === []) {
                break;
            }
            $merged = $this->mergeOwed(array_keys($generations), $changes);
            if ($merged->isFailure()) {
                return $merged;
            }
            // After the merge, because a name the title now has is none of its others.
            $named = $this->nfoNames?->apply(array_keys($generations), $changes);
            if ($named !== null && $named->isFailure()) {
                return $named;
            }
            $settled = $this->owed->settle($generations);
            if ($settled->isFailure()) {
                return $settled;
            }
            $seen += $generations;
            $repaid += count($generations);
            if ($onChunk !== null && !$onChunk($repaid)) {
                break;
            }
        }

        // The people of an album are known once its tracks were read, and a file of an artist waits for them.
        $joined = $this->nfoArtists?->refresh();
        if ($joined !== null && $joined->isFailure()) {
            return $joined;
        }

        return Result::successWithInt($repaid, 'Owed merges repaid.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * A title that only gained values keeps the stored ones no source gives any more, as after any read.
     *
     * @param list<int> $titleIds
     * @return Result<int>
     */
    private function mergeOwed(array $titleIds, ?ChangedRows $changes): Result
    {
        $gained = $this->owed->onlyGained($titleIds);
        if ($gained->isFailure()) {
            return $gained;
        }
        $lost = array_values(array_diff($titleIds, $gained->getValue()));
        $merged = $lost === [] ? Result::successWithInt(0, '', LogLevel::Debug) : $this->merge->mergeTitlesAfterSourceRemoval($lost, $changes);

        return $merged->isFailure() || $gained->getValue() === [] ? $merged : $this->merge->mergeTitles($gained->getValue(), null, $changes);
    }
}
