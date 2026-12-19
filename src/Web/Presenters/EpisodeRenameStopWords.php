<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\NameMark;
use App\Core\Utils\SentenceEnd;
use App\MetadataProvider\EpisodeRename\EpisodeRenameState;
use App\MetadataProvider\EpisodeRename\SeriesRenamePlan;
use App\MetadataProvider\SearchMatchHolds;

/**
 * Why Rename Files to Episode Order would leave every file of a series as it is, in the words of the
 * Files on Disk panel of an Episode Matching card, which stand under its Not possible. Each sentence
 * names the cause the task's run would give, as a whole sentence about the card's order, and none
 * counts the files, because the card's season table counts them. A series whose only match is a
 * search match nobody confirmed gets the sentence that names the providers and where to confirm
 * the match, because the run renames none of its files until then.
 */
final class EpisodeRenameStopWords
{
    private function __construct() {}

    /**
     * Why no file of a series is renamed while these providers hold it by a search match nobody
     * confirmed, and where to confirm it. Reorder Files says the same, because its rename is the
     * same run.
     *
     * @param non-empty-list<string> $providers The providers' names, such as `TMDB`.
     */
    public static function held(array $providers): string
    {
        $one = count($providers) === 1;

        return 'The series\' ' . SearchMatchHolds::namesText($providers) . ($one ? ' match must' : ' matches must') . ' be confirmed before its files are renamed. '
            . 'Confirm ' . ($one ? 'it' : 'them') . NameMark::fromStars(' in the *Metadata Matches* dialog, which the *Edit* menu of the series\' right-click menu in the *Media Table* opens.');
    }

    /** The sentence for the plan's stop, or '' where the run would rename. */
    public static function of(SeriesRenamePlan $plan): string
    {
        $stop = $plan->stop;
        if ($stop === null) {
            return '';
        }
        if ($stop->heldBy !== []) {
            return self::held($stop->heldBy);
        }
        if ($stop->who !== '') {
            return $stop->unanswered
                ? $stop->who . ' did not answer, so Tabularr cannot tell whether it still manages this series and would rename the files back.'
                : $stop->who . ' manages this series and would rename the files back to its own episode numbers.';
        }
        if ($stop->state === null) {
            return SentenceEnd::of($stop->reason);
        }
        $number = ($plan->inState(EpisodeRenameState::Conflict)[0] ?? null)?->newNumber() ?? '';

        return match ($stop->state) {
            EpisodeRenameState::NotHeld      => 'This order has no episode for a file of this series.',
            EpisodeRenameState::Review       => 'Tabularr is not sure which episode a file of this series holds.',
            EpisodeRenameState::Apart        => 'A file holds episodes that are not next to each other in this order.',
            EpisodeRenameState::Conflict     => $number !== '' ? 'Two files would both be ' . $number . ' in this order.' : 'Two files would take one number in this order.',
            EpisodeRenameState::NoNumber     => 'A file\'s name holds no episode number the rename can change.',
            EpisodeRenameState::FolderNumber => 'A file is in a folder named after its episode.',
            EpisodeRenameState::TooLong      => 'A new name would be longer than the folder allows.',
            EpisodeRenameState::TradesNames  => 'Two files would take each other\'s names.',
            EpisodeRenameState::NotInRun     => 'A file of this series is in use, protected, or left out by a filter.',
            default                          => 'Another file already has one of the new names.',
        };
    }
}
