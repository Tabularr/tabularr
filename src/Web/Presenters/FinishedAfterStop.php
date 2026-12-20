<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Tasks\Batch\Processors\StoppedRunRecord;

/**
 * The files that Tabularr finished after a run was stopped in the middle of a rename, as the run's side
 * panel names them.
 */
final readonly class FinishedAfterStop
{
    /** How many files are named before the rest are counted. */
    private const int NAMED = 10;

    /**
     * @param list<array{line: string, title: string}> $files What each file is named now, and its whole path.
     * @param int $more How many files are not named.
     */
    private function __construct(
        public array $files,
        public int $more,
    ) {}

    /** @param array<string, mixed> $group The run's results of the group {@see StoppedRunRecord::GROUP_KEY}. */
    public static function of(array $group): self
    {
        $listed = is_array($group[StoppedRunRecord::LIST_KEY] ?? null) ? $group[StoppedRunRecord::LIST_KEY] : [];
        $files = [];
        foreach ($listed as $file) {
            $before = is_array($file) ? Cast::toString($file['old_path'] ?? '') : '';
            $now = is_array($file) ? Cast::toString($file['new_path'] ?? '') : '';
            if ($before !== '' && $now !== '') {
                $files[] = [
                    'line'  => basename($before) . ($before === $now ? ' has its old file name' : ' is ' . basename($now) . ' now'),
                    'title' => PathNormalizer::forDisplay($now),
                ];
            }
        }

        return new self(array_slice($files, 0, self::NAMED), max(0, count($files) - self::NAMED));
    }
}
