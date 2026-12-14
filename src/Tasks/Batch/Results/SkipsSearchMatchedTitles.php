<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

use App\Core\Models\Result;
use App\MetadataProvider\SearchMatchHolds;
use App\MetadataProvider\Support\SearchMatchHold;

/**
 * The reasons a task that writes files from a title's data gives for a title held back by
 * {@see SearchMatchHold}: its only match is one TMDB or TVDB found by searching the title's name,
 * so the task writes nothing from that guess until a person confirms the match. Every such task
 * uses this trait and asks it before it writes, which `SearchMatchFileWritersTest` checks.
 *
 * The answer for each title or file is kept for the run, because a run reads one series once for
 * each of its episodes.
 */
trait SkipsSearchMatchedTitles
{
    #[SkipReason(when: 'TMDB or TVDB found the title by searching its folder name, and no app, media server, NFO file, folder ID, or confirmed match names it, so the task writes no file from that guess. Confirm the match in the *Metadata Matches* dialog, which the *Edit* menu of the title\'s right-click menu opens, and run the task again.', blocked: true)]
    private const string MATCH_NOT_CONFIRMED = 'The title\'s {provider} match must be confirmed first';

    #[SkipReason(when: 'The library could not be read to learn whether the title\'s match is confirmed, so the task writes nothing for it. The cause is in the log.', blocked: true)]
    private const string MATCH_NOT_READ = 'Whether the title\'s match is confirmed could not be read';

    /** @var array<int, TaskSkip|false> each title's skip, or false for a title whose files may be written */
    private array $searchMatchSkips = [];

    /** @var array<int, TaskSkip|false> each file's skip, or false for a file that may be written */
    private array $searchMatchFileSkips = [];

    /**
     * The reason to leave a file of the title `$titleId` names as it is, or null when the task may
     * write it.
     */
    private function searchMatchSkip(SearchMatchHolds $holds, int $titleId): ?TaskSkip
    {
        if ($titleId < 1) {
            return null;
        }
        $this->searchMatchSkips[$titleId] ??= $this->searchMatchSkipOf($holds->heldBy($titleId));
        $skip = $this->searchMatchSkips[$titleId];

        return $skip === false ? null : $skip;
    }

    /**
     * The reason to leave the library file `$mediaFileId` names as it is, because of its title, or
     * null when the task may write it.
     */
    private function searchMatchFileSkip(SearchMatchHolds $holds, int $mediaFileId): ?TaskSkip
    {
        if ($mediaFileId < 1) {
            return null;
        }
        $this->searchMatchFileSkips[$mediaFileId] ??= $this->searchMatchSkipOf($holds->heldByFile($mediaFileId));
        $skip = $this->searchMatchFileSkips[$mediaFileId];

        return $skip === false ? null : $skip;
    }

    /**
     * The reason for a title held back by the providers `$providers` names, such as `TMDB and TVDB`,
     * as a planner that read the hold itself reports it.
     */
    private function searchMatchSkipFor(string $providers): TaskSkip
    {
        return TaskSkip::of(self::MATCH_NOT_CONFIRMED, provider: $providers)
            ->withDetail(FileReportDetail::text(SearchMatchHolds::CONFIRM_WHERE));
    }

    /** @param Result<list<string>> $held */
    private function searchMatchSkipOf(Result $held): TaskSkip|false
    {
        if ($held->isFailure()) {
            return TaskSkip::of(self::MATCH_NOT_READ);
        }

        return $held->getValue() === [] ? false : $this->searchMatchSkipFor(SearchMatchHolds::namesText($held->getValue()));
    }
}
