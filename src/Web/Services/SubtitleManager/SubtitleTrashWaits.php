<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\Config\SettingsRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Library\FileUse\Probes\MtimeRecencyProbe;
use App\Tasks\Execution\History\JobFileState;
use App\Web\Api\V1\Http\SortSpec;
use App\Web\Api\V1\Queries\JobFileQuery;
use App\Web\Api\V1\Queries\KeysetOrder;

/**
 * What Edit Subtitles says when a Move to Trash run it started has ended and left files where
 * they were because a program wrote them too recently.
 *
 * File Use Checks defer a file modified in the last {@see SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS}
 * seconds, in case a program is still writing it, so a subtitle a subtitle manager wrote a minute
 * ago stays in the list after Move to Trash. The run's file list keeps each deferral with the
 * reason {@see MtimeRecencyProbe} gave, which ends with the probe's source in brackets. A file of
 * that kind still on disk is named with the time it can move, which is its last write plus the
 * window, so the person knows when to apply Move to Trash again. It is not final, so a controller
 * test can replace it.
 */
readonly class SubtitleTrashWaits
{
    /** The most files the sentence names, so a large run says how many and names the first ones. */
    private const int NAMED = 5;

    public function __construct(
        private JobFileQuery $jobFiles,
        private DateFormatter $dates,
    ) {}

    /**
     * The sentence about the files this run left because they were written too recently, or an
     * empty string when it left none.
     *
     * @return Result<string>
     */
    public function sentence(int $jobId, int $now): Result
    {
        $order = KeysetOrder::build(new SortSpec([['field' => 'position', 'descending' => false]]), JobFileQuery::SORT_EXPRESSIONS, 'l.seq', null);
        if (!$order instanceof KeysetOrder) {
            return Result::logicFailure('The files of the run cannot be ordered.');
        }
        $page = $this->jobFiles->page($jobId, JobFileState::Skipped, $order, SettingsRegistry::SUBTITLE_TRASH_WAITS_READ_FILES);
        if ($page->isFailure()) {
            return $page;
        }
        /** @var list<array{name: string, at: int}> $waited */
        $waited = [];
        foreach ($page->getValue() as $entry) {
            $file = $entry['record'];
            if ($file->path === null || !self::waitedForItsLastWrite($file->summary)) {
                continue;
            }
            clearstatcache(true, WindowsLongPath::forPhp($file->path));
            $modified = @filemtime(WindowsLongPath::forPhp($file->path));
            if ($modified === false) {
                continue;
            }
            $waited[] = ['name' => PathNormalizer::baseName($file->path), 'at' => $modified + SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS];
        }

        return Result::successWithString($this->say($waited, $now), NameMark::fromStars('Read the files *Move to Trash* left.'), LogLevel::Debug);
    }

    /** Whether a deferral's reason is the recency check's, which ends with its source in brackets. */
    private static function waitedForItsLastWrite(?string $summary): bool
    {
        $summary = trim((string) $summary);

        return str_starts_with($summary, 'Deferred: ') && str_ends_with($summary, '(' . MtimeRecencyProbe::SOURCE . ')');
    }

    /** @param list<array{name: string, at: int}> $waited */
    private function say(array $waited, int $now): string
    {
        if ($waited === []) {
            return '';
        }
        $minutes = intdiv(SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS, 60);
        $count = count($waited);
        $because = sprintf(
            'because a program wrote %s less than %s before, and Tabularr waits until a file has not changed for %s in case it is still being written.',
            $count === 1 ? 'it' : 'them',
            CountFormatter::withNoun($minutes, 'minute', 'minutes'),
            CountFormatter::withNoun($minutes, 'minute', 'minutes'),
        );
        $when = array_map(fn(array $file): string => $file['name'] . ' ' . $this->when($file['at'], $now), array_slice($waited, 0, self::NAMED));
        $more = $count > self::NAMED ? sprintf(', and %s more', CountFormatter::withNoun($count - self::NAMED, 'file', 'files')) : '';

        if ($count === 1) {
            return sprintf(NameMark::fromStars('*Move to Trash* left %s where it is, %s It can move to the trash %s, so apply *Move to Trash* to it again then.'), $waited[0]['name'], $because, $this->when($waited[0]['at'], $now));
        }

        return sprintf(NameMark::fromStars('*Move to Trash* left %s where they are, %s They can move to the trash at these times, so apply *Move to Trash* to them again then: %s%s.'), CountFormatter::withNoun($count, 'file', 'files'), $because, implode(', ', $when), $more);
    }

    /** When a file can move: "from" its clock time, or "now" once that time has passed. */
    private function when(int $at, int $now): string
    {
        $time = $at > $now ? $this->dates->dateAndTime($at)['time'] ?? null : null;

        return $time === null ? 'now' : 'from ' . $time;
    }
}
